<?php

use SearchRegex\Source;

/**
 * WordPress only lets network administrators edit every option of a site
 */
class MultisiteOptionsTest extends SearchRegex_Api_Test {
	public function setUp(): void {
		parent::setUp();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only' );
		}

		$this->setNonce();
	}

	private function get_names() {
		$names = [];
		foreach ( Source\Manager::get_all_grouped( true ) as $group ) {
			$names = array_merge( $names, array_column( $group['sources'], 'name' ) );
		}

		return $names;
	}

	private function get_option_id() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name='sr_network'" );
	}

	private function replace_option() {
		return $this->callApi(
			'source/options/row/' . $this->get_option_id(),
			[
				'searchPhrase' => 'before',
				'searchFlags' => [],
				'replacement' => [ 'source' => 'options', 'column' => 'option_value', 'operation' => 'set', 'replaceValue' => 'after' ],
			],
			'POST'
		);
	}

	public function testSiteAdministratorCannotUseOptions() {
		add_option( 'sr_network', 'before' );
		$search = [ 'source' => [ 'options' ], 'searchPhrase' => 'before' ];

		$this->assertTrue( current_user_can( 'manage_options' ) );
		$this->assertNotContains( 'options', $this->get_names() );
		$this->assertContains( 'posts', $this->get_names() );
		$this->assertSame( 403, $this->callApi( 'search', $search, 'POST' )->status );
		$this->assertSame( 403, $this->replace_option()->status );
		$this->assertSame( 403, $this->callApi( 'source/options/row/' . $this->get_option_id() . '/delete', [], 'POST' )->status );
		$this->assertSame( 'before', get_option( 'sr_network' ) );
	}

	public function testNetworkAdministratorCanUseOptions() {
		grant_super_admin( get_current_user_id() );
		add_option( 'sr_network', 'before' );

		$this->assertContains( 'options', $this->get_names() );
		$this->assertSame( 200, $this->replace_option()->status );
		$this->assertSame( 'after', get_option( 'sr_network' ) );
	}
}
