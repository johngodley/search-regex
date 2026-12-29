<?php

namespace SearchRegex\Action;

use SearchRegex\Sql;
use SearchRegex\Schema;
use SearchRegex\Source;

/**
 * Dynamic data in columns (via shortcodes)
 */
class Dynamic_Column {
	const LOOP_MAX = 10;

	/**
	 * Characters that shortcode processing acts on, and what stands in for them in text that must be left alone. The
	 * placeholders use private use characters and digits, so changing case or separators does not affect them.
	 */
	private const PROTECTED_CHARS = [
		'[' => "\u{E000}0\u{E001}",
		']' => "\u{E000}1\u{E001}",
		'"' => "\u{E000}2\u{E001}",
		"'" => "\u{E000}3\u{E001}",
		'\\' => "\u{E000}4\u{E001}",
		'&' => "\u{E000}5\u{E001}",
	];

	/**
	 * Array of supported shortcodes
	 *
	 * @var string[]
	 */
	private array $shortcodes;

	/**
	 * Row ID
	 */
	private int $row_id = 0;

	/**
	 * Row value
	 */
	private string $row_value = '';

	/**
	 * Raw row data
	 *
	 * @var array<string, mixed>
	 */
	private array $raw = [];

	/**
	 * Source schema
	 */
	private ?Schema\Source $schema = null;

	/**
	 * Recursion level protection
	 */
	private int $level = 0;

	public function __construct() {
		$this->shortcodes = apply_filters(
			'searchregex_shortcodes', [
				'md5',
				'upper',
				'lower',
				'dashes',
				'underscores',
				'column',
				'value',
				'date',
			]
		);
	}

	/**
	 * Stop text being treated as shortcode syntax, such as content captured from the row being replaced. Anyone able to
	 * write that content could otherwise run shortcodes as the user doing the replacement.
	 *
	 * @param string $text Text to protect.
	 * @return string
	 */
	public static function protect_text( $text ) {
		return strtr( $text, self::PROTECTED_CHARS );
	}

	/**
	 * Restore text changed by `protect_text`, once shortcodes have been processed.
	 *
	 * @param string $text Text to restore.
	 * @return string
	 */
	public static function restore_text( $text ) {
		return strtr( $text, array_flip( self::PROTECTED_CHARS ) );
	}

	/**
	 * Process text using only Search Regex shortcodes.
	 *
	 * @param string $text Text containing shortcodes.
	 * @return string
	 */
	public function replace_shortcodes( $text ) {
		return $this->with_shortcodes( fn() => do_shortcode( $text ) );
	}

	/**
	 * Determine whether text contains a Search Regex shortcode.
	 *
	 * @param string $text Text to check.
	 * @param string $tag Shortcode name.
	 * @return bool
	 */
	public function contains_shortcode( $text, $tag ) {
		return $this->with_shortcodes( fn() => has_shortcode( $text, $tag ) );
	}

	/**
	 * Run a callback with only Search Regex shortcodes registered.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed
	 */
	private function with_shortcodes( $callback ) {
		global $shortcode_tags;

		$old_shortcodes = $shortcode_tags;

		try {
			remove_all_shortcodes();
			foreach ( $this->shortcodes as $code ) {
				if ( $code !== '' ) {
					add_shortcode( $code, [ $this, 'do_shortcode' ] );
				}
			}

			return $callback();
		} finally {
			// Restore shortcodes
			// phpcs:ignore
			$shortcode_tags = $old_shortcodes;
		}
	}

	/**
	 * Replace shortcodes in a value
	 *
	 * @param string        $text Replacement text, including shortcodes.
	 * @param int       $row_id Row ID.
	 * @param string        $row_value Row value.
	 * @param array<string, mixed>      $raw Raw row data.
	 * @param Schema\Source $schema Schema.
	 * @return string
	 */
	public function replace_text( $text, $row_id, $row_value, array $raw, Schema\Source $schema ) {
		// Keep track of these in the object
		$this->row_id = $row_id;
		$this->row_value = $row_value;
		$this->raw = $raw;
		$this->level = 0;
		$this->schema = $schema;

		return $this->replace_shortcodes( $text );
	}

	/**
	 * Peform a shortcode
	 *
	 * @param array<string, mixed>|array<int, string> $attrs Shortcode attributes.
	 * @param string|null $content Shortcode content.
	 * @param string $tag Shortcode tag.
	 * @return string
	 */
	public function do_shortcode( $attrs, $content, $tag ) {
		if ( $this->schema === null ) {
			return '';
		}

		$named_attrs = [];
		foreach ( $attrs as $name => $value ) {
			if ( is_string( $name ) ) {
				$named_attrs[ $name ] = $value;
			}
		}

		$this->level++;
		if ( $this->level > self::LOOP_MAX ) {
			return '';
		}

		switch ( $tag ) {
			case 'md5':
				return md5( self::restore_text( do_shortcode( $content ?? '' ) ) );

			case 'upper':
				return strtoupper( do_shortcode( $content ?? '' ) );

			case 'lower':
				return strtolower( do_shortcode( $content ?? '' ) );

			case 'dashes':
				return str_replace( [ '_', ' ' ], '-', do_shortcode( $content ?? '' ) );

			case 'underscores':
				return str_replace( [ '-', ' ' ], '_', do_shortcode( $content ?? '' ) );

			case 'date':
				return gmdate( $attrs['format'] ?? 'r' );

			case 'value':
				return $this->row_value;

			case 'column':
				$name = '';

				if ( isset( $attrs['name'] ) ) {
					$name = $attrs['name'];
				} elseif ( isset( $attrs[0] ) ) {
					$name = $attrs[0];
				}

				if ( $name && isset( $this->raw[ $name ] ) ) {
					$schema = $this->schema->get_column( $name );

					if ( $schema ) {
						return $this->get_schema_value( $schema, $named_attrs, $this->raw[ $name ] );
					}

					return $this->raw[ $name ];
				}

				$schema = $this->schema->get_column( $name );
				if ( $schema && $schema->get_join_column() ) {
					return $this->get_schema_join( $schema, $this->row_id, $named_attrs );
				}

				return '';
		}

		return apply_filters( 'searchregex_do_shortcode', '', $tag, $attrs, $content );
	}

	/**
	 * Get schema join
	 *
	 * @param Schema\Column $schema Schema.
	 * @param int       $row_id Row ID.
	 * @param array<string, mixed>         $attrs Shortcode attributes.
	 * @return string
	 */
	private function get_schema_join( Schema\Column $schema, $row_id, array $attrs ) {
		$format = $attrs['format'] ?? 'label';

		if ( $schema->get_column() === 'category' || $schema->get_column() === 'post_tag' ) {
			$seperator = $attrs['seperator'] ?? ', ';
			$join = new Sql\Join\Term( $schema->get_column() );

			return $join->get_value( $row_id, $format, $seperator );
		}

		return '';
	}

	/**
	 * Get a label from a schema column
	 *
	 * @param Schema\Column $schema Schema.
	 * @param array<string, mixed>         $attrs Shortcode attributes.
	 * @param string        $row_value Row value.
	 * @return string
	 */
	private function get_schema_value( Schema\Column $schema, array $attrs, $row_value ) {
		if ( $schema->get_type() === 'date' && isset( $attrs['format'] ) ) {
			return gmdate( $attrs['format'], intval( mysql2date( 'U', $row_value ), 10 ) );
		}

		if ( $schema->get_type() === 'member' && isset( $attrs['format'] ) && $attrs['format'] === 'label' ) {
			$option = $schema->get_option_label( $row_value );

			if ( $option ) {
				return $option;
			}
		}

		if ( $schema->get_joined_by() !== null || $schema->get_join_column() !== null ) {
			$convert = new Source\Convert_Values();

			return $convert->convert( $schema, $row_value );
		}

		return $row_value;
	}
}
