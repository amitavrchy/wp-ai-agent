<?php
/**
 * Incremental parsers for provider server-sent events.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns an OpenAI chat.completion chunk stream into text and tool calls.
 */
class OpenAiStream {

	private string $buffer = '';

	public string $text = '';

	/**
	 * @var array<int, array{id: string, name: string, arguments: string}>
	 */
	public array $calls = array();

	public int $prompt_tokens = 0;

	public int $completion_tokens = 0;

	public ?float $reported_cost = null;

	public string $model = '';

	/**
	 * Feed the next bytes from the socket.
	 *
	 * @param string   $chunk Raw bytes.
	 * @param callable $on_text function(string $delta): void.
	 */
	public function push( string $chunk, callable $on_text ): void {
		$this->buffer .= $chunk;
		while ( false !== ( $pos = strpos( $this->buffer, "\n" ) ) ) {
			$line         = trim( substr( $this->buffer, 0, $pos ) );
			$this->buffer = substr( $this->buffer, $pos + 1 );
			if ( ! str_starts_with( $line, 'data:' ) ) {
				continue;
			}
			$json = trim( substr( $line, 5 ) );
			if ( '' === $json || '[DONE]' === $json ) {
				continue;
			}
			$data = json_decode( $json, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$this->consume( $data, $on_text );
		}
	}

	/**
	 * @param array<string, mixed> $data One SSE payload.
	 * @param callable             $on_text Text callback.
	 */
	private function consume( array $data, callable $on_text ): void {
		if ( ! empty( $data['model'] ) ) {
			$this->model = (string) $data['model'];
		}
		$usage = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();
		if ( isset( $usage['prompt_tokens'] ) ) {
			$this->prompt_tokens = (int) $usage['prompt_tokens'];
		}
		if ( isset( $usage['completion_tokens'] ) ) {
			$this->completion_tokens = (int) $usage['completion_tokens'];
		}
		if ( isset( $usage['cost'] ) ) {
			$this->reported_cost = (float) $usage['cost'];
		}

		$delta = $data['choices'][0]['delta'] ?? null;
		if ( ! is_array( $delta ) ) {
			return;
		}
		if ( isset( $delta['content'] ) && is_string( $delta['content'] ) && '' !== $delta['content'] ) {
			$this->text .= $delta['content'];
			$on_text( $delta['content'] );
		}
		if ( empty( $delta['tool_calls'] ) || ! is_array( $delta['tool_calls'] ) ) {
			return;
		}
		foreach ( $delta['tool_calls'] as $call ) {
			if ( ! is_array( $call ) ) {
				continue;
			}
			$index = (int) ( $call['index'] ?? 0 );
			if ( ! isset( $this->calls[ $index ] ) ) {
				$this->calls[ $index ] = array(
					'id'        => '',
					'name'      => '',
					'arguments' => '',
				);
			}
			if ( ! empty( $call['id'] ) ) {
				$this->calls[ $index ]['id'] = (string) $call['id'];
			}
			$fn = isset( $call['function'] ) && is_array( $call['function'] ) ? $call['function'] : array();
			if ( ! empty( $fn['name'] ) ) {
				$this->calls[ $index ]['name'] .= (string) $fn['name'];
			}
			if ( isset( $fn['arguments'] ) ) {
				$this->calls[ $index ]['arguments'] .= (string) $fn['arguments'];
			}
		}
	}

	/**
	 * Tool calls in the agent format.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tool_calls(): array {
		$out = array();
		foreach ( $this->calls as $call ) {
			$args = array();
			if ( '' !== $call['arguments'] ) {
				$decoded = json_decode( $call['arguments'], true );
				if ( ! is_array( $decoded ) ) {
					throw new ProviderException( __( 'The model returned a tool call that was not valid JSON.', 'wp-ai-agent' ) );
				}
				$args = $decoded;
			}
			$out[] = array(
				'id'        => '' !== $call['id'] ? $call['id'] : 'call_stream',
				'name'      => $call['name'],
				'arguments' => $args,
			);
		}
		return $out;
	}
}
