<?php

use SearchRegex\Context\Type;
use SearchRegex\Plugin;
use SearchRegex\Source;

/**
 * Checks that saving through a source doesn't lose data, report false success, or leave stale caches
 */
class SaveSafetyTest extends SearchRegex_Api_Test {
	private function set_column( $source, $row_id, $column, $value, array $extra = [] ) {
		return $this->callApi(
			'source/' . $source . '/row/' . $row_id,
			[
				'source' => [ $source ],
				'searchFlags' => [],
				'replacement' => array_merge(
					[
						'source' => $source,
						'column' => $column,
						'operation' => 'set',
						'replaceValue' => $value,
					],
					$extra
				),
			],
			'POST'
		);
	}

	private function save_post_row( $post_id, array $replacement ) {
		return $this->callApi(
			'source/posts/row/' . $post_id,
			[
				'source' => [ 'posts' ],
				'searchFlags' => [],
				'replacement' => array_merge( [ 'source' => 'posts' ], $replacement ),
			],
			'POST'
		);
	}

	private function get_option_row( $name ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->options} WHERE option_name=%s", $name ) );
	}

	private function get_meta_id( $post_id, $key ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $post_id, $key ) );
	}

	private function set_delegated_author() {
		$this->_setRole( 'author' );
		wp_get_current_user()->add_cap( Plugin\Capabilities::CAP_DELEGATED );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
	}

	public function testRenamingOptionKeepsValue() {
		$this->setNetworkAdmin();
		add_option( 'sr_old_name', 'precious', '', false );

		$result = $this->set_column( 'options', $this->get_option_row( 'sr_old_name' )->option_id, 'option_name', 'sr_new_name' );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertNull( $this->get_option_row( 'sr_old_name' ) );
		$this->assertSame( 'precious', $this->get_option_row( 'sr_new_name' )->option_value );
		$this->assertSame( 'off', $this->get_option_row( 'sr_new_name' )->autoload );
	}

	public function testRenamingOptionKeepsArrayValue() {
		$this->setNetworkAdmin();
		add_option( 'sr_old_name', [ 'a' => 'b' ] );

		$this->set_column( 'options', $this->get_option_row( 'sr_old_name' )->option_id, 'option_name', 'sr_new_name' );

		$this->assertSame( [ 'a' => 'b' ], get_option( 'sr_new_name' ) );
	}

	public function testRenamingOptionDoesNotOverwriteAnother() {
		$this->setNetworkAdmin();
		add_option( 'sr_old_name', 'old' );
		add_option( 'sr_taken', 'taken' );

		$result = $this->set_column( 'options', $this->get_option_row( 'sr_old_name' )->option_id, 'option_name', 'sr_taken' );

		$this->assertGreaterThanOrEqual( 400, $result->status );
		$this->assertNotSame( 403, $result->status );
		$this->assertSame( 'old', $this->get_option_row( 'sr_old_name' )->option_value );
		$this->assertSame( 'taken', $this->get_option_row( 'sr_taken' )->option_value );
	}

	public function testChangingAutoloadKeepsValue() {
		$this->setNetworkAdmin();
		add_option( 'sr_autoload', 'precious', '', true );

		$result = $this->set_column( 'options', $this->get_option_row( 'sr_autoload' )->option_id, 'autoload', 'no', [ 'values' => [ 'no' ] ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'precious', $this->get_option_row( 'sr_autoload' )->option_value );
		$this->assertSame( 'off', $this->get_option_row( 'sr_autoload' )->autoload );
	}

	public function testSerializedOptionIsNotCorrupted() {
		$this->setNetworkAdmin();
		add_option( 'sr_array', [ 'name' => 'cat' ] );

		$result = $this->set_column( 'options', $this->get_option_row( 'sr_array' )->option_id, 'option_value', 'plain' );

		$this->assertSame( 400, $result->status );
		wp_cache_flush();
		$this->assertSame( [ 'name' => 'cat' ], get_option( 'sr_array' ) );
	}

	public function testMetaSaveClearsOwnerCache() {
		$this->setNonce();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );
		$this->assertSame( 'before', get_post_meta( $post_id, 'sr_meta', true ) );

		$this->set_column( 'post-meta', $this->get_meta_id( $post_id, 'sr_meta' ), 'meta_value', 'after' );

		$this->assertSame( 'after', get_post_meta( $post_id, 'sr_meta', true ) );
	}

	public function testMetaDeleteClearsOwnerCache() {
		$this->setNonce();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );
		$this->assertSame( 'before', get_post_meta( $post_id, 'sr_meta', true ) );

		$this->callApi( 'source/post-meta/row/' . $this->get_meta_id( $post_id, 'sr_meta' ) . '/delete', [], 'POST' );

		$this->assertSame( '', get_post_meta( $post_id, 'sr_meta', true ) );
	}

	public function testFailedUserUpdateIsReported() {
		$this->setNonce();
		$this->factory->user->create( [ 'user_email' => 'taken@example.com' ] );
		$user_id = $this->factory->user->create( [ 'user_email' => 'mine@example.com' ] );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$result = $this->set_column( 'user', $user_id, 'user_email', 'taken@example.com' );

		$this->assertGreaterThanOrEqual( 400, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'mine@example.com', get_userdata( $user_id )->user_email );
	}

	public function testFailedTermUpdateIsReported() {
		$this->setNonce();
		$this->factory->category->create( [ 'name' => 'Taken', 'slug' => 'taken' ] );
		$term_id = $this->factory->category->create( [ 'name' => 'Mine', 'slug' => 'mine' ] );

		$result = $this->set_column( 'terms', $term_id, 'slug', 'taken' );

		$this->assertGreaterThanOrEqual( 400, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'mine', get_term( $term_id )->slug );
	}

	/**
	 * @dataProvider slashProvider
	 */
	public function testBackslashesAreKept( $source, $column, $table, $id_column ) {
		global $wpdb;

		$this->setNonce();
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$ids = [
			'posts' => fn() => $this->factory->post->create(),
			'comment' => fn() => $this->factory->comment->create( [ 'comment_post_ID' => $this->factory->post->create() ] ),
			'user' => fn() => $this->factory->user->create(),
			'terms' => fn() => $this->factory->category->create(),
		];
		$row_id = $ids[ $source ]();

		$result = $this->set_column( $source, $row_id, $column, 'C:\\new\\path' );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		// phpcs:ignore
		$this->assertSame( 'C:\\new\\path', $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$wpdb->$table} WHERE {$id_column}=%d", $row_id ) ) );
	}

	public static function slashProvider() {
		return [
			[ 'posts', 'post_title', 'posts', 'ID' ],
			[ 'posts', 'post_content', 'posts', 'ID' ],
			[ 'comment', 'comment_author', 'comments', 'comment_ID' ],
			[ 'comment', 'comment_content', 'comments', 'comment_ID' ],
			[ 'user', 'display_name', 'users', 'ID' ],
			[ 'terms', 'name', 'terms', 'term_id' ],
		];
	}

	/**
	 * @dataProvider unsafeHtmlProvider
	 */
	public function testUnsafeMetaHtmlIsRejectedWithoutUnfilteredHtml( $html ) {
		$this->set_delegated_author();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );

		$result = $this->set_column( 'post-meta', $this->get_meta_id( $post_id, 'sr_meta' ), 'meta_value', $html );

		$this->assertSame( 403, $result->status, wp_json_encode( $result->data ) );
		wp_cache_flush();
		$this->assertSame( 'before', get_post_meta( $post_id, 'sr_meta', true ) );
	}

	public static function unsafeHtmlProvider() {
		return [
			'script' => [ '<script>alert(1)</script>' ],
			'event handler' => [ '<img src=x onerror=alert(1)>' ],
			'upper case' => [ '<IMG SRC=x ONERROR=alert(1)>' ],
			'slash separator' => [ '<img/onerror=alert(1) src=x>' ],
			'unfinished tag' => [ '<img src=x onerror=alert(1) ' ],
			'unfinished quote' => [ '<img src=x title="' ],
			'javascript link' => [ '<a href="javascript:alert(1)">x</a>' ],
			'encoded javascript link' => [ '<a href="java&#115;cript:alert(1)">x</a>' ],
			'iframe' => [ '<iframe src="https://example.com"></iframe>' ],
			'svg' => [ '<svg onload=alert(1)>' ],
			'object' => [ '<object data="https://example.com/page.html" type="text/html"></object>' ],
			'escaped JSON' => [ '{"a":{"html":"\\u003cimg src=x onerror=alert(1)\\u003e"}}' ],
			'JSON string' => [ '"\\u003cscript\\u003ealert(1)"' ],
			'JSON in JSON' => [ wp_json_encode( [ 'a' => '{"b":"\\u003cscript\\u003e"}' ] ) ],
			'JSON too deep to check' => [ str_repeat( '[', 600 ) . '"\\u003cscript\\u003e"' . str_repeat( ']', 600 ) ],
			'JSON key' => [ '{"\\u003cscript\\u003e":1}' ],
			'JSON' => [ '{"html":"<img src=\\"x\\" onerror=\\"alert(1)\\">"}' ],
		];
	}

	/**
	 * Change the `sr_meta` value from `before` through the post itself, along with the title
	 */
	private function save_post_with_meta( $post_id, $value ) {
		$title = new Type\Replace( 'old title' );
		$title->set_replacement( 'new title' );
		$meta = new Type\Replace( 'before' );
		$meta->set_replacement( $value );

		return Source\Manager::get( [ 'posts' ], [] )[0]->save(
			$post_id,
			[
				'post_title' => [ 'change' => [ $title ], 'same' => [] ],
				'meta' => [ 'change' => [ new Type\Pair( new Type\Value( 'sr_meta' ), $meta, $this->get_meta_id( $post_id, 'sr_meta' ) ) ], 'same' => [] ],
			]
		);
	}

	public function testPostMetaItemIsSavedWithBackslashes() {
		$this->setNonce();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );

		$this->assertTrue( $this->save_post_with_meta( $post_id, 'C:\\new\\path' ) );

		$this->assertSame( 'C:\\new\\path', get_post_meta( $post_id, 'sr_meta', true ) );
	}

	public function testNothingIsSavedWhenPostMetaItemIsRejected() {
		$this->set_delegated_author();
		$post_id = $this->factory->post->create( [ 'post_title' => 'old title' ] );
		add_post_meta( $post_id, 'sr_meta', 'before' );

		$result = $this->save_post_with_meta( $post_id, '<img src=x onerror=alert(1)>' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'before', get_post_meta( $post_id, 'sr_meta', true ) );
		$this->assertSame( 'old title', get_post( $post_id )->post_title );
	}

	/**
	 * @dataProvider safeHtmlProvider
	 */
	public function testOrdinaryMetaIsSavedWithoutUnfilteredHtml( $html ) {
		$this->set_delegated_author();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );

		$result = $this->set_column( 'post-meta', $this->get_meta_id( $post_id, 'sr_meta' ), 'meta_value', $html );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		wp_cache_flush();
		$this->assertSame( $html, get_post_meta( $post_id, 'sr_meta', true ) );
	}

	public static function safeHtmlProvider() {
		return [
			'text' => [ 'Salt & pepper, 3 < 5' ],
			'formatting' => [ "<p class='a'>Salt & <strong>pepper</strong><br/></p>" ],
			'link' => [ '<a href="https://example.com/?a=1&b=2">x</a>' ],
			'JSON with classes' => [ '{"html":"<p class=\\"a b\\">x<\\/p>","count":1}' ],
			'JSON' => [ '{"html":"<p class=\\"a\\">x<\\/p>"}' ],
		];
	}

	public function testUnsafeOptionHtmlIsRejectedWithoutUnfilteredHtml() {
		add_filter( Plugin\Capabilities::CAP_PLUGIN, fn() => 'edit_posts' );
		$this->set_delegated_author();
		wp_get_current_user()->add_cap( 'manage_network_options' );
		$this->assertTrue( Source\Manager::can_access_source( 'options' ) );
		add_option( 'sr_html', 'before' );
		$row_id = $this->get_option_row( 'sr_html' )->option_id;

		foreach ( [ 'option_value', 'option_name' ] as $column ) {
			$result = $this->set_column( 'options', $row_id, $column, '<script>alert(1)</script>' );

			$this->assertSame( 403, $result->status, wp_json_encode( $result->data ) );
		}

		$this->assertSame( 'before', $this->get_option_row( 'sr_html' )->option_value );
	}

	public function testInvalidEmailIsNotSaved() {
		$this->setNetworkAdmin();
		$user_id = $this->factory->user->create( [ 'user_email' => 'keep@example.com' ] );

		$result = $this->set_column( 'user', $user_id, 'user_email', 'bob' );

		$this->assertSame( 400, $result->status, wp_json_encode( $result->data ) );
		clean_user_cache( $user_id );
		$this->assertSame( 'keep@example.com', get_userdata( $user_id )->user_email );
	}

	public function testDirectMetaSaveAppliesTheRulesForTheKey() {
		$post_id = $this->factory->post->create();
		$meta_id = add_post_meta( $post_id, 'footnotes', 'before' );
		$this->set_delegated_author();

		$attack = '[{"content":"x","id":"a\" autofocus onfocus=alert(1) x=\""}]';
		$this->set_column( 'post-meta', $meta_id, 'meta_value', $attack );

		$saved = json_decode( get_metadata_by_mid( 'post', $meta_id )->meta_value, true );
		$this->assertStringNotContainsString( '"', $saved[0]['id'] );
	}

	public function testRenamingMetaOntoAKeyThatWouldChangeItsValueIsRejected() {
		$post_id = $this->factory->post->create();
		$attack = '[{"content":"x","id":"a\" autofocus onfocus=alert(1) x=\""}]';
		$meta_id = add_post_meta( $post_id, 'harmless', wp_slash( $attack ) );
		$this->set_delegated_author();

		$this->set_column( 'post-meta', $meta_id, 'meta_key', 'footnotes' );

		$this->assertSame( 'harmless', get_metadata_by_mid( 'post', $meta_id )->meta_key );
	}

	public static function provide_sanitized_types() {
		return [
			'integer' => [ '5', 'absint' ],
			'true' => [ '1', 'rest_sanitize_boolean' ],
			'false' => [ '0', 'rest_sanitize_boolean' ],
		];
	}

	/**
	 * @dataProvider provide_sanitized_types
	 */
	public function testMetaCanBeRenamedOntoAKeyWithATypedValue( $value, $sanitize ) {
		$meta_id = add_post_meta( $this->factory->post->create(), 'sr_untyped', $value );
		register_meta( 'post', 'sr_typed', [ 'sanitize_callback' => $sanitize ] );
		$this->setNetworkAdmin();

		$this->set_column( 'post-meta', $meta_id, 'meta_key', 'sr_typed' );
		unregister_meta_key( 'post', 'sr_typed' );

		$meta = get_metadata_by_mid( 'post', $meta_id );
		$this->assertSame( [ 'sr_typed', $value ], [ $meta->meta_key, $meta->meta_value ] );
	}

	public function testRenamingOptionKeepsDamagedValue() {
		global $wpdb;

		$damaged = 'a:1:{s:3:"url";s:5:"https://example.com";}';
		$wpdb->insert( $wpdb->options, [ 'option_name' => 'sr_damaged', 'option_value' => $damaged ] );
		$id = $wpdb->insert_id;
		$this->setNetworkAdmin();

		$this->set_column( 'options', $id, 'option_name', 'sr_renamed' );

		$this->assertSame( $damaged, $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'sr_renamed' ) ) );
	}

	public function testRenamingPostMetaKeepsDamagedValue() {
		global $wpdb;

		$damaged = 'a:1:{s:3:"url";s:5:"https://example.com";}';
		$post_id = $this->factory->post->create();
		$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $post_id, 'meta_key' => 'old', 'meta_value' => $damaged ] );
		$meta_id = $wpdb->insert_id;
		$this->setNonce();

		$this->save_post_row(
			$post_id, [
				'column' => 'meta',
				'items' => [ [ 'type' => 'replace', 'id' => $meta_id, 'key' => 'new', 'value' => $damaged ] ],
			]
		);

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE meta_id=%d", $meta_id ) );
		$this->assertSame( 'new', $row->meta_key );
		$this->assertSame( $damaged, $row->meta_value );
	}

	public function testAdministratorCanSaveScriptInMeta() {
		$this->setNonce();
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'sr_meta', 'before' );

		$result = $this->set_column( 'post-meta', $this->get_meta_id( $post_id, 'sr_meta' ), 'meta_value', '<script>alert(1)</script>' );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
	}

	public function testAddingMetaKeepsExistingValuesOfThatKey() {
		$this->setNonce();
		$post_id = $this->factory->post->create();
		add_post_meta( $post_id, 'colour', 'red' );
		add_post_meta( $post_id, 'colour', 'green' );

		$result = Source\Manager::get( [ 'posts' ], [] )[0]->save(
			$post_id,
			[ 'meta' => [ 'change' => [ new Type\Pair( new Type\Add( 'colour' ), new Type\Add( 'blue' ) ) ], 'same' => [] ] ]
		);

		$this->assertTrue( $result );
		$this->assertSame( [ 'red', 'green', 'blue' ], get_post_meta( $post_id, 'colour' ) );
	}
}
