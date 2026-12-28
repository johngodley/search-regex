<?php

namespace SearchRegex\Modifier\Value;

use SearchRegex\Schema;
use SearchRegex\Search;
use SearchRegex\Modifier;
use SearchRegex\Source;
use SearchRegex\Context;

/**
 * @phpstan-type KeyValueItem array{
 *   id: int,
 *   key: string,
 *   value: string,
 *   type: string,
 *   value_type: string
 * }
 *
 * @phpstan-type KeyValueModifierOption array{
 *   column?: string,
 *   operation?: 'add'|'remove',
 *   items?: array<int, KeyValueItem>,
 *   key?: string,
 *   value?: mixed,
 *   type?: string,
 *   value_type?: string
 * }
 */
class Key_Value extends Modifier\Modifier {
	/**
	 * Array of key/value pairs
	 *
	 * @var array<int, KeyValueItem>
	 */
	private array $items = [];

	/**
	 * Key to add or remove from every row, rather than changing the items of a specific row
	 */
	private ?string $key = null;

	/**
	 * Value for the key
	 */
	private string $value = '';

	/**
	 * Constructor
	 *
	 * @param KeyValueModifierOption $option Key-value modification options.
	 * @param Schema\Column $schema Schema.
	 */
	public function __construct( $option, Schema\Column $schema ) {
		parent::__construct( $option, $schema );

		$this->operation = 'add';
		if ( isset( $option['operation'] ) && in_array( $option['operation'], [ 'add', 'remove' ], true ) ) {
			$this->operation = $option['operation'];
		}

		if ( isset( $option['items'] ) ) {
			$this->items = array_values( array_filter( array_map( [ $this, 'add_item' ], $option['items'] ) ) );
		}

		if ( isset( $option['key'] ) && is_string( $option['key'] ) && $option['key'] !== '' ) {
			$has_value = isset( $option['value'] ) && is_scalar( $option['value'] );

			// Removing doesn't need a value. Adding without a usable one would empty the existing values
			if ( $has_value || $this->operation === 'remove' ) {
				$this->key = $option['key'];
				$this->value = $has_value ? (string) $option['value'] : '';
			}
		}
	}

	public function to_json() {
		$parent_json = parent::to_json();

		if ( $this->key !== null ) {
			return [
				'column' => $parent_json['column'],
				'source' => $parent_json['source'],
				'operation' => $this->operation,
				'key' => $this->key,
				'value' => $this->value,
			];
		}

		return [
			'column' => $parent_json['column'],
			'source' => $parent_json['source'],
			'operation' => $this->operation,
			'items' => $this->items,
		];
	}

	public function get_row_data( array $row ) {
		return $row['meta_id'] ?? false;
	}

	/**
	 * Add an item to the list of items if it is valid, otherwise return null
	 *
	 * @param array<string, mixed> $item Item.
	 * @return KeyValueItem|null
	 */
	public function add_item( $item ) {
		if ( ! is_array( $item ) ) {
			return null;
		}

		if ( isset( $item['key'] ) && isset( $item['value'] ) && isset( $item['type'] ) && is_string( $item['key'] ) && is_scalar( $item['value'] ) && is_string( $item['type'] ) ) {
			$new_item = [
				'id' => isset( $item['id'] ) && is_numeric( $item['id'] ) ? intval( $item['id'], 10 ) : 0,
				'key' => $item['key'],
				'value' => (string) $item['value'],
				'type' => $item['type'],
				'value_type' => 'value',
			];

			// The row editor uses `type_value` for the change, and `value_type` for the type of data
			$value_type = $item['type_value'] ?? $item['value_type'] ?? 'value';
			if ( is_string( $value_type ) ) {
				$new_item['value_type'] = $value_type;
			}

			return $new_item;
		}

		return null;
	}

	public function is_for_column( $column ) {
		return $column === $this->schema->get_column() . '_key' || $column === $this->schema->get_column() . '_value' || $column === $this->schema->get_column();
	}

	public function perform( $row_id, $row_value, Source\Source $source, Search\Column $column, array $raw, $save_mode ) {
		$contexts = $column->get_contexts();

		$column->set_contexts( $this->key !== null ? $this->get_bulk_contexts( $this->key, $contexts ) : $this->get_item_contexts( $contexts ) );

		return $column;
	}

	/**
	 * Add or remove a key. Adding a key that already exists replaces the value.
	 *
	 * @param string $key Key.
	 * @param array<Context\Context> $contexts Existing contexts.
	 * @return list<Context\Context>
	 */
	private function get_bulk_contexts( string $key, array $contexts ) {
		$changed = [];
		$found = false;

		foreach ( $contexts as $context ) {
			// A pair removed by an earlier change no longer has this key
			if ( $context instanceof Context\Type\Pair && ! $context->get_key() instanceof Context\Type\Delete && ( $context->get_stored_key() ?? $this->get_text( $context->get_key() ) ) === $key ) {
				$found = true;

				if ( $this->operation === 'remove' ) {
					// A pair added by an earlier change was never saved, so just forget it
					if ( $context->get_key() instanceof Context\Type\Add ) {
						continue;
					}

					$context = $this->get_deleted( $context );
				} elseif ( $this->get_current_value( $context ) !== $this->value ) {
					$value = $context->get_key() instanceof Context\Type\Add
						? new Context\Type\Add( $this->value )
						: $this->get_replaced( $context->get_value(), $this->value );
					$context = new Context\Type\Pair( $context->get_key(), $value, $context->get_id(), $context->get_stored_key(), $context->get_stored_value() );
				}
			}

			$changed[] = $context;
		}

		if ( ! $found && $this->operation === 'add' ) {
			$changed[] = new Context\Type\Pair( new Context\Type\Add( $key ), new Context\Type\Add( $this->value ) );
		}

		return $changed;
	}

	/**
	 * Get the value of a pair, including any earlier change to it
	 *
	 * @param Context\Type\Pair $pair Pair.
	 * @return string
	 */
	private function get_current_value( Context\Type\Pair $pair ) {
		$value = $pair->get_value();

		if ( $value instanceof Context\Type\Replace ) {
			return (string) $value->get_replacement();
		}

		return $pair->get_stored_value() ?? $this->get_text( $value );
	}

	/**
	 * Change the items for a specific row. Existing items are found by their database ID.
	 *
	 * @param array<Context\Context> $contexts Existing contexts.
	 * @return list<Context\Context>
	 */
	private function get_item_contexts( array $contexts ) {
		$existing = array_column( array_filter( $this->items, fn( $item ) => $item['type'] !== 'add' ), null, 'id' );
		$changed = [];

		foreach ( $contexts as $context ) {
			if ( $context instanceof Context\Type\Pair && isset( $existing[ $context->get_id() ] ) ) {
				$context = $this->get_changed_pair( $context, $existing[ $context->get_id() ] );
			}

			$changed[] = $context;
		}

		foreach ( $this->items as $item ) {
			if ( $item['type'] === 'add' ) {
				$changed[] = new Context\Type\Pair( new Context\Type\Add( $item['key'] ), new Context\Type\Add( $item['value'] ) );
			}
		}

		return $changed;
	}

	/**
	 * Apply an item to an existing pair
	 *
	 * @param Context\Type\Pair $pair Pair.
	 * @param array{id: int, key: string, value: string, type: string, value_type: string} $item Item.
	 * @return Context\Type\Pair
	 */
	private function get_changed_pair( Context\Type\Pair $pair, array $item ) {
		$key = $pair->get_key();
		$value = $pair->get_value();

		if ( $item['type'] === 'delete' ) {
			return $this->get_deleted( $pair );
		}

		if ( $item['type'] === 'replace' ) {
			$key = $this->get_replaced( $key, $item['key'] );
		}

		if ( $item['value_type'] === 'replace' ) {
			$value = $this->get_replaced( $value, $item['value'] );
		}

		return new Context\Type\Pair( $key, $value, $pair->get_id() );
	}

	/**
	 * Get a deleted version of a pair
	 *
	 * @param Context\Type\Pair $pair Pair.
	 * @return Context\Type\Pair
	 */
	private function get_deleted( Context\Type\Pair $pair ) {
		return new Context\Type\Pair( new Context\Type\Delete( $this->get_text( $pair->get_key() ) ), new Context\Type\Delete( $this->get_text( $pair->get_value() ) ), $pair->get_id() );
	}

	/**
	 * Get a replacement for a context
	 *
	 * @param Context\Context $context Context.
	 * @param string $value New value.
	 * @return Context\Type\Replace
	 */
	private function get_replaced( Context\Context $context, string $value ) {
		$replace = new Context\Type\Replace( $this->get_text( $context ) );
		$replace->set_replacement( $value );

		return $replace;
	}

	/**
	 * Get the text of a key or value
	 *
	 * @param Context\Context $context Context.
	 * @return string
	 */
	private function get_text( Context\Context $context ) {
		if ( $context instanceof Context\Type\Value || $context instanceof Context\Type\Text ) {
			return (string) $context->get_value();
		}

		return '';
	}
}
