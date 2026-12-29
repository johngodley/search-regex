<?php

namespace SearchRegex\Filter\Type;

use SearchRegex\Sql;
use SearchRegex\Source;
use SearchRegex\Action;
use SearchRegex\Schema;

/**
 * Filter on whether a password column is set. The password itself can't be searched for, as that would allow it to be
 * discovered by guessing.
 */
class Filter_Password extends Filter_Member {
	const HAS_PASSWORD = 'password';
	const NO_PASSWORD = 'nopassword';

	/**
	 * Was anything other than the two options asked for?
	 */
	private bool $has_unknown_value = false;

	/**
	 * Constructor
	 *
	 * @param array<string, mixed> $item Filter item data.
	 * @param Schema\Column $schema Column schema.
	 */
	public function __construct( array $item, Schema\Column $schema ) {
		if ( isset( $item['values'] ) && is_array( $item['values'] ) ) {
			$values = array_filter( $item['values'], fn( $value ) => in_array( $value, [ self::HAS_PASSWORD, self::NO_PASSWORD ], true ) );
			$this->has_unknown_value = count( $values ) !== count( $item['values'] );
			$item['values'] = array_values( array_unique( $values ) );
		}

		parent::__construct( $item, $schema );
	}

	public function is_complete() {
		return ! $this->has_unknown_value && parent::is_complete();
	}

	public function get_query() {
		$query = new Sql\Query();
		$select = new Sql\Select\Select_Column( $this->schema );

		if ( $this->is_valid() ) {
			$values = $this->get_values();
			$states = $this->to_json()['logic'] === 'exclude' ? array_values( array_diff( [ self::HAS_PASSWORD, self::NO_PASSWORD ], $values ) ) : $values;

			if ( $states === [ self::HAS_PASSWORD ] ) {
				$query->add_where( new Sql\Where\Where_In( $select, 'NOT IN', [ '' ] ) );
			} elseif ( $states === [ self::NO_PASSWORD ] ) {
				$query->add_where( new Sql\Where\Where_In( $select, 'IN', [ '' ] ) );
			} else {
				// Both states match everything, and excluding both matches nothing. A condition is still needed, as it may be
				// ORed with the conditions of other filters
				$either = [ new Sql\Where\Where_In( $select, 'IN', [ '' ] ), new Sql\Where\Where_In( $select, 'NOT IN', [ '' ] ) ];
				$query->add_where( $states === [] ? new Sql\Where\Where_And( $either ) : new Sql\Where\Where_Or( $either ) );
			}
		}

		$query->add_select( $select );
		return $query;
	}

	public function get_column_data( $column, $value, Source\Source $source, Action\Action $action ) {
		return parent::get_column_data( $column, $value === '' ? self::NO_PASSWORD : self::HAS_PASSWORD, $source, $action );
	}
}
