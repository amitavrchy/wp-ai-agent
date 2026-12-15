<?php
/**
 * Three-way merge for re-applying patches after an update.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Merges our edit with an upstream file when the hunks do not overlap.
 */
class ThreeWay {

	/**
	 * Merge ours and theirs against a common base.
	 *
	 * @param string $base Original file.
	 * @param string $ours File after our patch.
	 * @param string $theirs File after the upstream update.
	 * @return array{ok: bool, conflict: bool, content: string}
	 */
	public static function merge( string $base, string $ours, string $theirs ): array {
		if ( $theirs === $ours || $theirs === $base ) {
			return array(
				'ok'       => true,
				'conflict' => false,
				'content'  => $ours,
			);
		}

		$our_diff = Differ::diff( $base, $ours, 'file' );
		if ( '' === $our_diff ) {
			return array(
				'ok'       => true,
				'conflict' => false,
				'content'  => $theirs,
			);
		}

		if ( self::overlaps( $our_diff, Differ::diff( $base, $theirs, 'file' ) ) ) {
			return array(
				'ok'       => false,
				'conflict' => true,
				'content'  => $theirs,
			);
		}

		try {
			$merged = Differ::apply( $theirs, $our_diff );
		} catch ( \Throwable $e ) {
			return array(
				'ok'       => false,
				'conflict' => true,
				'content'  => $theirs,
			);
		}

		return array(
			'ok'       => true,
			'conflict' => false,
			'content'  => $merged,
		);
	}

	/**
	 * Whether two diffs touch the same original lines.
	 *
	 * @param string $left Diff against the base.
	 * @param string $right Diff against the base.
	 */
	private static function overlaps( string $left, string $right ): bool {
		if ( '' === $left || '' === $right ) {
			return false;
		}
		foreach ( self::spans( $left ) as $a ) {
			foreach ( self::spans( $right ) as $b ) {
				if ( $a['start'] <= $b['end'] && $b['start'] <= $a['end'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Inclusive original-line spans for each hunk.
	 *
	 * @param string $diff Unified diff.
	 * @return array<int, array{start: int, end: int}>
	 */
	private static function spans( string $diff ): array {
		$spans = array();
		$lines = preg_split( "/\n/", $diff );
		if ( ! is_array( $lines ) ) {
			return array();
		}
		$count = count( $lines );
		$i     = 0;
		while ( $i < $count ) {
			if ( ! preg_match( '/^@@ -(\d+)/', $lines[ $i ], $match ) ) {
				++$i;
				continue;
			}
			$old   = (int) $match[1];
			$start = null;
			$end   = null;
			++$i;
			while ( $i < $count && ! str_starts_with( $lines[ $i ], '@@' ) ) {
				$prefix = substr( $lines[ $i ], 0, 1 );
				if ( ' ' === $prefix || '-' === $prefix ) {
					if ( '-' === $prefix ) {
						$start = $start ?? $old;
						$end   = $old;
					}
					++$old;
				}
				++$i;
			}
			if ( null !== $start && null !== $end ) {
				$spans[] = array(
					'start' => $start,
					'end'   => $end,
				);
			}
		}
		return $spans;
	}
}
