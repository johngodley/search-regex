<?php

namespace SearchRegex\Source\Core;

use SearchRegex\Source;
use SearchRegex\Plugin;
use WP_Error;

/**
 * Source for WP options
 */
class Options extends Source\Source {
	public function get_table_id() {
		return 'option_id';
	}

	public function get_table_name() {
		global $wpdb;

		return $wpdb->options;
	}

	public function get_title_column() {
		return 'option_name';
	}

	public function save( $row_id, array $changes ) {
		global $wpdb;

		// Get current option name. The table name is a known sanitized value
		// phpcs:ignore
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_name,option_value,autoload FROM {$this->get_table_name()} WHERE option_id=%d", $row_id ) );
		if ( ! $row ) {
			return new WP_Error( 'searchregex', 'Unable to update option' );
		}

		$option = $this->get_columns_to_change( $changes );
		if ( count( $option ) === 0 ) {
			return true;
		}

		// WordPress would serialize the changed value again, and the option would no longer contain the original data
		if ( isset( $option['option_value'] ) && ( is_serialized( $row->option_value ) || is_serialized( (string) $option['option_value'] ) ) ) {
			return new WP_Error( 'searchregex', 'Serialized data cannot be saved to an option', [ 'status' => 400 ] );
		}

		foreach ( $option as $value ) {
			$allowed = $this->check_html( $value );

			if ( $allowed instanceof WP_Error ) {
				return $allowed;
			}
		}

		$this->log_save( 'option', $option );

		if ( ! Plugin\Settings::init()->can_save() ) {
			return true;
		}

		$name = (string) $row->option_name;
		$autoload = isset( $option['autoload'] ) ? $this->is_autoload( (string) $option['autoload'] ) : null;

		if ( isset( $option['option_name'] ) && $option['option_name'] !== $name ) {
			$new_value = isset( $option['option_value'] ) ? (string) $option['option_value'] : null;

			return $this->rename_option( $row_id, $name, (string) $option['option_name'], $row->option_value, $new_value, $autoload );
		}

		// The update functions return false when there is nothing to change. They handle all sanitization
		if ( isset( $option['option_value'] ) && $option['option_value'] !== $row->option_value && ! update_option( $name, $option['option_value'] ) ) {
			return new WP_Error( 'searchregex', 'Failed to update option.' );
		}

		if ( $autoload !== null && $autoload !== $this->is_autoload( $row->autoload ) && ! wp_set_option_autoload( $name, $autoload ) ) {
			return new WP_Error( 'searchregex', 'Failed to update option.' );
		}

		return true;
	}

	/**
	 * Rename in place. A new option ID would move a still-matching row to the end of the next page.
	 *
	 * @param int $row_id Option ID.
	 * @param string $old_name Existing name.
	 * @param string $new_name New name.
	 * @param string $old_value Existing value, as stored.
	 * @param string|null $new_value New value, or null to leave the stored value untouched.
	 * @param bool|null $autoload Whether to autoload, or null to keep the existing setting.
	 * @return true|WP_Error
	 */
	private function rename_option( $row_id, $old_name, $new_name, $old_value, $new_value, $autoload ) {
		global $wpdb;

		$new_name = trim( $new_name );
		if ( in_array( $new_name, [ '', '0', 'alloptions', 'notoptions' ], true ) || false !== get_option( $new_name ) ) {
			return new WP_Error( 'searchregex', 'Failed to rename option.' );
		}

		// Some names have their own rules, and a value that breaks them is emptied or changed. Don't rename onto those
		$value = $new_value ?? maybe_unserialize( $old_value );
		$sanitized = sanitize_option( $new_name, $value );
		if ( (string) maybe_serialize( $sanitized ) !== (string) maybe_serialize( $value ) ) {
			return new WP_Error( 'searchregex', 'Failed to rename option: the value is not valid for ' . $new_name );
		}

		$update = [ 'option_name' => $new_name ];
		if ( $new_value !== null ) {
			$update['option_value'] = maybe_serialize( $sanitized );
		}
		if ( $autoload !== null ) {
			$update['autoload'] = $autoload ? 'on' : 'off';
		}

		$where = [
			'option_id' => $row_id,
			'option_name' => $old_name,
		];

		// WordPress has no rename API. The unique option_name index also prevents concurrent overwrites.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== $wpdb->update( $wpdb->options, $update, $where ) ) {
			return new WP_Error( 'searchregex', 'Failed to rename option.' );
		}

		wp_cache_delete_multiple( [ $old_name, $new_name, 'alloptions', 'notoptions' ], 'options' );

		return true;
	}

	/**
	 * Does an autoload value mean the option is autoloaded?
	 *
	 * @param string $autoload Value from the `autoload` column.
	 * @return bool
	 */
	private function is_autoload( $autoload ) {
		return in_array( $autoload, wp_autoload_values_to_autoload(), true );
	}

	public function delete_row( $row_id ) {
		global $wpdb;

		$this->log_save( 'delete option', $row_id );

		if ( Plugin\Settings::init()->can_save() ) {
			// Get the option name for the row. This is so we can use the WP delete_option and have the cache cleared
			// phpcs:ignore
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_name,option_value,autoload FROM {$this->get_table_name()} WHERE option_id=%d", $row_id ) );
			if ( $row ) {
				if ( delete_option( $row->option_name ) ) {
					return true;
				}
			}

			return new WP_Error( 'searchregex_delete', 'Failed to delete option', 401 );
		}

		return true;
	}

	public function autocomplete( array $column, $value ) {
		global $wpdb;

		if ( in_array( $column['column'], [ 'option_name', 'option_value' ], true ) ) {
			// phpcs:ignore
			return $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT " . $column['column'] . " as id," . $column['column'] . " as value FROM {$wpdb->options} WHERE " . $column['column'] . " LIKE %s LIMIT %d", '%' . $wpdb->esc_like( $value ) . '%', self::AUTOCOMPLETE_LIMIT ) );
		}

		return [];
	}

	public function get_schema() {
		global $wpdb;

		return [
			'name' => __( 'Options', 'search-regex' ),
			'table' => $wpdb->options,
			'columns' => [
				[
					'column' => 'option_id',
					'type' => 'integer',
					'title' => __( 'ID', 'search-regex' ),
					'modify' => false,
				],
				[
					'column' => 'option_name',
					'type' => 'string',
					'title' => __( 'Name', 'search-regex' ),
					'options' => 'api',
					'global' => true,
				],
				[
					'column' => 'option_value',
					'type' => 'string',
					'title' => __( 'Value', 'search-regex' ),
					'options' => 'api',
					'multiline' => true,
					'global' => true,
				],
				[
					'column' => 'autoload',
					'type' => 'member',
					'options' => [
						[
							'value' => 'yes',
							'label' => __( 'Is autoload', 'search-regex' ),
						],
						[
							'value' => 'no',
							'label' => __( 'Is not autoload', 'search-regex' ),
						],
					],
					'title' => __( 'Autoload', 'search-regex' ),
					'multiple' => false,
				],
			],
		];
	}
}
