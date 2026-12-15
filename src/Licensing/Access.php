<?php
/**
 * Premium access check.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Premium = a valid license (or its grace period), or a running trial.
 */
final class Access {

	/**
	 * Whether premium features may run.
	 */
	public static function premium(): bool {
		if ( ( new LicenseManager() )->is_valid() ) {
			return true;
		}
		return ( new Trial() )->is_active();
	}

	/**
	 * Throw when premium features are locked.
	 *
	 * @throws UserException When locked.
	 */
	public static function assert_premium(): void {
		if ( ! self::premium() ) {
			throw new UserException( self::locked_message() );
		}
	}

	/**
	 * Message shown when locked.
	 */
	public static function locked_message(): string {
		return sprintf(
			/* translators: %s: URL of the Pricing & License screen */
			__( 'Your WP AI Agent trial has ended or your license is not active, so premium features are paused. Your site and data are untouched. Upgrade or activate a license: %s', 'wp-ai-agent' ),
			self::upgrade_url()
		);
	}

	/**
	 * Pricing & License screen.
	 */
	public static function upgrade_url(): string {
		return admin_url( 'admin.php?page=wp-ai-agent-license' );
	}

	/**
	 * State for the UI.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$license = ( new LicenseManager() )->state();
		$trial   = new Trial();
		$start   = $trial->start_time();
		$left    = $trial->remaining_seconds();
		return array(
			'premium'     => $license['valid'] || $left > 0,
			'license'     => $license,
			'trial'       => array(
				'active'            => $left > 0,
				'started_at'        => $start,
				'ends_at'           => $trial->ends_at(),
				'remaining_seconds' => $left,
				'days_left'         => intdiv( $left, DAY_IN_SECONDS ),
				'hours_left'        => intdiv( $left % DAY_IN_SECONDS, HOUR_IN_SECONDS ),
				'tampered'          => $trial->tampered(),
				'length_days'       => Config::trial_days(),
			),
			'host'        => Config::site_host(),
			'upgrade_url' => self::upgrade_url(),
			'mock'        => Config::mock_mode(),
		);
	}
}
