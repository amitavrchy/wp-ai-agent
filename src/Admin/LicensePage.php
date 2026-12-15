<?php
/**
 * Pricing & License screen. Always available, even when premium is locked.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Admin;

use CodeSaucer\WpAiAgent\Licensing\Access;
use CodeSaucer\WpAiAgent\Licensing\Config;
use CodeSaucer\WpAiAgent\Licensing\LicenseManager;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-rendered plan cards, trial status, and the license key form.
 */
class LicensePage {

	public const SLUG = 'wp-ai-agent-license';

	/**
	 * Hooks.
	 */
	public function hooks(): void {
		add_action( 'admin_post_wpaa_license_activate', array( $this, 'handle_activate' ) );
		add_action( 'admin_post_wpaa_license_deactivate', array( $this, 'handle_deactivate' ) );
		add_action( 'admin_post_wpaa_license_check', array( $this, 'handle_check' ) );
	}

	/**
	 * Submenu under WP AI Agent. Called from AdminPage::menu().
	 */
	public function menu(): void {
		add_submenu_page(
			'wp-ai-agent',
			__( 'Pricing & License', 'wp-ai-agent' ),
			__( 'Pricing & License', 'wp-ai-agent' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Activate a key.
	 */
	public function handle_activate(): void {
		$this->authorize( 'wpaa_license_activate' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in authorize().
		$key = isset( $_POST['license_key'] ) ? LicenseManager::sanitize_key( wp_unslash( (string) $_POST['license_key'] ) ) : '';
		try {
			( new LicenseManager() )->activate( $key );
			$this->back( 'success', __( 'License activated. Premium features are on.', 'wp-ai-agent' ) );
		} catch ( UserException $e ) {
			$this->back( 'error', $e->getMessage() );
		}
	}

	/**
	 * Deactivate the key on this site.
	 */
	public function handle_deactivate(): void {
		$this->authorize( 'wpaa_license_deactivate' );
		( new LicenseManager() )->deactivate();
		$this->back( 'success', __( 'License deactivated on this site.', 'wp-ai-agent' ) );
	}

	/**
	 * Re-check the key now.
	 */
	public function handle_check(): void {
		$this->authorize( 'wpaa_license_check' );
		$state = ( new LicenseManager() )->recheck();
		$text  = (string) $state['label'];
		if ( '' !== (string) $state['message'] ) {
			$text .= ' ' . (string) $state['message'];
		}
		$this->back( $state['valid'] ? 'success' : 'warning', $text );
	}

	/**
	 * Render the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to use WP AI Agent.', 'wp-ai-agent' ) );
		}
		$state   = Access::state();
		$license = $state['license'];
		$trial   = $state['trial'];
		$sign    = Config::currency_sign();

		echo '<div class="wrap wpaa-license">';
		echo '<h1>' . esc_html__( 'Pricing & License', 'wp-ai-agent' ) . '</h1>';
		$this->flash();

		echo '<style>.wpaa-plans{display:flex;gap:16px;flex-wrap:wrap;margin:16px 0}.wpaa-plan{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:20px;flex:1 1 220px;max-width:320px}.wpaa-plan.is-highlight{border:2px solid #2271b1}.wpaa-plan .price{font-size:28px;font-weight:600;margin:8px 0}.wpaa-plan ul{list-style:disc;margin-left:18px}.wpaa-box{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:16px 20px;margin:16px 0;max-width:980px}</style>';

		// Status.
		echo '<div class="wpaa-box"><h2>' . esc_html__( 'Status', 'wp-ai-agent' ) . '</h2>';
		echo '<p><strong>' . esc_html__( 'Premium features:', 'wp-ai-agent' ) . '</strong> ';
		echo $state['premium'] ? esc_html__( 'On', 'wp-ai-agent' ) : esc_html__( 'Paused. Your site and data are untouched.', 'wp-ai-agent' );
		echo '</p>';

		echo '<p><strong>' . esc_html__( 'Trial:', 'wp-ai-agent' ) . '</strong> ';
		if ( $trial['tampered'] ) {
			echo esc_html__( 'Ended (the trial records were modified).', 'wp-ai-agent' );
		} elseif ( $trial['active'] ) {
			echo esc_html(
				sprintf(
					/* translators: 1: days, 2: hours, 3: date */
					__( '%1$d days %2$d hours left (ends %3$s).', 'wp-ai-agent' ),
					(int) $trial['days_left'],
					(int) $trial['hours_left'],
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $trial['ends_at'] )
				)
			);
		} else {
			echo esc_html(
				sprintf(
					/* translators: %s: date */
					__( 'Ended on %s.', 'wp-ai-agent' ),
					wp_date( get_option( 'date_format' ), (int) $trial['ends_at'] )
				)
			);
		}
		echo '</p>';

		echo '<p><strong>' . esc_html__( 'License:', 'wp-ai-agent' ) . '</strong> ' . esc_html( (string) $license['label'] );
		if ( '' !== (string) $license['key_masked'] ) {
			echo ' <code>' . esc_html( (string) $license['key_masked'] ) . '</code>';
		}
		if ( '' !== (string) $license['plan'] ) {
			echo ' — ' . esc_html( ucfirst( (string) $license['plan'] ) );
		}
		if ( (int) $license['expires_at'] > 0 ) {
			echo ' — ' . esc_html(
				sprintf(
					/* translators: %s: date */
					__( 'renews or expires %s', 'wp-ai-agent' ),
					wp_date( get_option( 'date_format' ), (int) $license['expires_at'] )
				)
			);
		}
		echo '</p>';
		if ( '' !== (string) $license['message'] && ! $license['valid'] ) {
			echo '<p><em>' . esc_html( (string) $license['message'] ) . '</em></p>';
		}
		if ( (int) $license['checked_at'] > 0 ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Last checked %s.', 'wp-ai-agent' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $license['checked_at'] )
				)
			) . '</p>';
		}
		if ( $state['mock'] ) {
			echo '<p class="description">' . esc_html__( 'Mock licensing is on (WP_AI_AGENT_LICENSE_MOCK). Use keys such as WPAA-MOCK-PRO-1234. Never enable this on a public site.', 'wp-ai-agent' ) . '</p>';
		}

		// Key form.
		$post_url = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $post_url ) . '" style="margin-top:12px">';
		wp_nonce_field( 'wpaa_license_activate' );
		echo '<input type="hidden" name="action" value="wpaa_license_activate" />';
		echo '<label for="wpaa-license-key"><strong>' . esc_html__( 'License key', 'wp-ai-agent' ) . '</strong></label><br />';
		echo '<input type="text" id="wpaa-license-key" name="license_key" class="regular-text" maxlength="100" autocomplete="off" pattern="[A-Za-z0-9_\-]+" /> ';
		submit_button( $license['has_key'] ? __( 'Replace key', 'wp-ai-agent' ) : __( 'Activate', 'wp-ai-agent' ), 'primary', 'submit', false );
		echo '</form>';

		if ( $license['has_key'] ) {
			echo '<div style="display:flex;gap:8px;margin:12px 0">';
			echo '<form method="post" action="' . esc_url( $post_url ) . '">';
			wp_nonce_field( 'wpaa_license_check' );
			echo '<input type="hidden" name="action" value="wpaa_license_check" />';
			submit_button( __( 'Check now', 'wp-ai-agent' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<form method="post" action="' . esc_url( $post_url ) . '">';
			wp_nonce_field( 'wpaa_license_deactivate' );
			echo '<input type="hidden" name="action" value="wpaa_license_deactivate" />';
			submit_button( __( 'Deactivate', 'wp-ai-agent' ), 'delete', 'submit', false );
			echo '</form>';
			echo '</div>';
		}
		$account = Config::account_url();
		if ( '' !== $account ) {
			echo '<p><a href="' . esc_url( $account ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Manage your license', 'wp-ai-agent' ) . '</a></p>';
		}
		echo '</div>';

		// Plans.
		echo '<h2>' . esc_html__( 'Plans', 'wp-ai-agent' ) . '</h2>';
		echo '<div class="wpaa-plans">';
		foreach ( Config::plans() as $plan ) {
			$id    = sanitize_key( (string) ( $plan['id'] ?? '' ) );
			$class = empty( $plan['highlight'] ) ? 'wpaa-plan' : 'wpaa-plan is-highlight';
			$sites = (int) ( $plan['sites'] ?? 0 );
			echo '<div class="' . esc_attr( $class ) . '">';
			echo '<h3>' . esc_html( (string) ( $plan['name'] ?? $id ) ) . '</h3>';
			echo '<div class="price">' . esc_html( $sign . number_format_i18n( (float) ( $plan['price'] ?? 0 ), 0 ) ) . ' <small>/ ' . esc_html( (string) ( $plan['period'] ?? 'year' ) ) . '</small></div>';
			echo '<p>' . esc_html(
				0 === $sites
					? __( 'Unlimited sites', 'wp-ai-agent' )
					/* translators: %d: number of sites */
					: sprintf( _n( '%d site', '%d sites', $sites, 'wp-ai-agent' ), $sites )
			) . '</p>';
			$features = isset( $plan['features'] ) && is_array( $plan['features'] ) ? $plan['features'] : array();
			if ( $features ) {
				echo '<ul>';
				foreach ( $features as $feature ) {
					echo '<li>' . esc_html( (string) $feature ) . '</li>';
				}
				echo '</ul>';
			}
			$checkout = Config::checkout_url( $id );
			if ( '' !== $checkout ) {
				echo '<p><a class="button ' . ( empty( $plan['highlight'] ) ? 'button-secondary' : 'button-primary' ) . '" href="' . esc_url( $checkout ) . '" target="_blank" rel="noopener">';
				echo esc_html(
					sprintf(
						/* translators: %s: plan name */
						__( 'Buy %s', 'wp-ai-agent' ),
						(string) ( $plan['name'] ?? $id )
					)
				);
				echo '</a></p>';
			}
			echo '</div>';
		}
		echo '</div>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: currency code */
				__( 'Prices in %s per year. After purchase you receive a license key by email; paste it above.', 'wp-ai-agent' ),
				Config::currency()
			)
		) . '</p>';
		echo '<p class="description">' . esc_html__( 'If the trial or license lapses, premium features pause, but your site keeps working, nothing is deleted, and the fatal-error guard, rollback markers, and patch re-apply after updates keep running.', 'wp-ai-agent' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Nonce and capability check for admin-post handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the WP AI Agent license.', 'wp-ai-agent' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to the screen with a notice.
	 *
	 * @param string $type success, warning, or error.
	 * @param string $message Text.
	 */
	private function back( string $type, string $message ): void {
		set_transient(
			'wpaa_license_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * One-time notice from the last action.
	 */
	private function flash(): void {
		$key    = 'wpaa_license_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice['type'] ?? '', array( 'success', 'warning', 'error' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) ( $notice['message'] ?? '' ) ) . '</p></div>';
	}
}
