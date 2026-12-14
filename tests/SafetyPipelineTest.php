<?php
/**
 * Safety pipeline tests.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Changes\Differ;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Encryption\KeyVault;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\UserException;

/**
 * Staging, approval, rollback, and undo.
 */
class SafetyPipelineTest extends PluginTestCase {

	/**
	 * Remove fixtures.
	 */
	protected function tearDown(): void {
		$this->remove_plugin( 'wpaa-unit' );
		$this->remove_plugin( 'wpaa-fixture' );
		parent::tearDown();
	}

	/**
	 * Keys round-trip and are not stored as plaintext.
	 */
	public function test_key_vault_round_trip(): void {
		$vault  = new KeyVault();
		$secret = 'sk-test-secret-value';
		$stored = $vault->encrypt( $secret );

		$this->assertStringNotContainsString( $secret, $stored );
		$this->assertSame( $secret, $vault->decrypt( $stored ) );
		$this->assertSame( '', $vault->encrypt( '' ) );
	}

	/**
	 * A path that leaves wp-content is rejected before anything is written.
	 */
	public function test_path_traversal_is_rejected(): void {
		$pipeline = new Pipeline();
		$this->expectException( UserException::class );
		$pipeline->stage(
			1,
			array(
				'title'      => 'TEST traversal',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/../../wp-config.php',
						'contents' => "<?php\n",
					),
				),
			)
		);
	}

	/**
	 * eval() in generated PHP is rejected.
	 */
	public function test_eval_is_rejected(): void {
		$pipeline = new Pipeline();
		$this->expectException( UserException::class );
		$pipeline->stage(
			1,
			array(
				'title'      => 'TEST eval',
				'rung'       => 'new_plugin',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wpaa-unit/wpaa-unit.php',
						'contents' => "<?php\n/**\n * Plugin Name: WPAA Unit\n */\neval('bad');\n",
					),
				),
			)
		);
	}

	/**
	 * A parse error never reaches disk.
	 */
	public function test_syntax_error_is_not_written(): void {
		$pipeline = new Pipeline();
		try {
			$pipeline->stage(
				1,
				array(
					'title'      => 'TEST syntax',
					'rung'       => 'new_plugin',
					'operations' => array(
						array(
							'type'     => 'write_file',
							'path'     => 'plugins/wpaa-unit/wpaa-unit.php',
							'contents' => "<?php\n/**\n * Plugin Name: WPAA Unit\n */\nfunction {\n",
						),
					),
				)
			);
			$this->fail( 'Syntax error was accepted.' );
		} catch ( UserException $e ) {
			$this->assertStringContainsString( 'syntax', strtolower( $e->getMessage() ) );
		}
		$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/plugins/wpaa-unit/wpaa-unit.php' );
	}

	/**
	 * Applying a plugin file can be undone from the timeline.
	 */
	public function test_apply_and_restore_timeline(): void {
		$pipeline = new Pipeline();
		$first    = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST first file',
				'rung'       => 'new_plugin',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wpaa-unit/wpaa-unit.php',
						'contents' => $this->plugin_source( 'one' ),
					),
				),
			)
		);
		$pipeline->approve( (int) $first['id'], 1 );
		$this->assertStringContainsString( "return 'one';", (string) file_get_contents( WP_CONTENT_DIR . '/plugins/wpaa-unit/wpaa-unit.php' ) );

		$second = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST second file',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wpaa-unit/extra.php',
						'contents' => "<?php\n// extra\n",
					),
				),
			)
		);
		$applied = $pipeline->approve( (int) $second['id'], 1 );
		$this->assertFalse( $applied['rolled_back'] );
		$this->assertFileExists( WP_CONTENT_DIR . '/plugins/wpaa-unit/extra.php' );

		$pipeline->restore_to( (int) $first['id'], 1 );
		$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/plugins/wpaa-unit/extra.php' );
		$this->assertStringContainsString( "return 'one';", (string) file_get_contents( WP_CONTENT_DIR . '/plugins/wpaa-unit/wpaa-unit.php' ) );
	}

	/**
	 * A runtime fatal on the next request is rolled back and the previous file returns.
	 */
	public function test_fatal_change_rolls_back(): void {
		$this->remove_plugin( 'wp-ai-agent-custom' );
		$pipeline = new Pipeline();
		$good     = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST checkout file',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
						'contents' => \CodeSaucer\WpAiAgent\AI\StubProvider::checkout_plugin(),
					),
					array(
						'type'   => 'activate_plugin',
						'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
					),
				),
			)
		);
		$pipeline->approve( (int) $good['id'], 1 );

		$bad = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST fatal file',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
						'contents' => \CodeSaucer\WpAiAgent\AI\StubProvider::fatal_plugin(),
					),
					array(
						'type'   => 'activate_plugin',
						'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
					),
				),
			)
		);
		$result = $pipeline->approve( (int) $bad['id'], 1 );

		$this->assertTrue( $result['rolled_back'] );
		$this->assertSame( 'rolled_back', $result['status'] );
		$contents = (string) file_get_contents( WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/wp-ai-agent-custom.php' );
		$this->assertStringContainsString( 'woocommerce_checkout_fields', $contents );
		$this->assertStringNotContainsString( 'wpaa_rollback_probe_undefined', $contents );

		$this->remove_plugin( 'wp-ai-agent-custom' );
	}

	/**
	 * Gutenberg content is snapshotted and can be restored by undoing the change.
	 */
	public function test_gutenberg_content_and_undo(): void {
		$post_id = wp_insert_post(
			array(
				'post_title'   => 'TEST block',
				'post_status'  => 'draft',
				'post_content' => "<!-- wp:paragraph -->\n<p>Before</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->assertIsInt( $post_id );

		$pipeline = new Pipeline();
		$staged   = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST blocks',
				'rung'       => 'configure_installed',
				'operations' => array(
					array(
						'type'    => 'update_post_content',
						'post_id' => $post_id,
						'content' => "<!-- wp:paragraph -->\n<p>After</p>\n<!-- /wp:paragraph -->",
					),
				),
			)
		);
		$pipeline->approve( (int) $staged['id'], 1 );
		$post = get_post( $post_id );
		$this->assertStringContainsString( 'After', (string) $post->post_content );

		$pipeline->undo_latest( 1 );
		$post = get_post( $post_id );
		$this->assertStringContainsString( 'Before', (string) $post->post_content );
		wp_delete_post( $post_id, true );
	}

	/**
	 * Elementor JSON is updated and its CSS cache meta is cleared.
	 */
	public function test_elementor_data_clears_css_cache(): void {
		$post_id = wp_insert_post(
			array(
				'post_title'  => 'TEST elementor',
				'post_status' => 'draft',
				'post_type'   => 'page',
			)
		);
		update_post_meta( $post_id, '_elementor_data', '[{"id":"old"}]' );
		update_post_meta( $post_id, '_elementor_css', 'cached' );

		$pipeline = new Pipeline();
		$staged   = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST elementor',
				'rung'       => 'configure_installed',
				'operations' => array(
					array(
						'type'    => 'update_elementor_data',
						'post_id' => $post_id,
						'data'    => '[{"id":"new","elType":"section"}]',
					),
				),
			)
		);
		$pipeline->approve( (int) $staged['id'], 1 );

		$this->assertStringContainsString( 'new', (string) get_post_meta( $post_id, '_elementor_data', true ) );
		$this->assertSame( '', (string) get_post_meta( $post_id, '_elementor_css', true ) );

		$pipeline->undo_latest( 1 );
		$this->assertStringContainsString( 'old', (string) get_post_meta( $post_id, '_elementor_data', true ) );
		wp_delete_post( $post_id, true );
	}

	/**
	 * Diffs round-trip through the applier.
	 */
	public function test_diff_round_trip(): void {
		$before = "<?php\nfunction demo() {\n\treturn 'original';\n}\n";
		$after  = "<?php\nfunction demo() {\n\treturn 'patched';\n}\n";
		$diff   = Differ::diff( $before, $after, 'plugins/demo.php' );
		$this->assertSame( $after, Differ::apply( $before, $diff ) );
	}

	/**
	 * Companion plugin path helper stays stable.
	 */
	public function test_companion_slug_is_owned(): void {
		$this->assertTrue( Paths::is_owned_slug( Paths::COMPANION_SLUG ) );
		$this->assertFalse( Paths::is_owned_slug( Paths::SELF_SLUG ) );
	}

	/**
	 * @param string $value Return value.
	 */
	private function plugin_source( string $value ): string {
		return "<?php\n/**\n * Plugin Name: WPAA Unit\n * Version: 0.1.0\n */\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nfunction wpaa_unit_value() {\n\treturn '{$value}';\n}\n";
	}
}
