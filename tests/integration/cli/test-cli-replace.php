<?php

use SearchRegex\Cli\Search_Regex_CLI;
use WP_CLI\Loggers\Execution;

class CliReplaceTest extends SearchRegex_Api_Test {
	/** @var mixed */
	private $previous_logger;

	/** @var int */
	private $exit_code = 0;

	public static function set_up_before_class() {
		parent::set_up_before_class();

		if ( ! defined( 'WP_CLI_ROOT' ) ) {
			define( 'WP_CLI_ROOT', PLUGIN_PATH . '/vendor/wp-cli/wp-cli' );
		}
		require_once WP_CLI_ROOT . '/php/utils.php';
	}

	public function set_up() {
		parent::set_up();

		$this->previous_logger = WP_CLI::get_logger();
		$this->capture_exit( true );
		for ( $i = 0; $i < 60; $i++ ) {
			$this->factory->post->create( [ 'post_title' => 'zebra ' . $i, 'post_name' => 'sr-' . $i, 'post_content' => '', 'post_excerpt' => '' ] );
		}
	}

	public function tear_down() {
		WP_CLI::set_logger( $this->previous_logger );
		$this->capture_exit( false );
		parent::tear_down();
	}

	/**
	 * Make WP_CLI::error() throw an exception instead of ending PHPUnit
	 */
	private function capture_exit( $capture ) {
		Closure::bind(
			function () use ( $capture ) {
				WP_CLI::$capture_exit = $capture;
			}, null, WP_CLI::class
		)();
	}

	/**
	 * Run the command and return everything it outputs
	 */
	private function replace( array $args = [], $search = 'zebra', $replacement = 'horse' ) {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		$this->exit_code = 0;
		ob_start();
		try {
			( new Search_Regex_CLI() )->replace( [ $search, $replacement ], $args );
		} catch ( WP_CLI\ExitException $e ) {
			$this->exit_code = $e->getCode();
		} finally {
			$output = ob_get_clean();
		}

		return $output . $logger->stdout . $logger->stderr;
	}

	private function count_titles( $title ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='post' AND post_title LIKE %s", '%' . $title . '%' ) );
	}

	public function testReplacesEveryPage() {
		$output = $this->replace();

		$this->assertSame( 0, $this->count_titles( 'zebra' ) );
		$this->assertSame( 60, $this->count_titles( 'horse' ) );
		$this->assertStringContainsString( 'Replaced 60 results', $output );
		$this->assertSame( 0, $this->exit_code );
	}

	public function testRegexReplacesEveryPage() {
		$output = $this->replace( [ 'regex' => true ], 'zeb(ra)' );

		$this->assertSame( 60, $this->count_titles( 'horse' ) );
		$this->assertStringContainsString( 'Replaced 60 results', $output );
	}

	public function testReplacementContainingSearchIsOnlyReplacedOnce() {
		$this->replace( [], 'zebra', 'zebra zebra' );

		$this->assertSame( 60, $this->count_titles( 'zebra zebra' ) );
		$this->assertSame( 0, $this->count_titles( 'zebra zebra zebra' ) );
	}

	public function testLimitIsTheMostRowsReplaced() {
		$output = $this->replace( [ 'limit' => '10' ] );

		$this->assertSame( 10, $this->count_titles( 'horse' ) );
		$this->assertStringContainsString( 'Replaced 10 results', $output );
	}

	public function testDryRunCountsEveryPageAndChangesNothing() {
		$output = $this->replace( [ 'dry-run' => true ] );

		$this->assertSame( 0, $this->count_titles( 'horse' ) );
		$this->assertStringContainsString( 'Would replace 60 results', $output );
	}

	public function testIdenticalReplacementCountsNoWrites() {
		$this->assertStringContainsString( 'Would replace 0 results', $this->replace( [ 'dry-run' => true ], 'zebra', 'zebra' ) );
		$this->assertStringContainsString( 'Replaced 0 results', $this->replace( [], 'zebra', 'zebra' ) );
		$this->assertSame( 0, $this->exit_code );
		$this->assertSame( 60, $this->count_titles( 'zebra' ) );
	}

	public function testSerializedMatchesDoNotCountAsReplacements() {
		$id = $this->factory->post->create();
		add_post_meta( $id, 'sr_array', [ 'zebra' ] );
		add_post_meta( $id, 'sr_plain', 'zebra' );
		$args = [ 'source' => 'post-meta', 'format' => 'count' ];

		$this->assertStringContainsString( 'Would replace 1 results', $this->replace( $args + [ 'dry-run' => true ] ) );
		$this->assertStringContainsString( 'Replaced 1 results', $this->replace( $args ) );
		$this->assertSame( [ 'zebra' ], get_post_meta( $id, 'sr_array', true ) );
		$this->assertSame( 'horse', get_post_meta( $id, 'sr_plain', true ) );
	}

	public function testLimitIsNotUsedUpBySerializedMatches() {
		$id = $this->factory->post->create();
		add_post_meta( $id, 'sr_array', [ 'zebra' ] );
		add_post_meta( $id, 'sr_plain', 'zebra' );

		$output = $this->replace( [ 'source' => 'post-meta', 'format' => 'count', 'limit' => '1' ] );

		$this->assertStringContainsString( 'Replaced 1 results', $output );
		$this->assertSame( 'horse', get_post_meta( $id, 'sr_plain', true ) );
	}

	public function testLimitIsNotUsedUpByRowsThatFailToSave() {
		global $wpdb;

		$blocked = $wpdb->get_col( "SELECT post_title FROM {$wpdb->posts} WHERE post_type='post' ORDER BY ID LIMIT 3" );
		add_filter( 'wp_insert_post_empty_content', fn( $empty, $post ) => in_array( str_replace( 'horse', 'zebra', $post['post_title'] ), $blocked, true ), 10, 2 );

		$output = $this->replace( [ 'limit' => '2' ] );

		$this->assertSame( 2, $this->count_titles( 'horse' ) );
		$this->assertStringContainsString( 'Replaced 2 results, and 3 could not be replaced', $output );
		$this->assertSame( 1, $this->exit_code );
	}

	public function testLimitDoesNotReplaceRevisionsMadeByTheRun() {
		global $wpdb;

		$blocked = (int) $wpdb->get_var( "SELECT MIN(ID) FROM {$wpdb->posts} WHERE post_type='post'" );
		add_filter( 'wp_insert_post_empty_content', fn( $empty, $post ) => (int) ( $post['ID'] ?? 0 ) === $blocked ? true : $empty, 10, 2 );

		$output = $this->replace( [ 'limit' => '100' ], 'zebra', 'zebra zebra' );

		$this->assertStringContainsString( 'Replaced 59 results', $output );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE '%zebra zebra zebra%'" ) );
	}

	public static function provide_commands() {
		return [
			'replace' => [ 'replace', [ 'zeb(', 'horse' ] ],
			'search' => [ 'search', [ 'zeb(' ] ],
		];
	}

	/**
	 * @dataProvider provide_commands
	 */
	public function testInvalidRegexIsAnError( $command, $args ) {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		try {
			( new Search_Regex_CLI() )->$command( $args, [ 'regex' => true ] );
			$this->fail( 'No error' );
		} catch ( WP_CLI\ExitException $e ) {
			$this->assertSame( 1, $e->getCode() );
		}

		$this->assertStringContainsString( 'Invalid regular expression', $logger->stderr );
		$this->assertStringNotContainsString( 'No results', $logger->stdout );
	}

	public function testCountFormat() {
		$output = $this->replace( [ 'format' => 'count' ] );

		$this->assertStringContainsString( 'Replaced 60 results', $output );
	}

	public static function provide_formats() {
		return [ [ 'table' ], [ 'json' ], [ 'count' ] ];
	}

	/**
	 * @dataProvider provide_formats
	 */
	public function testFailedRowIsReportedAndOthersAreReplaced( $format ) {
		$term = $this->factory->category->create( [ 'name' => 'zebra one', 'slug' => 'zebra-one' ] );
		$other = $this->factory->category->create( [ 'name' => 'zebra two', 'slug' => 'zebra-two' ] );
		$this->factory->category->create( [ 'name' => 'Taken', 'slug' => 'horse-one' ] );

		$output = $this->replace( [ 'source' => 'terms', 'format' => $format ] );

		$this->assertSame( 'zebra one', get_term( $term )->name );
		$this->assertSame( 'horse two', get_term( $other )->name );
		$this->assertStringContainsString( 'Warning: Row ' . $term, $output );
		$this->assertStringContainsString( 'Error: Replaced 1 results, and 1 could not be replaced', $output );
		$this->assertStringNotContainsString( 'Success:', $output );
		$this->assertSame( 1, $this->exit_code );
	}
}
