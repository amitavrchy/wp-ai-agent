<?php
/**
 * Shared setup for plugin tests.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Decision\DecisionStore;
use PHPUnit\Framework\TestCase;

/**
 * Sets an administrator and a permissive decision for direct pipeline calls.
 */
abstract class PluginTestCase extends TestCase {

	/**
	 * Act as the first administrator.
	 */
	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( 1 );
		DecisionStore::remember(
			1,
			array(
				'rung' => 'third_party_patch',
				'risk' => 4,
			)
		);
	}

	/**
	 * Remove a plugin directory created by a test.
	 *
	 * @param string $slug Plugin slug.
	 */
	protected function remove_plugin( string $slug ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$files = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$plugin_slug = str_contains( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
			if ( $plugin_slug === $slug ) {
				$files[] = $file;
			}
		}
		if ( $files ) {
			deactivate_plugins( $files );
		}
		$dir = WP_CONTENT_DIR . '/plugins/' . $slug;
		if ( is_dir( $dir ) ) {
			$this->remove_tree( $dir );
		}
		$file = WP_CONTENT_DIR . '/plugins/' . $slug . '.php';
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache();
		}
	}

	/**
	 * @param string $dir Directory.
	 */
	private function remove_tree( string $dir ): void {
		$items = scandir( $dir );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) ) {
				$this->remove_tree( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dir );
	}
}
