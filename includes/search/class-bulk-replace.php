<?php

namespace SearchRegex\Search;

use SearchRegex\Context;
use SearchRegex\Source;
use WP_Error;

/**
 * Replace every match in a single source.
 *
 * All of the matching rows are found before anything is changed. Replacing a row can stop it matching, which would move
 * the remaining rows to a different page and cause some to be missed, or a new match to be replaced twice.
 *
 * @phpstan-type FailedRow array{row_id: int, message: string}
 * @phpstan-type ReplaceResult array{replaced: int, failed: list<FailedRow>}
 */
class Bulk_Replace {
	/**
	 * Search parameters, as used by `Request`
	 *
	 * @var array<string, mixed>
	 */
	private array $params;

	/**
	 * Number of rows to look at in one go
	 */
	private int $per_page;

	/**
	 * Highest row ID before anything was changed, or null until rows are first looked for. Replacing can add rows, such as
	 * post revisions, and these must be left alone.
	 */
	private ?int $max_row_id = null;

	/**
	 * Constructor
	 *
	 * @param string $source Source name.
	 * @param string $search Search phrase.
	 * @param string $replacement Replacement.
	 * @param string[] $flags Search flags.
	 * @param int $per_page Number of rows to look at in one go.
	 * @param bool $exclude_revisions Leave out post revisions and their meta data.
	 */
	public function __construct( string $source, string $search, string $replacement, array $flags, int $per_page = 200, bool $exclude_revisions = false ) {
		$this->per_page = max( 1, $per_page );
		$this->params = [
			'source' => [ $source ],
			'searchPhrase' => $search,
			'searchFlags' => $flags,
			'replacement' => $replacement,
			'action' => 'replace',
			'excludeRevisions' => $exclude_revisions,
		];
	}

	/**
	 * Find matching rows, with a preview of the replacement. Nothing is changed.
	 *
	 * @param int $limit Maximum number of rows to return, or 0 for all of them. With a limit only rows that would change
	 *                   are returned, so that rows which can't be replaced don't use it up.
	 * @param array<int, true> $skip Row IDs, as keys, to leave out.
	 * @param bool $include_unchanged With a limit, also return rows that match but would not change.
	 * @return list<Result>|WP_Error
	 */
	public function find( int $limit = 0, array $skip = [], bool $include_unchanged = false ) {
		[ $search, $action ] = Request::create( $this->params );
		$found = [];
		$page = 0;

		if ( $this->max_row_id === null ) {
			$max_row_id = Source\Manager::get( $this->params['source'], [] )[0]->get_max_row_id();
			if ( $max_row_id instanceof WP_Error ) {
				return $max_row_id;
			}

			$this->max_row_id = $max_row_id;
		}

		while ( $page !== false ) {
			$results = $search->get_search_results( $action, $page, $this->per_page );
			if ( $results instanceof WP_Error ) {
				return $results;
			}

			foreach ( $results['results'] as $result ) {
				if ( $result->get_row_id() > $this->max_row_id || isset( $skip[ $result->get_row_id() ] ) ) {
					continue;
				}

				if ( $limit > 0 && ! $include_unchanged && ! self::has_replacement( $result ) ) {
					continue;
				}

				$found[] = $result;

				if ( count( $found ) === $limit ) {
					return $found;
				}
			}

			$page = $results['progress']['next'];
		}

		return $found;
	}

	/**
	 * Would replacing change this row? Serialized values are matched but never changed.
	 *
	 * @param Result $row Row from `find()`.
	 * @return bool
	 */
	public static function has_replacement( Result $row ): bool {
		foreach ( $row->get_columns() as $column ) {
			foreach ( $column->get_contexts() as $context ) {
				if ( $context instanceof Context\Type\Text ) {
					foreach ( $context->get_matches() as $match ) {
						if ( $match->get_replacement() !== null && $match->get_replacement() !== $match->get_matched_text() ) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * Replace the matches in a set of rows. A row that cannot be saved does not stop the others.
	 *
	 * @param int[] $row_ids Row IDs.
	 * @return ReplaceResult
	 */
	public function replace( array $row_ids ) {
		[ $search, $action ] = Request::create( array_merge( $this->params, [ 'save' => true ] ) );
		$replaced = 0;
		$failed = [];

		foreach ( $row_ids as $row_id ) {
			$saved = $search->save_row( $row_id, $action );

			if ( $saved instanceof WP_Error ) {
				$failed[] = [
					'row_id' => $row_id,
					'message' => $saved->get_error_message(),
				];
			} elseif ( $saved ) {
				$replaced++;
			}
		}

		return [
			'replaced' => $replaced,
			'failed' => $failed,
		];
	}
}
