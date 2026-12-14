<?php
/**
 * Stage, approve, roll back, and restore change sets.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Decision\DecisionStore;
use CodeSaucer\WpAiAgent\Log\AuditLog;
use CodeSaucer\WpAiAgent\Plugins\WordPressOrg;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\Support\Query;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nothing reaches disk until an administrator approves a staged change set.
 */
class Pipeline {

	/**
	 * Seconds after a successful apply during which the mu-plugin guard may still roll it back.
	 * The mu-plugin hard-codes the same value because it cannot load this class.
	 */
	public const GUARD_WINDOW = 180;

	private OperationValidator $validator;

	private PhpLinter $linter;

	private HealthCheck $health;

	private PatchManager $patches;

	public function __construct() {
		$this->validator = new OperationValidator();
		$this->linter    = new PhpLinter();
		$this->health    = new HealthCheck();
		$this->patches   = new PatchManager();
	}

	/**
	 * Store a pending change set and its diff. Does not write the site.
	 *
	 * @param int                  $user_id User id.
	 * @param array<string, mixed> $input Title, summary, rung, operations.
	 * @return array<string, mixed>
	 */
	public function stage( int $user_id, array $input ): array {
		\CodeSaucer\WpAiAgent\Licensing\Access::assert_premium();
		$decision = DecisionStore::get( $user_id );
		if ( ! $decision ) {
			throw new UserException( __( 'Call evaluate_request before staging a change.', 'wp-ai-agent' ) );
		}

		$title = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = __( 'Staged change', 'wp-ai-agent' );
		}
		$summary = sanitize_textarea_field( (string) ( $input['summary'] ?? '' ) );
		$rung    = sanitize_key( (string) ( $input['rung'] ?? '' ) );
		$ops_in  = isset( $input['operations'] ) && is_array( $input['operations'] ) ? $input['operations'] : array();
		$ops     = $this->validator->normalize( $ops_in, $rung, $decision );

		foreach ( $ops as $op ) {
			if ( isset( $op['path'], $op['contents'] ) && str_ends_with( (string) $op['path'], '.php' ) ) {
				$this->linter->check( (string) $op['contents'], (string) $op['path'] );
			}
		}

		$diff = $this->combined_diff( $ops );
		$id   = Query::insert(
			'change_sets',
			array(
				'user_id'        => $user_id,
				'title'          => $title,
				'summary'        => $summary,
				'status'         => 'pending',
				'rung'           => $rung,
				'operations'     => (string) wp_json_encode( $ops ),
				'diff'           => $diff,
				'snapshot_path'  => '',
				'health'         => '',
				'error_message'  => '',
				'created_at'     => current_time( 'mysql', true ),
				'applied_at'     => '0000-00-00 00:00:00',
				'rolled_back_at' => '0000-00-00 00:00:00',
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		AuditLog::record( $user_id, 'change.staged', $title, array( 'rung' => $rung ), (string) $id );
		$row = $this->row( $id );
		if ( ! $row ) {
			throw new UserException( __( 'The change set could not be stored.', 'wp-ai-agent' ) );
		}
		return $this->present( $row, true );
	}

	/**
	 * Approve a pending change set: backup, write, health check, roll back on failure.
	 *
	 * @param int $id Change set id.
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	public function approve( int $id, int $user_id, bool $confirm_rewrite = false ): array {
		\CodeSaucer\WpAiAgent\Licensing\Access::assert_premium();
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 180 );
		}
		ignore_user_abort( true );

		$row = $this->require_status( $id, 'pending' );
		$ops = $this->operations( $row );
		$rewrites = false;
		foreach ( $ops as $op ) {
			if ( ! empty( $op['rewrite'] ) ) {
				$rewrites = true;
			}
		}
		if ( $rewrites && ! $confirm_rewrite ) {
			throw new UserException( __( 'This change replaces a whole third-party file. Tick the extra confirmation, then approve it.', 'wp-ai-agent' ) );
		}
		foreach ( $ops as $op ) {
			if ( isset( $op['path'], $op['contents'] ) && str_ends_with( (string) $op['path'], '.php' ) ) {
				$this->linter->check( (string) $op['contents'], (string) $op['path'] );
			}
		}

		$this->update_status( $id, 'applying', array() );
		$snapshot = $this->snapshot( $id, $ops );

		try {
			$this->write_active_state( $id, $snapshot, $ops );
			$patch_ids = $this->apply( $id, $ops );
		} catch ( \Throwable $e ) {
			$this->restore_snapshot( $snapshot );
			$this->clear_active_state();
			$this->update_status(
				$id,
				'failed',
				array(
					'error_message' => $e->getMessage(),
					'snapshot_path' => $snapshot,
				)
			);
			AuditLog::record( $user_id, 'change.failed', $e->getMessage(), array(), (string) $id );
			throw new UserException( $e->getMessage() );
		}

		$health = $this->health->run( $id, $ops );
		if ( empty( $health['ok'] ) ) {
			$this->restore_snapshot( $snapshot );
			foreach ( $patch_ids as $patch_id ) {
				Query::delete( 'patches', array( 'id' => $patch_id ), array( '%d' ) );
			}
			$this->clear_active_state();
			$this->update_status(
				$id,
				'rolled_back',
				array(
					'health'         => (string) wp_json_encode( $health ),
					'error_message'  => __( 'The change was rolled back because the site failed its health check.', 'wp-ai-agent' ),
					'rolled_back_at' => current_time( 'mysql', true ),
					'snapshot_path'  => $snapshot,
				)
			);
			AuditLog::record(
				$user_id,
				'change.rolled_back',
				__( 'Rolled back because the front end or wp-admin returned an error.', 'wp-ai-agent' ),
				$health,
				(string) $id
			);
			/**
			 * Fires after an automatic rollback.
			 *
			 * @param int                  $id Change set id.
			 * @param array<string, mixed> $health Health result.
			 */
			do_action( 'wp_ai_agent_after_rollback', $id, $health );
			$row                 = $this->row( $id );
			$view                = $row ? $this->present( $row, true ) : array();
			$view['rolled_back'] = true;
			$view['message']     = __( 'The change caused an error, so it was rolled back. The site is back to where it was.', 'wp-ai-agent' );
			return $view;
		}

		// Keep the marker for GUARD_WINDOW seconds so the mu-plugin can still roll this
		// change back if a later request fatals under plugins or themes.
		$this->mark_active_applied( $id );
		$this->remember_owned( $ops );
		$this->update_status(
			$id,
			'applied',
			array(
				'applied_at'    => current_time( 'mysql', true ),
				'health'        => (string) wp_json_encode( $health ),
				'snapshot_path' => $snapshot,
				'error_message' => '',
			)
		);
		AuditLog::record( $user_id, 'change.applied', (string) $row['title'], array(), (string) $id );
		/**
		 * Fires after a change set is applied and the health check passed.
		 *
		 * Future exporters (GitHub) can listen here.
		 *
		 * @param int $id Change set id.
		 */
		do_action( 'wp_ai_agent_after_apply', $id );

		$fresh               = $this->row( $id );
		$view                = $fresh ? $this->present( $fresh, true ) : array();
		$view['rolled_back'] = false;
		$view['message']     = __( 'Applied. A snapshot was kept, so you can restore this point later.', 'wp-ai-agent' );
		return $view;
	}

	/**
	 * Reject a pending change set.
	 *
	 * @param int $id Change set id.
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	public function reject( int $id, int $user_id ): array {
		$this->require_status( $id, 'pending' );
		$this->update_status( $id, 'rejected', array() );
		AuditLog::record( $user_id, 'change.rejected', __( 'The change set was rejected.', 'wp-ai-agent' ), array(), (string) $id );
		$row = $this->row( $id );
		return $row ? $this->present( $row, true ) : array();
	}

	/**
	 * Roll back every applied change newer than this one, so the site matches this point.
	 *
	 * @param int $id Change set id to keep.
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	public function restore_to( int $id, int $user_id ): array {
		$target = $this->row( $id );
		if ( ! $target || 'applied' !== $target['status'] ) {
			throw new UserException( __( 'You can only restore to a change that is currently applied.', 'wp-ai-agent' ) );
		}
		// The guard must not act on a change that is being undone on purpose.
		$this->clear_active_state();

		$table = Database::table( 'change_sets' );
		$later = Query::all(
			"SELECT * FROM {$table} WHERE status = %s AND id > %d ORDER BY id DESC",
			'applied',
			$id
		);
		foreach ( $later as $row ) {
			$this->rollback_row( $row, $user_id );
		}

		AuditLog::record(
			$user_id,
			'change.restored',
			sprintf(
				/* translators: %s: change title */
				__( 'Restored the site to “%s”.', 'wp-ai-agent' ),
				(string) $target['title']
			),
			array(),
			(string) $id
		);

		return array(
			'restored_to' => $id,
			'undone'      => count( $later ),
			'change_set'  => $this->present( $this->row( $id ) ? $this->row( $id ) : $target, false ),
		);
	}

	/**
	 * Undo the latest applied change set.
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	public function undo_latest( int $user_id ): array {
		$table = Database::table( 'change_sets' );
		$row   = Query::row( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT 1", 'applied' );
		if ( ! $row ) {
			throw new UserException( __( 'There is no applied change to undo.', 'wp-ai-agent' ) );
		}
		$this->clear_active_state();
		$this->rollback_row( $row, $user_id );
		$fresh = $this->row( (int) $row['id'] );
		return $fresh ? $this->present( $fresh, true ) : array();
	}

	/**
	 * If the fatal guard restored files, mark the change set rolled back.
	 *
	 * Not license-gated: it finishes a rollback the guard already started, so it must
	 * keep working after a trial or license ends.
	 */
	public function sync_guard(): void {
		$this->expire_active_state();
		$marker = Paths::data_dir() . '/rollback-marker.json';
		if ( ! is_file( $marker ) ) {
			return;
		}
		$data = json_decode( (string) file_get_contents( $marker ), true );
		@unlink( $marker );
		if ( ! is_array( $data ) || empty( $data['change_set_id'] ) ) {
			return;
		}
		$id  = (int) $data['change_set_id'];
		$row = $this->row( $id );
		if ( ! $row || 'rolled_back' === $row['status'] ) {
			return;
		}
		if ( ! empty( $row['snapshot_path'] ) && is_dir( (string) $row['snapshot_path'] ) ) {
			$this->restore_snapshot( (string) $row['snapshot_path'] );
		}
		$this->patches->mark_change_set( $id, 'rolled_back' );
		$this->update_status(
			$id,
			'rolled_back',
			array(
				'rolled_back_at' => current_time( 'mysql', true ),
				'error_message'  => __( 'The fatal-error guard rolled this change back after a white screen.', 'wp-ai-agent' ),
			)
		);
		AuditLog::record( 0, 'change.rolled_back', __( 'The fatal-error guard rolled back a change after a white screen.', 'wp-ai-agent' ), array(), (string) $id );
	}

	/**
	 * One change set for the API.
	 *
	 * @param int  $id Id.
	 * @param bool $with_diff Include the diff.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id, bool $with_diff = true ): ?array {
		$row = $this->row( $id );
		return $row ? $this->present( $row, $with_diff ) : null;
	}

	/**
	 * Timeline, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array<int, array<string, mixed>>
	 */
	public function timeline( int $limit = 50 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$table = Database::table( 'change_sets' );
		$rows  = Query::all( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = $this->present( $row, false );
		}
		return $out;
	}

	/**
	 * Apply operations. Returns patch row ids.
	 *
	 * @param int                              $id Change set id.
	 * @param array<int, array<string, mixed>> $ops Operations.
	 * @return array<int, int>
	 */
	private function apply( int $id, array $ops ): array {
		/**
		 * Fires before files are written.
		 *
		 * @param int                              $id Change set id.
		 * @param array<int, array<string, mixed>> $ops Operations.
		 */
		do_action( 'wp_ai_agent_before_apply', $id, $ops );

		$patch_ids = array();
		foreach ( $ops as $op ) {
			$type = (string) $op['type'];
			if ( 'write_file' === $type || 'replace_in_file' === $type || 'rewrite_file' === $type ) {
				$this->write_file_op( $op );
				if ( ! empty( $op['patch'] ) ) {
					$patch_ids[] = $this->patches->record( $id, $op );
				}
				continue;
			}
			if ( 'update_option' === $type ) {
				update_option( (string) $op['name'], $op['value'] );
				continue;
			}
			if ( 'update_post_content' === $type ) {
				$result = wp_update_post(
					array(
						'ID'           => (int) $op['post_id'],
						'post_content' => wp_slash( (string) $op['content'] ),
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					throw new UserException( $result->get_error_message() );
				}
				continue;
			}
			if ( 'update_elementor_data' === $type ) {
				$this->apply_elementor( (int) $op['post_id'], (string) $op['data'] );
				continue;
			}
			if ( 'install_plugin' === $type ) {
				( new WordPressOrg() )->install( (string) $op['slug'] );
				if ( ! empty( $op['activate'] ) ) {
					$this->activate_slug( (string) $op['slug'] );
				}
				continue;
			}
			if ( 'activate_plugin' === $type ) {
				$this->activate_plugin_file( (string) $op['plugin'] );
				continue;
			}
			if ( 'update_product' === $type || 'create_coupon' === $type ) {
				( new \CodeSaucer\WpAiAgent\Features\WooHelper() )->apply( $op );
			}
		}
		return $patch_ids;
	}

	/**
	 * Write a file when it still matches the staged hash.
	 *
	 * @param array<string, mixed> $op Operation.
	 */
	private function write_file_op( array $op ): void {
		$path     = Paths::relative( (string) $op['path'] );
		$absolute = Paths::absolute( $path );
		$exists   = is_file( $absolute );
		$current  = $exists ? (string) file_get_contents( $absolute ) : '';
		$hash     = $exists ? sha1( $current ) : '';
		if ( (string) ( $op['base_hash'] ?? '' ) === $hash ) {
			$contents = (string) $op['contents'];
		} elseif ( $exists && ! empty( $op['diff'] ) ) {
			$contents = Differ::apply( $current, (string) $op['diff'] );
		} else {
			throw new UserException( __( 'A file changed after it was staged. Reject this change and stage it again.', 'wp-ai-agent' ) );
		}

		$dir = dirname( $absolute );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new UserException( __( 'The destination directory could not be created.', 'wp-ai-agent' ) );
		}
		if ( false === file_put_contents( $absolute, $contents ) ) {
			throw new UserException( __( 'The file could not be written. PHP needs to be able to write to wp-content.', 'wp-ai-agent' ) );
		}
		Paths::invalidate_file( $absolute );
	}

	/**
	 * Update Elementor document JSON and clear its CSS cache.
	 *
	 * @param int    $post_id Post id.
	 * @param string $data JSON.
	 */
	private function apply_elementor( int $post_id, string $data ): void {
		update_post_meta( $post_id, '_elementor_data', wp_slash( $data ) );
		delete_post_meta( $post_id, '_elementor_css' );
		delete_post_meta( $post_id, '_elementor_element_cache' );
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$instance = \Elementor\Plugin::$instance;
			if ( isset( $instance->files_manager ) && is_object( $instance->files_manager ) && method_exists( $instance->files_manager, 'clear_cache' ) ) {
				$instance->files_manager->clear_cache();
			}
		}
	}

	/**
	 * Activate a plugin that was just installed from WordPress.org.
	 *
	 * @param string $slug Slug.
	 */
	private function activate_slug( string $slug ): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			$plugin_slug = str_contains( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
			if ( $plugin_slug === $slug ) {
				$this->activate_plugin_file( $file );
				return;
			}
		}
		throw new UserException( __( 'The plugin installed, but its main file could not be found to activate.', 'wp-ai-agent' ) );
	}

	/**
	 * Activate one plugin file.
	 *
	 * @param string $plugin Plugin basename.
	 */
	private function activate_plugin_file( string $plugin ): void {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// The plugin list is cached. A file written earlier in this request is invisible until the cache is cleared.
		wp_clean_plugins_cache();
		if ( is_plugin_active( $plugin ) ) {
			return;
		}
		$result = activate_plugin( $plugin );
		if ( is_wp_error( $result ) ) {
			throw new UserException( $result->get_error_message() );
		}
	}

	/**
	 * Snapshot files, options, posts, and meta touched by the operations.
	 *
	 * @param int                              $id Change set id.
	 * @param array<int, array<string, mixed>> $ops Operations.
	 */
	private function snapshot( int $id, array $ops ): string {
		$dir = Paths::data_dir() . '/snapshots/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new UserException( __( 'Could not create the backup folder. PHP needs to be able to write to wp-content.', 'wp-ai-agent' ) );
		}
		$manifest = array(
			'files'     => array(),
			'options'   => array(),
			'posts'     => array(),
			'meta'      => array(),
			'activated' => array(),
			'installed' => array(),
			'products'  => array(),
			'coupons'   => array(),
		);

		foreach ( $ops as $op ) {
			$type = (string) $op['type'];
			if ( 'write_file' === $type || 'replace_in_file' === $type || 'rewrite_file' === $type ) {
				$rel = (string) $op['path'];
				if ( isset( $manifest['files'][ $rel ] ) ) {
					continue;
				}
				$abs     = Paths::absolute( $rel );
				$existed = is_file( $abs );
				$snap    = 'files/' . $rel . '.snapshot';
				if ( $existed ) {
					wp_mkdir_p( dirname( $dir . '/' . $snap ) );
					copy( $abs, $dir . '/' . $snap );
				}
				$manifest['files'][ $rel ] = array(
					'existed'  => $existed,
					'snapshot' => $snap,
				);
			} elseif ( 'update_option' === $type ) {
				$name                         = (string) $op['name'];
				$manifest['options'][ $name ] = array(
					'existed' => ! empty( $op['existed'] ),
					'value'   => ! empty( $op['existed'] ) ? get_option( $name ) : null,
				);
			} elseif ( 'update_post_content' === $type ) {
				$post = get_post( (int) $op['post_id'] );
				$manifest['posts'][ (string) $op['post_id'] ] = array(
					'existed'      => $post instanceof \WP_Post,
					'post_content' => $post instanceof \WP_Post ? $post->post_content : '',
				);
			} elseif ( 'update_elementor_data' === $type ) {
				foreach ( array( '_elementor_data', '_elementor_css', '_elementor_element_cache' ) as $key ) {
					$manifest['meta'][] = array(
						'post_id' => (int) $op['post_id'],
						'key'     => $key,
						'existed' => metadata_exists( 'post', (int) $op['post_id'], $key ),
						'value'   => get_post_meta( (int) $op['post_id'], $key, true ),
					);
				}
			} elseif ( 'activate_plugin' === $type ) {
				if ( ! function_exists( 'is_plugin_active' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$manifest['activated'][] = array(
					'plugin'     => (string) $op['plugin'],
					'was_active' => is_plugin_active( (string) $op['plugin'] ),
				);
			} elseif ( 'update_product' === $type || 'create_coupon' === $type ) {
				$key = 'update_product' === $type ? 'products' : 'coupons';
				$manifest[ $key ][] = $op;
			} elseif ( 'install_plugin' === $type ) {
				$slug                    = (string) $op['slug'];
				$manifest['installed'][] = array(
					'slug'    => $slug,
					'existed' => Paths::plugin_exists( $slug ),
				);
				if ( ! empty( $op['activate'] ) ) {
					$manifest['activated'][] = array(
						'plugin'     => $slug,
						'was_active' => false,
						'by_slug'    => true,
					);
				}
			}
		}

		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( $manifest ) );
		$this->update_status( $id, 'applying', array( 'snapshot_path' => $dir ) );
		return $dir;
	}

	/**
	 * Restore a snapshot directory. Safe to run twice.
	 *
	 * @param string $dir Snapshot directory.
	 */
	public function restore_snapshot( string $dir ): void {
		$manifest_file = $dir . '/manifest.json';
		if ( ! is_file( $manifest_file ) ) {
			return;
		}
		$manifest = json_decode( (string) file_get_contents( $manifest_file ), true );
		if ( ! is_array( $manifest ) ) {
			return;
		}

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( $manifest['activated'] ?? array() as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['was_active'] ) ) {
				continue;
			}
			if ( ! empty( $item['by_slug'] ) ) {
				continue;
			}
			$plugin = (string) ( $item['plugin'] ?? '' );
			if ( '' !== $plugin && is_plugin_active( $plugin ) ) {
				deactivate_plugins( $plugin );
			}
		}

		foreach ( $manifest['installed'] ?? array() as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['existed'] ) ) {
				continue;
			}
			$this->delete_installed_slug( (string) ( $item['slug'] ?? '' ) );
		}

		$root = wp_normalize_path( WP_CONTENT_DIR );
		foreach ( $manifest['files'] ?? array() as $relative => $info ) {
			if ( ! is_string( $relative ) || ! is_array( $info ) || str_contains( $relative, '..' ) ) {
				continue;
			}
			$dest = wp_normalize_path( $root . '/' . $relative );
			if ( ! str_starts_with( $dest, $root . '/' ) ) {
				continue;
			}
			if ( empty( $info['existed'] ) ) {
				if ( is_file( $dest ) ) {
					wp_delete_file( $dest );
					Paths::invalidate_file( $dest );
				}
				continue;
			}
			$src = $dir . '/' . (string) ( $info['snapshot'] ?? '' );
			if ( is_file( $src ) ) {
				wp_mkdir_p( dirname( $dest ) );
				copy( $src, $dest );
				Paths::invalidate_file( $dest );
			}
		}

		foreach ( $manifest['options'] ?? array() as $name => $info ) {
			if ( ! is_string( $name ) || ! is_array( $info ) ) {
				continue;
			}
			if ( empty( $info['existed'] ) ) {
				delete_option( $name );
			} else {
				update_option( $name, $info['value'] );
			}
		}

		foreach ( $manifest['posts'] ?? array() as $post_id => $info ) {
			if ( ! is_array( $info ) || empty( $info['existed'] ) ) {
				continue;
			}
			wp_update_post(
				array(
					'ID'           => (int) $post_id,
					'post_content' => wp_slash( (string) ( $info['post_content'] ?? '' ) ),
				)
			);
		}

		$woo = new \CodeSaucer\WpAiAgent\Features\WooHelper();
		foreach ( $manifest['products'] ?? array() as $info ) {
			if ( is_array( $info ) ) {
				$woo->rollback( $info );
			}
		}
		foreach ( $manifest['coupons'] ?? array() as $info ) {
			if ( is_array( $info ) ) {
				$woo->rollback( $info );
			}
		}

		foreach ( $manifest['meta'] ?? array() as $info ) {
			if ( ! is_array( $info ) ) {
				continue;
			}
			$post_id = (int) ( $info['post_id'] ?? 0 );
			$key     = (string) ( $info['key'] ?? '' );
			if ( empty( $info['existed'] ) ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $info['value'] );
			}
		}
	}

	/**
	 * Roll one applied row back to its snapshot.
	 *
	 * @param array<string, mixed> $row Change set row.
	 * @param int                  $user_id User id.
	 */
	private function rollback_row( array $row, int $user_id ): void {
		$snapshot = (string) $row['snapshot_path'];
		if ( '' !== $snapshot ) {
			$this->restore_snapshot( $snapshot );
		}
		$this->patches->mark_change_set( (int) $row['id'], 'rolled_back' );
		$this->update_status(
			(int) $row['id'],
			'rolled_back',
			array(
				'rolled_back_at' => current_time( 'mysql', true ),
				'error_message'  => __( 'Restored from the timeline.', 'wp-ai-agent' ),
			)
		);
		AuditLog::record( $user_id, 'change.rolled_back', (string) $row['title'], array(), (string) $row['id'] );
	}

	/**
	 * Delete a plugin this change set installed.
	 *
	 * @param string $slug Slug.
	 */
	private function delete_installed_slug( string $slug ): void {
		if ( '' === $slug ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$files = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$plugin_slug = str_contains( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
			if ( $plugin_slug === $slug ) {
				$files[] = $file;
			}
		}
		if ( $files ) {
			deactivate_plugins( $files );
			foreach ( $files as $file ) {
				if ( str_contains( $file, '/' ) ) {
					Paths::invalidate_directory( WP_PLUGIN_DIR . '/' . dirname( $file ) );
				} else {
					Paths::invalidate_file( WP_PLUGIN_DIR . '/' . $file );
				}
			}
			delete_plugins( $files );
		}
	}

	/**
	 * Record plugins created by a successful apply.
	 *
	 * @param array<int, array<string, mixed>> $ops Operations.
	 */
	private function remember_owned( array $ops ): void {
		foreach ( $ops as $op ) {
			if ( 'write_file' !== ( $op['type'] ?? '' ) ) {
				continue;
			}
			$slug = Paths::plugin_slug( (string) $op['path'] );
			if ( null !== $slug && Paths::SELF_SLUG !== $slug ) {
				Paths::own_slug( $slug );
			}
		}
	}

	/**
	 * Tell the mu-plugin which snapshot to restore if this request dies.
	 *
	 * @param int                              $id Change set id.
	 * @param string                           $snapshot Snapshot directory.
	 * @param array<int, array<string, mixed>> $ops Operations.
	 */
	private function write_active_state( int $id, string $snapshot, array $ops ): void {
		$roots = array();
		$files = array();
		foreach ( $ops as $op ) {
			if ( empty( $op['path'] ) ) {
				continue;
			}
			$files[] = Paths::absolute( (string) $op['path'] );
			$slug    = Paths::plugin_slug( (string) $op['path'] );
			if ( null !== $slug ) {
				$roots[] = Paths::absolute( 'plugins/' . $slug );
			}
		}
		$payload = array(
			'change_set_id' => $id,
			'phase'         => 'applying',
			'applied_at'    => time(),
			'snapshot'      => $snapshot,
			'files'         => array_values( array_unique( $files ) ),
			'roots'         => array_values( array_unique( $roots ) ),
		);
		$this->write_marker( $payload );
	}

	/**
	 * After a passing health check, keep the marker open for the guard window.
	 *
	 * @param int $id Change set id.
	 */
	private function mark_active_applied( int $id ): void {
		$data = $this->read_marker();
		if ( ! is_array( $data ) || (int) ( $data['change_set_id'] ?? 0 ) !== $id ) {
			return;
		}
		$data['phase']      = 'applied';
		$data['applied_at'] = time();
		$this->write_marker( $data );
	}

	/**
	 * Remove an applied marker once the guard window has closed. Runs on every boot.
	 */
	private function expire_active_state(): void {
		$file = WP_CONTENT_DIR . '/wp-ai-agent-data/active-changeset.json';
		if ( ! is_file( $file ) ) {
			return;
		}
		$data = $this->read_marker();
		if ( ! is_array( $data ) ) {
			return;
		}
		$age = \CodeSaucer\WpAiAgent\Licensing\Clock::now() - (int) ( $data['applied_at'] ?? 0 );
		if ( 'applied' === ( $data['phase'] ?? '' ) && $age >= self::GUARD_WINDOW ) {
			$this->clear_active_state();
		}
	}

	/**
	 * Current marker, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function active_state(): ?array {
		return $this->read_marker();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function read_marker(): ?array {
		$file = WP_CONTENT_DIR . '/wp-ai-agent-data/active-changeset.json';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Write the marker atomically so the guard never reads half a file.
	 *
	 * @param array<string, mixed> $payload Marker.
	 */
	private function write_marker( array $payload ): void {
		$file = Paths::data_dir() . '/active-changeset.json';
		$tmp  = $file . '.' . wp_generate_password( 6, false, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, (string) wp_json_encode( $payload ) ) ) {
			throw new UserException( __( 'Could not write the rollback marker. PHP needs to be able to write to wp-content.', 'wp-ai-agent' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $tmp, $file ) ) {
			wp_delete_file( $tmp );
			throw new UserException( __( 'Could not write the rollback marker. PHP needs to be able to write to wp-content.', 'wp-ai-agent' ) );
		}
	}

	/**
	 * Remove the active-changeset marker.
	 */
	private function clear_active_state(): void {
		$file = WP_CONTENT_DIR . '/wp-ai-agent-data/active-changeset.json';
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $ops Operations.
	 */
	private function combined_diff( array $ops ): string {
		$parts = array();
		foreach ( $ops as $op ) {
			if ( ! empty( $op['diff'] ) ) {
				$parts[] = (string) $op['diff'];
			}
		}
		$diff = implode( "\n", $parts );
		if ( strlen( $diff ) > 200000 ) {
			return substr( $diff, 0, 200000 ) . "\n... " . __( 'diff truncated', 'wp-ai-agent' );
		}
		return $diff;
	}

	/**
	 * @param int $id Change set id.
	 */
	private function row( int $id ): ?array {
		$table = Database::table( 'change_sets' );
		return Query::row( "SELECT * FROM {$table} WHERE id = %d", $id );
	}

	/**
	 * @param int    $id Id.
	 * @param string $status Required status.
	 * @return array<string, mixed>
	 */
	private function require_status( int $id, string $status ): array {
		$row = $this->row( $id );
		if ( ! $row ) {
			throw new UserException( __( 'That change set does not exist.', 'wp-ai-agent' ) );
		}
		if ( $status !== $row['status'] ) {
			throw new UserException( __( 'That change set is not waiting for this action.', 'wp-ai-agent' ) );
		}
		return $row;
	}

	/**
	 * @param array<string, mixed> $row Row.
	 * @return array<int, array<string, mixed>>
	 */
	private function operations( array $row ): array {
		$ops = json_decode( (string) $row['operations'], true );
		return is_array( $ops ) ? $ops : array();
	}

	/**
	 * @param int                  $id Id.
	 * @param string               $status Status.
	 * @param array<string, mixed> $extra Extra columns.
	 */
	private function update_status( int $id, string $status, array $extra ): void {
		$data   = array_merge( array( 'status' => $status ), $extra );
		$format = array();
		foreach ( $data as $value ) {
			$format[] = '%s';
		}
		$data['status'] = $status;
		Query::update( 'change_sets', $data, array( 'id' => $id ), $format, array( '%d' ) );
	}

	/**
	 * API shape. File contents stay on disk; the diff is the preview.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param bool                 $with_diff Include diff text.
	 * @return array<string, mixed>
	 */
	private function present( array $row, bool $with_diff ): array {
		$ops            = $this->operations( $row );
		$files          = array();
		$needs_rewrite  = false;
		foreach ( $ops as $op ) {
			$files[] = array(
				'type'    => (string) ( $op['type'] ?? '' ),
				'path'    => (string) ( $op['path'] ?? ( $op['name'] ?? ( $op['plugin'] ?? ( $op['slug'] ?? ( $op['code'] ?? '' ) ) ) ) ),
				'rewrite' => ! empty( $op['rewrite'] ),
			);
			if ( ! empty( $op['rewrite'] ) ) {
				$needs_rewrite = true;
			}
		}
		$user = get_userdata( (int) $row['user_id'] );
		$view = array(
			'id'         => (int) $row['id'],
			'title'      => (string) $row['title'],
			'summary'    => (string) $row['summary'],
			'status'     => (string) $row['status'],
			'rung'       => (string) $row['rung'],
			'files'      => $files,
			'error'      => (string) $row['error_message'],
			'created_at' => get_date_from_gmt( (string) $row['created_at'] ),
			'applied_at' => '0000-00-00 00:00:00' === $row['applied_at'] ? '' : get_date_from_gmt( (string) $row['applied_at'] ),
			'user'                  => $user ? $user->display_name : '',
			'needs_rewrite_confirm' => $needs_rewrite,
		);
		if ( $with_diff ) {
			$view['diff'] = (string) $row['diff'];
		}
		return $view;
	}
}
