<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ICC_PLUGINS_REGISTRY_API_VERSION' ) ) {
	define( 'ICC_PLUGINS_REGISTRY_API_VERSION', 1 );
}
if ( ! defined( 'ICC_PLUGINS_REGISTRY_API_VERSION_V2' ) ) {
	define( 'ICC_PLUGINS_REGISTRY_API_VERSION_V2', 2 );
}
if ( ! defined( 'ICC_PLUGINS_REGISTRY_LEGACY_HELPER' ) ) {
	define( 'ICC_PLUGINS_REGISTRY_LEGACY_HELPER', function_exists( 'icc_plugins_registry_register' ) && ! function_exists( 'icc_plugins_registry_register_v1' ) );
}

if ( ! class_exists( 'ICC_Plugins_Registry_V1', false ) ) {
	final class ICC_Plugins_Registry_V1 {
		const API_VERSION = 1;
		const PARENT_SLUG = 'icc-plugins';
		const CAPABILITY = 'manage_options';
		const PLUGINS = array(
			array( 'id' => 'utility-tools', 'sequence' => 1, 'slug' => 'icc-utility-tools', 'title' => 'Utility Tools' ),
			array( 'id' => 'html-block', 'sequence' => 2, 'slug' => 'icc-html-block', 'title' => 'HTML Block' ),
			array( 'id' => 'visitor-analytics', 'sequence' => 3, 'slug' => 'iccva', 'title' => 'Visitor Analytics' ),
			array( 'id' => 'call-request', 'sequence' => 4, 'slug' => 'icc-call-request', 'title' => 'Call Request' ),
			array( 'id' => 'smartmember', 'sequence' => 5, 'slug' => 'icc-smartmember', 'title' => 'SmartMember' ),
		);

		private static $instance = null;
		private $registered_plugins = array();

		private function __construct() {
			add_action( 'admin_menu', array( $this, 'register_parent_menu' ), 5 );
			add_action( 'admin_menu', array( $this, 'register_submenus' ), 999 );
			add_action( 'admin_menu', array( $this, 'remove_legacy_standalone_menus' ), 1000 );
		}

		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public static function register_plugin( $plugin_id, $plugin_file, $callback, $capability = self::CAPABILITY ) {
			$registry = self::instance();
			$manifest_error = self::validate_manifest();
			if ( is_wp_error( $manifest_error ) ) {
				return self::report_error( $manifest_error );
			}

			$definition = self::get_definition( $plugin_id );
			if ( ! $definition ) {
				return self::report_error( new WP_Error( 'icc_plugins_unknown_id', 'The ICC plugin ID is not in the permanent registry.' ) );
			}
			if ( isset( $registry->registered_plugins[ $plugin_id ] ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_duplicate_id', 'This ICC plugin ID has already been registered.' ) );
			}
			if ( ! is_string( $plugin_file ) || ! is_file( $plugin_file ) || ! function_exists( 'plugin_basename' ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_missing_file', 'The ICC plugin file is not installed.' ) );
			}
			if ( ! is_callable( $callback ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_callback', 'The ICC plugin page callback is not callable.' ) );
			}
			if ( ! is_string( $capability ) || '' === trim( $capability ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_capability', 'A valid capability is required.' ) );
			}

			$plugin_basename = plugin_basename( $plugin_file );
			$active_plugins = (array) get_option( 'active_plugins', array() );
			$network_active_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( ! in_array( $plugin_basename, $active_plugins, true ) && ! isset( $network_active_plugins[ $plugin_basename ] ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_inactive', 'Only installed, active ICC plugins can register a submenu.' ) );
			}

			foreach ( $registry->registered_plugins as $registered ) {
				if ( $registered['slug'] === $definition['slug'] ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_slug', 'An ICC submenu slug has already been registered.' ) );
				}
				if ( $registered['sequence'] === $definition['sequence'] ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_sequence', 'An ICC sequence number has already been registered.' ) );
				}
			}

			$registry->registered_plugins[ $plugin_id ] = array(
				'sequence' => $definition['sequence'],
				'slug' => $definition['slug'],
				'title' => $definition['title'],
				'callback' => $callback,
				'capability' => $capability,
			);
			return true;
		}

		public static function register_plugin_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability = self::CAPABILITY ) {
			$known_plugin = self::get_definition( $plugin_id );
			if ( $known_plugin ) {
				if ( $title !== $known_plugin['title'] || $slug !== $known_plugin['slug'] || $sequence !== $known_plugin['sequence'] ) {
					return self::report_error( new WP_Error( 'icc_plugins_reserved_metadata', 'Built-in ICC plugin metadata and sequence are permanent.' ) );
				}
				return self::register_plugin( $plugin_id, $plugin_file, $callback, $capability );
			}

			if ( ! is_string( $plugin_id ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $plugin_id ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_id', 'The ICC plugin ID must be a lowercase slug.' ) );
			}
			if ( ! is_string( $title ) || '' === trim( $title ) || ! is_string( $slug ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_metadata', 'A title and valid lowercase submenu slug are required.' ) );
			}
			if ( ! is_int( $sequence ) || $sequence < 6 ) {
				return self::report_error( new WP_Error( 'icc_plugins_reserved_sequence', 'New ICC plugins must use a permanent sequence number of 6 or higher.' ) );
			}
			if ( ! is_string( $plugin_file ) || ! is_file( $plugin_file ) || ! function_exists( 'plugin_basename' ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_missing_file', 'The ICC plugin file is not installed.' ) );
			}
			if ( ! is_callable( $callback ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_callback', 'The ICC plugin page callback is not callable.' ) );
			}
			if ( ! is_string( $capability ) || '' === trim( $capability ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_invalid_capability', 'A valid capability is required.' ) );
			}

			$plugin_basename = plugin_basename( $plugin_file );
			$active_plugins = (array) get_option( 'active_plugins', array() );
			$network_active_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( ! in_array( $plugin_basename, $active_plugins, true ) && ! isset( $network_active_plugins[ $plugin_basename ] ) ) {
				return self::report_error( new WP_Error( 'icc_plugins_inactive', 'Only installed, active ICC plugins can register a submenu.' ) );
			}

			foreach ( self::PLUGINS as $reserved_plugin ) {
				if ( $reserved_plugin['slug'] === $slug ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_slug', 'The submenu slug is reserved by a built-in ICC plugin.' ) );
				}
			}

			$registry = self::instance();
			foreach ( $registry->registered_plugins as $registered_id => $registered ) {
				if ( $registered_id === $plugin_id ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_id', 'This ICC plugin ID has already been registered.' ) );
				}
				if ( $registered['slug'] === $slug ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_slug', 'An ICC submenu slug has already been registered.' ) );
				}
				if ( $registered['sequence'] === $sequence ) {
					return self::report_error( new WP_Error( 'icc_plugins_duplicate_sequence', 'An ICC sequence number has already been registered.' ) );
				}
			}

			$registry->registered_plugins[ $plugin_id ] = array(
				'sequence' => $sequence,
				'slug' => $slug,
				'title' => $title,
				'callback' => $callback,
				'capability' => $capability,
			);
			return true;
		}

		public function register_parent_menu() {
			add_menu_page(
				'ICC PLUGINS',
				'ICC PLUGINS',
				self::CAPABILITY,
				self::PARENT_SLUG,
				array( $this, 'render_parent_page' ),
				'dashicons-admin-plugins',
				58
			);
		}

		public function register_submenus() {
			foreach ( self::PLUGINS as $plugin ) {
				remove_submenu_page( self::PARENT_SLUG, $plugin['slug'] );
			}
			$plugins = array_values( $this->registered_plugins );
			usort( $plugins, array( $this, 'compare_sequence' ) );
			foreach ( $plugins as $plugin ) {
				add_submenu_page(
					self::PARENT_SLUG,
					$plugin['title'],
					$plugin['title'],
					$plugin['capability'],
					$plugin['slug'],
					$plugin['callback']
				);
			}
			remove_submenu_page( self::PARENT_SLUG, self::PARENT_SLUG );
		}

		public function remove_legacy_standalone_menus() {
			foreach ( self::PLUGINS as $plugin ) {
				remove_menu_page( $plugin['slug'] );
			}
		}

		public function render_parent_page() {
			if ( ! current_user_can( self::CAPABILITY ) ) {
				return;
			}
			?>
			<div class="wrap">
				<h1>ICC PLUGINS</h1>
				<p>Select an ICC plugin from the menu.</p>
			</div>
			<?php
		}

		public function compare_sequence( $first, $second ) {
			return $first['sequence'] <=> $second['sequence'];
		}

		private static function get_definition( $plugin_id ) {
			if ( ! is_string( $plugin_id ) ) {
				return null;
			}
			foreach ( self::PLUGINS as $plugin ) {
				if ( $plugin['id'] === $plugin_id ) {
					return $plugin;
				}
			}
			return null;
		}

		private static function validate_manifest() {
			$ids = array();
			$slugs = array();
			$sequences = array();
			foreach ( self::PLUGINS as $plugin ) {
				if ( isset( $ids[ $plugin['id'] ] ) ) {
					return new WP_Error( 'icc_plugins_duplicate_id', 'The registry contains a duplicate plugin ID.' );
				}
				if ( isset( $slugs[ $plugin['slug'] ] ) ) {
					return new WP_Error( 'icc_plugins_duplicate_slug', 'The registry contains a duplicate submenu slug.' );
				}
				if ( isset( $sequences[ $plugin['sequence'] ] ) ) {
					return new WP_Error( 'icc_plugins_duplicate_sequence', 'The registry contains a duplicate sequence number.' );
				}
				$ids[ $plugin['id'] ] = true;
				$slugs[ $plugin['slug'] ] = true;
				$sequences[ $plugin['sequence'] ] = true;
			}
			return true;
		}

		private static function report_error( $error ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[ICC Plugins Registry] ' . $error->get_error_message() );
			}
			return $error;
		}
	}
}

if ( ! class_exists( 'ICC_Plugins_Registry', false ) && class_exists( 'ICC_Plugins_Registry_V1', false ) ) {
	class_alias( 'ICC_Plugins_Registry_V1', 'ICC_Plugins_Registry' );
}

if ( ! function_exists( 'icc_plugins_registry_register_v1' ) ) {
	function icc_plugins_registry_register_v1( $plugin_id, $plugin_file, $callback, $capability = 'manage_options' ) {
		if ( function_exists( 'icc_plugins_register' ) ) {
			return icc_plugins_register( $plugin_id, $plugin_file, $callback, $capability );
		}
		if ( ICC_PLUGINS_REGISTRY_LEGACY_HELPER ) {
			return icc_plugins_registry_register( $plugin_id, $plugin_file, $callback, $capability );
		}
		if ( ! class_exists( 'ICC_Plugins_Registry_V1', false ) || ! method_exists( 'ICC_Plugins_Registry_V1', 'register_plugin' ) ) {
			return new WP_Error( 'icc_plugins_registry_api_unavailable', 'ICC Plugins Registry API V1 is unavailable.' );
		}
		return ICC_Plugins_Registry_V1::register_plugin( $plugin_id, $plugin_file, $callback, $capability );
	}
}

if ( ! function_exists( 'icc_plugins_registry_register_v2' ) ) {
	function icc_plugins_registry_register_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability = 'manage_options' ) {
		if ( function_exists( 'icc_plugins_register' ) || ICC_PLUGINS_REGISTRY_LEGACY_HELPER ) {
			return icc_plugins_registry_register_extension_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability );
		}
		if ( class_exists( 'ICC_Plugins_Registry_V1', false ) && method_exists( 'ICC_Plugins_Registry_V1', 'register_plugin_v2' ) ) {
			return ICC_Plugins_Registry_V1::register_plugin_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability );
		}
		return icc_plugins_registry_register_extension_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability );
	}
}

if ( ! function_exists( 'icc_plugins_registry_register_extension_v2' ) ) {
	function icc_plugins_registry_register_extension_v2( $plugin_id, $plugin_file, $title, $slug, $sequence, $callback, $capability ) {
		$builtins = ICC_Plugins_Registry_V1::PLUGINS;
		foreach ( $builtins as $builtin ) {
			if ( $plugin_id === $builtin['id'] ) {
				if ( $title !== $builtin['title'] || $slug !== $builtin['slug'] || $sequence !== $builtin['sequence'] ) {
				return new WP_Error( 'icc_plugins_reserved_metadata', 'Built-in ICC plugin metadata and sequence are permanent.' );
			}
			if ( function_exists( 'icc_plugins_registry_register_v1' ) ) {
				return icc_plugins_registry_register_v1( $plugin_id, $plugin_file, $callback, $capability );
			}
			if ( function_exists( 'icc_plugins_register' ) ) {
				return icc_plugins_register( $plugin_id, $plugin_file, $callback, $capability );
			}
			return new WP_Error( 'icc_plugins_registry_api_unavailable', 'The existing registry cannot register this built-in plugin.' );
		}
		}

		if ( ! is_string( $plugin_id ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $plugin_id ) ) {
			return new WP_Error( 'icc_plugins_invalid_id', 'The ICC plugin ID must be a lowercase slug.' );
		}
		if ( ! is_string( $title ) || '' === trim( $title ) || ! is_string( $slug ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
			return new WP_Error( 'icc_plugins_invalid_metadata', 'A title and valid lowercase submenu slug are required.' );
		}
		if ( ! is_int( $sequence ) || $sequence < 6 ) {
			return new WP_Error( 'icc_plugins_reserved_sequence', 'New ICC plugins must use a permanent sequence number of 6 or higher.' );
		}
		if ( ! is_string( $plugin_file ) || ! is_file( $plugin_file ) || ! function_exists( 'plugin_basename' ) || ! is_callable( $callback ) ) {
			return new WP_Error( 'icc_plugins_invalid_plugin', 'The plugin file or callback is invalid.' );
		}
		if ( ! is_string( $capability ) || '' === trim( $capability ) ) {
			return new WP_Error( 'icc_plugins_invalid_capability', 'A valid capability is required.' );
		}

		$basename = plugin_basename( $plugin_file );
		$active_plugins = (array) get_option( 'active_plugins', array() );
		$network_active_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( ! in_array( $basename, $active_plugins, true ) && ! isset( $network_active_plugins[ $basename ] ) ) {
			return new WP_Error( 'icc_plugins_inactive', 'Only installed, active ICC plugins can register a submenu.' );
		}

		global $icc_plugins_registry_extensions_v2;
		if ( ! is_array( $icc_plugins_registry_extensions_v2 ) ) {
			$icc_plugins_registry_extensions_v2 = array();
		}
		foreach ( $builtins as $builtin ) {
			if ( $builtin['slug'] === $slug ) {
				return new WP_Error( 'icc_plugins_duplicate_slug', 'The submenu slug is reserved by a built-in ICC plugin.' );
			}
		}
		foreach ( $icc_plugins_registry_extensions_v2 as $registered_id => $registered ) {
			if ( $registered_id === $plugin_id ) {
				return new WP_Error( 'icc_plugins_duplicate_id', 'This ICC plugin ID has already been registered.' );
			}
			if ( $registered['slug'] === $slug ) {
				return new WP_Error( 'icc_plugins_duplicate_slug', 'An ICC submenu slug has already been registered.' );
			}
			if ( $registered['sequence'] === $sequence ) {
				return new WP_Error( 'icc_plugins_duplicate_sequence', 'An ICC sequence number has already been registered.' );
			}
		}

		if ( function_exists( 'icc_plugins_register' ) ) {
			// The legacy Core already owns the parent menu.
		} elseif ( ICC_PLUGINS_REGISTRY_LEGACY_HELPER && class_exists( 'ICC_Plugins_Registry', false ) && method_exists( 'ICC_Plugins_Registry', 'instance' ) ) {
			ICC_Plugins_Registry::instance();
		} elseif ( class_exists( 'ICC_Plugins_Registry_V1', false ) && method_exists( 'ICC_Plugins_Registry_V1', 'instance' ) ) {
			ICC_Plugins_Registry_V1::instance();
		} elseif ( class_exists( 'ICC_Plugins_Registry', false ) && method_exists( 'ICC_Plugins_Registry', 'instance' ) ) {
			ICC_Plugins_Registry::instance();
		} else {
			return new WP_Error( 'icc_plugins_registry_api_unavailable', 'No compatible ICC parent menu manager is available.' );
		}

		$icc_plugins_registry_extensions_v2[ $plugin_id ] = array(
			'title' => $title,
			'slug' => $slug,
			'sequence' => $sequence,
			'callback' => $callback,
			'capability' => $capability,
		);
		if ( false === has_action( 'admin_menu', 'icc_plugins_registry_render_extensions_v2' ) ) {
			add_action( 'admin_menu', 'icc_plugins_registry_render_extensions_v2', 1001 );
		}
		return true;
	}
}

if ( ! function_exists( 'icc_plugins_registry_render_extensions_v2' ) ) {
	function icc_plugins_registry_render_extensions_v2() {
		global $icc_plugins_registry_extensions_v2;
		$plugins = is_array( $icc_plugins_registry_extensions_v2 ) ? array_values( $icc_plugins_registry_extensions_v2 ) : array();
		usort( $plugins, function( $first, $second ) {
			return $first['sequence'] <=> $second['sequence'];
		} );
		foreach ( $plugins as $plugin ) {
			add_submenu_page( 'icc-plugins', $plugin['title'], $plugin['title'], $plugin['capability'], $plugin['slug'], $plugin['callback'] );
		}
	}
}

if ( ! function_exists( 'icc_plugins_registry_register' ) ) {
	function icc_plugins_registry_register( $plugin_id, $plugin_file, $callback, $capability = 'manage_options' ) {
		return icc_plugins_registry_register_v1( $plugin_id, $plugin_file, $callback, $capability );
	}
}