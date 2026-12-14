<?php
/**
 * Tools the model is allowed to call.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Agent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Name, JSON schema, and a callback. New tools register on wp_ai_agent_register_tools.
 */
class ToolRegistry {

	/**
	 * @var array<string, array{schema: array<string, mixed>, callback: callable}>
	 */
	private array $tools = array();

	/**
	 * Register a tool.
	 *
	 * @param string               $name Tool name.
	 * @param string               $description What the model should know.
	 * @param array<string, mixed> $parameters JSON schema.
	 * @param callable             $callback function(array $args, int $user_id, string $preferred): array.
	 */
	public function register( string $name, string $description, array $parameters, callable $callback ): void {
		$this->tools[ $name ] = array(
			'schema'   => array(
				'type'     => 'function',
				'function' => array(
					'name'        => $name,
					'description' => $description,
					'parameters'  => $parameters,
				),
			),
			'callback' => $callback,
		);
	}

	/**
	 * OpenAI-style tool list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function definitions(): array {
		$out = array();
		foreach ( $this->tools as $tool ) {
			$out[] = $tool['schema'];
		}
		return $out;
	}

	/**
	 * Run a tool. Unknown tools return an error payload instead of throwing.
	 *
	 * @param string               $name Tool name.
	 * @param array<string, mixed> $args Arguments.
	 * @param int                  $user_id User id.
	 * @param string               $preferred Preferred plugin.
	 * @return array<string, mixed>
	 */
	public function dispatch( string $name, array $args, int $user_id, string $preferred ): array {
		if ( ! \CodeSaucer\WpAiAgent\Licensing\Access::premium() ) {
			return array(
				'ok'    => false,
				'error' => \CodeSaucer\WpAiAgent\Licensing\Access::locked_message(),
			);
		}
		if ( ! isset( $this->tools[ $name ] ) ) {
			return array(
				'ok'    => false,
				'error' => 'Unknown tool.',
			);
		}
		try {
			$result = call_user_func( $this->tools[ $name ]['callback'], $args, $user_id, $preferred );
			return is_array( $result ) ? $result : array(
				'ok'     => true,
				'result' => $result,
			);
		} catch ( \Throwable $e ) {
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}
}
