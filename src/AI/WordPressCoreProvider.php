<?php
/**
 * WordPress 7.0 AI Client adapter.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses wp_ai_client_prompt() when WordPress core ships the AI Client.
 *
 * Keys stay in Settings → Connectors. This plugin does not read them.
 */
class WordPressCoreProvider implements ProviderInterface {

	/**
	 * Provider id.
	 */
	public function id(): string {
		return 'WordPress';
	}

	/**
	 * Provider label.
	 */
	public function label(): string {
		return __( 'WordPress AI Client', 'wp-ai-agent' );
	}

	/**
	 * True on WordPress 7.0+ when AI support is enabled.
	 */
	public function is_available(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! function_exists( 'wp_supports_ai' ) || ! wp_supports_ai() ) {
			return false;
		}
		$builder = wp_ai_client_prompt( 'ping' );
		if ( is_object( $builder ) && method_exists( $builder, 'is_supported_for_text_generation' ) ) {
			return (bool) $builder->is_supported_for_text_generation();
		}
		return true;
	}

	/**
	 * Core connectors hold the key.
	 */
	public function requires_key(): bool {
		return false;
	}

	/**
	 * Preferences. Core picks the first connected model.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array {
		return array(
			array(
				'id'    => 'gpt-4o-mini',
				'label' => 'gpt-4o-mini',
			),
			array(
				'id'    => 'claude-sonnet-4-5',
				'label' => 'claude-sonnet-4-5',
			),
			array(
				'id'    => 'gemini-2.5-flash',
				'label' => 'gemini-2.5-flash',
			),
		);
	}

	/**
	 * One prompt through the core client, with function declarations when the SDK is present.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion {
		if ( ! $this->is_available() ) {
			throw new ProviderException( __( 'The WordPress AI Client is not available on this site.', 'wp-ai-agent' ) );
		}

		$model   = isset( $options['model'] ) ? (string) $options['model'] : '';
		$builder = wp_ai_client_prompt();

		$system = '';
		foreach ( $messages as $message ) {
			if ( 'system' === ( $message['role'] ?? '' ) ) {
				$system .= (string) ( $message['content'] ?? '' );
			}
		}
		if ( '' !== $system && method_exists( $builder, 'using_system_instruction' ) ) {
			$builder = $builder->using_system_instruction( $system );
		}
		if ( '' !== $model && method_exists( $builder, 'using_model_preference' ) ) {
			$builder = $builder->using_model_preference( $model );
		}
		if ( method_exists( $builder, 'using_max_tokens' ) ) {
			$builder = $builder->using_max_tokens( 4096 );
		}

		$declaration_class = 'WordPress\\AiClient\\Tools\\DTO\\FunctionDeclaration';
		if ( $tools && class_exists( $declaration_class ) && method_exists( $builder, 'using_function_declarations' ) ) {
			$declarations = array();
			foreach ( $tools as $tool ) {
				$fn             = isset( $tool['function'] ) && is_array( $tool['function'] ) ? $tool['function'] : array();
				$declarations[] = new $declaration_class(
					(string) ( $fn['name'] ?? '' ),
					(string) ( $fn['description'] ?? '' ),
					isset( $fn['parameters'] ) && is_array( $fn['parameters'] ) ? $fn['parameters'] : null
				);
			}
			$builder = $builder->using_function_declarations( ...$declarations );
			$builder = $this->attach_history( $builder, $messages );
		} else {
			$builder = $builder->with_text( $this->flatten_for_text( $messages ) );
		}

		if ( ! method_exists( $builder, 'generate_text_result' ) ) {
			throw new ProviderException( __( 'This WordPress AI Client build cannot generate text.', 'wp-ai-agent' ) );
		}

		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			throw new ProviderException( $result->get_error_message() );
		}

		return $this->completion_from_result( $result, $model );
	}

	/**
	 * Push prior turns onto the core builder.
	 *
	 * @param object                           $builder Prompt builder.
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return object
	 */
	private function attach_history( object $builder, array $messages ) {
		$message_class = 'WordPress\\AiClient\\Messages\\DTO\\Message';
		$part_class    = 'WordPress\\AiClient\\Messages\\DTO\\MessagePart';
		$role_class    = 'WordPress\\AiClient\\Messages\\Enums\\MessageRoleEnum';
		$call_class    = 'WordPress\\AiClient\\Tools\\DTO\\FunctionCall';
		$resp_class    = 'WordPress\\AiClient\\Tools\\DTO\\FunctionResponse';

		if ( ! class_exists( $message_class ) || ! class_exists( $part_class ) || ! class_exists( $role_class ) ) {
			return $builder->with_text( $this->flatten_for_text( $messages ) );
		}

		$history       = array();
		$current_text  = '';
		$current_resps = array();

		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? '' );
			if ( 'system' === $role ) {
				continue;
			}
			if ( 'user' === $role ) {
				if ( $current_text || $current_resps ) {
					$history       = array_merge( $history, $this->flush_current( $current_text, $current_resps, $message_class, $part_class, $role_class ) );
					$current_text  = '';
					$current_resps = array();
				}
				$current_text = (string) ( $message['content'] ?? '' );
				continue;
			}
			if ( 'assistant' === $role ) {
				if ( $current_text || $current_resps ) {
					$history       = array_merge( $history, $this->flush_current( $current_text, $current_resps, $message_class, $part_class, $role_class ) );
					$current_text  = '';
					$current_resps = array();
				}
				$parts = array();
				if ( '' !== (string) ( $message['content'] ?? '' ) ) {
					$parts[] = new $part_class( (string) $message['content'] );
				}
				if ( ! empty( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) && class_exists( $call_class ) ) {
					foreach ( $message['tool_calls'] as $call ) {
						if ( ! is_array( $call ) ) {
							continue;
						}
						$parts[] = new $part_class(
							new $call_class(
								(string) ( $call['id'] ?? '' ),
								(string) ( $call['name'] ?? '' ),
								is_array( $call['arguments'] ?? null ) ? $call['arguments'] : array()
							)
						);
					}
				}
				if ( $parts && method_exists( $role_class, 'model' ) ) {
					$history[] = new $message_class( $role_class::model(), $parts );
				}
				continue;
			}
			if ( 'tool' === $role && class_exists( $resp_class ) ) {
				$decoded         = json_decode( (string) ( $message['content'] ?? '' ), true );
				$current_resps[] = new $resp_class(
					(string) ( $message['tool_call_id'] ?? '' ),
					(string) ( $message['name'] ?? '' ),
					is_array( $decoded ) ? $decoded : array( 'result' => (string) ( $message['content'] ?? '' ) )
				);
			}
		}

		if ( $history && method_exists( $builder, 'with_history' ) ) {
			$builder = $builder->with_history( ...$history );
		}
		if ( '' !== $current_text && method_exists( $builder, 'with_text' ) ) {
			$builder = $builder->with_text( $current_text );
		}
		if ( $current_resps && method_exists( $builder, 'with_function_response' ) ) {
			foreach ( $current_resps as $response ) {
				$builder = $builder->with_function_response( $response );
			}
		}

		return $builder;
	}

	/**
	 * Turn a pending user turn into a history message.
	 *
	 * @param string             $text Text.
	 * @param array<int, object> $responses Function responses.
	 * @param string             $message_class Class name.
	 * @param string             $part_class Class name.
	 * @param string             $role_class Class name.
	 * @return array<int, object>
	 */
	private function flush_current( string $text, array $responses, string $message_class, string $part_class, string $role_class ): array {
		$parts = array();
		if ( '' !== $text ) {
			$parts[] = new $part_class( $text );
		}
		foreach ( $responses as $response ) {
			$parts[] = new $part_class( $response );
		}
		if ( ! $parts || ! method_exists( $role_class, 'user' ) ) {
			return array();
		}
		return array( new $message_class( $role_class::user(), $parts ) );
	}

	/**
	 * Plain-text transcript used when function declarations are missing.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 */
	private function flatten_for_text( array $messages ): string {
		$lines = array();
		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? '' );
			if ( 'system' === $role ) {
				continue;
			}
			$lines[] = strtoupper( $role ) . ': ' . (string) ( $message['content'] ?? '' );
		}
		$lines[] = 'Reply with assistant text, or a JSON object {"tool":"name","arguments":{}} when a tool is required.';
		return implode( "\n", $lines );
	}

	/**
	 * Normalize a GenerativeAiResult, including a JSON tool fallback.
	 *
	 * @param object $result Core result.
	 * @param string $requested_model Requested model.
	 */
	private function completion_from_result( object $result, string $requested_model ): Completion {
		$text  = method_exists( $result, 'toText' ) ? (string) $result->toText() : '';
		$calls = array();

		if ( method_exists( $result, 'toMessage' ) ) {
			$message = $result->toMessage();
			if ( is_object( $message ) && method_exists( $message, 'getParts' ) ) {
				foreach ( $message->getParts() as $part ) {
					if ( ! is_object( $part ) || ! method_exists( $part, 'getFunctionCall' ) ) {
						continue;
					}
					$call = $part->getFunctionCall();
					if ( ! is_object( $call ) ) {
						continue;
					}
					$args    = method_exists( $call, 'getArgs' ) ? $call->getArgs() : array();
					$calls[] = array(
						'id'        => method_exists( $call, 'getId' ) ? (string) $call->getId() : 'wpai_' . wp_generate_password( 6, false, false ),
						'name'      => method_exists( $call, 'getName' ) ? (string) $call->getName() : '',
						'arguments' => is_array( $args ) ? $args : array(),
					);
				}
			}
		}

		if ( ! $calls && preg_match( '/\{\s*"tool"\s*:\s*"([^"]+)"\s*,\s*"arguments"\s*:\s*(\{.*\})\s*\}/s', $text, $match ) ) {
			$args = json_decode( $match[2], true );
			if ( is_array( $args ) ) {
				$calls[] = array(
					'id'        => 'wpai_json_' . wp_generate_password( 6, false, false ),
					'name'      => $match[1],
					'arguments' => $args,
				);
				$text    = trim( str_replace( $match[0], '', $text ) );
			}
		}

		$prompt_tokens     = 0;
		$completion_tokens = 0;
		if ( method_exists( $result, 'getTokenUsage' ) ) {
			$usage = $result->getTokenUsage();
			if ( is_object( $usage ) ) {
				$prompt_tokens     = method_exists( $usage, 'getPromptTokens' ) ? (int) $usage->getPromptTokens() : 0;
				$completion_tokens = method_exists( $usage, 'getCompletionTokens' ) ? (int) $usage->getCompletionTokens() : 0;
			}
		}

		$model = $requested_model;
		if ( method_exists( $result, 'getModelMetadata' ) ) {
			$meta = $result->getModelMetadata();
			if ( is_object( $meta ) && method_exists( $meta, 'getId' ) ) {
				$model = (string) $meta->getId();
			}
		}

		return new Completion( $text, $calls, $prompt_tokens, $completion_tokens, $model );
	}
}
