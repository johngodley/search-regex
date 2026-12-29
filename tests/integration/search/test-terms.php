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

	private function filters_json( array $filters ) : array {
		return array_map( fn( $items ) => [ 'type' => 'posts', 'items' => $items ], $filters );
	}

	/**
	 * Perform a search. Each filter is ANDed, and the conditions within a filter are ORed
	 */
	private function search( array $filters ) : array {
		$schema = new Schema\Schema( Source\Manager::get_schema( [ 'posts' ] ) );
		$sources = Source\Manager::get( [ 'posts' ], Filter\Filter::create( $this->filters_json( $filters ), $schema ) );
		$search = new Search\Search( $sources );

		return $search->get_search_results( Action\Action::create( 'nothing', [], $schema ), 0, 50 );
	}

	/**
	 * Check a search returns the expected posts
	 */
	private function assertFinds( array $expected, array ...$filters ) : void {
		$results = $this->search( $filters );
		$titles = array_map( fn( $result ) => get_post( $result->to_json()['row_id'] )->post_title, $results['results'] );

		$this->assertSame( $expected, $titles );
		$this->assertSame( count( $expected ), $results['totals']['matched_rows'] );
	}

	/**
	 * Get what a search shows in a column of a post
	 */
	private function get_contexts( string $title, string $column_id, array ...$filters ) : array {
		foreach ( $this->search( $filters )['results'] as $result ) {
			$json = $result->to_json();

			if ( get_post( $json['row_id'] )->post_title !== $title ) {
				continue;
			}

			foreach ( $json['columns'] as $column ) {
				if ( $column['column_id'] === $column_id ) {
					return $column['contexts'];
				}
			}
		}

		$this->fail( "No $column_id column for $title" );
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

	public function testExcludedTagIsNotHighlightedWhenPostMatchesAnotherCondition() {
		$title = [ 'column' => 'post_title', 'logic' => 'contains', 'value' => 'AB' ];
		$contexts = $this->get_contexts( 'AB', 'post_tag', [ $title, $this->tag( 'exclude', 'A' ) ] );

		$this->assertSame( [ 'value', 'value' ], array_column( $contexts, 'type' ) );
	}

	public function testPostWithoutTagsShowsAsEmpty() {
		$contexts = $this->get_contexts( 'none', 'post_tag', [ $this->tag( 'exclude', 'A' ) ] );

		$this->assertSame( [ 'empty' ], array_column( $contexts, 'type' ) );
	}

	public function testPostWithoutTagsShowsAsEmptyOnceForSeveralConditions() {
		$include = $this->tag( 'include', 'A' );
		$exclude = $this->tag( 'exclude', 'B' );

		foreach ( [ [ $include, $exclude ], [ $exclude, $include ] ] as $filter ) {
			$contexts = $this->get_contexts( 'none', 'post_tag', $filter );

			$this->assertSame( [ 'empty' ], array_column( $contexts, 'type' ) );
		}
	}

	public function testAddTagToPostWithoutTagsFoundByExclude() {
		$this->setNonce();

		$filter = [ $this->tag( 'exclude', 'A' ) ];
		$contexts = $this->get_contexts( 'none', 'post_tag', $filter );
		$post_id = get_posts( [ 'title' => 'none', 'fields' => 'ids' ] )[0];

		// The row editor starts with every value that isn't empty, and adds the chosen one
		$values = array_column( array_filter( $contexts, fn( $context ) => $context['type'] !== 'empty' ), 'value' );
		$values[] = $this->terms['B'];

		$response = $this->callApi(
			'source/posts/row/' . $post_id,
			[
				'source' => [ 'posts' ],
				'filters' => $this->filters_json( [ $filter ] ),
				'replacement' => [
					'source' => 'posts',
					'column' => 'post_tag',
					'operation' => 'replace',
					'values' => $values,
				],
			],
			'POST'
		);

		$this->assertEquals( 200, $response->status, wp_json_encode( $response->data ) );
		$this->assertSame( [ $this->terms['B'] ], wp_get_post_terms( $post_id, 'post_tag', [ 'fields' => 'ids' ] ) );
	}
}
