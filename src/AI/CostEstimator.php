<?php
/**
 * Rough token cost estimates.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Published list prices drift. These figures are estimates for the usage log, not invoices.
 */
class CostEstimator {

	/**
	 * USD per million tokens, input then output.
	 *
	 * @var array<string, array{0: float, 1: float}>
	 */
	private const RATES = array(
		'gpt-4o-mini'       => array( 0.15, 0.60 ),
		'gpt-4o'            => array( 2.50, 10.00 ),
		'gpt-4.1-mini'      => array( 0.40, 1.60 ),
		'gpt-4.1'           => array( 2.00, 8.00 ),
		'o4-mini'           => array( 1.10, 4.40 ),
		'claude-3-5-sonnet' => array( 3.00, 15.00 ),
		'claude-sonnet-4-5' => array( 3.00, 15.00 ),
		'claude-haiku-4-5'  => array( 1.00, 5.00 ),
		'gemini-2.0-flash'  => array( 0.10, 0.40 ),
		'gemini-2.5-flash'  => array( 0.15, 0.60 ),
		'gemini-2.5-pro'    => array( 1.25, 10.00 ),
	);

	/**
	 * Estimate USD cost.
	 *
	 * @param string $model Model id.
	 * @param int    $prompt_tokens Prompt tokens.
	 * @param int    $completion_tokens Completion tokens.
	 */
	public function estimate( string $model, int $prompt_tokens, int $completion_tokens ): float {
		$rates = array( 1.0, 3.0 );
		foreach ( self::RATES as $name => $pair ) {
			if ( str_contains( $model, $name ) ) {
				$rates = $pair;
				break;
			}
		}

		$input  = ( $prompt_tokens / 1000000 ) * $rates[0];
		$output = ( $completion_tokens / 1000000 ) * $rates[1];
		return round( $input + $output, 6 );
	}
}
