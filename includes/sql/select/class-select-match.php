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
		$condition = $this->hide_from( '(' . implode( ' AND ', $modifier->get_where( $this->query->get_where(), $joins ) ) . ')' );

		foreach ( $joins as $join ) {
			if ( $join instanceof Sql\Join\Meta ) {
				$condition = $join->get_exists_sql( $condition );
				break;
			}
		}

		return $condition . ' AS ' . $this->column;
	}

	/**
	 * Split any "from" inside a string. For a query with non-ASCII characters WordPress takes the word after the first FROM
	 * to be the table name, and this comes before the real one. MySQL joins the parts of a split string back together
	 *
	 * @param string $sql SQL condition.
	 * @return string
	 */
	private function hide_from( string $sql ): string {
		return (string) preg_replace_callback(
			"/'(?:[^'\\\\]|\\\\.)*+'/s",
			fn( $string ) => (string) preg_replace( '/f(?=rom)/i', "$0' '", $string[0] ),
			$sql
		);
	}
}
