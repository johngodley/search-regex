<?php

namespace SearchRegex\Sql\Join;

use SearchRegex\Sql;
use WP_Error;

/**
 * Terms of a post. This adds no FROM or WHERE, as matching is done with Sql\Where\Where_Term
 */
class Term extends Join {
	/**
	 * Constructor
	 *
	 * @param string $term_type Type of taxonomy.
	 */
	public function __construct( $term_type ) {
		$this->column = $term_type;
	}

	public function get_select() {
		// A placeholder, replaced with the term IDs when the row is read
		return new Sql\Select\Select( Sql\Value::table( '' ), Sql\Value::column( '0' ), Sql\Value::column( $this->column ) );
	}

	public function get_join_column() {
		return 'tt.term_id';
	}

	public function get_join_value( $value ) {
		$term = get_term( intval( $value, 10 ) );
		if ( $term instanceof WP_Error ) {
			return "$value";
		}

		if ( is_object( $term ) && $term->taxonomy === $this->column ) {
			return $term->name;
		}

		// @phpstan-ignore cast.useless
		return (string) $value;
	}

	/**
	 * Get all term values
	 *
	 * @param integer $row_id Row ID.
	 * @return integer[]
	 */
	public function get_all_values( $row_id ) {
		$terms = wp_get_post_terms( $row_id, $this->column, [ 'fields' => 'ids' ] );

		if ( is_wp_error( $terms ) ) {
			return [];
		}

		return $terms;
	}

	public function get_table() {
		return '';
	}

	/**
	 * Get the value
	 *
	 * @param integer $row_id Row ID.
	 * @param string  $type Term type.
	 * @param string  $seperator How to seperate the terms.
	 * @return string
	 */
	public function get_value( $row_id, $type, $seperator ) {
		$terms = wp_get_post_terms( $row_id, $this->column, [ 'fields' => 'all' ] );
		if ( $terms instanceof WP_Error ) {
			return '';
		}

		$group = array_map(
			function ( $term ) use ( $type ) {
				if ( $type === 'slug' ) {
					  return $term->slug;
				}

				if ( $type === 'url' ) {
					$link = get_term_link( $term );
					if ( is_wp_error( $link ) ) {
						return '';
					}
					return $link;
				}

				if ( $type === 'link' ) {
					$link = get_term_link( $term );
					if ( $link instanceof WP_Error ) {
						return '';
					}

					return '<a href="' . esc_url( $link ) . '">' . $term->name . '</a>';
				}

				if ( $type === 'description' ) {
					return $term->description;
				}

				return $term->name;
			}, $terms
		);

		return implode( $seperator, $group );
	}
}
