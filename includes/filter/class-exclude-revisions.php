<?php

namespace SearchRegex\Filter;

use SearchRegex\Source;
use SearchRegex\Action;
use SearchRegex\Sql;

/**
 * Leaves out post revisions, and the meta data that belongs to them. This only restricts which rows are read, and never
 * adds a match, so it must come after the filters that do.
 */
class Exclude_Revisions extends Filter {
	/**
	 * Constructor
	 *
	 * @phpstan-ignore constructor.missingParentCall
	 */
	public function __construct() {
	}

	public function is_for_source( $source ) {
		return Source\Manager::is_source_of_class( $source, Source\Core\Post::class ) || Source\Manager::is_source_of_class( $source, Source\Core\Post_Meta::class );
	}

	public function get_matching_filter( array $existing, Source\Source $source, array $row, Action\Action $action ) {
		return $existing;
	}

	public function get_query( Source\Source $source ) {
		$query = new Sql\Query();
		$query->add_where( new Sql\Where\Where_Not_Revision( $source ) );

		return $query;
	}
}
