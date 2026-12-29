<?php

namespace SearchRegex\Search;

use SearchRegex\Action;
use SearchRegex\Filter;
use SearchRegex\Source;
use WP_Error;

/**
 * Perform a search
 *
 * @phpstan-type SearchResultData array{source_pos: int, results: list<array<string, string>>}
 *
 * @phpstan-type SearchResults array{
 *   results: array<int, mixed>,
 *   totals: mixed,
 *   progress: array{
 *     current: int,
 *     rows: int,
 *     previous: int|false,
 *     next: int|false,
 *     cursor?: string
 *   },
 *   errors?: list<SaveError>
 * }
 *
 * @phpstan-type SaveError array{row_id: int, source_name: string, title: string, message: string}
 */
class Search {
	/**
	 * The sources to search across.
	 *
	 * @var Source\Source[]
	 */
	private array $sources = [];

	/**
	 * Create a Search object, with a search value, an array of sources, and some search flags
	 *
	 * @param Source\Source[] $sources Array of Source\Source objects. Only one is supported.
	 */
	public function __construct( array $sources ) {
		$this->sources = $sources;
	}

	/**
	 * Get a single database row
	 *
	 * @param integer       $row_id Row ID to return.
	 * @param Action\Action $action Action.
	 * @return array<Result|false>|WP_Error Return a single database row, or WP_Error on error
	 */
	public function get_row( $row_id, Action\Action $action ) {
		$results = $this->sources[0]->get_row( $row_id );

		// Error
		if ( is_wp_error( $results ) ) {
			return $results;
		}

		return $this->convert_rows_to_results(
			[
				[
					'results' => $results,
					'source_pos' => 0,
				],
			],
			$action
		);
	}

	/**
	 * Perform the search, returning a result array that contains the totals, the progress, and an array of Result objects
	 *
	 * @param Action\Action $action The action to perform on the search.
	 * @param int $offset Current page offset.
	 * @param int $per_page Per page limit.
	 * @param int $limit Max number of results.
	 * @param string $cursor When saving, `progress.cursor` from the previous page.
	 * @return SearchResults|WP_Error Array containing `totals`, `progress`, and `results`
	 */
	public function get_search_results( Action\Action $action, int $offset, int $per_page, int $limit = 0, string $cursor = '' ) {
		$totals = new Totals();

		// Get total results
		$result = $totals->get_totals( $this->sources );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		if ( $action->changes_rows() ) {
			return $this->save_page( $action, $totals, $offset, $per_page, $cursor );
		}

		// Get the data
		$rows = $this->get_search_data( $offset, $per_page, $totals );
		if ( $rows instanceof WP_Error ) {
			return $rows;
		}

		// Convert it to Results, performing any action along the way
		$results = $this->convert_rows_to_results( $rows, $action );
		if ( $results instanceof WP_Error ) {
			return $results;
		}

		// Calculate the prev/next pages of results
		$previous = max( 0, $offset - $per_page );

		if ( $previous === $offset ) {
			$previous = false;
		}

		[$next, $results] = $this->get_next_results( $totals, $offset, $per_page, $limit, $results );

		return [
			'results' => array_values( $results ),
			'totals' => $totals->to_json(),
			'progress' => [
				'current' => $offset,
				'rows' => count( $results ),
				'previous' => $previous,
				'next' => $next,
			],
		];
	}

	/**
	 * Get the results and next position. For advanced searches this may be a smaller set if we have a limit value
	 *
	 * @param Totals $totals Totals.
	 * @param int    $offset Current page offset.
	 * @param int    $per_page Per page limit.
	 * @param int    $limit Max number of results.
	 * @param array<Result|false> $results Result array.
	 * @return array{0: int|false, 1: array<Result>}
	 */
	private function get_next_results( $totals, $offset, $per_page, $limit, $results ) {
		$next = $totals->get_next_page( $offset + $per_page );

		// We always go in $per_page groups, but we need to limit if we only need a few more to fill a result set
		if ( $limit > 0 && $limit < count( $results ) ) {
			$new_results = [];
			$new_offset = $offset;

			foreach ( $results as $result ) {
				if ( $result ) {
					$new_results[] = $result;
				}

				$new_offset++;

				if ( count( $new_results ) === $limit ) {
					break;
				}
			}

			$results = $new_results;
			$next = min( $new_offset, $next );
		} else {
			$results = array_filter(
				$results, fn( $item ) => $item !== false
			);
		}

		if ( $next === $offset ) {
			$next = false;
		}

		return [
			$next,
			$results,
		];
	}

	/**
	 * Change one page of rows. Saving changes which rows match, and can add rows, so pages can't be found by position.
	 * Instead the cursor remembers the last ID that was read, and the highest ID of each source when the run started,
	 * so rows created by the run are left alone.
	 *
	 * @param Action\Action $action Action, in save mode.
	 * @param Totals $totals Totals from before the save.
	 * @param int $offset Number of rows read by earlier pages.
	 * @param int $per_page Per page limit.
	 * @param string $cursor Cursor from the previous page, or empty to start.
	 * @return SearchResults|WP_Error
	 */
	private function save_page( Action\Action $action, Totals $totals, int $offset, int $per_page, string $cursor ) {
		$position = $this->get_cursor_position( $cursor, $offset );
		if ( $position instanceof WP_Error ) {
			return $position;
		}

		[ $source_pos, $last_id, $max_ids ] = $position;
		$rows = [];
		$remaining = $per_page;
		$source_count = count( $this->sources );

		while ( $source_pos < $source_count && $remaining > 0 ) {
			$found = $this->sources[ $source_pos ]->get_rows_after( $last_id, $max_ids[ $source_pos ], $remaining );
			if ( $found instanceof WP_Error ) {
				return $found;
			}

			if ( count( $found ) > 0 ) {
				$rows[] = [
					'source_pos' => $source_pos,
					'results' => $found,
				];
				$last_id = intval( array_values( $found[ count( $found ) - 1 ] )[0], 10 );
			}

			if ( count( $found ) < $remaining ) {
				++$source_pos;
				$last_id = 0;
			}

			$remaining -= count( $found );
		}

		$errors = [];
		$results = $this->convert_rows_to_results( $rows, $action, $errors );
		if ( $results instanceof WP_Error ) {
			return $results;
		}

		$progress = [
			'current' => $offset,
			'rows' => count( array_filter( $results ) ),
			'previous' => false,
			'next' => false,
		];

		if ( $source_pos < $source_count ) {
			$progress['next'] = $offset + $per_page - $remaining;
			$progress['cursor'] = $source_pos . ':' . $last_id . ':' . implode( ',', $max_ids );
		}

		$response = [
			'results' => [],
			'totals' => $totals->to_json(),
			'progress' => $progress,
		];

		if ( count( $errors ) > 0 ) {
			$response['errors'] = array_values( $errors );
		}

		return $response;
	}

	/**
	 * Read a save cursor
	 *
	 * @param string $cursor Cursor, or empty to start.
	 * @param int $offset Number of rows read by earlier pages.
	 * @return array{int, int, list<int>}|WP_Error Source position, last row ID, and the highest ID of each source
	 */
	private function get_cursor_position( string $cursor, int $offset ) {
		if ( $cursor === '' && $offset === 0 ) {
			$max_ids = [];

			foreach ( $this->sources as $source ) {
				$max_id = $source->get_max_row_id();
				if ( $max_id instanceof WP_Error ) {
					return $max_id;
				}

				$max_ids[] = $max_id;
			}

			return [ 0, 0, $max_ids ];
		}

		if ( preg_match( '/^(\d+):(\d+):(\d+(?:,\d+)*)$/', $cursor, $matches ) === 1 ) {
			$max_ids = array_map( 'intval', explode( ',', $matches[3] ) );

			if ( count( $max_ids ) === count( $this->sources ) ) {
				return [ intval( $matches[1], 10 ), intval( $matches[2], 10 ), $max_ids ];
			}
		}

		return new WP_Error( 'searchregex_cursor', __( 'To continue saving, send the cursor from the previous page.', 'search-regex' ), [ 'status' => 400 ] );
	}

	/**
	 * Get totals for source
	 *
	 * @param Totals        $totals Totals.
	 * @param Source\Source $source Source.
	 * @return integer
	 */
	protected function get_total_for_source( Totals $totals, Source\Source $source ) {
		return $totals->get_total_rows_for_source( $source->get_type() );
	}

	/**
	 * Get the match data for a search. We merge all result sets for all sources together, and then paginate across them.
	 *
	 * @param int $absolute_offset Absolute page offset across all sources (assuming they don't change).
	 * @param int $limit Page limit.
	 * @param Totals $totals Source totals.
	 * @return list<SearchResultData>|WP_Error Data array
	 */
	public function get_search_data( $absolute_offset, $limit, Totals $totals ) {
		$results = [];
		$current_offset = 0;
		$remaining_limit = $limit;

		// Go through each row and see if our $absolute_offset + $limit is within it's result set
		foreach ( $this->sources as $source_pos => $source ) {
			// Get total number of rows for this source
			$num_rows = $totals->get_matched_rows_for_source( $source->get_type() );

			// Are we within the correct result set?
			if ( $num_rows > 0 && $current_offset + $num_rows > $absolute_offset ) {
				// Adjust for the current source offset
				$source_offset = max( 0, $absolute_offset - $current_offset );

				// Read up to our remaining limit, or the remaining number of rows
				$source_limit = min( $remaining_limit, $num_rows - $source_offset );
				$source_results = $source->get_matched_rows( $source_offset, $source_limit );

				// Check for an error
				if ( $source_results instanceof WP_Error ) {
					return $source_results;
				}

				// Subtract the rows we've read from this source. There could be rows in another source to read
				$remaining_limit -= $source_limit;
				// The position after this source, which is where the next one starts
				$current_offset += $num_rows;

				// Append to merged set
				$results[] = [
					'source_pos' => $source_pos,
					'results' => $source_results,
				];

				if ( $remaining_limit <= 0 ) {
					break;
				}
			} else {
				// Move on to the next absolute offset
				$current_offset += $num_rows;
			}
		}

		return $results;
	}

	/**
	 * Convert database rows into Result objects
	 *
	 * @internal
	 * @param list<SearchResultData> $source_results Array of row data.
	 * @param Action\Action $action Action\Action object.
	 * @param array<int, SaveError> $errors Filled with the rows that could not be saved. These are not in the results.
	 * @return array<Result|false>|WP_Error Array of results
	 */
	public function convert_rows_to_results( $source_results, Action\Action $action, array &$errors = [] ) {
		$results = [];

		// Loop over the source results, extracting the source and results for that source
		foreach ( $source_results as $result ) {
			$source = $this->sources[ $result['source_pos'] ];
			$rows = $result['results'];

			// Loop over the results for the source
			foreach ( $rows as $row ) {
				$result = $this->convert_search_results( $action, $row, $source );

				if ( $result instanceof WP_Error ) {
					return $result;
				}

				if ( $result ) {
					if ( $action->should_save() ) {
						// A delete has already happened, and only needs checking
						$saved = $action instanceof Action\Type\Delete ? $action->take_error() : $this->save_changes( $result );

						// A row that cannot be saved does not stop the others
						if ( $saved instanceof WP_Error ) {
							$json = $result->to_json();
							$errors[] = [
								'row_id' => $json['row_id'],
								'source_name' => $json['source_name'],
								'title' => $json['title'],
								'message' => $saved->get_error_message(),
							];
							continue;
						}
					}
				}

				$results[] = $result;
			}
		}

		return $results;
	}

	/**
	 * Convert a database row into a Result, after performing any action
	 *
	 * @param Action\Action $action Action\Action.
	 * @param array<string, string> $row Data.
	 * @param Source\Source $source Source.
	 * @return Result|WP_Error|false
	 */
	private function convert_search_results( Action\Action $action, $row, $source ) {
		// Get the matches
		$matches = Filter\Filter::get_result_matches( $source, $row, $action );
		$row_id = intval( array_values( $row )[0], 10 );

		// The row doesn't match the filters, so it must not be changed
		if ( count( $matches ) === 0 && count( $source->get_filters() ) > 0 ) {
			return false;
		}

		// Only used to decide the matches, and not part of the row's data
		$row = array_filter( $row, fn( $key ) => strpos( $key, 'searchregex_match_' ) !== 0, ARRAY_FILTER_USE_KEY );

		// Perform the actions, if we are saving
		$matches = $action->perform( $row_id, $row, $source, $matches );
		if ( $matches instanceof WP_Error ) {
			return $matches;
		}

		if ( count( $matches ) > 0 ) {
			return new Result( $row_id, $source, $matches, $row );
		}

		if ( count( $source->get_filters() ) === 0 ) {
			// No filters - just return the row as-is
			return new Result( $row_id, $source, [], $row );
		}

		return false;
	}

	/**
	 * Perform an action on a single row, and save it. The action must be in save mode.
	 *
	 * @param int $row_id Row ID.
	 * @param Action\Action $action Action.
	 * @return bool|WP_Error True if saved, false if there was nothing to change, or WP_Error on error
	 */
	public function save_row( int $row_id, Action\Action $action ) {
		$rows = $this->sources[0]->get_row( $row_id );
		if ( $rows instanceof WP_Error ) {
			return $rows;
		}

		if ( count( $rows ) === 0 ) {
			return false;
		}

		$result = $this->convert_search_results( $action, $rows[0], $this->sources[0] );

		return $result instanceof Result ? $this->save_changes( $result ) : $result;
	}

	/**
	 * Save a set of changes on results.
	 *
	 * @param Result $result Result.
	 * @return boolean|WP_Error
	 */
	public function save_changes( Result $result ) {
		foreach ( $this->sources as $source ) {
			if ( $source->is_type( $result->get_source_type() ) ) {
				$updates = $result->get_updates();

				if ( count( $updates ) > 0 ) {
					return $source->save( $result->get_row_id(), $updates );
				}
			}
		}

		// No changes
		return false;
	}
}
