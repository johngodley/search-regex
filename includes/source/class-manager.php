<?php

namespace SearchRegex\Source;

use SearchRegex\Schema;
use SearchRegex\Filter;
use SearchRegex\Plugin;

/**
 * Create Source objects
 *
 * @phpstan-type SourceConfig array{name: string, class: string, label: string, type: string}
 * @phpstan-type SourceGroup array{name: string, label: string, sources: list<SourceConfig>}
 * @phpstan-type FilterConfig array{column?: string, logic?: string, value?: mixed, type?: string}
 */
class Manager {
	/**
	 * Source classes that contain sensitive data, and are administrator-only
	 */
	const SENSITIVE_CLASSES = [
		Core\User::class,
		Core\User_Meta::class,
		Core\Options::class,
	];

	/**
	 * Return all the core source types
	 *
	 * @return list<SourceConfig>
	 */
	private static function get_core_sources() {
		$sources = [
			[
				'name' => 'posts',
				'class' => \SearchRegex\Source\Core\Post::class,
				'label' => __( 'Posts (core & custom)', 'search-regex' ),
				'type' => 'core',
			],
			[
				'name' => 'comment',
				'class' => \SearchRegex\Source\Core\Comment::class,
				'label' => __( 'Comments', 'search-regex' ),
				'type' => 'core',
			],
			[
				'name' => 'user',
				'class' => \SearchRegex\Source\Core\User::class,
				'label' => __( 'Users', 'search-regex' ),
				'type' => 'core',
			],
			[
				'name' => 'options',
				'class' => \SearchRegex\Source\Core\Options::class,
				'label' => __( 'WordPress Options', 'search-regex' ),
				'type' => 'core',
			],
		];

		return apply_filters( 'searchregex_sources_core', $sources );
	}

	/**
	 * Return all the advanced source types
	 *
	 * @return list<SourceConfig>
	 */
	private static function get_advanced_sources() {
		$sources = [
			[
				'name' => 'post-meta',
				'class' => \SearchRegex\Source\Core\Post_Meta::class,
				'label' => __( 'Post Meta', 'search-regex' ),
				'type' => 'advanced',
			],
			[
				'name' => 'comment-meta',
				'class' => \SearchRegex\Source\Core\Comment_Meta::class,
				'label' => __( 'Comment Meta', 'search-regex' ),
				'type' => 'advanced',
			],
			[
				'name' => 'user-meta',
				'class' => \SearchRegex\Source\Core\User_Meta::class,
				'label' => __( 'User Meta', 'search-regex' ),
				'type' => 'advanced',
			],
			[
				'name' => 'terms',
				'class' => \SearchRegex\Source\Core\Terms::class,
				'label' => __( 'Terms', 'search-regex' ),
				'type' => 'advanced',
			],
		];

		return apply_filters( 'searchregex_sources_advanced', $sources );
	}

	/**
	 * Return an array of all the database sources. Note this is filtered with `searchregex_sources`
	 *
	 * @return list<SourceConfig>
	 */
	public static function get_all_sources() {
		$core_sources = self::get_core_sources();
		$advanced_sources = self::get_advanced_sources();

		// Load custom stuff here
		$plugin_sources = glob( __DIR__ . '/plugin/*.php' );

		if ( is_array( $plugin_sources ) ) {
			foreach ( $plugin_sources as $plugin ) {
				require_once $plugin;
			}
		}

		/** @var list<array<string, mixed>> $plugin_sources */
		$plugin_sources = apply_filters( 'searchregex_sources_plugin', [] );
		$plugin_sources = array_map(
			fn( $source ) => array_merge( $source, [ 'type' => 'plugin' ] ),
			$plugin_sources
		);

		/** @var list<SourceConfig> $result */
		$result = array_values(
			array_merge( array_values( $core_sources ), array_values( $advanced_sources ), array_values( $plugin_sources ) )
		);
		return $result;
	}

	/**
	 * Get schema for a list of sources
	 *
	 * @param string[] $sources Sources.
	 * @param bool $only_accessible Only include sources that the current user can access.
	 * @return list<array<string, mixed>>
	 */
	public static function get_schema( array $sources = [], $only_accessible = false ) {
		$all = self::get_all_source_names();
		$handlers = self::get( $all, [] );
		$schema = [];

		foreach ( $handlers as $source ) {
			if ( $only_accessible && ! self::can_access_class( get_class( $source ) ) ) {
				continue;
			}

			$newschema = $source->get_schema_for_source();
			$newschema['type'] = $source->get_type() === 'post' ? 'posts' : $source->get_type();

			if ( count( $sources ) === 0 || in_array( $source->get_type(), $sources, true ) ) {
				$schema[] = $newschema;
			}
		}

		return apply_filters( 'searchregex_schema_source', $schema );
	}

	/**
	 * Get all the sources grouped into 'core', 'posttype', and 'plugin' groups.
	 *
	 * @param bool $only_accessible Only include sources that the current user can access.
	 * @return list<SourceGroup>
	 */
	public static function get_all_grouped( $only_accessible = false ) {
		$sources = self::get_all_sources();

		if ( $only_accessible ) {
			$sources = array_filter( $sources, fn( $source ) => self::can_access_class( $source['class'] ) );
		}

		$groups = [
			[
				'name' => 'core',
				'label' => __( 'Standard', 'search-regex' ),
				'sources' => array_values(
					array_filter(
						$sources, fn( $source ) => $source['type'] === 'core'
					)
				),
			],
			[
				'name' => 'advanced',
				'label' => __( 'Advanced', 'search-regex' ),
				'sources' => array_values(
					array_filter(
						$sources, fn( $source ) => $source['type'] === 'advanced'
					)
				),
			],
			[
				'name' => 'plugin',
				'label' => __( 'Plugins', 'search-regex' ),
				'sources' => array_values(
					array_filter(
						$sources, fn( $source ) => $source['type'] === 'plugin'
					)
				),
			],
		];

		return array_values(
			array_filter(
				apply_filters( 'searchregex_source_groups', $groups ), fn( $group ) => count( $group['sources'] ) > 0
			)
		);
	}

	/**
	 * Return a particular Source object for the given name
	 *
	 * @param string $source Source name.
	 * @param array<Filter\Filter> $filters Search filters.
	 * @return Source|null
	 */
	private static function get_handler_for_source( $source, array $filters ) {
		$sources = self::get_all_sources();

		foreach ( $sources as $handler ) {
			if ( $handler['name'] === $source ) {
				// Only use the filters for this source
				$filters = array_filter(
					$filters, fn( $filter ) => $filter->is_for_source( $source )
				);

				// Create the source
				/** @var Source $instance */
				$instance = new $handler['class']( $handler, $filters );
				return $instance;
			}
		}

		return null;
	}

	/**
	 * Return a list of all source names only. This can be used for checking a name is allowed.
	 *
	 * @return string[] Array of source names
	 */
	public static function get_all_source_names() {
		$sources = self::get_all_sources();

		return array_map(
			fn( $source ) => $source['name'],
			$sources
		);
	}

	/**
	 * Determine whether a source class contains sensitive data.
	 *
	 * @param string $class_name Source class.
	 * @return bool
	 */
	public static function is_sensitive_class( $class_name ) {
		foreach ( self::SENSITIVE_CLASSES as $sensitive ) {
			if ( is_a( $class_name, $sensitive, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether the current user can access a source class.
	 *
	 * Sensitive data is administrator-only. On multisite it also needs a network capability, as the user tables are shared
	 * by every site, and WordPress only lets network administrators edit every option.
	 *
	 * @param string $class_name Source class.
	 * @return bool
	 */
	public static function can_access_class( $class_name ) {
		if ( ! self::is_sensitive_class( $class_name ) ) {
			return true;
		}

		if ( ! Plugin\Capabilities::is_administrator() ) {
			return false;
		}

		$is_user = is_a( $class_name, Core\User::class, true ) || is_a( $class_name, Core\User_Meta::class, true );

		return ! is_multisite() || current_user_can( $is_user ? 'manage_network_users' : 'manage_network_options' );
	}

	/**
	 * Determine whether the current user can access a registered source. An unknown source has nothing to protect, and
	 * is left for validation to reject.
	 *
	 * @param string $source_name Source name.
	 * @return bool
	 */
	public static function can_access_source( $source_name ) {
		foreach ( self::get_all_sources() as $source ) {
			if ( $source['name'] === $source_name ) {
				return self::can_access_class( $source['class'] );
			}
		}

		return true;
	}

	/**
	 * Determine whether a registered source contains sensitive data, such as user data or WordPress options.
	 *
	 * This checks the configured handler class rather than the public source name so aliases and
	 * subclasses cannot bypass source-specific authorization checks.
	 *
	 * @param string $source_name Source name.
	 * @return bool
	 */
	public static function is_sensitive_source( $source_name ) {
		foreach ( self::get_all_sources() as $source ) {
			if ( $source['name'] === $source_name ) {
				return self::is_sensitive_class( $source['class'] );
			}
		}

		return false;
	}

	/**
	 * Is a registered source handled by a class, or a subclass of it? A source can be registered again under another
	 * name, so the name alone doesn't say what data it contains.
	 *
	 * @param string $source_name Source name.
	 * @param class-string<Source> $class_name Source class.
	 * @return bool
	 */
	public static function is_source_of_class( $source_name, $class_name ) {
		foreach ( self::get_all_sources() as $source ) {
			if ( $source['name'] === $source_name ) {
				return is_a( $source['class'], $class_name, true );
			}
		}

		return false;
	}

	/**
	 * Get all the specified sources as source objects
	 *
	 * @param string[] $sources Array of source names.
	 * @param array<Filter\Filter> $filters Search filters.
	 * @return Source[] The array of source objects
	 */
	public static function get( $sources, array $filters ) {
		$handlers = [];

		// Create handlers for everything else
		foreach ( $sources as $source ) {
			$handler = self::get_handler_for_source( $source, $filters );

			if ( $handler ) {
				$handlers[] = $handler;
			}
		}

		return $handlers;
	}

	/**
	 * Get preload data for a source.
	 *
	 * @param string $source_name Source.
	 * @param FilterConfig $filter Filter JSON.
	 * @return list<array{label:string, value:string}>
	 */
	public static function get_schema_preload( $source_name, $filter ) {
		$source = self::get_handler_for_source( $source_name, [] );

		if ( $source ) {
			$schema = $source->get_schema();

			foreach ( $schema['columns'] as $column ) {
				if ( isset( $filter['column'] ) && $column['column'] === $filter['column'] ) {
					$preload = false;
					if ( $column['type'] === 'member' ) {
						$preload = true;
					} elseif ( $column['type'] === 'integer' && ( ! isset( $filter['logic'] ) || ( $filter['logic'] === 'equals' || $filter['logic'] === 'notequals' ) ) ) {
						$preload = true;
					}

					if ( $preload ) {
						$schema = new Schema\Source( $source->get_schema() );
						$filter = Filter\Type\Filter_Type::create( $filter, new Schema\Column( $column, $schema ) );

						if ( $filter ) {
							return $source->get_filter_preload( $column, $filter );
						}
					}
				}
			}
		}

		return [];
	}
}
