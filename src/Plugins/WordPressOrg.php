<?php
/**
 * WordPress.org plugin search and install.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Plugins;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only remote code this plugin downloads is a plugin zip from WordPress.org, after approval.
 */
class WordPressOrg {

	/**
	 * Search the plugin directory.
	 *
	 * @param string $query Search text.
	 * @return array<int, array<string, mixed>>
	 */
	public function search( string $query ): array {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$query = sanitize_text_field( $query );
		if ( strlen( $query ) < 2 ) {
			throw new UserException( __( 'Enter a longer search.', 'wp-ai-agent' ) );
		}

		$result = plugins_api(
			'query_plugins',
			array(
				'search'   => $query,
				'per_page' => 5,
				'fields'   => array(
					'short_description' => true,
					'icons'             => false,
					'sections'          => false,
				),
			)
		);
		if ( is_wp_error( $result ) ) {
			throw new UserException( $result->get_error_message() );
		}

		$plugins = array();
		$rows    = isset( $result->plugins ) && is_array( $result->plugins ) ? $result->plugins : array();
		foreach ( $rows as $plugin ) {
			if ( is_array( $plugin ) ) {
				$plugin = (object) $plugin;
			}
			if ( ! is_object( $plugin ) ) {
				continue;
			}
			$plugins[] = array(
				'slug'            => (string) ( $plugin->slug ?? '' ),
				'name'            => (string) ( $plugin->name ?? '' ),
				'description'     => wp_strip_all_tags( (string) ( $plugin->short_description ?? '' ) ),
				'rating'          => (int) ( $plugin->rating ?? 0 ),
				'active_installs' => (int) ( $plugin->active_installs ?? 0 ),
			);
		}
		return $plugins;
	}

	/**
	 * Install a plugin by slug from downloads.wordpress.org.
	 *
	 * @param string $slug Plugin slug.
	 */
	public function install( string $slug ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$slug = sanitize_key( $slug );
		$api  = plugins_api( 'plugin_information', array( 'slug' => $slug ) );
		if ( is_wp_error( $api ) || ! is_object( $api ) || empty( $api->download_link ) ) {
			throw new UserException( __( 'That plugin was not found on WordPress.org.', 'wp-ai-agent' ) );
		}

		$host = (string) wp_parse_url( (string) $api->download_link, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'downloads.wordpress.org', 'downloads.w.org' ), true ) ) {
			throw new UserException( __( 'Refusing to download a plugin from anywhere but WordPress.org.', 'wp-ai-agent' ) );
		}

		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$result   = $upgrader->install( (string) $api->download_link );
		if ( is_wp_error( $result ) ) {
			throw new UserException( $result->get_error_message() );
		}
		if ( true !== $result ) {
			throw new UserException( __( 'WordPress could not install that plugin.', 'wp-ai-agent' ) );
		}
	}
}
