<?php

namespace SearchRegex\Context;

/**
 * A group of matches within the same area of a column
 *
 * @phpstan-type ContextJson array{
 *   context_id: int,
 *   type: string
 * }
 */
abstract class Context {
	/**
	 * Context ID
	 *
	 * @var int
	 */
	protected int $context_id = 0;

	/**
	 * Create a Context_String with a given context ID
	 *
	 * @param int $context_id Context ID.
	 */
	public function __construct( int $context_id = 0 ) {
		$this->context_id = $context_id;
	}

	/**
	 * Set the context ID
	 *
	 * @param integer $context_id New context ID.
	 * @return void
	 */
	public function set_context_id( $context_id ) {
		$this->context_id = $context_id;
	}

	/**
	 * Is the context the same type as this context?
	 *
	 * @param Context $context Context to compare.
	 * @return boolean
	 */
	public function is_equal( Context $context ) {
		return $this->get_type() === $context->get_type();
	}

	/**
	 * Is the context for the same item of data as this context, whether or not either has been matched?
	 *
	 * @param Context $context Context to compare.
	 * @return boolean
	 */
	public function is_same_item( Context $context ) {
		return $this->is_equal( $context );
	}

	/**
	 * Merge with another context for the same item. A match is kept over a non-match.
	 *
	 * @param Context $context Context to merge.
	 * @return Context
	 */
	public function merge( Context $context ) {
		return $this->is_matched() ? $this : $context;
	}

	/**
	 * Has this been matched?
	 *
	 * @return boolean
	 */
	public function is_matched() {
		return false;
	}

	/**
	 * Get number of matches
	 *
	 * @return integer
	 */
	public function get_match_count() {
		return 1;
	}

	/**
	 * Does this need saving?
	 *
	 * @return boolean
	 */
	public function needs_saving() {
		return false;
	}

	/**
	 * Convert the Context_String to to_json
	 *
	 * @return ContextJson
	 */
	public function to_json() {
		return [
			'context_id' => $this->context_id,
			'type' => $this->get_type(),
		];
	}

	/**
	 * Get context type
	 *
	 * @return string
	 */
	abstract public function get_type();
}
