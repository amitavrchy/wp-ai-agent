<?php
/**
 * Pricing and licensing configuration accessors.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads config/pricing.php, applies constants and filters.
 */
final class Config {

	/**
	 * Cached config.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $config = null;

	/**
	 * Full config array.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$config ) {
			$file   = WP_AI_AGENT_DIR . 'config/pricing.php';
			$loaded = is_readable( $file ) ? include $file : array();
			self::$config = is_array( $loaded ) ? $loaded : array();
		}
		/**
		 * Filters the pricing and licensing configuration.
		 *
		 * @param array<string, mixed> $config Config from config/pricing.php.
		 */
		$config = apply_filters( 'wp_ai_agent_pricing', self::$config );
		return is_array( $config ) ? $config : array();
	}

	/**
	 * Plans for the pricing page.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function plans(): array {
		$plans = self::all()['plans'] ?? array();
		return is_array( $plans ) ? array_values( array_filter( $plans, 'is_array' ) ) : array();
	}

	/**
	 * Trial length in days.
	 */
	public static function trial_days(): int {
		return max( 0, (int) ( self::all()['trial_days'] ?? 3 ) );
	}

	/**
	 * Grace period for unreachable license servers, in days.
	 */
	public static function grace_days(): int {
		return max( 0, (int) ( self::all()['grace_days'] ?? 7 ) );
	}

	/**
	 * Currency sign.
	 */
	public static function currency_sign(): string {
		return (string) ( self::all()['currency_sign'] ?? '$' );
	}

	/**
	 * Currency code.
	 */
	public static function currency(): string {
		return (string) ( self::all()['currency'] ?? 'USD' );
	}

	/**
	 * Checkout URL for a plan.
	 *
	 * @param string $plan Plan id.
	 */
	public static function checkout_url( string $plan = '' ): string {
		$url = defined( 'WP_AI_AGENT_CHECKOUT_URL' ) ? (string) WP_AI_AGENT_CHECKOUT_URL : (string) ( self::all()['checkout_url'] ?? '' );
		if ( '' === $url ) {
			return '';
		}
		$args = array( 'site' => self::site_host() );
		if ( '' !== $plan ) {
			$args['plan'] = sanitize_key( $plan );
		}
		return add_query_arg( $args, $url );
	}

	/**
	 * Account URL.
	 */
	public static function account_url(): string {
		return (string) ( self::all()['account_url'] ?? '' );
	}

	/**
	 * License server base URL, without a trailing slash. Empty when not configured.
	 */
	public static function license_server(): string {
		$url = defined( 'WP_AI_AGENT_LICENSE_SERVER' ) ? (string) WP_AI_AGENT_LICENSE_SERVER : (string) ( self::all()['license_server'] ?? '' );
		$url = trim( $url );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		return untrailingslashit( esc_url_raw( $url ) );
	}

	/**
	 * Mock licensing for local development. Never enable on a public site.
	 */
	public static function mock_mode(): bool {
		return defined( 'WP_AI_AGENT_LICENSE_MOCK' ) && WP_AI_AGENT_LICENSE_MOCK;
	}

	/**
	 * Site domain the trial and license are tied to. Lowercase, no www., no port.
	 */
	public static function site_host(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = strtolower( $host );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return '' === $host ? 'localhost' : $host;
	}

	/**
	 * Stable random id for this install. Survives uninstall, like the trial.
	 */
	public static function instance_id(): string {
		$id = (string) get_option( 'wpaa_instance_id', '' );
		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $id ) ) {
			$id = wp_generate_uuid4();
			update_option( 'wpaa_instance_id', $id, false );
		}
		return $id;
	}

	/**
	 * Identity sent to the license server.
	 *
	 * @return array<string, string>
	 */
	public static function site(): array {
		return array(
			'site_url'       => home_url(),
			'host'           => self::site_host(),
			'instance_id'    => self::instance_id(),
			'plugin_version' => defined( 'WP_AI_AGENT_VERSION' ) ? (string) WP_AI_AGENT_VERSION : '',
		);
	}

	/**
	 * Clear the cached config (tests).
	 */
	public static function reset(): void {
		self::$config = null;
	}
}
