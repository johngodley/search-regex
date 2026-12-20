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

	public function testOtherFormatsKeepEveryColumn() {
		$this->factory->post->create();

		$this->assertArrayHasKey( 'category', $this->export_all( 'posts', [ 'format' => 'json' ] )[0] );
	}
}
