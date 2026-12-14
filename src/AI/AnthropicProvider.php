<?php
/**
 * Anthropic Messages API.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

use CodeSaucer\WpAiAgent\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Claude tool use via the Messages API.
 */
class AnthropicProvider implements ProviderInterface {

	private const URL = 'https://api.anthropic.com/v1/messages';

	/**
	 * Provider id.
	 */
	public function id(): string {
		return 'anthropic';
	}

	/**
	 * Provider label.
	 */
	public function label(): string {
		return 'Anthropic';
	}

	/**
	 * Available when a key is stored.
	 */
	public function is_available(): bool {
		return '' !== Settings::api_key( 'anthropic' );
	}

	/**
	 * A key is required.
	 */
	public function requires_key(): bool {
		return true;
	}

	/**
	 * Anthropic does not offer a stable public model list. These are selectable defaults.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array {
		return array(
			array(
				'id'    => 'claude-sonnet-4-5',
				'label' => 'claude-sonnet-4-5',
			),
			array(
				'id'    => 'claude-haiku-4-5',
				'label' => 'claude-haiku-4-5',
			),
			array(
				'id'    => 'claude-opus-4-5',
				'label' => 'claude-opus-4-5',
			),
		);
	}

	/**
	 * Messages request.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion {
		$model  = isset( $options['model'] ) ? (string) $options['model'] : 'claude-sonnet-4-5';
		$mapped = $this->map_messages( $messages );
		$body   = array(
			'model'      => $model,
			'max_tokens' => 4096,
			'messages'   => $mapped['messages'],
		);
		if ( '' !== $mapped['system'] ) {
			$body['system'] = $mapped['system'];
		}
		if ( $tools ) {
			$anthropic_tools = array();
			foreach ( $tools as $tool ) {
				$fn                = isset( $tool['function'] ) && is_array( $tool['function'] ) ? $tool['function'] : array();
				$anthropic_tools[] = array(
					'name'         => (string) ( $fn['name'] ?? '' ),
					'description'  => (string) ( $fn['description'] ?? '' ),
					'input_schema' => isset( $fn['parameters'] ) && is_array( $fn['parameters'] ) ? $fn['parameters'] : array(
						'type'       => 'object',
						'properties' => array(),
					),
				);
			}
			$body['tools'] = $anthropic_tools;
		}

		$response = ( new HttpClient() )->request(
			'POST',
			self::URL,
			array(
				'Content-Type'      => 'application/json',
				'x-api-key'         => Settings::api_key( 'anthropic' ),
				'anthropic-version' => '2023-06-01',
			),
			wp_json_encode( $body )
		);

		if ( 200 !== $response['code'] || ! is_array( $response['json'] ) ) {
			$detail = '';
			if ( is_array( $response['json'] ) && isset( $response['json']['error']['message'] ) ) {
				$detail = (string) $response['json']['error']['message'];
			}
			throw new ProviderException(
				sprintf(
					/* translators: 1: HTTP status, 2: provider message */
					__( 'Anthropic returned HTTP %1$d. %2$s', 'wp-ai-agent' ),
					$response['code'],
					wp_html_excerpt( $detail, 240, '…' )
				)
			);
		}

		$text   = '';
		$calls  = array();
		$blocks = isset( $response['json']['content'] ) && is_array( $response['json']['content'] ) ? $response['json']['content'] : array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= (string) ( $block['text'] ?? '' );
			}
			if ( 'tool_use' === ( $block['type'] ?? '' ) ) {
				$args    = isset( $block['input'] ) && is_array( $block['input'] ) ? $block['input'] : array();
				$calls[] = array(
					'id'        => (string) ( $block['id'] ?? '' ),
					'name'      => (string) ( $block['name'] ?? '' ),
					'arguments' => $args,
				);
			}
		}

		$usage = isset( $response['json']['usage'] ) && is_array( $response['json']['usage'] ) ? $response['json']['usage'] : array();

		return new Completion(
			$text,
			$calls,
			isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0,
			isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0,
			$model
		);
	}

	/**
	 * Split system text from the conversation and convert tool turns.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return array{system: string, messages: array<int, array<string, mixed>>}
	 */
	private function map_messages( array $messages ): array {
		$system = '';
		$out    = array();
		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? '' );
			if ( 'system' === $role ) {
				$system .= (string) ( $message['content'] ?? '' );
				continue;
			}
			if ( 'assistant' === $role ) {
				$content = array();
				if ( '' !== (string) ( $message['content'] ?? '' ) ) {
					$content[] = array(
						'type' => 'text',
						'text' => (string) $message['content'],
					);
				}
				if ( ! empty( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) ) {
					foreach ( $message['tool_calls'] as $call ) {
						if ( ! is_array( $call ) ) {
							continue;
						}
						$content[] = array(
							'type'  => 'tool_use',
							'id'    => (string) ( $call['id'] ?? '' ),
							'name'  => (string) ( $call['name'] ?? '' ),
							'input' => is_array( $call['arguments'] ?? null ) ? $call['arguments'] : array(),
						);
					}
				}
				if ( $content ) {
					$out[] = array(
						'role'    => 'assistant',
						'content' => $content,
					);
				}
				continue;
			}
			if ( 'tool' === $role ) {
				$out[] = array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'        => 'tool_result',
							'tool_use_id' => (string) ( $message['tool_call_id'] ?? '' ),
							'content'     => (string) ( $message['content'] ?? '' ),
						),
					),
				);
				continue;
			}
			$out[] = array(
				'role'    => 'user',
				'content' => (string) ( $message['content'] ?? '' ),
			);
		}

		return array(
			'system'   => $system,
			'messages' => $out,
		);
	}

	/**
	 * Stream when possible, otherwise emit the finished reply in pieces.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 * @param callable                         $on_text function(string $delta): void.
	 */
	public function complete_stream( array $messages, array $tools, array $options, callable $on_text ): Completion {
		$completion = $this->complete( $messages, $tools, $options );
		$length     = strlen( $completion->text );
		for ( $i = 0; $i < $length; $i += 48 ) {
			$on_text( substr( $completion->text, $i, 48 ) );
		}
		return $completion;
	}
}
