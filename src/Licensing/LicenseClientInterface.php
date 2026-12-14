<?php
/**
 * License backend contract.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implement this to switch to Freemius, Lemon Squeezy, or another server.
 * Register the implementation with the wp_ai_agent_license_client filter.
 */
interface LicenseClientInterface {

	/**
	 * Activate a key for this site.
	 *
	 * @param string                $key License key.
	 * @param array<string, string> $site Config::site().
	 */
	public function activate( string $key, array $site ): LicenseResult;

	/**
	 * Release this site's activation.
	 *
	 * @param string                $key License key.
	 * @param array<string, string> $site Config::site().
	 */
	public function deactivate( string $key, array $site ): LicenseResult;

	/**
	 * Check a key that is already activated.
	 *
	 * @param string                $key License key.
	 * @param array<string, string> $site Config::site().
	 */
	public function validate( string $key, array $site ): LicenseResult;

	/**
	 * Register the trial and return the server's trial start, or null when unknown.
	 *
	 * @param array<string, string> $site Config::site().
	 * @param int                   $local_start Local trial start.
	 */
	public function register_trial( array $site, int $local_start ): ?int;
}
