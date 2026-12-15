<?php
/**
 * Who did what, and when.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Log;

use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Support\Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append-only audit log.
 */
class AuditLog {

	/**
	 * Record an action.
	 *
	 * @param int                  $user_id User id.
	 * @param string               $action Machine action name.
	 * @param string               $message Human description.
	 * @param array<string, mixed> $context Extra data.
	 * @param string               $object_id Related id.
	 */
	public static function record( int $user_id, string $action, string $message, array $context = array(), string $object_id = '' ): void {
		Query::insert(
			'audit',
			array(
				'user_id'    => $user_id,
				'action'     => $action,
				'object_id'  => $object_id,
				'message'    => $message,
				'context'    => wp_json_encode( $context ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Recent entries, newest first.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $limit = 50 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$table = Database::table( 'audit' );
		$rows  = Query::all( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit );
		$out   = array();
		foreach ( $rows as $row ) {
			$user  = get_userdata( (int) $row['user_id'] );
			$out[] = array(
				'id'         => (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'user'       => $user ? $user->display_name : '',
				'action'     => (string) $row['action'],
				'object_id'  => (string) $row['object_id'],
				'message'    => (string) $row['message'],
				'created_at' => get_date_from_gmt( (string) $row['created_at'] ),
			);
		}
		return $out;
	}
}
