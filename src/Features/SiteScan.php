<?php
/**
 * Speed and security findings. Fixes are staged, never applied here.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only checks an administrator can turn into an approved change.
 */
class SiteScan {

	/**
	 * Run the checks.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function run(): array {
		$findings = array();

		$autoload = $this->autoload_bytes();
		if ( $autoload > 800000 ) {
			$findings[] = $this->item(
				'autoload',
				'warning',
				__( 'Autoloaded options are large', 'wp-ai-agent' ),
				sprintf(
					/* translators: %s: size */
					__( 'Options loaded on every request add up to about %s. Review autoloaded options before deleting any.', 'wp-ai-agent' ),
					size_format( $autoload )
				),
				''
			);
		}

		if ( ! wp_using_ext_object_cache() ) {
			$findings[] = $this->item(
				'object-cache',
				'info',
				__( 'No persistent object cache', 'wp-ai-agent' ),
				__( 'A Redis or Memcached drop-in is not active. That is a hosting choice, not a file this agent should invent.', 'wp-ai-agent' ),
				''
			);
		}

		if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ! DISALLOW_FILE_EDIT ) {
			$findings[] = $this->item(
				'file-editor',
				'warning',
				__( 'The plugin and theme file editors are enabled', 'wp-ai-agent' ),
				__( 'Add DISALLOW_FILE_EDIT to wp-config.php. That file is outside the safe write path, so this is a manual step.', 'wp-ai-agent' ),
				''
			);
		}

		if ( is_file( ABSPATH . 'readme.html' ) ) {
			$findings[] = $this->item(
				'readme',
				'info',
				__( 'readme.html is still in the WordPress root', 'wp-ai-agent' ),
				__( 'It advertises the WordPress version. Delete it from the server root. The agent does not write outside wp-content.', 'wp-ai-agent' ),
				''
			);
		}

		$findings[] = $this->item(
			'xmlrpc',
			'warning',
			__( 'XML-RPC can be turned off from the companion plugin', 'wp-ai-agent' ),
			__( 'A filter on xmlrpc_enabled closes it without editing WordPress core. Approving the staged change is still required.', 'wp-ai-agent' ),
			'xmlrpc'
		);

		if ( defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY ) {
			$findings[] = $this->item(
				'debug-display',
				'warning',
				__( 'Errors are displayed to visitors', 'wp-ai-agent' ),
				__( 'WP_DEBUG_DISPLAY is on. Turn it off in wp-config.php on a public site.', 'wp-ai-agent' ),
				''
			);
		}

		$updates = 0;
		if ( function_exists( 'get_plugin_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
			$updates = count( get_plugin_updates() );
		}
		if ( $updates > 0 ) {
			$findings[] = $this->item(
				'updates',
				'warning',
				__( 'Plugins have updates', 'wp-ai-agent' ),
				sprintf(
					/* translators: %d: number of plugins */
					__( '%d plugins have updates waiting in WordPress. Update them from Plugins, then let stored patches re-apply.', 'wp-ai-agent' ),
					$updates
				),
				''
			);
		}

		$heavy = $this->heavy_images();
		if ( $heavy ) {
			$findings[] = $this->item(
				'images',
				'info',
				__( 'Some uploaded images are large', 'wp-ai-agent' ),
				implode( ', ', $heavy ),
				''
			);
		}

		return $findings;
	}

	/**
	 * Companion plugin source that disables XML-RPC. Staged, not written, by the caller.
	 */
	public function xmlrpc_plugin(): string {
		return <<<'PHP'
<?php
/**
 * Plugin Name: WP AI Agent Custom
 * Description: Site-specific customizations created by WP AI Agent.
 * Version: 0.1.0
 * Author: WP AI Agent
 * License: GPL-2.0-or-later
 * Text Domain: wp-ai-agent-custom
 *
 * @package WP_AI_Agent_Custom
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'xmlrpc_enabled', '__return_false' );
PHP;
	}

	/**
	 * @param string $id Id.
	 * @param string $severity info|warning.
	 * @param string $title Title.
	 * @param string $detail Detail.
	 * @param string $fix Fix key, or empty when the fix is manual.
	 * @return array<string, string>
	 */
	private function item( string $id, string $severity, string $title, string $detail, string $fix ): array {
		return array(
			'id'       => $id,
			'severity' => $severity,
			'title'    => $title,
			'detail'   => $detail,
			'fix'      => $fix,
		);
	}

	/**
	 * Bytes of autoloaded options.
	 */
	private function autoload_bytes(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sum = $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload = 'yes'" );
		return (int) $sum;
	}

	/**
	 * A few large images under uploads.
	 *
	 * @return array<int, string>
	 */
	private function heavy_images(): array {
		$uploads = wp_upload_dir();
		$base    = (string) ( $uploads['basedir'] ?? '' );
		if ( '' === $base || ! is_dir( $base ) ) {
			return array();
		}
		$found = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp', 'gif' ), true ) ) {
				continue;
			}
			if ( $file->getSize() > 1500000 ) {
				$found[] = $file->getFilename() . ' (' . size_format( (int) $file->getSize() ) . ')';
			}
			if ( count( $found ) >= 5 ) {
				break;
			}
		}
		return $found;
	}
}
