<?php

/**
 * Exported data must be the same as the original data when it is read by something else
 */
class ExportFormatTest extends SearchRegex_Api_Test {
	const CONTENT = "zebra width:100% 'single' \"double\" back\\slash \\\" %s\nsecond line";

	private function export( string $content, string $format ) {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$this->setNonce();

		// Create directly so the content is not changed by WordPress
		$id = $this->factory->post->create( [ 'post_title' => 'title', 'post_name' => 'name', 'post_excerpt' => 'x' ] );
		$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ] );

		$result = $this->callApi(
			'search',
			[
				'source' => [ 'posts' ],
				'action' => 'export',
				'actionOption' => [ 'format' => $format, 'selectedOnly' => true ],
				'filters' => [ [ 'type' => 'posts', 'items' => [ [ 'column' => 'post_content', 'logic' => 'contains', 'value' => 'zebra' ] ] ] ],
				'save' => true,
			],
			'POST'
		);
		$this->assertSame( 200, $result->status );
		$this->assertCount( 1, $result->data['results'] );

		return $result->data['results'][0];
	}

	public function testCsvKeepsValueInOneCell() {
		foreach ( [ self::CONTENT, 'zebra\\",=1+1,"' ] as $content ) {
			// An empty escape is how other programs read a CSV
			$this->assertSame( [ $content ], str_getcsv( $this->export( $content, 'csv' ), ',', '"', '' ) );
		}
	}

	public function testSqlRestoresValue() {
		global $wpdb;

		$sql = $this->export( self::CONTENT, 'sql' );
		$this->assertStringContainsString( 'width:100%', $sql );

		// Run the SQL without wpdb, as that would hide any placeholders
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		mysqli_query( $wpdb->dbh, "SET SESSION sql_mode=''" );
		$this->assertTrue( mysqli_query( $wpdb->dbh, $sql ), $sql );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode=%s', $mode ) );

		$this->assertSame( self::CONTENT, $wpdb->get_var( "SELECT post_content FROM {$wpdb->posts}" ) );
	}

	private function export_all( string $source, array $options = [], array $search = [] ) {
		$this->setNonce();
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$result = $this->callApi( 'search', array_merge( [ 'source' => [ $source ], 'action' => 'export', 'actionOption' => array_merge( [ 'format' => 'sql' ], $options ), 'save' => true ], $search ), 'POST' );
		$this->assertSame( 200, $result->status );

		return $result->data['results'];
	}

	public static function provide_sources() {
		return [ [ 'posts' ], [ 'comment' ], [ 'user' ], [ 'options' ], [ 'terms' ], [ 'post-meta' ], [ 'comment-meta' ], [ 'user-meta' ] ];
	}

	/**
	 * @dataProvider provide_sources
	 */
	public function testSqlOnlyContainsTableColumns( $source ) {
		global $wpdb;

		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'key', 'value' );
		$comment_id = $this->factory->comment->create( [ 'comment_post_ID' => $post_id ] );
		add_comment_meta( $comment_id, 'key', 'value' );

		$sql = $this->export_all( $source );

		$this->assertNotEmpty( $sql );
		$this->assertSame( 1, preg_match( '/^INSERT INTO (\S+) \((.*?)\) VALUES/', $sql[0], $matches ), $sql[0] );
		$this->assertSame( [], array_diff( explode( ', ', $matches[2] ), $wpdb->get_col( "DESCRIBE {$matches[1]}" ) ) );
	}

	public function testSqlLeavesOutRowsWithNoTableColumns() {
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'key', 'value' );
		$filter = [ 'type' => 'posts', 'items' => [ [ 'column' => 'meta', 'key' => 'key', 'keyLogic' => 'equals' ] ] ];

		$this->assertSame( [], $this->export_all( 'posts', [ 'selectedOnly' => true ], [ 'filters' => [ $filter ] ] ) );
	}

	public function testPostPasswordIsNeverReturned() {
		$this->factory->post->create( [ 'post_password' => 'hunter2secret' ] );
		$filter = [ 'type' => 'posts', 'items' => [ [ 'column' => 'post_password', 'logic' => 'include', 'values' => [ 'password' ] ] ] ];

		foreach ( [ 'json', 'csv', 'sql' ] as $format ) {
			foreach ( [ [], [ 'filters' => [ $filter ] ] ] as $search ) {
				$results = $this->export_all( 'posts', [ 'format' => $format ], $search );

				$this->assertNotEmpty( $results, $format );
				$this->assertStringNotContainsString( 'hunter2secret', wp_json_encode( $results ), $format );
			}
		}

		$result = $this->callApi(
			'search',
			[
				'source' => [ 'posts' ],
				'action' => 'nothing',
				'view' => [ 'posts__post_password' ],
				'filters' => [ $filter ],
				'page' => 0,
				'perPage' => 25,
			],
			'POST'
		);

		$this->assertCount( 1, $result->data['results'] );
		$this->assertSame( [], $result->data['results'][0]['columns'] );
	}

	public function testPasswordFilterMatchesOnWhetherThereIsAPassword() {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$this->setNonce();
		$secret = $this->factory->post->create( [ 'post_password' => 'hunter2secret', 'post_content' => 'zebra' ] );
		$open = $this->factory->post->create( [ 'post_content' => 'zebra' ] );

		$cases = [
			[ 'include', [ 'password' ], [ $secret ] ],
			[ 'include', [ 'nopassword' ], [ $open ] ],
			[ 'include', [ 'password', 'nopassword' ], [ $secret, $open ] ],
			[ 'exclude', [ 'password' ], [ $open ] ],
			[ 'exclude', [ 'nopassword' ], [ $secret ] ],
			[ 'exclude', [ 'password', 'nopassword' ], [] ],
		];

		foreach ( $cases as [ $logic, $values, $expected ] ) {
			// A regular expression search checks the rows in PHP, rather than only in the database
			foreach ( [ [], [ 'searchPhrase' => 'z.bra', 'searchFlags' => [ 'regex' ] ] ] as $search ) {
				$result = $this->search_password( $logic, $values, $search );

				$this->assertSame( 200, $result->status );
				$this->assertEqualsCanonicalizing( $expected, array_column( $result->data['results'], 'row_id' ), $logic . ' ' . implode( ',', $values ) );
			}
		}
	}

	public function testBothPasswordStatesCanBeCombinedWithAnotherCondition() {
		$this->setNonce();
		$post_id = $this->factory->post->create( [ 'post_title' => 'no match here' ] );

		$result = $this->search_password(
			'include',
			[ 'password', 'nopassword' ],
			[
				'filters' => [
					[
						'type' => 'posts',
						'items' => [
							[ 'column' => 'post_password', 'logic' => 'include', 'values' => [ 'password', 'nopassword' ] ],
							[ 'column' => 'post_title', 'logic' => 'contains', 'value' => 'zebra' ],
						],
					],
				],
			]
		);

		$this->assertContains( $post_id, array_column( $result->data['results'], 'row_id' ) );
	}

	public function testExportOfOnlyPasswordsIsEmpty() {
		$this->factory->post->create( [ 'post_password' => 'hunter2secret' ] );
		$filter = [ 'type' => 'posts', 'items' => [ [ 'column' => 'post_password', 'logic' => 'include', 'values' => [ 'password' ] ] ] ];

		foreach ( [ 'json', 'csv' ] as $format ) {
			$this->assertSame( [], $this->export_all( 'posts', [ 'format' => $format, 'selectedOnly' => true ], [ 'filters' => [ $filter ] ] ) );
		}
	}

	public function testColumnMadePrivateByAFilterIsNotExported() {
		$this->factory->post->create( [ 'post_excerpt' => 'hunter2secret' ] );
		$private = function ( $schema ) {
			foreach ( $schema['columns'] as $pos => $column ) {
				if ( $column['column'] === 'post_excerpt' ) {
					$schema['columns'][ $pos ]['private'] = true;
				}
			}

			return $schema;
		};
		add_filter( 'searchregex_schema_item', $private );

		$results = $this->export_all( 'posts', [ 'format' => 'json' ] );

		remove_filter( 'searchregex_schema_item', $private );
		$this->assertStringNotContainsString( 'hunter2secret', wp_json_encode( $results ) );
	}

	public function testActionHookIsNotGivenPasswords() {
		$this->setNonce();
		$this->factory->post->create( [ 'post_password' => 'hunter2secret' ] );
		$seen = [];
		$listener = function ( $row, $row_id, $source, $columns ) use ( &$seen ) {
			$seen[] = [ array_key_exists( 'post_password', $row ), array_key_exists( 'post_password', $columns ) ];
		};
		add_action( 'searchregex_test_private', $listener, 10, 4 );

		$this->search_password( 'include', [ 'password' ], [ 'action' => 'action', 'actionOption' => [ 'hook' => 'searchregex_test_private' ], 'save' => true ] );

		remove_action( 'searchregex_test_private', $listener, 10 );
		$this->assertSame( [ [ false, false ] ], $seen );
	}

	public function testPasswordCannotBeGuessedWithAFilter() {
		$this->factory->post->create( [ 'post_password' => 'hunter2secret' ] );
		$this->setNonce();

		foreach ( [ [ 'hunter2secret' ], [ 'password', 'hunter2secret' ], [ '' ] ] as $values ) {
			$this->assertSame( 400, $this->search_password( 'include', $values )->status );
		}
	}

	private function search_password( string $logic, array $values, array $search = [] ) {
		return $this->callApi(
			'search',
			array_merge(
				[
					'source' => [ 'posts' ],
					'filters' => [ [ 'type' => 'posts', 'items' => [ [ 'column' => 'post_password', 'logic' => $logic, 'values' => $values ] ] ] ],
					'page' => 0,
					'perPage' => 25,
				], $search
			),
			'POST'
		);
	}

	public function testPostPasswordIsNotAvailableToShortcodes() {
		$this->setNonce();
		$post_id = $this->factory->post->create( [ 'post_content' => 'zebra', 'post_password' => 'hunter2secret' ] );

		$this->callApi(
			'search',
			[
				'source' => [ 'posts' ],
				'searchPhrase' => 'zebra',
				'searchFlags' => [],
				'action' => 'replace',
				'replacement' => '[column name="post_password"]',
				'save' => true,
				'page' => 0,
				'perPage' => 25,
			],
			'POST'
		);

		clean_post_cache( $post_id );
		$this->assertSame( '', get_post( $post_id )->post_content );
		$this->assertSame( 'hunter2secret', get_post( $post_id )->post_password );
	}

	public function testOtherFormatsKeepEveryColumn() {
		$this->factory->post->create();

		$this->assertArrayHasKey( 'category', $this->export_all( 'posts', [ 'format' => 'json' ] )[0] );
	}
}
