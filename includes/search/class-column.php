<?php

namespace SearchRegex\Search;

use SearchRegex\Context;

class Column {
	/**
	 * Maximum number of contexts to display. All of them are needed when saving.
	 */
	const CONTEXT_LIMIT = 20;

	/**
	 * Display every context, however many there are
	 */
	private bool $show_all = false;

	/**
	 * Column ID
	 *
	 * @readonly
	 */
	private string $column_id;

	/**
	 * Column label
	 *
	 * @readonly
	 */
	private string $column_label;

	/**
	 * Array of match contexts
	 *
	 * @var Context\Context[]
	 */
	private array $contexts = [];

	/**
	 * Total number of match contexts
	 */
	private int $context_count;

	/**
	 * Total number of matches
	 */
	private int $match_count;

	/**
	 * Raw data for this column
	 *
	 * @readonly
	 * @var array<string, mixed>
	 */
	private array $raw;

	/**
	 * Create a Match Column, which contains an array of Context\Type\Text items for a particular database column.
	 *
	 * @param string $column_id Column ID.
	 * @param string $column_label Descriptive column label, shown to the user.
	 * @param array<Context\Context> $contexts Contexts.
	 * @param array<string, mixed> $raw Raw data.
	 */
	public function __construct( $column_id, $column_label, array $contexts, array $raw ) {
		$this->match_count = 0;
		$this->column_id = $column_id;
		$this->column_label = $column_label;
		$this->raw = $raw;
		$this->context_count = 0;

		$this->set_contexts( $contexts );
	}

	/**
	 * Get contexts
	 *
	 * @return array<Context\Context>
	 */
	public function get_contexts() {
		return $this->contexts;
	}

	/**
	 * Add contexts if:
	 * - there are no contexts and it is unmatched
	 * - the contexts match
	 *
	 * The aim is to ensure that we either have all matches, or one unmatched
	 *
	 * @param array<Context\Context> $contexts Contexts.
	 * @return void
	 */
	public function add_contexts_if_matching( array $contexts ) {
		$this->add_contexts( $contexts );

		// Ensure if we have any matches then there are no unmatched
		$matched = array_filter(
			$this->contexts, fn( $context ) => $context->is_matched()
		);

		if ( count( $matched ) > 0 ) {
			// Remove unmatched
			$this->set_contexts( $matched );
		}
	}

	/**
	 * Merge the contexts of a column that has several values, where each context is a different value. Every value is
	 * kept, matched or not, as they are all needed when saving.
	 *
	 * @param array<Context\Context> $contexts Contexts.
	 * @return void
	 */
	public function merge_contexts( array $contexts ) {
		$merged = $this->contexts;

		foreach ( $contexts as $context ) {
			foreach ( $merged as $pos => $existing ) {
				if ( $existing->is_same_item( $context ) ) {
					$merged[ $pos ] = $existing->merge( $context );
					continue 2;
				}
			}

			$merged[] = $context;
		}

		$this->set_contexts( $merged );
	}

	/**
	 * Add contexts to the column, ensuring we don't have duplicates
	 *
	 * @param array<Context\Context> $contexts Contexts.
	 * @return void
	 */
	public function add_contexts( array $contexts ) {
		foreach ( $contexts as $context ) {
			$found = false;

			// Remove duplicates
			foreach ( $this->contexts as $existing ) {
				if ( $existing->is_equal( $context ) ) {
					$found = true;
					break;
				}
			}

			if ( ! $found ) {
				$context->set_context_id( count( $this->contexts ) );

				$this->contexts[] = $context;
				$this->match_count += $context->get_match_count();
			}
		}

		$this->context_count = count( $this->contexts );
	}

	/**
	 * Set the context array
	 *
	 * @param Context\Context[] $contexts Array of contexts.
	 * @return void
	 */
	public function set_contexts( array $contexts ) {
		$this->contexts = [];
		$this->match_count = 0;
		$this->add_contexts( $contexts );
	}

	/**
	 * Don't limit the contexts that are displayed. Needed when the client saves back the list that it was given, as
	 * anything missing from it would be removed.
	 *
	 * @return void
	 */
	public function show_all_contexts() {
		$this->show_all = true;
	}

	/**
	 * Convert the Context\Type\Text to JSON
	 *
	 * @return array{column_id: string, column_label: string, contexts: array<int, mixed>, context_count: int, match_count: int} JSON data
	 */
	public function to_json() {
		return [
			'column_id' => $this->column_id,
			'column_label' => $this->column_label,
			'contexts' => array_map(
				fn( $item ) => $item->to_json(),
				$this->show_all ? $this->contexts : array_slice( $this->contexts, 0, self::CONTEXT_LIMIT )
			),
			'context_count' => $this->context_count,
			'match_count' => $this->match_count,
		];
	}

	/**
	 * Get column ID
	 *
	 * @return string Column ID
	 */
	public function get_column_id() {
		return $this->column_id;
	}

	/**
	 * Get match count
	 *
	 * @return int Match count
	 */
	public function get_match_count() {
		return $this->match_count;
	}

	/**
	 * Get contexts that have changed
	 *
	 * @param array<string, mixed> $_raw Raw data.
	 * @return array<Context\Context>
	 */
	public function get_changes( array $_raw ) {
		return array_values(
			array_filter(
				$this->contexts, fn( $context ) => $context->needs_saving()
			)
		);
	}

	/**
	 * Get contexts that have not changed
	 *
	 * @param array<string, mixed> $_raw Raw data.
	 * @return array<Context\Context>
	 */
	public function get_same( array $_raw ) {
		return array_values(
			array_filter(
				$this->contexts, fn( $context ) => ! $context->needs_saving()
			)
		);
	}

	/**
	 * Get the value for this column
	 *
	 * @return string
	 */
	public function get_value() {
		return array_values( $this->raw )[0];
	}
}
