<?php
/**
 * OpenAI chat-completions provider, also used for OpenRouter and custom endpoints.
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
 * Talks to any server that implements the OpenAI chat completions tool API.
 */
class OpenAiCompatibleProvider implements ProviderInterface {

	/**
	 * @param string $id Provider id.
	 * @param string $label Human label.
	 * @param string $default_base Base URL ending in /v1, without a trailing slash after v1's host path.
	 * @param bool   $key_required Whether a key is required.
	 */
	public function __construct(
		private string $id,
		private string $label,
		private string $default_base,
		private bool $key_required = true
	) {
	}

	/**
	 * Provider id.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Provider label.
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * Available when a key is stored, or when this endpoint does not need one.
	 */
	public function is_available(): bool {
		if ( ! $this->key_required ) {
			return '' !== $this->base_url();
		}
		return '' !== Settings::api_key( $this->id ) && '' !== $this->base_url();
	}

	/**
	 * Whether a key is required.
	 */
	public function requires_key(): bool {
		return $this->key_required;
	}

	/**
	 * Live model list, with a curated fallback.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array {
		$fallback = $this->fallback_models();
		if ( ! $this->is_available() ) {
			return $fallback;
		}

		try {
			$response = ( new HttpClient() )->request(
				'GET',
				$this->base_url() . '/models',
				$this->headers()
			);
		} catch ( ProviderException $e ) {
			return $fallback;
		}

		if ( 200 !== $response['code'] || ! is_array( $response['json'] ) ) {
			return $fallback;
		}

		$data = $response['json']['data'] ?? null;
		if ( ! is_array( $data ) ) {
			return $fallback;
		}

		$models = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			$id       = (string) $row['id'];
			$models[] = array(
				'id'    => $id,
				'label' => $id,
			);
			if ( count( $models ) >= 80 ) {
				break;
			}
		}

		return $models ? $models : $fallback;
	}

	/**
	 * Chat completion with tools.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion {
		$model = isset( $options['model'] ) ? (string) $options['model'] : 'gpt-4o-mini';
		$body  = array(
			'model'    => $model,
			'messages' => $this->map_messages( $messages ),
		);
		if ( $tools ) {
			$body['tools']       = $tools;
			$body['tool_choice'] = 'auto';
		}

		$response = ( new HttpClient() )->request(
			'POST',
			$this->base_url() . '/chat/completions',
			$this->headers(),
			wp_json_encode( $body )
		);

		if ( 200 !== $response['code'] || ! is_array( $response['json'] ) ) {
			throw new ProviderException( $this->error_message( $response ) );
		}

		$choice = $response['json']['choices'][0]['message'] ?? null;
		if ( ! is_array( $choice ) ) {
			throw new ProviderException( __( 'The model returned an empty response.', 'wp-ai-agent' ) );
		}

		$calls = array();
		if ( ! empty( $choice['tool_calls'] ) && is_array( $choice['tool_calls'] ) ) {
			foreach ( $choice['tool_calls'] as $call ) {
				if ( ! is_array( $call ) ) {
					continue;
				}
				$fn   = isset( $call['function'] ) && is_array( $call['function'] ) ? $call['function'] : array();
				$args = array();
				if ( isset( $fn['arguments'] ) && is_string( $fn['arguments'] ) && '' !== $fn['arguments'] ) {
					$decoded = json_decode( $fn['arguments'], true );
					if ( ! is_array( $decoded ) ) {
						throw new ProviderException( __( 'The model returned a tool call that was not valid JSON.', 'wp-ai-agent' ) );
					}
					$args = $decoded;
				}
				$calls[] = array(
					'id'        => isset( $call['id'] ) ? (string) $call['id'] : 'call_' . wp_generate_password( 8, false, false ),
					'name'      => isset( $fn['name'] ) ? (string) $fn['name'] : '',
					'arguments' => $args,
				);
			}
		}

		$usage = isset( $response['json']['usage'] ) && is_array( $response['json']['usage'] ) ? $response['json']['usage'] : array();

		$reported = isset( $usage['cost'] ) ? (float) $usage['cost'] : null;

		return new Completion(
			isset( $choice['content'] ) && is_string( $choice['content'] ) ? $choice['content'] : '',
			$calls,
			isset( $usage['prompt_tokens'] ) ? (int) $usage['prompt_tokens'] : 0,
			isset( $usage['completion_tokens'] ) ? (int) $usage['completion_tokens'] : 0,
			isset( $response['json']['model'] ) ? (string) $response['json']['model'] : $model,
			$reported
		);
	}

	/**
	 * Whether this adapter can stream tokens.
	 */
	public function supports_stream(): bool {
		return true;
	}

	/**
	 * Stream a completion, falling back to one buffered response.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 * @param callable                         $on_text function(string $delta): void.
	 */
	public function complete_stream( array $messages, array $tools, array $options, callable $on_text ): Completion {
		if ( ! function_exists( 'curl_init' ) ) {
			$completion = $this->complete( $messages, $tools, $options );
			if ( '' !== $completion->text ) {
				$on_text( $completion->text );
			}
			return $completion;
		}

		$model = isset( $options['model'] ) ? (string) $options['model'] : 'gpt-4o-mini';
		$body  = array(
			'model'          => $model,
			'messages'       => $this->map_messages( $messages ),
			'stream'         => true,
			'stream_options' => array( 'include_usage' => true ),
		);
		if ( $tools ) {
			$body['tools']       = $tools;
			$body['tool_choice'] = 'auto';
		}
		$parser = new OpenAiStream();
		( new HttpClient() )->stream(
			$this->base_url() . '/chat/completions',
			$this->headers(),
			(string) wp_json_encode( $body ),
			static function ( string $chunk ) use ( $parser, $on_text ): void {
				$parser->push( $chunk, $on_text );
			}
		);

		return new Completion(
			$parser->text,
			$parser->tool_calls(),
			$parser->prompt_tokens,
			$parser->completion_tokens,
			'' !== $parser->model ? $parser->model : $model,
			$parser->reported_cost
		);
	}

	/**
	 * Base URL for this provider.
	 */
	private function base_url(): string {
		if ( 'custom' === $this->id ) {
			return Settings::custom_base_url();
		}
		return $this->default_base;
	}

	/**
	 * Headers, including the key when one is stored.
	 *
	 * @return array<string, string>
	 */
	private function headers(): array {
		$headers = array(
			'Content-Type' => 'application/json',
		);
		$key     = Settings::api_key( $this->id );
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		if ( 'openrouter' === $this->id ) {
			$headers['X-Title'] = 'WP AI Agent';
		}
		return $headers;
	}

	/**
	 * Map internal messages to the OpenAI shape.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return array<int, array<string, mixed>>
	 */
	private function map_messages( array $messages ): array {
		$out = array();
		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? 'user' );
			$row  = array(
				'role'    => $role,
				'content' => isset( $message['content'] ) ? (string) $message['content'] : '',
			);
			if ( 'assistant' === $role && ! empty( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) ) {
				$calls = array();
				foreach ( $message['tool_calls'] as $call ) {
					if ( ! is_array( $call ) ) {
						continue;
					}
					$calls[] = array(
						'id'       => (string) ( $call['id'] ?? '' ),
						'type'     => 'function',
						'function' => array(
							'name'      => (string) ( $call['name'] ?? '' ),
							'arguments' => wp_json_encode( $call['arguments'] ?? array() ),
						),
					);
				}
				$row['tool_calls'] = $calls;
				if ( '' === $row['content'] ) {
					$row['content'] = null;
				}
			}
			if ( 'tool' === $role ) {
				$row['tool_call_id'] = (string) ( $message['tool_call_id'] ?? '' );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * A short error that does not include the request key.
	 *
	 * @param array{code: int, body: string, json: array<string, mixed>|null} $response Response.
	 */
	private function error_message( array $response ): string {
		$detail = '';
		if ( is_array( $response['json'] ) && isset( $response['json']['error'] ) ) {
			$error = $response['json']['error'];
			if ( is_array( $error ) && isset( $error['message'] ) ) {
				$detail = (string) $error['message'];
			} elseif ( is_string( $error ) ) {
				$detail = $error;
			}
		}
		$detail = wp_html_excerpt( $detail, 240, '…' );
		return sprintf(
			/* translators: 1: HTTP status code, 2: provider message */
			__( 'The AI provider returned HTTP %1$d. %2$s', 'wp-ai-agent' ),
			$response['code'],
			$detail
		);
	}

	/**
	 * Models shown when the live list is unavailable.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function fallback_models(): array {
		if ( 'openrouter' === $this->id ) {
			return array(
				array(
					'id'    => 'openai/gpt-4o-mini',
					'label' => 'openai/gpt-4o-mini',
				),
				array(
					'id'    => 'anthropic/claude-sonnet-4.5',
					'label' => 'anthropic/claude-sonnet-4.5',
				),
			);
		}
		if ( 'custom' === $this->id ) {
			return array(
				array(
					'id'    => 'local-model',
					'label' => __( 'Type your local model id', 'wp-ai-agent' ),
				),
			);
		}
		return array(
			array(
				'id'    => 'gpt-4o-mini',
				'label' => 'gpt-4o-mini',
			),
			array(
				'id'    => 'gpt-4o',
				'label' => 'gpt-4o',
			),
			array(
				'id'    => 'gpt-4.1-mini',
				'label' => 'gpt-4.1-mini',
			),
			array(
				'id'    => 'gpt-4.1',
				'label' => 'gpt-4.1',
			),
		);
	}
}
