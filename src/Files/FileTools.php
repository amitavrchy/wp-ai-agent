<?php
/**
 * Read-only file tools for wp-content.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Files;

use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List, read, and search. Writes go through the change pipeline, not here.
 */
class FileTools {

	private const SKIP = array( 'node_modules', 'vendor', '.git', 'wp-ai-agent-data' );

	/**
	 * List a directory under wp-content.
	 *
	 * @param string $relative Relative directory. Empty means plugins and themes.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_dir( string $relative ): array {
		$relative = '' === trim( $relative ) ? '' : Paths::readable( rtrim( $relative, '/' ) );
		$root     = '' === $relative ? wp_normalize_path( WP_CONTENT_DIR ) : Paths::absolute( $relative );
		if ( ! is_dir( $root ) ) {
			throw new UserException( __( 'That directory does not exist.', 'wp-ai-agent' ) );
		}

		$items = array();
		$scan  = scandir( $root );
		if ( false === $scan ) {
			return array();
		}
		foreach ( $scan as $name ) {
			if ( '.' === $name || '..' === $name || in_array( $name, self::SKIP, true ) ) {
				continue;
			}
			$path    = $root . '/' . $name;
			$rel     = ltrim( $relative . '/' . $name, '/' );
			$items[] = array(
				'path' => $rel,
				'type' => is_dir( $path ) ? 'dir' : 'file',
				'size' => is_file( $path ) ? (int) filesize( $path ) : 0,
			);
			if ( count( $items ) >= 200 ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Read a text file under wp-content.
	 *
	 * @param string $relative Relative path.
	 */
	public function read( string $relative ): string {
		$relative = Paths::readable( $relative );
		$absolute = Paths::absolute( $relative );
		if ( ! is_file( $absolute ) ) {
			throw new UserException( __( 'That file does not exist.', 'wp-ai-agent' ) );
		}
		$size = filesize( $absolute );
		if ( false !== $size && $size > 200000 ) {
			throw new UserException( __( 'That file is too large to read here. Search inside it instead.', 'wp-ai-agent' ) );
		}
		$contents = file_get_contents( $absolute );
		if ( ! is_string( $contents ) ) {
			throw new UserException( __( 'That file could not be read.', 'wp-ai-agent' ) );
		}
		if ( preg_match( '/[\x00-\x08\x0E-\x1F]/', $contents ) ) {
			throw new UserException( __( 'That file looks binary.', 'wp-ai-agent' ) );
		}
		return $contents;
	}

	/**
	 * Search plugins and themes for a substring.
	 *
	 * @param string $query Needle.
	 * @param string $relative Optional directory.
	 * @return array<int, array<string, mixed>>
	 */
	public function search( string $query, string $relative = '' ): array {
		$query = trim( $query );
		if ( strlen( $query ) < 2 ) {
			throw new UserException( __( 'Enter a longer search.', 'wp-ai-agent' ) );
		}
		$base = '' === $relative ? wp_normalize_path( WP_CONTENT_DIR ) : Paths::absolute( Paths::readable( $relative ) );
		$hits = array();
		$this->walk(
			$base,
			function ( string $file ) use ( $query, &$hits ): bool {
				if ( count( $hits ) >= 40 ) {
					return false;
				}
				$contents = file_get_contents( $file );
				if ( ! is_string( $contents ) || strlen( $contents ) > 400000 ) {
					return true;
				}
				$pos = stripos( $contents, $query );
				if ( false === $pos ) {
					return true;
				}
				$before = substr( $contents, 0, $pos );
				$line   = substr_count( $before, "\n" ) + 1;
				$rel    = ltrim( substr( wp_normalize_path( $file ), strlen( wp_normalize_path( WP_CONTENT_DIR ) ) ), '/' );
				$hits[] = array(
					'path' => $rel,
					'line' => $line,
				);
				return true;
			}
		);
		return $hits;
	}

	/**
	 * Walk files, skipping heavy directories.
	 *
	 * @param string   $dir Absolute directory.
	 * @param callable $visit Return false to stop.
	 */
	private function walk( string $dir, callable $visit ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $name ) {
			if ( '.' === $name || '..' === $name || in_array( $name, self::SKIP, true ) ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) ) {
				$this->walk( $path, $visit );
				continue;
			}
			if ( ! is_file( $path ) ) {
				continue;
			}
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'php', 'js', 'css', 'json', 'txt', 'md', 'html' ), true ) ) {
				continue;
			}
			if ( false === $visit( $path ) ) {
				return;
			}
		}
	}
}
