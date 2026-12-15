<?php
/**
 * Chat tools for the v2 features.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\Agent\ToolRegistry;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Decision\DecisionStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers tools that read the site or stage a change. None of them write directly.
 */
class FeatureTools {

	/**
	 * @param ToolRegistry $tools Registry.
	 */
	public static function register( ToolRegistry $tools ): void {
		$tools->register(
			'detect_conflicts',
			'Group recent PHP errors by the plugin that owns the file. Read-only.',
			array(
				'type'       => 'object',
				'properties' => array(),
			),
			static function (): array {
				return array(
					'ok'      => true,
					'plugins' => ( new ConflictDetector() )->report(),
				);
			}
		);

		$tools->register(
			'bisect_plugins',
			'Load the front page once with the named plugins skipped for that request only. Does not deactivate them.',
			array(
				'type'       => 'object',
				'properties' => array(
					'plugins' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
				'required'   => array( 'plugins' ),
			),
			static function ( array $args ): array {
				$plugins = isset( $args['plugins'] ) && is_array( $args['plugins'] ) ? $args['plugins'] : array();
				return array(
					'ok'     => true,
					'result' => ( new ConflictDetector() )->probe( $plugins ),
				);
			}
		);

		$tools->register(
			'scan_site',
			'Run the speed and security scan. Read-only. Fixes are staged separately.',
			array(
				'type'       => 'object',
				'properties' => array(),
			),
			static function (): array {
				return array(
					'ok'       => true,
					'findings' => ( new SiteScan() )->run(),
				);
			}
		);

		$tools->register(
			'explain_code',
			'Summarize a plugin basename or a plugins/ or themes/ file: hooks, REST routes, options, and tables.',
			array(
				'type'       => 'object',
				'properties' => array(
					'target' => array( 'type' => 'string' ),
				),
				'required'   => array( 'target' ),
			),
			static function ( array $args ): array {
				return array(
					'ok'          => true,
					'explanation' => ( new CodeExplainer() )->explain( (string) ( $args['target'] ?? '' ) ),
				);
			}
		);

		$tools->register(
			'woo_report',
			'Sales totals and best sellers for today, week, month, or year. Read-only.',
			array(
				'type'       => 'object',
				'properties' => array(
					'period' => array(
						'type' => 'string',
						'enum' => array( 'today', 'week', 'month', 'year' ),
					),
				),
			),
			static function ( array $args ): array {
				$period = (string) ( $args['period'] ?? 'month' );
				return array(
					'ok'     => true,
					'report' => ( new WooHelper() )->report( $period ),
				);
			}
		);

		$tools->register(
			'woo_orders',
			'Look up recent WooCommerce orders. Read-only.',
			array(
				'type'       => 'object',
				'properties' => array(
					'search' => array( 'type' => 'string' ),
				),
			),
			static function ( array $args ): array {
				return array(
					'ok'     => true,
					'orders' => ( new WooHelper() )->orders( (string) ( $args['search'] ?? '' ) ),
				);
			}
		);

		$tools->register(
			'woo_products',
			'Search WooCommerce products. Read-only.',
			array(
				'type'       => 'object',
				'properties' => array(
					'query' => array( 'type' => 'string' ),
				),
			),
			static function ( array $args ): array {
				return array(
					'ok'       => true,
					'products' => ( new WooHelper() )->products( (string) ( $args['query'] ?? '' ) ),
				);
			}
		);
	}
}
