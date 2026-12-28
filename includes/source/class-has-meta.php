<?php

namespace SearchRegex\Source;

use SearchRegex\Context\Type;
use SearchRegex\Plugin;
use SearchRegex\Sql;
use WP_Error;

/**
 * Provides meta table support to sources
 *
 * @phpstan-type MetaItem array{id: int, key: string, value: string, value_type: string}
 * @phpstan-type MetaData array{column: string, items: list<MetaItem>}
 */
trait Has_Meta {
	/**
	 * Check the current user is allowed to save a value that WordPress will not sanitize
	 *
	 * @param mixed $value Value.
	 * @return true|WP_Error
	 */
	abstract protected function check_html( $value );

	/**
	 * Check the current user can save all of the meta data changes. This is separate so nothing is saved if one is rejected.
	 *
	 * @param array<string, mixed> $updates Array of updates.
	 * @return true|WP_Error
	 */
	protected function check_meta( array $updates ) {
		foreach ( $updates['meta']['change'] ?? [] as $meta ) {
			foreach ( [ $meta->get_key(), $meta->get_value() ] as $item ) {
				if ( $item->get_type() !== Type\Replace::TYPE_REPLACE && $item->get_type() !== Type\Add::TYPE_ADD ) {
					continue;
				}

				$new_value = $item->get_type() === Type\Replace::TYPE_REPLACE ? $item->get_replacement() : $item->get_value();
				if ( is_serialized( $new_value ) ) {
					return new WP_Error( 'searchregex', __( 'Serialized data cannot be saved.', 'search-regex' ), [ 'status' => 400 ] );
				}

				$result = $this->check_html( $new_value );
				if ( $result instanceof WP_Error ) {
					return $result;
				}
			}
		}

		return true;
	}

	/**
	 * Process meta data in any updates
	 *
	 * @param int $row_id Row ID.
	 * @param string  $type Type of meta data.
	 * @param array<string, mixed>   $updates Array of updates.
	 * @return void
	 */
	protected function process_meta( $row_id, $type, array $updates ) {
		foreach ( $updates as $column => $update ) {
			if ( $column === 'meta' ) {
				$this->set_meta( $row_id, $type, $update['change'] );
			}
		}
	}

	/**
	 * Get meta data
	 *
	 * @param string $source Meta source - `postmeta`, `commentmeta`, or `usermeta`.
	 * @param int $row_id ID of the row that has the meta data.
	 * @return MetaData
	 */
	private function get_meta( $source, $row_id ) {
		$join = new Sql\Join\Meta( 'meta_key', $source );
		$ids = array_map( 'intval', $join->get_all_values( $row_id ) );

		// Group by key, so the order is the same as the search results
		$items = [];
		foreach ( count( $ids ) > 0 ? $join->get_values( $ids ) : [] as $row ) {
			$value = new Type\Value( (string) $row->meta_value );

			$items[ $row->meta_key ][] = [
				'id' => intval( $row->meta_id, 10 ),
				'key' => (string) $row->meta_key,
				'value' => (string) $row->meta_value,
				'value_type' => $value->get_value_type(),
			];
		}

		return [
			'column' => 'meta',
			'items' => array_merge( [], ...array_values( $items ) ),
		];
	}

	/**
	 * Set meta data
	 *
	 * @param int $row_id Row ID.
	 * @param string  $meta_type Type of meta data.
	 * @param array<mixed>   $update Array of updates.
	 * @return void
	 */
	private function set_meta( $row_id, $meta_type, $update ) {
		foreach ( $update as $meta ) {
			$key = $meta->get_key();
			$value = $meta->get_value();

			if ( $key->get_type() === Type\Add::TYPE_ADD ) {
				$this->log_save( $meta_type . ' meta add', (string) $row_id . ' = ' . $key->get_value() . ' => ' . $value->get_value() );

				if ( Plugin\Settings::init()->can_save() ) {
					// This expects slashes to be present, which are then removed. Any existing values of the key are kept
					add_metadata( $meta_type, $row_id, wp_slash( $key->get_value() ), wp_slash( $value->get_value() ) );
				}
			} elseif ( $key->get_type() === Type\Delete::TYPE_DELETE ) {
				$this->log_save( $meta_type . ' meta delete', (string) $row_id . ' = ' . $key->get_value() . ' = ' . $value->get_value() );

				if ( Plugin\Settings::init()->can_save() ) {
					delete_metadata_by_mid( $meta_type, $meta->get_id() );
				}
			} elseif ( $key->get_type() === Type\Replace::TYPE_REPLACE || $value->get_type() === Type\Replace::TYPE_REPLACE ) {
				$existing = get_metadata_by_mid( $meta_type, $meta->get_id() );
				if ( ! $existing ) {
					continue;
				}

				// The existing value may be serialized, and WordPress will serialize it again
				$new_key = $key->get_type() === Type\Replace::TYPE_REPLACE ? $key->get_replacement() : $existing->meta_key;
				$new_value = $value->get_type() === Type\Replace::TYPE_REPLACE ? $value->get_replacement() : $existing->meta_value;

				$this->log_save( $meta_type . ' meta update', (string) $row_id . ' = ' . $new_key );

				if ( Plugin\Settings::init()->can_save() ) {
					// WordPress reads a damaged serialized value as `false`, and saving that would destroy it
					if ( $value->get_type() !== Type\Replace::TYPE_REPLACE && $existing->meta_value === false ) {
						$this->rename_meta( $row_id, $meta_type, $meta->get_id(), (string) $new_key );
					} else {
						update_metadata_by_mid( $meta_type, $meta->get_id(), $new_value, $new_key );
					}
				}
			}
		}
	}

	/**
	 * Rename meta data without touching its value
	 *
	 * @param int $row_id Row ID that owns the meta data.
	 * @param string $meta_type Type of meta data.
	 * @param int $meta_id Meta ID.
	 * @param string $new_key New key.
	 * @return void
	 */
	private function rename_meta( $row_id, $meta_type, $meta_id, $new_key ) {
		global $wpdb;

		// WordPress has no API to change only the key
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( _get_meta_table( $meta_type ), [ 'meta_key' => $new_key ], [ $meta_type === 'user' ? 'umeta_id' : 'meta_id' => $meta_id ] );
		wp_cache_delete( $row_id, $meta_type . '_meta' );
	}
}
