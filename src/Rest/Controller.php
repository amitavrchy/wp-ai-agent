<?php
/**
 * REST API.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Rest;

use CodeSaucer\WpAiAgent\Agent\AgentLoop;
use CodeSaucer\WpAiAgent\AI\ProviderRegistry;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Debug\DebugCenter;
use CodeSaucer\WpAiAgent\Extensions\ExtensionPoints;
use CodeSaucer\WpAiAgent\Licensing\Access;
use CodeSaucer\WpAiAgent\Licensing\LicenseManager;
use CodeSaucer\WpAiAgent\Log\AuditLog;
use CodeSaucer\WpAiAgent\Log\UsageLog;
use CodeSaucer\WpAiAgent\Settings\Settings;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes under wp-ai-agent/v1. Every callback requires manage_options.
 * Cookie requests must also carry the wp_rest nonce, which core checks.
 */
class Controller {

	private const NS = 'wp-ai-agent/v1';

	/**
	 * Register routes.
	 */
	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Route table.
	 */
	public function register(): void {
		$read = array(
			'methods'             => 'GET',
			'permission_callback' => array( $this, 'can' ),
		);
		$post = array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'can' ),
		);

		register_rest_route( self::NS, '/bootstrap', array( $read + array( 'callback' => array( $this, 'bootstrap' ) ) ) );
		register_rest_route( self::NS, '/settings', array( $post + array( 'callback' => array( $this, 'save_settings' ) ) ) );
		register_rest_route( self::NS, '/models', array( $read + array( 'callback' => array( $this, 'models' ) ) ) );
		register_rest_route(
			self::NS,
			'/chat',
			array(
				$post + array( 'callback' => array( $this, 'chat' ) ),
				array(
					'methods'             => 'GET',
					'permission_callback' => array( $this, 'can' ),
					'callback'            => array( $this, 'transcript' ),
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => array( $this, 'can' ),
					'callback'            => array( $this, 'clear_chat' ),
				),
			)
		);
		register_rest_route( self::NS, '/chat/stream', array( $post + array( 'callback' => array( $this, 'chat_stream' ) ) ) );
		register_rest_route( self::NS, '/conflicts', array( $read + array( 'callback' => array( $this, 'conflicts' ) ) ) );
		register_rest_route( self::NS, '/conflicts/probe', array( $post + array( 'callback' => array( $this, 'conflict_probe' ) ) ) );
		register_rest_route( self::NS, '/scan', array( $read + array( 'callback' => array( $this, 'scan' ) ) ) );
		register_rest_route( self::NS, '/scan/fix-xmlrpc', array( $post + array( 'callback' => array( $this, 'scan_fix_xmlrpc' ) ) ) );
		register_rest_route( self::NS, '/explain', array( $post + array( 'callback' => array( $this, 'explain_code' ) ) ) );
		register_rest_route( self::NS, '/woo/report', array( $read + array( 'callback' => array( $this, 'woo_report' ) ) ) );
		register_rest_route( self::NS, '/woo/orders', array( $read + array( 'callback' => array( $this, 'woo_orders' ) ) ) );
		register_rest_route( self::NS, '/github/export', array( $post + array( 'callback' => array( $this, 'github_export' ) ) ) );
		register_rest_route( self::NS, '/changes', array( $read + array( 'callback' => array( $this, 'changes' ) ) ) );
		register_rest_route( self::NS, '/changes/undo', array( $post + array( 'callback' => array( $this, 'undo' ) ) ) );
		register_rest_route(
			self::NS,
			'/changes/(?P<id>\d+)',
			array( $read + array( 'callback' => array( $this, 'change' ) ) )
		);
		register_rest_route( self::NS, '/changes/(?P<id>\d+)/approve', array( $post + array( 'callback' => array( $this, 'approve' ) ) ) );
		register_rest_route( self::NS, '/changes/(?P<id>\d+)/reject', array( $post + array( 'callback' => array( $this, 'reject' ) ) ) );
		register_rest_route( self::NS, '/changes/(?P<id>\d+)/restore', array( $post + array( 'callback' => array( $this, 'restore' ) ) ) );
		register_rest_route( self::NS, '/audit', array( $read + array( 'callback' => array( $this, 'audit' ) ) ) );
		register_rest_route( self::NS, '/usage', array( $read + array( 'callback' => array( $this, 'usage' ) ) ) );
		register_rest_route( self::NS, '/debug', array( $read + array( 'callback' => array( $this, 'debug' ) ) ) );
		register_rest_route( self::NS, '/debug/client-error', array( $post + array( 'callback' => array( $this, 'client_error' ) ) ) );
		register_rest_route( self::NS, '/debug/explain', array( $post + array( 'callback' => array( $this, 'explain' ) ) ) );
		register_rest_route( self::NS, '/debug/propose-fix', array( $post + array( 'callback' => array( $this, 'propose_fix' ) ) ) );
		register_rest_route( self::NS, '/extensions', array( $read + array( 'callback' => array( $this, 'extensions' ) ) ) );

		// License routes: administrators only, never gated, so a locked site can upgrade.
		$admin_read = array(
			'methods'             => 'GET',
			'permission_callback' => array( $this, 'can_admin' ),
		);
		$admin_post = array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'can_admin' ),
		);
		register_rest_route( self::NS, '/license', array( $admin_read + array( 'callback' => array( $this, 'license' ) ) ) );
		register_rest_route(
			self::NS,
			'/license/activate',
			array(
				$admin_post + array(
					'callback' => array( $this, 'license_activate' ),
					'args'     => array(
						'license_key' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route( self::NS, '/license/deactivate', array( $admin_post + array( 'callback' => array( $this, 'license_deactivate' ) ) ) );
		register_rest_route( self::NS, '/license/check', array( $admin_post + array( 'callback' => array( $this, 'license_check' ) ) ) );
	}

	/**
	 * Administrators only, and premium (license or trial) for every feature route.
	 *
	 * @return bool|\WP_Error
	 */
	public function can() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( ! Access::premium() ) {
			return new \WP_Error(
				'wpaa_premium_required',
				Access::locked_message(),
				array(
					'status'      => 403,
					'upgrade_url' => Access::upgrade_url(),
				)
			);
		}
		return true;
	}

	/**
	 * Administrators only, not gated.
	 */
	public function can_admin(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Trial and license state.
	 */
	public function license(): \WP_REST_Response {
		return new \WP_REST_Response( Access::state() );
	}

	/**
	 * Activate a license key.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function license_activate( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				( new LicenseManager() )->activate( LicenseManager::sanitize_key( (string) $request->get_param( 'license_key' ) ) );
				AuditLog::record( get_current_user_id(), 'license.activated', __( 'A license key was activated.', 'wp-ai-agent' ) );
				return Access::state();
			}
		);
	}

	/**
	 * Deactivate the license on this site.
	 */
	public function license_deactivate(): \WP_REST_Response {
		return $this->guard(
			function () {
				( new LicenseManager() )->deactivate();
				AuditLog::record( get_current_user_id(), 'license.deactivated', __( 'The license key was deactivated.', 'wp-ai-agent' ) );
				return Access::state();
			}
		);
	}

	/**
	 * Re-check the license now.
	 */
	public function license_check(): \WP_REST_Response {
		return $this->guard(
			function () {
				( new LicenseManager() )->recheck();
				return Access::state();
			}
		);
	}

	/**
	 * Settings, providers, and installed plugins for the screen.
	 */
	public function bootstrap(): \WP_REST_Response {
		$registry = new ProviderRegistry();
		do_action( 'wp_ai_agent_register_providers', $registry );
		return new \WP_REST_Response(
			array(
				'settings'  => Settings::public_view(),
				'providers' => $registry->describe(),
				'plugins'   => $this->plugins(),
				'tagline'   => __( 'AI changes your WordPress site, but never breaks it.', 'wp-ai-agent' ),
			)
		);
	}

	/**
	 * Save settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save_settings( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				Settings::update( $request->get_json_params() ? $request->get_json_params() : $request->get_params() );
				AuditLog::record( get_current_user_id(), 'settings.updated', __( 'Settings were updated.', 'wp-ai-agent' ) );
				return array( 'settings' => Settings::public_view() );
			}
		);
	}

	/**
	 * Models for a provider.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function models( \WP_REST_Request $request ): \WP_REST_Response {
		$registry = new ProviderRegistry();
		$id       = sanitize_key( (string) $request->get_param( 'provider' ) );
		if ( '' === $id ) {
			$id = Settings::provider();
		}
		$provider = $registry->get( $id );
		$models   = $provider ? $provider->list_models() : array();
		return new \WP_REST_Response( array( 'models' => $models ) );
	}

	/**
	 * Send a chat message.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function chat( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				$params = $request->get_json_params();
				if ( ! is_array( $params ) ) {
					$params = $request->get_params();
				}
				$result = ( new AgentLoop() )->send(
					get_current_user_id(),
					sanitize_textarea_field( (string) ( $params['message'] ?? '' ) ),
					sanitize_text_field( (string) ( $params['preferred_plugin'] ?? '' ) )
				);
				return $result;
			}
		);
	}

	/**
	 * Current transcript.
	 */
	public function transcript(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'messages' => ( new AgentLoop() )->transcript( get_current_user_id() ),
			)
		);
	}

	/**
	 * Clear the chat session.
	 */
	public function clear_chat(): \WP_REST_Response {
		( new AgentLoop() )->clear( get_current_user_id() );
		return new \WP_REST_Response( array( 'cleared' => true ) );
	}

	/**
	 * Timeline.
	 */
	public function changes(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'changes' => ( new Pipeline() )->timeline() ) );
	}

	/**
	 * One change set.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function change( \WP_REST_Request $request ): \WP_REST_Response {
		$row = ( new Pipeline() )->get( (int) $request['id'], true );
		if ( ! $row ) {
			return new \WP_REST_Response( array( 'message' => __( 'That change set does not exist.', 'wp-ai-agent' ) ), 404 );
		}
		return new \WP_REST_Response( $row );
	}

	/**
	 * Approve.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function approve( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				$params = $request->get_json_params();
				$confirm = is_array( $params ) && ! empty( $params['confirm_rewrite'] );
				return ( new Pipeline() )->approve( (int) $request['id'], get_current_user_id(), $confirm );
			}
		);
	}

	/**
	 * Reject.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function reject( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				return ( new Pipeline() )->reject( (int) $request['id'], get_current_user_id() );
			}
		);
	}

	/**
	 * Restore the site to this change set.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function restore( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				return ( new Pipeline() )->restore_to( (int) $request['id'], get_current_user_id() );
			}
		);
	}

	/**
	 * Undo the newest applied change.
	 */
	public function undo(): \WP_REST_Response {
		return $this->guard(
			function () {
				return ( new Pipeline() )->undo_latest( get_current_user_id() );
			}
		);
	}

	/**
	 * Audit log.
	 */
	public function audit(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'audit' => AuditLog::recent() ) );
	}

	/**
	 * Token log.
	 */
	public function usage(): \WP_REST_Response {
		return new \WP_REST_Response( UsageLog::summary() );
	}

	/**
	 * Debug snapshot.
	 */
	public function debug(): \WP_REST_Response {
		return new \WP_REST_Response( ( new DebugCenter() )->snapshot() );
	}

	/**
	 * Browser error from the admin capture script.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function client_error( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Settings::debug_mode() ) {
			return new \WP_REST_Response( array( 'stored' => false ) );
		}
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}
		( new DebugCenter() )->capture_js(
			sanitize_text_field( (string) ( $params['message'] ?? '' ) ),
			esc_url_raw( (string) ( $params['source'] ?? '' ) ),
			(int) ( $params['line'] ?? 0 ),
			array(
				'stack' => sanitize_textarea_field( (string) ( $params['stack'] ?? '' ) ),
			)
		);
		return new \WP_REST_Response( array( 'stored' => true ) );
	}

	/**
	 * Explain one stored error.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function explain( \WP_REST_Request $request ): \WP_REST_Response {
		$params = $request->get_json_params();
		$id     = (int) ( is_array( $params ) ? ( $params['id'] ?? 0 ) : 0 );
		return new \WP_REST_Response( ( new DebugCenter() )->explain( $id ) );
	}

	/**
	 * Ask the agent to stage a fix. The fix still waits for approval.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function propose_fix( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				$params = $request->get_json_params();
				$id     = (int) ( is_array( $params ) ? ( $params['id'] ?? 0 ) : 0 );
				$info   = ( new DebugCenter() )->explain( $id );
				$prompt = sprintf(
					/* translators: 1: explanation, 2: raw error */
					__( 'Fix this error. %1$s Raw error: %2$s', 'wp-ai-agent' ),
					(string) ( $info['explanation'] ?? '' ),
					(string) ( $info['message'] ?? '' )
				);
				return ( new AgentLoop() )->send( get_current_user_id(), $prompt, '' );
			}
		);
	}

	/**
	 * Extension catalog.
	 */
	public function extensions(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'extensions' => ExtensionPoints::catalog() ) );
	}

	/**
	 * Stream a chat turn as server-sent events.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function chat_stream( \WP_REST_Request $request ): void {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}
		if ( ! Access::premium() ) {
			// The permission callback already refuses this; keep the stream path closed on its own too.
			wp_send_json(
				array(
					'code'    => 'wpaa_premium_required',
					'message' => Access::locked_message(),
					'data'    => array(
						'status'      => 403,
						'upgrade_url' => Access::upgrade_url(),
					),
				),
				403
			);
		}
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		header( 'Content-Type: text/event-stream; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Accel-Buffering: no' );
		$send = static function ( string $event, array $data ): void {
			echo 'event: ' . $event . "\n";
			echo 'data: ' . wp_json_encode( $data ) . "\n\n";
			flush();
		};
		try {
			$result = ( new \CodeSaucer\WpAiAgent\Agent\AgentLoop() )->send(
				get_current_user_id(),
				sanitize_textarea_field( (string) ( $params['message'] ?? '' ) ),
				sanitize_text_field( (string) ( $params['preferred_plugin'] ?? '' ) ),
				$send
			);
			$send( 'done', $result );
		} catch ( \CodeSaucer\WpAiAgent\UserException $e ) {
			$send( 'error', array( 'message' => $e->getMessage() ) );
		}
		exit;
	}

	/**
	 * Conflict report.
	 */
	public function conflicts(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'plugins' => ( new \CodeSaucer\WpAiAgent\Features\ConflictDetector() )->report() ) );
	}

	/**
	 * One-request plugin bisect.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function conflict_probe( \WP_REST_Request $request ): \WP_REST_Response {
		$params  = $request->get_json_params();
		$plugins = is_array( $params ) && isset( $params['plugins'] ) && is_array( $params['plugins'] ) ? $params['plugins'] : array();
		return new \WP_REST_Response( ( new \CodeSaucer\WpAiAgent\Features\ConflictDetector() )->probe( $plugins ) );
	}

	/**
	 * Speed and security scan.
	 */
	public function scan(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'findings' => ( new \CodeSaucer\WpAiAgent\Features\SiteScan() )->run() ) );
	}

	/**
	 * Stage a companion-plugin change that disables XML-RPC.
	 */
	public function scan_fix_xmlrpc(): \WP_REST_Response {
		return $this->guard(
			function () {
				\CodeSaucer\WpAiAgent\Decision\DecisionStore::remember(
					get_current_user_id(),
					array(
						'rung' => 'companion_hooks',
						'risk' => 3,
					)
				);
				return ( new \CodeSaucer\WpAiAgent\Changes\Pipeline() )->stage(
					get_current_user_id(),
					array(
						'title'      => __( 'Disable XML-RPC', 'wp-ai-agent' ),
						'summary'    => __( 'Turns XML-RPC off from the companion plugin.', 'wp-ai-agent' ),
						'rung'       => 'companion_hooks',
						'operations' => array(
							array(
								'type'     => 'write_file',
								'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
								'contents' => ( new \CodeSaucer\WpAiAgent\Features\SiteScan() )->xmlrpc_plugin(),
							),
							array(
								'type'   => 'activate_plugin',
								'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
							),
						),
					)
				);
			}
		);
	}

	/**
	 * Explain a plugin or file.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function explain_code( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				$params = $request->get_json_params();
				$target = is_array( $params ) ? (string) ( $params['target'] ?? '' ) : '';
				return ( new \CodeSaucer\WpAiAgent\Features\CodeExplainer() )->explain( $target );
			}
		);
	}

	/**
	 * WooCommerce sales report.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function woo_report( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				// Validated (today|week|month|year, empty = month) by WooHelper; anything else is a 400.
				$period = sanitize_text_field( (string) $request->get_param( 'period' ) );
				return ( new \CodeSaucer\WpAiAgent\Features\WooHelper() )->report( $period );
			}
		);
	}

	/**
	 * WooCommerce order lookup.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function woo_orders( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->guard(
			function () use ( $request ) {
				return array(
					'orders' => ( new \CodeSaucer\WpAiAgent\Features\WooHelper() )->orders( sanitize_text_field( (string) $request->get_param( 'search' ) ) ),
				);
			}
		);
	}

	/**
	 * Push the companion plugin to GitHub. The administrator must click the button.
	 */
	public function github_export(): \WP_REST_Response {
		return $this->guard(
			function () {
				return ( new \CodeSaucer\WpAiAgent\Features\GitHubExport() )->push();
			}
		);
	}

	/**
	 * Installed plugins for the picker.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$items = array();
		foreach ( get_plugins() as $file => $data ) {
			$items[] = array(
				'file'   => $file,
				'name'   => (string) ( $data['Name'] ?? $file ),
				'active' => is_plugin_active( $file ),
			);
		}
		return $items;
	}

	/**
	 * Convert a UserException into a REST error.
	 *
	 * @param callable $callback Work.
	 */
	private function guard( callable $callback ): \WP_REST_Response {
		try {
			$result = $callback();
			return new \WP_REST_Response( is_array( $result ) ? $result : array( 'ok' => true ) );
		} catch ( UserException $e ) {
			return new \WP_REST_Response(
				array( 'message' => $e->getMessage() ),
				400
			);
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				return new \WP_REST_Response( array( 'message' => $e->getMessage() ), 500 );
			}
			return new \WP_REST_Response(
				array( 'message' => __( 'Something went wrong while running that request.', 'wp-ai-agent' ) ),
				500
			);
		}
	}
}
