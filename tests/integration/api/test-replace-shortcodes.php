<?php

/**
 * Shortcodes are dynamic data for the replacement. They must be processed in the replacement, and
 * never in the rest of the content, which may contain shortcodes of the same name.
 */
class ReplaceShortcodesApiTest extends SearchRegex_Api_Test {
	const CONTENT = 'a zebra [upper]keep[/upper] [date format="Y"] and a zebra';

	private function create_post( $content ) {
		return wp_insert_post(
			[
				'post_title' => 'replace shortcode test',
				'post_name' => 'replace-shortcode-test-' . wp_generate_password( 8, false ),
				'post_content' => $content,
				'post_status' => 'publish',
				'post_type' => 'post',
			]
		);
	}

	private function get_content( $post_id ) {
		clean_post_cache( $post_id );

		return get_post( $post_id )->post_content;
	}

	private function replace_all( $search, $replacement, array $flags ) {
		return $this->callApi(
			'search',
			[
				'source' => [ 'posts' ],
				'searchPhrase' => $search,
				'searchFlags' => $flags,
				'page' => 0,
				'perPage' => 25,
				'save' => true,
				'action' => 'replace',
				'replacement' => $replacement,
			],
			'POST'
		);
	}

	public function testReplaceAllLeavesExistingShortcodes() {
		$this->setNonce();

		$post_id = $this->create_post( self::CONTENT );
		$result = $this->replace_all( 'zebra', 'horse', [ 'case' ] );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'a horse [upper]keep[/upper] [date format="Y"] and a horse', $this->get_content( $post_id ) );
	}

	public function testReplaceAllProcessesShortcodesInReplacement() {
		$this->setNonce();

		$post_id = $this->create_post( self::CONTENT );
		$result = $this->replace_all( 'zebra', '[upper]horse[/upper]', [ 'case' ] );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'a HORSE [upper]keep[/upper] [date format="Y"] and a HORSE', $this->get_content( $post_id ) );
	}

	public function testRegexReplaceAllProcessesCapturesInShortcodes() {
		$this->setNonce();

		$post_id = $this->create_post( self::CONTENT );
		$result = $this->replace_all( 'a (zeb)ra', '[upper]$1[/upper]', [ 'regex' ] );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'ZEB [upper]keep[/upper] [date format="Y"] and ZEB', $this->get_content( $post_id ) );
	}

	public function testCapturedShortcodesAreNotProcessed() {
		$this->setNonce();

		// Both a bare capture, and one inside a shortcode of the replacement
		$captured = '[date format="\x3c\\\\b\x3etest"] [value] "q" \'s\' \\ &#91; $1';

		foreach ( [ '$0' => '{' . $captured . '}', '${1}' => $captured, '[lower][upper]\1[/upper][/lower]' => strtolower( $captured ) ] as $replacement => $expected ) {
			$post_id = $this->create_post( 'start {' . self::CONTENT . '} end' );
			global $wpdb;
			$wpdb->update( $wpdb->posts, [ 'post_content' => '{' . $captured . '}' ], [ 'ID' => $post_id ] );

			$result = $this->replace_all( '\{(.*)\}', $replacement, [ 'regex' ] );

			$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
			// Some versions of WordPress pad the entity when saving content from a user who can't post unfiltered HTML
			$this->assertSame( $expected, str_replace( '&#091;', '&#91;', $this->get_content( $post_id ) ), $replacement );
			wp_delete_post( $post_id, true );
		}
	}

	public function testCapturedShortcodesAreNotProcessedForSingleReplace() {
		$this->setNonce();

		$post_id = $this->create_post( 'a [value] b' );
		$result = $this->callApi(
			'source/posts/row/' . $post_id,
			[
				'source' => [ 'posts' ],
				'searchPhrase' => 'value',
				'searchFlags' => [],
				'replacement' => [
					'source' => 'posts',
					'column' => 'post_content',
					'operation' => 'replace',
					'searchValue' => '\[\w+\]',
					'replaceValue' => '($0)',
					'searchFlags' => [ 'regex' ],
					'posId' => 2,
				],
			],
			'POST'
		);

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'a ([value]) b', $this->get_content( $post_id ) );
	}

	public function testCapturedTextInAttributesIsSanitised() {
		$this->setNonce();

		$templates = [
			'<a href="[lower]$1[/lower]">x</a>',
			'<a href="$1[lower][/lower]">x</a>',
		];

		foreach ( $templates as $template ) {
			foreach ( [ 'javascript&colon;alert(1)', 'javascript&#58;alert(1)' ] as $captured ) {
				$post_id = $this->create_post( 'x' );
				global $wpdb;
				$wpdb->update( $wpdb->posts, [ 'post_content' => '{' . $captured . '}' ], [ 'ID' => $post_id ] );

				$this->replace_all( '\{(.*)\}', $template, [ 'regex' ] );

				// Either removed, or escaped so that a browser doesn't see it as a colon
				$this->assertDoesNotMatchRegularExpression( '/javascript(:|&colon;|&#58;)/', $this->get_content( $post_id ), $template . ' ' . $captured );
				wp_delete_post( $post_id, true );
			}
		}
	}

	public function testCapturedTextCannotChooseAShortcode() {
		$this->setNonce();

		foreach ( [ 'value', 'column name=post_title', 'date format=Y' ] as $captured ) {
			$post_id = $this->create_post( '{{' . $captured . '}}' );
			$this->replace_all( '\{\{(.*?)\}\}', '[$1]', [ 'regex' ] );

			$this->assertSame( '[' . $captured . ']', $this->get_content( $post_id ) );
			wp_delete_post( $post_id, true );
		}
	}

	public function testShortcodesReceiveTheCapturedText() {
		$this->setNonce();
		$length = fn( $value, $tag, $attrs, $content ) => (string) strlen( $content );
		$add = fn( $codes ) => [ ...$codes, 'len' ];
		add_filter( 'searchregex_shortcodes', $add );
		add_filter( 'searchregex_do_shortcode', $length, 10, 4 );

		$post_id = $this->create_post( '{a[b]c}' );
		$this->replace_all( '\{(.*)\}', '[len]$1[/len] [column name="$1"][upper][lower]$1[/lower][/upper]', [ 'regex' ] );

		remove_filter( 'searchregex_shortcodes', $add );
		remove_filter( 'searchregex_do_shortcode', $length );
		$this->assertSame( '5 A[B]C', $this->get_content( $post_id ) );
	}

	public function testContentResemblingPlaceholdersIsUnchanged() {
		$this->setNonce();

		$captured = "\u{E000}0\u{E001} \u{E000}2\u{E001} \u{E000}4\u{E001}";
		$post_id = $this->create_post( '{' . $captured . '}' );
		$this->replace_all( '\{(.*)\}', '[upper]$1[/upper] $1', [ 'regex' ] );

		$this->assertSame( $captured . ' ' . $captured, $this->get_content( $post_id ) );
	}

	public function testMd5HashesTheCapturedText() {
		$this->setNonce();

		$post_id = $this->create_post( '{["x"]}' );
		$result = $this->replace_all( '\{(.*)\}', '[md5]$1[/md5]', [ 'regex' ] );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( md5( '["x"]' ), $this->get_content( $post_id ) );
	}

	public function testSingleReplaceOnlyProcessesShortcodesInReplacement() {
		$this->setNonce();

		$post_id = $this->create_post( self::CONTENT );
		$result = $this->callApi(
			'source/posts/row/' . $post_id,
			[
				'source' => [ 'posts' ],
				'searchPhrase' => 'zebra',
				'searchFlags' => [],
				'replacement' => [
					'source' => 'posts',
					'column' => 'post_content',
					'operation' => 'replace',
					'searchValue' => 'zebra',
					'replaceValue' => '[upper]horse[/upper]',
					'posId' => 2,
				],
			],
			'POST'
		);

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'a HORSE [upper]keep[/upper] [date format="Y"] and a zebra', $this->get_content( $post_id ) );
	}

	public function testSetStillProcessesShortcodes() {
		$this->setNonce();

		$post_id = $this->create_post( self::CONTENT );
		$result = $this->callApi(
			'source/posts/row/' . $post_id,
			[
				'source' => [ 'posts' ],
				'searchPhrase' => 'zebra',
				'searchFlags' => [],
				'replacement' => [
					'source' => 'posts',
					'column' => 'post_content',
					'operation' => 'set',
					'replaceValue' => '[upper]horse[/upper]',
				],
			],
			'POST'
		);

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 'HORSE', $this->get_content( $post_id ) );
	}
}
