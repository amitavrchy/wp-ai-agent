<?php
/**
 * Extension points left open on purpose.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Extensions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Documents hooks for features that are not in the MVP.
 *
 * Planned listeners, not implemented here:
 * - conflict detector: wp_ai_agent_before_apply, wp_ai_agent_decision
 * - speed and security scan: wp_ai_agent_health_checks
 * - WooCommerce chat helper: wp_ai_agent_register_tools
 * - explain-this-plugin: wp_ai_agent_register_tools
 * - GitHub export: wp_ai_agent_after_apply
 * - multi-language chat: wp_ai_agent_system_prompt
 */
class ExtensionPoints {

	/**
	 * Filter the system prompt.
	 *
	 * @param string               $prompt Prompt.
	 * @param array<string, mixed> $context Context.
	 */
	public static function system_prompt( string $prompt, array $context ): string {
		$filtered = apply_filters( 'wp_ai_agent_system_prompt', $prompt, $context );
		return is_string( $filtered ) ? $filtered : $prompt;
	}

	/**
	 * Hook names a settings screen can list.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function catalog(): array {
		return array(
			array(
				'hook'    => 'wp_ai_agent_register_providers',
				'feature' => 'Custom AI providers',
			),
			array(
				'hook'    => 'wp_ai_agent_register_tools',
				'feature' => 'WooCommerce chat helper, explain-this-plugin',
			),
			array(
				'hook'    => 'wp_ai_agent_system_prompt',
				'feature' => 'Multi-language chat',
			),
			array(
				'hook'    => 'wp_ai_agent_decision',
				'feature' => 'Conflict detector',
			),
			array(
				'hook'    => 'wp_ai_agent_before_apply',
				'feature' => 'Conflict detector',
			),
			array(
				'hook'    => 'wp_ai_agent_health_checks',
				'feature' => 'Speed and security scan',
			),
			array(
				'hook'    => 'wp_ai_agent_after_apply',
				'feature' => 'GitHub export',
			),
			array(
				'hook'    => 'wp_ai_agent_after_rollback',
				'feature' => 'Notifications after rollback',
			),
		);
	}
}
