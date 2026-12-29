<?php

/**
 * Conditions on whether the post or comment that a column refers to exists
 */
class HasSearchTest extends SearchRegex_Api_Test {
	public function setUp() : void {
		global $wpdb;

		parent::setUp();

		// Rolled back after each test
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$wpdb->query( "DELETE FROM {$wpdb->comments}" );
		$wpdb->query( "DELETE FROM {$wpdb->commentmeta}" );

		$this->setNetworkAdmin();
	}

	/**
	 * Check a condition returns the rows, and that each one still has its own value for the column
	 *
	 * @param array<int, int> $expected Row ID => column value.
	 */
	private function assertFinds( array $expected, string $source, string $column, string $logic ) : void {
		$response = $this->callApi(
			'search',
			[
				'source' => [ $source ],
				'filters' => [
					[
						'type' => $source,
						'items' => [
							[
								'column' => $column,
								'logic' => $logic,
							],
						],
					],
				],
			],
			'POST'
		);

		$this->assertEquals( 200, $response->status, wp_json_encode( $response->data ) );

		$found = [];
		foreach ( $response->data['results'] as $result ) {
			foreach ( $result['columns'] as $result_column ) {
				if ( $result_column['column_id'] === $column ) {
					$found[ $result['row_id'] ] = (int) $result_column['contexts'][0]['value'];
				}
			}
		}

		$this->assertSame( $expected, $found );
		$this->assertSame( count( $expected ), $response->data['totals']['matched_rows'] );
	}

	public function testPostParent() {
		$parent = self::factory()->post->create();
		$child = self::factory()->post->create( [ 'post_parent' => $parent ] );
		$orphan = self::factory()->post->create( [ 'post_parent' => 999999 ] );

		$this->assertFinds( [ $child => $parent ], 'posts', 'post_parent', 'has' );
		$this->assertFinds(
			[
				$parent => 0,
				$orphan => 999999,
			],
			'posts',
			'post_parent',
			'hasnot'
		);
	}

	public function testCommentMetaComment() {
		$comment = self::factory()->comment->create();
		$owned = add_metadata( 'comment', $comment, 'colour', 'red' );
		$orphan = add_metadata( 'comment', 999999, 'colour', 'blue' );

		$this->assertFinds( [ $owned => $comment ], 'comment-meta', 'comment_id', 'has' );
		$this->assertFinds( [ $orphan => 999999 ], 'comment-meta', 'comment_id', 'hasnot' );
	}
}
