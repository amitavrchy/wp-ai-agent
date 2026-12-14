<?php
/**
 * PHP syntax check before anything is written.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses php -l when the binary exists, otherwise token_get_all().
 */
class PhpLinter {

	/**
	 * Throw when PHP code does not parse.
	 *
	 * @param string $code PHP source.
	 * @param string $label Path shown in the error.
	 */
	public function check( string $code, string $label ): void {
		if ( '' === trim( $code ) ) {
			throw new UserException(
				sprintf(
					/* translators: %s: file path */
					__( '%s is empty.', 'wp-ai-agent' ),
					$label
				)
			);
		}

		$binary = $this->php_binary();
		if ( null !== $binary ) {
			$this->lint_with_binary( $binary, $code, $label );
			return;
		}

		try {
			token_get_all( $code, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			throw new UserException(
				sprintf(
					/* translators: 1: file path, 2: syntax error */
					__( '%1$s did not pass the PHP syntax check: %2$s', 'wp-ai-agent' ),
					$label,
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * php binary, or null when it cannot be executed.
	 */
	private function php_binary(): ?string {
		if ( ! function_exists( 'exec' ) ) {
			return null;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( in_array( 'exec', $disabled, true ) ) {
			return null;
		}
		$output = array();
		$code   = 1;
		exec( 'php -v', $output, $code );
		if ( 0 !== $code ) {
			return null;
		}
		return 'php';
	}

	/**
	 * Run php -l on a temp file outside the web root.
	 *
	 * @param string $binary Binary name.
	 * @param string $code Source.
	 * @param string $label Display path.
	 */
	private function lint_with_binary( string $binary, string $code, string $label ): void {
		$path = tempnam( sys_get_temp_dir(), 'wpaa' );
		if ( false === $path ) {
			return;
		}
		$php = $path . '.php';
		rename( $path, $php );
		file_put_contents( $php, $code );

		$command = escapeshellarg( $binary ) . ' -l ' . escapeshellarg( $php ) . ' 2>&1';
		$output  = array();
		$code_no = 1;
		exec( $command, $output, $code_no );
		@unlink( $php );

		if ( 0 !== $code_no ) {
			$message = trim( implode( "\n", $output ) );
			throw new UserException(
				sprintf(
					/* translators: 1: file path, 2: php -l output */
					__( '%1$s did not pass the PHP syntax check: %2$s', 'wp-ai-agent' ),
					$label,
					$message
				)
			);
		}
	}
}
