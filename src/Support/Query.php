<?php
/**
 * Queries against this plugin's tables.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Support;

use CodeSaucer\WpAiAgent\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper so custom-table SQL stays in one place.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
class Query {

	/**
	 * Insert a row and return its id.
	 *
	 * @param string               $table Logical table name.
	 * @param array<string, mixed> $data Columns.
	 * @param array<int, string>   $format Formats.
	 */
	public static function insert( string $table, array $data, array $format ): int {
		global $wpdb;
		$wpdb->insert( Database::table( $table ), $data, $format );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update rows.
	 *
	 * @param string               $table Logical table name.
	 * @param array<string, mixed> $data Columns.
	 * @param array<string, mixed> $where Where columns.
	 * @param array<int, string>   $format Formats.
	 * @param array<int, string>   $where_format Where formats.
	 */
	public static function update( string $table, array $data, array $where, array $format, array $where_format ): void {
		global $wpdb;
		$wpdb->update( Database::table( $table ), $data, $where, $format, $where_format );
	}

	/**
	 * One row as an associative array.
	 *
	 * @param string $sql SQL with placeholders.
	 * @param mixed  ...$args Placeholder values.
	 * @return array<string, mixed>|null
	 */
	public static function row( string $sql, ...$args ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- callers pass placeholders, or a static query with no variables.
		$prepared = $args ? $wpdb->prepare( $sql, ...$args ) : $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above when the query has placeholders.
		$row = $wpdb->get_row( $prepared, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Many rows.
	 *
	 * @param string $sql SQL with placeholders.
	 * @param mixed  ...$args Placeholder values.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( string $sql, ...$args ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- callers pass placeholders, or a static query with no variables.
		$prepared = $args ? $wpdb->prepare( $sql, ...$args ) : $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above when the query has placeholders.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete rows.
	 *
	 * @param string               $table Logical table name.
	 * @param array<string, mixed> $where Where columns.
	 * @param array<int, string>   $format Formats.
	 */
	public static function delete( string $table, array $where, array $format ): void {
		global $wpdb;
		$wpdb->delete( Database::table( $table ), $where, $format );
	}
}
