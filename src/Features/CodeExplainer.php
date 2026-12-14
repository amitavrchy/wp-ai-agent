<?php
/**
 * Plain-language summary of a plugin, theme, or file.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads local code and lists hooks, routes, options, and tables. No remote calls.
 */
class CodeExplainer {

	/**
	 * Explain an installed plugin or a file under wp-content.
	 *
	 * @param string $target Plugin basename or a wp-content relative path.
	 * @return array<string, mixed>
	 */
	public function explain( string $target ): array {
		$target = trim( $target );
		if ( '' === $target ) {
			throw new UserException( __( 'Choose a plugin or file to explain.', 'wp-ai-agent' ) );
		}

		$files = $this->files_for( $target );
		$hooks = array();
		$routes = array();
		$options = array();
		$tables = array();
		$summary_bits = array();

		foreach ( $files as $path ) {
			$contents = (string) file_get_contents( $path );
			$this->collect( $contents, $hooks, $routes, $options, $tables );
		}

		$name = $target;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		if ( isset( $plugins[ $target ]['Name'] ) ) {
			$name = (string) $plugins[ $target ]['Name'];
			$summary_bits[] = (string) ( $plugins[ $target ]['Description'] ?? '' );
		}

		$summary = trim( implode( ' ', $summary_bits ) );
		if ( '' === $summary ) {
			$summary = sprintf(
				/* translators: %s: target name */
				__( '%s is local code. The lists below are what a scan of its PHP found.', 'wp-ai-agent' ),
				$name
			);
		}

		return array(
			'name'    => $name,
			'target'  => $target,
			'summary' => $summary,
			'files'   => count( $files ),
			'hooks'   => array_values( array_unique( $hooks ) ),
			'routes'  => array_values( array_unique( $routes ) ),
			'options' => array_values( array_unique( $options ) ),
			'tables'  => array_values( array_unique( $tables ) ),
		);
	}

	/**
	 * PHP files to scan.
	 *
	 * @param string $target Target.
	 * @return array<int, string>
	 */
	private function files_for( string $target ): array {
		if ( str_contains( $target, '/' ) && ( str_starts_with( $target, 'plugins/' ) || str_starts_with( $target, 'themes/' ) ) ) {
			$relative = Paths::readable( $target );
			$absolute = Paths::absolute( $relative );
			if ( ! is_file( $absolute ) ) {
				throw new UserException( __( 'That file does not exist.', 'wp-ai-agent' ) );
			}
			return array( $absolute );
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file = $target;
		if ( ! isset( get_plugins()[ $file ] ) ) {
			throw new UserException( __( 'That plugin is not installed.', 'wp-ai-agent' ) );
		}
		$dir = WP_PLUGIN_DIR . '/' . ( str_contains( $file, '/' ) ? dirname( $file ) : '' );
		if ( ! is_dir( $dir ) ) {
			return array( WP_PLUGIN_DIR . '/' . $file );
		}
		$found = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $item ) {
			if ( $item->isFile() && 'php' === strtolower( $item->getExtension() ) ) {
				$found[] = $item->getPathname();
			}
			if ( count( $found ) >= 40 ) {
				break;
			}
		}
		return $found;
	}

	/**
	 * Pull interesting symbols out of one file.
	 *
	 * @param string        $contents Source.
	 * @param array<int, string> $hooks Hooks.
	 * @param array<int, string> $routes Routes.
	 * @param array<int, string> $options Options.
	 * @param array<int, string> $tables Tables.
	 */
	private function collect( string $contents, array &$hooks, array &$routes, array &$options, array &$tables ): void {
		if ( preg_match_all( '/add_(?:action|filter)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $contents, $m ) ) {
			foreach ( $m[1] as $hook ) {
				$hooks[] = $hook;
			}
		}
		if ( preg_match_all( '/register_rest_route\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $contents, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $route ) {
				$routes[] = $route[1] . $route[2];
			}
		}
		if ( preg_match_all( '/(?:get|update|add|delete)_option\s*\(\s*[\'"]([^\'"]+)[\'"]/', $contents, $m ) ) {
			foreach ( $m[1] as $option ) {
				$options[] = $option;
			}
		}
		if ( preg_match_all( '/\$wpdb->prefix\s*\.\s*[\'"]([^\'"]+)[\'"]/', $contents, $m ) ) {
			foreach ( $m[1] as $table ) {
				$tables[] = $table;
			}
		}
		unset( $contents );
	}
}
