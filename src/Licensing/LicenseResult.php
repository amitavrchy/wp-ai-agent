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
	 * One of STATUSES.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Plan id.
	 *
	 * @var string
	 */
	public $plan;

	/**
	 * Unix time, 0 = lifetime.
	 *
	 * @var int
	 */
	public $expires_at;

	/**
	 * Message for the administrator.
	 *
	 * @var string
	 */
	public $message;

	/**
	 * True when the server could not be reached.
	 *
	 * @var bool
	 */
	public $network_error;

	/**
	 * Plain properties and a classic constructor: readonly properties need PHP 8.1.
	 *
	 * @param string $status One of STATUSES.
	 * @param string $plan Plan id.
	 * @param int    $expires_at Unix time, 0 = lifetime.
	 * @param string $message Message for the administrator.
	 * @param bool   $network_error True when the server could not be reached.
	 */
	public function __construct( string $status, string $plan = '', int $expires_at = 0, string $message = '', bool $network_error = false ) {
		$this->status        = in_array( $status, self::STATUSES, true ) ? $status : 'error';
		$this->plan          = $plan;
		$this->expires_at    = $expires_at;
		$this->message       = $message;
		$this->network_error = $network_error;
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
