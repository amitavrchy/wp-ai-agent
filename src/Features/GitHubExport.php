<?php
/**
 * Push generated files to a GitHub branch.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\Log\AuditLog;
use CodeSaucer\WpAiAgent\Settings\Settings;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses the GitHub contents API with a token the administrator stored.
 */
class GitHubExport {

	/**
	 * Files that would be exported.
	 *
	 * @return array<int, array{path: string, abs: string}>
	 */
	public function collect(): array {
		$files = array();
		$dir   = WP_CONTENT_DIR . '/plugins/' . Paths::COMPANION_SLUG;
		if ( is_dir( $dir ) ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && $file->getSize() < 400000 ) {
					$rel = 'companion/' . ltrim( substr( $file->getPathname(), strlen( $dir ) ), '/' );
					$files[] = array(
						'path' => str_replace( '\\', '/', $rel ),
						'abs'  => $file->getPathname(),
					);
				}
			}
		}
		return $files;
	}

	/**
	 * Create a branch and commit the collected files.
	 *
	 * @return array<string, mixed>
	 */
	public function push(): array {
		\CodeSaucer\WpAiAgent\Licensing\Access::assert_premium();
		$token = Settings::api_key( 'github' );
		$repo  = Settings::github_repo();
		if ( '' === $token || '' === $repo || ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			throw new UserException( __( 'Save a GitHub token and a repository as owner/name first.', 'wp-ai-agent' ) );
		}
		$files = $this->collect();
		if ( ! $files ) {
			throw new UserException( __( 'There is no companion plugin to export yet.', 'wp-ai-agent' ) );
		}

		$ref = $this->request( 'GET', 'https://api.github.com/repos/' . $repo, $token );
		if ( 200 !== $ref['code'] || ! is_array( $ref['json'] ) ) {
			throw new UserException( __( 'GitHub did not accept that repository.', 'wp-ai-agent' ) );
		}
		$branch = (string) ( $ref['json']['default_branch'] ?? 'main' );
		$head   = $this->request( 'GET', 'https://api.github.com/repos/' . $repo . '/git/ref/heads/' . rawurlencode( $branch ), $token );
		$sha    = is_array( $head['json'] ) ? (string) ( $head['json']['object']['sha'] ?? '' ) : '';
		if ( '' === $sha ) {
			throw new UserException( __( 'GitHub did not return the default branch.', 'wp-ai-agent' ) );
		}

		$new_branch = 'wp-ai-agent-' . gmdate( 'Ymd-His' );
		$created    = $this->request(
			'POST',
			'https://api.github.com/repos/' . $repo . '/git/refs',
			$token,
			array(
				'ref' => 'refs/heads/' . $new_branch,
				'sha' => $sha,
			)
		);
		if ( $created['code'] < 200 || $created['code'] >= 300 ) {
			throw new UserException( __( 'GitHub did not create the branch.', 'wp-ai-agent' ) );
		}

		foreach ( $files as $file ) {
			$body = (string) file_get_contents( $file['abs'] );
			$put  = $this->request(
				'PUT',
				'https://api.github.com/repos/' . $repo . '/contents/' . $file['path'],
				$token,
				array(
					'message' => 'Export from WP AI Agent',
					'content' => base64_encode( $body ),
					'branch'  => $new_branch,
				)
			);
			if ( $put['code'] < 200 || $put['code'] >= 300 ) {
				throw new UserException(
					sprintf(
						/* translators: %s: file path */
						__( 'GitHub rejected %s.', 'wp-ai-agent' ),
						$file['path']
					)
				);
			}
		}

		AuditLog::record(
			get_current_user_id(),
			'github.export',
			sprintf(
				/* translators: 1: repo, 2: branch */
				__( 'Exported generated files to %1$s on branch %2$s.', 'wp-ai-agent' ),
				$repo,
				$new_branch
			)
		);

		return array(
			'repo'   => $repo,
			'branch' => $new_branch,
			'files'  => count( $files ),
		);
	}

	/**
	 * GitHub API call. The token is a header, never logged.
	 *
	 * @param string               $method Method.
	 * @param string               $url URL.
	 * @param string               $token Token.
	 * @param array<string, mixed> $body Body.
	 * @return array{code: int, json: array<string, mixed>|null}
	 */
	private function request( string $method, string $url, string $token, array $body = array() ): array {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/vnd.github+json',
				'User-Agent'    => 'wp-ai-agent',
			),
		);
		if ( $body ) {
			$args['body'] = wp_json_encode( $body );
			$args['headers']['Content-Type'] = 'application/json';
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new UserException( $response->get_error_message() );
		}
		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'json' => is_array( $json ) ? $json : null,
		);
	}
}
