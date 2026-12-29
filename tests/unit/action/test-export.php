<?php
/**
 * Unit tests for the Action\Type\Export class.
 *
 * @package Search_Regex
 */

use SearchRegex\Action\Type\Export;
use SearchRegex\Schema;

class ExportTest extends TestCase {
	private Export $export;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once PLUGIN_PATH . '/search-regex.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$schema = new Schema\Schema( [ [ 'type' => 'posts' ] ] );
		$this->export = new Export( [ 'format' => 'csv' ], $schema );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private function preventFormulaInjection( $value ) {
		$reflection = new ReflectionClass( $this->export );
		$method = $reflection->getMethod( 'sanitise_csv_column' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( $this->export, $value );
	}

	public function testSafeValueIsUnchanged() {
		$this->assertEquals( 'Hello World', $this->preventFormulaInjection( 'Hello World' ) );
	}

	public function testEmptyStringIsUnchanged() {
		$this->assertEquals( '', $this->preventFormulaInjection( '' ) );
	}

	public function testWhitespaceOnlyStringIsUnchanged() {
		$this->assertEquals( "  \t", $this->preventFormulaInjection( "  \t" ) );
	}

	public function testNonStringValueIsUnchanged() {
		$this->assertSame( 42, $this->preventFormulaInjection( 42 ) );
	}

	public function testEqualsFormulaIsPrefixed() {
		$this->assertEquals( '[FORMULA] =cmd|\'/c calc\'!A1', $this->preventFormulaInjection( '=cmd|\'/c calc\'!A1' ) );
	}

	public function testPlusFormulaIsPrefixed() {
		$this->assertEquals( '[FORMULA] +1+1', $this->preventFormulaInjection( '+1+1' ) );
	}

	public function testMinusFormulaIsPrefixed() {
		$this->assertEquals( '[FORMULA] -1+1', $this->preventFormulaInjection( '-1+1' ) );
	}

	public function testAtFormulaIsPrefixed() {
		$this->assertEquals( '[FORMULA] @SUM(A1:A2)', $this->preventFormulaInjection( '@SUM(A1:A2)' ) );
	}

	public function testFormulaBehindLeadingSpacesIsPrefixed() {
		$this->assertEquals( '[FORMULA]   =cmd()', $this->preventFormulaInjection( '  =cmd()' ) );
	}

	public function testFormulaBehindLeadingTabIsPrefixed() {
		$this->assertEquals( "[FORMULA] \t=cmd()", $this->preventFormulaInjection( "\t=cmd()" ) );
	}

	public function testValueContainingButNotStartingWithFormulaCharIsUnchanged() {
		$this->assertEquals( 'total=5', $this->preventFormulaInjection( 'total=5' ) );
	}

	public function testFormulaBehindLeadingNewlineIsPrefixed() {
		$this->assertEquals( "[FORMULA] \n=cmd()", $this->preventFormulaInjection( "\n=cmd()" ) );
	}

	public function testNegativeNumberIsUnchanged() {
		$this->assertEquals( '-10', $this->preventFormulaInjection( '-10' ) );
	}

	public function testPositiveNumberIsUnchanged() {
		$this->assertEquals( '+10', $this->preventFormulaInjection( '+10' ) );
	}

	public function testNegativeDecimalIsUnchanged() {
		$this->assertEquals( '-3.5', $this->preventFormulaInjection( '-3.5' ) );
	}

	public function testFormulaAfterAnotherCellDelimiterIsPrefixed() {
		$cases = [
			'x;=HYPERLINK(A1)' => 'x;[FORMULA] =HYPERLINK(A1)',
			'x; "=SUM(A1)' => 'x; "[FORMULA] =SUM(A1)',
			"x\t@SUM(A1)" => "x\t[FORMULA] @SUM(A1)",
			"x\r\n-cmd|calc" => "x\r\n[FORMULA] -cmd|calc",
			"x\n- 1+SUM(A1)" => "x\n[FORMULA] - 1+SUM(A1)",
			'x;;=a(1);+b(2)' => 'x;;[FORMULA] =a(1);[FORMULA] +b(2)',
		];

		foreach ( $cases as $value => $expected ) {
			$this->assertSame( $expected, $this->preventFormulaInjection( $value ) );
		}
	}

	public function testPlainListsAndSemicolonsAreUnchanged() {
		$values = [
			"Fruit:\n- apples\n- pears (green)",
			'color:red;-webkit-box-shadow:none',
			'a &lt;= b',
			"t\n-5\n+3.5",
			"a\n---\nb",
			'a;-)',
		];

		foreach ( $values as $value ) {
			$this->assertSame( $value, $this->preventFormulaInjection( $value ) );
		}
	}

	public function testLongRunOfNewlinesIsUnchanged() {
		$value = 'a' . str_repeat( "\n", 100000 ) . 'b';

		$this->assertSame( $value, $this->preventFormulaInjection( $value ) );
	}

	public function testNumberBehindLeadingSpaceIsUnchanged() {
		$this->assertEquals( '  -10', $this->preventFormulaInjection( '  -10' ) );
	}
}
