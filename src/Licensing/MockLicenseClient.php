<?php
/**
 * Local license backend for development.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used when WP_AI_AGENT_LICENSE_MOCK is true. No network calls.
 *
 * Keys:
 * - WPAA-MOCK-PERSONAL-..., WPAA-MOCK-PRO-..., WPAA-MOCK-AGENCY-...: active for one year.
 * - WPAA-MOCK-EXPIRED-...: expired.
 * - WPAA-MOCK-OFFLINE-...: activates, then every validate fails like an unreachable server.
 * - anything else: invalid.
 */
final class MockLicenseClient implements LicenseClientInterface {

	/**
	 * {@inheritDoc}
	 */
	public function activate( string $key, array $site ): LicenseResult {
		unset( $site );
		return $this->lookup( $key, false );
	}

	/**
	 * {@inheritDoc}
	 */
	public function deactivate( string $key, array $site ): LicenseResult {
		unset( $key, $site );
		return new LicenseResult( 'deactivated' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( string $key, array $site ): LicenseResult {
		unset( $site );
		return $this->lookup( $key, true );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_trial( array $site, int $local_start ): ?int {
		unset( $site );
		return $local_start;
	}

	/**
	 * Result for a mock key.
	 *
	 * @param string $key Key.
	 * @param bool   $validating Whether this is a re-check.
	 */
	private function lookup( string $key, bool $validating ): LicenseResult {
		$key = strtoupper( $key );
		if ( str_starts_with( $key, 'WPAA-MOCK-OFFLINE' ) ) {
			return $validating ? LicenseResult::network( 'Mock: license server unreachable.' ) : new LicenseResult( 'active', 'pro', Clock::now() + YEAR_IN_SECONDS, 'Mock license activated.' );
		}
		if ( str_starts_with( $key, 'WPAA-MOCK-EXPIRED' ) ) {
			return new LicenseResult( 'expired', 'pro', Clock::now() - DAY_IN_SECONDS, __( 'This license has expired. Renew it to keep using premium features.', 'wp-ai-agent' ) );
		}
		if ( preg_match( '/^WPAA-MOCK-(PERSONAL|PRO|AGENCY)/', $key, $m ) ) {
			return new LicenseResult( 'active', strtolower( $m[1] ), Clock::now() + YEAR_IN_SECONDS, 'Mock license activated.' );
		}
		return new LicenseResult( 'invalid', '', 0, __( 'That license key is not valid.', 'wp-ai-agent' ) );
	}
}
