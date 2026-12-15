<?php
/**
 * AI provider contract.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One chat provider. Implementations must not log API keys.
 */
interface ProviderInterface {

	/**
	 * Stable id stored in settings.
	 */
	public function id(): string;

	/**
	 * Label for the settings screen.
	 */
	public function label(): string;

	/**
	 * Whether this provider can be called right now.
	 */
	public function is_available(): bool;

	/**
	 * Whether an API key is required.
	 */
	public function requires_key(): bool;

	/**
	 * Models the picker can offer. Each item has id and label.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array;

	/**
	 * Run one completion.
	 *
	 * @param array<int, array<string, mixed>> $messages Normalized messages.
	 * @param array<int, array<string, mixed>> $tools OpenAI-style tool definitions.
	 * @param array<string, mixed>             $options model, temperature.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion;
}
