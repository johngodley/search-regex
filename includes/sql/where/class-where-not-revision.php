<?php

namespace SearchRegex\Sql\Where;

use SearchRegex\Source;
use SearchRegex\Sql;

/**
 * WHERE for rows that are not a post revision, or do not belong to one
 */
class Where_Not_Revision extends Where {
	/**
	 * Constructor
	 *
	 * @param Source\Source $source A posts or post meta source.
	 */
	public function __construct( Source\Source $source ) {
		$is_post = $source instanceof Source\Core\Post;

		parent::__construct(
			new Sql\Select\Select( Sql\Value::table( $source->get_table_name() ), Sql\Value::column( $is_post ? 'post_type' : 'post_id' ) ),
			$is_post ? '!=' : 'NOT IN',
			'revision'
		);
	}

	public function get_value() {
		global $wpdb;

		$value = parent::get_value();

		return $this->logic === 'NOT IN' ? "(SELECT ID FROM {$wpdb->posts} WHERE post_type = {$value})" : $value;
	}
}
