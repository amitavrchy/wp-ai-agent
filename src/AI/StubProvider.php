<?php
/**
 * Deterministic provider for local demos and tests.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scripted tool calls. Registered only when WP_AI_AGENT_STUB_PROVIDER and WP_DEBUG are on.
 */
class StubProvider implements ProviderInterface {

	/**
	 * Provider id.
	 */
	public function id(): string {
		return 'stub';
	}

	/**
	 * Provider label.
	 */
	public function label(): string {
		return __( 'Stub (local demo)', 'wp-ai-agent' );
	}

	/**
	 * Always available once it is registered.
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * No key.
	 */
	public function requires_key(): bool {
		return false;
	}

	/**
	 * One fake model.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function list_models(): array {
		return array(
			array(
				'id'    => 'stub-1',
				'label' => 'stub-1',
			),
		);
	}

	/**
	 * Return the next scripted step for a known demo request.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools. Unused.
	 * @param array<string, mixed>             $options Options.
	 */
	public function complete( array $messages, array $tools, array $options ): Completion {
		unset( $tools, $options );
		$text       = strtolower( $this->last_user_text( $messages ) );
		$tools_done = $this->tool_names_since_user( $messages );
		$scenario   = $this->scenario( $text );

		if ( null === $scenario ) {
			return new Completion(
				__( 'Stub provider is on. Try “add a custom checkout field in WooCommerce”, “change the site tagline to Checkout notes welcome”, or “introduce a fatal error so rollback can be tested”.', 'wp-ai-agent' ),
				array(),
				12,
				24,
				'stub-1'
			);
		}

		if ( ! in_array( 'evaluate_request', $tools_done, true ) ) {
			return new Completion(
				'',
				array(
					array(
						'id'        => 'stub_eval',
						'name'      => 'evaluate_request',
						'arguments' => array(
							'request'    => $this->last_user_text( $messages ),
							'allow_code' => false,
						),
					),
				),
				20,
				10,
				'stub-1'
			);
		}

		if ( ! in_array( 'stage_change_set', $tools_done, true ) ) {
			return new Completion(
				'',
				array(
					array(
						'id'        => 'stub_stage',
						'name'      => 'stage_change_set',
						'arguments' => $scenario,
					),
				),
				40,
				80,
				'stub-1'
			);
		}

		return new Completion(
			__( 'I staged a change. Review the diff and approve it. Nothing is written until you do.', 'wp-ai-agent' ),
			array(),
			30,
			20,
			'stub-1'
		);
	}

	/**
	 * Last real user utterance.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 */
	private function last_user_text( array $messages ): string {
		$text = '';
		foreach ( $messages as $message ) {
			if ( 'user' === ( $message['role'] ?? '' ) ) {
				$text = (string) ( $message['content'] ?? '' );
			}
		}
		return $text;
	}

	/**
	 * Tool names already executed after the latest user message.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return array<int, string>
	 */
	private function tool_names_since_user( array $messages ): array {
		$names = array();
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			$role = (string) ( $messages[ $i ]['role'] ?? '' );
			if ( 'user' === $role ) {
				break;
			}
			if ( 'tool' === $role ) {
				$names[] = (string) ( $messages[ $i ]['name'] ?? '' );
			}
		}
		return $names;
	}

	/**
	 * Scripted stage_change_set arguments, or null when the prompt is unknown.
	 *
	 * @param string $text Lowercased user text.
	 * @return array<string, mixed>|null
	 */
	private function scenario( string $text ): ?array {
		if ( str_contains( $text, 'checkout' ) && str_contains( $text, 'field' ) ) {
			return array(
				'title'      => 'Add a WooCommerce checkout field',
				'summary'    => 'Adds a delivery note field with woocommerce_checkout_fields in the companion plugin.',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
						'contents' => self::checkout_plugin(),
					),
					array(
						'type'   => 'activate_plugin',
						'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
					),
				),
			);
		}

		if ( str_contains( $text, 'tagline' ) ) {
			return array(
				'title'      => 'Update the site tagline',
				'summary'    => 'Sets the WordPress tagline. No plugin files are edited.',
				'rung'       => 'configure_installed',
				'operations' => array(
					array(
						'type'  => 'update_option',
						'name'  => 'blogdescription',
						'value' => 'Checkout notes welcome',
					),
				),
			);
		}

		if ( str_contains( $text, 'undefined function' ) || str_contains( $text, 'fix this error' ) ) {
			return array(
				'title'      => 'Restore a safe companion plugin',
				'summary'    => 'Removes the undefined function and leaves the checkout field in place.',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
						'contents' => self::checkout_plugin(),
					),
					array(
						'type'   => 'activate_plugin',
						'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
					),
				),
			);
		}

		if ( str_contains( $text, 'fatal' ) ) {
			return array(
				'title'      => 'Fatal probe for rollback',
				'summary'    => 'Replaces the companion plugin with code that fatals on init so the safety pipeline can roll it back.',
				'rung'       => 'companion_hooks',
				'operations' => array(
					array(
						'type'     => 'write_file',
						'path'     => 'plugins/wp-ai-agent-custom/wp-ai-agent-custom.php',
						'contents' => self::fatal_plugin(),
					),
					array(
						'type'   => 'activate_plugin',
						'plugin' => 'wp-ai-agent-custom/wp-ai-agent-custom.php',
					),
				),
			);
		}

		return null;
	}

	/**
	 * Companion plugin that adds a checkout field without editing WooCommerce.
	 */
	public static function checkout_plugin(): string {
		return <<<'PHP'
<?php
/**
 * Plugin Name: WP AI Agent Custom
 * Description: Site-specific customizations created by WP AI Agent. This file is generated on your site and is not downloaded from a remote server.
 * Version: 0.1.0
 * Author: WP AI Agent
 * License: GPL-2.0-or-later
 * Text Domain: wp-ai-agent-custom
 *
 * @package WP_AI_Agent_Custom
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'woocommerce_checkout_fields',
	static function ( $fields ) {
		if ( ! isset( $fields['order'] ) || ! is_array( $fields['order'] ) ) {
			$fields['order'] = array();
		}
		$fields['order']['wpaa_delivery_note'] = array(
			'type'     => 'text',
			'label'    => __( 'Delivery note', 'wp-ai-agent-custom' ),
			'required' => false,
			'priority' => 120,
		);
		return $fields;
	}
);

add_action(
	'woocommerce_checkout_create_order',
	static function ( $order ) {
		if ( ! isset( $_POST['wpaa_delivery_note'] ) ) {
			return;
		}
		$note = sanitize_text_field( wp_unslash( $_POST['wpaa_delivery_note'] ) );
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_wpaa_delivery_note', $note );
		}
	}
);

// The Checkout block ignores woocommerce_checkout_fields. WooCommerce 8.9+ registers
// block checkout fields with the Additional Checkout Fields API and saves them itself.
add_action(
	'woocommerce_init',
	static function () {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'wpaa/delivery-note',
				'label'    => __( 'Delivery note', 'wp-ai-agent-custom' ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
	}
);
PHP;
	}

	/**
	 * Whether the stub can emit the reply in pieces.
	 */
	public function supports_stream(): bool {
		return true;
	}

	/**
	 * Same script as complete(), emitted in short pieces.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @param array<int, array<string, mixed>> $tools Tools.
	 * @param array<string, mixed>             $options Options.
	 * @param callable                         $on_text function(string $delta): void.
	 */
	public function complete_stream( array $messages, array $tools, array $options, callable $on_text ): Completion {
		$completion = $this->complete( $messages, $tools, $options );
		$length     = strlen( $completion->text );
		for ( $i = 0; $i < $length; $i += 24 ) {
			$on_text( substr( $completion->text, $i, 24 ) );
		}
		return $completion;
	}

	/**
	 * Companion plugin that loads, then fatals on init.
	 */
	public static function fatal_plugin(): string {
		return <<<'PHP'
<?php
/**
 * Plugin Name: WP AI Agent Custom
 * Description: Rollback probe. This file is generated locally.
 * Version: 0.1.1
 * Author: WP AI Agent
 * License: GPL-2.0-or-later
 * Text Domain: wp-ai-agent-custom
 *
 * @package WP_AI_Agent_Custom
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function () {
		wpaa_rollback_probe_undefined();
	}
);
PHP;
	}
}
