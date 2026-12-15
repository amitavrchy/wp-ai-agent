<?php
/**
 * Normalized model response.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text, tool calls, and token counts from any provider.
 */
class Completion {

	/**
	 * @param string                           $text Assistant text.
	 * @param array<int, array<string, mixed>> $tool_calls Tool calls with id, name, arguments.
	 * @param int                              $prompt_tokens Prompt tokens.
	 * @param int                              $completion_tokens Completion tokens.
	 * @param string                           $model Model id that answered.
	 */
	public function __construct(
		public string $text,
		public array $tool_calls,
		public int $prompt_tokens,
		public int $completion_tokens,
		public string $model,
		public ?float $reported_cost = null
	) {
	}
}
