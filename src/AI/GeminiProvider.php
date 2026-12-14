<?php
/**
 * Google Gemini generateContent API.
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
 * Gemini function calling.
 */
class GeminiProvider implements ProviderInterface {

	/**
	 * Provider id.
	 */
	public function id(): string {
		return 'gemini';
	}

	/**
	 * Provider label.
	 */
	public function label(): string {
		return 'Google Gemini';
	}

	/**
	 * Available when a key is stored.
	 */
	public function is_available(): bool {
		return '' !== Settings::api_key( 'gemini' );
	}

	/**
	 * A key is required.
	 */
	public function requires_key(): bool {
		return true;
	}

	/**
	 * Selectable Gemini models.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array {
		return array(
			array(
				'id'    => 'gemini-2.5-flash',
				'label' => 'gemini-2.5-flash',
			),
			array(
				'id'    => 'gemini-2.5-pro',
				'label' => 'gemini-2.5-pro',
			),
			array(
				'id'    => 'gemini-2.0-flash',
				'label' => 'gemini-2.0-flash',
			),
		);
	}

	/**
	 * generateContent request.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion {
		$model = isset( $options['model'] ) ? (string) $options['model'] : 'gemini-2.5-flash';
		$model = rawurlencode( $model );
		$url   = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';

		$mapped = $this->map_messages( $messages );
		$body   = array(
			'contents' => $mapped['contents'],
		);
		if ( '' !== $mapped['system'] ) {
			$body['systemInstruction'] = array(
				'parts' => array(
					array( 'text' => $mapped['system'] ),
				),
			);
		}
		if ( $tools ) {
			$body['tools'] = array(
				array( 'functionDeclarations' => self::declarations( $tools ) ),
			);
		}

		$response = ( new HttpClient() )->request(
			'POST',
			$url,
			array(
				'Content-Type'   => 'application/json',
				'x-goog-api-key' => Settings::api_key( 'gemini' ),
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
					__( 'Gemini returned HTTP %1$d. %2$s', 'wp-ai-agent' ),
					$response['code'],
					wp_html_excerpt( $detail, 240, '…' )
				)
			);
		}

		$parts = $response['json']['candidates'][0]['content']['parts'] ?? array();
		$text  = '';
		$calls = array();
		if ( is_array( $parts ) ) {
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) ) {
					continue;
				}
				if ( isset( $part['text'] ) ) {
					$text .= (string) $part['text'];
				}
				if ( isset( $part['functionCall'] ) && is_array( $part['functionCall'] ) ) {
					$args    = isset( $part['functionCall']['args'] ) && is_array( $part['functionCall']['args'] ) ? $part['functionCall']['args'] : array();
					$calls[] = array(
						'id'        => 'gem_' . wp_generate_password( 8, false, false ),
						'name'      => (string) ( $part['functionCall']['name'] ?? '' ),
						'arguments' => $args,
					);
				}
			}
		}

		$usage = isset( $response['json']['usageMetadata'] ) && is_array( $response['json']['usageMetadata'] ) ? $response['json']['usageMetadata'] : array();

		return new Completion(
			$text,
			$calls,
			isset( $usage['promptTokenCount'] ) ? (int) $usage['promptTokenCount'] : 0,
			isset( $usage['candidatesTokenCount'] ) ? (int) $usage['candidatesTokenCount'] : 0,
			isset( $options['model'] ) ? (string) $options['model'] : 'gemini-2.5-flash'
		);
	}

	/**
	 * Gemini functionDeclarations for OpenAI-style tools.
	 *
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @return array<int, array<string, mixed>>
	 */
	public static function declarations( array $tools ): array {
		$declarations = array();
		foreach ( $tools as $tool ) {
			$fn = isset( $tool['function'] ) && is_array( $tool['function'] ) ? $tool['function'] : array();
			$params = isset( $fn['parameters'] ) && is_array( $fn['parameters'] ) ? $fn['parameters'] : array(
				'type'       => 'object',
				'properties' => array(),
			);
			$declarations[] = array(
				'name'        => (string) ( $fn['name'] ?? '' ),
				'description' => (string) ( $fn['description'] ?? '' ),
				'parameters'  => self::normalize_schema( $params ),
			);
		}
		return $declarations;
	}

	/**
	 * Recursively turn every empty "properties" into an object, so it encodes as {} not [].
	 *
	 * @param array<string, mixed> $schema JSON schema.
	 * @return array<string, mixed>
	 */
	public static function normalize_schema( array $schema ): array {
		return \CodeSaucer\WpAiAgent\Agent\ToolRegistry::normalize_schema( $schema );
	}

	/**
	 * Convert messages to Gemini contents.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return array{system: string, contents: array<int, array<string, mixed>>}
	 */
	private function map_messages( array $messages ): array {
		$system   = '';
		$contents = array();
		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? '' );
			if ( 'system' === $role ) {
				$system .= (string) ( $message['content'] ?? '' );
				continue;
			}
			if ( 'assistant' === $role ) {
				$parts = array();
				if ( '' !== (string) ( $message['content'] ?? '' ) ) {
					$parts[] = array( 'text' => (string) $message['content'] );
				}
				if ( ! empty( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) ) {
					foreach ( $message['tool_calls'] as $call ) {
						if ( ! is_array( $call ) ) {
							continue;
						}
						$parts[] = array(
							'functionCall' => array(
								'name' => (string) ( $call['name'] ?? '' ),
								'args' => is_array( $call['arguments'] ?? null ) ? $call['arguments'] : new \stdClass(),
							),
						);
					}
				}
				if ( $parts ) {
					$contents[] = array(
						'role'  => 'model',
						'parts' => $parts,
					);
				}
				continue;
			}
			if ( 'tool' === $role ) {
				$decoded    = json_decode( (string) ( $message['content'] ?? '' ), true );
				$contents[] = array(
					'role'  => 'user',
					'parts' => array(
						array(
							'functionResponse' => array(
								'name'     => (string) ( $message['name'] ?? '' ),
								'response' => is_array( $decoded ) ? $decoded : array( 'result' => (string) ( $message['content'] ?? '' ) ),
							),
						),
					),
				);
				continue;
			}
			$contents[] = array(
				'role'  => 'user',
				'parts' => array(
					array( 'text' => (string) ( $message['content'] ?? '' ) ),
				),
			);
		}

		return array(
			'system'   => $system,
			'contents' => $contents,
		);
	}

	/**
	 * Emit the finished reply in pieces. A failed live stream uses the same path.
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
