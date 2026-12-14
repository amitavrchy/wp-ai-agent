<?php
/**
 * Debug log, captured errors, and plain-language explanations.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Debug;

use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Settings\Settings;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\Support\Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI Debug mode: read errors, say which ones came from generated code, explain them.
 */
class DebugCenter {

	/**
	 * Hooks for capture.
	 */
	public function hooks(): void {
		add_action( 'shutdown', array( $this, 'capture_php' ), 0 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_capture' ) );
	}

	/**
	 * Record a PHP fatal from this request, when debug mode is on.
	 */
	public function capture_php(): void {
		if ( ! Settings::debug_mode() ) {
			return;
		}
		$error = error_get_last();
		$fatal = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
		if ( ! is_array( $error ) || ! in_array( $error['type'], $fatal, true ) ) {
			return;
		}
		// Premium only. Checked last so ordinary requests skip the license lookup.
		if ( ! \CodeSaucer\WpAiAgent\Licensing\Access::premium() ) {
			return;
		}
		$this->store(
			'php',
			(string) ( $error['message'] ?? '' ),
			(string) ( $error['file'] ?? '' ),
			(int) ( $error['line'] ?? 0 ),
			array()
		);
	}

	/**
	 * Store a browser error posted by the admin capture script.
	 *
	 * @param string               $message Message.
	 * @param string               $file Source URL.
	 * @param int                  $line Line.
	 * @param array<string, mixed> $context Stack or extra fields.
	 */
	public function capture_js( string $message, string $file, int $line, array $context ): void {
		$this->store( 'js', $message, $file, $line, $context );
	}

	/**
	 * Tail of debug.log plus stored errors.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(): array {
		$this->ingest_debug_log();
		return array(
			'debug_mode' => Settings::debug_mode(),
			'log_tail'   => $this->log_tail(),
			'errors'     => $this->errors(),
		);
	}

	/**
	 * Plain-language explanation. Does not call a model, so it works in the stub demo.
	 *
	 * @param int $id Error id.
	 * @return array<string, mixed>
	 */
	public function explain( int $id ): array {
		$table = Database::table( 'errors' );
		$row   = Query::row( "SELECT * FROM {$table} WHERE id = %d", $id );
		if ( ! $row ) {
			return array(
				'explanation' => __( 'That error is no longer in the log.', 'wp-ai-agent' ),
			);
		}

		$message = (string) $row['message'];
		$origin  = ! empty( $row['agent_origin'] );
		$text    = $this->plain_language( $message );
		if ( $origin ) {
			$text = __( 'This came from code WP AI Agent generated.', 'wp-ai-agent' ) . ' ' . $text;
			if ( ! empty( $row['change_set_id'] ) ) {
				$text .= ' ' . sprintf(
					/* translators: %d: change set id */
					__( 'It is tied to change set #%d.', 'wp-ai-agent' ),
					(int) $row['change_set_id']
				);
			}
		} else {
			$text = __( 'This did not come from code WP AI Agent generated.', 'wp-ai-agent' ) . ' ' . $text;
		}

		return array(
			'id'            => $id,
			'agent_origin'  => $origin,
			'change_set_id' => (int) $row['change_set_id'],
			'explanation'   => $text,
			'message'       => $message,
		);
	}

	/**
	 * Small capture script on every admin screen when debug mode is on.
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue_capture( string $hook ): void {
		unset( $hook );
		if ( ! Settings::debug_mode() || ! current_user_can( 'manage_options' ) || ! \CodeSaucer\WpAiAgent\Licensing\Access::premium() ) {
			return;
		}
		wp_enqueue_script(
			'wp-ai-agent-capture',
			WP_AI_AGENT_URL . 'assets/capture.js',
			array(),
			WP_AI_AGENT_VERSION,
			true
		);
		wp_add_inline_script(
			'wp-ai-agent-capture',
			'window.wpAiAgentCapture = ' . wp_json_encode(
				array(
					'url'   => rest_url( 'wp-ai-agent/v1/debug/client-error' ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Parse new PHP fatals out of debug.log.
	 */
	private function ingest_debug_log(): void {
		$log = WP_CONTENT_DIR . '/debug.log';
		if ( ! is_readable( $log ) ) {
			return;
		}
		$offset = (int) get_option( 'wpaa_debug_offset', 0 );
		$size   = (int) filesize( $log );
		if ( $size < $offset ) {
			$offset = 0;
		}
		$handle = fopen( $log, 'rb' );
		if ( false === $handle ) {
			return;
		}
		fseek( $handle, $offset );
		$chunk  = (string) fread( $handle, 200000 );
		$offset = (int) ftell( $handle );
		fclose( $handle );
		update_option( 'wpaa_debug_offset', $offset, false );

		if ( preg_match_all( '/PHP (?:Fatal|Parse) error:\s+(.*?)\s+in\s+(\S+)\s+on line\s+(\d+)/', $chunk, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$this->store( 'php', $match[1], $match[2], (int) $match[3], array( 'from' => 'debug.log' ) );
			}
		}
	}

	/**
	 * Last lines of debug.log for the screen.
	 */
	private function log_tail(): string {
		$log = WP_CONTENT_DIR . '/debug.log';
		if ( ! is_readable( $log ) ) {
			return '';
		}
		$size   = (int) filesize( $log );
		$read   = min( 12000, $size );
		$handle = fopen( $log, 'rb' );
		if ( false === $handle ) {
			return '';
		}
		if ( $size > $read ) {
			fseek( $handle, -$read, SEEK_END );
		}
		$text = (string) fread( $handle, $read );
		fclose( $handle );
		return $text;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function errors(): array {
		$table = Database::table( 'errors' );
		$rows  = Query::all( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", 40 );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'            => (int) $row['id'],
				'source'        => (string) $row['source'],
				'message'       => (string) $row['message'],
				'file'          => (string) $row['file'],
				'line'          => (int) $row['line'],
				'agent_origin'  => (bool) $row['agent_origin'],
				'change_set_id' => (int) $row['change_set_id'],
				'created_at'    => get_date_from_gmt( (string) $row['created_at'] ),
			);
		}
		return $out;
	}

	/**
	 * @param string               $source php or js.
	 * @param string               $message Message.
	 * @param string               $file File.
	 * @param int                  $line Line.
	 * @param array<string, mixed> $context Context.
	 */
	private function store( string $source, string $message, string $file, int $line, array $context ): void {
		$message = wp_strip_all_tags( $message );
		if ( '' === $message ) {
			return;
		}
		$origin = $this->attribute( $file );
		Query::insert(
			'errors',
			array(
				'source'        => $source,
				'message'       => $message,
				'file'          => $file,
				'line'          => max( 0, $line ),
				'context'       => (string) wp_json_encode( $context ),
				'agent_origin'  => null !== $origin ? 1 : 0,
				'change_set_id' => $origin ?? 0,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s' )
		);
	}

	/**
	 * Change set id when the file belongs to code this agent wrote.
	 *
	 * @param string $file Absolute or URL path.
	 */
	private function attribute( string $file ): ?int {
		$normalized = wp_normalize_path( $file );
		$owned      = Paths::owned_slugs();
		$matched    = false;
		foreach ( $owned as $slug ) {
			if ( str_contains( $normalized, '/plugins/' . $slug . '/' ) || str_contains( $normalized, '/plugins/' . $slug . '.php' ) ) {
				$matched = true;
				break;
			}
		}
		if ( ! $matched ) {
			return null;
		}

		$table = Database::table( 'change_sets' );
		$rows  = Query::all(
			"SELECT id, operations FROM {$table} ORDER BY id DESC LIMIT %d",
			20
		);
		unset( $row );
		foreach ( $rows as $set ) {
			$ops = json_decode( (string) $set['operations'], true );
			if ( ! is_array( $ops ) ) {
				continue;
			}
			foreach ( $ops as $op ) {
				if ( ! is_array( $op ) || empty( $op['path'] ) ) {
					continue;
				}
				if ( str_contains( $normalized, (string) $op['path'] ) ) {
					return (int) $set['id'];
				}
			}
		}
		return 0;
	}

	/**
	 * Map a message to a sentence an administrator can use.
	 *
	 * @param string $message Error message.
	 */
	private function plain_language( string $message ): string {
		if ( preg_match( '/undefined function\s+([A-Za-z0-9_\\\\]+)/i', $message, $m ) ) {
			return sprintf(
				/* translators: %s: function name */
				__( 'PHP tried to call %s(), but that function does not exist. It is usually a typo, a missing plugin, or code that ran too early.', 'wp-ai-agent' ),
				$m[1]
			);
		}
		if ( preg_match( '/Class ["\']?([A-Za-z0-9_\\\\]+)["\']? not found/i', $message, $m ) ) {
			return sprintf(
				/* translators: %s: class name */
				__( 'PHP tried to use the class %s, and it is not loaded. A plugin that provides it may be inactive.', 'wp-ai-agent' ),
				$m[1]
			);
		}
		if ( str_contains( strtolower( $message ), 'parse error' ) || str_contains( strtolower( $message ), 'syntax error' ) ) {
			return __( 'The PHP file has a syntax error, so WordPress stopped before running it. The safety check should block this before it is applied; if it is already on disk, restore the previous change.', 'wp-ai-agent' );
		}
		if ( str_contains( strtolower( $message ), 'cannot redeclare' ) ) {
			return __( 'Two pieces of code defined the same function or class. One of them needs to be removed or renamed.', 'wp-ai-agent' );
		}
		if ( str_contains( strtolower( $message ), 'allowed memory size' ) ) {
			return __( 'The page used more memory than PHP allows. A loop or a very large query is the usual cause.', 'wp-ai-agent' );
		}
		return __( 'WordPress stopped on this error. The file and line above are where it happened.', 'wp-ai-agent' );
	}
}
