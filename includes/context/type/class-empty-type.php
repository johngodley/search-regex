<?php

namespace SearchRegex\Context\Type;

use SearchRegex\Context;

/**
 * Context for an empty value (i.e. null)
 */
class Empty_Type extends Context\Context {
	const TYPE_EMPTY = 'empty';

	/**
	 * Having no value can be what a filter is looking for, such as a post with none of the excluded tags
	 */
	private bool $matched;

	/**
	 * Constructor
	 *
	 * @param boolean $matched Whether this has been matched.
	 */
	public function __construct( bool $matched = false ) {
		parent::__construct();

		$this->matched = $matched;
	}

	public function is_matched() {
		return $this->matched;
	}

	public function get_type() {
		return self::TYPE_EMPTY;
	}

	/**
	 * Get the value
	 *
	 * @return string
	 */
	public function get_value() {
		return '';
	}
}
