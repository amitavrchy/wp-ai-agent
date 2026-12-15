<?php
/**
 * Decides how a feature request should be implemented.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Decision;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The safety ladder: use what is installed, then WordPress.org, then new code, then patches.
 */
class DecisionLadder {

	/**
	 * Rungs from safest reuse to last-resort edits.
	 *
	 * @return array<int, string>
	 */
	public static function rungs(): array {
		return array(
			'selected_plugin',
			'configure_installed',
			'install_from_wporg',
			'companion_hooks',
			'new_plugin',
			'third_party_patch',
		);
	}

	/**
	 * Higher numbers are riskier. A staged change may not exceed the recommended risk.
	 *
	 * @param string $rung Rung id.
	 */
	public static function risk( string $rung ): int {
		switch ( $rung ) {
			case 'third_party_patch':
				return 4;
			case 'companion_hooks':
			case 'new_plugin':
				return 3;
			case 'install_from_wporg':
				return 2;
			default:
				return 1;
		}
	}

	/**
	 * Recommend a rung for a request.
	 *
	 * @param string $request Plain-language request.
	 * @param string $preferred Plugin basename or slug the administrator picked.
	 * @param bool   $allow_code True after a WordPress.org search found nothing suitable.
	 * @return array<string, mixed>
	 */
	public function evaluate( string $request, string $preferred = '', bool $allow_code = false ): array {
		$preferred = trim( $preferred );
		$lower     = strtolower( $request );
		$match     = $this->best_installed_match( $request );
		$picked    = $this->resolve_preferred( $preferred );

		$decision = array(
			'rung'             => 'install_from_wporg',
			'risk'             => self::risk( 'install_from_wporg' ),
			'reason'           => __( 'Nothing already installed clearly does this. Search WordPress.org before writing code.', 'wp-ai-agent' ),
			'ordered_rungs'    => self::rungs(),
			'preferred_plugin' => $picked['file'] ?? '',
			'installed_match'  => $match,
			'hooks'            => array(),
			'allow_code'       => $allow_code,
		);

		if ( $picked ) {
			if ( $this->wants_file_edit( $lower ) ) {
				$decision['rung']   = 'third_party_patch';
				$decision['reason'] = sprintf(
					/* translators: %s: plugin name */
					__( 'You asked to edit %s itself. That is stored as a patch and re-applied after the plugin updates. Prefer a hook if one exists.', 'wp-ai-agent' ),
					$picked['name']
				);
			} else {
				$decision['rung']   = 'selected_plugin';
				$decision['reason'] = sprintf(
					/* translators: %s: plugin name */
					__( 'Use %s. Read its settings and hooks. Do not edit its files.', 'wp-ai-agent' ),
					$picked['name']
				);
			}
		} elseif ( $this->is_checkout_field( $lower ) && $this->is_active( 'woocommerce/woocommerce.php' ) ) {
			$decision['rung']   = 'companion_hooks';
			$decision['reason'] = __( 'WooCommerce already exposes checkout fields. Add the field from the companion plugin with woocommerce_checkout_fields. Do not edit WooCommerce.', 'wp-ai-agent' );
			$decision['hooks']  = array( 'woocommerce_checkout_fields', 'woocommerce_checkout_create_order' );
		} elseif ( str_contains( $lower, 'tagline' ) || str_contains( $lower, 'blog description' ) ) {
			$decision['rung']   = 'configure_installed';
			$decision['reason'] = __( 'The tagline is the WordPress setting blogdescription. Change that option. No plugin code is required.', 'wp-ai-agent' );
		} elseif ( str_contains( $lower, 'fatal' ) ) {
			$decision['rung']   = 'companion_hooks';
			$decision['reason'] = __( 'A fatal from generated code is fixed in the companion plugin, then checked and rolled back automatically if the site still errors.', 'wp-ai-agent' );
		} elseif ( preg_match( '/\b(new|standalone)\s+plugin\b/', $lower ) ) {
			$decision['rung']   = 'new_plugin';
			$decision['reason'] = __( 'This should be its own plugin, generated on this site, not an edit of an existing one.', 'wp-ai-agent' );
		} elseif ( $this->wants_file_edit( $lower ) ) {
			$decision['rung']   = 'third_party_patch';
			$decision['reason'] = __( 'You asked for a direct edit. It will be stored as a patch and re-applied after updates. Use this only when a hook cannot do the job.', 'wp-ai-agent' );
		} elseif ( $match && (int) $match['score'] >= 3 ) {
			$decision['rung']   = 'configure_installed';
			$decision['reason'] = sprintf(
				/* translators: %s: plugin name */
				__( '%s looks like it already covers this. Configure it, or add a hook from the companion plugin. Do not edit its files.', 'wp-ai-agent' ),
				$match['name']
			);
		} elseif ( $allow_code || $this->sounds_like_custom_code( $lower ) ) {
			$decision['rung']   = 'companion_hooks';
			$decision['reason'] = __( 'This is custom behavior. Implement it with hooks in the companion plugin wp-ai-agent-custom so other plugins can still be updated.', 'wp-ai-agent' );
		}

		$decision['risk'] = self::risk( (string) $decision['rung'] );

		/**
		 * Filters a decision-ladder result before it is stored.
		 *
		 * Conflict detection and other future checks can lower or annotate a decision.
		 * They should not raise the risk of the recommended rung.
		 *
		 * @param array<string, mixed> $decision Decision.
		 * @param string               $request Original request.
		 */
		$filtered = apply_filters( 'wp_ai_agent_decision', $decision, $request );
		if ( is_array( $filtered ) && isset( $filtered['rung'] ) && in_array( $filtered['rung'], self::rungs(), true ) ) {
			$filtered['risk'] = self::risk( (string) $filtered['rung'] );
			return $filtered;
		}

		return $decision;
	}

	/**
	 * Whether the request is asking to edit plugin files.
	 *
	 * @param string $lower Lowercased request.
	 */
	private function wants_file_edit( string $lower ): bool {
		return 1 === preg_match( '/\b(patch|modify|edit)\b.{0,40}\b(files|plugin|woocommerce|code)\b/', $lower );
	}

	/**
	 * Checkout field requests that WooCommerce can host via a hook.
	 *
	 * @param string $lower Lowercased request.
	 */
	private function is_checkout_field( string $lower ): bool {
		return str_contains( $lower, 'checkout' ) && ( str_contains( $lower, 'field' ) || str_contains( $lower, 'input' ) );
	}

	/**
	 * Requests that are site behavior rather than "install a plugin for X".
	 *
	 * @param string $lower Lowercased request.
	 */
	private function sounds_like_custom_code( string $lower ): bool {
		return 1 === preg_match( '/\b(custom|hook|shortcode|when a |after |before |field|function)\b/', $lower );
	}

	/**
	 * @param string $plugin_file Plugin basename.
	 */
	private function is_active( string $plugin_file ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $plugin_file );
	}

	/**
	 * Resolve a slug or basename to an installed plugin.
	 *
	 * @param string $preferred User selection.
	 * @return array<string, string>|null
	 */
	private function resolve_preferred( string $preferred ): ?array {
		if ( '' === $preferred ) {
			return null;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $file => $data ) {
			$slug = str_contains( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
			if ( $file === $preferred || $slug === $preferred ) {
				return array(
					'file' => $file,
					'name' => (string) ( $data['Name'] ?? $file ),
				);
			}
		}
		return null;
	}

	/**
	 * Highest keyword overlap with an installed plugin's name and description.
	 *
	 * @param string $request Request.
	 * @return array<string, mixed>|null
	 */
	private function best_installed_match( string $request ): ?array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$words = $this->keywords( $request );
		if ( ! $words ) {
			return null;
		}

		$best = null;
		foreach ( get_plugins() as $file => $data ) {
			if ( 'wp-ai-agent/wp-ai-agent.php' === $file ) {
				continue;
			}
			$name  = strtolower( (string) ( $data['Name'] ?? '' ) );
			$desc  = strtolower( (string) ( $data['Description'] ?? '' ) );
			$score = 0;
			foreach ( $words as $word ) {
				if ( str_contains( $name, $word ) ) {
					$score += 3;
				} elseif ( str_contains( $desc, $word ) ) {
					++$score;
				}
			}
			if ( $score > 0 && ( null === $best || $score > $best['score'] ) ) {
				$best = array(
					'file'  => $file,
					'name'  => (string) ( $data['Name'] ?? $file ),
					'score' => $score,
				);
			}
		}
		return $best;
	}

	/**
	 * Distinctive words from a request.
	 *
	 * @param string $request Request.
	 * @return array<int, string>
	 */
	private function keywords( string $request ): array {
		$stop = array(
			'a',
			'an',
			'the',
			'to',
			'for',
			'in',
			'on',
			'of',
			'and',
			'or',
			'with',
			'my',
			'our',
			'site',
			'wordpress',
			'please',
			'add',
			'make',
			'create',
			'want',
			'need',
			'this',
			'that',
			'from',
			'into',
			'using',
			'use',
			'can',
			'you',
			'would',
			'like',
		);
		preg_match_all( '/[a-z0-9]{4,}/', strtolower( $request ), $matches );
		$words = array();
		foreach ( $matches[0] as $word ) {
			if ( ! in_array( $word, $stop, true ) ) {
				$words[] = $word;
			}
		}
		return array_values( array_unique( $words ) );
	}
}
