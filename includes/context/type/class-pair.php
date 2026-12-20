<?php

namespace SearchRegex\Context\Type;

use SearchRegex\Context;

/**
 * Context for a keyvalue pair
 */
class Pair extends Context\Context {
	const TYPE_PAIR = 'keyvalue';

	/**
	 * Key
	 *
	 * @readonly
	 */
	private Context\Context $key;

	/**
	 * Value
	 *
	 * @readonly
	 */
	private Context\Context $value;

	/**
	 * Database ID, or 0 if it hasn't been saved
	 *
	 * @readonly
	 */
	private int $id;

	/**
	 * Key as stored in the database. The key context may be cropped for display.
	 *
	 * @readonly
	 */
	private ?string $stored_key;

	/**
	 * Value as stored in the database
	 *
	 * @readonly
	 */
	private ?string $stored_value;

	// @phpstan-ignore constructor.missingParentCall
	public function __construct( Context\Context $key, Context\Context $value, int $id = 0, ?string $stored_key = null, ?string $stored_value = null ) {
		$this->key = $key;
		$this->value = $value;
		$this->id = $id;
		$this->stored_key = $stored_key;
		$this->stored_value = $stored_value;
	}

	/**
	 * Get the full key from the database, if this pair has been saved
	 *
	 * @return string|null
	 */
	public function get_stored_key() {
		return $this->stored_key;
	}

	/**
	 * Get the full value from the database, if this pair has been saved
	 *
	 * @return string|null
	 */
	public function get_stored_value() {
		return $this->stored_value;
	}

	/**
	 * Get the database ID of this pair
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Get the key
	 *
	 * @return Context\Context
	 */
	public function get_key() {
		return $this->key;
	}

	/**
	 * Get the value
	 *
	 * @return Context\Context
	 */
	public function get_value() {
		return $this->value;
	}

	public function get_type() {
		return self::TYPE_PAIR;
	}

	public function to_json() {
		$key = $this->key->to_json();
		$value = $this->value->to_json();

		unset( $key['context_id'] );
		unset( $value['context_id'] );

		$parent_json = parent::to_json();

		return [
			'context_id' => $parent_json['context_id'],
			'type' => $parent_json['type'],
			'key' => $key,
			'value' => $value,
		];
	}

	public function is_equal( Context\Context $context ) {
		if ( parent::is_equal( $context ) && $context instanceof Context\Type\Pair ) {
			return $this->id === $context->id && $this->key->is_equal( $context->key ) && $this->value->is_equal( $context->value );
		}

		return false;
	}

	public function is_same_item( Context\Context $context ) {
		return $context instanceof Context\Type\Pair && $this->id === $context->id;
	}

	public function merge( Context\Context $context ) {
		if ( ! $context instanceof Context\Type\Pair ) {
			return parent::merge( $context );
		}

		return new Context\Type\Pair( $this->key->merge( $context->key ), $this->value->merge( $context->value ), $this->id, $this->stored_key, $this->stored_value );
	}

	public function is_matched() {
		return $this->key->is_matched() || $this->value->is_matched();
	}

	public function needs_saving() {
		return $this->key->needs_saving() || $this->value->needs_saving();
	}
}
