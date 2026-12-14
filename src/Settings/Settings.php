<?php
/**
 * Plugin settings.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Settings;

use CodeSaucer\WpAiAgent\Encryption\KeyVault;
use CodeSaucer\WpAiAgent\Support\UrlGuard;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provider choice, model, and encrypted keys.
 */
class Settings {

	public const OPTION = 'wpaa_settings';

	/**
	 * Provider ids the settings screen can store.
	 *
	 * @return array<int, string>
	 */
	public static function provider_ids(): array {
		return array( 'openai', 'anthropic', 'gemini', 'openrouter', 'custom', 'wordpress', 'stub' );
	}

	/**
	 * Stored settings with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$defaults = array(
			'provider'        => self::stub_allowed() ? 'stub' : 'openai',
			'model'           => 'gpt-4o-mini',
			'custom_base_url' => '',
			'debug_mode'      => false,
			'chat_language'   => 'auto',
			'health_paths'    => array(),
			'github_repo'     => '',
			'keys'            => array(),
		);

		$settings         = array_merge( $defaults, $stored );
		$settings['keys'] = is_array( $settings['keys'] ) ? $settings['keys'] : array();
		return $settings;
	}

	/**
	 * Whether the dev stub provider may be selected.
	 */
	public static function stub_allowed(): bool {
		return defined( 'WP_AI_AGENT_STUB_PROVIDER' )
			&& WP_AI_AGENT_STUB_PROVIDER
			&& defined( 'WP_DEBUG' )
			&& WP_DEBUG;
	}

	/**
	 * Active provider id.
	 */
	public static function provider(): string {
		$provider = (string) self::all()['provider'];
		if ( ! in_array( $provider, self::provider_ids(), true ) ) {
			return 'openai';
		}
		if ( 'stub' === $provider && ! self::stub_allowed() ) {
			return 'openai';
		}
		return $provider;
	}

	/**
	 * Selected model id.
	 */
	public static function model(): string {
		$model = (string) self::all()['model'];
		if ( ! preg_match( '/^[A-Za-z0-9_.:\\/-]{1,120}$/', $model ) ) {
			return 'gpt-4o-mini';
		}
		return $model;
	}

	/**
	 * Custom OpenAI-compatible base URL, without a trailing slash.
	 */
	public static function custom_base_url(): string {
		$url = rtrim( trim( (string) self::all()['custom_base_url'] ), '/' );
		// Re-check on use: a value stored by an older version, or a host whose DNS
		// now points at a metadata address, must not be requested.
		if ( '' === $url || ! UrlGuard::endpoint_allowed( $url ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Whether AI Debug mode is on.
	 */
	public static function debug_mode(): bool {
		return (bool) self::all()['debug_mode'];
	}

	/**
	 * Chat language: auto, en, or bn.
	 */
	public static function chat_language(): string {
		$lang = (string) ( self::all()['chat_language'] ?? 'auto' );
		return in_array( $lang, array( 'auto', 'en', 'bn' ), true ) ? $lang : 'auto';
	}

	/**
	 * Extra health-check URLs.
	 *
	 * @return array<int, string>
	 */
	public static function health_paths(): array {
		$paths = self::all()['health_paths'] ?? array();
		if ( ! is_array( $paths ) ) {
			return array();
		}
		$out = array();
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && '' !== $path ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/**
	 * GitHub repository as owner/name.
	 */
	public static function github_repo(): string {
		return (string) ( self::all()['github_repo'] ?? '' );
	}

	/**
	 * Decrypted key for a provider. Empty when unset.
	 *
	 * @param string $provider Provider id.
	 */
	public static function api_key( string $provider ): string {
		$keys   = self::all()['keys'];
		$stored = isset( $keys[ $provider ] ) ? (string) $keys[ $provider ] : '';
		if ( '' === $stored ) {
			return '';
		}
		try {
			return ( new KeyVault() )->decrypt( $stored );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Whether a key is stored for the provider.
	 *
	 * @param string $provider Provider id.
	 */
	public static function has_key( string $provider ): bool {
		$keys = self::all()['keys'];
		return isset( $keys[ $provider ] ) && '' !== (string) $keys[ $provider ];
	}

	/**
	 * Persist a settings update. An empty api_key keeps the stored key.
	 *
	 * @param array<string, mixed> $input Request fields.
	 */
	public static function update( array $input ): void {
		$current  = self::all();
		$provider = isset( $input['provider'] ) ? sanitize_key( (string) $input['provider'] ) : self::provider();
		if ( ! in_array( $provider, self::provider_ids(), true ) ) {
			throw new UserException( __( 'Choose a supported AI provider.', 'wp-ai-agent' ) );
		}
		if ( 'stub' === $provider && ! self::stub_allowed() ) {
			throw new UserException( __( 'The stub provider is only available in debug setups.', 'wp-ai-agent' ) );
		}

		$model = isset( $input['model'] ) ? (string) $input['model'] : (string) $current['model'];
		$model = trim( $model );
		if ( ! preg_match( '/^[A-Za-z0-9_.:\\/-]{1,120}$/', $model ) ) {
			throw new UserException( __( 'Enter a model id using letters, numbers, and . _ : / -', 'wp-ai-agent' ) );
		}

		if ( isset( $input['custom_base_url'] ) ) {
			// Validate the raw input. esc_url_raw() would turn "not a url" into http://not%20a%20url.
			$base = UrlGuard::validate_endpoint( (string) $input['custom_base_url'] );
			$base = '' === $base ? '' : esc_url_raw( $base, array( 'http', 'https' ) );
		} else {
			$base = (string) $current['custom_base_url'];
		}

		$keys = $current['keys'];
		if ( ! empty( $input['clear_api_key'] ) ) {
			unset( $keys[ $provider ] );
		} elseif ( isset( $input['api_key'] ) && '' !== trim( (string) $input['api_key'] ) ) {
			$keys[ $provider ] = ( new KeyVault() )->encrypt( trim( (string) $input['api_key'] ) );
		}

		$debug = array_key_exists( 'debug_mode', $input ) ? (bool) $input['debug_mode'] : (bool) $current['debug_mode'];
		$lang  = isset( $input['chat_language'] ) ? sanitize_key( (string) $input['chat_language'] ) : (string) ( $current['chat_language'] ?? 'auto' );
		if ( ! in_array( $lang, array( 'auto', 'en', 'bn' ), true ) ) {
			$lang = 'auto';
		}
		$repo = isset( $input['github_repo'] ) ? trim( (string) $input['github_repo'] ) : (string) ( $current['github_repo'] ?? '' );
		if ( '' !== $repo && ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			throw new UserException( __( 'The GitHub repository must look like owner/name.', 'wp-ai-agent' ) );
		}
		if ( isset( $input['github_token'] ) && '' !== trim( (string) $input['github_token'] ) ) {
			$keys['github'] = ( new KeyVault() )->encrypt( trim( (string) $input['github_token'] ) );
		}
		$paths = $current['health_paths'] ?? array();
		if ( isset( $input['health_paths'] ) ) {
			$raw   = is_array( $input['health_paths'] ) ? $input['health_paths'] : preg_split( '/\r\n|\r|\n/', (string) $input['health_paths'] );
			$paths     = array();
			$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			foreach ( (array) $raw as $path ) {
				$path = trim( (string) $path );
				if ( '' === $path ) {
					continue;
				}
				// Relative paths, or absolute URLs on this site's own host. Anything else throws.
				$path    = UrlGuard::validate_health_path( $path, $site_host );
				$paths[] = str_starts_with( $path, '/' ) ? $path : esc_url_raw( $path, array( 'http', 'https' ) );
			}
		}

		update_option(
			self::OPTION,
			array(
				'provider'        => $provider,
				'model'           => $model,
				'custom_base_url' => rtrim( $base, '/' ),
				'debug_mode'      => $debug,
				'chat_language'   => $lang,
				'health_paths'    => array_values( $paths ),
				'github_repo'     => $repo,
				'keys'            => $keys,
			),
			false
		);
	}

	/**
	 * Public view of settings. Never includes key material.
	 *
	 * @return array<string, mixed>
	 */
	public static function public_view(): array {
		$all = self::all();
		return array(
			'provider'        => self::provider(),
			'model'           => self::model(),
			'custom_base_url' => (string) $all['custom_base_url'],
			'debug_mode'       => self::debug_mode(),
			'has_key'          => self::has_key( self::provider() ),
			'stub_allowed'     => self::stub_allowed(),
			'chat_language'    => self::chat_language(),
			'health_paths'     => self::health_paths(),
			'github_repo'      => self::github_repo(),
			'has_github_token' => self::has_key( 'github' ),
		);
	}
}
