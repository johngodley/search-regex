<?php

namespace SearchRegex\Modifier\Value;

use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Source;
use SearchRegex\Modifier;
use SearchRegex\Context;

/**
 * Modifier for member columns
 *
 * @phpstan-type MemberModifierOption array{
 *   column?: string,
 *   operation?: 'replace'|'include'|'exclude',
 *   values?: array<int, mixed>
 * }
 */
class Member_Value extends Modifier\Modifier {
	/**
	 * Array of values
	 *
	 * @var array<string|integer>
	 */
	private array $values = [];

	/**
	 * Can replacing with an empty list remove everything? Only true when editing a single row, where the list is what the
	 * user sees. In a bulk change an empty list means nothing has been chosen.
	 */
	private bool $can_clear = false;

	/**
	 * Were values supplied, even an empty list?
	 */
	private bool $has_values = false;

	/**
	 * Constructor
	 *
	 * @param MemberModifierOption $option Member modification options.
	 * @param Schema\Column $schema Schema.
	 */
	public function __construct( $option, Schema\Column $schema ) {
		parent::__construct( $option, $schema );

		$this->operation = 'replace';
		if ( isset( $option['operation'] ) && in_array( $option['operation'], [ 'replace', 'include', 'exclude' ], true ) ) {
			$this->operation = $option['operation'];
		}

		if ( $schema->get_options() ) {
			$this->values = [ $schema->get_options()[0]['value'] ];
		}

		// @phpstan-ignore booleanAnd.rightAlwaysTrue
		if ( isset( $option['values'] ) && is_array( $option['values'] ) ) {
			$this->values = array_map( [ $this, 'get_value' ], $option['values'] );
			$this->has_values = true;
		}
	}

	/**
	 * Allow an empty list of values to remove everything
	 *
	 * @return void
	 */
	public function allow_clearing() {
		$this->can_clear = true;
	}

	public function to_json() {
		$parent_json = parent::to_json();

		return [
			'column' => $parent_json['column'],
			'source' => $parent_json['source'],
			'operation' => $this->operation,
			'values' => $this->values,
		];
	}

	/**
	 * Determine if it's a numeric of string value and get the appropriate value.
	 *
	 * @param string|integer $value Value.
	 * @return string|integer
	 */
	private function get_value( $value ) {
		if ( is_numeric( $value ) ) {
			return intval( $value, 10 );
		}

		return $value;
	}

	/**
	 * Get the Match_Contexs for the values
	 *
	 * @param Source\Source $source Source.
	 * @param array<int, string|int> $values Values.
	 * @param class-string<Context\Context> $cb Function callback.
	 * @return list<Context\Context>
	 */
	private function get_contexts( Source\Source $source, array $values, $cb ) {
		$contexts = [];

		foreach ( $values as $row_value ) {
			$contexts[] = new $cb( $row_value, $source->convert_result_value( $this->schema, (string) $row_value ) );
		}

		return $contexts;
	}

	/**
	 * Get the values a column has in the database, and the values it has after any earlier changes
	 *
	 * @param Search\Column $column Column.
	 * @return array{list<string|int>, list<string|int>} Original and current values
	 */
	private function get_column_values( Search\Column $column ) {
		$original = [];
		$current = [];

		foreach ( $column->get_contexts() as $context ) {
			if ( ! $context instanceof Context\Type\Value ) {
				continue;
			}

			$value = $this->get_value( $context->get_value() );

			if ( ! $context instanceof Context\Type\Add ) {
				$original[] = $value;
			}

			if ( $context instanceof Context\Type\Replace ) {
				$current[] = $this->get_value( (string) $context->get_replacement() );
			} elseif ( ! $context instanceof Context\Type\Delete ) {
				$current[] = $value;
			}
		}

		$has_value = fn( $value ) => $value !== '' && $value !== '0';

		return [ array_values( array_filter( $original, $has_value ) ), array_values( array_filter( $current, $has_value ) ) ];
	}

	public function perform( $row_id, $row_value, Source\Source $source, Search\Column $column, array $raw, $save_mode ) {
		if ( count( $this->values ) === 0 && ! ( $this->can_clear && $this->has_values ) ) {
			return $column;
		}

		$action_values = $this->values;
		[ $original, $current ] = $this->get_column_values( $column );

		// The values the column should end up with
		if ( $this->operation === 'exclude' ) {
			$final = array_diff( $current, $action_values );
		} elseif ( $this->operation === 'include' ) {
			$final = [ ...$current, ...array_values( array_diff( $action_values, $current ) ) ];
		} else {
			$final = $action_values;
		}

		// Now create a set of arrays for members that are the same, added, deleted, and updated
		$same = array_intersect( $final, $original );
		$delete = array_values( array_diff( $original, $final ) );
		$add = array_diff( $final, $original );
		$updated = [];

		// A column with a single value is only saved when it is replaced, whichever way it was changed
		if ( $this->operation === 'replace' || ! $this->schema->get_join_column() ) {
			// Which one of the 'deletes' can 'replace' an 'add'
			foreach ( $add as $pos => $value ) {
				if ( count( $delete ) > 0 ) {
					$context = new Context\Type\Replace( $delete[0], $source->convert_result_value( $this->schema, (string) $delete[0] ) );
					$context->set_replacement( (string) $value, $source->convert_result_value( $this->schema, (string) $value ) );
					$updated[] = $context;

					unset( $add[ $pos ] );
					unset( $delete[0] );
					$delete = array_values( $delete );
				}
			}

			$add = array_values( $add );
		}

		// Replace existing contexts with the new ones
		$contexts = [
			...$this->get_contexts( $source, $same, \SearchRegex\Context\Type\Value::class ),
			...$this->get_contexts( $source, $add, \SearchRegex\Context\Type\Add::class ),
			...$this->get_contexts( $source, $delete, \SearchRegex\Context\Type\Delete::class ),
			...$updated,
		];

		$column->set_contexts( $contexts );
		return $column;
	}
}
