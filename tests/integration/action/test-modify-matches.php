<?php

use SearchRegex\Search;

/**
 * 'Modify Matches' must change every type of column, however the rows were found
 */
class ModifyMatchesTest extends SearchRegex_Api_Test {
	private int $post_id;
	private int $other_id;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta}" );
		$this->setNonce();
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$this->post_id = $this->create_post( 'zebra' );
		$this->other_id = $this->create_post( 'lion' );
	}

	private function create_post( string $title ) {
		$id = $this->factory->post->create( [ 'post_title' => $title, 'post_name' => $title, 'post_content' => 'x', 'post_excerpt' => '' ] );
		delete_post_meta( $id, '_pingme' );
		delete_post_meta( $id, '_encloseme' );

		return $id;
	}

	private function add_meta( int $id ) {
		add_post_meta( $id, 'colour', 'red' );
		add_post_meta( $id, 'size', 'big' );
		add_post_meta( $id, 'colour', 'green' );
		add_post_meta( $id, 'data', [ 'a' => 1 ] );
	}

	private function get_meta( int $id ) {
		wp_cache_flush();

		return array_diff_key( get_post_meta( $id ), array_flip( [ '_pingme', '_encloseme' ] ) );
	}

	private function get_search( string $by ) {
		$filter = fn( $item ) => [ 'filters' => [ [ 'type' => 'posts', 'items' => [ $item ] ] ] ];

		$searches = [
			'phrase' => [ 'searchPhrase' => 'zebra' ],
			'regex' => [ 'searchPhrase' => 'zeb.a', 'searchFlags' => [ 'regex' ] ],
			'filter' => $filter( [ 'column' => 'post_title', 'logic' => 'contains', 'value' => 'zebra' ] ),
		];

		return $searches[ $by ];
	}

	private function modify( array $search, array $change, string $source = 'posts' ) {
		$result = $this->callApi(
			'search',
			array_merge(
				[
					'source' => [ $source ],
					'action' => 'modify',
					'actionOption' => [ array_merge( [ 'source' => $source ], $change ) ],
					'save' => true,
				],
				$search
			),
			'POST'
		);
		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		wp_cache_flush();

		return $result;
	}

	public static function provide_searches() {
		return [ 'phrase' => [ 'phrase' ], 'regex' => [ 'regex' ], 'filter' => [ 'filter' ] ];
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testPostColumns( $by ) {
		$search = $this->get_search( $by );
		$parent = $this->create_post( 'parent' );

		$this->modify( $search, [ 'column' => 'comment_status', 'operation' => 'replace', 'values' => [ 'closed' ] ] );
		$this->modify( $search, [ 'column' => 'post_parent', 'operation' => 'set', 'value' => $parent ] );
		$this->modify( $search, [ 'column' => 'post_excerpt', 'operation' => 'set', 'replaceValue' => 'new excerpt' ] );
		$this->modify( $search, [ 'column' => 'post_type', 'operation' => 'replace', 'values' => [ 'page' ] ] );

		$post = get_post( $this->post_id );
		$this->assertSame( [ 'closed', $parent, 'new excerpt', 'page' ], [ $post->comment_status, $post->post_parent, $post->post_excerpt, $post->post_type ] );

		$other = get_post( $this->other_id );
		$this->assertSame( [ 'open', 0, '', 'post' ], [ $other->comment_status, $other->post_parent, $other->post_excerpt, $other->post_type ] );
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testCategories( $by ) {
		$search = $this->get_search( $by );
		[ $one, $two, $three ] = $this->factory->category->create_many( 3 );
		wp_set_object_terms( $this->post_id, [ $one ], 'category' );
		$get = function () {
			$ids = wp_get_post_categories( $this->post_id );
			sort( $ids );
			return $ids;
		};

		$this->modify( $search, [ 'column' => 'category', 'operation' => 'include', 'values' => [ $two ] ] );
		$this->assertSame( [ $one, $two ], $get() );

		$this->modify( $search, [ 'column' => 'category', 'operation' => 'replace', 'values' => [ $one, $three ] ] );
		$this->assertSame( [ $one, $three ], $get() );

		$this->modify( $search, [ 'column' => 'category', 'operation' => 'replace', 'values' => [ $three ] ] );
		$this->assertSame( [ $three ], $get() );

		// A post with no tags
		$tag = $this->factory->tag->create();
		$this->modify( $search, [ 'column' => 'post_tag', 'operation' => 'replace', 'values' => [ $tag ] ] );
		$this->assertSame( [ $tag ], wp_get_post_tags( $this->post_id, [ 'fields' => 'ids' ] ) );
		$this->assertSame( [], wp_get_post_tags( $this->other_id ) );
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testBulkMeta( $by ) {
		$search = $this->get_search( $by );
		$this->add_meta( $this->post_id );
		$this->add_meta( $this->other_id );
		$before = $this->get_meta( $this->other_id );

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'a\\b' ] );
		$this->assertSame( array_merge( $before, [ 'new' => [ 'a\\b' ] ] ), $this->get_meta( $this->post_id ) );

		// An existing key has every value replaced
		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'add', 'key' => 'colour', 'value' => 'blue' ] );
		$this->assertSame( [ 'blue', 'blue' ], $this->get_meta( $this->post_id )['colour'] );

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'colour', 'value' => '' ] );
		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'data' ] );
		$this->assertSame( [ 'size' => [ 'big' ], 'new' => [ 'a\\b' ] ], $this->get_meta( $this->post_id ) );

		$this->assertSame( $before, $this->get_meta( $this->other_id ) );
	}

	public function testBulkMetaOnPostWithNoMeta() {
		$this->modify( $this->get_search( 'phrase' ), [ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'one' ] );

		$this->assertSame( [ 'new' => [ 'one' ] ], $this->get_meta( $this->post_id ) );
		$this->assertSame( [], $this->get_meta( $this->other_id ) );
	}

	public static function provide_meta_filters() {
		return [
			'key equals' => [ [ 'key' => 'colour', 'keyLogic' => 'equals' ] ],
			'key contains' => [ [ 'key' => 'olou', 'keyLogic' => 'contains' ] ],
			'value contains' => [ [ 'value' => 'ree', 'valueLogic' => 'contains' ] ],
		];
	}

	/**
	 * @dataProvider provide_meta_filters
	 */
	public function testBulkMetaFoundByMeta( $item ) {
		$this->add_meta( $this->post_id );
		$search = [ 'filters' => [ [ 'type' => 'posts', 'items' => [ array_merge( [ 'column' => 'meta' ], $item ) ] ] ] ];

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'colour' ] );

		$this->assertSame( [ 'size', 'data' ], array_keys( $this->get_meta( $this->post_id ) ) );
		$this->assertSame( [], $this->get_meta( $this->other_id ) );
	}

	public static function provide_two_filters() {
		$size = [ 'column' => 'meta', 'key' => 'size', 'keyLogic' => 'equals' ];
		$green = [ 'column' => 'meta', 'value' => 'ree', 'valueLogic' => 'contains' ];
		$big = [ 'column' => 'meta', 'value' => 'big', 'valueLogic' => 'equals' ];

		return [
			'same item' => [ [ [ 'type' => 'posts', 'items' => [ $size ] ], [ 'type' => 'posts', 'items' => [ $big ] ] ] ],
			'either item' => [ [ [ 'type' => 'posts', 'items' => [ $size, $green ] ] ] ],
		];
	}

	/**
	 * @dataProvider provide_two_filters
	 */
	public function testBulkMetaFoundByTwoFilters( $filters ) {
		$this->add_meta( $this->post_id );
		add_post_meta( $this->post_id, 'shape', 'round' );

		$this->modify( [ 'filters' => $filters ], [ 'column' => 'meta', 'operation' => 'add', 'key' => 'shape', 'value' => 'square' ] );
		$this->assertSame( [ 'square' ], $this->get_meta( $this->post_id )['shape'] );

		$this->modify( [ 'filters' => $filters ], [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'colour' ] );
		$this->assertSame( [ 'size', 'data', 'shape' ], array_keys( $this->get_meta( $this->post_id ) ) );
	}

	/**
	 * @dataProvider provide_two_filters
	 */
	public function testRowEditorWithTwoFilters( $filters ) {
		$this->add_meta( $this->post_id );

		$result = $this->edit_row( [ 0 => [ 'key' => 'tint', 'type' => 'replace' ] ], [ 'filters' => $filters ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( [ 'tint' => [ 'red' ], 'size' => [ 'big' ], 'colour' => [ 'green' ], 'data' => [ serialize( [ 'a' => 1 ] ) ] ], $this->get_meta( $this->post_id ) );
	}

	public function testRowEditorNeedsMetaId() {
		$this->add_meta( $this->post_id );
		$before = $this->get_meta( $this->post_id );

		$result = $this->edit_row( [ 0 => [ 'id' => null, 'key' => 'tint', 'type' => 'replace' ] ] );

		$this->assertSame( 400, $result->status );
		$this->assertSame( $before, $this->get_meta( $this->post_id ) );
	}

	public function testCategoriesFoundByTwoFilters() {
		[ $one, $two, $three, $four ] = $this->factory->category->create_many( 4 );
		wp_set_object_terms( $this->post_id, [ $one, $two, $three ], 'category' );
		$filter = fn( $id ) => [ 'type' => 'posts', 'items' => [ [ 'column' => 'category', 'logic' => 'include', 'values' => [ $one, $id ] ] ] ];

		$this->modify( [ 'filters' => [ $filter( $one ), $filter( $two ) ] ], [ 'column' => 'category', 'operation' => 'include', 'values' => [ $four ] ] );

		$ids = wp_get_post_categories( $this->post_id );
		sort( $ids );
		$this->assertSame( [ $one, $two, $three, $four ], $ids );
	}

	public function testEveryCategoryAndTagIsListedForTheRowEditor() {
		$this->setNonce();
		$id = $this->factory->post->create( [ 'post_title' => 'listed' ] );
		wp_set_post_tags( $id, array_map( fn( $pos ) => 'tag' . $pos, range( 1, 25 ) ) );

		$response = $this->callApi(
			'search', [
				'source' => [ 'posts' ],
				'searchPhrase' => 'listed',
				'searchFlags' => [],
				'view' => [ 'posts__post_tag' ],
				'action' => 'nothing',
				'page' => 0,
				'perPage' => 25,
			], 'POST'
		);

		$columns = array_column( $response->data['results'][0]['columns'], null, 'column_id' );
		$this->assertCount( 25, $columns['post_tag']['contexts'] );
	}

	public static function provide_unconfigured_changes() {
		return [
			'categories without values' => [ 'category' ],
			'string set without a value' => [ 'post_title' ],
			'date without a value' => [ 'post_date' ],
		];
	}

	/**
	 * @dataProvider provide_unconfigured_changes
	 */
	public function testUnconfiguredChangeDoesNothing( $column ) {
		$this->setNonce();
		$id = $this->factory->post->create( [ 'post_title' => 'unconfigured' ] );
		$before = [ get_post( $id, ARRAY_A ), wp_get_post_categories( $id ) ];

		$response = $this->callApi(
			'search', [
				'source' => [ 'posts' ],
				'searchPhrase' => 'unconfigured',
				'searchFlags' => [],
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => $column, 'operation' => '' ] ],
				'save' => true,
				'page' => 0,
				'perPage' => 25,
			], 'POST'
		);

		$this->assertSame( 200, $response->status, wp_json_encode( $response->data ) );
		clean_post_cache( $id );
		$this->assertSame( $before, [ get_post( $id, ARRAY_A ), wp_get_post_categories( $id ) ] );
	}

	public static function provide_non_numbers() {
		return [ 'cleared box' => [ '' ], 'text' => [ 'cats' ], 'list' => [ [] ] ];
	}

	/**
	 * @dataProvider provide_non_numbers
	 */
	public function testNumberThatIsNotOneChangesNothing( $value ) {
		$this->setNonce();
		$author = get_current_user_id();
		$id = $this->factory->post->create( [ 'post_title' => 'numbered', 'post_author' => $author ] );

		$response = $this->callApi(
			'search', [
				'source' => [ 'posts' ],
				'searchPhrase' => 'numbered',
				'searchFlags' => [],
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => 'post_author', 'operation' => 'set', 'value' => $value ] ],
				'save' => true,
				'page' => 0,
				'perPage' => 25,
			], 'POST'
		);

		$this->assertSame( 200, $response->status, wp_json_encode( $response->data ) );
		clean_post_cache( $id );
		$this->assertSame( $author, (int) get_post( $id )->post_author );
	}

	public function testShortcodesAreProcessedInThePreview() {
		$this->setNonce();
		$this->factory->post->create( [ 'post_title' => 'preview me' ] );

		$response = $this->callApi(
			'search', [
				'source' => [ 'posts' ],
				'searchPhrase' => 'preview',
				'searchFlags' => [],
				'replacement' => '[upper]done[/upper]',
				'action' => 'replace',
				'page' => 0,
				'perPage' => 25,
			], 'POST'
		);

		$columns = array_column( $response->data['results'][0]['columns'], null, 'column_id' );
		$this->assertSame( 'DONE', $columns['post_title']['contexts'][0]['matches'][0]['replacement'] );
	}

	public static function provide_delimiter_patterns() {
		return [ [ 'user@example' ], [ 'user\\@example' ] ];
	}

	/**
	 * @dataProvider provide_delimiter_patterns
	 */
	public function testRegexContainingTheDelimiter( $pattern ) {
		$this->assertSame( 1, preg_match( SearchRegex\Search\Text::get_pattern( $pattern, new SearchRegex\Search\Flags( [ 'regex' ] ) ), 'user@example' ) );
	}

	public function testMoreItemsThanAreDisplayed() {
		$tags = $this->factory->tag->create_many( 25 );
		wp_set_object_terms( $this->post_id, $tags, 'post_tag' );
		for ( $i = 0; $i < 25; $i++ ) {
			add_post_meta( $this->post_id, "key$i", 'one' );
		}
		$search = $this->get_search( 'phrase' );

		$tag = $this->factory->tag->create();
		$this->modify( $search, [ 'column' => 'post_tag', 'operation' => 'include', 'values' => [ $tag ] ] );
		$this->assertCount( 26, wp_get_post_tags( $this->post_id ) );
		$this->modify( $search, [ 'column' => 'post_tag', 'operation' => 'exclude', 'values' => [ $tag ] ] );

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'one' ] );
		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'add', 'key' => 'key24', 'value' => 'two' ] );
		$meta = $this->get_meta( $this->post_id );
		$this->assertCount( 26, $meta );
		$this->assertSame( [ [ 'one' ], [ 'two' ] ], [ $meta['new'], $meta['key24'] ] );
	}

	public function testExcludeCategory() {
		[ $one, $two ] = $this->factory->category->create_many( 2 );
		wp_set_object_terms( $this->post_id, [ $one, $two ], 'category' );

		$this->modify( $this->get_search( 'phrase' ), [ 'column' => 'category', 'operation' => 'exclude', 'values' => [ $one ] ] );

		$this->assertSame( [ $two ], wp_get_post_categories( $this->post_id ) );
	}

	public function testBulkMetaPreviewChangesNothing() {
		$this->add_meta( $this->post_id );
		$before = $this->get_meta( $this->post_id );

		$result = $this->modify( array_merge( $this->get_search( 'phrase' ), [ 'save' => false ] ), [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'size' ] );

		$columns = array_column( $result->data['results'][0]['columns'], null, 'column_id' );
		$this->assertSame( [ 'value', 'value', 'delete', 'value' ], array_map( fn( $context ) => $context['key']['type'], $columns['meta']['contexts'] ) );
		$this->assertSame( $before, $this->get_meta( $this->post_id ) );
	}

	public function testBulkMetaChangesEveryPage() {
		for ( $i = 0; $i < 40; $i++ ) {
			$this->create_post( "zebra $i" );
		}

		$cursor = '';
		foreach ( [ 0, 25 ] as $page ) {
			$result = $this->modify( array_merge( $this->get_search( 'phrase' ), [ 'page' => $page, 'perPage' => 25, 'cursor' => $cursor ] ), [ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'one' ] );
			$cursor = $result->data['progress']['cursor'] ?? '';
		}

		global $wpdb;
		$this->assertSame( 41, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key='new'" ) );
	}

	public function testBulkMetaComparesTheWholeKey() {
		$long = 'colour' . str_repeat( 'x', 70 );
		add_post_meta( $this->post_id, $long, 'red' );
		$search = [ 'filters' => [ [ 'type' => 'posts', 'items' => [ [ 'column' => 'meta', 'key' => 'colour', 'keyLogic' => 'contains' ] ] ] ] ];

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'remove', 'key' => substr( $long, 0, 66 ) ] );
		$this->assertSame( [ 'red' ], get_post_meta( $this->post_id, $long ) );

		$this->modify( $search, [ 'column' => 'meta', 'operation' => 'remove', 'key' => $long ] );
		$this->assertSame( [], get_post_meta( $this->post_id, $long ) );
	}

	public function testBulkMetaIgnoresAValueThatIsNotText() {
		add_post_meta( $this->post_id, 'colour', 'red' );

		$this->modify( $this->get_search( 'phrase' ), [ 'column' => 'meta', 'operation' => 'add', 'key' => 'colour', 'value' => [ 'blue' ] ] );

		$this->assertSame( [ 'red' ], get_post_meta( $this->post_id, 'colour' ) );
	}

	public function testBulkMetaSurvivesPreset() {
		$preset = new Search\Preset(
			[
				'name' => 'Meta',
				'search' => [
					'source' => [ 'posts' ],
					'action' => 'modify',
					'actionOption' => [ [ 'source' => 'posts', 'column' => 'meta', 'operation' => 'remove', 'key' => 'colour' ] ],
				],
			]
		);
		$option = ( new Search\Preset( $preset->to_json() ) )->to_json()['search']['actionOption'][0];

		$this->assertSame( [ 'remove', 'colour' ], [ $option['operation'], $option['key'] ] );
	}

	public function testOtherSources() {
		$comment_id = $this->factory->comment->create( [ 'comment_post_ID' => $this->post_id, 'comment_content' => 'zebra' ] );
		$user_id = $this->factory->user->create( [ 'display_name' => 'zebra' ] );
		$change = [ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'one' ];

		foreach ( [ 'comment', 'user' ] as $source ) {
			$this->modify( $this->get_search( 'phrase' ), $change, $source );
			$this->modify( $this->get_search( 'phrase' ), array_merge( $change, [ 'value' => 'two' ] ), $source );
		}

		$this->assertSame( [ 'two' ], get_comment_meta( $comment_id, 'new' ) );
		$this->assertSame( [ 'two' ], get_user_meta( $user_id, 'new' ) );

		$this->modify( $this->get_search( 'phrase' ), [ 'column' => 'meta', 'operation' => 'remove', 'key' => 'new' ], 'user' );
		$this->assertSame( [], get_user_meta( $user_id, 'new' ) );
		$this->assertNotEmpty( get_user_meta( $user_id, 'nickname' ) );
	}

	/**
	 * Load the meta, as the row editor does, change one item, and save it
	 */
	private function edit_row( array $changes, array $search = [ 'searchPhrase' => 'zebra' ] ) {
		$loaded = $this->callApi( "source/posts/row/{$this->post_id}" );
		$meta = array_column( $loaded->data['result'], null, 'column' )['meta']['items'];
		$items = array_map( fn( $item ) => array_merge( $item, [ 'type' => 'value' ] ), $meta );

		foreach ( $changes as $pos => $change ) {
			$items[ $pos ] = array_merge( $items[ $pos ] ?? [], $change );
		}

		return $this->callApi(
			"source/posts/row/{$this->post_id}",
			array_merge( [ 'searchFlags' => [], 'replacement' => [ 'source' => 'posts', 'column' => 'meta', 'items' => $items ] ], $search ),
			'POST'
		);
	}

	public static function provide_row_changes() {
		$data = serialize( [ 'a' => 1 ] );

		return [
			'value of a repeated key' => [ [ 1 => [ 'value' => 'blue', 'type_value' => 'replace' ] ], [ 'colour' => [ 'red', 'blue' ], 'size' => [ 'big' ], 'data' => [ $data ] ] ],
			'rename' => [ [ 2 => [ 'key' => 'extent', 'type' => 'replace' ] ], [ 'colour' => [ 'red', 'green' ], 'extent' => [ 'big' ], 'data' => [ $data ] ] ],
			'rename serialized' => [ [ 3 => [ 'key' => 'info', 'type' => 'replace' ] ], [ 'colour' => [ 'red', 'green' ], 'size' => [ 'big' ], 'info' => [ $data ] ] ],
			'delete one of a repeated key' => [ [ 0 => [ 'type' => 'delete', 'type_value' => 'delete' ] ], [ 'size' => [ 'big' ], 'colour' => [ 'green' ], 'data' => [ $data ] ] ],
			'delete serialized' => [ [ 3 => [ 'type' => 'delete', 'type_value' => 'delete' ] ], [ 'colour' => [ 'red', 'green' ], 'size' => [ 'big' ] ] ],
			'add' => [ [ 4 => [ 'key' => 'new', 'value' => 'one', 'type' => 'add', 'type_value' => 'add' ] ], [ 'colour' => [ 'red', 'green' ], 'size' => [ 'big' ], 'data' => [ $data ], 'new' => [ 'one' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_row_changes
	 */
	public function testRowEditor( $changes, $expected ) {
		$this->add_meta( $this->post_id );

		$result = $this->edit_row( $changes );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( $expected, $this->get_meta( $this->post_id ) );
	}

	private function modify_all( array $changes ) {
		$options = array_map( fn( $change ) => array_merge( [ 'source' => 'posts' ], $change ), $changes );
		$result = $this->callApi( 'search', [ 'source' => [ 'posts' ], 'action' => 'modify', 'actionOption' => $options, 'save' => true, 'searchPhrase' => 'zebra' ], 'POST' );
		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertArrayNotHasKey( 'errors', $result->data );
		wp_cache_flush();
	}

	public function testEveryMetaChangeIsMade() {
		add_post_meta( $this->post_id, 'colour', 'red' );
		add_post_meta( $this->post_id, 'size', 'big' );

		$this->modify_all(
			[
				[ 'column' => 'meta', 'operation' => 'add', 'key' => 'new', 'value' => 'one' ],
				[ 'column' => 'meta', 'operation' => 'remove', 'key' => 'size' ],
				[ 'column' => 'meta', 'operation' => 'add', 'key' => 'colour', 'value' => 'blue' ],
				[ 'column' => 'meta', 'operation' => 'add', 'key' => 'temporary', 'value' => 'x' ],
				[ 'column' => 'meta', 'operation' => 'remove', 'key' => 'temporary' ],
			]
		);

		$this->assertEquals( [ 'colour' => [ 'blue' ], 'new' => [ 'one' ] ], $this->get_meta( $this->post_id ) );
	}

	public function testMetaRemovedAndAddedAgainHasTheNewValue() {
		add_post_meta( $this->post_id, 'colour', 'red' );

		$this->modify_all(
			[
				[ 'column' => 'meta', 'operation' => 'remove', 'key' => 'colour' ],
				[ 'column' => 'meta', 'operation' => 'add', 'key' => 'colour', 'value' => 'blue' ],
			]
		);

		$this->assertSame( [ 'colour' => [ 'blue' ] ], $this->get_meta( $this->post_id ) );
	}

	public function testEveryCategoryChangeIsMade() {
		$one = $this->factory->category->create();
		$two = $this->factory->category->create();
		$three = $this->factory->category->create();
		wp_set_post_categories( $this->post_id, [ $one, $two ] );

		$this->modify_all(
			[
				[ 'column' => 'category', 'operation' => 'exclude', 'values' => [ $one ] ],
				[ 'column' => 'category', 'operation' => 'include', 'values' => [ $three ] ],
			]
		);

		$this->assertEqualsCanonicalizing( [ $two, $three ], wp_get_post_categories( $this->post_id ) );
	}

	public function testSingleValueColumnIsSavedAfterTwoChanges() {
		$this->modify_all(
			[
				[ 'column' => 'post_status', 'operation' => 'replace', 'values' => [ 'draft' ] ],
				[ 'column' => 'post_status', 'operation' => 'include', 'values' => [ 'private' ] ],
			]
		);

		$this->assertSame( 'draft', get_post( $this->post_id )->post_status );
	}

	public function testMissingCategoryRemovesNothing() {
		$one = $this->factory->category->create();
		wp_set_post_categories( $this->post_id, [ $one ] );

		$result = $this->callApi( 'search', [ 'source' => [ 'posts' ], 'action' => 'modify', 'actionOption' => [ [ 'source' => 'posts', 'column' => 'category', 'operation' => 'replace', 'values' => [ 999999 ] ] ], 'save' => true, 'searchPhrase' => 'zebra' ], 'POST' );
		wp_cache_flush();

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( [ $this->post_id ], array_column( $result->data['errors'], 'row_id' ) );
		$this->assertSame( [ $one ], wp_get_post_categories( $this->post_id ) );
	}

	public function testRowEditorCannotSaveSerialized() {
		$this->add_meta( $this->post_id );
		$before = $this->get_meta( $this->post_id );

		$result = $this->edit_row( [ 0 => [ 'value' => 'O:8:"stdClass":0:{}', 'type_value' => 'replace' ] ] );

		$this->assertSame( 400, $result->status );
		$this->assertSame( $before, $this->get_meta( $this->post_id ) );
	}

	public function testRowEditorIgnoresArrays() {
		$this->add_meta( $this->post_id );
		$before = $this->get_meta( $this->post_id );

		$this->edit_row( [ 4 => [ 'key' => 'new', 'value' => [ '<script>alert(1)</script>' ], 'type' => 'add', 'type_value' => 'add' ] ] );

		$this->assertSame( $before, $this->get_meta( $this->post_id ) );
	}
}
