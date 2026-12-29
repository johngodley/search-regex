<?php

use SearchRegex\Search;
use SearchRegex\Action;
use SearchRegex\Source;
use SearchRegex\Schema;
use SearchRegex\Filter;

/**
 * Conditions ORed with a regular expression, which is checked in PHP, not by the database
 */
class RegexOrSearchTest extends SearchRegex_Api_Test {
	/**
	 * @var array<string, int>
	 */
	private array $posts = [];

	private int $tag;

	public function setUp() : void {
		global $wpdb;

		parent::setUp();

		// Rolled back after each test
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );

		$this->tag = self::factory()->term->create( [ 'taxonomy' => 'post_tag' ] );
		$author = self::factory()->user->create();

		foreach ( [ 'regex', 'other', 'neither' ] as $title ) {
			$this->posts[ $title ] = self::factory()->post->create(
				[
					'post_title' => $title,
					'post_author' => $title === 'other' ? $author : 0,
					'post_date' => $title === 'other' ? '2001-01-01 00:00:00' : '2020-01-01 00:00:00',
				]
			);
		}

		wp_set_object_terms( $this->posts['other'], [ $this->tag ], 'post_tag' );
		add_post_meta( $this->posts['other'], 'Colour', 'red' );
		add_post_meta( $this->posts['neither'], 'Colour', 'blue' );
		add_post_meta( $this->posts['neither'], 'size', 'red' );
	}

	/**
	 * Check a search returns the expected posts. Each filter is ANDed, and the conditions within a filter are ORed
	 */
	private function assertFinds( array $expected, array ...$filters ) : void {
		$schema = new Schema\Schema( Source\Manager::get_schema( [ 'posts' ] ) );
		$json = array_map( fn( $items ) => [ 'type' => 'posts', 'items' => $items ], $filters );
		$search = new Search\Search( Source\Manager::get( [ 'posts' ], Filter\Filter::create( $json, $schema ) ) );
		$results = $search->get_search_results( Action\Action::create( 'nothing', [], $schema ), 0, 50 );

		$this->assertSame( $expected, array_map( fn( $result ) => get_post( $result->to_json()['row_id'] )->post_title, $results['results'] ) );
	}

	private function regex() : array {
		return [ 'column' => 'post_title', 'logic' => 'contains', 'value' => '^reg', 'flags' => [ 'regex' ] ];
	}

	private function assertAlternative( array $expected, array $condition ) : void {
		$this->assertFinds( $expected, [ $this->regex(), $condition ] );
	}

	public function testString() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'post_title', 'logic' => 'equals', 'value' => 'other' ] );
	}

	public function testInteger() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => $this->posts['other'] ] );
	}

	public function testDate() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'post_date', 'logic' => 'less', 'startValue' => '2010-01-01' ] );
	}

	public function testTag() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'post_tag', 'logic' => 'include', 'values' => [ $this->tag ] ] );
	}

	public function testMetaNeedsKeyAndValueOnTheSameItem() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'meta', 'key' => 'colour', 'value' => 'RED' ] );
	}

	public function testHasAuthor() {
		$this->assertAlternative( [ 'regex', 'other' ], [ 'column' => 'post_author', 'logic' => 'has' ] );
	}

	public function testHasNoAuthor() {
		$this->assertFinds(
			[ 'regex', 'neither' ],
			[ [ 'column' => 'post_title', 'logic' => 'contains', 'value' => '^nothing', 'flags' => [ 'regex' ] ], [ 'column' => 'post_author', 'logic' => 'hasnot' ] ]
		);
	}

	public function testOtherFiltersStillApply() {
		$this->assertFinds(
			[ 'other' ],
			[ $this->regex(), [ 'column' => 'post_title', 'logic' => 'equals', 'value' => 'other' ] ],
			[ [ 'column' => 'post_tag', 'logic' => 'include', 'values' => [ $this->tag ] ] ]
		);
	}
}
