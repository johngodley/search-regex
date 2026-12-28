<?php

namespace SearchRegex\Ability;

use SearchRegex\Plugin;
use SearchRegex\Search;
use SearchRegex\Source;
use WP_Error;

/**
 * Search Regex abilities, for AI agents and anything else that uses the WordPress Abilities API (WordPress 6.9+).
 *
 * Agents act as a WordPress user, and have the same access to sources as that user has in the REST API. They can only
 * search and preview, unless an administrator enables the setting that allows them to replace.
 *
 * Deleting rows, exporting, and running action hooks are deliberately not available.
 *
 * @phpstan-type AbilityInput array{
 *   source: string,
 *   search: string,
 *   replacement?: string,
 *   regex: bool,
 *   case_sensitive: bool,
 *   offset?: int,
 *   per_page?: int,
 *   max_rows?: int
 * }
 * @phpstan-type SourceColumn array{name: string, label: string}
 * @phpstan-type SourceItem array{name: string, label: string, columns: list<SourceColumn>}
 * @phpstan-type MatchItem array{match: string, replacement: string|null, context: string}
 * @phpstan-type ColumnItem array{name: string, match_count: int, matches: list<MatchItem>}
 * @phpstan-type RowItem array{row_id: int, title: string, columns: list<ColumnItem>}
 * @phpstan-type SearchOutput array{rows: list<RowItem>, total: int|null, next_offset: int|null}
 * @phpstan-import-type FailedRow from Search\Bulk_Replace
 * @phpstan-type ReplaceOutput array{matched: int, replaced: int, failed: list<FailedRow>}
 */
class Abilities {
	const CATEGORY = 'search-regex';

	// Limits on how much is returned or changed in one go
	const MAX_PER_PAGE = 100;
	const MAX_REPLACE_ROWS = 1000;
	const MAX_MATCHES_PER_COLUMN = 10;

	/**
	 * Register the category for the abilities
	 *
	 * @return void
	 */
	public static function register_category() {
		wp_register_ability_category(
			self::CATEGORY, [
				'label' => __( 'Search Regex', 'search-regex' ),
				'description' => __( 'Search and replace data across the site.', 'search-regex' ),
			]
		);
	}

	/**
	 * Register the abilities
	 *
	 * @return void
	 */
	public static function register() {
		self::register_ability(
			'list-sources', [
				'label' => __( 'List search sources', 'search-regex' ),
				'description' => __( 'List the sources of data that can be searched, such as posts and comments, along with the columns that are searched in each one.', 'search-regex' ),
				'execute_callback' => [ self::class, 'list_sources' ],
				'permission_callback' => [ self::class, 'can_search' ],
				'output_schema' => self::get_sources_schema(),
			]
		);

		self::register_ability(
			'search', [
				'label' => __( 'Search', 'search-regex' ),
				'description' => __( 'Search every searched column of a source for text or a regular expression. Post revisions are not included. If next_offset is not null then there may be more matches, and the search can be continued from that offset. A page of a regular expression search can be empty and still have a next_offset.', 'search-regex' ),
				'execute_callback' => [ self::class, 'search' ],
				'permission_callback' => [ self::class, 'can_access_source' ],
				'input_schema' => self::get_input_schema( self::get_search_properties() + self::get_paging_properties() ),
				'output_schema' => self::get_search_schema(),
			]
		);

		self::register_ability(
			'preview-replace', [
				'label' => __( 'Preview a replacement', 'search-regex' ),
				'description' => __( 'Show what a replacement would change, without changing anything. Returns the same data as a search, with the replacement for each match. A null replacement means the match is in serialized data and will not be changed.', 'search-regex' ),
				'execute_callback' => [ self::class, 'preview' ],
				'permission_callback' => [ self::class, 'can_access_source' ],
				'input_schema' => self::get_input_schema( self::get_search_properties() + self::get_replacement_properties() + self::get_paging_properties() ),
				'output_schema' => self::get_search_schema(),
			]
		);

		if ( Plugin\Settings::init()->can_agent_replace() ) {
			self::register_ability(
				'replace', [
					'label' => __( 'Replace', 'search-regex' ),
					'description' => __( 'Replace every match in a source. A revision of the original is kept for a post whose post type has revisions enabled, but other changes cannot be undone. Use preview-replace first, and check the changes with the user. Nothing is changed if more rows match than max_rows.', 'search-regex' ),
					'execute_callback' => [ self::class, 'replace' ],
					'permission_callback' => [ self::class, 'can_replace' ],
					'input_schema' => self::get_input_schema(
						self::get_search_properties() + self::get_replacement_properties() + [
							'max_rows' => [
								'type' => 'integer',
								'description' => __( 'The most rows that are expected to match. If more match then nothing is changed.', 'search-regex' ),
								'minimum' => 1,
								'maximum' => self::MAX_REPLACE_ROWS,
								'required' => true,
							],
						]
					),
					'output_schema' => self::get_replace_schema(),
				], false
			);
		}
	}

	/**
	 * Register a single ability
	 *
	 * @param lowercase-string&non-falsy-string $name Ability name, without the namespace.
	 * @param array<string, mixed> $args Ability arguments.
	 * @param bool $is_read_only Does this ability never change anything.
	 * @return void
	 */
	private static function register_ability( $name, array $args, $is_read_only = true ) {
		$args['category'] = self::CATEGORY;
		$args['meta'] = [
			// `public` was added in WordPress 7.1. Being visible does not give permission to use an ability
			'public' => true,
			'show_in_rest' => true,
			'mcp' => [
				'public' => true,
			],
			'annotations' => [
				'readonly' => $is_read_only,
				'destructive' => ! $is_read_only,
				'idempotent' => $is_read_only,
			],
		];

		wp_register_ability( 'search-regex/' . $name, $args );
	}

	/**
	 * Can the current user search?
	 *
	 * @return bool
	 */
	public static function can_search() {
		return Plugin\Capabilities::has_access( Plugin\Capabilities::CAP_SEARCHREGEX_SEARCH );
	}

	/**
	 * Can the current user search the requested source?
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_access_source( $input = null ) {
		return self::can_search() && is_array( $input ) && isset( $input['source'] ) && is_string( $input['source'] ) && Source\Manager::can_access_source( $input['source'] );
	}

	/**
	 * Can the current user replace in the requested source? The setting is checked again as it may have changed since
	 * the ability was registered.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_replace( $input = null ) {
		return Plugin\Settings::init()->can_agent_replace() && self::can_access_source( $input );
	}

	/**
	 * List the sources the current user can access
	 *
	 * @return array{sources: list<SourceItem>}
	 */
	public static function list_sources() {
		$labels = array_column( Source\Manager::get_all_sources(), 'label', 'name' );
		$sources = [];

		foreach ( Source\Manager::get_schema( [], true ) as $schema ) {
			$columns = array_filter( $schema['columns'], fn( $column ) => isset( $column['global'] ) && $column['global'] );

			$sources[] = [
				'name' => $schema['type'],
				'label' => $labels[ $schema['type'] ] ?? $schema['name'],
				'columns' => array_values(
					array_map(
						fn( $column ) => [
							'name' => $column['column'],
							'label' => $column['title'],
						], $columns
					)
				),
			];
		}

		return [ 'sources' => $sources ];
	}

	/**
	 * Search a source
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return SearchOutput|WP_Error
	 */
	public static function search( array $input ) {
		return self::get_page( self::convert_input( $input, self::get_search_properties() + self::get_paging_properties() ), 'nothing' );
	}

	/**
	 * Preview a replacement
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return SearchOutput|WP_Error
	 */
	public static function preview( array $input ) {
		return self::get_page( self::convert_input( $input, self::get_search_properties() + self::get_replacement_properties() + self::get_paging_properties() ), 'replace' );
	}

	/**
	 * Replace all matches in a source
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return ReplaceOutput|WP_Error
	 */
	public static function replace( array $input ) {
		$input = self::convert_input( $input, self::get_search_properties() + self::get_replacement_properties() );
		$max_rows = (int) ( $input['max_rows'] ?? 0 );

		$flags = self::get_flags( $input );
		if ( $flags instanceof WP_Error ) {
			return $flags;
		}

		$bulk = new Search\Bulk_Replace( $input['source'], $input['search'], $input['replacement'] ?? '', $flags, self::MAX_PER_PAGE, self::get_filters( $input['source'] ) );

		// Look for one more than is allowed, so we know if there are too many. `max_rows` is about rows that match
		$found = $bulk->find( $max_rows + 1, [], true );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

		if ( count( $found ) > $max_rows ) {
			return new WP_Error(
				'searchregex_too_many_rows',
				/* translators: %d: maximum number of rows */
				sprintf( __( 'More than %d rows match, so nothing was changed. Narrow the search or increase max_rows.', 'search-regex' ), $max_rows ),
				[ 'status' => 400 ]
			);
		}

		$row_ids = array_map( fn( $row ) => $row->get_row_id(), $found );

		// WordPress stores a revision after a post is updated, so the original is lost unless it already has one
		if ( $input['source'] === 'posts' ) {
			array_map( 'wp_save_post_revision', $row_ids );
		}

		$result = $bulk->replace( $row_ids );

		return [
			'matched' => count( $found ),
			'replaced' => $result['replaced'],
			'failed' => $result['failed'],
		];
	}

	/**
	 * Get a page of results. This never saves.
	 *
	 * @param array<string, mixed> $input Input, from `convert_input()`.
	 * @param string $action Action.
	 * @return SearchOutput|WP_Error
	 */
	private static function get_page( array $input, $action ) {
		$flags = self::get_flags( $input );
		if ( $flags instanceof WP_Error ) {
			return $flags;
		}

		[ $search, $action ] = Search\Request::create(
			[
				'source' => [ $input['source'] ],
				'searchPhrase' => $input['search'],
				'searchFlags' => $flags,
				'replacement' => $input['replacement'] ?? '',
				'action' => $action,
				'filters' => self::get_filters( $input['source'] ),
				'save' => false,
			]
		);

		$results = $search->get_search_results( $action, $input['offset'] ?? 0, $input['per_page'] ?? 25 );
		if ( $results instanceof WP_Error ) {
			return $results;
		}

		return [
			'rows' => array_values( array_map( [ self::class, 'get_row' ], $results['results'] ) ),
			// The total is unknown for a regular expression, as rows are only checked as they are read
			'total' => $input['regex'] ? null : $results['totals']['matched_rows'],
			'next_offset' => $results['progress']['next'] === false ? null : $results['progress']['next'],
		];
	}

	/**
	 * Convert a result to a smaller form that only contains what is useful to an agent
	 *
	 * @param Search\Result $result Result.
	 * @return RowItem
	 */
	private static function get_row( Search\Result $result ) {
		$json = $result->to_json();
		$columns = [];

		foreach ( $json['columns'] as $column ) {
			$matches = [];

			foreach ( $column['contexts'] as $context ) {
				foreach ( $context['matches'] ?? [] as $match ) {
					$matches[] = [
						'match' => $match['match'],
						'replacement' => $match['replacement'],
						'context' => $context['context'],
					];
				}
			}

			if ( count( $matches ) > 0 ) {
				$columns[] = [
					'name' => $column['column_id'],
					'match_count' => $column['match_count'],
					'matches' => array_slice( $matches, 0, self::MAX_MATCHES_PER_COLUMN ),
				];
			}
		}

		return [
			'row_id' => $json['row_id'],
			'title' => $json['title'],
			'columns' => $columns,
		];
	}

	/**
	 * Get additional filters for a source. Post revisions are left out, so a post can be restored after a replacement.
	 *
	 * @param string $source Source name.
	 * @return list<array<string, mixed>>
	 */
	private static function get_filters( $source ) {
		if ( $source !== 'posts' ) {
			return [];
		}

		return [
			[
				'type' => 'posts',
				'items' => [
					[
						'column' => 'post_type',
						'logic' => 'exclude',
						'values' => [ 'revision' ],
					],
				],
			],
		];
	}

	/**
	 * Get the search flags, checking that a regular expression is valid
	 *
	 * @param array<string, mixed> $input Input, from `convert_input()`.
	 * @return list<string>|WP_Error
	 */
	private static function get_flags( array $input ) {
		$flags = [];

		if ( $input['regex'] ) {
			$flags[] = 'regex';
		}

		// The flag means 'ignore case'
		if ( ! $input['case_sensitive'] ) {
			$flags[] = 'case';
		}

		if ( ! Search\Text::is_valid_pattern( $input['search'], new Search\Flags( $flags ) ) ) {
			return new WP_Error( 'searchregex_invalid_regex', __( 'Invalid regular expression', 'search-regex' ), [ 'status' => 400 ] );
		}

		return $flags;
	}

	/**
	 * Convert the input to the correct types, and add defaults. WordPress validates the input but doesn't convert it, and
	 * everything in a GET request is a string.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param array<string, array<string, mixed>> $properties Input properties.
	 * @return AbilityInput
	 */
	private static function convert_input( array $input, array $properties ) {
		foreach ( $properties as $name => $property ) {
			if ( isset( $input[ $name ] ) ) {
				$input[ $name ] = rest_sanitize_value_from_schema( $input[ $name ], $property );
			} elseif ( isset( $property['default'] ) ) {
				$input[ $name ] = $property['default'];
			}
		}

		/** @var AbilityInput $input */
		return $input;
	}

	/**
	 * Get an input schema for a set of properties. Anything else is rejected.
	 *
	 * @param array<string, array<string, mixed>> $properties Properties.
	 * @return array<string, mixed>
	 */
	private static function get_input_schema( array $properties ) {
		$required = array_keys( array_filter( $properties, fn( $property ) => isset( $property['required'] ) ) );

		return [
			'type' => 'object',
			'properties' => array_map( fn( $property ) => array_diff_key( $property, [ 'required' => true ] ), $properties ),
			'required' => $required,
			'additionalProperties' => false,
		];
	}

	/**
	 * Get the input properties for a search
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_search_properties() {
		return [
			'source' => [
				'type' => 'string',
				'description' => __( 'The name of the source, from list-sources.', 'search-regex' ),
				'enum' => array_values( Source\Manager::get_all_source_names() ),
				'required' => true,
			],
			'search' => [
				'type' => 'string',
				'description' => __( 'The text to find, or a PHP (PCRE) regular expression without delimiters.', 'search-regex' ),
				'minLength' => 1,
				'required' => true,
			],
			'regex' => [
				'type' => 'boolean',
				'description' => __( 'Treat the search as a regular expression.', 'search-regex' ),
				'default' => false,
			],
			'case_sensitive' => [
				'type' => 'boolean',
				'description' => __( 'Match upper and lower case exactly.', 'search-regex' ),
				'default' => false,
			],
		];
	}

	/**
	 * Get the input properties for a replacement
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_replacement_properties() {
		return [
			'replacement' => [
				'type' => 'string',
				'description' => __( 'The replacement text. An empty string removes the match. A regular expression can use captured values, such as $1.', 'search-regex' ),
				'required' => true,
			],
		];
	}

	/**
	 * Get the input properties for paging
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_paging_properties() {
		return [
			'offset' => [
				'type' => 'integer',
				'description' => __( 'Where to start from. Use next_offset from the previous page.', 'search-regex' ),
				'minimum' => 0,
				'default' => 0,
			],
			'per_page' => [
				'type' => 'integer',
				'description' => __( 'The number of rows to look at.', 'search-regex' ),
				'minimum' => 1,
				'maximum' => self::MAX_PER_PAGE,
				'default' => 25,
			],
		];
	}

	/**
	 * Get the output schema for a list of sources
	 *
	 * @return array<string, mixed>
	 */
	private static function get_sources_schema() {
		$name = [
			'name' => [ 'type' => 'string' ],
			'label' => [ 'type' => 'string' ],
		];

		return self::get_list_schema(
			'sources', $name + [
				'columns' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => $name,
					],
				],
			]
		);
	}

	/**
	 * Get the output schema for a search or preview
	 *
	 * @return array<string, mixed>
	 */
	private static function get_search_schema() {
		$matches = self::get_list_schema(
			'matches', [
				'match' => [ 'type' => 'string' ],
				'replacement' => [ 'type' => [ 'string', 'null' ] ],
				'context' => [ 'type' => 'string' ],
			]
		);
		$matches['properties'] += [
			'name' => [ 'type' => 'string' ],
			'match_count' => [
				'type' => 'integer',
				'description' => __( 'The number of matches in the column. Not all of them may be listed.', 'search-regex' ),
			],
		];

		$schema = self::get_list_schema(
			'rows', [
				'row_id' => [ 'type' => 'integer' ],
				'title' => [ 'type' => 'string' ],
				'columns' => [
					'type' => 'array',
					'items' => $matches,
				],
			]
		);
		$schema['properties'] += [
			'total' => [
				'type' => [ 'integer', 'null' ],
				'description' => __( 'The number of matching rows, or null if this is a regular expression.', 'search-regex' ),
			],
			'next_offset' => [
				'type' => [ 'integer', 'null' ],
				'description' => __( 'The offset of the next page, or null if there are no more.', 'search-regex' ),
			],
		];

		return $schema;
	}

	/**
	 * Get the output schema for a replace
	 *
	 * @return array<string, mixed>
	 */
	private static function get_replace_schema() {
		$schema = self::get_list_schema(
			'failed', [
				'row_id' => [ 'type' => 'integer' ],
				'message' => [ 'type' => 'string' ],
			]
		);
		$schema['properties'] += [
			'matched' => [
				'type' => 'integer',
				'description' => __( 'The number of rows that matched.', 'search-regex' ),
			],
			'replaced' => [
				'type' => 'integer',
				'description' => __( 'The number of rows that were changed. Serialized data is not changed.', 'search-regex' ),
			],
		];

		return $schema;
	}

	/**
	 * Get the schema of an object that contains a list of objects
	 *
	 * @param string $name Name of the list.
	 * @param array<string, array<string, mixed>> $properties Properties of each item in the list.
	 * @return array{type: string, properties: array<string, array<string, mixed>>}
	 */
	private static function get_list_schema( $name, array $properties ) {
		return [
			'type' => 'object',
			'properties' => [
				$name => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => $properties,
					],
				],
			],
		];
	}
}
