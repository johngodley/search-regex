<?php

namespace SearchRegex\Filter\Type;

use SearchRegex\Sql;
use SearchRegex\Source;
use SearchRegex\Action;
use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Filter;
use SearchRegex\Context;

/**
 * Filter a key/value column (meta data)
 */
class Filter_Keyvalue extends Filter_Type {
	/**
	 * Logic to use for key
	 */
	private string $key_logic = 'any';

	/**
	 * Logic to use for value
	 */
	private string $value_logic = 'any';

	/**
	 * Key value
	 */
	private ?string $key = null;

	/**
	 * Key value flags
	 */
	private Search\Flags $key_flags;

	/**
	 * Value
	 */
	private ?string $value = null;

	/**
	 * Value flags
	 */
	private Search\Flags $value_flags;

	/**
	 * Key join
	 */
	private ?Sql\Join\Meta $join_key = null;

	/**
	 * Value join
	 */
	private ?Sql\Join\Meta $join_value = null;

	public function __construct( array $item, Schema\Column $schema ) {
		parent::__construct( $item, $schema );

		if ( isset( $item['key'] ) && $item['key'] !== '' ) {
			$this->key = $item['key'];
		}

		if ( isset( $item['value'] ) && $item['value'] !== '' ) {
			$this->value = $item['value'];
		}

		// Without an operator a key or value must be equal. Ignoring it would match more than was asked for
		if ( $this->key !== null ) {
			$this->key_logic = 'equals';
		}

		if ( $this->value !== null ) {
			$this->value_logic = 'equals';
		}

		if ( isset( $item['keyLogic'] ) && in_array( strtolower( $item['keyLogic'] ), Filter\Type\Filter_String::LOGIC, true ) ) {
			$this->key_logic = strtolower( $item['keyLogic'] );
		}

		if ( isset( $item['valueLogic'] ) && in_array( strtolower( $item['valueLogic'] ), Filter\Type\Filter_String::LOGIC, true ) ) {
			$this->value_logic = strtolower( $item['valueLogic'] );
		}

		if ( isset( $item['keyLogic'] ) && $item['keyLogic'] === 'any' ) {
			$this->key = null;
			$this->key_logic = 'any';
		}

		if ( isset( $item['valueLogic'] ) && $item['valueLogic'] === 'any' ) {
			$this->value = null;
			$this->value_logic = 'any';
		}

		$joiner = $schema->get_join_column();
		if ( $joiner !== null ) {
			if ( $this->key !== null || $this->key_logic === 'any' ) {
				$join = Sql\Join\Join::create( $schema->get_column() . '_key', $joiner );

				if ( $join instanceof Sql\Join\Meta ) {
					$this->join_key = $join;
				}
			}

			if ( $this->value !== null || $this->value_logic === 'any' ) {
				$join = Sql\Join\Join::create( $schema->get_column() . '_value', $joiner );

				if ( $join instanceof Sql\Join\Meta ) {
					$this->join_value = $join;
				}
			}
		}

		$this->key_flags = new Search\Flags( $item['keyFlags'] ?? [ 'case' ] );
		$this->value_flags = new Search\Flags( $item['valueFlags'] ?? [ 'case' ] );
	}

	public function set_non_matching() {
		parent::set_non_matching();

		if ( $this->join_key ) {
			$this->join_key->set_non_matching();
		}

		if ( $this->join_value ) {
			$this->join_value->set_non_matching();
		}
	}

	public function to_json() {
		return [
			'column' => $this->schema->get_column(),
			'key' => $this->key,
			'value' => $this->value,
			'keyLogic' => $this->key_logic,
			'valueLogic' => $this->value_logic,
			'keyFlags' => $this->key_flags->to_json(),
			'valueFlags' => $this->value_flags->to_json(),
		];
	}

	public function is_valid() {
		return $this->key !== null || $this->value !== null;
	}

	public function is_complete() {
		// Without a key or a value the filter is dropped, which would match more than was asked for
		if ( ! $this->is_valid() ) {
			return false;
		}

		// Meta data is matched as plain text, so an expression would not find what was asked for
		if ( $this->key_flags->is_regex() || $this->value_flags->is_regex() ) {
			return false;
		}

		if ( $this->key !== null && ! Search\Text::is_valid_pattern( $this->key, $this->key_flags ) ) {
			return false;
		}

		if ( $this->value !== null && ! Search\Text::is_valid_pattern( $this->value, $this->value_flags ) ) {
			return false;
		}

		return ( $this->key_logic === 'any' || $this->key !== null ) && ( $this->value_logic === 'any' || $this->value !== null );
	}

	public function has_multiple_values() {
		return true;
	}

	public function get_values_for_row( array $row ) {
		if ( isset( $row['meta_id'] ) && $this->join_key !== null ) {
			if ( $row['meta_id'] === '0' ) {
				return [ 'meta' => implode( ',', $this->join_key->get_all_values( intval( array_values( $row )[0], 10 ) ) ) ];
			}

			return [ 'meta' => $row['meta_id'] ];
		}

		return [];
	}

	public function get_query() {
		$query = new Sql\Query();

		if ( $this->join_key ) {
			$query->add_join( $this->join_key );
		}

		if ( $this->join_value ) {
			$query->add_join( $this->join_value );
		}

		if ( $this->is_valid() ) {
			$wheres = [];

			if ( $this->key !== null && $this->join_key !== null ) {
				$wheres[] = new Sql\Where\Where_String( new Sql\Select\Select( Sql\Value::table( $this->join_key->get_table() ), Sql\Value::column( $this->schema->get_column() . '_key' ), Sql\Value::column( 'meta' ) ), $this->key_logic, $this->key, $this->key_flags );
			}

			if ( $this->value !== null && $this->join_value !== null ) {
				$wheres[] = new Sql\Where\Where_String( new Sql\Select\Select( Sql\Value::table( $this->join_value->get_table() ), Sql\Value::column( $this->schema->get_column() . '_value' ), Sql\Value::column( 'meta' ) ), $this->value_logic, $this->value, $this->value_flags );
			}

			$query->add_select( new Sql\Select\Select_Column( $this->schema ) );
			$query->add_where( new Sql\Where\Where_And( $wheres ) );
		}

		return $query;
	}

	public function get_column_data( $column, $value, Source\Source $source, Action\Action $action ) {
		$raw_values = array_values( array_filter( explode( ',', $value ), fn( $v ) => $v !== '' ) );
		if ( count( $raw_values ) === 0 ) {
			return [];
		}

		$join = $this->join_key ?? $this->join_value;
		if ( $join === null ) {
			return [];
		}

		$matches = [];
		$found = false;

		foreach ( $join->get_values( array_map( 'intval', $raw_values ) ) as $row ) {
			$key = $this->get_value_context( $source, $action, $this->key, $this->key_logic, $this->key_flags, $row->meta_key );
			$value = $this->get_value_context( $source, $action, $this->value, $this->value_logic, $this->value_flags, (string) $row->meta_value );
			$found = $found || ( ( $this->key === null || $key->is_matched() ) && ( $this->value === null || $value->is_matched() ) );
			$matches[] = [ $row, $key, $value ];
		}

		// Group by key, so the order is the same as the WordPress meta functions
		$pairs = [];
		foreach ( $matches as [ $row, $key, $value ] ) {
			// A match needs one item to have both the key and the value. The database query may not have checked this
			if ( ! $found ) {
				$key = $this->get_unmatched_context( $source, $row->meta_key, $row->meta_key )[0];
				$value = $this->get_unmatched_context( $source, (string) $row->meta_value, (string) $row->meta_value )[0];
			}

			$pairs[ $row->meta_key ][] = new Context\Type\Pair( $key, $value, intval( $row->meta_id, 10 ), $row->meta_key, (string) $row->meta_value );
		}

		$contexts = array_merge( [], ...array_values( $pairs ) );

		foreach ( $contexts as $pos => $context ) {
			$context->set_context_id( $pos );
		}

		return $contexts;
	}

	/**
	 * Get context for a key or value
	 *
	 * @param Source\Source $source Source.
	 * @param Action\Action $action Action.
	 * @param string|null $match_value Value to match, or null if anything matches.
	 * @param string $logic Logic.
	 * @param Search\Flags $flags Flags.
	 * @param string $label Label.
	 * @return Context\Context
	 */
	private function get_value_context( Source\Source $source, Action\Action $action, $match_value, $logic, Search\Flags $flags, $label ) {
		$contexts = $match_value === null ? [] : $this->get_value( $source, $action, $logic, $match_value, $flags, $label );

		return $contexts[0] ?? $this->get_unmatched_context( $source, $label, $label )[0];
	}

	/**
	 * Get context for a keyvalue match
	 *
	 * @param Source\Source $source Source.
	 * @param Action\Action $action Action.
	 * @param string        $logic Logic.
	 * @param string        $match_value Value.
	 * @param Search\Flags  $flags Flags.
	 * @param string        $label Label.
	 * @return Context\Context[]
	 */
	private function get_value( Source\Source $source, Action\Action $action, $logic, $match_value, $flags, $label ) {
		// The same comparison as the database, which may ignore case
		$matched = $flags->is_case_insensitive() ? mb_strtolower( $label ) === mb_strtolower( $match_value ) : $label === $match_value;
		$equal_match = $logic === 'equals' && $matched;
		$notequal_unmatched = $logic === 'notequals' && ! $matched;

		if ( $equal_match || $notequal_unmatched ) {
			return $this->get_matched_context( $source, $label, $label );
		}

		$equal_unmatch = $logic === 'equals' && ! $matched;
		$notequal_matched = $logic === 'notequals' && $matched;
		if ( $equal_unmatch || $notequal_matched || $logic === 'any' ) {
			return $this->get_unmatched_context( $source, $label, $label );
		}

		$string = new Filter\Type\Filter_String( [], $this->schema );

		return $string->get_match( $source, $action, $logic, $match_value, $label, $flags );
	}
}
