<?php

namespace SearchRegex\Filter;

use SearchRegex\Filter\Type;
use SearchRegex\Sql;
use SearchRegex\Action;
use SearchRegex\Schema;
use SearchRegex\Source;
use SearchRegex\Search;
use SearchRegex\Modifier;
use WP_Error;

/**
 * Filters a search
 *
 * @phpstan-type SearchFilterData array{
 *   type?: string,
 *   items?: array<int, array<string, mixed>>
 * }
 * @phpstan-type SearchFilterJson array{
 *   type: string,
 *   items: array<int, array<string, mixed>>
 * }
 */
class Filter {
	const MAX_OR_FILTERS = 10;  // Matches MAX_OR_FILTERS in client
	const MAX_AND_FILTERS = 20;

	/**
	 * Filters for this column, each to be ORd together
	 *
	 * @var list<Type\Filter_Type>
	 */
	protected array $items = [];

	/**
	 * Column schema
	 */
	protected ?Schema\Source $schema = null;

	/**
	 * Create the filter
	 *
	 * @param SearchFilterData $data Filter data.
	 * @param Schema\Schema $schema Schema data.
	 */
	public function __construct( $data, Schema\Schema $schema ) {
		if ( isset( $data['type'] ) ) {
			$this->schema = $schema->get_for_source( $data['type'] );
		}

		if ( isset( $data['items'] ) && $this->schema ) {
			foreach ( array_slice( $data['items'], 0, self::MAX_OR_FILTERS ) as $item ) {
				$column_schema = isset( $item['column'] ) ? $this->schema->get_column( $item['column'] ) : false;

				if ( $column_schema ) {
					$item = Type\Filter_Type::create( $item, $column_schema );

					if ( $item && $item->is_valid() ) {
						$this->items[] = $item;
					}
				}
			}
		}
	}

	/**
	 * Add a Type\Filter_Type
	 *
	 * @param Type\Filter_Type $item Item to add.
	 * @return void
	 */
	public function add_item( Type\Filter_Type $item ) {
		$this->items[] = $item;
	}

	/**
	 * Create a Filter object
	 *
	 * @param SearchFilterJson[] $json JSON data.
	 * @param Schema\Schema $schema Schema for filter.
	 * @return list<Filter>
	 */
	public static function create( $json, Schema\Schema $schema ) {
		// Get basics
		$filters = array_map(
			function ( $filter ) use ( $schema ) {
				$new_filter = new Filter( $filter, $schema );

				if ( $new_filter->is_valid() ) {
					  return $new_filter;
				}

				return false;
			}, array_slice( $json, 0, self::MAX_AND_FILTERS )
		);

		return array_values( array_filter( $filters ) );
	}

	/**
	 * Check that every filter can be used. `create()` leaves out anything it doesn't understand, which would make a search
	 * match more than was asked for.
	 *
	 * @param mixed $json JSON data.
	 * @param Schema\Schema $schema Schema for filter.
	 * @phpstan-assert-if-true SearchFilterJson[] $json
	 * @return true|WP_Error
	 */
	public static function validate( $json, Schema\Schema $schema ) {
		if ( ! is_array( $json ) ) {
			return self::get_error( __( 'Invalid search filters.', 'search-regex' ) );
		}
		if ( count( $json ) > self::MAX_AND_FILTERS ) {
			/* translators: %d: maximum number of filters */
			return self::get_error( sprintf( __( 'A search can have a maximum of %d filters.', 'search-regex' ), self::MAX_AND_FILTERS ) );
		}

		foreach ( $json as $filter ) {
			if ( ! is_string( $filter['type'] ?? null ) || ! is_array( $filter['items'] ?? null ) || ! $filter['items'] ) {
				return self::get_error( __( 'Each filter needs a source and at least one condition.', 'search-regex' ) );
			}

			$source = $schema->get_for_source( $filter['type'] );
			if ( ! $source ) {
				/* translators: %s: name of data source */
				return self::get_error( sprintf( __( 'There is a filter for "%s", which is not being searched.', 'search-regex' ), $filter['type'] ) );
			}

			if ( count( $filter['items'] ) > self::MAX_OR_FILTERS ) {
				/* translators: %d: maximum number of conditions */
				return self::get_error( sprintf( __( 'A filter can have a maximum of %d conditions.', 'search-regex' ), self::MAX_OR_FILTERS ) );
			}

			foreach ( $filter['items'] as $item ) {
				$name = is_string( $item['column'] ?? null ) ? $item['column'] : '';
				$column = $source->get_column( $name );
				if ( ! $column ) {
					/* translators: %s: name of column */
					return self::get_error( sprintf( __( 'There is a filter for an unknown column "%s".', 'search-regex' ), $name ) );
				}

				// Checked first, as creating a filter with the wrong type of data can crash
				$type = self::is_well_formed( $item, $column->get_type() ) ? Type\Filter_Type::create( $item, $column ) : false;

				if ( ! $type || ! $type->is_complete() ) {
					/* translators: %s: name of column */
					return self::get_error( sprintf( __( 'The filter for "%s" needs a valid value.', 'search-regex' ), $column->get_title() ) );
				}
			}
		}

		return true;
	}

	/**
	 * Check the operators and data types of a condition are understood. Creating the filter would replace an unknown
	 * operator with the default, which may match the opposite rows.
	 *
	 * @param array<string, mixed> $item Condition.
	 * @param string $type Column type.
	 * @return bool
	 */
	private static function is_well_formed( array $item, $type ) {
		if ( $type === 'keyvalue' ) {
			$operators = [ 'keyLogic', 'valueLogic' ];
			$allowed = Type\Filter_String::LOGIC;
			$flags = [ 'keyFlags', 'valueFlags' ];

			foreach ( [ 'key', 'value' ] as $name ) {
				if ( isset( $item[ $name ] ) && ! is_scalar( $item[ $name ] ) ) {
					return false;
				}
			}
		} else {
			$operators = [ 'logic' ];
			$flags = [ 'flags' ];
			$logic = [
				'string' => Type\Filter_String::LOGIC,
				'integer' => Type\Filter_Integer::LOGIC,
				'member' => Type\Filter_Member::LOGIC,
				'date' => Type\Filter_Date::LOGIC,
			];
			$allowed = $logic[ $type ] ?? [];
		}

		foreach ( $operators as $name ) {
			$operator = $item[ $name ] ?? '';

			// An empty operator means the default
			if ( $operator === '' || ( $type === 'keyvalue' && $operator === 'any' ) ) {
				continue;
			}

			if ( ! is_string( $operator ) || ! in_array( strtolower( $operator ), $allowed, true ) ) {
				return false;
			}
		}

		foreach ( $flags as $name ) {
			if ( isset( $item[ $name ] ) && ! is_array( $item[ $name ] ) ) {
				return false;
			}
		}

		if ( $type === 'member' && isset( $item['values'] ) && is_array( $item['values'] ) ) {
			return count( array_filter( $item['values'], 'is_scalar' ) ) === count( $item['values'] );
		}

		return true;
	}

	/**
	 * Get an error for a bad filter
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function get_error( $message ) {
		return new WP_Error( 'searchregex_filter', $message, [ 'status' => 400 ] );
	}

	/**
	 * Is this filter valid?
	 *
	 * @return boolean
	 */
	public function is_valid() {
		if ( ! $this->schema ) {
			return false;
		}

		if ( count( $this->items ) === 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Is this filter for a given source?
	 *
	 * @param string $source Source name.
	 * @return boolean
	 */
	public function is_for_source( $source ) {
		if ( $this->schema ) {
			return $this->schema->get_type() === $source;
		}

		return false;
	}

	/**
	 * Get the filter items
	 *
	 * @param Source\Source $source Optional source.
	 * @return list<Type\Filter_Type>
	 */
	public function get_items( Source\Source $source ) {
		return $this->items;
	}

	/**
	 * Does this filter have the given column?
	 *
	 * @param string|Modifier\Modifier $column Column.
	 * @param Schema\Column $schema Schema.
	 * @return boolean
	 */
	public function has_column( $column, Schema\Column $schema ) {
		$column_name = is_object( $column ) ? $column->get_column_name() : $column;

		foreach ( $this->items as $item ) {
			if ( in_array( $column_name, $item->get_actual_columns(), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get all columns for this filter.
	 *
	 * @return string[]
	 */
	public function get_columns() {
		$columns = [];

		foreach ( $this->items as $item ) {
			$columns = [ ...$columns, ...$item->get_columns() ];
		}

		return array_unique( $columns );
	}

	/**
	 * Get array of Search\Column objects that match this filter.
	 *
	 * @param array<Search\Column> $existing Existing array.
	 * @param Source\Source        $source Source.
	 * @param array<string, mixed> $row Raw data from the row.
	 * @param Action\Action        $action Action.
	 * @return array<Search\Column>
	 */
	public function get_matching_filter( array $existing, Source\Source $source, array $row, Action\Action $action ) {
		$match_count = 0;    // The number of items that must match
		$matched_count = 0;  // The number of matching items that matched

		// At least one matching filter must match
		foreach ( $this->get_items( $source ) as $item ) {
			$match_count += $item->is_matching() ? 1 : 0;

			// The database says the row does not match, so only show its values
			if ( $item->is_rejected( $row ) ) {
				$item = $item->get_view_only();
			}

			$column_values = $item->get_values_for_row( $row );

			foreach ( $column_values as $column => $value ) {
				$contexts = $item->get_column_data( $column, $value, $source, $action );

				if ( isset( $existing[ $column ] ) && $item->has_multiple_values() ) {
					$existing[ $column ]->merge_contexts( $contexts );
				} elseif ( isset( $existing[ $column ] ) ) {
					$existing[ $column ]->add_contexts_if_matching( $contexts );
				} else {
					$existing[ $column ] = new Search\Column( $column, $source->get_column_label( $column ), $contexts, $column_values );
				}

				// The row editor saves the list of categories and tags, so it needs all of them
				if ( $item instanceof Type\Filter_Member && $item->has_multiple_values() ) {
					$existing[ $column ]->show_all_contexts();
				}

				$matched_count += count(
					array_filter(
						$contexts, fn( $item ) => $item->is_matched()
					)
				);
			}
		}

		if ( ( $match_count > 0 && $matched_count > 0 ) || ( $match_count === 0 && $matched_count === 0 ) ) {
			return $existing;
		}

		return [];
	}

	/**
	 * Get an Sql\Query for this filter.
	 *
	 * @param Source\Source $source Source.
	 * @return Sql\Query
	 */
	public function get_query( Source\Source $source ) {
		$query = new Sql\Query();
		$wheres = [];

		// A regular expression can only be checked in PHP. The conditions are ORed, so the database can't then leave out any
		// row. Instead it returns whether each row matches the other conditions, as PHP does not compare in the same way
		$is_advanced = $this->is_advanced();

		foreach ( $this->get_items( $source ) as $filter ) {
			$new_query = $filter->get_query();

			if ( $is_advanced ) {
				$query->add_select_only( $new_query );

				if ( ! $filter->is_advanced() ) {
					$new_query = $filter->modify_query( $new_query );

					if ( count( $new_query->get_where() ) > 0 ) {
						$match_column = 'searchregex_match_' . (string) spl_object_id( $filter );
						$filter->set_match_column( $match_column );
						$query->add_select( new Sql\Select\Select_Match( $match_column, $new_query ) );
					}
				}
			} else {
				$new_query = $filter->modify_query( $new_query );

				$wheres = [ ...$wheres, ...$query->add_query_except_where( $new_query ) ];
			}
		}

		if ( count( $wheres ) > 0 ) {
			$query->add_where( new Sql\Where\Where_Or( $wheres ) );
		}

		return $query;
	}

	/**
	 * Get an array of filters as SQL. Each filter is ANDed with the next
	 *
	 * @param array<Filter> $filters Filters.
	 * @param Source\Source $source Source.
	 * @return Sql\Query
	 */
	public static function get_as_query( array $filters, Source\Source $source ) {
		$query = new Sql\Query();

		foreach ( $filters as $filter ) {
			$query->add_query( $filter->get_query( $source ) );
		}

		return $query;
	}

	/**
	 * Get the results as Search\Text
	 *
	 * @param Source\Source $source Source.
	 * @param array<string, mixed> $row Row data.
	 * @param Action\Action $action Action.
	 * @return Search\Column[]
	 */
	public static function get_result_matches( Source\Source $source, array $row, Action\Action $action ) {
		$filters = $source->get_filters();
		$matched = [];

		// Get each filter group. There must be one 'match' in each group
		foreach ( $filters as $filter ) {
			$matched = $filter->get_matching_filter( $matched, $source, $row, $action );

			if ( count( $matched ) === 0 ) {
				return [];
			}
		}

		return $matched;
	}

	/**
	 * Is this an advanced filter?
	 *
	 * @return boolean
	 */
	public function is_advanced() {
		foreach ( $this->items as $item ) {
			if ( $item->is_advanced() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get an array of Filter objects to retrieve data from any column that is otherwise missing. For example, for 'view columns'. If a column is already present then a filter will
	 * not be crearted.
	 *
	 * @param Schema\Schema $schema  Schema for all sources.
	 * @param array<Filter> $filters Filters.
	 * @param array<string> $view    Array of column names in format `source__column`.
	 * @return array<Filter>
	 */
	public static function get_missing_column_filters( Schema\Schema $schema, array $filters, array $view ) {
		$filter_columns = [];

		foreach ( $filters as $filter ) {
			foreach ( $filter->items as $item ) {
				if ( $filter->schema ) {
					$filter_columns[] = $filter->schema->get_type() . '__' . $item->get_schema()->get_column();
				}
			}
		}

		// Get any column that isn't defined by a filter
		$missing = array_diff( $view, $filter_columns );

		$new_filter = [];

		foreach ( $missing as $view_item ) {
			$parts = explode( '__', $view_item );

			if ( count( $parts ) === 2 ) {
				$found = false;
				$source = $schema->get_for_source( $parts[0] );
				if ( ! $source ) {
					continue;
				}

				$column = $source->get_column( $parts[1] );
				if ( ! $column ) {
					continue;
				}

				foreach ( $filters as $filter ) {
					if ( $filter->is_for_source( $parts[0] ) ) {
						if ( ! $filter->has_column( $parts[1], $column ) ) {
							// Add to existing filter for this source and column
							$new_item = Type\Filter_Type::create( [], $column );

							if ( $new_item ) {
								$new_item->set_non_matching();
								$filter->add_item( $new_item );
							}
						}

						$found = true;
						break;
					}
				}

				if ( ! $found ) {
					$new_filter[ $parts[0] ] ??= new Filter( [ 'type' => $parts[0] ], $schema );

					$new_item = Type\Filter_Type::create( [], $column );

					if ( $new_item ) {
						$new_item->set_non_matching();
						$new_filter[ $parts[0] ]->add_item( $new_item );
					}
				}
			}
		}

		if ( count( $new_filter ) > 0 ) {
			return [ ...$filters, ...array_values( $new_filter ) ];
		}

		return $filters;
	}

	/**
	 * Convert to a JSON object
	 *
	 * @return SearchFilterJson|array{}
	 */
	public function to_json() {
		if ( ! $this->schema ) {
			return [];
		}

		return [
			'type' => $this->schema->get_type(),
			'items' => array_map(
				fn( $item ) => $item->to_json(),
				$this->items
			),
		];
	}
}
