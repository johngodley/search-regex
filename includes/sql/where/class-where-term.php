<?php

namespace SearchRegex\Sql\Where;

use SearchRegex\Sql;

/**
 * WHERE for posts that have, or do not have, any of a set of terms.
 *
 * This is a subquery rather than a join: a join returns a row for every term, so each condition would be tested against a
 * single term instead of all of the post's terms.
 */
class Where_Term extends Where {
	/**
	 * Taxonomy the terms belong to
	 *
	 * @readonly
	 */
	private string $taxonomy;

	/**
	 * Constructor
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param list<string|int> $term_ids Term IDs.
	 * @param 'include'|'exclude' $logic Match posts with any of the terms, or with none of them.
	 */
	public function __construct( string $taxonomy, array $term_ids, string $logic ) {
		global $wpdb;

		parent::__construct(
			new Sql\Select\Select( Sql\Value::table( $wpdb->posts ), Sql\Value::column( 'ID' ) ),
			$logic === 'exclude' ? 'NOT EXISTS' : 'EXISTS',
			$term_ids
		);

		$this->taxonomy = $taxonomy;
	}

	public function get_as_sql() {
		global $wpdb;

		return sprintf(
			'%s (SELECT 1 FROM %sterm_relationships AS tr INNER JOIN %sterm_taxonomy AS tt ON tt.term_taxonomy_id=tr.term_taxonomy_id WHERE tr.object_id=%s.ID AND tt.taxonomy=%s AND tt.term_id IN %s)',
			$this->logic,
			$wpdb->prefix,
			$wpdb->prefix,
			$wpdb->posts,
			$wpdb->prepare( '%s', $this->taxonomy ),
			$this->get_value()
		);
	}

	public function get_value() {
		return '(' . implode( ', ', array_map( 'intval', (array) $this->value ) ) . ')';
	}
}
