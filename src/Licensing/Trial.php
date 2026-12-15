<?php
/**
 * Free trial, tied to the site's domain.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The trial starts the first time the plugin runs on a domain and is never reset.
 *
 * The start time is kept in three signed copies (an option keyed by host, a
 * second option with a hashed name, and a hidden file in uploads). The earliest
 * copy with a valid signature wins and missing copies are re-written. When copies
 * exist but none has a valid signature the trial counts as expired.
 *
 * Anyone with file and database access can still bypass a client-side trial.
 * Registering the trial with a license server (see README) makes the server's
 * start time authoritative.
 */
class Trial {

	public const OPTION        = 'wpaa_trial';
	public const SERVER_OPTION = 'wpaa_trial_server';

	/**
	 * Domain this trial belongs to.
	 *
	 * @var string
	 */
	private $host;

	/**
	 * Trial for a domain.
	 *
	 * @param string|null $host Domain. Defaults to Config::site_host(). Tests pass a fake host.
	 */
	public function __construct( ?string $host = null ) {
		$host       = null === $host ? Config::site_host() : strtolower( trim( $host ) );
		$this->host = '' === $host ? 'localhost' : $host;
	}

	/**
	 * Domain.
	 */
	public function host(): string {
		return $this->host;
	}

	/**
	 * Start the trial when no record exists, heal missing copies otherwise.
	 *
	 * @return int Effective start time, or 0 when the records were tampered with.
	 */
	public function ensure_started(): int {
		$copies  = $this->read_copies();
		$present = array_filter(
			$copies,
			static function ( $value ) {
				return null !== $value;
			}
		);

		if ( ! $present ) {
			$start = Clock::now();
			$this->write_all( $start, $copies );
			$this->sync_server();
			return $this->effective_start( $this->read_copies() );
		}

		return $this->effective_start( $copies, true );
	}

	/**
	 * Effective start, or 0 when tampered.
	 */
	public function start_time(): int {
		return $this->ensure_started();
	}

	/**
	 * End of the trial. 0 when tampered.
	 */
	public function ends_at(): int {
		$start = $this->start_time();
		return $start > 0 ? $start + Config::trial_days() * DAY_IN_SECONDS : 0;
	}

	/**
	 * Whether the trial is still running.
	 */
	public function is_active(): bool {
		return $this->remaining_seconds() > 0;
	}

	/**
	 * Seconds left. 0 when ended or tampered.
	 */
	public function remaining_seconds(): int {
		$ends = $this->ends_at();
		return $ends > 0 ? max( 0, $ends - Clock::now() ) : 0;
	}

	/**
	 * Copies exist but none of them carries a valid signature.
	 */
	public function tampered(): bool {
		$copies  = $this->read_copies();
		$present = array_filter(
			$copies,
			static function ( $value ) {
				return null !== $value;
			}
		);
		if ( ! $present ) {
			return false;
		}
		foreach ( $present as $value ) {
			if ( null !== $this->verify( (string) $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Register the trial with the license server and keep the earlier start.
	 * Network failures are ignored; the daily cron retries.
	 *
	 * @return bool True when the server answered.
	 */
	public function sync_server(): bool {
		$client = LicenseManager::client();
		if ( null === $client ) {
			return false;
		}
		$local = $this->effective_start( $this->read_copies() );
		if ( $local <= 0 ) {
			return false;
		}
		$site         = Config::site();
		$site['host'] = $this->host;
		try {
			$server = $client->register_trial( $site, $local );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( null === $server || $server <= 0 ) {
			return false;
		}
		$stored                = get_option( self::SERVER_OPTION, array() );
		$stored                = is_array( $stored ) ? $stored : array();
		$stored[ $this->host ] = $this->sign( $server );
		update_option( self::SERVER_OPTION, $stored, false );
		// Align the local copies with the earlier of the two starts.
		$this->effective_start( $this->read_copies(), true );
		return true;
	}

	/**
	 * Remove this host's records. Tests only.
	 */
	public function forget(): void {
		foreach ( array( self::OPTION, self::SERVER_OPTION ) as $name ) {
			$stored = get_option( $name, array() );
			if ( is_array( $stored ) && array_key_exists( $this->host, $stored ) ) {
				unset( $stored[ $this->host ] );
				update_option( $name, $stored, false );
			}
		}
		delete_option( $this->shadow_option() );
		$file = $this->file_path();
		if ( '' !== $file && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Signed value "<start>|<hmac>".
	 *
	 * @param int $start Unix start.
	 */
	public function sign( int $start ): string {
		return $start . '|' . hash_hmac( 'sha256', $start . '|' . $this->host, wp_salt( 'auth' ) . '|wpaa-trial' );
	}

	/**
	 * Name of the hashed option copy.
	 */
	public function shadow_option(): string {
		return '_wpaa_ts_' . $this->hash();
	}

	/**
	 * Path of the file copy, or '' when uploads is unavailable.
	 */
	public function file_path(): string {
		$uploads = wp_upload_dir( null, false );
		$base    = is_array( $uploads ) ? (string) ( $uploads['basedir'] ?? '' ) : '';
		return '' === $base ? '' : trailingslashit( $base ) . '.wpaa-' . $this->hash();
	}

	/**
	 * The three raw copies. null = missing.
	 *
	 * @return array{option: string|null, shadow: string|null, file: string|null}
	 */
	public function read_copies(): array {
		$stored = get_option( self::OPTION, array() );
		$option = is_array( $stored ) && isset( $stored[ $this->host ] ) && is_string( $stored[ $this->host ] ) ? $stored[ $this->host ] : null;

		$shadow = get_option( $this->shadow_option(), null );
		$shadow = is_string( $shadow ) && '' !== $shadow ? $shadow : null;

		$file     = $this->file_path();
		$contents = null;
		if ( '' !== $file && is_readable( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small local file.
			$raw      = file_get_contents( $file );
			$contents = false === $raw || '' === trim( $raw ) ? null : trim( $raw );
		}

		return array(
			'option' => $option,
			'shadow' => $shadow,
			'file'   => $contents,
		);
	}

	/**
	 * Earliest valid start among the copies and the server record.
	 *
	 * @param array<string, string|null> $copies Raw copies.
	 * @param bool                       $heal Re-write copies that are missing, invalid, or later.
	 */
	private function effective_start( array $copies, bool $heal = false ): int {
		$starts = array();
		foreach ( $copies as $value ) {
			if ( null !== $value ) {
				$start = $this->verify( $value );
				if ( null !== $start ) {
					$starts[] = $start;
				}
			}
		}
		if ( ! $starts ) {
			// Nothing valid: tampered (or nothing written yet). Never extend the trial.
			return 0;
		}
		$server = get_option( self::SERVER_OPTION, array() );
		if ( is_array( $server ) && isset( $server[ $this->host ] ) && is_string( $server[ $this->host ] ) ) {
			$server_start = $this->verify( $server[ $this->host ] );
			if ( null !== $server_start ) {
				$starts[] = $server_start;
			}
		}
		$start = min( $starts );
		if ( $heal ) {
			$this->write_all( $start, $copies );
		}
		return $start;
	}

	/**
	 * Write every copy that differs from the signed start.
	 *
	 * @param int                        $start Unix start.
	 * @param array<string, string|null> $copies Current copies.
	 */
	private function write_all( int $start, array $copies ): void {
		$signed = $this->sign( $start );

		if ( $copies['option'] !== $signed ) {
			$stored = get_option( self::OPTION, null );
			if ( null === $stored ) {
				add_option( self::OPTION, array( $this->host => $signed ), '', false );
			} else {
				$stored                = is_array( $stored ) ? $stored : array();
				$stored[ $this->host ] = $signed;
				update_option( self::OPTION, $stored, false );
			}
		}

		if ( $copies['shadow'] !== $signed ) {
			update_option( $this->shadow_option(), $signed, false );
		}

		if ( $copies['file'] !== $signed ) {
			$file = $this->file_path();
			if ( '' !== $file && wp_is_writable( dirname( $file ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- one small file in uploads.
				file_put_contents( $file, $signed, LOCK_EX );
			}
		}
	}

	/**
	 * Start time from a signed value, or null when the signature does not match.
	 *
	 * @param string $value "<start>|<hmac>".
	 */
	private function verify( string $value ): ?int {
		$parts = explode( '|', trim( $value ) );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$start = (int) $parts[0];
		if ( $start <= 0 ) {
			return null;
		}
		return hash_equals( $this->sign( $start ), $start . '|' . $parts[1] ) ? $start : null;
	}

	/**
	 * Hash used in the shadow option and the file name.
	 */
	private function hash(): string {
		return substr( hash( 'sha256', 'wpaa-trial|' . $this->host ), 0, 16 );
	}
}
