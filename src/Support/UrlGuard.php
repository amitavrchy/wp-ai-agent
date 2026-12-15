<?php
/**
 * Validation for URLs the plugin will request from the server.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Support;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks cloud metadata, link-local, and malformed URLs. LAN and localhost stay
 * allowed for the custom endpoint, because local model servers (Ollama) live there.
 */
class UrlGuard {

	/**
	 * Host names that point at cloud instance metadata services.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_HOSTS = array(
		'metadata.google.internal',
		'metadata.goog',
		'metadata',
		'instance-data',
		'instance-data.ec2.internal',
	);

	/**
	 * Validate a custom OpenAI-compatible endpoint. Returns it without a trailing slash.
	 *
	 * @param string $raw Raw input, before any esc_url_raw().
	 * @throws UserException When the URL is malformed or points at a blocked address.
	 */
	public static function validate_endpoint( string $raw ): string {
		$url = trim( $raw );
		if ( '' === $url ) {
			return '';
		}
		$parts = self::parse( $url );
		if ( null === $parts ) {
			throw new UserException( __( 'The custom endpoint must be a valid http or https URL, such as http://localhost:11434/v1, with no spaces or user name.', 'wp-ai-agent' ) );
		}
		if ( self::host_blocked( $parts['host'] ) ) {
			throw new UserException( __( 'The custom endpoint points at a link-local or cloud metadata address. Those are blocked.', 'wp-ai-agent' ) );
		}
		return rtrim( $url, '/' );
	}

	/**
	 * Whether a stored endpoint is still allowed. Used before each request.
	 *
	 * @param string $url Stored URL.
	 */
	public static function endpoint_allowed( string $url ): bool {
		try {
			return '' !== self::validate_endpoint( $url );
		} catch ( UserException $e ) {
			return false;
		}
	}

	/**
	 * Validate one extra health-check entry.
	 *
	 * Relative paths ("/shop/") or absolute URLs on this site's own host only.
	 *
	 * @param string $raw Raw input.
	 * @param string $site_host Host of home_url().
	 * @throws UserException When the entry is not on this site.
	 */
	public static function validate_health_path( string $raw, string $site_host ): string {
		$path = trim( $raw );
		if ( str_starts_with( $path, '/' ) ) {
			if ( str_starts_with( $path, '//' ) || preg_match( '/[\s\x00-\x1f\x7f\\\\]/', $path ) ) {
				throw new UserException(
					sprintf(
						/* translators: %s: rejected path */
						__( 'The health-check path “%s” is not valid. Use a path on this site such as /shop/, with no spaces.', 'wp-ai-agent' ),
						esc_html( $path )
					)
				);
			}
			return $path;
		}
		$parts = self::parse( $path );
		if ( null === $parts || '' === $site_host || strtolower( rtrim( $parts['host'], '.' ) ) !== strtolower( $site_host ) ) {
			throw new UserException(
				sprintf(
					/* translators: 1: rejected URL, 2: this site's host */
					__( 'The health-check URL “%1$s” is not on this site. Use a path such as /shop/ or a URL on %2$s.', 'wp-ai-agent' ),
					esc_html( $path ),
					esc_html( $site_host )
				)
			);
		}
		return $path;
	}

	/**
	 * Strict parse of an http(s) URL.
	 *
	 * @param string $url URL.
	 * @return array{scheme: string, host: string, port: int}|null Null when invalid.
	 */
	public static function parse( string $url ): ?array {
		if ( '' === $url || preg_match( '/[\s\x00-\x1f\x7f\\\\]/', $url ) ) {
			return null;
		}
		// scheme://authority[/rest]. The authority may not contain credentials.
		if ( ! preg_match( '#^(https?)://([^/?\#]*)([/?\#].*)?$#i', $url, $m ) ) {
			return null;
		}
		$authority = $m[2];
		if ( '' === $authority || str_contains( $authority, '@' ) ) {
			return null;
		}
		$port = 0;
		if ( preg_match( '/^\[([0-9a-fA-F:.]+)\](?::(\d{1,5}))?$/', $authority, $a ) ) {
			$host = $a[1];
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			$port = isset( $a[2] ) ? (int) $a[2] : 0;
		} elseif ( preg_match( '/^([^:\[\]]+)(?::(\d{1,5}))?$/', $authority, $a ) ) {
			$host = $a[1];
			$port = isset( $a[2] ) ? (int) $a[2] : 0;
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && ! self::valid_hostname( $host ) ) {
				return null;
			}
		} else {
			return null;
		}
		if ( isset( $a[2] ) && ( $port < 1 || $port > 65535 ) ) {
			return null;
		}
		return array(
			'scheme' => strtolower( $m[1] ),
			'host'   => $host,
			'port'   => $port,
		);
	}

	/**
	 * Whether a host (name or IP) is link-local, metadata, or 0.0.0.0/8, or resolves to one.
	 *
	 * @param string $host Host without brackets.
	 */
	public static function host_blocked( string $host ): bool {
		$host = strtolower( rtrim( trim( $host, '[]' ), '.' ) );
		if ( '' === $host ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::ip_blocked( $host );
		}
		if ( in_array( $host, self::BLOCKED_HOSTS, true ) ) {
			return true;
		}
		$ips = gethostbynamel( $host );
		if ( is_array( $ips ) ) {
			foreach ( $ips as $ip ) {
				if ( self::ip_blocked( (string) $ip ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether an IP address is in a blocked range.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 */
	public static function ip_blocked( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return true;
		}
		if ( 16 === strlen( $packed ) ) {
			// IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d) addresses: check the IPv4 part.
			$prefix = substr( $packed, 0, 12 );
			$v4     = inet_ntop( substr( $packed, 12 ) );
			if ( false !== $v4 && str_repeat( "\0", 10 ) . "\xff\xff" === $prefix ) {
				return self::ip_blocked( $v4 );
			}
			if ( false !== $v4 && str_repeat( "\0", 12 ) === $prefix && ! in_array( $v4, array( '0.0.0.0', '0.0.0.1' ), true ) ) {
				return self::ip_blocked( $v4 );
			}
			$first = ord( $packed[0] );
			$second = ord( $packed[1] );
			// fe80::/10 link-local.
			if ( 0xfe === $first && 0x80 === ( $second & 0xc0 ) ) {
				return true;
			}
			// AWS IMDS over IPv6, and the unspecified address.
			return in_array( $packed, array( inet_pton( 'fd00:ec2::254' ), inet_pton( '::' ) ), true );
		}

		$long = (int) sprintf( '%u', ip2long( $ip ) );
		$ranges = array(
			array( '169.254.0.0', 16 ), // Link-local, includes 169.254.169.254 (AWS, GCP, Azure metadata).
			array( '0.0.0.0', 8 ),      // "This network"; 0.0.0.0 reaches localhost on some stacks.
			array( '100.100.100.200', 32 ), // Alibaba Cloud metadata.
		);
		foreach ( $ranges as $range ) {
			$base = (int) sprintf( '%u', ip2long( $range[0] ) );
			$mask = 32 === $range[1] ? 0xFFFFFFFF : ( ( 0xFFFFFFFF << ( 32 - $range[1] ) ) & 0xFFFFFFFF );
			if ( ( $long & $mask ) === ( $base & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * RFC 1123 host name. The last label may not be all digits or hex, which blocks
	 * alternate IPv4 spellings like 2852039166 or 0xa9.0xfe.0xa9.0xfe.
	 *
	 * @param string $host Host name.
	 */
	private static function valid_hostname( string $host ): bool {
		$host = rtrim( $host, '.' );
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}
		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $label ) ) {
				return false;
			}
		}
		$last = (string) end( $labels );
		return ! preg_match( '/^(?:\d+|0x[0-9a-f]*)$/i', $last );
	}
}
