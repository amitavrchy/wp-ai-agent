<?php
/**
 * Patch re-apply after a simulated plugin update.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Changes\PatchManager;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Support\Query;

/**
 * Third-party edits are diffs, and those diffs are applied again after an update.
 */
class PatchReapplyTest extends PluginTestCase {

	private string $file;

	/**
	 * Create a fake third-party plugin.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->remove_plugin( 'wpaa-fixture' );
		$dir = WP_CONTENT_DIR . '/plugins/wpaa-fixture';
		wp_mkdir_p( $dir );
		$this->file = $dir . '/wpaa-fixture.php';
		file_put_contents( $this->file, $this->source( '1.0.0', 'original' ) );
		wp_clean_plugins_cache();
	}

	/**
	 * Remove the fixture.
	 */
	protected function tearDown(): void {
		$this->remove_plugin( 'wpaa-fixture' );
		parent::tearDown();
	}

	/**
	 * An update that keeps the patched lines gets the patch again.
	 */
	public function test_patch_reapplies_after_update(): void {
		$pipeline = new Pipeline();
		$staged   = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST patch',
				'rung'       => 'third_party_patch',
				'operations' => array(
					array(
						'type'    => 'replace_in_file',
						'path'    => 'plugins/wpaa-fixture/wpaa-fixture.php',
						'find'    => "return 'original';",
						'replace' => "return 'patched';",
					),
				),
			)
		);
		$result = $pipeline->approve( (int) $staged['id'], 1 );
		$this->assertFalse( $result['rolled_back'] );
		$this->assertStringContainsString( "return 'patched';", (string) file_get_contents( $this->file ) );

		file_put_contents( $this->file, $this->source( '1.1.0', 'original' ) );

		$manager = new PatchManager();
		$counts  = $manager->reapply_for( 'plugin', 'wpaa-fixture/wpaa-fixture.php' );
		$this->assertSame( 1, $counts['applied'] );
		$this->assertSame( 0, $counts['failed'] );

		$updated = (string) file_get_contents( $this->file );
		$this->assertStringContainsString( 'Version: 1.1.0', $updated );
		$this->assertStringContainsString( "return 'patched';", $updated );

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		do_action(
			'upgrader_process_complete',
			new \WP_Upgrader( new \Automatic_Upgrader_Skin() ),
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'plugins' => array( 'wpaa-fixture/wpaa-fixture.php' ),
			)
		);
		$this->assertStringContainsString( "return 'patched';", (string) file_get_contents( $this->file ) );
	}

	/**
	 * A changed context marks the patch failed and leaves the file alone.
	 */
	public function test_patch_failure_does_not_corrupt_the_file(): void {
		$pipeline = new Pipeline();
		$staged   = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST patch fail',
				'rung'       => 'third_party_patch',
				'operations' => array(
					array(
						'type'    => 'replace_in_file',
						'path'    => 'plugins/wpaa-fixture/wpaa-fixture.php',
						'find'    => "return 'original';",
						'replace' => "return 'patched';",
					),
				),
			)
		);
		$pipeline->approve( (int) $staged['id'], 1 );

		$divergent = "<?php\n/**\n * Plugin Name: WPAA Fixture\n * Version: 2.0.0\n */\n\nfunction wpaa_fixture_value() {\n\treturn 'rewritten';\n}\n";
		file_put_contents( $this->file, $divergent );

		$counts = ( new PatchManager() )->reapply_for( 'plugin', 'wpaa-fixture/wpaa-fixture.php' );
		$this->assertSame( 0, $counts['applied'] );
		$this->assertSame( 1, $counts['failed'] );
		$this->assertSame( $divergent, (string) file_get_contents( $this->file ) );

		$table = Database::table( 'patches' );
		$row   = Query::row( "SELECT status FROM {$table} ORDER BY id DESC LIMIT 1" );
		$this->assertContains( $row['status'] ?? '', array( 'failed', 'conflict' ) );
	}

	/**
	 * @param string $version Version header.
	 * @param string $value Return value.
	 */
	private function source( string $version, string $value ): string {
		return "<?php\n/**\n * Plugin Name: WPAA Fixture\n * Version: {$version}\n */\n\nfunction wpaa_fixture_value() {\n\treturn '{$value}';\n}\n";
	}
}
