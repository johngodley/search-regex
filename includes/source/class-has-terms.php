<?php

namespace SearchRegex\Source;

use SearchRegex\Context\Type;
use SearchRegex\Plugin;
use WP_Error;
use WP_Term;

/**
 * Trait to add term support to a source
 *
 * @phpstan-type TermItem array{value: string, label: string}
 * @phpstan-type TermColumn array{column: string, items: list<TermItem>}
 */
trait Has_Terms {
	/**
	 * Check that every category and tag being set still exists. WordPress ignores a term that doesn't, and removes the
	 * terms it was meant to replace. This is separate so nothing is saved if one is rejected.
	 *
	 * @param array<string, mixed> $updates Array of updates.
	 * @return true|WP_Error
	 */
	protected function check_terms( array $updates ) {
		foreach ( [ 'category', 'post_tag' ] as $column ) {
			foreach ( $updates[ $column ]['change'] ?? [] as $change ) {
				if ( $change->get_type() === Type\Add::TYPE_ADD ) {
					$term_id = $change->get_value();
				} elseif ( $change->get_type() === Type\Replace::TYPE_REPLACE ) {
					$term_id = $change->get_replacement();
				} else {
					continue;
				}

				if ( ! term_exists( intval( $term_id, 10 ), $column ) ) {
					return new WP_Error( 'searchregex', __( 'The chosen category or tag does not exist.', 'search-regex' ), [ 'status' => 400 ] );
				}
			}
		}

		return true;
	}

	/**
	 * Look for term changes and process them
	 *
	 * @param int $row_id Row ID.
	 * @param string $type Type.
	 * @param array<string, mixed> $updates Array of updates.
	 * @return true|WP_Error
	 */
	protected function process_terms( $row_id, $type, array $updates ) {
		foreach ( $updates as $column => $update ) {
			if ( $column === 'category' || $column === 'post_tag' ) {
				$result = $this->set_terms( $row_id, $column, $update );
				if ( $result instanceof WP_Error ) {
					return $result;
				}
			}
		}

		return true;
	}

	/**
	 * Get the terms as an array of value/label
	 *
	 * @param array<WP_Term> $terms Terms.
	 * @return TermColumn[]
	 */
	private function get_terms( array $terms ) {
		$cats = [];
		$tags = [];
		$extra = [];

		foreach ( $terms as $term ) {
			if ( $term->taxonomy === 'category' ) {
				$cats[] = [
					'value' => $term->slug,
					'label' => $term->name,
				];
			} else {
				$tags[] = [
					'value' => $term->slug,
					'label' => $term->name,
				];
			}
		}

		if ( count( $tags ) > 0 ) {
			$extra[] = [
				'column' => 'post_tag',
				'items' => $tags,
			];
		}

		if ( count( $cats ) > 0 ) {
			$extra[] = [
				'column' => 'category',
				'items' => $cats,
			];
		}

		return $extra;
	}

	/**
	 * Perform term changes on an object
	 *
	 * @param int $row_id Row ID.
	 * @param string $column Column to change.
	 * @param array<string, mixed> $update Changes.
	 * @return true|WP_Error
	 */
	private function set_terms( $row_id, $column, array $update ) {
		// Get all term IDs that haven't changed
		$term_ids = array_map(
			fn( $item ) => intval( $item->get_value(), 10 ),
			$update['same']
		);

		// Get all term IDs that have changed
		foreach ( $update['change'] as $change ) {
			if ( $change->get_type() === Type\Add::TYPE_ADD ) {
				$term_ids[] = intval( $change->get_value(), 10 );
			} elseif ( $change->get_type() === Type\Replace::TYPE_REPLACE ) {
				$term_ids[] = intval( $change->get_replacement(), 10 );
			}
		}

		$this->log_save( 'term ' . $column, $term_ids );

		if ( Plugin\Settings::init()->can_save() ) {
			$result = wp_set_object_terms( $row_id, $term_ids, $column, false );
			if ( $result instanceof WP_Error ) {
				return $result;
			}
		}

		return true;
	}
}
