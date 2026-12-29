<?php

namespace SearchRegex\Sql\Modifier;

use SearchRegex\Sql;

/**
 * Only SELECT the row ID of a query
 */
class Select_Id extends Modifier {
	/**
	 * Column to select
	 *
	 * @readonly
	 */
	private string $column;

	/**
	 * Constructor
	 *
	 * @param Sql\Value $table Table name.
	 * @param Sql\Value $table_id Table ID.
	 */
	public function __construct( Sql\Value $table, Sql\Value $table_id ) {
		$this->column = $table->get_value() . '.' . $table_id->get_value();
	}

	public function get_select( array $select, array $joins ) {
		return [ $this->column ];
	}
}
