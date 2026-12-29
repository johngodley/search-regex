<?php

namespace SearchRegex\Source;

use SearchRegex\Sql;
use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Filter;
use SearchRegex\Context;
use WP_Error;
use WP_HTML_Tag_Processor;

/**
 * Represents a source of data that can be searched. Typically maps directly to a database table
 *
 * @phpstan-import-type MetaItem from Has_Meta
 * @phpstan-import-type TermItem from Has_Terms
 * @phpstan-type PostActions array{edit?: string, view?: string}
 * @phpstan-type RowColumn array{column: string, value?: mixed, items?: list<MetaItem|TermItem>}
 */
abstract class Source {
	const AUTOCOMPLETE_LIMIT = 50;

	/**
	 * Search filters
	 *
	 * @var array<Filter\Filter>
	 */
	protected array $filters;

	/**
	 * The source type
	 */
	protected string $source_type;

	/**
	 * The source type name
	 */
	protected string $source_name;

	/**
	 * Cached private column names
	 *
	 * @var array<string, true>|null
	 */
	private ?array $private_columns = null;

	/**
	 * Create a Source\Source object
	 *
	 * @param array<string, mixed> $handler Source handler information - an array of `name`, `class`, `label`, and `type`.
	 * @param array<Filter\Filter> $filters Array of Filter\Filter objects for this source.
	 */
	public function __construct( array $handler, array $filters ) {
		$this->filters = $filters;
		$this->source_type = $handler['name'] ?? 'unknown';
		$this->source_name = $handler['label'] ?? $this->source_type;
	}

	/**
	 * Return the source type
	 *
	 * @param array<string, mixed> $row Database row, used in some sources to determine the type.
	 * @return string Source type
	 */
	public function get_type( array $row = [] ) {
		return $this->source_type;
	}

	/**
	 * Return true if the source matches the type, false otherwise
	 *
	 * @param string $type Source type.
	 * @return bool
	 */
	public function is_type( $type ) {
		return $this->source_type === $type;
	}

	/**
	 * Return the source name
	 *
	 * @param array<string, mixed> $row Database row, used in some sources to determine the type.
	 * @return string A user viewable source name
	 */
	public function get_name( array $row = [] ) {
		return $this->source_name;
	}

	/**
	 * Return the associated Filter\Filter items
	 *
	 * @return list<Filter\Filter> Filter\Filter objects
	 */
	public function get_search_filters() {
		return array_values( $this->filters );
	}

	/**
	 * Return an array of additional columns to return in a search. These aren't searched, and can be used by the source.
	 *
	 * @return list<Sql\Select\Select> The array of column names
	 */
	public function get_info_columns() {
		return [
			new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_title_column() ) ),
		];
	}

	/**
	 * Return an the table's ID column name
	 *
	 * @return string The table's ID column name
	 */
	abstract public function get_table_id();

	/**
	 * Return the column name used as a visible title for the source. For example, a post would have `post_title`
	 *
	 * @return string Column used for the title
	 */
	abstract public function get_title_column();

	/**
	 * Return the table name
	 *
	 * @return string The table name for the source
	 */
	abstract public function get_table_name();

	/**
	 * Get the built-in password columns. These can only be filtered on whether they are set, and their values are never
	 * shown, exported, or available to shortcodes. `private` is only for a `member` column that can't be modified, and is
	 * not supported when added through `searchregex_schema_item`
	 *
	 * @return array<string, true> Column names as keys
	 */
	public function get_private_columns() {
		if ( $this->private_columns === null ) {
			$this->private_columns = [];

			foreach ( $this->get_schema()['columns'] as $column ) {
				if ( $column['private'] ?? false ) {
					$this->private_columns[ $column['column'] ] = true;
				}
			}
		}

		return $this->private_columns;
	}

	/**
	 * Return a visible label for the column. This is shown to the user and should be more descriptive than the column name itself
	 *
	 * @param string $column Column name.
	 * @return string Column label
	 */
	public function get_column_label( $column ) {
		foreach ( $this->get_schema()['columns'] as $schema_column ) {
			if ( $schema_column['column'] === $column ) {
				return $schema_column['title'];
			}
		}

		return $column;
	}

	/**
	 * Get an array of actions for a given row
	 *
	 * @param Search\Result $result The Search\Result object containing the row from the source.
	 * @return PostActions
	 */
	public function get_actions( Search\Result $result ) {
		return [];
	}

	/**
	 * Get the total number of matches for this search
	 *
	 * @param list<Filter\Filter> $filters Search string.
	 * @return array{matches: int, rows: int}|\WP_Error The number of matches as an array of 'matches' and 'rows', or \WP_Error on error
	 */
	public function get_global_match_total( $filters ) {
		$query = Filter\Filter::get_as_query( $filters, $this );
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );

		$sql = new Sql\Builder();

		/** @var \WP_Error|object{match_total: string, match_rows: string} $result */
		$result = $sql->get_result( $query, new Sql\Modifier\Select_Count_Id( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) ) );
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		return [
			'matches' => isset( $result->match_total ) ? intval( $result->match_total, 10 ) : 0,
			'rows' => intval( $result->match_rows, 10 ),
		];
	}

	/**
	 * Get total number of rows for this source
	 *
	 * @return int|\WP_Error The number of rows, or \WP_Error on error
	 */
	public function get_total_rows() {
		$sql = new Sql\Builder();

		$query = new Sql\Query();
		$query->add_select( new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::safe_raw( 'COUNT(*)' ) ) );
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );

		return $sql->get_count( $query );
	}

	/**
	 * Get a single row from the source
	 *
	 * @param int $row_id The row ID.
	 * @return list<array<string, mixed>>|\WP_Error The database row, or \WP_Error on error
	 */
	public function get_row( $row_id ) {
		$builder = new Sql\Builder();

		// Create query
		$query = new Sql\Query();
		$query->add_selects( $this->get_query_selects() );
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );

		// Add the filters except the where
		$query->add_query_except_where( Filter\Filter::get_as_query( $this->filters, $this ) );

		// Add our row ID
		$query->add_where( new Sql\Where\Where_Integer( new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) ), 'equals', $row_id ) );

		return $builder->get_search( $query );
	}

	/**
	 * Get columns for a single row
	 *
	 * @param int $row_id The row ID.
	 * @return list<RowColumn>|\WP_Error
	 */
	public function get_row_columns( $row_id ) {
		global $wpdb;

		$columns = array_filter(
			$this->get_schema()['columns'], function ( $column ) {
				if ( isset( $column['join'] ) ) {
					return false;
				}

				if ( isset( $column['modify'] ) && $column['modify'] === false ) {
					return false;
				}

				return true;
			}
		);

		$columns = array_map(
			fn( $column ) => $column['column'],
			$columns
		);

		// Known query
		// phpcs:ignore
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT " . implode( ',', $columns ) . " FROM {$this->get_table_name()} WHERE {$this->get_table_id()}=%d", $row_id ), ARRAY_A );
		if ( $row === null ) {
			return new \WP_Error( 'searchregex_database', 'No row for ' . (string) $row_id, 401 );
		}

		// Convert it, then get other stuff
		$row_columns = [];
		foreach ( $row as $column => $value ) {
			$row_columns[] = [
				'column' => $column,
				'value' => $value,
			];
		}

		return $row_columns;
	}

	/**
	 * Get a set of matching rows
	 *
	 * @param int $offset The row offset.
	 * @param int $limit The number of rows to return.
	 * @return list<array<string, string>>|\WP_Error The database rows, or \WP_Error on error
	 */
	public function get_matched_rows( $offset, $limit ) {
		$builder = new Sql\Builder();

		return $builder->get_search( $this->get_matched_query( $offset, $limit ) );
	}

	/**
	 * Get rows that match the filters, by ID rather than position. Unlike an offset this is not affected by earlier rows
	 * being changed, deleted, or added.
	 *
	 * @param int $after_id Only rows with a higher ID.
	 * @param int $max_id Only rows up to and including this ID.
	 * @param int $limit Maximum number of rows.
	 * @return list<array<string, mixed>>|\WP_Error The database rows, or \WP_Error on error
	 */
	public function get_rows_after( int $after_id, int $max_id, int $limit ) {
		$builder = new Sql\Builder();
		$query = $this->get_matched_query( 0, $limit );
		$id = new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) );

		$query->add_where( new Sql\Where\Where_Integer( $id, '>', $after_id ) );
		$query->add_where( new Sql\Where\Where_Integer( $id, '<=', $max_id ) );

		return $builder->get_search( $query );
	}

	/**
	 * Get the IDs of every row the database matches with the filters, in order. Conditions that are checked in PHP are not
	 * applied
	 *
	 * @return list<int>|\WP_Error
	 */
	public function get_matched_ids() {
		$builder = new Sql\Builder();

		$query = new Sql\Query();
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );
		$query->set_order( $this->get_table_name() . '.' . $this->get_table_id() );
		$query->add_query( Filter\Filter::get_as_query( $this->filters, $this ) );

		$ids = $builder->get_column( $query, new Sql\Modifier\Select_Id( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) ) );
		if ( $ids instanceof WP_Error ) {
			return $ids;
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Get those of the given rows that still match the filters
	 *
	 * @param list<int> $ids Row IDs, at least one.
	 * @return list<array<string, mixed>>|\WP_Error The database rows, or \WP_Error on error
	 */
	public function get_matched_rows_by_id( $ids ) {
		$builder = new Sql\Builder();
		$query = $this->get_matched_query( 0, count( $ids ) );
		$query->add_where( new Sql\Where\Where_In( new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) ), 'IN', $ids ) );

		return $builder->get_search( $query );
	}

	/**
	 * Get the highest row ID in the source
	 *
	 * @return int|\WP_Error
	 */
	public function get_max_row_id() {
		$sql = new Sql\Builder();

		$query = new Sql\Query();
		$query->add_select( new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::safe_raw( 'COALESCE(MAX(' . $this->get_table_id() . '), 0)' ) ) );
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );

		return $sql->get_count( $query );
	}

	/**
	 * Get the query for matched rows, in ID order
	 *
	 * @param int $offset Offset.
	 * @param int $limit Limit.
	 * @return Sql\Query
	 */
	private function get_matched_query( $offset, $limit ) {
		$query = new Sql\Query();
		$query->add_selects( $this->get_query_selects() );
		$query->add_from( new Sql\From( Sql\Value::column( $this->get_table_name() ) ) );
		$query->set_paging( $offset, $limit );
		$query->set_order( $this->get_table_name() . '.' . $this->get_table_id() );

		// Add filters
		$query->add_query( Filter\Filter::get_as_query( $this->filters, $this ) );

		return $query;
	}

	/**
	 * Can we replace this column?
	 *
	 * @param string $column Column name.
	 * @return bool
	 */
	private function can_replace_column( $column ) {
		foreach ( $this->get_schema()['columns'] as $column_schema ) {
			if ( $column_schema['column'] === $column ) {
				return ! isset( $column_schema['modify'] ) || $column_schema['modify'];
			}
		}

		return false;
	}

	/**
	 * Get array of columns to change
	 *
	 * @param array<string, array{change: list<Context\Type\Replace>}> $updates Array of updates.
	 * @return array<string, string|null|integer> Array of column name => replacement
	 */
	protected function get_columns_to_change( array $updates ) {
		$columns = [];

		foreach ( $updates as $column => $update ) {
			foreach ( $update['change'] as $change ) {
				if ( $change->get_type() === Context\Type\Replace::TYPE_REPLACE && $this->can_replace_column( $column ) ) {
					$columns[ $column ] = $change->get_replacement();
				}
			}
		}

		return $columns;
	}

	/**
	 * Save a replacement to the database
	 *
	 * @param int $row_id The row ID to save.
	 * @param array<string, mixed> $changes The value to save to the column in the row.
	 * @return bool|\WP_Error True on success, or \WP_Error on error
	 */
	abstract public function save( $row_id, array $changes );

	/**
	 * Delete a row from the source
	 *
	 * @param int $row_id The row ID.
	 * @return bool|\WP_Error true on success, or \WP_Error on error
	 */
	abstract public function delete_row( $row_id );

	/**
	 * Is the row still in the database?
	 *
	 * @param int $row_id Row ID.
	 * @return bool
	 */
	public function has_row( $row_id ) {
		global $wpdb;

		// Known column and table names
		// phpcs:ignore
		return $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$this->get_table_name()} WHERE {$this->get_table_id()}=%d", $row_id ) ) !== null;
	}

	/**
	 * Can rows be deleted from this source?
	 *
	 * @return bool
	 */
	public function can_delete() {
		return $this->get_schema()['delete'] ?? true;
	}

	/**
	 * Get the error for a source that doesn't allow rows to be deleted
	 *
	 * @return WP_Error
	 */
	public function get_delete_error() {
		/* translators: %s: name of data source */
		return new WP_Error( 'searchregex_delete', sprintf( __( 'Search Regex cannot delete from "%s".', 'search-regex' ), $this->get_schema()['name'] ), [ 'status' => 400 ] );
	}

	/**
	 * Returns database columns in SQL format
	 *
	 * @internal
	 * @return Sql\Select\Select[] SQL string
	 */
	protected function get_query_selects() {
		return [
			// Table ID column
			new Sql\Select\Select( Sql\Value::table( $this->get_table_name() ), Sql\Value::column( $this->get_table_id() ) ),
			// Any extra 'info' columns
			...$this->get_info_columns(),
		];
	}

	/**
	 * Get source filters
	 *
	 * @return list<Filter\Filter>
	 */
	public function get_filters() {
		return array_values( $this->filters );
	}

	/**
	 * Get schema for a source
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema_for_source() {
		return apply_filters( 'searchregex_schema_item', $this->get_schema() );
	}

	/**
	 * Get the columns in the order they are defined in the schema, suitable for ordering results
	 *
	 * @return array<string, int>
	 */
	public function get_schema_order() {
		$schema = $this->get_schema_for_source();
		$values = range( 0, count( $schema['columns'] ) - 1 );
		$keys = array_map(
			fn( $column ) => $column['column'], $schema['columns']
		);

		$result = array_combine( $keys, $values );
		if ( $result === false ) {
			return [];
		}

		return $result;
	}

	/**
	 * Internal function to get schema, which is then filtered by `get_schema_for_source`
	 *
	 * @return array<string, mixed>
	 */
	abstract public function get_schema();

	/**
	 * Get the schema as a Schema\Source object
	 *
	 * @return Schema\Source
	 */
	public function get_schema_item() {
		return new Schema\Source( $this->get_schema() );
	}

	/**
	 * Get any preloadable data for the given filter
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @param Filter\Type\Filter_Type $filter Filter.
	 * @return list<array{label: string, value: string}>
	 */
	public function get_filter_preload( $schema, $filter ) {
		return [];
	}

	/**
	 * Perform autocompletion on a column and a value
	 *
	 * @param array<string, mixed> $column Column.
	 * @param string $value Value.
	 * @return list<object{id: string|int, value: string}>
	 */
	abstract public function autocomplete( array $column, $value );

	/**
	 * Does this source have any advanced filters?
	 *
	 * @return bool
	 */
	public function has_advanced_filter() {
		foreach ( $this->filters as $filter ) {
			if ( $filter->is_advanced() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Try and convert the column value into a text label. For example, user ID to user name
	 *
	 * @param Schema\Column $schema Schema.
	 * @param string        $value Column value.
	 * @return string Column label, or column value.
	 */
	public function convert_result_value( Schema\Column $schema, $value ) {
		if ( $schema->get_options() ) {
			foreach ( $schema->get_options() as $option ) {
				if ( $option['value'] === $value || intval( $option['value'], 10 ) === $value ) {
					return $option['label'];
				}
			}
		}

		if ( $schema->get_source() ) {
			$convert = new Convert_Values();

			return $convert->convert( $schema, $value );
		}

		return $value;
	}

	/**
	 * Add slashes to every string. The WordPress update functions expect slashed data, and remove a level of slashes.
	 *
	 * @param array<string, string|null|integer> $values Values to save.
	 * @return array<string, string|null|integer>
	 */
	protected function add_slashes( array $values ) {
		return array_map( fn( $value ) => is_string( $value ) ? wp_slash( $value ) : $value, $values );
	}

	/**
	 * Check the current user is allowed to save a value that WordPress will not sanitize, such as meta data. Without
	 * the `unfiltered_html` capability the value cannot contain HTML that could run a script.
	 *
	 * The value is rejected rather than sanitized, as sanitizing can corrupt structured data such as JSON. WP-CLI has
	 * no current user, and is trusted.
	 *
	 * @param mixed $value Value.
	 * @return true|WP_Error
	 */
	protected function check_html( $value ) {
		if ( ! is_string( $value ) || get_current_user_id() === 0 || current_user_can( 'unfiltered_html' ) || $this->is_safe_html( $value ) ) {
			return true;
		}

		return new WP_Error( 'searchregex_html', __( 'You do not have permission to save this HTML.', 'search-regex' ), [ 'status' => 403 ] );
	}

	/**
	 * Determine if a value only contains HTML that is allowed in a post, with no scripts
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private function is_safe_html( $value ) {
		// JSON can hide HTML with escaping, and a page builder will decode it before output
		$json = json_decode( $value, true );
		if ( json_last_error() === JSON_ERROR_DEPTH ) {
			return false;
		}

		if ( ( is_array( $json ) || is_string( $json ) ) && ! $this->is_safe_json( (array) $json ) ) {
			return false;
		}

		if ( strpos( $value, '<' ) === false ) {
			return true;
		}

		$allowed = wp_kses_allowed_html( 'post' );
		unset( $allowed['object'] );  // Only allowed in a post for specific files
		$uri_attributes = wp_kses_uri_attributes();

		// An unfinished tag could be completed by whatever is output after it
		$html = new WP_HTML_Tag_Processor( $value . '>' );

		while ( $html->next_tag() ) {
			if ( ! isset( $allowed[ strtolower( (string) $html->get_tag() ) ] ) ) {
				return false;
			}

			foreach ( $html->get_attribute_names_with_prefix( '' ) ?? [] as $name ) {
				if ( strpos( $name, 'on' ) === 0 ) {
					return false;
				}

				$attribute = $html->get_attribute( $name );
				if ( in_array( $name, $uri_attributes, true ) && is_string( $attribute ) && wp_kses_bad_protocol( $attribute, wp_allowed_protocols() ) !== $attribute ) {
					return false;
				}
			}
		}

		return ! $html->paused_at_incomplete_token();
	}

	/**
	 * Determine if every key and value in decoded JSON is safe
	 *
	 * @param array<mixed> $json Decoded JSON.
	 * @return bool
	 */
	private function is_safe_json( array $json ) {
		foreach ( $json as $key => $value ) {
			if ( is_string( $key ) && ! $this->is_safe_html( $key ) ) {
				return false;
			}

			if ( is_string( $value ) && ! $this->is_safe_html( $value ) ) {
				return false;
			}

			if ( is_array( $value ) && ! $this->is_safe_json( $value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Helper function to log actions if WP_DEBUG is enabled
	 *
	 * @param string $title Log title.
	 * @param mixed $update Log data.
	 * @return void
	 */
	protected function log_save( $title, $update ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// @phpstan-ignore disallowed.function, disallowed.function
			error_log( $title . ': ' . print_r( $update, true ) ); // phpcs:ignore
		}
	}
}
