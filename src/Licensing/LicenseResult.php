<?php
/**
 * Result of a license server call.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalized license status.
 */
final class LicenseResult {

	public const STATUSES = array( 'active', 'expired', 'invalid', 'disabled', 'site_limit', 'deactivated', 'error' );

	/**
	 * @param string $status One of STATUSES.
	 * @param string $plan Plan id.
	 * @param int    $expires_at Unix time, 0 = lifetime.
	 * @param string $message Message for the administrator.
	 * @param bool   $network_error True when the server could not be reached.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $plan = '',
		public readonly int $expires_at = 0,
		public readonly string $message = '',
		public readonly bool $network_error = false
	) {
	}

	/**
	 * Build from a server JSON body.
	 *
	 * @param array<string, mixed> $data Decoded JSON.
	 */
	public static function from_array( array $data ): self {
		$status = sanitize_key( (string) ( $data['status'] ?? 'error' ) );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$status = 'error';
		}
		$expires = $data['expires_at'] ?? 0;
		if ( is_string( $expires ) && '' !== $expires && ! ctype_digit( $expires ) ) {
			$parsed  = strtotime( $expires );
			$expires = false === $parsed ? 0 : $parsed;
		}
		return new self(
			$status,
			sanitize_key( (string) ( $data['plan'] ?? '' ) ),
			(int) $expires,
			sanitize_text_field( (string) ( $data['message'] ?? '' ) )
		);
	}

	/**
	 * Server unreachable.
	 *
	 * @param string $message Detail.
	 */
	public static function network( string $message ): self {
		return new self( 'error', '', 0, $message, true );
	}

	/**
	 * Whether the license may be used.
	 */
	public function is_active(): bool {
		return 'active' === $this->status;
	}
}
