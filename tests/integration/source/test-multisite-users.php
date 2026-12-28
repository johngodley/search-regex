<?php

use SearchRegex\Source;

/**
 * The users and user meta tables are shared by every site in a network
 *
 * @group multisite
 */
class MultisiteUsersTest extends SearchRegex_Api_Test {
	public function set_up() {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only' );
		}
	}

	private function get_requests( $user_id ) {
		global $wpdb;

		$meta_id = $wpdb->get_var( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id=%d LIMIT 1", $user_id ) );

		return [
			[ 'search', [ 'source' => [ 'user' ] ], 'POST' ],
			[ 'search', [ 'source' => [ 'user-meta' ] ], 'POST' ],
			[ 'source/user/row/' . $user_id, [], 'GET' ],
			[ 'source/user-meta/row/' . $meta_id, [], 'GET' ],
			[ 'source/user/complete/user_email', [ 'value' => 'example' ], 'GET' ],
		];
	}

	public function testSiteAdministratorCannotChangeSuperAdminEmail() {
		$super = $this->factory->user->create( [ 'user_email' => 'super@example.com' ] );
		grant_super_admin( $super );
		$this->setNonce();
		$this->assertFalse( is_super_admin() );

		$this->callApi(
			'source/user/row/' . $super,
			[
				'source' => [ 'user' ],
				'searchFlags' => [],
				'replacement' => [
					'source' => 'user',
					'column' => 'user_email',
					'operation' => 'set',
					'replaceValue' => 'attacker@example.com',
				],
			],
			'POST'
		);

		clean_user_cache( $super );
		$this->assertSame( 'super@example.com', get_userdata( $super )->user_email );
	}

	public function testSiteAdministratorCannotAccessNetworkUsers() {
		$user_id = $this->factory->user->create();
		$this->setNonce();

		foreach ( $this->get_requests( $user_id ) as $request ) {
			$result = $this->callApi( $request[0], $request[1], $request[2] );

			$this->assertSame( 403, $result->status, $request[0] );
		}

		$names = array_column( $this->callApi( 'source' )->data, 'name' );
		$this->assertNotContains( 'user', $names );
		$this->assertNotContains( 'user-meta', $names );
		$this->assertContains( 'posts', $names );
	}

	public function testSuperAdminCanAccessNetworkUsers() {
		$user_id = $this->factory->user->create();
		$this->setNonce();
		grant_super_admin( get_current_user_id() );

		foreach ( $this->get_requests( $user_id ) as $request ) {
			$result = $this->callApi( $request[0], $request[1], $request[2] );

			$this->assertSame( 200, $result->status, $request[0] . wp_json_encode( $result->data ) );
		}
	}

	public function testUserMetaUsesNetworkTableOnSubsite() {
		global $wpdb;

		switch_to_blog( $this->factory->blog->create() );
		$sources = Source\Manager::get( [ 'user-meta' ], [] );
		$table = $sources[0]->get_table_name();
		restore_current_blog();

		$this->assertSame( $wpdb->usermeta, $table );
	}
}
