<?php
/**
 * Tool-calling loop.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Agent;

use CodeSaucer\WpAiAgent\AI\ProviderCalls;
use CodeSaucer\WpAiAgent\AI\ProviderException;
use CodeSaucer\WpAiAgent\AI\ProviderRegistry;
use CodeSaucer\WpAiAgent\Features\Language;
use CodeSaucer\WpAiAgent\Database;
use CodeSaucer\WpAiAgent\Extensions\ExtensionPoints;
use CodeSaucer\WpAiAgent\Licensing\Access;
use CodeSaucer\WpAiAgent\Log\UsageLog;
use CodeSaucer\WpAiAgent\Settings\Settings;
use CodeSaucer\WpAiAgent\Support\Query;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends a message, runs tools, and stops when a change set is staged.
 */
class AgentLoop {

	private const MAX_STEPS = 6;

	/**
	 * Handle one administrator message.
	 *
	 * @param int    $user_id User id.
	 * @param string $message Message.
	 * @param string $preferred_plugin Optional plugin basename or slug.
	 * @return array<string, mixed>
	 */
	public function send( int $user_id, string $message, string $preferred_plugin = '', ?callable $emit = null ): array {
		// Premium only. Covers the JSON and the streaming (emit) paths.
		Access::assert_premium();
		$message = trim( $message );
		if ( '' === $message ) {
			throw new UserException( __( 'Write a request first.', 'wp-ai-agent' ) );
		}
		if ( strlen( $message ) > 8000 ) {
			throw new UserException( __( 'That request is too long.', 'wp-ai-agent' ) );
		}
		$this->rate_limit( $user_id );

		$registry = new ProviderRegistry();
		/**
		 * Registers extra providers.
		 *
		 * @param ProviderRegistry $registry Registry.
		 */
		do_action( 'wp_ai_agent_register_providers', $registry );
		$provider = $registry->current();
		if ( ! $provider->is_available() ) {
			throw new UserException( __( 'That provider is not ready. Add an API key in Settings, or connect it under Settings → Connectors on WordPress 7.0.', 'wp-ai-agent' ) );
		}

		$tools = new ToolRegistry();
		AgentTools::register( $tools );
		/**
		 * Registers extra tools. WooCommerce chat, explain-this-plugin, and similar features belong here.
		 *
		 * @param ToolRegistry $tools Registry.
		 */
		do_action( 'wp_ai_agent_register_tools', $tools );

		$session = $this->session_id( $user_id );
		$this->store_message( $session, $user_id, 'user', $message, 0 );

		$history = array(
			array(
				'role'    => 'system',
				'content' => ExtensionPoints::system_prompt( $this->system_prompt() . "\n\n" . Language::instruction( $message ), array( 'preferred_plugin' => $preferred_plugin ) ),
			),
		);
		foreach ( $this->history( $user_id, $session ) as $row ) {
			$history[] = array(
				'role'    => (string) $row['role'],
				'content' => (string) $row['content'],
			);
		}

		$change    = null;
		$reply     = '';
		$model     = Settings::model();
		$steps     = 0;
		$staged_id = 0;

		try {
			while ( $steps < self::MAX_STEPS ) {
				++$steps;
				if ( null !== $emit ) {
					$emit( 'status', array( 'step' => $steps ) );
				}
				$on_text    = null;
				if ( null !== $emit ) {
					$on_text = static function ( string $delta ) use ( $emit ): void {
						$emit( 'token', array( 'text' => $delta ) );
					};
				}
				$completion = ProviderCalls::run(
					$provider,
					$history,
					$tools->definitions(),
					array( 'model' => $model ),
					$on_text
				);
				UsageLog::record(
					$user_id,
					$provider->id(),
					$completion->model,
					$completion->prompt_tokens,
					$completion->completion_tokens,
					$completion->reported_cost
				);

				if ( ! $completion->tool_calls || $staged_id ) {
					$reply = '' !== $completion->text ? $completion->text : $reply;
					break;
				}

				$history[] = array(
					'role'       => 'assistant',
					'content'    => $completion->text,
					'tool_calls' => $completion->tool_calls,
				);

				foreach ( $completion->tool_calls as $call ) {
					$name    = (string) ( $call['name'] ?? '' );
					$args    = isset( $call['arguments'] ) && is_array( $call['arguments'] ) ? $call['arguments'] : array();
					$result  = $tools->dispatch( $name, $args, $user_id, $preferred_plugin );
					$encoded = (string) wp_json_encode( $result );
					if ( strlen( $encoded ) > 20000 ) {
						$encoded = substr( $encoded, 0, 20000 );
					}
					$history[] = array(
						'role'         => 'tool',
						'name'         => $name,
						'tool_call_id' => (string) ( $call['id'] ?? '' ),
						'content'      => $encoded,
					);
					if ( ! empty( $result['change_set'] ) && is_array( $result['change_set'] ) ) {
						$change    = $result['change_set'];
						$staged_id = (int) $result['change_set_id'];
					}
				}
			}
		} catch ( ProviderException $e ) {
			throw new UserException( $e->getMessage() );
		}

		if ( '' === $reply ) {
			$reply = $staged_id
				? __( 'I staged a change. Review the diff and approve it. Nothing has been written yet.', 'wp-ai-agent' )
				: __( 'I could not finish that. Try a more specific request.', 'wp-ai-agent' );
		}

		$this->store_message( $session, $user_id, 'assistant', $reply, $staged_id );

		return array(
			'reply'      => $reply,
			'change_set' => $change,
			'messages'   => $this->history( $user_id, $session ),
		);
	}

	/**
	 * Messages for the current session.
	 *
	 * @param int $user_id User id.
	 * @return array<int, array<string, mixed>>
	 */
	public function transcript( int $user_id ): array {
		return $this->history( $user_id, $this->session_id( $user_id ) );
	}

	/**
	 * Start a fresh session.
	 *
	 * @param int $user_id User id.
	 */
	public function clear( int $user_id ): void {
		update_user_meta( $user_id, 'wpaa_session_id', wp_generate_password( 16, false, false ) );
	}

	/**
	 * System prompt. Filtered for future multi-language chat.
	 */
	private function system_prompt(): string {
		$prompt = $this->base_prompt();
		$woo    = new \CodeSaucer\WpAiAgent\Features\WooHelper();
		if ( $woo->available() ) {
			$prompt .= "\n" . ( $woo->checkout_uses_block()
				? 'This site\'s checkout page uses the WooCommerce Checkout block.'
				: 'This site\'s checkout page uses the classic [woocommerce_checkout] shortcode, not the Checkout block.' );
		}
		return $prompt;
	}

	/**
	 * Static part of the system prompt.
	 */
	private function base_prompt(): string {
		return <<<'PROMPT'
You are WP AI Agent inside wp-admin. You help an administrator change their WordPress site. You never write files yourself. You stage a change set, and the administrator approves it. Until they approve, say clearly that nothing has been written.

Decision ladder, in order. Call evaluate_request before any other tool and follow its rung. Do not pick a riskier rung than the one it returns.
1. selected_plugin — the administrator named a plugin. Use its settings and hooks.
2. configure_installed — an installed plugin already does this. Do not edit its files.
3. install_from_wporg — search WordPress.org, then stage install_plugin. Never invent a download URL.
4. companion_hooks — custom behavior goes in wp-content/plugins/wp-ai-agent-custom using actions and filters.
5. new_plugin — a separate plugin when the feature should stand alone. Include a Plugin Name header.
6. third_party_patch — last resort. Prefer replace_in_file. You may pass replacements as a list to change several unique snippets, which becomes a multi-hunk patch. rewrite_file replaces a whole third-party file and the administrator must confirm that separately. It is still stored as a patch.

Paths are relative to wp-content and start with plugins/ or themes/. Do not edit the wp-ai-agent plugin. Do not use eval, shell commands, or remote code. Generated PHP must start with <?php and check ABSPATH.

Use detect_conflicts, bisect_plugins, scan_site, explain_code, woo_report, woo_orders, and woo_products when they match the request. WooCommerce price and coupon changes must be staged with update_product or create_coupon operations.
WooCommerce checkout fields: when the checkout page uses the Checkout block, the woocommerce_checkout_fields filter and other classic checkout hooks have no effect. Register block checkout fields with woocommerce_register_additional_checkout_field (WooCommerce 8.9+) on the woocommerce_init action, guarded by function_exists, and keep the classic hooks for shortcode checkouts. If a request cannot be done for the block checkout, say so honestly instead of staging a change that will not show up.
GitHub export is a button in the admin screen, not a tool.
If a debug error is in code this agent wrote, say that in plain language before proposing a fix, and send the fix through stage_change_set.
After a successful stage_change_set, stop calling tools and summarize what you staged.
PROMPT;
	}

	/**
	 * @param int $user_id User id.
	 */
	private function session_id( int $user_id ): string {
		$session = (string) get_user_meta( $user_id, 'wpaa_session_id', true );
		if ( '' === $session ) {
			$session = wp_generate_password( 16, false, false );
			update_user_meta( $user_id, 'wpaa_session_id', $session );
		}
		return $session;
	}

	/**
	 * Limit chat requests for one administrator.
	 *
	 * @param int $user_id User id.
	 * @throws UserException When the limit is exceeded.
	 */
	private function rate_limit( int $user_id ): void {
		$key   = 'wpaa_rl_' . $user_id;
		$count = (int) get_transient( $key );
		if ( $count > 30 ) {
			throw new UserException( __( 'Too many requests in a few minutes. Wait and try again.', 'wp-ai-agent' ) );
		}
		set_transient( $key, $count + 1, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Recent messages for one session.
	 *
	 * @param int    $user_id User id.
	 * @param string $session Session id.
	 * @return array<int, array<string, mixed>>
	 */
	private function history( int $user_id, string $session ): array {
		$table = Database::table( 'messages' );
		$rows  = Query::all(
			"SELECT * FROM {$table} WHERE user_id = %d AND session_id = %s ORDER BY id DESC LIMIT %d",
			$user_id,
			$session,
			12
		);
		$rows  = array_reverse( $rows );
		$out   = array();
		foreach ( $rows as $row ) {
			$item = array(
				'id'      => (int) $row['id'],
				'role'    => (string) $row['role'],
				'content' => (string) $row['content'],
			);
			if ( ! empty( $row['change_set_id'] ) ) {
				$change = ( new \CodeSaucer\WpAiAgent\Changes\Pipeline() )->get( (int) $row['change_set_id'], true );
				if ( $change ) {
					$item['change_set'] = $change;
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @param string $session Session id.
	 * @param int    $user_id User id.
	 * @param string $role Role.
	 * @param string $content Content.
	 * @param int    $change_set_id Change set id.
	 */
	private function store_message( string $session, int $user_id, string $role, string $content, int $change_set_id ): void {
		Query::insert(
			'messages',
			array(
				'session_id'    => $session,
				'user_id'       => $user_id,
				'role'          => $role,
				'content'       => $content,
				'change_set_id' => $change_set_id,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s' )
		);
	}
}
