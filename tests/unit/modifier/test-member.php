<?php
/**
 * Unit tests for the Modifier\Value\Member_Value class.
 *
 * @package Search_Regex
 */

use SearchRegex\Context;
use SearchRegex\Modifier;
use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Source;

class ModifierMemberTest extends TestCase {
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once PLUGIN_PATH . '/search-regex.php';
	}

	private function getModifier( array $options ): Modifier\Value\Member_Value {
		$source = new Schema\Source( [ 'type' => 'posts' ] );
		$column = new Schema\Column( [ 'column' => 'user' ], $source );
		return new Modifier\Value\Member_Value( $options, $column );
	}

	public function testDefault() {
		$modifier = $this->getModifier( [] );
		$expected = [
			'operation' => 'replace',
			'column' => 'user',
			'source' => 'posts',
			'values' => [],
		];

		$this->assertEquals( $expected, $modifier->to_json() );
	}

	public function testReplaceOperation() {
		$modifier = $this->getModifier( [ 'operation' => 'replace', 'values' => [ 1, 2, 3 ] ] );
		$json = $modifier->to_json();

		$this->assertEquals( 'replace', $json['operation'] );
		$this->assertEquals( [ 1, 2, 3 ], $json['values'] );
	}

	public function testIncludeOperation() {
		$modifier = $this->getModifier( [ 'operation' => 'include', 'values' => [ 1, 2 ] ] );
		$json = $modifier->to_json();

		$this->assertEquals( 'include', $json['operation'] );
		$this->assertEquals( [ 1, 2 ], $json['values'] );
	}

	public function testExcludeOperation() {
		$modifier = $this->getModifier( [ 'operation' => 'exclude', 'values' => [ 1, 2 ] ] );
		$json = $modifier->to_json();

		$this->assertEquals( 'exclude', $json['operation'] );
		$this->assertEquals( [ 1, 2 ], $json['values'] );
	}

	public function testBadOperationDefaultsToReplace() {
		$modifier = $this->getModifier( [ 'operation' => 'invalid' ] );
		$json = $modifier->to_json();

		$this->assertEquals( 'replace', $json['operation'] );
	}

	public function testBadValuesIgnored() {
		$modifier = $this->getModifier( [ 'values' => 1 ] );
		$json = $modifier->to_json();

		$this->assertEquals( [], $json['values'] );
	}

	public function testEmptyValues() {
		$modifier = $this->getModifier( [ 'values' => [] ] );
		$json = $modifier->to_json();

		$this->assertEquals( [], $json['values'] );
	}

	public static function provide_nothing_chosen() {
		return [
			'saved to a preset and loaded' => [ [] ],
			'choice removed' => [ [ 'values' => [] ] ],
		];
	}

	/**
	 * @dataProvider provide_nothing_chosen
	 */
	public function testBulkReplaceWithNothingChosenKeepsMembers( $options ) {
		$modifier = $this->getModifier( $options );
		$reloaded = $this->getModifier( $modifier->to_json() );
		$column = new Search\Column( 'column', 'Label', [ new Context\Type\Value( 19 ) ], [] );
		$source = Source\Manager::get( [ 'posts' ], [] )[0];

		$result = $reloaded->perform( 1, [ 19 ], $source, $column, [], true );

		$this->assertInstanceOf( Context\Type\Value::class, $result->get_contexts()[0] );
	}

	public function testStringValuesInArray() {
		$modifier = $this->getModifier( [ 'values' => [ 'a', 'b' ] ] );
		$json = $modifier->to_json();

		$this->assertEquals( [ 'a', 'b' ], $json['values'] );
	}
}
