<?php

namespace SearchRegex\Search;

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
	 * Constructor
	 *
	 * @param string $source Source name.
	 * @param string $search Search phrase.
	 * @param string $replacement Replacement.
	 * @param string[] $flags Search flags.
	 * @param int $per_page Number of rows to look at in one go.
	 */
	public function __construct( string $source, string $search, string $replacement, array $flags, int $per_page = 200 ) {
		$this->per_page = max( 1, $per_page );
		$this->params = [
			'source' => [ $source ],
			'searchPhrase' => $search,
			'searchFlags' => $flags,
			'replacement' => $replacement,
			'action' => 'replace',
		];
	}

	/**
	 * Find matching rows, with a preview of the replacement. Nothing is changed.
	 *
	 * @param int $limit Maximum number of rows to return, or 0 for all of them.
	 * @return list<Result>|WP_Error
	 */
	public function find( int $limit = 0 ) {
		[ $search, $action ] = Request::create( $this->params );
		$found = [];
		$page = 0;

		while ( $page !== false ) {
			$results = $search->get_search_results( $action, $page, $this->per_page );
			if ( $results instanceof WP_Error ) {
				return $results;
			}

			foreach ( $results['results'] as $result ) {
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
