<?php
/**
 * V2 behavior: streaming, merges, language, scan, and explain.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Agent\AgentLoop;
use CodeSaucer\WpAiAgent\AI\OpenAiStream;
use CodeSaucer\WpAiAgent\AI\StubProvider;
use CodeSaucer\WpAiAgent\Changes\Differ;
use CodeSaucer\WpAiAgent\Changes\HealthCheck;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Changes\ThreeWay;
use CodeSaucer\WpAiAgent\Features\CodeExplainer;
use CodeSaucer\WpAiAgent\Features\ConflictDetector;
use CodeSaucer\WpAiAgent\Features\Language;
use CodeSaucer\WpAiAgent\Features\SiteScan;
use CodeSaucer\WpAiAgent\Log\UsageLog;
use CodeSaucer\WpAiAgent\Settings\Settings;
use CodeSaucer\WpAiAgent\UserException;

/**
 * Covers the second-phase features without calling a real model.
 */
class V2Test extends PluginTestCase {

	/**
	 * Bangla script and Banglish both select Bangla.
	 */
	public function test_language_detection(): void {
		$this->assertSame( 'bn', Language::detect( 'আমার সাইটে একটা ফিল্ড যোগ করো' ) );
		$this->assertSame( 'bn', Language::detect( 'ami ekta plugin chai, kivabe korbo' ) );
		$this->assertSame( 'en', Language::detect( 'add a footer credit' ) );
		$this->assertStringContainsString( 'Bangla', Language::instruction( 'ami ekta field chai' ) );
	}

	/**
	 * Two separated edits become two hunks and round-trip.
	 */
	public function test_multi_hunk_diff_round_trip(): void {
		$before = "<?php\nfunction one() {\n\treturn 'a';\n}\n\nfunction two() {\n\treturn 'b';\n}\n";
		$after  = "<?php\nfunction one() {\n\treturn 'A';\n}\n\nfunction two() {\n\treturn 'B';\n}\n";
		$diff   = Differ::diff( $before, $after, 'plugins/demo.php' );
		$this->assertSame( 2, substr_count( $diff, '@@' ) );
		$this->assertSame( $after, Differ::apply( $before, $diff ) );
	}

	/**
	 * A non-overlapping upstream edit keeps our changes. An overlap is a conflict.
	 */
	public function test_three_way_merge_and_conflict(): void {
		$base   = "<?php\n/**\n * Version: 1.0.0\n */\n\nfunction one() {\n\treturn 'a';\n}\n\nfunction two() {\n\treturn 'b';\n}\n";
		$ours   = "<?php\n/**\n * Version: 1.0.0\n */\n\nfunction one() {\n\treturn 'A';\n}\n\nfunction two() {\n\treturn 'B';\n}\n";
		$theirs = "<?php\n/**\n * Version: 1.1.0\n */\n\nfunction one() {\n\treturn 'a';\n}\n\nfunction two() {\n\treturn 'b';\n}\n";
		$merged = ThreeWay::merge( $base, $ours, $theirs );
		$this->assertFalse( $merged['conflict'] );
		$this->assertStringContainsString( '1.1.0', $merged['content'] );
		$this->assertStringContainsString( "return 'A';", $merged['content'] );
		$this->assertStringContainsString( "return 'B';", $merged['content'] );

		$clash = "<?php\n/**\n * Version: 1.0.0\n */\n\nfunction one() {\n\treturn 'upstream';\n}\n\nfunction two() {\n\treturn 'b';\n}\n";
		$bad   = ThreeWay::merge( $base, $ours, $clash );
		$this->assertTrue( $bad['conflict'] );
	}

	/**
	 * A whole-file rewrite cannot be approved without the extra confirmation.
	 */
	public function test_rewrite_requires_extra_confirmation(): void {
		$dir = WP_CONTENT_DIR . '/plugins/wpaa-fixture';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/wpaa-fixture.php', "<?php\n/**\n * Plugin Name: WPAA Fixture\n */\nfunction wpaa_fixture_value() {\n\treturn 'original';\n}\n" );
		wp_clean_plugins_cache();

		$pipeline = new Pipeline();
		$staged   = $pipeline->stage(
			1,
			array(
				'title'      => 'TEST rewrite',
				'rung'       => 'third_party_patch',
				'operations' => array(
					array(
						'type'     => 'rewrite_file',
						'path'     => 'plugins/wpaa-fixture/wpaa-fixture.php',
						'contents' => "<?php\n/**\n * Plugin Name: WPAA Fixture\n */\nfunction wpaa_fixture_value() {\n\treturn 'rewritten';\n}\n",
					),
				),
			)
		);
		$this->assertTrue( $staged['needs_rewrite_confirm'] );
		try {
			$pipeline->approve( (int) $staged['id'], 1, false );
			$this->fail( 'Rewrite was approved without confirmation.' );
		} catch ( UserException $e ) {
			$this->assertStringContainsString( 'confirmation', strtolower( $e->getMessage() ) );
		}
		$this->assertStringContainsString( "return 'original';", (string) file_get_contents( $dir . '/wpaa-fixture.php' ) );
		$this->remove_plugin( 'wpaa-fixture' );
	}

	/**
	 * OpenAI SSE chunks become text and a reported cost.
	 */
	public function test_openai_stream_parser(): void {
		$parser = new OpenAiStream();
		$seen   = '';
		$parser->push( "data: {\"choices\":[{\"delta\":{\"content\":\"Hel\"}}]}\n\n", static function ( $delta ) use ( &$seen ) {
			$seen .= $delta;
		} );
		$parser->push( "data: {\"choices\":[{\"delta\":{\"content\":\"lo\"}}],\"usage\":{\"prompt_tokens\":3,\"completion_tokens\":2,\"cost\":0.01}}\n\ndata: [DONE]\n", static function ( $delta ) use ( &$seen ) {
			$seen .= $delta;
		} );
		$this->assertSame( 'Hello', $seen );
		$this->assertSame( 'Hello', $parser->text );
		$this->assertSame( 0.01, $parser->reported_cost );
	}

	/**
	 * The stub emits the reply in more than one piece.
	 */
	public function test_stub_stream_emits_chunks(): void {
		if ( ! Settings::stub_allowed() ) {
			$this->markTestSkipped( 'Stub provider is off.' );
		}
		$provider = new StubProvider();
		$pieces   = array();
		$provider->complete_stream(
			array(
				array(
					'role'    => 'user',
					'content' => 'hello there',
				),
			),
			array(),
			array(),
			static function ( string $delta ) use ( &$pieces ): void {
				$pieces[] = $delta;
			}
		);
		$this->assertGreaterThan( 1, count( $pieces ) );
	}

	/**
	 * A provider-reported cost is stored as such.
	 */
	public function test_reported_cost_is_not_an_estimate(): void {
		UsageLog::record( 1, 'openrouter', 'openai/gpt-4o-mini', 10, 5, 0.02 );
		$summary = UsageLog::summary( 1 );
		$this->assertSame( 'provider', $summary['items'][0]['cost_source'] );
		$this->assertEqualsWithDelta( 0.02, $summary['items'][0]['estimated_cost'], 0.0001 );
	}

	/**
	 * Health targets include the front page and any published post the change touched.
	 */
	public function test_health_targets_include_touched_post(): void {
		$post_id = wp_insert_post(
			array(
				'post_title'  => 'TEST health',
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
		$targets = ( new HealthCheck() )->targets(
			array(
				array(
					'type'    => 'update_post_content',
					'post_id' => $post_id,
				),
			)
		);
		$this->assertArrayHasKey( 'frontend', $targets );
		$this->assertArrayHasKey( 'post_' . $post_id, $targets );
		wp_delete_post( $post_id, true );
	}

	/**
	 * The explainer lists a hook it can see.
	 */
	public function test_explainer_finds_hooks(): void {
		$dir = WP_CONTENT_DIR . '/plugins/wpaa-explain';
		wp_mkdir_p( $dir );
		file_put_contents(
			$dir . '/wpaa-explain.php',
			"<?php\n/**\n * Plugin Name: WPAA Explain\n * Description: A tiny sample.\n */\nadd_action( 'init', 'wpaa_explain_init' );\nregister_rest_route( 'wpaa/v1', '/demo', array() );\nget_option( 'wpaa_explain_flag' );\n"
		);
		wp_clean_plugins_cache();
		$result = ( new CodeExplainer() )->explain( 'wpaa-explain/wpaa-explain.php' );
		$this->assertContains( 'init', $result['hooks'] );
		$this->assertNotEmpty( $result['routes'] );
		$this->assertContains( 'wpaa_explain_flag', $result['options'] );
		$this->remove_plugin( 'wpaa-explain' );
	}

	/**
	 * The scan returns structured findings and can name XML-RPC as a staged fix.
	 */
	public function test_scan_returns_findings(): void {
		$findings = ( new SiteScan() )->run();
		$this->assertNotEmpty( $findings );
		$this->assertArrayHasKey( 'title', $findings[0] );
		$this->assertStringContainsString( 'xmlrpc_enabled', ( new SiteScan() )->xmlrpc_plugin() );
	}

	/**
	 * A plugin path maps back to a plugin basename.
	 */
	public function test_conflict_path_mapping(): void {
		$plugin = ( new ConflictDetector() )->plugin_from_path( WP_PLUGIN_DIR . '/woocommerce/includes/class-wc-cart.php' );
		if ( ! is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->assertSame( 'woocommerce/woocommerce.php', $plugin );
	}

	/**
	 * The agent streams tokens for a stub reply.
	 */
	public function test_agent_loop_emits_tokens(): void {
		if ( ! Settings::stub_allowed() ) {
			$this->markTestSkipped( 'Stub provider is off.' );
		}
		$previous = get_option( Settings::OPTION );
		Settings::update(
			array(
				'provider' => 'stub',
				'model'    => 'stub-1',
			)
		);
		$events = array();
		try {
			( new AgentLoop() )->send(
				1,
				'hello from the stream test',
				'',
				static function ( string $event, array $data ) use ( &$events ): void {
					$events[] = $event;
					unset( $data );
				}
			);
		} finally {
			if ( is_array( $previous ) ) {
				update_option( Settings::OPTION, $previous, false );
			}
		}
		$this->assertContains( 'token', $events );
		$this->assertContains( 'status', $events );
	}
}
