<?php
/**
 * Server-side gating hooks: AJAX and admin notices.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks premium AJAX actions and tells administrators when premium is paused.
 *
 * The site front end is never affected, and nothing is deleted when locked.
 */
final class Gate {

	/**
	 * Hooks.
	 */
	public function hooks(): void {
		add_action( 'admin_init', array( $this, 'ajax_guard' ), 1 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Whether an AJAX action must be refused right now.
	 *
	 * @param string $action AJAX action.
	 */
	public static function ajax_blocked( string $action ): bool {
		if ( ! str_starts_with( $action, 'wpaa_' ) || str_starts_with( $action, 'wpaa_license_' ) ) {
			return false;
		}
		return ! Access::premium();
	}

	/**
	 * Refuse premium AJAX actions before their handlers run.
	 */
	public function ajax_guard(): void {
		if ( ! wp_doing_ajax() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads the action name to decide whether to refuse.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		if ( self::ajax_blocked( $action ) ) {
			wp_send_json_error(
				array(
					'code'        => 'wpaa_premium_required',
					'message'     => Access::locked_message(),
					'upgrade_url' => Access::upgrade_url(),
				),
				403
			);
		}
	}

	/**
	 * Locked: on every admin screen. Trial: on the plugin screens only.
	 */
	public function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = Access::state();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$page      = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$on_plugin = in_array( $page, array( 'wp-ai-agent', 'wp-ai-agent-license' ), true );

		if ( ! $state['premium'] ) {
			if ( 'wp-ai-agent-license' === $page ) {
				return; // The license screen explains the state itself.
			}
			$reason = $state['license']['has_key']
				? __( 'Your WP AI Agent license is not active.', 'wp-ai-agent' )
				: __( 'Your WP AI Agent trial has ended.', 'wp-ai-agent' );
			echo '<div class="notice notice-warning"><p><strong>' . esc_html( $reason ) . '</strong> ';
			echo esc_html__( 'Premium features are paused. Your site and your data are untouched, and the safety guard keeps protecting earlier changes.', 'wp-ai-agent' ) . ' ';
			echo '<a class="button button-primary" href="' . esc_url( Access::upgrade_url() ) . '">' . esc_html__( 'Upgrade', 'wp-ai-agent' ) . '</a></p></div>';
			return;
		}

		if ( $on_plugin && ! $state['license']['valid'] && $state['trial']['active'] ) {
			echo '<div class="notice notice-info"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: days, 2: hours */
					__( 'Trial: %1$d days %2$d hours left.', 'wp-ai-agent' ),
					(int) $state['trial']['days_left'],
					(int) $state['trial']['hours_left']
				)
			);
			echo ' <a href="' . esc_url( Access::upgrade_url() ) . '">' . esc_html__( 'Upgrade', 'wp-ai-agent' ) . '</a></p></div>';
		}
	}
}
