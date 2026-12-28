<?php

namespace SearchRegex\Action\Type;

use SearchRegex\Action\Action;
use SearchRegex\Source;
use SearchRegex\Plugin;
use WP_Error;

/**
 * Action to delete rows
 */
class Delete extends Action {
	/**
	 * Track how many rows have been deleted
	 */
	private int $deleted = 0;

	/**
	 * Why the last row could not be deleted
	 */
	private ?WP_Error $error = null;

	/**
	 * Get the error from deleting the last row, if it failed, and forget it
	 *
	 * @return WP_Error|null
	 */
	public function take_error() {
		$error = $this->error;
		$this->error = null;

		return $error;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_json() {
		return [
			'action' => 'delete',
		];
	}

	/**
	 * @param int $row_id
	 * @param array<string, mixed> $row
	 * @param Source\Source $source
	 * @param array<\SearchRegex\Search\Column> $columns
	 * @return array<\SearchRegex\Search\Column>
	 */
	public function perform( $row_id, array $row, Source\Source $source, array $columns ) {
		if ( $this->should_save() ) {
			$this->deleted++;

			$this->log_action( 'Delete: ' . $source->get_table_name() . ' row ' . (string) $row_id );

			if ( Plugin\Settings::init()->can_save() ) {
				$result = $source->delete_row( $row_id );

				// Deleting one row can remove others, such as the meta data of a post, so a row that has gone isn't a failure
				if ( $result instanceof WP_Error && $source->has_row( $row_id ) ) {
					$this->error = $result;
				}
			}
		}

		return $columns;
	}
}
