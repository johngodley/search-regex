<?php

namespace SearchRegex\Search;

use SearchRegex\Action;
use SearchRegex\Filter;
use SearchRegex\Schema;
use SearchRegex\Source;

/**
 * Creates the objects needed to perform a search. This is shared by everything that can start a search: the REST API,
 * WP-CLI, and abilities.
 *
 * The caller is responsible for validating the parameters and checking permissions.
 *
 * @phpstan-type SearchParams array{
 *   source: list<string>,
 *   searchPhrase?: string,
 *   searchFlags?: list<string>,
 *   replacement?: mixed,
 *   filters?: list<array<string, mixed>>,
 *   view?: list<string>,
 *   action?: string,
 *   actionOption?: mixed,
 *   save?: bool,
 *   excludeRevisions?: bool
 * }
 */
class Request {
	/**
	 * Create a search and action
	 *
	 * @param array<string, mixed> $params Array of params. See `SearchParams`.
	 * @return array{Search, Action\Action} Search and action objects
	 */
	public static function create( array $params ) {
		// A repeated source would be searched, and changed, twice
		$params['source'] = array_values( array_unique( $params['source'] ) );
		$schema = new Schema\Schema( Source\Manager::get_schema( $params['source'] ) );
		$filters = isset( $params['filters'] ) ? Filter\Filter::create( $params['filters'], $schema ) : [];

		// Create the actions for the search
		$action = Action\Action::create( $params['action'] ?? '', Action\Action::get_options( $params ), $schema );

		// Convert global search to filters
		if ( isset( $params['searchPhrase'] ) && $params['searchPhrase'] !== '' ) {
			$filters[] = new Filter\Global_Filter( $params['searchPhrase'], $params['searchFlags'] ?? [] );
		}

		// Are we doing the action for real or just a dry run?
		if ( isset( $params['save'] ) && $params['save'] ) {
			$action->set_save_mode( true );
		}

		// Add any view columns
		$columns = $action->get_view_columns();
		if ( isset( $params['view'] ) ) {
			$columns = array_unique( [ ...$columns, ...$params['view'] ] );
		}

		$filters = Filter\Filter::get_missing_column_filters( $schema, $filters, $columns );

		// Must be last, as it doesn't match anything itself
		if ( ( $params['excludeRevisions'] ?? false ) === true ) {
			$filters[] = new Filter\Exclude_Revisions();
		}

		// Create the search, using the filters
		return [ new Search( Source\Manager::get( $params['source'], $filters ) ), $action ];
	}
}
