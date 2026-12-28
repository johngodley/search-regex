<?php

namespace SearchRegex\Action\Type;

use SearchRegex\Action;
use SearchRegex\Source;
use SearchRegex\Schema;
use SearchRegex\Modifier;
use WP_Error;

/**
 * Perform modification of columns
 */
class Modify extends Action\Action {
	/**
	 * Columns that are to be modified
	 *
	 * @var Modifier\Modifier[]
	 */
	private array $columns = [];

	/**
	 * Dynamic shortcode handler
	 *
	 * @phpstan-ignore property.onlyWritten
	 */
	private ?Action\Dynamic_Column $dynamic_column = null;

	/**
	 * Constructor
	 *
	 * @param array<int, array<string, mixed>>|array<string, mixed>|string $options Options.
	 * @param Schema\Schema $schema Schema.
	 */
	public function __construct( $options, Schema\Schema $schema ) {
		if ( is_array( $options ) ) {
			foreach ( $options as $option ) {
				$source_schema = $schema->get_for_source( $option['source'] ?? '' );

				if ( $source_schema ) {
					$column = Modifier\Modifier::create( $option, $source_schema );

					if ( $column && $column->is_valid() ) {
						$this->columns[] = $column;
					}
				}
			}
		}

		if ( count( $this->columns ) > 0 ) {
			$this->dynamic_column = new Action\Dynamic_Column();
		}

		parent::__construct( $options, $schema );
	}

	/**
	 * @return list<string>
	 */
	public function get_view_columns() {
		$remember = function ( $return, $tag, $attr ) {
			if ( $tag === 'column' ) {
				if ( isset( $attr['name'] ) ) {
					return 'column::' . $attr['name'] . ' ';
				} elseif ( isset( $attr[0] ) ) {
					return 'column::' . $attr[0] . ' ';
				}
			}

			return '';
		};

		add_filter( 'pre_do_shortcode_tag', $remember, 10, 3 );
		try {
			$views = array_map(
				function ( $column ) {
					if ( ! $column instanceof Modifier\Value\String_Value ) {
						return false;
					}

					$replace = $column->get_replace_value();
					if ( $replace === null ) {
						return false;
					}

					if ( $this->dynamic_column !== null && $this->dynamic_column->contains_shortcode( $replace, 'column' ) ) {
						$result = $this->dynamic_column->replace_shortcodes( $replace );

						if ( preg_match_all( '/column::(.*?)\s/', $result, $matches ) > 0 ) {
							foreach ( $matches[1] as $match ) {
								return $column->get_schema()->get_source() . '__' . $match;
							}
						}
					}

					return false;
				}, $this->columns
			);
		} finally {
			remove_filter( 'pre_do_shortcode_tag', $remember, 10 );
		}

		$modify = array_map(
			fn( $column ) => $column->get_source_name() . '__' . $column->get_column_name(),
			$this->columns
		);

		return array_values( array_filter( [ ...$views, ...$modify ] ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_json() {
		return [
			'action' => 'modify',
			'actionOption' => array_map(
				fn( $column ) => $column->to_json(),
				$this->columns
			),
		];
	}

	/**
	 * Allow an empty list of categories, tags, and similar to remove them all. This is for editing a single row.
	 *
	 * @return void
	 */
	public function allow_clearing() {
		foreach ( $this->columns as $column ) {
			if ( $column instanceof Modifier\Value\Member_Value ) {
				$column->allow_clearing();
			}
		}
	}

	/**
	 * @param int $row_id
	 * @param array<string, mixed> $row
	 * @param Source\Source $source
	 * @param array<\SearchRegex\Search\Column> $columns
	 * @return array<\SearchRegex\Search\Column>|WP_Error
	 */
	public function perform( $row_id, array $row, Source\Source $source, array $columns ) {
		if ( $this->dynamic_column === null ) {
			return $this->perform_columns( $row_id, $row, $source, $columns );
		}

		// Only listen while this action is running. A second listener would expand shortcodes in the replaced text
		$callback = [ $this->dynamic_column, 'replace_text' ];
		add_filter( 'searchregex_text', $callback, 10, 5 );

		try {
			return $this->perform_columns( $row_id, $row, $source, $columns );
		} finally {
			remove_filter( 'searchregex_text', $callback, 10 );
		}
	}

	/**
	 * Apply the column changes to a row
	 *
	 * @param int $row_id Row ID.
	 * @param array<string, mixed> $row Row data.
	 * @param Source\Source $source Source.
	 * @param array<\SearchRegex\Search\Column> $columns Columns.
	 * @return array<\SearchRegex\Search\Column>|WP_Error
	 */
	private function perform_columns( $row_id, array $row, Source\Source $source, array $columns ) {
		foreach ( $columns as $pos => $column ) {
			foreach ( $this->columns as $action_column ) {
				if ( $source->is_type( $action_column->get_source_name() ) && $action_column->is_for_column( $column->get_column_id() ) ) {
					$value = $action_column->get_row_data( $row );

					// An empty value, or 0, can still be changed
					if ( $value !== false ) {
						$result = $action_column->perform( $row_id, $value, $source, $column, $row, $this->should_save() );
						if ( $result instanceof WP_Error ) {
							return $result;
						}

						$columns[ $pos ] = $result;
						$column = $result;
					}

					// Meta data, categories, and tags can be changed more than once, such as adding one and removing another
					if ( ! $action_column instanceof Modifier\Value\Key_Value && ! $action_column instanceof Modifier\Value\Member_Value ) {
						break;
					}
				}
			}
		}

		return $columns;
	}
}
