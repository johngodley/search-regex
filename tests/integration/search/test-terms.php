<?php

use SearchRegex\Search;
use SearchRegex\Action;
use SearchRegex\Source;
use SearchRegex\Schema;
use SearchRegex\Filter;

class TermSearchTest extends SearchRegex_Api_Test {
	/**
	 * Term IDs by name
	 *
	 * @var array<string, int>
	 */
	private array $terms = [];

	public function setUp() : void {
		global $wpdb;

		parent::setUp();

		// Rolled back after each test
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );

		// Put term_id and term_taxonomy_id out of step, as happens on sites with split or imported terms
		$wpdb->insert( $wpdb->terms, [ 'name' => 'gap', 'slug' => 'gap' ] );

		foreach ( [ 'A', 'B' ] as $name ) {
			$this->terms[ $name ] = self::factory()->term->create( [ 'taxonomy' => 'post_tag', 'name' => $name ] );
		}

		foreach ( [ 'C1', 'C2' ] as $name ) {
			$this->terms[ $name ] = self::factory()->term->create( [ 'taxonomy' => 'category', 'name' => $name ] );
		}

		$posts = [
			'none' => [],
			'cat' => [ 'C1' ],
			'A' => [ 'A' ],
			'B' => [ 'B' ],
			'AB' => [ 'A', 'B' ],
			'A+cat' => [ 'A', 'C1' ],
			'B+cat' => [ 'B', 'C1' ],
			'2cats' => [ 'C1', 'C2' ],
		];

		foreach ( $posts as $title => $names ) {
			$id = self::factory()->post->create( [ 'post_title' => $title ] );

			foreach ( [ 'post_tag' => [ 'A', 'B' ], 'category' => [ 'C1', 'C2' ] ] as $taxonomy => $available ) {
				$ids = array_map( fn( $name ) => $this->terms[ $name ], array_intersect( $names, $available ) );
				wp_set_object_terms( $id, array_values( $ids ), $taxonomy );
			}
		}
	}

	private function tag( string $logic, string ...$names ) : array {
		return [ 'column' => 'post_tag', 'logic' => $logic, 'values' => array_map( fn( $name ) => $this->terms[ $name ], $names ) ];
	}

	private function category( string $logic, string ...$names ) : array {
		return [ 'column' => 'category', 'logic' => $logic, 'values' => array_map( fn( $name ) => $this->terms[ $name ], $names ) ];
	}

	/**
	 * Check a search returns the expected posts. Each filter is ANDed, and the conditions within a filter are ORed
	 */
	private function assertFinds( array $expected, array ...$filters ) : void {
		$schema = new Schema\Schema( Source\Manager::get_schema( [ 'posts' ] ) );
		$json = array_map( fn( $items ) => [ 'type' => 'posts', 'items' => $items ], $filters );
		$sources = Source\Manager::get( [ 'posts' ], Filter\Filter::create( $json, $schema ) );
		$search = new Search\Search( $sources );
		$results = $search->get_search_results( Action\Action::create( 'nothing', [], $schema ), 0, 50 );

		$titles = array_map( fn( $result ) => get_post( $result->to_json()['row_id'] )->post_title, $results['results'] );

		$this->assertSame( $expected, $titles );

		// A regular expression is matched in PHP, so the database can't say how many rows match
		if ( ! $this->has_regex( $filters ) ) {
			$this->assertSame( count( $expected ), $results['totals']['matched_rows'] );
		}
	}

	private function has_regex( array $filters ) : bool {
		foreach ( array_merge( ...$filters ) as $item ) {
			if ( in_array( 'regex', $item['flags'] ?? [], true ) ) {
				return true;
			}
		}

		return false;
	}

	public function testIncludeTag() {
		$this->assertFinds( [ 'A', 'AB', 'A+cat' ], [ $this->tag( 'include', 'A' ) ] );
	}

	public function testIncludeAnyCategoryCountsEachPostOnce() {
		$this->assertFinds( [ 'cat', 'A+cat', 'B+cat', '2cats' ], [ $this->category( 'include', 'C1', 'C2' ) ] );
	}

	public function testExcludeTag() {
		$this->assertFinds( [ 'none', 'cat', 'B', 'B+cat', '2cats' ], [ $this->tag( 'exclude', 'A' ) ] );
	}

	public function testExcludeSeveralTags() {
		$this->assertFinds( [ 'none', 'cat', '2cats' ], [ $this->tag( 'exclude', 'A', 'B' ) ] );
	}

	public function testExcludeCategory() {
		$this->assertFinds( [ 'none', 'A', 'B', 'AB' ], [ $this->category( 'exclude', 'C1' ) ] );
	}

	public function testIncludeCategoryAndExcludeTag() {
		$this->assertFinds( [ 'cat', 'B+cat', '2cats' ], [ $this->category( 'include', 'C1' ) ], [ $this->tag( 'exclude', 'A' ) ] );
	}

	public function testIncludeCategoryAndTag() {
		$this->assertFinds( [ 'A+cat' ], [ $this->category( 'include', 'C1' ) ], [ $this->tag( 'include', 'A' ) ] );
	}

	public function testIncludeCategoryOrTag() {
		$this->assertFinds( [ 'cat', 'B', 'AB', 'A+cat', 'B+cat', '2cats' ], [ $this->category( 'include', 'C1' ), $this->tag( 'include', 'B' ) ] );
	}

	public function testExcludeTagWhenMatchingInPhp() {
		$title = [ 'column' => 'post_title', 'logic' => 'contains', 'value' => 'nothing', 'flags' => [ 'regex' ] ];

		$this->assertFinds( [ 'none', 'cat', 'B', 'B+cat', '2cats' ], [ $title, $this->tag( 'exclude', 'A' ) ] );
	}
}
