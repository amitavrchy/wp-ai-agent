<?php
/**
 * Decision ladder, stub agent, and the OpenAI adapter.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Agent\AgentLoop;
use CodeSaucer\WpAiAgent\AI\OpenAiCompatibleProvider;
use CodeSaucer\WpAiAgent\Decision\DecisionLadder;
use CodeSaucer\WpAiAgent\Settings\Settings;

/**
 * Ladder rules and a real provider adapter against a fake HTTP response.
 */
class DecisionAndProviderTest extends PluginTestCase {

	/**
	 * Checkout fields stay on the companion-plugin rung when WooCommerce is active.
	 */
	public function test_checkout_field_uses_companion_plugin(): void {
		if ( ! is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active in this environment.' );
		}
		$decision = ( new DecisionLadder() )->evaluate( 'add a custom checkout field in WooCommerce' );
		$this->assertSame( 'companion_hooks', $decision['rung'] );
		$this->assertContains( 'woocommerce_checkout_fields', $decision['hooks'] );
	}

	/**
	 * A tagline change is a setting, not new code.
	 */
	public function test_tagline_is_a_setting(): void {
		$decision = ( new DecisionLadder() )->evaluate( 'change the site tagline to Checkout notes welcome' );
		$this->assertSame( 'configure_installed', $decision['rung'] );
		$this->assertSame( 1, $decision['risk'] );
	}

	/**
	 * Asking to edit plugin files is the patch rung.
	 */
	public function test_explicit_file_edit_is_a_patch(): void {
		$decision = ( new DecisionLadder() )->evaluate( 'please patch the plugin files in WooCommerce' );
		$this->assertSame( 'third_party_patch', $decision['rung'] );
	}

	/**
	 * The stub agent stages the checkout field and does not write it.
	 */
	public function test_stub_agent_stages_checkout_field(): void {
		if ( ! Settings::stub_allowed() ) {
			$this->markTestSkipped( 'Stub provider is disabled. Define WP_AI_AGENT_STUB_PROVIDER and WP_DEBUG.' );
		}
		$this->remove_plugin( 'wp-ai-agent-custom' );
		$previous = get_option( Settings::OPTION );
		Settings::update(
			array(
				'provider' => 'stub',
				'model'    => 'stub-1',
			)
		);

		try {
			$result = ( new AgentLoop() )->send( 1, 'add a custom checkout field in WooCommerce' );
		} finally {
			if ( is_array( $previous ) ) {
				update_option( Settings::OPTION, $previous, false );
			}
		}

		$this->assertArrayHasKey( 'change_set', $result );
		$this->assertSame( 'pending', $result['change_set']['status'] );
		$this->assertStringContainsString( 'woocommerce_checkout_fields', (string) $result['change_set']['diff'] );
		$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/plugins/wp-ai-agent-custom/wp-ai-agent-custom.php' );
	}

	/**
	 * The OpenAI adapter parses tool calls from the chat completions API.
	 */
	public function test_openai_adapter_parses_tool_calls(): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				unset( $args );
				if ( ! is_string( $url ) || ! str_contains( $url, '/chat/completions' ) ) {
					return $pre;
				}
				$body = wp_json_encode(
					array(
						'model'   => 'gpt-4o-mini',
						'choices' => array(
							array(
								'message' => array(
									'role'       => 'assistant',
									'content'    => '',
									'tool_calls' => array(
										array(
											'id'       => 'call_test',
											'type'     => 'function',
											'function' => array(
												'name'      => 'evaluate_request',
												'arguments' => '{"request":"hello"}',
											),
										),
									),
								),
							),
						),
						'usage'   => array(
							'prompt_tokens'     => 11,
							'completion_tokens' => 7,
						),
					)
				);
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);

		$provider = new OpenAiCompatibleProvider( 'openai', 'OpenAI', 'https://api.openai.com/v1' );
		$result   = $provider->complete(
			array(
				array(
					'role'    => 'user',
					'content' => 'hello',
				),
			),
			array(),
			array( 'model' => 'gpt-4o-mini' )
		);

		remove_all_filters( 'pre_http_request' );

		$this->assertSame( 'evaluate_request', $result->tool_calls[0]['name'] );
		$this->assertSame( 'hello', $result->tool_calls[0]['arguments']['request'] );
		$this->assertSame( 11, $result->prompt_tokens );
		$this->assertSame( 7, $result->completion_tokens );
	}
}
