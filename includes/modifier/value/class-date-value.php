<?php

namespace SearchRegex\Modifier\Value;

use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Filter;
use SearchRegex\Modifier;
use SearchRegex\Source;
use SearchRegex\Context;

/**
 * Modify a date column
 *
 * @phpstan-type DateModifierOption array{
 *   column?: string,
 *   operation?: 'set'|'increment'|'decrement',
 *   value?: string|int,
 *   unit?: 'second'|'minute'|'hour'|'day'|'week'|'month'|'year'
 * }
 */
class Date_Value extends Modifier\Modifier {
	const UNITS = [ 'second', 'minute', 'hour', 'day', 'week', 'month', 'year' ];

	/**
	 * Date value
	 */
	private ?int $value = null;

	/**
	 * Units of the value
	 *
	 * @var 'second'|'minute'|'hour'|'day'|'week'|'month'|'year'
	 */
	private string $unit = 'hour';

	/**
	 * Constructor
	 *
	 * @param DateModifierOption $option Date modification options.
	 * @param Schema\Column $schema Schema.
	 */
	public function __construct( $option, Schema\Column $schema ) {
		parent::__construct( $option, $schema );

		$this->operation = 'set';
		if ( isset( $option['operation'] ) && in_array( $option['operation'], [ 'set', 'increment', 'decrement' ], true ) ) {
			$this->operation = $option['operation'];
		}

		if ( isset( $option['value'] ) ) {
			if ( $this->operation === 'set' ) {
				// Presets from before 3.6 contain timestamps
				$timestamp = is_int( $option['value'] ) ? $option['value'] : ( is_string( $option['value'] ) ? Filter\Type\Filter_Date::parse_date( $option['value'] ) : false );
				// Anything that isn't a date changes nothing, rather than setting the date to 1970
				$this->value = $timestamp !== false ? $timestamp : null;
			} else {
				// A date left over from 'set' must not be read as a number
				$this->value = is_numeric( $option['value'] ) ? intval( $option['value'], 10 ) : null;
			}
		}

		if ( isset( $option['unit'] ) && in_array( $option['unit'], self::UNITS, true ) && $this->operation !== 'set' ) {
			$this->unit = $option['unit'];
		}
	}

	public function to_json() {
		$parent_json = parent::to_json();

		return [
			'column' => $parent_json['column'],
			'source' => $parent_json['source'],
			'operation' => $this->operation,
			// No timezone, so the browser shows the same date and time that is saved
			'value' => $this->operation === 'set' && $this->value !== null ? gmdate( 'Y-m-d\TH:i:s', $this->value ) : $this->value,
			'unit' => $this->unit,
		];
	}

	/**
	 * Perform a date operation - add or subtract
	 *
	 * @param int $value1 Value 1.
	 * @param int $value2 Value 2.
	 * @return integer
	 */
	private function perform_operation( $value1, $value2 ) {
		if ( $this->operation === 'increment' ) {
			return $value1 + $value2;
		}

		return $value1 - $value2;
	}

	/**
	 * Apply a unit calculation to a date
	 *
	 * @param string  $unit Unit.
	 * @param integer $date Date.
	 * @return integer
	 */
	private function get_changed_date( $unit, $date ) {
		$amount = (int) $this->value;
		$hour = intval( gmdate( 'G', $date ), 10 );
		$minute = intval( gmdate( 'i', $date ), 10 );
		$second = intval( gmdate( 's', $date ), 10 );
		$month = intval( gmdate( 'n', $date ), 10 );
		$day = intval( gmdate( 'j', $date ), 10 );
		$year = intval( gmdate( 'Y', $date ), 10 );

		if ( $unit === 'second' ) {
			$second = $this->perform_operation( $second, $amount );
		} elseif ( $unit === 'minute' ) {
			$minute = $this->perform_operation( $minute, $amount );
		} elseif ( $unit === 'hour' ) {
			$hour = $this->perform_operation( $hour, $amount );
		} elseif ( $unit === 'day' ) {
			$day = $this->perform_operation( $day, $amount );
		} elseif ( $unit === 'week' ) {
			$day = $this->perform_operation( $day, $amount * 7 );
		} elseif ( $unit === 'month' ) {
			$month = $this->perform_operation( $month, $amount );
		} elseif ( $unit === 'year' ) {
			$year = $this->perform_operation( $year, $amount );
		}

		return mktime( $hour, $minute, $second, $month, $day, $year );
	}

	public function perform( $row_id, $row_value, Source\Source $source, Search\Column $column, array $raw, $save_mode ) {
		// Go through contexts and find the matching action that modifies it
		if ( count( $column->get_contexts() ) === 1 && $this->value !== null ) {
			$context = $column->get_contexts()[0];
			if ( ! $context instanceof Context\Type\Value ) {
				return $column;
			}

			$date = $this->value;
			$value = $context->get_value();
			$mysql_date = mysql2date( 'U', (string) $value );

			if ( $this->operation === 'increment' || $this->operation === 'decrement' ) {
				$date = $this->get_changed_date( $this->unit, intval( $mysql_date, 10 ) );
			}

			if ( $date !== $value ) {
				$context = new Context\Type\Replace( $value );
				$date = gmdate( 'Y-m-d H:i:s', $date );
				$context->set_replacement( $date, $source->convert_result_value( $this->schema, $date ) );
				$column->set_contexts( [ $context ] );
			}
		}

		return $column;
	}
}
