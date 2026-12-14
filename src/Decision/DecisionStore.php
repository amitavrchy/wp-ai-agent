<?php
/**
 * Remembers the latest ladder result for a user.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Decision;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Short-lived decision so stage_change_set cannot skip the ladder.
 */
class DecisionStore {

	/**
	 * Store a decision for 30 minutes.
	 *
	 * @param int                  $user_id User id.
	 * @param array<string, mixed> $decision Decision.
	 */
	public static function remember( int $user_id, array $decision ): void {
		set_transient( 'wpaa_decision_' . $user_id, $decision, 30 * MINUTE_IN_SECONDS );
	}

	/**
	 * Latest decision, or null.
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $user_id ): ?array {
		$value = get_transient( 'wpaa_decision_' . $user_id );
		return is_array( $value ) ? $value : null;
	}
}
