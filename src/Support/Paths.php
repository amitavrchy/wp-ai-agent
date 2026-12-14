<?php
/**
 * Path rules for wp-content.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Support;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates paths so the agent can only touch plugins and themes.
 */
class Paths {

	public const COMPANION_SLUG = 'wp-ai-agent-custom';

	public const SELF_SLUG = 'wp-ai-agent';

	/**
	 * Normalize a wp-content-relative path or throw.
	 *
	 * @param string $path Relative path.
	 */
	public static function relative( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = ltrim( $path, '/' );

		if ( '' === $path || str_contains( $path, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}

		if ( preg_match( '#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $path ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}

		if ( ! preg_match( '#^(plugins|themes)/#', $path ) ) {
			throw new UserException( __( 'Only plugins and themes under wp-content can be changed.', 'wp-ai-agent' ) );
		}

		$root = wp_normalize_path( WP_CONTENT_DIR );
		$full = wp_normalize_path( $root . '/' . $path );
		if ( ! str_starts_with( $full, $root . '/' ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}

		$parent = $full;
		while ( ! file_exists( $parent ) ) {
			$next = dirname( $parent );
			if ( $next === $parent ) {
				break;
			}
			$parent = $next;
		}

		$real = realpath( $parent );
		if ( false === $real || ! str_starts_with( wp_normalize_path( $real ), $root ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}

		return $path;
	}

	/**
	 * Absolute path for a relative path that already passed relative().
	 *
	 * @param string $relative Relative path.
	 */
	public static function absolute( string $relative ): string {
		return wp_normalize_path( WP_CONTENT_DIR . '/' . $relative );
	}

	/**
	 * A readable path anywhere under wp-content except snapshot storage.
	 *
	 * @param string $path Relative path.
	 */
	public static function readable( string $path ): string {
		$path = str_replace( '\\', '/', trim( $path ) );
		$path = ltrim( $path, '/' );
		if ( '' === $path || str_contains( $path, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}
		if ( 'wp-ai-agent-data' === $path || str_starts_with( $path, 'wp-ai-agent-data/' ) ) {
			throw new UserException( __( 'Snapshots are not readable from the agent.', 'wp-ai-agent' ) );
		}

		$root = wp_normalize_path( WP_CONTENT_DIR );
		$full = wp_normalize_path( $root . '/' . $path );
		if ( ! str_starts_with( $full, $root . '/' ) ) {
			throw new UserException( __( 'That path is not allowed.', 'wp-ai-agent' ) );
		}
		return $path;
	}

	/**
	 * Plugin slug for a plugins/ path, or null for themes and loose files.
	 *
	 * @param string $relative Relative path.
	 */
	public static function plugin_slug( string $relative ): ?string {
		if ( ! str_starts_with( $relative, 'plugins/' ) ) {
			return null;
		}

		$rest  = substr( $relative, strlen( 'plugins/' ) );
		$first = strtok( $rest, '/' );
		if ( ! is_string( $first ) || '' === $first ) {
			return null;
		}

		if ( str_ends_with( $first, '.php' ) ) {
			return substr( $first, 0, -4 );
		}

		return $first;
	}

	/**
	 * Theme stylesheet slug for a themes/ path.
	 *
	 * @param string $relative Relative path.
	 */
	public static function theme_slug( string $relative ): ?string {
		if ( ! str_starts_with( $relative, 'themes/' ) ) {
			return null;
		}
		$rest  = substr( $relative, strlen( 'themes/' ) );
		$first = strtok( $rest, '/' );
		return is_string( $first ) && '' !== $first ? $first : null;
	}

	/**
	 * Whether a plugin directory or single-file plugin is already on disk.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function plugin_exists( string $slug ): bool {
		$dir  = WP_CONTENT_DIR . '/plugins/' . $slug;
		$file = WP_CONTENT_DIR . '/plugins/' . $slug . '.php';
		return is_dir( $dir ) || is_file( $file );
	}

	/**
	 * Slugs this agent is allowed to rewrite as full files.
	 *
	 * @return array<int, string>
	 */
	public static function owned_slugs(): array {
		$stored = get_option( 'wpaa_owned_plugins', array() );
		$slugs  = array( self::COMPANION_SLUG );
		if ( is_array( $stored ) ) {
			foreach ( $stored as $slug ) {
				if ( is_string( $slug ) && '' !== $slug ) {
					$slugs[] = $slug;
				}
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Whether the slug is one this agent created.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function is_owned_slug( string $slug ): bool {
		return in_array( $slug, self::owned_slugs(), true );
	}

	/**
	 * Remember a plugin this agent created.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function own_slug( string $slug ): void {
		$slugs   = self::owned_slugs();
		$slugs[] = $slug;
		update_option( 'wpaa_owned_plugins', array_values( array_unique( $slugs ) ), false );
	}

	/**
	 * Plugin basename (dir/file.php) for upgrade matching.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function plugin_basename_for_slug( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( $file === $slug . '.php' || str_starts_with( $file, $slug . '/' ) ) {
				return $file;
			}
		}

		$conventional = $slug . '/' . $slug . '.php';
		if ( is_file( WP_CONTENT_DIR . '/plugins/' . $conventional ) ) {
			return $conventional;
		}

		return $slug . '.php';
	}

	/**
	 * Seconds the mu-plugin keeps invalidating recently written files.
	 *
	 * Longer than any sensible opcache.revalidate_freq, so a web server whose
	 * opcache is separate from the writing process (wp-cli, cron) still drops
	 * stale bytecode for files this plugin wrote, restored, or deleted.
	 */
	public const OPCACHE_PENDING_TTL = 60; // Keep in sync with mu-plugin/wp-ai-agent-guard.php.

	/**
	 * Drop cached bytecode for a file this plugin just wrote, restored, or deleted.
	 *
	 * Without this the loopback health check (and visitors, for up to
	 * opcache.revalidate_freq seconds) run the old code, so a fatal change can pass.
	 *
	 * @param string $file Absolute path.
	 */
	public static function invalidate_file( string $file ): void {
		$file = wp_normalize_path( $file );
		if ( ! function_exists( 'wp_opcache_invalidate' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $file, true );
		} elseif ( function_exists( 'opcache_invalidate' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache.restrict_api can make this warn.
			@opcache_invalidate( $file, true );
		}
		self::queue_invalidation( array( $file ) );

		/**
		 * Fires after WP AI Agent writes, restores, or deletes a file.
		 *
		 * Hosts with their own code caches can flush them here.
		 *
		 * @param string $file Absolute path.
		 */
		do_action( 'wp_ai_agent_file_written', $file );
	}

	/**
	 * Drop cached bytecode for every PHP file under a directory, before it is deleted.
	 *
	 * @param string $dir Absolute directory path.
	 */
	public static function invalidate_directory( string $dir ): void {
		$dir = wp_normalize_path( untrailingslashit( $dir ) );
		if ( ! is_dir( $dir ) ) {
			return;
		}
		if ( ! function_exists( 'wp_opcache_invalidate_directory' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$files    = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $item ) {
			if ( $item instanceof \SplFileInfo && $item->isFile() && 'php' === strtolower( $item->getExtension() ) ) {
				$files[] = wp_normalize_path( $item->getPathname() );
			}
		}
		if ( function_exists( 'wp_opcache_invalidate_directory' ) ) {
			wp_opcache_invalidate_directory( $dir );
		} elseif ( function_exists( 'opcache_invalidate' ) ) {
			foreach ( $files as $file ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@opcache_invalidate( $file, true );
			}
		}
		self::queue_invalidation( $files );
		foreach ( $files as $file ) {
			/** This action is documented in src/Support/Paths.php */
			do_action( 'wp_ai_agent_file_written', $file );
		}
	}

	/**
	 * Remember files the mu-plugin should invalidate in the web server's own opcache.
	 *
	 * @param array<int, string> $files Absolute paths.
	 */
	private static function queue_invalidation( array $files ): void {
		$files = array_filter(
			$files,
			static function ( $file ) {
				return is_string( $file ) && str_ends_with( strtolower( $file ), '.php' );
			}
		);
		if ( ! $files ) {
			return;
		}
		$path    = self::data_dir() . '/opcache-pending.json';
		$now     = time();
		$pending = array();
		if ( is_readable( $path ) ) {
			$decoded = json_decode( (string) file_get_contents( $path ), true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $file => $time ) {
					if ( is_string( $file ) && is_int( $time ) && $now - $time < self::OPCACHE_PENDING_TTL ) {
						$pending[ $file ] = $time;
					}
				}
			}
		}
		foreach ( $files as $file ) {
			$pending[ $file ] = $now;
		}
		$pending = array_slice( $pending, -500, null, true );
		$tmp     = $path . '.' . wp_generate_password( 6, false, false ) . '.tmp';
		if ( false !== file_put_contents( $tmp, (string) wp_json_encode( $pending ) ) ) {
			// Rename is atomic, so the mu-plugin never reads half a file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $tmp, $path ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Protected data directory for snapshots. Not web-executable.
	 */
	public static function data_dir(): string {
		$dir = WP_CONTENT_DIR . '/wp-ai-agent-data';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! is_file( $htaccess ) ) {
			file_put_contents(
				$htaccess,
				"<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n"
			);
		}

		$index = $dir . '/index.php';
		if ( ! is_file( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}
}
