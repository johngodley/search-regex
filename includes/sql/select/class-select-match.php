<?php

namespace SearchRegex\Sql\Select;

use SearchRegex\Sql;

/**
 * SQL SELECT for whether a row meets the conditions of a query
 */
class Select_Match extends Select {
	/**
	 * Query holding the conditions
	 *
	 * @readonly
	 */
	private Sql\Query $query;

	/**
	 * Constructor
	 *
	 * @param string $alias Column name of the result.
	 * @param Sql\Query $query Query holding the conditions.
	 */
	public function __construct( string $alias, Sql\Query $query ) {
		parent::__construct( Sql\Value::table( '' ), Sql\Value::column( $alias ) );

		$this->query = $query;
	}

	public function get_as_sql() {
		$joins = $this->query->get_joins();

		// The same column names as a WHERE would use
		$modifier = new Sql\Modifier\Modifier();
		$condition = '(' . implode( ' AND ', $modifier->get_where( $this->query->get_where(), $joins ) ) . ')';

		foreach ( $joins as $join ) {
			if ( $join instanceof Sql\Join\Meta ) {
				$condition = $join->get_exists_sql( $condition );
				break;
			}
		}

		return $condition . ' AS ' . $this->column;
	}
}
