<?php

namespace SearchRegex\Modifier\Value;

use SearchRegex\Modifier;
use SearchRegex\Schema;
use SearchRegex\Source;
use SearchRegex\Search;
use SearchRegex\Context;
use SearchRegex\Filter;
use SearchRegex\Action;
use WP_Error;

/**
 * Modify a string
 *
 * @phpstan-type StringModifierOption array{
 *   column?: string,
 *   operation?: 'set'|'replace',
 *   searchValue?: string,
 *   replaceValue?: string,
 *   posId?: int|string,
 *   searchFlags?: array<'case'|'regex'>|'case'|'regex'
 * }
 */
class String_Value extends Modifier\Modifier {
	/**
	 * Value to search for. Only used in a search/replace
	 */
	private ?string $search_value = null;

	/**
	 * Value to replace, or the column value in a 'set'
	 */
	private ?string $replace_value = null;

	/**
	 * Search flags
	 */
	private Search\Flags $search_flags;

	/**
	 * Position within the column to replace
	 */
	private ?int $pos_id = null;

	/**
	 * Constructor
	 *
	 * @param StringModifierOption $option String modification options.
	 * @param Schema\Column $schema Schema.
	 */
	public function __construct( $option, Schema\Column $schema ) {
		parent::__construct( $option, $schema );

		// @phpstan-ignore booleanAnd.rightAlwaysTrue
		if ( isset( $option['searchValue'] ) && is_string( $option['searchValue'] ) ) {
			$this->search_value = $option['searchValue'];
		}

		// @phpstan-ignore booleanAnd.rightAlwaysTrue
		if ( isset( $option['replaceValue'] ) && is_string( $option['replaceValue'] ) ) {
			$this->replace_value = $option['replaceValue'];
		}

		$this->operation = 'set';
		if ( isset( $option['operation'] ) && in_array( $option['operation'], [ 'set', 'replace' ], true ) ) {
			$this->operation = $option['operation'];
		}

		if ( isset( $option['posId'] ) ) {
			$this->pos_id = intval( $option['posId'], 10 );
		}

		$flags = $option['searchFlags'] ?? [ 'case' ];
		if ( ! is_array( $flags ) ) {
			$flags = [ $flags ];
		}

		$this->search_flags = new Search\Flags( $flags );
	}

	public function is_valid() {
		if ( $this->operation === 'replace' && $this->search_value === '' ) {
			return false;
		}

		return parent::is_valid();
	}

	public function to_json() {
		$parent_json = parent::to_json();

		return [
			'column' => $parent_json['column'],
			'source' => $parent_json['source'],
			'operation' => $this->operation,
			'searchValue' => $this->search_value,
			'replaceValue' => $this->replace_value,
			'searchFlags' => $this->search_flags->to_json(),
		];
	}

	/**
	 * Return all the replace positions - the positions within the content where the search is matched.
	 *
	 * @param string $value Value to search and replace within.
	 * @return array<int, string> Array of match positions
	 */
	public function get_replace_positions( $value ) {
		return array_map( [ Action\Dynamic_Column::class, 'restore_text' ], $this->get_protected_positions( $value ) );
	}

	/**
	 * As `get_replace_positions`, but captured content is still protected from shortcode processing
	 *
	 * @param string $value Value to search and replace within.
	 * @return array<int, string> Array of match positions
	 */
	private function get_protected_positions( $value ) {
		if ( $this->search_value === null || $this->search_value === '' || $this->replace_value === null ) {
			return [];
		}

		[ $before, $after ] = $this->get_markers();

		// Global replace
		$result = $this->replace_all( $this->search_value, $this->replace_value, $value, $before, $after );
		if ( $result === null ) {
			return [];
		}

		// Split into array
		if ( \preg_match_all( '@' . $before . '(.*?)' . $after . '@s', $result, $searches ) > 0 ) {
			return $searches[1];
		}

		return [];
	}

	/**
	 * Get the text used to mark the start and end of each replacement. This is random so that it cannot already be in the content.
	 *
	 * @return array{string, string}
	 */
	private function get_markers() {
		$marker = bin2hex( random_bytes( 8 ) );

		return [ '<SEARCHREGEX-' . $marker . '>', '</SEARCHREGEX-' . $marker . '>' ];
	}

	/**
	 * Process the shortcodes in a replacement, leaving any in the captured content as text
	 *
	 * @param string $replacement Replacement, with captured content protected.
	 * @param int $row_id Row ID.
	 * @param string $row_value Content being replaced.
	 * @param array<string, mixed> $raw Raw database data.
	 * @param Source\Source $source Source.
	 * @return string
	 */
	private function process_shortcodes( $replacement, $row_id, $row_value, array $raw, Source\Source $source ) {
		return Action\Dynamic_Column::restore_text( apply_filters( 'searchregex_text', $replacement, $row_id, $row_value, $raw, $source->get_schema_item() ) );
	}

	/**
	 * Perform a global replacement. Content captured by a regular expression is protected from shortcode processing.
	 *
	 * @internal
	 * @param string $search Search string.
	 * @param string $replace Replacement value.
	 * @param string $value Content to replace.
	 * @param string $before Text to insert before each replacement.
	 * @param string $after Text to insert after each replacement.
	 * @return string|null The replaced content, or null if the replacement failed
	 */
	private function replace_all( $search, $replace, $value, $before = '', $after = '' ) {
		$pattern = Search\Text::get_pattern( $search, $this->search_flags );

		// Global replace. These return null on failure, such as invalid UTF-8 in the content or hitting a PCRE limit
		if ( ! $this->search_flags->is_regex() ) {
			// A plain text replacement is literal, so stop $ and \ being treated as a backreference
			return preg_replace( $pattern, $before . addcslashes( $replace, '\\$' ) . $after, $value );
		}

		return preg_replace_callback(
			$pattern,
			fn( $matches ) => $before . $this->expand_captures( $replace, $matches ) . $after,
			$value
		);
	}

	/**
	 * Insert captured content into a replacement, supporting the same references as `preg_replace`: $1, \1, and ${1}
	 *
	 * @param string $replace Replacement value.
	 * @param array<int|string, string> $matches Captured content.
	 * @return string
	 */
	private function expand_captures( $replace, array $matches ) {
		return (string) preg_replace_callback(
			'/\\\\([\\\\$])|(?:\\$|\\\\)(\d{1,2})|\\$\{(\d{1,2})\}/',
			function ( $reference ) use ( $replace, $matches ) {
				// An escaped \ or $
				if ( $reference[1][0] !== '' ) {
					return $reference[1][0];
				}

				$number = (int) ( $reference[3][0] ?? $reference[2][0] );
				$captured = Action\Dynamic_Column::protect_text( $matches[ $number ] ?? '' );

				// In something like [$1] the captured text must not choose which shortcode runs
				if ( $captured !== '' && preg_match( '/\[[^\s\[\]<>&\/="\']*$/', substr( $replace, 0, $reference[0][1] ) ) === 1 ) {
					return Action\Dynamic_Column::get_name_guard() . $captured;
				}

				return $captured;
			},
			$replace,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
	}

	/**
	 * Perform a global replacement, with any shortcodes in the replacement processed for each match.
	 *
	 * Shortcodes are only processed in the replacement, and not in the rest of the content.
	 *
	 * @internal
	 * @param string $search Search string.
	 * @param string $replace Replacement value.
	 * @param int $row_id Row ID.
	 * @param string $row_value Content to replace.
	 * @param array<string, mixed> $raw Raw database data.
	 * @param Source\Source $source Source.
	 * @return string|null The replaced content, or null if the replacement failed
	 */
	private function replace_all_dynamic( $search, $replace, $row_id, $row_value, array $raw, Source\Source $source ) {
		[ $before, $after ] = $this->get_markers();

		$replaced = $this->replace_all( $search, $replace, $row_value, $before, $after );
		if ( $replaced === null ) {
			return null;
		}

		return preg_replace_callback(
			'@' . $before . '(.*?)' . $after . '@s',
			fn( $matches ) => $this->process_shortcodes( $matches[1], $row_id, $row_value, $raw, $source ),
			$replaced
		);
	}

	public function perform( $row_id, $row_value, Source\Source $source, Search\Column $column, array $raw, $save_mode ) {
		if ( $this->operation === 'set' ) {
			// Nothing to set, or identical - just return value. Setting an empty value needs an empty string
			if ( $this->replace_value === null || $this->replace_value === $row_value ) {
				return $column;
			}

			$value = apply_filters( 'searchregex_text', $this->replace_value, $row_id, $row_value, $raw, $source->get_schema_item() );

			if ( $value !== $row_value ) {
				$replacement = new Context\Type\Replace( $row_value );
				$replacement->set_replacement( $value );
				$column->set_contexts( [ $replacement ] );
			}

			return $column;
		}

		if ( $this->search_value === null || $this->search_value === '' ) {
			return $column;
		}

		// An invalid pattern will fail for every row, so report it rather than silently change nothing
		if ( ! Search\Text::is_valid_pattern( $this->search_value, $this->search_flags ) ) {
			return new WP_Error( 'rest_invalid_param', 'Invalid regular expression: ' . $this->search_value, [ 'status' => 400 ] );
		}

		// Leave serialized data untouched
		if ( is_serialized( $row_value ) ) {
			return $column;
		}

		if ( $this->pos_id === null ) {
			if ( $this->replace_value === null ) {
				return $column;
			}

			// When not saving we need to return the individual replacements. If saving then we want to return the whole text
			if ( $save_mode ) {
				$value = $this->replace_all_dynamic( $this->search_value, $this->replace_value, $row_id, $row_value, $raw, $source );
				if ( $value === null ) {
					// The replacement failed, so leave the row untouched rather than save an empty value
					return $column;
				}

				// Global replace
				if ( $row_value !== $value ) {
					$replacement = new Context\Type\Replace( $row_value );
					$replacement->set_replacement( $value );
					$column->set_contexts( [ $replacement ] );
				}

				return $column;
			}

			// Show what saving would write, with any shortcodes processed
			$replacements = array_map(
				fn( $replacement ) => $this->process_shortcodes( $replacement, $row_id, $row_value, $raw, $source ),
				$this->get_protected_positions( $row_value )
			);

			$filter = new Filter\Type\Filter_String(
				[
					'value' => $this->search_value,
					'logic' => 'contains',
					'flags' => $this->search_flags->to_json(),
				], $this->schema
			);
			$matches = $filter->get_match( $source, new Action\Type\Nothing(), 'contains', $this->search_value, $row_value, $this->search_flags, $replacements );

			// If we replaced anything then update the context with our new matches, otherwise just return whatever we have
			if ( ( count( $matches ) === 1 && ! $matches[0] instanceof Context\Type\Value ) || count( $matches ) > 1 ) {
				$column->set_contexts( $matches );
			}

			return $column;
		}

		// Replace a specific position
		$replacements = $this->get_protected_positions( $row_value );
		$contexts = Search\Text::get_all( $this->search_value, $this->search_flags, $replacements, $row_value );

		foreach ( $contexts as $context ) {
			$match = $context->get_match_at_position( $this->pos_id );

			if ( is_object( $match ) ) {
				$replacement = $match->get_replacement();
				if ( $replacement !== null ) {
					// Only the replacement is dynamic. Shortcodes in the rest of the content are left alone
					$match->set_replacement( $this->process_shortcodes( $replacement, $row_id, $row_value, $raw, $source ) );
				}

				$value = $match->replace_at_position( $row_value );

				// Need to replace the match with the result in the raw data
				if ( $row_value !== $value ) {
					$context = new Context\Type\Replace( $row_value );
					$context->set_replacement( $value );
					$column->set_contexts( [ $context ] );
				}

				return $column;
			}
		}

		return $column;
	}

	/**
	 * Get replacement value
	 *
	 * @return string|null
	 */
	public function get_replace_value() {
		return $this->replace_value;
	}
}
