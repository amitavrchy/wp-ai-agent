<?php
/**
 * Stored license and its effective state.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

use CodeSaucer\WpAiAgent\Encryption\KeyVault;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activate, deactivate, and re-check the license key.
 */
class LicenseManager {

	public const OPTION     = 'wpaa_license';
	public const CRON_HOOK  = 'wpaa_daily_license_check';
	private const FRESH_FOR = 2 * DAY_IN_SECONDS;

	/**
	 * License backend: filter > mock > HTTP server > none.
	 */
	public static function client(): ?LicenseClientInterface {
		/**
		 * Supplies a custom license backend (Freemius, Lemon Squeezy, ...).
		 *
		 * @param LicenseClientInterface|null $client Client, or null for the default.
		 */
		$client = apply_filters( 'wp_ai_agent_license_client', null );
		if ( $client instanceof LicenseClientInterface ) {
			return $client;
		}
		if ( Config::mock_mode() ) {
			return new MockLicenseClient();
		}
		$server = Config::license_server();
		if ( '' !== $server ) {
			return new HttpLicenseClient( $server );
		}
		return null;
	}

	/**
	 * Keep A-Z a-z 0-9 - _ only, at most 100 characters.
	 *
	 * @param string $key Raw input.
	 */
	public static function sanitize_key( string $key ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $key ), 0, 100 );
	}

	/**
	 * Activate a key for this site.
	 *
	 * @param string $key License key.
	 * @return array<string, mixed> state().
	 * @throws UserException When the key cannot be activated.
	 */
	public function activate( string $key ): array {
		$key = self::sanitize_key( $key );
		if ( '' === $key ) {
			throw new UserException( __( 'Enter a license key.', 'wp-ai-agent' ) );
		}
		$client = self::client();
		if ( null === $client ) {
			throw new UserException( __( 'No license server is configured, so the key cannot be activated yet.', 'wp-ai-agent' ) );
		}
		try {
			$result = $client->activate( $key, Config::site() );
		} catch ( \Throwable $e ) {
			$result = LicenseResult::network( $e->getMessage() );
		}
		if ( $result->network_error ) {
			throw new UserException(
				sprintf(
					/* translators: %s: error detail */
					__( 'The license server could not be reached. Try again in a few minutes. (%s)', 'wp-ai-agent' ),
					$result->message
				)
			);
		}

		$now = Clock::now();
		if ( $result->is_active() || in_array( $result->status, array( 'expired', 'disabled', 'site_limit' ), true ) ) {
			// A real key: keep it so the screen can show why it is not usable and the cron can re-check it.
			$this->save(
				array(
					'key'             => ( new KeyVault() )->encrypt( $key ),
					'last4'           => substr( $key, -4 ),
					'status'          => $result->status,
					'plan'            => $result->plan,
					'expires_at'      => $result->expires_at,
					'checked_at'      => $now,
					'last_success_at' => $result->is_active() ? $now : 0,
					'message'         => $result->message,
				)
			);
		}

		if ( ! $result->is_active() ) {
			throw new UserException( '' !== $result->message ? $result->message : self::status_message( $result->status ) );
		}
		return $this->state();
	}

	/**
	 * Release this site's activation and forget the key.
	 *
	 * @return array<string, mixed> state().
	 */
	public function deactivate(): array {
		$key    = $this->key();
		$client = self::client();
		if ( '' !== $key && null !== $client ) {
			try {
				$client->deactivate( $key, Config::site() );
			} catch ( \Throwable $e ) {
				// The local key is removed either way; the server frees the seat on its next validate.
				unset( $e );
			}
		}
		delete_option( self::OPTION );
		return $this->state();
	}

	/**
	 * Ask the server again. Network errors keep the previous status.
	 *
	 * @return array<string, mixed> state().
	 */
	public function recheck(): array {
		$data = $this->stored();
		$key  = $this->key();
		if ( '' === $key ) {
			return $this->state();
		}
		$client = self::client();
		$now    = Clock::now();
		if ( null === $client ) {
			$data['checked_at'] = $now;
			$data['message']    = __( 'No license server is configured.', 'wp-ai-agent' );
			$this->save( $data );
			return $this->state();
		}
		try {
			$result = $client->validate( $key, Config::site() );
		} catch ( \Throwable $e ) {
			$result = LicenseResult::network( $e->getMessage() );
		}
		$data['checked_at'] = $now;
		$data['message']    = $result->message;
		if ( ! $result->network_error ) {
			$data['status']     = $result->status;
			$data['plan']       = '' !== $result->plan ? $result->plan : (string) ( $data['plan'] ?? '' );
			$data['expires_at'] = $result->expires_at;
			if ( $result->is_active() ) {
				$data['last_success_at'] = $now;
			}
		}
		$this->save( $data );
		return $this->state();
	}

	/**
	 * Daily cron: re-check the license and retry the trial registration.
	 */
	public static function cron(): void {
		( new self() )->recheck();
		( new Trial() )->sync_server();
	}

	/**
	 * Schedule the daily check when it is missing.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the daily check.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Effective status: none, active, grace, unverified, expired, invalid, disabled, site_limit, deactivated, error.
	 */
	public function status(): string {
		$data = $this->stored();
		if ( '' === (string) ( $data['key'] ?? '' ) ) {
			return 'none';
		}
		$status = (string) ( $data['status'] ?? 'error' );
		if ( 'active' !== $status ) {
			return '' === $status ? 'error' : $status;
		}
		$now     = Clock::now();
		$expires = (int) ( $data['expires_at'] ?? 0 );
		if ( $expires > 0 && $expires <= $now ) {
			return 'expired';
		}
		$age = $now - (int) ( $data['last_success_at'] ?? 0 );
		if ( $age <= self::FRESH_FOR ) {
			return 'active';
		}
		if ( $age <= self::FRESH_FOR + Config::grace_days() * DAY_IN_SECONDS ) {
			return 'grace';
		}
		return 'unverified';
	}

	/**
	 * License grants premium (active or in the grace period).
	 */
	public function is_valid(): bool {
		return in_array( $this->status(), array( 'active', 'grace' ), true );
	}

	/**
	 * State for the UI. Never includes the key itself.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$data   = $this->stored();
		$status = $this->status();
		$last4  = (string) ( $data['last4'] ?? '' );
		return array(
			'status'          => $status,
			'valid'           => in_array( $status, array( 'active', 'grace' ), true ),
			'has_key'         => 'none' !== $status,
			'key_masked'      => '' !== $last4 ? str_repeat( '•', 12 ) . $last4 : '',
			'plan'            => (string) ( $data['plan'] ?? '' ),
			'expires_at'      => (int) ( $data['expires_at'] ?? 0 ),
			'checked_at'      => (int) ( $data['checked_at'] ?? 0 ),
			'last_success_at' => (int) ( $data['last_success_at'] ?? 0 ),
			'message'         => (string) ( $data['message'] ?? '' ),
			'label'           => self::status_message( $status ),
		);
	}

	/**
	 * Human text for a status.
	 *
	 * @param string $status Status.
	 */
	public static function status_message( string $status ): string {
		switch ( $status ) {
			case 'none':
				return __( 'No license key is activated.', 'wp-ai-agent' );
			case 'active':
				return __( 'Active.', 'wp-ai-agent' );
			case 'grace':
				return __( 'Active (grace period): the license server could not be reached recently.', 'wp-ai-agent' );
			case 'unverified':
				return __( 'Unverified: the license server has not been reachable for too long.', 'wp-ai-agent' );
			case 'expired':
				return __( 'Expired. Renew the license to keep using premium features.', 'wp-ai-agent' );
			case 'invalid':
				return __( 'That license key is not valid.', 'wp-ai-agent' );
			case 'disabled':
				return __( 'This license has been disabled.', 'wp-ai-agent' );
			case 'site_limit':
				return __( 'This license is already used on the maximum number of sites.', 'wp-ai-agent' );
			case 'deactivated':
				return __( 'This license was deactivated for this site.', 'wp-ai-agent' );
			default:
				return __( 'The license could not be checked.', 'wp-ai-agent' );
		}
	}

	/**
	 * Decrypted key, or '' when none.
	 */
	private function key(): string {
		$data = $this->stored();
		$enc  = (string) ( $data['key'] ?? '' );
		if ( '' === $enc ) {
			return '';
		}
		try {
			return ( new KeyVault() )->decrypt( $enc );
		} catch ( \RuntimeException $e ) {
			return '';
		}
	}

	/**
	 * Stored record.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$data = get_option( self::OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save the record, not autoloaded.
	 *
	 * @param array<string, mixed> $data Record.
	 */
	private function save( array $data ): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $data, '', false );
			return;
		}
		update_option( self::OPTION, $data, false );
	}
}
