<?php

use SearchRegex\Ability\Abilities;
use SearchRegex\Plugin;

class AbilitiesTest extends SearchRegex_Api_Test {
	const READ_ONLY = [ 'search-regex/list-sources', 'search-regex/search', 'search-regex/preview-replace' ];
	const REPLACE = 'search-regex/replace';

	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'Needs the WordPress 6.9 Abilities API' );
		}

		$this->set_replace_enabled( false );
	}

	public function tear_down() {
		if ( function_exists( 'wp_register_ability' ) ) {
			$this->set_replace_enabled( false );
		}

		parent::tear_down();
	}

	/**
	 * Change the setting and register the abilities again, as would happen on the next request
	 */
	private function set_replace_enabled( $enabled ) {
		global $wp_current_filter;

		Plugin\Settings::init()->set_agent_replace( $enabled );

		foreach ( [ ...self::READ_ONLY, self::REPLACE ] as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}

		$wp_current_filter[] = 'wp_abilities_api_init';
		Abilities::register();
		array_pop( $wp_current_filter );
	}

	private function set_delegated_user() {
		$this->setEditor();
		wp_get_current_user()->add_cap( Plugin\Capabilities::CAP_DELEGATED );
	}

	private function create_posts( $count, $title = 'zebra' ) {
		$ids = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = $this->factory->post->create( [ 'post_title' => $title . ' ' . $i, 'post_name' => 'sr-' . $i, 'post_content' => 'content', 'post_excerpt' => 'excerpt' ] );
		}

		return $ids;
	}

	private function count_titles( $title ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='post' AND post_title LIKE %s", '%' . $title . '%' ) );
	}

	private function run_ability( $name, $input = null ) {
		return wp_get_ability( $name )->execute( $input );
	}

	private function run_rest( $name, array $input, $method ) {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );

		if ( $method === 'GET' ) {
			$request->set_query_params( [ 'input' => $input ] );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( [ 'input' => $input ] ) );
		}

		return rest_do_request( $request );
	}

	private function get_replace_input( array $extra = [] ) {
		return array_merge( [ 'source' => 'posts', 'search' => 'zebra', 'replacement' => 'horse', 'max_rows' => 100 ], $extra );
	}

	public function testReplaceIsNotRegisteredByDefault() {
		foreach ( self::READ_ONLY as $name ) {
			$this->assertTrue( wp_has_ability( $name ), $name );
		}

		$this->assertFalse( wp_has_ability( self::REPLACE ) );
		$this->assertFalse( ( new Plugin\Settings() )->can_agent_replace() );
	}

	public function testReplaceIsRegisteredWhenEnabled() {
		$this->set_replace_enabled( true );

		$this->assertTrue( wp_has_ability( self::REPLACE ) );
	}

	public function testReplaceDoesNotRunIfDisabledAfterRegistration() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$this->create_posts( 1 );
		Plugin\Settings::init()->set_agent_replace( false );

		$this->assertInstanceOf( WP_Error::class, $this->run_ability( self::REPLACE, $this->get_replace_input() ) );
		$this->assertSame( 1, $this->count_titles( 'zebra' ) );
	}

	public function testAnnotations() {
		$this->set_replace_enabled( true );

		foreach ( self::READ_ONLY as $name ) {
			$meta = wp_get_ability( $name )->get_meta();
			$this->assertTrue( $meta['annotations']['readonly'], $name );
			$this->assertFalse( $meta['annotations']['destructive'], $name );
			$this->assertTrue( $meta['show_in_rest'], $name );
		}

		$meta = wp_get_ability( self::REPLACE )->get_meta();
		$this->assertFalse( $meta['annotations']['readonly'] );
		$this->assertTrue( $meta['annotations']['destructive'] );
	}

	public function testNoAccessWithoutCapability() {
		$this->set_replace_enabled( true );
		$this->create_posts( 1 );
		$this->setEditor();

		$inputs = [
			'search-regex/list-sources' => null,
			'search-regex/search' => [ 'source' => 'posts', 'search' => 'zebra' ],
			'search-regex/preview-replace' => [ 'source' => 'posts', 'search' => 'zebra', 'replacement' => 'horse' ],
			self::REPLACE => $this->get_replace_input(),
		];

		foreach ( $inputs as $name => $input ) {
			$this->assertNotTrue( wp_get_ability( $name )->check_permissions( $input ), $name );
			$this->assertInstanceOf( WP_Error::class, $this->run_ability( $name, $input ), $name );
		}

		$this->assertSame( 1, $this->count_titles( 'zebra' ) );
	}

	public function testDelegatedUserCannotAccessSensitiveSources() {
		$this->set_replace_enabled( true );
		$this->set_delegated_user();

		$this->assertTrue( wp_get_ability( 'search-regex/search' )->check_permissions( [ 'source' => 'posts', 'search' => 'a' ] ) );

		foreach ( [ 'user', 'user-meta', 'options' ] as $source ) {
			$this->assertFalse( wp_get_ability( 'search-regex/search' )->check_permissions( [ 'source' => $source, 'search' => 'a' ] ), $source );
			$this->assertFalse( wp_get_ability( 'search-regex/preview-replace' )->check_permissions( [ 'source' => $source, 'search' => 'a', 'replacement' => 'b' ] ), $source );
			$this->assertFalse( wp_get_ability( self::REPLACE )->check_permissions( $this->get_replace_input( [ 'source' => $source ] ) ), $source );
		}
	}

	public function testListSourcesOnlyIncludesAccessibleSources() {
		$this->set_delegated_user();
		$names = array_column( $this->run_ability( 'search-regex/list-sources' )['sources'], 'name' );
		$this->assertContains( 'posts', $names );
		$this->assertNotContains( 'options', $names );

		$this->setNetworkAdmin();
		$sources = $this->run_ability( 'search-regex/list-sources' )['sources'];
		$this->assertContains( 'options', array_column( $sources, 'name' ) );
		$this->assertContains( 'post_title', array_column( $sources[0]['columns'], 'name' ) );
	}

	public function testSearchReturnsMatches() {
		$this->setNonce();
		$ids = $this->create_posts( 3 );

		$result = $this->run_ability( 'search-regex/search', [ 'source' => 'posts', 'search' => 'ZEBRA' ] );

		$this->assertSame( $ids, array_column( $result['rows'], 'row_id' ) );
		$this->assertSame( 3, $result['total'] );
		$this->assertNull( $result['next_offset'] );
		$this->assertSame( 'post_title', $result['rows'][0]['columns'][0]['name'] );
		$this->assertSame( 'zebra', $result['rows'][0]['columns'][0]['matches'][0]['match'] );
	}

	public function testSearchCanBeCaseSensitive() {
		$this->setNonce();
		$this->create_posts( 1 );

		$result = $this->run_ability( 'search-regex/search', [ 'source' => 'posts', 'search' => 'ZEBRA', 'case_sensitive' => true ] );

		$this->assertSame( [], $result['rows'] );
	}

	public function testSearchPaging() {
		$this->setNonce();
		$ids = $this->create_posts( 5 );
		$input = [ 'source' => 'posts', 'search' => 'zebra', 'per_page' => 3 ];

		$first = $this->run_ability( 'search-regex/search', $input );
		$second = $this->run_ability( 'search-regex/search', array_merge( $input, [ 'offset' => $first['next_offset'] ] ) );

		$this->assertSame( 3, $first['next_offset'] );
		$this->assertSame( $ids, array_merge( array_column( $first['rows'], 'row_id' ), array_column( $second['rows'], 'row_id' ) ) );
		$this->assertNull( $second['next_offset'] );
	}

	public function testInvalidRegexIsAnError() {
		$this->set_replace_enabled( true );
		$this->setNonce();

		$input = $this->get_replace_input( [ 'search' => '(zebra', 'regex' => true ] );
		$this->assertWPError( $this->run_ability( self::REPLACE, $input ) );
		unset( $input['max_rows'] );
		$this->assertWPError( $this->run_ability( 'search-regex/preview-replace', $input ) );
		unset( $input['replacement'] );
		$this->assertWPError( $this->run_ability( 'search-regex/search', $input ) );
	}

	public function testInvalidInputIsRejected() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$this->create_posts( 1 );
		$valid = $this->get_replace_input();

		$no_source = $valid;
		unset( $no_source['source'] );
		$no_max = $valid;
		unset( $no_max['max_rows'] );

		$inputs = [
			$no_source,
			$no_max,
			array_merge( $valid, [ 'source' => 'unknown' ] ),
			array_merge( $valid, [ 'source' => [ 'posts' ] ] ),
			array_merge( $valid, [ 'search' => '' ] ),
			array_merge( $valid, [ 'max_rows' => 0 ] ),
			array_merge( $valid, [ 'max_rows' => 100000 ] ),
			array_merge( $valid, [ 'action' => 'delete' ] ),
		];

		foreach ( $inputs as $input ) {
			$this->assertWPError( $this->run_ability( self::REPLACE, $input ), wp_json_encode( $input ) );
		}

		$this->assertSame( 1, $this->count_titles( 'zebra' ) );
	}

	public function testPreviewShowsReplacementAndNeverWrites() {
		$this->setNonce();
		$this->create_posts( 2 );

		$result = $this->run_ability( 'search-regex/preview-replace', [ 'source' => 'posts', 'search' => 'z(ebra)', 'replacement' => 'Z$1', 'regex' => true ] );

		$this->assertCount( 2, $result['rows'] );
		$this->assertNull( $result['total'] );
		$this->assertSame( 1, $result['rows'][0]['columns'][0]['match_count'] );
		$this->assertSame( 'zebra', $result['rows'][0]['columns'][0]['matches'][0]['match'] );
		$this->assertSame( 'Zebra', $result['rows'][0]['columns'][0]['matches'][0]['replacement'] );
		$this->assertSame( 2, $this->count_titles( 'zebra' ) );
		$this->assertSame( 'zebra 0', get_post( $result['rows'][0]['row_id'] )->post_title );
	}

	public function testReplaceChangesEveryRow() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$this->create_posts( 60 );

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input() );

		$this->assertSame( [ 'matched' => 60, 'replaced' => 60, 'failed' => [] ], $result );
		$this->assertSame( 0, $this->count_titles( 'zebra' ) );
	}

	public function testReplaceSeparatesMatchesFromActualChanges() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		[ $plain ] = $this->create_posts( 1 );
		$content = serialize( [ 'zebra' ] );
		$encoded = $this->factory->post->create( [ 'post_title' => 'encoded', 'post_content' => $content, 'post_excerpt' => '' ] );

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'replacement' => 'zebra' ] ) );
		$this->assertSame( [ 'matched' => 2, 'replaced' => 0, 'failed' => [] ], $result );

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input() );
		$this->assertSame( [ 'matched' => 2, 'replaced' => 1, 'failed' => [] ], $result );
		$this->assertSame( 'horse 0', get_post( $plain )->post_title );
		$this->assertSame( $content, get_post( $encoded )->post_content );
	}

	public function testReplaceRefusesWhenTooManyRowsMatch() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$this->create_posts( 4 );

		foreach ( [ false, true ] as $regex ) {
			$result = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'max_rows' => 3, 'regex' => $regex ] ) );

			$this->assertWPError( $result );
			$this->assertSame( 'searchregex_too_many_rows', $result->get_error_code() );
			$this->assertSame( 4, $this->count_titles( 'zebra' ) );
		}

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'max_rows' => 4 ] ) );
		$this->assertSame( 4, $result['replaced'] );
	}

	public function testReplaceKeepsRevision() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		[ $id ] = $this->create_posts( 1 );
		$this->assertEmpty( wp_get_post_revisions( $id ) );

		$this->run_ability( self::REPLACE, $this->get_replace_input() );

		$this->assertContains( 'zebra 0', wp_list_pluck( wp_get_post_revisions( $id ), 'post_title' ) );
	}

	public function testSearchForZero() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$this->factory->post->create( [ 'post_title' => 'none', 'post_name' => 'none', 'post_content' => 'a', 'post_excerpt' => 'a' ] );
		$id = $this->factory->post->create( [ 'post_title' => 'x0x', 'post_name' => 'nil', 'post_content' => 'a', 'post_excerpt' => 'a' ] );

		$result = $this->run_ability( 'search-regex/search', [ 'source' => 'posts', 'search' => '0' ] );
		$this->assertSame( [ $id ], array_column( $result['rows'], 'row_id' ) );

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'search' => '0' ] ) );
		$this->assertSame( 1, $result['replaced'] );
		$this->assertSame( 'xhorsex', get_post( $id )->post_title );
	}

	public function testRevisionsAndOtherPostsAreNotFound() {
		$this->setNonce();
		[ $id ] = $this->create_posts( 1 );
		$this->create_posts( 2, 'lion' );
		wp_save_post_revision( $id );

		foreach ( [ false, true ] as $regex ) {
			$result = $this->run_ability( 'search-regex/search', [ 'source' => 'posts', 'search' => 'zebra', 'regex' => $regex ] );
			$this->assertSame( [ $id ], array_column( $result['rows'], 'row_id' ) );
			$this->assertSame( [ 'post_title' ], array_column( $result['rows'][0]['columns'], 'name' ) );
		}
	}

	public function testRevisionMetaIsNotFoundOrChanged() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		[ $id ] = $this->create_posts( 1, 'lion' );
		$revision = wp_save_post_revision( $id ) ?? $this->factory->post->create( [ 'post_type' => 'revision', 'post_parent' => $id ] );
		add_metadata( 'post', $id, 'animal', 'zebra' );
		add_metadata( 'post', $revision, 'animal', 'zebra' );

		foreach ( [ false, true ] as $regex ) {
			$result = $this->run_ability( 'search-regex/search', [ 'source' => 'post-meta', 'search' => 'zebra', 'regex' => $regex ] );
			$this->assertCount( 1, $result['rows'] );
		}

		$result = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'source' => 'post-meta', 'max_rows' => 1 ] ) );

		$this->assertSame( [ 'matched' => 1, 'replaced' => 1, 'failed' => [] ], $result );
		$this->assertSame( 'horse', get_post_meta( $id, 'animal', true ) );
		$this->assertSame( 'zebra', get_metadata( 'post', $revision, 'animal', true ) );
	}

	public function testSourceAliasesAlsoExcludeRevisions() {
		$aliases = fn( $sources ) => array_merge(
			$sources, [
				[ 'name' => 'posts-alias', 'class' => \SearchRegex\Source\Core\Post::class, 'label' => 'Posts alias', 'type' => 'core' ],
				[ 'name' => 'meta-alias', 'class' => \SearchRegex\Source\Core\Post_Meta::class, 'label' => 'Meta alias', 'type' => 'core' ],
			]
		);
		add_filter( 'searchregex_sources_core', $aliases );
		$this->set_replace_enabled( true );
		$this->setNonce();
		[ $id ] = $this->create_posts( 1 );
		$revision = $this->factory->post->create( [ 'post_type' => 'revision', 'post_parent' => $id, 'post_title' => 'zebra old' ] );
		add_metadata( 'post', $id, 'animal', 'zebra' );
		add_metadata( 'post', $revision, 'animal', 'zebra' );

		$meta = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'source' => 'meta-alias' ] ) );
		$posts = $this->run_ability( self::REPLACE, $this->get_replace_input( [ 'source' => 'posts-alias' ] ) );
		remove_filter( 'searchregex_sources_core', $aliases );

		$this->assertSame( 1, $meta['matched'] );
		$this->assertSame( 1, $posts['matched'] );
		$this->assertSame( 'zebra old', get_post( $revision )->post_title );
		$this->assertSame( 'zebra', get_metadata( 'post', $revision, 'animal', true ) );
		$this->assertContains( 'zebra 0', wp_list_pluck( wp_get_post_revisions( $id ), 'post_title' ) );
	}

	public function testUnchangedPostsGetNoRevision() {
		$this->set_replace_enabled( true );
		$this->setNonce();
		$encoded = $this->factory->post->create( [ 'post_title' => 'encoded', 'post_content' => serialize( [ 'zebra' ] ), 'post_excerpt' => '' ] );
		[ $same ] = $this->create_posts( 1 );

		$this->run_ability( self::REPLACE, $this->get_replace_input( [ 'replacement' => 'zebra' ] ) );
		$this->assertEmpty( wp_get_post_revisions( $same ) );

		$this->run_ability( self::REPLACE, $this->get_replace_input() );
		$this->assertEmpty( wp_get_post_revisions( $encoded ) );
	}

	public function testRestReadOnlyInputIsConverted() {
		$this->setNonce();
		$this->create_posts( 3, 'z.bra' );

		// A GET request only has strings, and 'false' must not be treated as true
		$result = $this->run_rest( 'search-regex/search', [ 'source' => 'posts', 'search' => 'z.bra', 'regex' => 'false', 'per_page' => '2' ], 'GET' );

		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$this->assertCount( 2, $result->get_data()['rows'] );
		$this->assertSame( 3, $result->get_data()['total'] );
	}

	public function testRestReplace() {
		$this->setNonce();
		$this->create_posts( 1 );
		$this->set_replace_enabled( true );
		$this->assertSame( 405, $this->run_rest( self::REPLACE, $this->get_replace_input(), 'GET' )->get_status() );
		$result = $this->run_rest( self::REPLACE, $this->get_replace_input(), 'POST' );

		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$this->assertSame( 1, $this->count_titles( 'horse' ) );

		$this->setEditor();
		$this->assertSame( 403, $this->run_rest( self::REPLACE, $this->get_replace_input(), 'POST' )->get_status() );
	}

	public function testSettingIsSavedThroughApi() {
		$this->setNonce();

		$result = $this->callApi( 'setting', [ 'agentReplace' => true ], 'POST' );
		$this->assertTrue( $result->data['settings']['agentReplace'] );
		$this->assertTrue( get_option( Plugin\Settings::OPTION_NAME )['agentReplace'] );

		$result = $this->callApi( 'setting', [ 'agentReplace' => 'false' ], 'POST' );
		$this->assertFalse( $result->data['settings']['agentReplace'] );
	}

	public function testDelegatedUserCannotChangeSetting() {
		$this->set_delegated_user();

		$this->assertSame( 403, $this->callApi( 'setting', [ 'agentReplace' => true ], 'POST' )->status );
		$this->assertFalse( Plugin\Settings::init()->can_agent_replace() );
	}
}
