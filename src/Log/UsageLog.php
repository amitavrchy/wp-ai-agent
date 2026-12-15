<?php
/**
 * Token and cost log.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Log;

use CodeSaucer\WpAiAgent\AI\CostEstimator;
use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Support\Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per model request.
 */
class UsageLog {

	/**
	 * Store a completed request.
	 *
	 * @param int    $user_id User id.
	 * @param string $provider Provider id.
	 * @param string $model Model id.
	 * @param int    $prompt_tokens Prompt tokens.
	 * @param int    $completion_tokens Completion tokens.
	 */
	public static function record( int $user_id, string $provider, string $model, int $prompt_tokens, int $completion_tokens, ?float $reported_cost = null ): float {
		$source = null !== $reported_cost ? 'provider' : 'estimate';
		$cost   = null !== $reported_cost ? round( $reported_cost, 6 ) : ( new CostEstimator() )->estimate( $model, $prompt_tokens, $completion_tokens );
		Query::insert(
			'usage',
			array(
				'user_id'           => $user_id,
				'provider'          => $provider,
				'model'             => $model,
				'prompt_tokens'     => max( 0, $prompt_tokens ),
				'completion_tokens' => max( 0, $completion_tokens ),
				'estimated_cost'    => $cost,
				'cost_source'       => $source,
				'created_at'        => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%d', '%f', '%s', '%s' )
		);
		return $cost;
	}

	/**
	 * Recent rows and a running total.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<string, mixed>
	 */
	public static function summary( int $limit = 20 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$table = Database::table( 'usage' );
		$rows  = Query::all( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit );
		$total = Query::row( "SELECT COALESCE(SUM(estimated_cost),0) AS cost, COALESCE(SUM(prompt_tokens),0) AS prompt_tokens, COALESCE(SUM(completion_tokens),0) AS completion_tokens FROM {$table}" );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'provider'          => (string) $row['provider'],
				'model'             => (string) $row['model'],
				'prompt_tokens'     => (int) $row['prompt_tokens'],
				'completion_tokens' => (int) $row['completion_tokens'],
				'estimated_cost'    => (float) $row['estimated_cost'],
				'cost_source'       => (string) ( $row['cost_source'] ?? 'estimate' ),
				'created_at'        => get_date_from_gmt( (string) $row['created_at'] ),
			);
		}
		return array(
			'items'  => $items,
			'totals' => array(
				'estimated_cost'    => isset( $total['cost'] ) ? (float) $total['cost'] : 0,
				'prompt_tokens'     => isset( $total['prompt_tokens'] ) ? (int) $total['prompt_tokens'] : 0,
				'completion_tokens' => isset( $total['completion_tokens'] ) ? (int) $total['completion_tokens'] : 0,
			),
			'note'   => __( 'When a provider reports a cost, that figure is stored. Otherwise the amount is an estimate from public list prices.', 'wp-ai-agent' ),
		);
	}
}
