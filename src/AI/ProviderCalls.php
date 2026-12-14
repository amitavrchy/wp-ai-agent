<?php
/**
 * Runs a completion, streaming when the provider can.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Falls back to a buffered completion and emits that text in one piece.
 */
class ProviderCalls {

	/**
	 * @param ProviderInterface                $provider Provider.
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 * @param callable|null                    $on_text function(string $delta): void.
	 */
	public static function run( ProviderInterface $provider, array $messages, array $tools, array $options, ?callable $on_text = null ): Completion {
		if ( null !== $on_text && method_exists( $provider, 'complete_stream' ) ) {
			try {
				return $provider->complete_stream( $messages, $tools, $options, $on_text );
			} catch ( ProviderException $e ) {
				$completion = $provider->complete( $messages, $tools, $options );
				if ( '' !== $completion->text ) {
					$on_text( $completion->text );
				}
				return $completion;
			}
		}

		$completion = $provider->complete( $messages, $tools, $options );
		if ( null !== $on_text && '' !== $completion->text ) {
			$on_text( $completion->text );
		}
		return $completion;
	}
}
