<?php
/**
 * Stores third-party edits and re-applies them after updates.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\UserException;
use CodeSaucer\WpAiAgent\Log\AuditLog;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\Support\Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Patch rows survive plugin updates via upgrader_process_complete.
 */
class PatchManager {

	/**
	 * Register the upgrade hook.
	 */
	public function hooks(): void {
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade' ), 10, 2 );
	}

	/**
	 * Save a patch for a change set that has been applied.
	 *
	 * @param int                  $change_set_id Change set id.
	 * @param array<string, mixed> $operation Normalized replace operation.
	 */
	public function record( int $change_set_id, array $operation ): int {
		$id = Query::insert(
			'patches',
			array(
				'change_set_id' => $change_set_id,
				'target_type'   => (string) $operation['target_type'],
				'target'        => (string) $operation['target'],
				'relative_path' => (string) $operation['path'],
				'diff'          => (string) $operation['diff'],
				'status'        => 'applied',
				'last_error'    => '',
				'created_at'    => current_time( 'mysql', true ),
				'reapplied_at'  => '0000-00-00 00:00:00',
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$dir = Paths::data_dir() . '/patch-bases';
		wp_mkdir_p( $dir );
		if ( isset( $operation['base_contents'] ) ) {
			file_put_contents( $dir . '/' . $id . '.base', (string) $operation['base_contents'] );
		}
		if ( isset( $operation['contents'] ) ) {
			file_put_contents( $dir . '/' . $id . '.ours', (string) $operation['contents'] );
		}
		return $id;
	}

	/**
	 * Mark every patch from a change set.
	 *
	 * @param int    $change_set_id Change set id.
	 * @param string $status New status.
	 */
	public function mark_change_set( int $change_set_id, string $status ): void {
		Query::update(
			'patches',
			array( 'status' => $status ),
			array( 'change_set_id' => $change_set_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Re-apply after a plugin or theme update.
	 *
	 * Not license-gated: patches the administrator already approved must survive
	 * updates even after a trial or license ends, or the site could change behaviour.
	 *
	 * @param object|null          $upgrader Upgrader instance. Unused.
	 * @param array<string, mixed> $extra Hook data.
	 */
	public function on_upgrade( $upgrader, array $extra ): void {
		unset( $upgrader );
		$type   = (string) ( $extra['type'] ?? '' );
		$action = (string) ( $extra['action'] ?? '' );
		if ( 'update' !== $action || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}

		$targets = array();
		if ( 'plugin' === $type && ! empty( $extra['plugins'] ) && is_array( $extra['plugins'] ) ) {
			$targets = array_map( 'strval', $extra['plugins'] );
		}
		if ( 'theme' === $type && ! empty( $extra['themes'] ) && is_array( $extra['themes'] ) ) {
			$targets = array_map( 'strval', $extra['themes'] );
		}
		foreach ( $targets as $target ) {
			$this->reapply_for( $type, $target );
		}
	}

	/**
	 * Re-apply every live patch for a plugin basename or theme slug.
	 *
	 * @param string $type plugin or theme.
	 * @param string $target Basename or stylesheet.
	 * @return array<string, int>
	 */
	public function reapply_for( string $type, string $target ): array {
		$table = Database::table( 'patches' );
		$rows  = Query::all(
			"SELECT * FROM {$table} WHERE target_type = %s AND target = %s AND status = %s ORDER BY id ASC",
			$type,
			$target,
			'applied'
		);

		$ok     = 0;
		$failed = 0;
		foreach ( $rows as $row ) {
			$result = $this->reapply_row( $row );
			if ( $result ) {
				++$ok;
			} else {
				++$failed;
			}
		}
		return array(
			'applied' => $ok,
			'failed'  => $failed,
		);
	}

	/**
	 * Re-apply one row. Returns false when the context no longer matches.
	 *
	 * @param array<string, mixed> $row Patch row.
	 */
	private function reapply_row( array $row ): bool {
		try {
			$relative = Paths::relative( (string) $row['relative_path'] );
			$absolute = Paths::absolute( $relative );
			if ( ! is_file( $absolute ) ) {
				throw new UserException( __( 'The patched file is gone.', 'wp-ai-agent' ) );
			}
			$current = (string) file_get_contents( $absolute );
			try {
				$updated = Differ::apply( $current, (string) $row['diff'] );
			} catch ( UserException $diff_error ) {
				$base_file = Paths::data_dir() . '/patch-bases/' . (int) $row['id'] . '.base';
				$ours_file = Paths::data_dir() . '/patch-bases/' . (int) $row['id'] . '.ours';
				if ( ! is_readable( $base_file ) || ! is_readable( $ours_file ) ) {
					throw $diff_error;
				}
				$merged = ThreeWay::merge( (string) file_get_contents( $base_file ), (string) file_get_contents( $ours_file ), $current );
				if ( ! empty( $merged['conflict'] ) ) {
					throw new UserException( __( 'The patch conflicts with the updated file and was not applied.', 'wp-ai-agent' ) );
				}
				$updated = (string) $merged['content'];
			}
			if ( false === file_put_contents( $absolute, $updated ) ) {
				throw new UserException( __( 'The patched file could not be written.', 'wp-ai-agent' ) );
			}
			Paths::invalidate_file( $absolute );
			Query::update(
				'patches',
				array(
					'reapplied_at' => current_time( 'mysql', true ),
					'last_error'   => '',
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			AuditLog::record(
				get_current_user_id(),
				'patch.reapplied',
				sprintf(
					/* translators: %s: file path */
					__( 'Re-applied a stored patch to %s after an update.', 'wp-ai-agent' ),
					$relative
				),
				array(),
				(string) $row['id']
			);
			return true;
		} catch ( \Throwable $e ) {
			$status = str_contains( $e->getMessage(), 'conflicts' ) ? 'conflict' : 'failed';
			Query::update(
				'patches',
				array(
					'status'     => $status,
					'last_error' => $e->getMessage(),
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			AuditLog::record(
				get_current_user_id(),
				'patch.failed',
				sprintf(
					/* translators: 1: file path, 2: error */
					__( 'Could not re-apply the patch for %1$s. %2$s', 'wp-ai-agent' ),
					(string) $row['relative_path'],
					$e->getMessage()
				),
				array(),
				(string) $row['id']
			);
			return false;
		}
	}
}
