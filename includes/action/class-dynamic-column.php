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
	 * What shortcode processing treats as brackets. Nothing else is hidden, as WordPress needs to see the real text when it
	 * sanitises a shortcode inside an HTML attribute.
	 */
	private const BRACKETS = [ '&#91;', '&#93;', '[', ']' ];

	/**
	 * What stands in for each of the brackets, followed by the name guard
	 *
	 * @var list<string>
	 */
	private static array $placeholders = [];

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
		return str_replace( self::BRACKETS, array_slice( self::get_placeholders(), 0, count( self::BRACKETS ) ), $text );
	}

	/**
	 * Text to put before protected text to stop it forming part of a shortcode name
	 *
	 * @return string
	 */
	public static function get_name_guard() {
		return self::get_placeholders()[ count( self::BRACKETS ) ];
	}

	/**
	 * Restore text changed by `protect_text`, once shortcodes have been processed.
	 *
	 * @param string $text Text to restore.
	 * @return string
	 */
	public static function restore_text( $text ) {
		return str_replace( self::get_placeholders(), [ ...self::BRACKETS, '' ], $text );
	}

	/**
	 * Get the placeholders. They are random so that content cannot already contain them, and be changed when it is restored
	 *
	 * @return list<string>
	 */
	private static function get_placeholders() {
		if ( count( self::$placeholders ) === 0 ) {
			// Digits are not changed by changing case
			$key = (string) random_int( 100000000, 999999999 );

			foreach ( range( 0, count( self::BRACKETS ) ) as $number ) {
				self::$placeholders[] = "\u{E000}" . $key . $number . "\u{E001}";
			}
		}

		return self::$placeholders;
	}

	/**
	 * Process text using only Search Regex shortcodes.
	 *
	 * @param string $text Text containing shortcodes.
	 * @return string
	 */
	public function replace_shortcodes( $text ) {
		return self::restore_text( $this->with_shortcodes( fn() => do_shortcode( $text ) ) );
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
		$source = $this->schema;
		if ( $source === null ) {
			return '';
		}

		// Shortcodes work on the real text, which is protected again before WordPress carries on processing
		$attrs = array_map( [ self::class, 'restore_text' ], $attrs );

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

		return self::protect_text( $this->get_shortcode_output( $source, $attrs, $named_attrs, $content, $tag ) );
	}

	/**
	 * Get the output of a shortcode
	 *
	 * @param Schema\Source $source Source schema.
	 * @param array<string, mixed>|array<int, string> $attrs Shortcode attributes.
	 * @param array<string, mixed> $named_attrs Attributes that have a name.
	 * @param string|null $content Shortcode content.
	 * @param string $tag Shortcode tag.
	 * @return string
	 */
	private function get_shortcode_output( Schema\Source $source, array $attrs, array $named_attrs, $content, $tag ) {
		// Process any nested shortcodes before restoring the content, so protected text is not processed
		$inner = fn() => self::restore_text( do_shortcode( $content ?? '' ) );

		switch ( $tag ) {
			case 'md5':
				return md5( $inner() );

			case 'upper':
				return strtoupper( $inner() );

			case 'lower':
				return strtolower( $inner() );

			case 'dashes':
				return str_replace( [ '_', ' ' ], '-', $inner() );

			case 'underscores':
				return str_replace( [ '-', ' ' ], '_', $inner() );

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
					$schema = $source->get_column( $name );

					if ( $schema ) {
						return $this->get_schema_value( $schema, $named_attrs, $this->raw[ $name ] );
					}

					return $this->raw[ $name ];
				}

				$schema = $source->get_column( $name );
				if ( $schema && $schema->get_join_column() ) {
					return $this->get_schema_join( $schema, $this->row_id, $named_attrs );
				}

				return '';
		}

		return apply_filters( 'searchregex_do_shortcode', '', $tag, $attrs, $content === null ? null : self::restore_text( $content ) );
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
