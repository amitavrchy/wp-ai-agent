<?php
/**
 * Pricing and licensing configuration.
 *
 * Edit this file to change plans, prices, the trial length, the checkout URL,
 * or the license server. Constants in wp-config.php override the URLs:
 *
 *   define( 'WP_AI_AGENT_CHECKOUT_URL', 'https://your-store.example/checkout' );
 *   define( 'WP_AI_AGENT_LICENSE_SERVER', 'https://licenses.example/wp-json/wpaa-license/v1' );
 *
 * The filter wp_ai_agent_pricing receives this array and can change it at runtime.
 *
 * @package WP_AI_Agent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	// ISO currency code shown next to prices.
	'currency'       => 'USD',
	'currency_sign'  => '$',

	// Free trial length in days. It starts the first time the plugin is activated on a domain.
	'trial_days'     => 3,

	// Days a previously valid license keeps working when the license server cannot be reached.
	'grace_days'     => 7,

	// Placeholder checkout page. Each plan button links here with ?plan=<id>&site=<domain>.
	'checkout_url'   => 'https://example.com/wp-ai-agent/checkout',

	// Where customers manage their license. Optional.
	'account_url'    => '',

	// Base URL of the license server REST API (see README, "License server API"). Empty = not configured.
	'license_server' => '',

	// Plans. Prices are per year. sites = 0 means unlimited.
	'plans'          => array(
		array(
			'id'       => 'personal',
			'name'     => 'Personal',
			'price'    => 49,
			'period'   => 'year',
			'sites'    => 1,
			'features' => array(
				'1 site',
				'All AI providers',
				'Safe apply with rollback',
				'1 year of updates and support',
			),
		),
		array(
			'id'        => 'pro',
			'name'      => 'Pro',
			'price'     => 99,
			'period'    => 'year',
			'sites'     => 5,
			'highlight' => true,
			'features'  => array(
				'5 sites',
				'Everything in Personal',
				'WooCommerce and Elementor tools',
				'GitHub export',
			),
		),
		array(
			'id'       => 'agency',
			'name'     => 'Agency',
			'price'    => 199,
			'period'   => 'year',
			'sites'    => 0,
			'features' => array(
				'Unlimited sites',
				'Everything in Pro',
				'Priority support',
			),
		),
	),
);
