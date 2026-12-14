<?php
/**
 * Activation, deactivation, and uninstall.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent;

use CodeSaucer\WpAiAgent\Licensing\LicenseManager;
use CodeSaucer\WpAiAgent\Licensing\Trial;
use CodeSaucer\WpAiAgent\Support\Paths;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema, the fatal-error guard, and cleanup.
 */
class Activator {

	/**
	 * Create tables, the data directory, and the mu-plugin guard.
	 */
	public static function activate(): void {
		Database::install();
		Paths::data_dir();
		self::install_guard();
		if ( false === get_option( 'wpaa_settings', false ) ) {
			update_option(
				'wpaa_settings',
				array(
					'provider'        => ( defined( 'WP_AI_AGENT_STUB_PROVIDER' ) && WP_AI_AGENT_STUB_PROVIDER ) ? 'stub' : 'openai',
					'model'           => 'gpt-4o-mini',
					'custom_base_url' => '',
					'debug_mode'      => false,
					'keys'            => array(),
				),
				false
			);
		}
		// The trial starts on the first activation on this domain and is never reset.
		( new Trial() )->ensure_started();
		LicenseManager::schedule();
	}

	/**
	 * Deactivation keeps snapshots and the guard so a bad change can still roll back.
	 * Trial records and the license are kept too; only the daily license check is removed.
	 */
	public static function deactivate(): void {
		LicenseManager::unschedule();
	}

	/**
	 * Remove plugin data. Generated companion plugins are left in place.
	 */
	public static function uninstall(): void {
		global $wpdb;

		foreach ( Database::names() as $name ) {
			$table = $wpdb->prefix . 'wpaa_' . $name;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are an internal whitelist, and DROP TABLE cannot use a placeholder.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		delete_option( 'wpaa_settings' );
		delete_option( 'wpaa_db_version' );
		delete_option( 'wpaa_owned_plugins' );
		delete_option( 'wpaa_debug_offset' );

		// The stored license may go. Trial records (wpaa_trial, wpaa_trial_server, the
		// _wpaa_ts_* option, the uploads file) and wpaa_instance_id are kept on purpose
		// so deleting and reinstalling the plugin does not restart the trial.
		delete_option( LicenseManager::OPTION );
		LicenseManager::unschedule();

		$guard = WP_CONTENT_DIR . '/mu-plugins/wp-ai-agent-guard.php';
		if ( is_file( $guard ) ) {
			wp_delete_file( $guard );
		}

		self::remove_tree( WP_CONTENT_DIR . '/wp-ai-agent-data' );
	}

	/**
	 * Copy the guard into mu-plugins when the copy is missing or older.
	 */
	public static function install_guard(): void {
		$source   = WP_AI_AGENT_DIR . 'mu-plugin/wp-ai-agent-guard.php';
		$dest_dir = WP_CONTENT_DIR . '/mu-plugins';
		$dest     = $dest_dir . '/wp-ai-agent-guard.php';
		if ( ! is_readable( $source ) ) {
			return;
		}
		if ( ! is_dir( $dest_dir ) ) {
			wp_mkdir_p( $dest_dir );
		}
		if ( is_file( $dest ) && md5_file( $source ) === md5_file( $dest ) ) {
			return;
		}
		if ( copy( $source, $dest ) ) {
			\CodeSaucer\WpAiAgent\Support\Paths::invalidate_file( $dest );
		}
	}

	/**
	 * Delete a directory tree created by this plugin.
	 *
	 * @param string $dir Directory.
	 */
	private static function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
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
				self::remove_tree( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dir );
	}
}
