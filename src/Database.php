<?php
/**
 * Custom tables.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema and table names for the plugin.
 */
class Database {

	public const VERSION = '2';

	/**
	 * Whitelisted logical table names.
	 *
	 * @return array<int, string>
	 */
	public static function names(): array {
		return array(
			'change_sets',
			'audit',
			'usage',
			'messages',
			'patches',
			'errors',
		);
	}

	/**
	 * Full table name for a logical table.
	 *
	 * @param string $name Logical name from names().
	 */
	public static function table( string $name ): string {
		global $wpdb;

		if ( ! in_array( $name, self::names(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown table.' );
		}

		return $wpdb->prefix . 'wpaa_' . $name;
	}

	/**
	 * Create or update tables.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$sets    = self::table( 'change_sets' );
		$audit   = self::table( 'audit' );
		$usage   = self::table( 'usage' );
		$msgs    = self::table( 'messages' );
		$patches = self::table( 'patches' );
		$errors  = self::table( 'errors' );

		$sql = "CREATE TABLE {$sets} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			title varchar(191) NOT NULL DEFAULT '',
			summary text NOT NULL,
			status varchar(20) NOT NULL DEFAULT '',
			rung varchar(40) NOT NULL DEFAULT '',
			operations longtext NOT NULL,
			diff longtext NOT NULL,
			snapshot_path varchar(255) NOT NULL DEFAULT '',
			health longtext NOT NULL,
			error_message text NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			applied_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			rolled_back_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset};
		CREATE TABLE {$audit} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(80) NOT NULL DEFAULT '',
			object_id varchar(64) NOT NULL DEFAULT '',
			message text NOT NULL,
			context longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$charset};
		CREATE TABLE {$usage} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			provider varchar(40) NOT NULL DEFAULT '',
			model varchar(120) NOT NULL DEFAULT '',
			prompt_tokens int(10) unsigned NOT NULL DEFAULT 0,
			completion_tokens int(10) unsigned NOT NULL DEFAULT 0,
			estimated_cost decimal(12,6) NOT NULL DEFAULT 0,
			cost_source varchar(20) NOT NULL DEFAULT 'estimate',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$charset};
		CREATE TABLE {$msgs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			role varchar(20) NOT NULL DEFAULT '',
			content longtext NOT NULL,
			change_set_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY session_user (session_id, user_id)
		) {$charset};
		CREATE TABLE {$patches} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			change_set_id bigint(20) unsigned NOT NULL DEFAULT 0,
			target_type varchar(20) NOT NULL DEFAULT '',
			target varchar(191) NOT NULL DEFAULT '',
			relative_path varchar(255) NOT NULL DEFAULT '',
			diff longtext NOT NULL,
			status varchar(20) NOT NULL DEFAULT '',
			last_error text NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			reapplied_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY target (target),
			KEY change_set_id (change_set_id)
		) {$charset};
		CREATE TABLE {$errors} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(20) NOT NULL DEFAULT '',
			message text NOT NULL,
			file varchar(255) NOT NULL DEFAULT '',
			line int(10) unsigned NOT NULL DEFAULT 0,
			context longtext NOT NULL,
			agent_origin tinyint(1) NOT NULL DEFAULT 0,
			change_set_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql );
		update_option( 'wpaa_db_version', self::VERSION, false );
	}

	/**
	 * Install when the stored schema version is behind.
	 */
	public static function maybe_upgrade(): void {
		$version = get_option( 'wpaa_db_version' );
		if ( self::VERSION !== (string) $version ) {
			self::install();
		}
	}
}
