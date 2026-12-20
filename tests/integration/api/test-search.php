<?php

use SearchRegex\Match;
use SearchRegex\Context\Type;

class SearchApiTest extends SearchRegex_Api_Test {
	private function get_endpoints() {
		$search_args = [
			'searchPhrase' => 'cat',
			'source' => [ 'posts' ],
		];

		return [
			[ 'search', 'POST', $search_args ],
		];
	}

	public function testNoPermission() {
		$this->setUnauthorised();

		// None of these should work
		$this->check_endpoints( $this->get_endpoints() );
	}

	public function testAdminPermission() {
		// All of these should work
		$this->check_endpoints( $this->get_endpoints(), $this->get_endpoints() );
	}

	public static function provide_paged_searches() {
		return [
			'plain' => [ [], 25 ],
			'regex' => [ [ 'regex' ], 25 ],
			'page ending with a source' => [ [], 30 ],
		];
	}

	/**
	 * @dataProvider provide_paged_searches
	 */
	public function testEveryRowOfThreeSourcesIsReturnedOnce( $flags, $per_page ) {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta}" );
		$wpdb->query( "DELETE FROM {$wpdb->comments}" );
		$this->setNonce();

		$expected = [];
		foreach ( $this->factory->post->create_many( 30, [ 'post_title' => 'zebra' ] ) as $post_id ) {
			$expected[] = 'posts ' . $post_id;
			$expected[] = 'comment ' . $this->factory->comment->create( [ 'comment_post_ID' => $post_id, 'comment_content' => 'zebra' ] );
			$expected[] = 'post-meta ' . add_post_meta( $post_id, 'animal', 'zebra' );
		}

		$found = [];
		$page = 0;
		for ( $requests = 0; $page !== false && $requests < 20; $requests++ ) {
			$result = $this->callApi(
				'search', [
					'source' => [ 'posts', 'comment', 'post-meta' ],
					'searchPhrase' => 'zebra',
					'searchFlags' => $flags,
					'page' => $page,
					'perPage' => $per_page,
				], 'POST'
			);
			$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );

			foreach ( $result->data['results'] as $row ) {
				$found[] = $row['source_type'] . ' ' . $row['row_id'];
			}

			$page = $result->data['progress']['next'];
		}

		sort( $expected );
		sort( $found );
		$this->assertSame( $expected, $found );
	}
}
