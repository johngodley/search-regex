<?php

namespace SearchRegex\Source\Core;

use SearchRegex\Source;
use SearchRegex\Plugin;
use WP_Error;

abstract class Meta extends Source\Source {
	public function get_table_id() {
		return 'meta_id';
	}

	public function get_title_column() {
		return 'meta_key';
	}

	/**
	 * Label for the meta-data
	 *
	 * @return string
	 */
	abstract public function get_meta_name();

	/**
	 * Return the meta object ID name
	 *
	 * @return string
	 */
	abstract public function get_meta_object_id();

	/**
	 * Return the meta table name
	 *
	 * @return string
	 */
	abstract public function get_meta_table();

	public function save( $row_id, array $changes ) {
		global $wpdb;

		$meta = $this->get_columns_to_change( $changes );

		if ( count( $meta ) > 0 ) {
			// The value is written directly to the database, and WordPress will unserialize it when the meta is next read
			if ( isset( $meta['meta_value'] ) && is_string( $meta['meta_value'] ) && is_serialized( $meta['meta_value'] ) ) {
				return new WP_Error( 'searchregex', 'Serialized data cannot be saved to meta data: ' . $this->get_meta_table(), [ 'status' => 400 ] );
			}

			foreach ( $meta as $value ) {
				$allowed = $this->check_html( $value );

				if ( $allowed instanceof WP_Error ) {
					return $allowed;
				}
			}

			$meta = $this->sanitize_changes( $row_id, $meta );
			if ( $meta instanceof WP_Error ) {
				return $meta;
			}

			$this->log_save( 'meta', $meta );

			$result = true;

			if ( Plugin\Settings::init()->can_save() ) {
				$owner_id = $this->get_owner_id( $row_id );
				$result = $wpdb->update( _get_meta_table( $this->get_meta_table() ), $meta, [ $this->get_table_id() => $row_id ] );
				if ( $result === false ) {
					return new WP_Error( 'searchregex', 'Failed to update meta data: ' . $this->get_meta_table() );
				}

				// Clear any cache. The meta may have moved to a different owner
				$this->clear_cache( $owner_id );
				$this->clear_cache( $this->get_owner_id( $row_id ) );
			}

			return $result;
		}

		return true;
	}

	/**
	 * Apply the rules WordPress has for a meta key, as writing directly to the database skips them
	 *
	 * @param int $row_id Row ID.
	 * @param array<string, string|null|integer> $meta Meta changes.
	 * @return array<string, mixed>|WP_Error
	 */
	private function sanitize_changes( $row_id, array $meta ) {
		global $wpdb;

		if ( ! isset( $meta['meta_key'] ) && ! isset( $meta['meta_value'] ) ) {
			return $meta;
		}

		// Known column and table names
		// phpcs:ignore
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_key,meta_value,{$this->get_meta_object_id()} AS object_id FROM {$this->get_table_name()} WHERE {$this->get_table_id()}=%d", $row_id ) );
		if ( ! $row ) {
			return new WP_Error( 'searchregex', 'Failed to update meta data: ' . $this->get_meta_table() );
		}

		$type = $this->get_meta_table();
		$key = (string) ( $meta['meta_key'] ?? $row->meta_key );
		$value = $meta['meta_value'] ?? maybe_unserialize( $row->meta_value );
		$sanitized = sanitize_meta( $key, $value, $type, (string) get_object_subtype( $type, (int) $row->object_id ) );

		if ( isset( $meta['meta_value'] ) ) {
			$meta['meta_value'] = maybe_serialize( $sanitized );
		} elseif ( ! $this->is_same_stored_value( $value, $sanitized ) ) {
			// Only the key is changing, so don't change the value as a side effect
			return new WP_Error( 'searchregex', 'Failed to rename meta data: the value is not valid for ' . $key, [ 'status' => 400 ] );
		}

		return $meta;
	}

	/**
	 * Would two values be stored the same way? A sanitize callback may return a number or boolean for a stored string.
	 *
	 * @param mixed $value Stored value.
	 * @param mixed $sanitized Sanitized value.
	 * @return bool
	 */
	private function is_same_stored_value( $value, $sanitized ) {
		$stored = (string) maybe_serialize( $value );

		if ( is_bool( $sanitized ) ) {
			return in_array( $stored, $sanitized ? [ '1' ] : [ '0', '' ], true );
		}

		return (string) maybe_serialize( $sanitized ) === $stored;
	}

	/**
	 * Get the ID of the object that owns a row of meta data
	 *
	 * @param int $row_id Row ID.
	 * @return int Object ID, or 0 if there is no row
	 */
	private function get_owner_id( $row_id ) {
		global $wpdb;

		// Known column and table names
		// phpcs:ignore
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT {$this->get_meta_object_id()} FROM {$this->get_table_name()} WHERE {$this->get_table_id()}=%d", $row_id ) );
	}

	/**
	 * Clear the WordPress meta cache for an object
	 *
	 * @param int $object_id Object ID.
	 * @return void
	 */
	private function clear_cache( $object_id ) {
		wp_cache_delete( $object_id, $this->get_meta_table() . '_meta' );
	}

	public function delete_row( $row_id ) {
		global $wpdb;

		$this->log_save( 'delete meta', $row_id );

		if ( Plugin\Settings::init()->can_save() ) {
			$owner_id = $this->get_owner_id( $row_id );
			$result = $wpdb->delete( $this->get_table_name(), [ $this->get_table_id() => $row_id ] );

			if ( $result ) {
				$this->clear_cache( $owner_id );
				return true;
			}

			return new WP_Error( 'searchregex_delete', 'Failed to delete meta', 401 );
		}

		return true;
	}

	public function autocomplete( array $column, $value ) {
		global $wpdb;

		if ( in_array( $column['column'], [ 'meta_key', 'meta_value' ], true ) ) {
			// phpcs:ignore
			return $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT " . $column['column'] . " as id," . $column['column'] . " as value FROM {$this->get_table_name()} WHERE " . $column['column'] . " LIKE %s LIMIT %d", '%' . $wpdb->esc_like( $value ) . '%', self::AUTOCOMPLETE_LIMIT ) );
		}

		return [];
	}

	public function get_schema() {
		return [
			'name' => $this->get_meta_name(),
			'table' => $this->get_table_name(),
			'columns' => [
				[
					'column' => $this->get_meta_object_id(),
					'type' => 'integer',
					'title' => __( 'Owner ID', 'search-regex' ),
					'options' => 'api',
					'joined_by' => $this->get_meta_table(),
				],
				[
					'column' => 'meta_key',
					'type' => 'string',
					'title' => __( 'Meta Key', 'search-regex' ),
					'options' => 'api',
					'global' => true,
				],
				[
					'column' => 'meta_value',
					'type' => 'string',
					'title' => __( 'Meta Value', 'search-regex' ),
					'options' => 'api',
					'multiline' => true,
					'global' => true,
				],
			],
		];
	}
}
