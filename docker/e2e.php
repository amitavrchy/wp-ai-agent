<?php
/**
 * End-to-end exercise against the running Docker site.
 *
 * Run: wp eval-file wp-content/plugins/wp-ai-agent/docker/e2e.php
 *
 * @package WP_AI_Agent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$GLOBALS['wpaa_failures'] = 0;

/**
 * Print a check.
 *
 * @param string $name Label.
 * @param bool   $ok Pass or fail.
 * @param string $detail Extra text.
 */
function wpaa_e2e_check( string $name, bool $ok, string $detail = '' ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name;
	if ( '' !== $detail ) {
		echo ' — ' . $detail;
	}
	echo "\n";
	if ( ! $ok ) {
		++$GLOBALS['wpaa_failures'];
	}
}

/**
 * Call a REST route as the current administrator.
 *
 * @param string               $method HTTP method.
 * @param string               $route Route.
 * @param array<string, mixed> $body JSON body.
 */
function wpaa_e2e_rest( string $method, string $route, array $body = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route );
	if ( 'GET' === $method && $body ) {
		foreach ( $body as $key => $value ) {
			$request->set_param( (string) $key, $value );
		}
	}
	if ( $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
	}
	return rest_do_request( $request );
}

wp_set_current_user( 1 );

$active = is_plugin_active( 'wp-ai-agent/wp-ai-agent.php' );
wpaa_e2e_check( 'plugin active', $active );
if ( ! $active ) {
	exit( 1 );
}

$original_tagline = (string) get_option( 'blogdescription' );

$settings = wpaa_e2e_rest(
	'POST',
	'/wp-ai-agent/v1/settings',
	array(
		'provider'   => 'stub',
		'model'      => 'stub-1',
		'debug_mode' => true,
	)
);
wpaa_e2e_check( 'settings saved', 200 === $settings->get_status(), (string) $settings->get_status() );

$chat = wpaa_e2e_rest(
	'POST',
	'/wp-ai-agent/v1/chat',
	array( 'message' => 'add a custom checkout field in WooCommerce' )
);
$data = $chat->get_data();
$change = is_array( $data ) ? ( $data['change_set'] ?? null ) : null;
wpaa_e2e_check( 'chat staged checkout field', 200 === $chat->get_status() && is_array( $change ) && 'pending' === ( $change['status'] ?? '' ), is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : '' );

if ( is_array( $change ) ) {
	$approved = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/changes/' . (int) $change['id'] . '/approve' );
	$approved_data = $approved->get_data();
	wpaa_e2e_check(
		'checkout change applied',
		is_array( $approved_data ) && empty( $approved_data['rolled_back'] ) && 'applied' === ( $approved_data['status'] ?? '' ),
		is_array( $approved_data ) ? (string) ( $approved_data['message'] ?? $approved_data['error'] ?? '' ) : ''
	);
	$companion = WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/wp-ai-agent-custom.php';
	$source    = is_readable( $companion ) ? (string) file_get_contents( $companion ) : '';
	wpaa_e2e_check( 'companion contains checkout hook', str_contains( $source, 'woocommerce_checkout_fields' ) );
	$checkout_id = (int) $change['id'];
} else {
	$checkout_id = 0;
}

$tagline = wpaa_e2e_rest(
	'POST',
	'/wp-ai-agent/v1/chat',
	array( 'message' => 'change the site tagline to Checkout notes welcome' )
);
$tagline_data = $tagline->get_data();
$tagline_change = is_array( $tagline_data ) ? ( $tagline_data['change_set'] ?? null ) : null;
wpaa_e2e_check( 'tagline staged', is_array( $tagline_change ) && 'pending' === ( $tagline_change['status'] ?? '' ) );
if ( is_array( $tagline_change ) ) {
	$tagline_apply = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/changes/' . (int) $tagline_change['id'] . '/approve' );
	$tagline_body  = $tagline_apply->get_data();
	wpaa_e2e_check( 'tagline applied', is_array( $tagline_body ) && 'applied' === ( $tagline_body['status'] ?? '' ) );
	wpaa_e2e_check( 'tagline value', 'Checkout notes welcome' === get_option( 'blogdescription' ) );
	if ( $checkout_id ) {
		$restored = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/changes/' . $checkout_id . '/restore' );
		$restored_body = $restored->get_data();
		wpaa_e2e_check( 'timeline restore', is_array( $restored_body ) && ! empty( $restored_body['undone'] ) );
		wpaa_e2e_check( 'tagline restored', $original_tagline === (string) get_option( 'blogdescription' ), (string) get_option( 'blogdescription' ) );
	}
}

$fatal = wpaa_e2e_rest(
	'POST',
	'/wp-ai-agent/v1/chat',
	array( 'message' => 'introduce a fatal error so rollback can be tested' )
);
$fatal_data   = $fatal->get_data();
$fatal_change = is_array( $fatal_data ) ? ( $fatal_data['change_set'] ?? null ) : null;
wpaa_e2e_check( 'fatal change staged', is_array( $fatal_change ) );
if ( is_array( $fatal_change ) ) {
	$fatal_apply = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/changes/' . (int) $fatal_change['id'] . '/approve' );
	$fatal_body  = $fatal_apply->get_data();
	wpaa_e2e_check(
		'fatal change rolled back',
		is_array( $fatal_body ) && ! empty( $fatal_body['rolled_back'] ),
		is_array( $fatal_body ) ? (string) ( $fatal_body['message'] ?? '' ) : ''
	);
	$companion = WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/wp-ai-agent-custom.php';
	$source    = is_readable( $companion ) ? (string) file_get_contents( $companion ) : '';
	wpaa_e2e_check( 'checkout hook survived rollback', str_contains( $source, 'woocommerce_checkout_fields' ) );
	wpaa_e2e_check( 'fatal call removed', ! str_contains( $source, 'wpaa_rollback_probe_undefined' ) );
}

$audit = wpaa_e2e_rest( 'GET', '/wp-ai-agent/v1/audit' );
$audit_body = $audit->get_data();
wpaa_e2e_check( 'audit log', is_array( $audit_body ) && ! empty( $audit_body['audit'] ) );

error_log( 'PHP Fatal error: Call to undefined function wpaa_e2e_demo() in ' . WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/wp-ai-agent-custom.php on line 12' );
( new \CodeSaucer\WpAiAgent\Debug\DebugCenter() )->capture_js( 'e2e console error', WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/admin.js', 4, array() );
$debug = wpaa_e2e_rest( 'GET', '/wp-ai-agent/v1/debug' );
$debug_body = $debug->get_data();
$errors = is_array( $debug_body ) ? ( $debug_body['errors'] ?? array() ) : array();
$agent_error = null;
foreach ( $errors as $error ) {
	if ( ! empty( $error['agent_origin'] ) ) {
		$agent_error = $error;
		break;
	}
}
wpaa_e2e_check( 'debug captured an agent error', is_array( $agent_error ) );
if ( is_array( $agent_error ) ) {
	$explained = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/debug/explain', array( 'id' => (int) $agent_error['id'] ) );
	$explained_body = $explained->get_data();
	$text = is_array( $explained_body ) ? (string) ( $explained_body['explanation'] ?? '' ) : '';
	wpaa_e2e_check( 'plain-language explanation', str_contains( $text, 'WP AI Agent generated' ) && strlen( $text ) > 40, $text );
}

$scan = wpaa_e2e_rest( 'GET', '/wp-ai-agent/v1/scan' );
$scan_body = $scan->get_data();
wpaa_e2e_check( 'scan findings', is_array( $scan_body ) && ! empty( $scan_body['findings'] ) );

$explain = wpaa_e2e_rest( 'POST', '/wp-ai-agent/v1/explain', array( 'target' => 'woocommerce/woocommerce.php' ) );
$explain_body = $explain->get_data();
wpaa_e2e_check( 'explain woocommerce', is_array( $explain_body ) && ! empty( $explain_body['hooks'] ) );

$woo = wpaa_e2e_rest( 'GET', '/wp-ai-agent/v1/woo/report' );
$woo_body = $woo->get_data();
wpaa_e2e_check( 'woo report', is_array( $woo_body ) && array_key_exists( 'revenue', $woo_body ) );

$usage = wpaa_e2e_rest( 'GET', '/wp-ai-agent/v1/usage' );
$usage_body = $usage->get_data();
wpaa_e2e_check( 'usage log', is_array( $usage_body ) && isset( $usage_body['totals'] ) );

echo "\n" . ( $GLOBALS['wpaa_failures'] ? $GLOBALS['wpaa_failures'] . " failed\n" : "All checks passed\n" );
exit( $GLOBALS['wpaa_failures'] ? 1 : 0 );
