<?php
/**
 * Encrypt provider API keys at rest.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Encryption;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AES-GCM or libsodium secretbox, keyed from WordPress salts.
 */
class KeyVault {

	/**
	 * Encrypt a secret. Empty input stays empty.
	 *
	 * @param string $plain Secret.
	 */
	public function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}

		$key = $this->key();

		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
			return 'sodium:' . base64_encode( $nonce . $cipher );
		}

		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher || '' === $tag ) {
			throw new \RuntimeException( 'Could not encrypt the API key.' );
		}

		return 'gcm:' . base64_encode( $iv ) . ':' . base64_encode( $tag ) . ':' . base64_encode( $cipher );
	}

	/**
	 * Decrypt a payload from encrypt().
	 *
	 * @param string $payload Stored value.
	 */
	public function decrypt( string $payload ): string {
		if ( '' === $payload ) {
			return '';
		}

		$key = $this->key();

		if ( str_starts_with( $payload, 'sodium:' ) ) {
			$raw = base64_decode( substr( $payload, 7 ), true );
			if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 1 ) {
				throw new \RuntimeException( 'Could not decrypt the API key.' );
			}
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			if ( false === $plain ) {
				throw new \RuntimeException( 'Could not decrypt the API key.' );
			}
			return $plain;
		}

		if ( ! str_starts_with( $payload, 'gcm:' ) ) {
			throw new \RuntimeException( 'Could not decrypt the API key.' );
		}

		$parts = explode( ':', substr( $payload, 4 ) );
		if ( 3 !== count( $parts ) ) {
			throw new \RuntimeException( 'Could not decrypt the API key.' );
		}

		$iv     = base64_decode( $parts[0], true );
		$tag    = base64_decode( $parts[1], true );
		$cipher = base64_decode( $parts[2], true );
		if ( false === $iv || false === $tag || false === $cipher ) {
			throw new \RuntimeException( 'Could not decrypt the API key.' );
		}

		$plain = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $plain ) {
			throw new \RuntimeException( 'Could not decrypt the API key.' );
		}

		return $plain;
	}

	/**
	 * 32-byte key derived from WordPress salts. The salt is not stored by this plugin.
	 */
	private function key(): string {
		$material = wp_salt( 'auth' ) . '|wp-ai-agent-vault-v1|' . wp_salt( 'secure_auth' );
		return hash( 'sha256', $material, true );
	}
}
