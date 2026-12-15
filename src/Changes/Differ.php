<?php
/**
 * Line diffs that can be re-applied after an update.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified diff generator and applier. Large files fall back to a single whole-file hunk.
 */
class Differ {

	private const MAX_LINES = 500;

	/**
	 * Unified diff of two strings. Empty when they match.
	 *
	 * @param string $before Original.
	 * @param string $after Replacement.
	 * @param string $path Display path.
	 */
	public static function diff( string $before, string $after, string $path ): string {
		if ( $before === $after ) {
			return '';
		}

		$a   = self::split( $before );
		$b   = self::split( $after );
		$ops = self::ops( $a, $b );
		if ( null === $ops ) {
			return self::hunk( 1, count( $a ), 1, count( $b ), self::mark( $a, '-' ) . self::mark( $b, '+' ), $path, true );
		}

		return self::format( $ops, $path );
	}

	/**
	 * Apply a unified diff. Throws when context does not match.
	 *
	 * @param string $original Current file.
	 * @param string $diff Unified diff.
	 */
	public static function apply( string $original, string $diff ): string {
		if ( '' === $diff ) {
			return $original;
		}

		$lines  = self::split( $original );
		$had_nl = '' === $original || str_ends_with( $original, "\n" );
		$hunks  = self::parse( $diff );
		$delta  = 0;

		foreach ( $hunks as $hunk ) {
			$start = $hunk['old_start'] - 1 + $delta;
			if ( 0 === $hunk['old_start'] ) {
				$start = 0;
			}
			$cursor = $start;
			$insert = array();
			foreach ( $hunk['lines'] as $line ) {
				$prefix = substr( $line, 0, 1 );
				$text   = substr( $line, 1 );
				if ( ' ' === $prefix || '-' === $prefix ) {
					if ( ! array_key_exists( $cursor, $lines ) || $lines[ $cursor ] !== $text ) {
						throw new UserException( __( 'The patch no longer matches this file, so it was not re-applied.', 'wp-ai-agent' ) );
					}
					if ( ' ' === $prefix ) {
						$insert[] = $text;
					}
					++$cursor;
				} elseif ( '+' === $prefix ) {
					$insert[] = $text;
				}
			}
			$removed = $cursor - $start;
			array_splice( $lines, $start, $removed, $insert );
			$delta += count( $insert ) - $removed;
		}

		return self::join( $lines, $had_nl );
	}

	/**
	 * One occurrence of find is replaced.
	 *
	 * @param string $original File contents.
	 * @param string $find Exact snippet.
	 * @param string $replace Replacement.
	 */
	public static function replace_once( string $original, string $find, string $replace ): string {
		if ( '' === $find ) {
			throw new UserException( __( 'The text to replace cannot be empty.', 'wp-ai-agent' ) );
		}
		$count = substr_count( $original, $find );
		if ( 0 === $count ) {
			throw new UserException( __( 'That snippet was not found in the file.', 'wp-ai-agent' ) );
		}
		if ( 1 !== $count ) {
			throw new UserException( __( 'That snippet appears more than once. Include more surrounding lines so it is unique.', 'wp-ai-agent' ) );
		}
		$result = str_replace( $find, $replace, $original );
		return is_string( $result ) ? $result : $original;
	}

	/**
	 * @param array<int, string> $lines Lines.
	 * @param bool               $trailing_nl Whether to end with a newline.
	 */
	private static function join( array $lines, bool $trailing_nl ): string {
		if ( ! $lines ) {
			return '';
		}
		$text = implode( "\n", $lines );
		if ( $trailing_nl ) {
			$text .= "\n";
		}
		return $text;
	}

	/**
	 * @return array<int, string>
	 */
	private static function split( string $text ): array {
		if ( '' === $text ) {
			return array();
		}
		$lines = explode( "\n", $text );
		if ( str_ends_with( $text, "\n" ) ) {
			array_pop( $lines );
		}
		return $lines;
	}

	/**
	 * Longest-common-subsequence edit script, or null when the file is too big.
	 *
	 * @param array<int, string> $a Old lines.
	 * @param array<int, string> $b New lines.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	private static function ops( array $a, array $b ): ?array {
		$n = count( $a );
		$m = count( $b );
		if ( $n > self::MAX_LINES || $m > self::MAX_LINES ) {
			return null;
		}

		$dp = array();
		for ( $i = 0; $i <= $n; $i++ ) {
			$dp[ $i ] = array_fill( 0, $m + 1, 0 );
		}
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				if ( $a[ $i ] === $b[ $j ] ) {
					$dp[ $i ][ $j ] = $dp[ $i + 1 ][ $j + 1 ] + 1;
				} else {
					$dp[ $i ][ $j ] = max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
				}
			}
		}

		$ops = array();
		$i   = 0;
		$j   = 0;
		while ( $i < $n && $j < $m ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$ops[] = array( ' ', $a[ $i ] );
				++$i;
				++$j;
			} elseif ( $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) {
				$ops[] = array( '-', $a[ $i ] );
				++$i;
			} else {
				$ops[] = array( '+', $b[ $j ] );
				++$j;
			}
		}
		while ( $i < $n ) {
			$ops[] = array( '-', $a[ $i ] );
			++$i;
		}
		while ( $j < $m ) {
			$ops[] = array( '+', $b[ $j ] );
			++$j;
		}
		return $ops;
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $ops Edit script.
	 */
	private static function format( array $ops, string $path ): string {
		$groups         = array();
		$group          = array();
		$equals         = 0;
		$old            = 1;
		$new            = 1;
		$g_old          = 1;
		$g_new          = 1;
		$pending_equals = array();

		$flush = static function () use ( &$groups, &$group, &$pending_equals, &$g_old, &$g_new ): void {
			if ( $group ) {
				$context  = array_slice( $pending_equals, -3 );
				$groups[] = array( $g_old, $g_new, array_merge( $context, $group ) );
			}
			$group = array();
		};

		foreach ( $ops as $op ) {
			if ( ' ' === $op[0] ) {
				++$equals;
				$pending_equals[] = ' ' . $op[1];
				if ( $group && $equals > 6 ) {
					$flush();
					$pending_equals = array();
					$equals         = 0;
				}
				++$old;
				++$new;
				continue;
			}

			if ( ! $group ) {
				$context        = array_slice( $pending_equals, -3 );
				$g_old          = $old - count( $context );
				$g_new          = $new - count( $context );
				$group          = $context;
				$pending_equals = array();
			} else {
				$group          = array_merge( $group, $pending_equals );
				$pending_equals = array();
			}
			$equals  = 0;
			$group[] = $op[0] . $op[1];
			if ( '-' === $op[0] ) {
				++$old;
			} else {
				++$new;
			}
		}
		if ( $group ) {
			$group    = array_merge( $group, array_slice( $pending_equals, 0, 3 ) );
			$groups[] = array( $g_old, $g_new, $group );
		}

		$out = '';
		foreach ( $groups as $item ) {
			$old_start = max( 1, (int) $item[0] );
			$new_start = max( 1, (int) $item[1] );
			$old_count = 0;
			$new_count = 0;
			$body      = '';
			foreach ( $item[2] as $line ) {
				$body  .= $line . "\n";
				$prefix = substr( $line, 0, 1 );
				if ( ' ' === $prefix || '-' === $prefix ) {
					++$old_count;
				}
				if ( ' ' === $prefix || '+' === $prefix ) {
					++$new_count;
				}
			}
			if ( 0 === $old_count ) {
				$old_start = 0;
			}
			if ( 0 === $new_count ) {
				$new_start = 0;
			}
			$out .= self::hunk( $old_start, $old_count, $new_start, $new_count, $body, $path, '' === $out );
		}
		return $out;
	}

	/**
	 * @param array<int, string> $lines Lines.
	 */
	private static function mark( array $lines, string $prefix ): string {
		$body = '';
		foreach ( $lines as $line ) {
			$body .= $prefix . $line . "\n";
		}
		return $body;
	}

	private static function hunk( int $old_start, int $old_count, int $new_start, int $new_count, string $body, string $path, bool $header ): string {
		$out = '';
		if ( $header ) {
			$out .= "--- a/{$path}\n+++ b/{$path}\n";
		}
		$out .= "@@ -{$old_start},{$old_count} +{$new_start},{$new_count} @@\n" . $body;
		return $out;
	}

	/**
	 * @return array<int, array{old_start: int, lines: array<int, string>}>
	 */
	private static function parse( string $diff ): array {
		$hunks   = array();
		$current = null;
		foreach ( preg_split( "/\n/", $diff ) as $line ) {
			if ( str_starts_with( $line, '---' ) || str_starts_with( $line, '+++' ) ) {
				continue;
			}
			if ( preg_match( '/^@@ -(\d+)(?:,(\d+))? \+\d+(?:,\d+)? @@/', $line, $m ) ) {
				if ( null !== $current ) {
					$hunks[] = $current;
				}
				$current = array(
					'old_start' => (int) $m[1],
					'old_count' => '' !== ( $m[2] ?? '' ) ? (int) $m[2] : 1,
					'lines'     => array(),
				);
				continue;
			}
			if ( null === $current || '' === $line ) {
				continue;
			}
			$prefix = substr( $line, 0, 1 );
			if ( ' ' === $prefix || '+' === $prefix || '-' === $prefix ) {
				$current['lines'][] = $line;
			}
		}
		if ( null !== $current ) {
			$hunks[] = $current;
		}
		if ( ! $hunks ) {
			throw new UserException( __( 'The patch could not be read.', 'wp-ai-agent' ) );
		}
		return $hunks;
	}
}
