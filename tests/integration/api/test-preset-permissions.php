<?php

use SearchRegex\Plugin;
use SearchRegex\Search;

class PresetPermissionsApiTest extends SearchRegex_Api_Test {
	private $preset_ids = [];

	public function setUp(): void {
		parent::setUp();

		delete_option( Search\Preset::OPTION_NAME );

		$this->preset_ids = [
			'posts' => $this->createPreset( 'Posts', [ 'source' => [ 'posts' ], 'searchPhrase' => 'cat' ] ),
			'options' => $this->createPreset( 'Options', [ 'source' => [ 'options' ], 'searchPhrase' => 'cat' ] ),
			'user' => $this->createPreset( 'Users', [ 'source' => [ 'posts', 'user' ], 'searchPhrase' => 'cat' ] ),
			'action' => $this->createPreset(
				'Action', [
					'source' => [ 'posts' ],
					'action' => 'action',
					'actionOption' => [ 'hook' => 'init' ],
				]
			),
		];
	}

	private function createPreset( $name, array $search ) {
		$preset = new Search\Preset( array_merge( [ 'name' => $name ], $search ) );
		$preset->create();

		return $preset->get_id();
	}

	private function setDelegatedUser() {
		$this->setEditor();
		wp_get_current_user()->add_cap( Plugin\Capabilities::CAP_DELEGATED );
	}

	private function getPresetNames( array $presets ) {
		$names = array_map( fn( $preset ) => $preset['name'], $presets );
		sort( $names );

		return $names;
	}

	public function testIncompleteFiltersCannotBroadenSavedPresets() {
		$this->setNonce();
		$before = Search\Preset::get_all();
		$invalid = [
			[ 'column' => 'post_date', 'logic' => 'less', 'startValue' => '' ],
			[ 'column' => 'ID', 'logic' => 'greater', 'startValue' => '', 'endValue' => '' ],
			[ 'column' => 'ID', 'logic' => 'greater', 'startValue' => 'cats' ],
		];

		foreach ( $invalid as $item ) {
			$params = [
				'name' => 'Delete',
				'action' => 'delete',
				'source' => [ 'posts' ],
				'filters' => [
					[ 'type' => 'posts', 'items' => [ [ 'column' => 'post_type', 'logic' => 'include', 'values' => [ 'post' ] ] ] ],
					[ 'type' => 'posts', 'items' => [ $item ] ],
				],
			];

			foreach ( [ 'preset', 'preset/id/' . $this->preset_ids['posts'] ] as $route ) {
				$result = $this->callApi( $route, $params, 'POST' );
				$this->assertSame( 400, $result->status, wp_json_encode( $result->data ) );
				$this->assertSame( 'searchregex_filter', $result->data['code'] );
			}
		}

		$this->assertSame( $before, Search\Preset::get_all() );
	}

	public function testImportKeepsOnlyCompleteFilters() {
		$this->setNonce();
		$file = wp_tempnam( 'presets.json' );
		$preset = fn( $value ) => [
			'name' => 'Filtered',
			'search' => [
				'source' => [ 'posts' ],
				'filters' => [ [ 'type' => 'posts', 'items' => [ [ 'column' => 'ID', 'logic' => 'greater', 'startValue' => $value ] ] ] ],
			],
		];

		try {
			file_put_contents( $file, wp_json_encode( [ $preset( '' ) ] ) );
			$this->assertWPError( Search\Preset::import( $file ) );

			file_put_contents( $file, wp_json_encode( [ $preset( '' ), $preset( 0 ) ] ) );
			$this->assertSame( [ 'imported' => 1, 'skipped' => 1 ], Search\Preset::import( $file ) );
		} finally {
			unlink( $file );
		}

		$imported = wp_list_filter( Search\Preset::get_all(), [ 'name' => 'Filtered' ] );
		$this->assertCount( 1, $imported );
		$this->assertSame( 0, reset( $imported )['search']['filters'][0]['items'][0]['startValue'] );
	}

	public function testSiteAdministratorDoesNotSeeNetworkPresets() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite' );
		}

		$this->setNonce();

		$result = $this->callApi( 'preset' );

		$this->assertEquals( [ 'Action', 'Posts' ], $this->getPresetNames( $result->data['presets'] ) );
	}

	public function testAdministratorSeesAllPresets() {
		$this->setNetworkAdmin();

		$result = $this->callApi( 'preset' );

		$this->assertEquals( 200, $result->status );
		$this->assertEquals( [ 'Action', 'Options', 'Posts', 'Users' ], $this->getPresetNames( $result->data['presets'] ) );
	}

	public function testDelegatedUserOnlySeesAccessiblePresets() {
		$this->setDelegatedUser();

		$result = $this->callApi( 'preset' );
		$this->assertEquals( 200, $result->status );
		$this->assertEquals( [ 'Posts' ], $this->getPresetNames( $result->data['presets'] ) );

		$this->assertEquals( [ 'Posts' ], $this->getPresetNames( Search\Preset::get_available() ) );
	}

	public function testDelegatedUserCannotCreateRestrictedPresets() {
		$this->setDelegatedUser();

		$requests = [
			[ 'name' => 'New', 'source' => [ 'options' ] ],
			[ 'name' => 'New', 'source' => [ 'posts', 'user-meta' ] ],
			[ 'name' => 'New', 'source' => [ 'posts' ], 'action' => 'action', 'actionOption' => [ 'hook' => 'init' ] ],
		];

		foreach ( $requests as $request ) {
			$result = $this->callApi( 'preset', $request, 'POST' );

			$this->assertEquals( 403, $result->status, wp_json_encode( $request ) );
		}

		$this->assertCount( 4, Search\Preset::get_all() );
	}

	public function testDelegatedUserCanCreateOrdinaryPreset() {
		$this->setDelegatedUser();

		$result = $this->callApi( 'preset', [ 'name' => 'New', 'source' => [ 'comment' ] ], 'POST' );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertEquals( [ 'New', 'Posts' ], $this->getPresetNames( $result->data['presets'] ) );
	}

	public function testDelegatedUserCannotUpdateOrDeleteRestrictedPresets() {
		$this->setDelegatedUser();

		foreach ( [ 'options', 'user', 'action' ] as $key ) {
			$id = $this->preset_ids[ $key ];

			$update = $this->callApi( 'preset/id/' . $id, [ 'name' => 'Changed', 'source' => [ 'posts' ] ], 'POST' );
			$this->assertEquals( 404, $update->status, $key );

			$delete = $this->callApi( 'preset/id/' . $id . '/delete', [], 'POST' );
			$this->assertEquals( 404, $delete->status, $key );
		}

		$this->assertCount( 4, Search\Preset::get_all() );
	}

	public function testDelegatedUserCannotMakePresetRestricted() {
		$this->setDelegatedUser();
		$id = $this->preset_ids['posts'];

		$requests = [
			[ 'name' => 'Posts', 'source' => [ 'options' ] ],
			[ 'name' => 'Posts', 'action' => 'action', 'actionOption' => [ 'hook' => 'init' ] ],
		];

		foreach ( $requests as $request ) {
			$result = $this->callApi( 'preset/id/' . $id, $request, 'POST' );

			$this->assertEquals( 403, $result->status, wp_json_encode( $request ) );
		}

		$this->assertTrue( Search\Preset::get( $id )->can_access() );
	}

	public function testDelegatedUserCanUpdateAndDeleteOrdinaryPreset() {
		$this->setDelegatedUser();
		$id = $this->preset_ids['posts'];

		$update = $this->callApi( 'preset/id/' . $id, [ 'name' => 'Changed', 'source' => [ 'comment' ] ], 'POST' );
		$this->assertEquals( 200, $update->status, wp_json_encode( $update->data ) );
		$this->assertEquals( 'Changed', $update->data['current']['name'] );

		$delete = $this->callApi( 'preset/id/' . $id . '/delete', [], 'POST' );
		$this->assertEquals( 200, $delete->status, wp_json_encode( $delete->data ) );
		$this->assertCount( 3, Search\Preset::get_all() );
	}

	public function testDelegatedUserImportSkipsRestrictedPresets() {
		$this->setDelegatedUser();

		$file = wp_tempnam( 'presets.json' );
		file_put_contents(
			$file, wp_json_encode(
				[
					[ 'name' => 'Imported posts', 'search' => [ 'source' => [ 'posts' ] ] ],
					[ 'name' => 'Imported options', 'search' => [ 'source' => [ 'options' ] ] ],
					[ 'name' => 'Imported action', 'search' => [ 'source' => [ 'posts' ], 'action' => 'action', 'actionOption' => [ 'hook' => 'init' ] ] ],
				]
			)
		);

		$this->assertSame(
			[
				'imported' => 1,
				'skipped' => 2,
			],
			Search\Preset::import( $file )
		);
		unlink( $file );

		$this->assertEquals( [ 'Imported posts', 'Posts' ], $this->getPresetNames( Search\Preset::get_available() ) );
	}

	public function testAdministratorImportSkipsNothing() {
		$this->setNetworkAdmin();

		$file = wp_tempnam( 'presets.json' );
		file_put_contents( $file, wp_json_encode( [ [ 'name' => 'Imported options', 'search' => [ 'source' => [ 'options' ] ] ] ] ) );

		$this->assertSame(
			[
				'imported' => 1,
				'skipped' => 0,
			],
			Search\Preset::import( $file )
		);
		unlink( $file );
	}

	public function testDelegatedUserExportOnlyContainsAccessiblePresets() {
		$this->setDelegatedUser();

		$result = $this->callApi( 'preset', [ 'force' => true ] );

		$this->assertEquals( 200, $result->status );
		$this->assertEquals( [ 'Posts' ], $this->getPresetNames( $result->data ) );
	}

	private function getNestedUpdate( array $search ) {
		return [
			'name' => 'Posts',
			'search' => array_merge( [ 'searchPhrase' => 'cat' ], $search ),
		];
	}

	public function testDelegatedUserCannotMakePresetRestrictedWithNestedSearch() {
		$this->setDelegatedUser();
		$id = $this->preset_ids['posts'];

		$requests = [
			$this->getNestedUpdate( [ 'source' => [ 'options' ] ] ),
			$this->getNestedUpdate( [ 'source' => [ 'posts', 'user' ] ] ),
			$this->getNestedUpdate( [ 'source' => [ 'posts' ], 'action' => 'action', 'actionOption' => [ 'hook' => 'init' ] ] ),
		];

		foreach ( $requests as $request ) {
			$result = $this->callApi( 'preset/id/' . $id, $request, 'POST' );

			$this->assertEquals( 403, $result->status, wp_json_encode( $request ) );
		}

		$this->assertEquals( [ 'posts' ], Search\Preset::get( $id )->to_json()['search']['source'] );
	}

	public function testDelegatedUserCanUpdatePresetWithNestedSearch() {
		$this->setDelegatedUser();
		$id = $this->preset_ids['posts'];

		$result = $this->callApi( 'preset/id/' . $id, $this->getNestedUpdate( [ 'source' => [ 'comment' ] ] ), 'POST' );

		$this->assertEquals( 200, $result->status, wp_json_encode( $result->data ) );
		$this->assertEquals( [ 'comment' ], $result->data['current']['search']['source'] );
	}

	public function testSearchRejectsEmptySource() {
		$this->setDelegatedUser();

		$result = $this->callApi( 'search', [ 'source' => [] ], 'POST' );

		$this->assertEquals( 400, $result->status, wp_json_encode( $result->data ) );
	}

	public function testImportRejectsMultipleFiles() {
		$this->setNonce();

		$request = new WP_REST_Request( 'POST', '/search-regex/v1/preset/import' );
		$request->set_file_params( [ 'file' => [ 'tmp_name' => [ '/tmp/one', '/tmp/two' ] ] ] );
		$result = rest_do_request( $request );

		$this->assertEquals( 400, $result->status );
		$this->assertEquals( 'searchregex_import_preset', $result->data['code'] );
	}
}
