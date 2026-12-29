<?php

use SearchRegex\Plugin;
use SearchRegex\Search;

/**
 * Bulk actions must only change the rows that match, and must change all of them
 */
class BulkSafetyApiTest extends SearchRegex_Api_Test {
	public function setUp(): void {
		parent::setUp();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$this->setNonce();
	}

	private function create_posts( int $count, string $title ) {
		for ( $i = 1; $i <= $count; $i++ ) {
			$this->factory->post->create( [ 'post_title' => "$title $i", 'post_name' => "sr-$title-$i", 'post_content' => 'x', 'post_excerpt' => 'x' ] );
		}
	}

	private function count_posts( string $title = '' ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $title . '%' ) );
	}

	private function search( array $params ) {
		return $this->callApi( 'search', array_merge( [ 'source' => [ 'posts' ], 'perPage' => 25, 'save' => true ], $params ), 'POST' );
	}

	/**
	 * Follow `progress.next`, as the admin screen does
	 */
	private function save_all( array $params ) {
		$page = 0;
		$cursor = '';

		for ( $requests = 0; $page !== false && $requests < 20; $requests++ ) {
			$result = $this->search( array_merge( $params, [ 'page' => $page, 'cursor' => $cursor ] ) );
			$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
			$page = $result->data['progress']['next'];
			$cursor = $result->data['progress']['cursor'] ?? '';
		}

		$this->assertFalse( $page, 'Did not finish' );
	}

	private function get_filter( array $item, string $type = 'posts' ) {
		return [
			'type' => $type,
			'items' => [ $item ],
		];
	}

	public static function provide_searches() {
		return [
			'plain' => [ 'zebra', [] ],
			'regex' => [ 'zebra \d+', [ 'regex' ] ],
		];
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testDeleteOnlyRemovesMatchesOnEveryPage( $phrase, $flags ) {
		$this->create_posts( 30, 'zebra' );
		$this->create_posts( 10, 'lion' );
		$this->create_posts( 30, 'zebra' );

		$this->save_all( [ 'action' => 'delete', 'searchPhrase' => $phrase, 'searchFlags' => $flags ] );

		$this->assertSame( 0, $this->count_posts( 'zebra' ) );
		$this->assertSame( 10, $this->count_posts( 'lion' ) );
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testReplaceChangesEveryPage( $phrase, $flags ) {
		$this->create_posts( 60, 'zebra' );

		$this->save_all( [ 'action' => 'replace', 'searchPhrase' => $phrase, 'searchFlags' => $flags, 'replacement' => 'horse' ] );

		$this->assertSame( 0, $this->count_posts( 'zebra' ) );
		$this->assertSame( 60, $this->count_posts( 'horse' ) );
	}

	public function testReplacementContainingSearchIsOnlyReplacedOnce() {
		$this->create_posts( 60, 'zebra' );

		$this->save_all( [ 'action' => 'replace', 'searchPhrase' => 'zebra', 'replacement' => 'zebras' ] );

		$this->assertSame( 60, $this->count_posts( 'zebras' ) );
		$this->assertSame( 0, $this->count_posts( 'zebrass' ) );
	}

	public function testRenamedOptionsStillMatchingAreReplacedOnceAcrossPages() {
		$this->setNetworkAdmin();
		for ( $i = 0; $i < 50; $i++ ) {
			add_option( 'sr_old_' . $i, 'value-' . $i, '', $i % 2 === 0 );
			$this->assertSame( 'value-' . $i, get_option( 'sr_old_' . $i ) );
			$this->assertFalse( get_option( 'sr_old_new_' . $i ) );
		}

		$this->save_all( [ 'source' => [ 'options' ], 'action' => 'replace', 'searchPhrase' => 'sr_old_', 'replacement' => 'sr_old_new_' ] );

		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertFalse( get_option( 'sr_old_' . $i ) );
			$this->assertSame( 'value-' . $i, get_option( 'sr_old_new_' . $i ) );
		}
	}

	public static function provide_regex_flags() {
		return [
			'plain' => [ 'zebra', [] ],
			'regex' => [ 'zebra \d+', [ 'regex' ] ],
		];
	}

	/**
	 * @dataProvider provide_regex_flags
	 */
	public function testEveryPageIsChangedWhenTheChangeAffectsTheFilter( $phrase, $flags ) {
		$this->create_posts( 60, 'zebra' );

		$this->save_all(
			[
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => 'post_status', 'operation' => 'replace', 'values' => [ 'draft' ] ] ],
				'searchPhrase' => $phrase,
				'searchFlags' => $flags,
				'filters' => [ $this->get_filter( [ 'column' => 'post_status', 'logic' => 'include', 'values' => [ 'publish' ] ] ) ],
			]
		);

		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='post' AND post_status='publish'" ) );
	}

	public function testEveryPageIsChangedWhenSavingAddsRowsToAnotherSource() {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->postmeta}" );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->factory->post->create( [ 'post_title' => 't', 'post_name' => "zebra-$i", 'post_status' => 'publish' ] );
		}

		$this->save_all( [ 'source' => [ 'posts', 'post-meta' ], 'action' => 'replace', 'searchPhrase' => 'zebra', 'replacement' => 'horse' ] );

		$this->assertSame( 50, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='post' AND post_name LIKE 'horse-%'" ) );
		// The old slugs that WordPress remembered during the run are left alone, so redirects keep working
		$this->assertSame( 50, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key='_wp_old_slug' AND meta_value LIKE 'zebra-%'" ) );
	}

	public function testDeleteLeavesRowsThatOnlyMatchBecauseOfAnEarlierDelete() {
		$pages = $this->factory->post->create_many( 26, [ 'post_type' => 'page' ] );
		// Deleting a page moves its children up to the top level, which then match the search
		$child = $this->factory->post->create( [ 'post_type' => 'page', 'post_parent' => $pages[0] ] );

		$this->save_all( [ 'action' => 'delete', 'filters' => [ $this->get_filter( [ 'column' => 'post_parent', 'logic' => 'equals', 'startValue' => 0 ] ) ] ] );

		$this->assertSame( [ $child ], get_posts( [ 'post_type' => 'page', 'fields' => 'ids', 'numberposts' => -1 ] ) );
	}

	/**
	 * @dataProvider provide_searches
	 */
	public function testDeleteLeavesRowsThatStartMatching( $phrase, $flags ) {
		$this->create_posts( 30, 'zebra' );
		$this->create_posts( 1, 'lion' );
		$params = [ 'action' => 'delete', 'searchPhrase' => $phrase, 'searchFlags' => $flags ];

		$first = $this->search( $params );
		$lion = get_posts( [ 's' => 'lion', 'fields' => 'ids' ] )[0];
		wp_update_post( [ 'ID' => $lion, 'post_title' => 'zebra 99' ] );
		$this->search( array_merge( $params, [ 'page' => 25, 'cursor' => $first->data['progress']['cursor'] ] ) );

		$this->assertSame( [ $lion ], get_posts( [ 'fields' => 'ids', 'numberposts' => -1 ] ) );
	}

	public function testDeleteSkipsRowsThatStopMatching() {
		$this->create_posts( 30, 'zebra' );
		$first = $this->search( [ 'action' => 'delete', 'searchPhrase' => 'zebra' ] );
		$remaining = get_posts( [ 'fields' => 'ids', 'numberposts' => -1 ] );
		wp_update_post( [ 'ID' => $remaining[0], 'post_title' => 'lion', 'post_name' => 'lion' ] );

		$this->search( [ 'action' => 'delete', 'searchPhrase' => 'zebra', 'page' => 25, 'cursor' => $first->data['progress']['cursor'] ] );

		$this->assertSame( [ $remaining[0] ], get_posts( [ 'fields' => 'ids', 'numberposts' => -1 ] ) );
	}

	public function testDeleteCannotContinueWithoutItsRecordedRows() {
		$this->create_posts( 30, 'zebra' );

		// A cursor with no record, or with one that doesn't exist
		foreach ( [ '0:25:999999', '0:25:999999:missing' ] as $cursor ) {
			$result = $this->search( [ 'action' => 'delete', 'searchPhrase' => 'zebra', 'page' => 25, 'cursor' => $cursor ] );
			$this->assertSame( 400, $result->status );
		}

		$this->assertSame( 30, $this->count_posts( 'zebra' ) );
	}

	public function testContinuingASaveNeedsACursor() {
		$this->create_posts( 30, 'zebra' );

		foreach ( [ '', 'nonsense', '0:1:2,3' ] as $cursor ) {
			$result = $this->search( [ 'action' => 'delete', 'searchPhrase' => 'zebra', 'page' => 25, 'cursor' => $cursor ] );
			$this->assertSame( 400, $result->status );
		}

		$this->assertSame( 30, $this->count_posts( 'zebra' ) );
	}

	public function testMetaFilterWithoutAnOperatorSurvivesAPreset() {
		$preset = new Search\Preset( [ 'name' => 'p', 'action' => 'delete', 'source' => [ 'posts' ], 'filters' => [ $this->get_filter( [ 'column' => 'meta', 'key' => 'colour' ] ) ] ] );
		$this->assertTrue( $preset->create() );
		$item = ( new Search\Preset( $preset->to_json() ) )->to_json()['search']['filters'][0]['items'][0];

		$this->assertSame( 'colour', $item['key'] );
		$this->assertSame( 'equals', $item['keyLogic'] );
	}

	public function testOptionIsNotRenamedOntoANameThatRejectsItsValue() {
		$this->setNetworkAdmin();
		add_option( 'sr_precious', 'precious' );
		delete_option( 'new_admin_email' );

		$result = $this->search( [ 'source' => [ 'options' ], 'action' => 'replace', 'searchPhrase' => 'sr_precious', 'replacement' => 'new_admin_email' ] );

		$this->assertSame( 200, $result->status );
		$this->assertCount( 1, $result->data['errors'] );
		$this->assertSame( 'precious', get_option( 'sr_precious' ) );
		$this->assertFalse( get_option( 'new_admin_email' ) );
	}

	public function testRowThatCannotBeSavedDoesNotStopTheOthers() {
		$this->setNetworkAdmin();
		add_option( 'sr_one_from', 'a' );
		add_option( 'sr_two_from', 'b' );
		add_option( 'sr_two_to', 'taken' );
		add_option( 'sr_three_from', 'c' );

		$page = 0;
		$cursor = '';
		$errors = [];
		$saved = 0;

		// One row per page, so the run has to continue past the failure
		for ( $requests = 0; $page !== false && $requests < 10; $requests++ ) {
			$result = $this->search( [ 'source' => [ 'options' ], 'action' => 'replace', 'searchPhrase' => '_from', 'replacement' => '_to', 'perPage' => 25, 'page' => $page, 'cursor' => $cursor ] );
			$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
			$errors = array_merge( $errors, $result->data['errors'] ?? [] );
			$saved += $result->data['progress']['rows'];
			$page = $result->data['progress']['next'];
			$cursor = $result->data['progress']['cursor'] ?? '';
		}

		$this->assertSame( 2, $saved );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'WordPress Options', $errors[0]['source_name'] );
		$this->assertNotSame( '', $errors[0]['message'] );
		$this->assertSame( 'a', get_option( 'sr_one_to' ) );
		$this->assertSame( 'b', get_option( 'sr_two_from' ) );
		$this->assertSame( 'taken', get_option( 'sr_two_to' ) );
		$this->assertSame( 'c', get_option( 'sr_three_to' ) );
	}

	public function testRowThatCannotBeDeletedIsListed() {
		$this->create_posts( 3, 'zebra' );
		global $wpdb;
		$kept = (int) $wpdb->get_var( "SELECT MIN(ID) FROM {$wpdb->posts}" );
		add_filter( 'pre_delete_post', fn( $delete, $post ) => $post->ID === $kept ? false : $delete, 10, 2 );

		$result = $this->search( [ 'action' => 'delete', 'searchPhrase' => 'zebra' ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 2, $result->data['progress']['rows'] );
		$this->assertSame( [ $kept ], array_column( $result->data['errors'], 'row_id' ) );
		$this->assertSame( 'Failed to delete post', $result->data['errors'][0]['message'] );
		$this->assertSame( 1, $this->count_posts( 'zebra' ) );
	}

	public function testRowRemovedByAnEarlierDeleteIsNotAFailure() {
		$this->create_posts( 1, 'zebra' );
		global $wpdb;
		add_post_meta( (int) $wpdb->get_var( "SELECT MIN(ID) FROM {$wpdb->posts}" ), 'colour', 'zebra' );

		// The meta data is read before the post is deleted, which also deletes it
		$result = $this->search( [ 'action' => 'delete', 'source' => [ 'posts', 'post-meta' ], 'searchPhrase' => 'zebra' ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertArrayNotHasKey( 'errors', $result->data );
		$this->assertSame( 0, $this->count_posts( 'zebra' ) );
	}

	public function testBulkReplaceInsertsShortcodesInMatchedColumnsAsText() {
		add_shortcode( 'upper', fn( $atts, $content ) => strtoupper( (string) $content ) );
		$id = $this->factory->post->create( [ 'post_title' => 't', 'post_content' => 'zebra [upper]horse[/upper]' ] );

		$bulk = new Search\Bulk_Replace( 'posts', 'zebra', '[value]', [] );
		$bulk->replace( array_map( fn( $row ) => $row->get_row_id(), $bulk->find() ) );
		clean_post_cache( $id );

		$this->assertSame( 'zebra [upper]horse[/upper] [upper]horse[/upper]', get_post( $id )->post_content );
		remove_shortcode( 'upper' );
	}

	public function testHookOnlyRunsForMatches() {
		$this->create_posts( 3, 'zebra' );
		$this->create_posts( 5, 'lion' );
		$called = [];
		add_action(
			'sr_test_hook', function ( $row, $row_id ) use ( &$called ) {
				$called[] = get_the_title( $row_id );
			}, 10, 2
		);

		$this->save_all( [ 'action' => 'action', 'actionOption' => [ 'hook' => 'sr_test_hook' ], 'searchPhrase' => 'zebra \d', 'searchFlags' => [ 'regex' ] ] );

		$this->assertSame( [ 'zebra 1', 'zebra 2', 'zebra 3' ], $called );
	}

	public function provide_bad_filters() {
		return [
			'unknown column' => [ [ $this->get_filter( [ 'column' => 'post_titel', 'logic' => 'equals', 'value' => 'zzz' ] ) ], 'post_titel' ],
			'unknown source' => [ [ $this->get_filter( [ 'column' => 'post_title', 'logic' => 'equals', 'value' => 'zzz' ], 'comment' ) ], 'comment' ],
			'bad date' => [ [ $this->get_filter( [ 'column' => 'post_date', 'logic' => 'less', 'startValue' => 'cats' ] ) ], 'Date' ],
			'no value' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => '' ] ) ], 'ID' ],
			'greater with only an end' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'greater', 'endValue' => 100 ] ) ], 'ID' ],
			'less with only an end' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'less', 'endValue' => 100 ] ) ], 'ID' ],
			'equals with only an end' => [ [ $this->get_filter( [ 'column' => 'post_parent', 'logic' => 'equals', 'endValue' => 100 ] ) ], 'Parent' ],
			'notequals with only an end' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'notequals', 'endValue' => 100 ] ) ], 'ID' ],
			'range with only a start' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'range', 'startValue' => 1 ] ) ], 'ID' ],
			'range with only an end' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'range', 'startValue' => '', 'endValue' => 999999 ] ) ], 'ID' ],
			'notrange with only a start' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'notrange', 'startValue' => 100 ] ) ], 'ID' ],
			'notrange with only an end' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'notrange', 'endValue' => 100 ] ) ], 'ID' ],
			'not a number' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'greater', 'startValue' => 'cats' ] ) ], 'ID' ],
			'untouched meta' => [ [ $this->get_filter( [ 'column' => 'meta' ] ) ], 'Meta' ],
			'only a meta value logic' => [ [ $this->get_filter( [ 'column' => 'meta', 'valueLogic' => 'any' ] ) ], 'Meta' ],
			'reversed range' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'range', 'startValue' => 100, 'endValue' => 10 ] ) ], 'ID' ],
			'reversed notrange' => [ [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'notrange', 'startValue' => 999999, 'endValue' => 10 ] ) ], 'ID' ],
			'no meta value' => [ [ $this->get_filter( [ 'column' => 'meta', 'key' => 'colour', 'keyLogic' => 'equals', 'value' => '', 'valueLogic' => 'equals' ] ) ], 'Meta' ],
			'no meta key' => [ [ $this->get_filter( [ 'column' => 'meta', 'key' => '', 'keyLogic' => 'equals', 'value' => 'red', 'valueLogic' => 'equals' ] ) ], 'Meta' ],
			'too many' => [ array_fill( 0, 21, $this->get_filter( [ 'column' => 'post_title', 'logic' => 'contains', 'value' => 'zebra' ] ) ), '20' ],
		];
	}

	/**
	 * @dataProvider provide_bad_filters
	 */
	public function testBadFilterIsAnError( $filters, $message ) {
		$this->create_posts( 3, 'zebra' );
		foreach ( get_posts( [ 'fields' => 'ids' ] ) as $id ) {
			add_post_meta( $id, 'colour', 'red' );
		}

		$result = $this->search( [ 'action' => 'delete', 'filters' => $filters ] );

		$this->assertSame( 400, $result->status );
		$this->assertStringContainsString( $message, $result->data['message'] );
		$this->assertSame( 3, $this->count_posts( 'zebra' ) );
	}

	public static function provide_complete_numbers() {
		return [
			'zero' => [ [ 'column' => 'post_parent', 'logic' => 'equals', 'startValue' => 0 ], 3 ],
			'string' => [ [ 'column' => 'ID', 'logic' => 'greater', 'startValue' => '0' ], 3 ],
			'range from zero' => [ [ 'column' => 'ID', 'logic' => 'range', 'startValue' => 0, 'endValue' => 999999 ], 3 ],
			'notrange' => [ [ 'column' => 'ID', 'logic' => 'notrange', 'startValue' => 0, 'endValue' => 999999 ], 0 ],
			'has owner' => [ [ 'column' => 'post_author', 'logic' => 'has', 'startValue' => '', 'endValue' => '' ], 3 ],
			'no owner' => [ [ 'column' => 'post_author', 'logic' => 'hasnot', 'startValue' => '', 'endValue' => '' ], 0 ],
		];
	}

	/**
	 * @dataProvider provide_complete_numbers
	 */
	public function testCompleteNumberFilterIsAllowed( $item, $expected ) {
		$author = $this->factory->user->create();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->factory->post->create( [ 'post_author' => $author ] );
		}

		$result = $this->search( [ 'save' => false, 'filters' => [ $this->get_filter( $item ) ] ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertCount( $expected, $result->data['results'] );
	}

	public function testPresetKeepsNumberFilterIncomplete() {
		$this->create_posts( 3, 'zebra' );
		$preset = new Search\Preset(
			[
				'name' => 'Incomplete',
				'search' => [
					'source' => [ 'posts' ],
					'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'greater', 'endValue' => 100 ] ) ],
				],
			]
		);

		$filters = $preset->to_json()['search']['filters'];
		$this->assertCount( 1, $filters );

		$result = $this->search( [ 'action' => 'delete', 'filters' => $filters ] );
		$this->assertSame( 400, $result->status );
		$this->assertSame( 3, $this->count_posts( 'zebra' ) );
	}

	public function testAnyKeyAndAnyValueMetaFilterDeletesNothing() {
		$this->create_posts( 3, 'zebra' );
		$filter = $this->get_filter( [ 'column' => 'meta', 'keyLogic' => 'any', 'valueLogic' => 'any' ] );

		$result = $this->search( [ 'action' => 'delete', 'filters' => [ $filter ] ] );

		$this->assertSame( 400, $result->status );
		$this->assertSame( 3, $this->count_posts( 'zebra' ) );
	}

	public static function provide_meta_filters_with_one_side_any() {
		return [
			'any key' => [ [ 'column' => 'meta', 'key' => 'ignored', 'keyLogic' => 'any', 'value' => 'red', 'valueLogic' => 'equals' ] ],
			'any value' => [ [ 'column' => 'meta', 'key' => 'colour', 'keyLogic' => 'equals', 'value' => 'ignored', 'valueLogic' => 'any' ] ],
		];
	}

	/**
	 * @dataProvider provide_meta_filters_with_one_side_any
	 */
	public function testLeftoverTextBesideAnyIsIgnored( $item ) {
		$this->create_posts( 2, 'zebra' );
		global $wpdb;
		add_post_meta( (int) $wpdb->get_var( "SELECT MIN(ID) FROM {$wpdb->posts}" ), 'colour', 'red' );

		$this->save_all( [ 'action' => 'delete', 'filters' => [ $this->get_filter( $item ) ] ] );

		$this->assertSame( 1, $this->count_posts( 'zebra' ) );
	}

	public function testUsersCannotBeDeleted() {
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$this->create_posts( 1, 'zebra' );
		$user_id = $this->factory->user->create( [ 'display_name' => 'zebra' ] );

		$result = $this->callApi( "source/user/row/$user_id/delete", [], 'POST' );
		$this->assertSame( 400, $result->status );

		// Nothing is deleted from the other source
		$result = $this->search( [ 'action' => 'delete', 'source' => [ 'posts', 'user' ], 'searchPhrase' => 'zebra' ] );
		$this->assertSame( 400, $result->status );
		$this->assertSame( 'searchregex_delete', $result->data['code'] );

		$this->assertSame( 1, $this->count_posts( 'zebra' ) );
		$this->assertNotFalse( get_user_by( 'id', $user_id ) );
	}

	public static function provide_dates() {
		return [
			'string' => [ '2015-01-01T00:00:00.000Z' ],
			'timestamp saved by an earlier version' => [ 1420070400 ],
		];
	}

	/**
	 * @dataProvider provide_dates
	 */
	public function testPresetKeepsDates( $date ) {
		delete_option( Search\Preset::OPTION_NAME );
		$preset = new Search\Preset(
			[
				'name' => 'Old posts',
				'search' => [
					'source' => [ 'posts' ],
					'action' => 'modify',
					'actionOption' => [
						[
							'column' => 'post_date',
							'source' => 'posts',
							'operation' => 'set',
							'value' => $date,
						],
					],
					'filters' => [ $this->get_filter( [ 'column' => 'post_date', 'logic' => 'less', 'startValue' => $date ] ) ],
				],
			]
		);
		$preset->create();
		( new Search\Preset( [ 'name' => 'Another' ] ) )->create();

		$search = Search\Preset::get( $preset->get_id() )->to_json()['search'];

		$this->assertCount( 1, $search['filters'] );
		$this->assertSame( '2015-01-01T00:00:00', $search['filters'][0]['items'][0]['startValue'] );
		$this->assertSame( 1420070400, strtotime( $search['actionOption'][0]['value'] ) );
	}

	public static function provide_customizer_users() {
		return [ 'no customize capability' => [ false ], 'with customize capability' => [ true ] ];
	}

	/**
	 * @dataProvider provide_customizer_users
	 */
	public function testDelegatedUserCannotPublishCustomizerChanges( $can_customize ) {
		update_option( 'blogname', 'original' );
		$id = $this->factory->post->create( [ 'post_status' => 'draft' ] );
		$this->setEditor();
		wp_get_current_user()->add_cap( Plugin\Capabilities::CAP_DELEGATED );
		if ( $can_customize ) {
			// WordPress maps `customize` to this
			wp_get_current_user()->add_cap( 'edit_theme_options' );
		}
		$this->assertSame( $can_customize, current_user_can( 'customize' ) );
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';

		$changes = [
			'post_type' => [ 'operation' => 'replace', 'values' => [ 'customize_changeset' ] ],
			'post_status' => [ 'operation' => 'replace', 'values' => [ 'publish' ] ],
			'post_content' => [ 'operation' => 'set', 'replaceValue' => '{"blogname":{"value":"owned","type":"option"}}' ],
		];
		$options = [];
		foreach ( $changes as $column => $change ) {
			$options[] = array_merge( [ 'source' => 'posts', 'column' => $column ], $change );
		}

		$result = $this->search(
			[
				'action' => 'modify',
				'actionOption' => $options,
				'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => $id ] ) ],
			]
		);

		wp_cache_flush();
		$this->assert_customizer_row_refused( $result );
		$this->assertSame( 'original', get_option( 'blogname' ) );
	}

	public static function provide_customizer_post_types() {
		return [ [ 'Customize_Changeset' ], [ 'customize_changeset!' ] ];
	}

	/**
	 * WordPress cleans up the post type before storing it
	 *
	 * @dataProvider provide_customizer_post_types
	 */
	public function testCustomizerPostTypeIsCheckedAsStored( $post_type ) {
		$id = $this->factory->post->create( [ 'post_status' => 'draft' ] );
		$this->setEditor();
		wp_get_current_user()->add_cap( Plugin\Capabilities::CAP_DELEGATED );

		$result = $this->search(
			[
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => 'post_type', 'operation' => 'replace', 'values' => [ $post_type ] ] ],
				'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => $id ] ) ],
			]
		);

		$this->assert_customizer_row_refused( $result );
		clean_post_cache( $id );
		$this->assertSame( 'post', get_post_type( $id ) );
	}

	public function testCustomizerDataNeedsUnfilteredHtml() {
		$id = $this->factory->post->create( [ 'post_status' => 'draft', 'post_type' => 'customize_changeset', 'post_content' => '{}', 'post_title' => 'before' ] );
		$this->setNonce();
		add_filter( 'map_meta_cap', fn( $caps, $cap ) => $cap === 'unfiltered_html' ? [ 'do_not_allow' ] : $caps, 10, 2 );

		$result = $this->search(
			[
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => 'post_title', 'operation' => 'set', 'replaceValue' => 'after' ] ],
				'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => $id ] ) ],
			]
		);

		$this->assert_customizer_row_refused( $result );
		clean_post_cache( $id );
		$this->assertSame( 'before', get_post( $id )->post_title );
	}

	private function assert_customizer_row_refused( $result ) {
		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( 0, $result->data['progress']['rows'] );
		$this->assertCount( 1, $result->data['errors'] );
		$this->assertStringContainsString( 'Customizer', $result->data['errors'][0]['message'] );
	}

	public static function provide_misunderstood_filters() {
		return [
			[ [ 'column' => 'post_status', 'logic' => 'notinclude', 'values' => [ 'publish' ] ] ],
			[ [ 'column' => 'post_title', 'logic' => 'not_equals', 'value' => 'x' ] ],
			[ [ 'column' => 'post_title', 'logic' => [ 'x' ], 'value' => 'x' ] ],
			[ [ 'column' => 'post_title', 'logic' => 'equals', 'value' => 'x', 'flags' => 'regex' ] ],
			[ [ 'column' => 'post_status', 'logic' => 'include', 'values' => [ [ 'publish' ] ] ] ],
			[ [ 'column' => 'meta', 'keyLogic' => 'equals', 'key' => [ 'x' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_misunderstood_filters
	 */
	public function testMisunderstoodFilterDeletesNothing( $item ) {
		$this->testInvalidRegexFilterDeletesNothing( $item );
	}

	public function testNotRangeExcludesBothEnds() {
		$this->setNonce();
		$ids = $this->factory->post->create_many( 3 );

		$this->search(
			[
				'action' => 'delete',
				'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'notrange', 'startValue' => $ids[1], 'endValue' => $ids[1] ] ) ],
			]
		);

		$this->assertNull( get_post( $ids[0] ) );
		$this->assertNotNull( get_post( $ids[1] ) );
		$this->assertNull( get_post( $ids[2] ) );
	}

	public static function provide_invalid_regex_filters() {
		return [
			[ [ 'column' => 'post_title', 'logic' => 'notcontains', 'value' => '(', 'flags' => [ 'regex' ] ] ],
			[ [ 'column' => 'meta', 'keyLogic' => 'notequals', 'key' => '(', 'keyFlags' => [ 'regex' ] ] ],
			[ [ 'column' => 'meta', 'valueLogic' => 'notcontains', 'value' => '(', 'valueFlags' => [ 'regex' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_invalid_regex_filters
	 */
	public function testInvalidRegexFilterDeletesNothing( $item ) {
		$this->setNonce();
		$id = $this->factory->post->create();

		$result = $this->search( [ 'action' => 'delete', 'filters' => [ $this->get_filter( $item ) ] ] );

		$this->assertSame( 400, $result->status, wp_json_encode( $result->data ) );
		$this->assertNotNull( get_post( $id ) );
	}

	public function testHookThatChangesTheRowsIsRunForAllOfThem() {
		$this->create_posts( 60, 'zebra' );
		$called = 0;
		add_action(
			'sr_delete_hook', function ( $row, $row_id ) use ( &$called ) {
				$called++;
				wp_delete_post( $row_id, true );
			}, 10, 2
		);

		$this->save_all( [ 'action' => 'action', 'actionOption' => [ 'hook' => 'sr_delete_hook' ], 'searchPhrase' => 'zebra' ] );

		$this->assertSame( 60, $called );
		$this->assertSame( 0, $this->count_posts( 'zebra' ) );
	}

	public function testRepeatedSourceIsChangedOnce() {
		$this->create_posts( 3, 'zebra' );

		$this->save_all( [ 'source' => [ 'posts', 'posts' ], 'action' => 'replace', 'searchPhrase' => 'zebra', 'replacement' => 'zebras' ] );

		$this->assertSame( 3, $this->count_posts( 'zebras' ) );
		$this->assertSame( 0, $this->count_posts( 'zebrass' ) );
	}

	public function testMetaExpressionFilterDeletesNothing() {
		$this->create_posts( 2, 'zebra' );
		$filter = $this->get_filter( [ 'column' => 'meta', 'key' => 'col.*', 'keyLogic' => 'notequals', 'keyFlags' => [ 'regex' ] ] );

		$result = $this->search( [ 'action' => 'delete', 'filters' => [ $filter ] ] );

		$this->assertSame( 400, $result->status );
		$this->assertSame( 2, $this->count_posts( 'zebra' ) );
	}

	public function testTermThatCannotBeDeletedIsListed() {
		$this->setNetworkAdmin();
		register_taxonomy( 'sr_gone', 'post' );
		$term = wp_insert_term( 'sr_orphan', 'sr_gone' );
		unregister_taxonomy( 'sr_gone' );

		$result = $this->search( [ 'source' => [ 'terms' ], 'action' => 'delete', 'searchPhrase' => 'sr_orphan' ] );

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertSame( [ $term['term_id'] ], array_column( $result->data['errors'], 'row_id' ) );
		$this->assertSame( 0, $result->data['progress']['rows'] );
	}

	public function testAdministratorCanChangeCustomizerData() {
		$this->setNetworkAdmin();
		$id = $this->factory->post->create( [ 'post_status' => 'draft', 'post_type' => 'customize_changeset', 'post_content' => '{}', 'post_title' => 'before' ] );

		$result = $this->search(
			[
				'action' => 'modify',
				'actionOption' => [ [ 'source' => 'posts', 'column' => 'post_title', 'operation' => 'set', 'replaceValue' => 'after' ] ],
				'filters' => [ $this->get_filter( [ 'column' => 'ID', 'logic' => 'equals', 'startValue' => $id ] ) ],
			]
		);

		$this->assertSame( 200, $result->status, wp_json_encode( $result->data ) );
		clean_post_cache( $id );
		$this->assertSame( 'after', get_post( $id )->post_title );
	}
}
