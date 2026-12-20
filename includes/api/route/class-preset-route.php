<?php

namespace SearchRegex\Api\Route;

use SearchRegex\Search;
use SearchRegex\Api;
use WP_REST_Request;
use WP_Error;

/**
 * Search API endpoint
 */
class Preset_Route extends Api\Route {
	/**
	 * Get preset API params
	 *
	 * @return array<string, mixed>
	 */
	private function get_preset_params() {
		$search = $this->get_search_params();

		$search['searchPhrase']['type'] = [ 'string', 'null' ];
		unset( $search['searchPhrase']['required'] );
		unset( $search['source']['required'] );
		unset( $search['searchPhrase']['validate_callback'] );

		$base_params = [
			'name' => [
				'description' => 'Name for the preset',
				'type' => 'string',
				'required' => true,
			],
			'description' => [
				'description' => 'Preset description',
				'type' => 'string',
				'required' => false,
			],
			'locked' => [
				'description' => 'List of locked fields',
				'type' => 'array',
				'items' => [
					'type' => 'string',
				],
				'validate_callback' => [ $this, 'validate_locked' ],
				'required' => false,
			],
			'tags' => [
				'description' => 'Array of tags',
				'type' => 'array',
				'items' => [
					'type' => 'object',
					'properties' => [
						'name' => [ 'type' => 'string' ],
						'title' => [ 'type' => 'string' ],
					],
				],
				'validate_callback' => [ $this, 'validate_tags' ],
				'required' => false,
			],
		];

		return array_merge( $base_params, $search );
	}

	/**
	 * Search API endpoint constructor
	 *
	 * @param non-falsy-string $namespace Namespace.
	 */
	public function __construct( $namespace ) {
		register_rest_route(
			$namespace,
			'/preset',
			[
				$this->get_route( \WP_REST_Server::READABLE, 'route_list', [ $this, 'permission_callback' ] ),
			]
		);

		register_rest_route(
			$namespace,
			'/preset',
			[
				array_merge(
					[ 'args' => $this->get_preset_params() ],
					$this->get_route( \WP_REST_Server::EDITABLE, 'route_create', [ $this, 'permission_callback' ] )
				),
			]
		);

		register_rest_route(
			$namespace,
			'/preset/import',
			[
				$this->get_route( \WP_REST_Server::EDITABLE, 'route_import', [ $this, 'permission_callback' ] ),
			]
		);

		register_rest_route(
			$namespace,
			'/preset/id/(?P<id>[A-Za-z0-9]+)',
			[
				array_merge(
					[ 'args' => $this->get_preset_params() ],
					$this->get_route( \WP_REST_Server::EDITABLE, 'route_update', [ $this, 'permission_callback' ] )
				),
			]
		);

		register_rest_route(
			$namespace,
			'/preset/id/(?P<id>[A-Za-z0-9]+)/delete',
			[
				$this->get_route( \WP_REST_Server::EDITABLE, 'route_delete', [ $this, 'permission_callback' ] ),
			]
		);
	}

	/**
	 * Create a new preset
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request API request.
	 * @return array<string, mixed>|WP_Error
	 */
	public function route_create( WP_REST_Request $request ) {
		$params = $request->get_params();

		$preset = new Search\Preset( $params );
		if ( ! $preset->can_access() ) {
			return $this->get_forbidden_error();
		}

		$created = $preset->create();
		if ( $created instanceof WP_Error ) {
			return $created;
		}

		return [
			'current' => $preset->to_json(),
			'presets' => Search\Preset::get_available(),
		];
	}

	/**
	 * Import presets from an upload
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request API request.
	 * @return array<string, mixed>|WP_Error
	 */
	public function route_import( WP_REST_Request $request ) {
		$upload = $request->get_file_params();
		$filename = $upload['file']['tmp_name'] ?? null;

		// This is an array if multiple files are uploaded
		if ( is_string( $filename ) && is_uploaded_file( $filename ) ) {
			$result = Search\Preset::import( $filename );
			if ( $result instanceof WP_Error ) {
				return $result;
			}

			if ( $result['imported'] > 0 ) {
				return [
					'presets' => Search\Preset::get_available(),
					'imported' => $result['imported'],
					'skipped' => $result['skipped'],
				];
			}

			if ( $result['skipped'] > 0 ) {
				return $this->get_forbidden_error();
			}
		}

		return new WP_Error( 'searchregex_import_preset', 'Invalid import file', [ 'status' => 400 ] );
	}

	/**
	 * Update an existing preset
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request API request.
	 * @return array<string, mixed>|WP_Error
	 */
	public function route_update( WP_REST_Request $request ) {
		$params = $request->get_params();

		$preset = Search\Preset::get( $params['id'] );
		if ( $preset && $preset->can_access() ) {
			// The updated sources and action come from the params, or the existing (accessible) preset
			if ( ! ( new Search\Preset( $params ) )->can_access() ) {
				return $this->get_forbidden_error();
			}

			$updated = $preset->update( $params );
			if ( $updated instanceof WP_Error ) {
				return $updated;
			}

			return [
				'current' => $preset->to_json(),
				'presets' => Search\Preset::get_available(),
			];
		}

		return new WP_Error( 'searchregex', 'No preset of that ID', [ 'status' => 404 ] );
	}

	/**
	 * Delete an existing preset
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request API request.
	 * @return array<string, mixed>|WP_Error
	 */
	public function route_delete( WP_REST_Request $request ) {
		$params = $request->get_params();

		$preset = Search\Preset::get( $params['id'] );
		if ( $preset && $preset->can_access() ) {
			$preset->delete();

			return [
				'current' => $preset->to_json(),
				'presets' => Search\Preset::get_available(),
			];
		}

		return new WP_Error( 'searchregex', 'No preset of that ID', [ 'status' => 404 ] );
	}

	/**
	 * Return a list of presets
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request API request.
	 * @return array<string, mixed>
	 */
	public function route_list( WP_REST_Request $request ) {
		$params = $request->get_params();

		if ( isset( $params['force'] ) ) {
			header( 'Content-Type: application/json' );
			header( 'Content-Transfer-Encoding: Binary' );
			header( 'Content-disposition: attachment; filename="presets.json"' );

			return array_map(
				function ( $preset ) {
					unset( $preset['id'] );

					if ( isset( $preset['tags'] ) && $preset['tags'] === [] ) {
						unset( $preset['tags'] );
					}

					if ( isset( $preset['locked'] ) && $preset['locked'] === [] ) {
						unset( $preset['locked'] );
					}

					return $preset;
				}, Search\Preset::get_available()
			);
		}

		return [
			'presets' => Search\Preset::get_available(),
		];
	}

	/**
	 * Error returned when a preset uses an administrator-only source or action
	 *
	 * @return WP_Error
	 */
	private function get_forbidden_error() {
		return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', [ 'status' => rest_authorization_required_code() ] );
	}

	/**
	 * Validate that the locked params are valid
	 *
	 * @param array<string, mixed>|string $value The value to validate.
	 * @param WP_REST_Request<array<string, mixed>> $_request The request.
	 * @param array<string, mixed> $_param The array of parameters.
	 * @return WP_Error|bool true or false
	 */
	public function validate_locked( $value, WP_REST_Request $_request, $_param ) {
		$preset = new Search\Preset();

		if ( is_array( $value ) ) {
			$filtered = array_filter(
				$value, fn( $item ) => in_array( $item, $preset->get_allowed_fields(), true )
			);

			if ( count( $value ) === count( $filtered ) ) {
				return true;
			}
		}

		return new WP_Error( 'rest_invalid_param', 'Invalid locked params', [ 'status' => 400 ] );
	}

	/**
	 * Validate that the tag params are valid
	 *
	 * @param array<string, mixed>|string $value The value to validate.
	 * @param WP_REST_Request<array<string, mixed>> $_request The request.
	 * @param array<string, mixed> $_param The array of parameters.
	 * @return WP_Error|bool true or false
	 */
	public function validate_tags( $value, WP_REST_Request $_request, $_param ) {
		if ( is_array( $value ) ) {
			$filtered = array_filter(
				$value, fn( $item ) => isset( $item['name'] ) && isset( $item['title'] )
			);

			if ( count( $value ) === count( $filtered ) ) {
				return true;
			}
		}

		return new WP_Error( 'rest_invalid_param', 'Invalid tag params', [ 'status' => 400 ] );
	}
}
