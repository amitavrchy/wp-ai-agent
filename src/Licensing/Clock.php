<?php
/**
 * Time source for trials and licenses.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Current time, with a test freeze and a mock-mode-only offset.
 */
final class Clock {

	/**
	 * Frozen time for tests.
	 *
	 * @var int|null
	 */
	private static ?int $frozen = null;

	/**
	 * Unix time now.
	 *
	 * WP_AI_AGENT_DEV_TIME_OFFSET (seconds) shifts the clock, but only when
	 * WP_AI_AGENT_LICENSE_MOCK is on, so it cannot extend a real trial.
	 */
	public static function now(): int {
		if ( null !== self::$frozen ) {
			return self::$frozen;
		}
		$now = time();
		if ( Config::mock_mode() && defined( 'WP_AI_AGENT_DEV_TIME_OFFSET' ) ) {
			$now += (int) WP_AI_AGENT_DEV_TIME_OFFSET;
		}
		return $now;
	}

	/**
	 * Freeze the clock. Pass null to unfreeze. For tests.
	 *
	 * @param int|null $timestamp Time.
	 */
	public static function freeze( ?int $timestamp ): void {
		self::$frozen = $timestamp;
	}
}
