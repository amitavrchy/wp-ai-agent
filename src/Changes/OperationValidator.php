<?php
/**
 * Rejects unsafe change-set operations before they are stored.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

use CodeSaucer\WpAiAgent\Decision\DecisionLadder;
use CodeSaucer\WpAiAgent\Support\Paths;
use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns model operations into a normalized, diffed change set.
 */
class OperationValidator {

	/**
	 * Patterns that generated PHP is not allowed to contain.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_CODE = array(
		'/\beval\s*\(/i',
		'/\bassert\s*\(/i',
		'/\bcreate_function\s*\(/i',
		'/\bshell_exec\s*\(/i',
		'/\bpassthru\s*\(/i',
		'/\bproc_open\s*\(/i',
		'/\bpopen\s*\(/i',
		'/\bsystem\s*\(/i',
		'/\bexec\s*\(/i',
		'/`[^`\n]+`/',
	);

	/**
	 * Functions generated PHP may not call, name as a callback string, or reference.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_FUNCTIONS = array(
		'eval',
		'assert',
		'create_function',
		'exec',
		'system',
		'shell_exec',
		'passthru',
		'popen',
		'proc_open',
		'pcntl_exec',
		'dl',
	);

	/**
	 * Indirect-call helpers that defeat a name-based filter.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_CALLERS = array(
		'call_user_func',
		'call_user_func_array',
		'forward_static_call',
		'forward_static_call_array',
	);

	/**
	 * File extensions write_file, rewrite_file and replace_in_file may touch.
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_EXTENSIONS = array( 'php', 'js', 'css', 'json', 'txt', 'md', 'html', 'htm', 'po', 'pot' );

	/**
	 * Options the agent may not change.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_OPTIONS = array(
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'active_plugins',
		'uninstall_plugins',
		'template',
		'stylesheet',
		'cron',
		'rewrite_rules',
	);

	/**
	 * Normalize operations for a rung that the ladder already allowed.
	 *
	 * @param array<int, mixed>    $operations Raw operations.
	 * @param string               $rung Staged rung.
	 * @param array<string, mixed> $decision Stored decision.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $operations, string $rung, array $decision ): array {
		if ( ! in_array( $rung, DecisionLadder::rungs(), true ) ) {
			throw new UserException( __( 'That approach is not one of the decision-ladder steps.', 'wp-ai-agent' ) );
		}
		if ( DecisionLadder::risk( $rung ) > (int) ( $decision['risk'] ?? 0 ) ) {
			throw new UserException(
				sprintf(
					/* translators: 1: requested approach, 2: allowed approach */
					__( '“%1$s” is riskier than the decision ladder allows (%2$s).', 'wp-ai-agent' ),
					$rung,
					(string) ( $decision['rung'] ?? '' )
				)
			);
		}
		if ( count( $operations ) < 1 || count( $operations ) > 30 ) {
			throw new UserException( __( 'A change set needs between 1 and 30 operations.', 'wp-ai-agent' ) );
		}

		$normalized = array();
		foreach ( $operations as $operation ) {
			if ( ! is_array( $operation ) || empty( $operation['type'] ) ) {
				throw new UserException( __( 'A change operation is missing its type.', 'wp-ai-agent' ) );
			}
			$normalized[] = $this->one( $operation, $rung );
		}

		$this->assert_new_plugins( $normalized, $rung );
		return $normalized;
	}

	/**
	 * Normalize one operation.
	 *
	 * @param array<string, mixed> $operation Operation.
	 * @param string               $rung Rung.
	 * @return array<string, mixed>
	 */
	private function one( array $operation, string $rung ): array {
		$type = (string) $operation['type'];
		switch ( $type ) {
			case 'write_file':
				return $this->write_file( $operation, $rung );
			case 'replace_in_file':
				return $this->replace_in_file( $operation, $rung );
			case 'rewrite_file':
				return $this->rewrite_file( $operation, $rung );
			case 'update_product':
				return ( new \CodeSaucer\WpAiAgent\Features\WooHelper() )->product_operation( (int) ( $operation['product_id'] ?? 0 ), is_array( $operation['fields'] ?? null ) ? $operation['fields'] : array() );
			case 'create_coupon':
				return ( new \CodeSaucer\WpAiAgent\Features\WooHelper() )->coupon_operation( $operation );
			case 'update_option':
				return $this->update_option( $operation );
			case 'update_post_content':
				return $this->update_post_content( $operation );
			case 'update_elementor_data':
				return $this->update_elementor( $operation );
			case 'install_plugin':
				return $this->install_plugin( $operation, $rung );
			case 'activate_plugin':
				return $this->activate_plugin( $operation );
			default:
				throw new UserException( __( 'That change operation is not supported.', 'wp-ai-agent' ) );
		}
	}

	/**
	 * Full file write, only for plugins this agent owns or is creating.
	 *
	 * @param array<string, mixed> $operation Operation.
	 * @param string               $rung Rung.
	 * @return array<string, mixed>
	 */
	private function write_file( array $operation, string $rung ): array {
		$path     = self::assert_file_type( Paths::relative( (string) ( $operation['path'] ?? '' ) ) );
		$contents = (string) ( $operation['contents'] ?? '' );
		$this->assert_size( $contents );
		$slug = Paths::plugin_slug( $path );

		if ( null === $slug ) {
			throw new UserException( __( 'Full file writes are only allowed inside a plugin this agent owns. Theme and third-party edits must be a unique find-and-replace so they can be re-applied.', 'wp-ai-agent' ) );
		}
		if ( Paths::SELF_SLUG === $slug ) {
			throw new UserException( __( 'WP AI Agent will not edit its own plugin files.', 'wp-ai-agent' ) );
		}

		$owned  = Paths::is_owned_slug( $slug );
		$exists = Paths::plugin_exists( $slug );
		if ( $exists && ! $owned ) {
			throw new UserException( __( 'That plugin is already installed. Use a hook in the companion plugin, or a find-and-replace patch if a direct edit is unavoidable.', 'wp-ai-agent' ) );
		}
		if ( ! $owned && 'new_plugin' !== $rung && Paths::COMPANION_SLUG !== $slug ) {
			throw new UserException( __( 'A brand-new plugin has to use the new-plugin step of the decision ladder.', 'wp-ai-agent' ) );
		}
		if ( Paths::COMPANION_SLUG === $slug && ! in_array( $rung, array( 'companion_hooks', 'selected_plugin', 'configure_installed', 'new_plugin' ), true ) ) {
			throw new UserException( __( 'The companion plugin is for hooks and filters, not for this step of the ladder.', 'wp-ai-agent' ) );
		}

		$this->assert_safe_php( $path, $contents );
		return $this->file_op( 'write_file', $path, $contents, false, '', '' );
	}

	/**
	 * Unique find-and-replace. Third-party targets become patches.
	 *
	 * @param array<string, mixed> $operation Operation.
	 * @param string               $rung Rung.
	 * @return array<string, mixed>
	 */
	private function replace_in_file( array $operation, string $rung ): array {
		$path    = self::assert_file_type( Paths::relative( (string) ( $operation['path'] ?? '' ) ) );
		$find    = (string) ( $operation['find'] ?? '' );
		$replace = (string) ( $operation['replace'] ?? '' );
		$slug    = Paths::plugin_slug( $path );
		if ( Paths::SELF_SLUG === $slug ) {
			throw new UserException( __( 'WP AI Agent will not edit its own plugin files.', 'wp-ai-agent' ) );
		}

		$third_party = ( null !== $slug && ! Paths::is_owned_slug( $slug ) ) || null !== Paths::theme_slug( $path );
		if ( $third_party && 'third_party_patch' !== $rung ) {
			throw new UserException( __( 'Editing that file is a third-party patch. The decision ladder did not allow it. Use a hook in the companion plugin instead.', 'wp-ai-agent' ) );
		}

		$absolute = Paths::absolute( $path );
		if ( ! is_file( $absolute ) ) {
			throw new UserException( __( 'The file to patch does not exist yet. Create new files in the companion plugin.', 'wp-ai-agent' ) );
		}
		$before = (string) file_get_contents( $absolute );
		$pairs  = array();
		if ( isset( $operation['replacements'] ) && is_array( $operation['replacements'] ) ) {
			foreach ( $operation['replacements'] as $pair ) {
				if ( is_array( $pair ) ) {
					$pairs[] = array( (string) ( $pair['find'] ?? '' ), (string) ( $pair['replace'] ?? '' ) );
				}
			}
		}
		if ( ! $pairs ) {
			$pairs[] = array( $find, $replace );
		}
		$after = $before;
		foreach ( $pairs as $pair ) {
			$after = Differ::replace_once( $after, $pair[0], $pair[1] );
		}
		$this->assert_size( $after );
		$this->assert_safe_php( $path, $after, $before );

		$target_type = null !== Paths::theme_slug( $path ) ? 'theme' : 'plugin';
		$target      = 'theme' === $target_type ? (string) Paths::theme_slug( $path ) : Paths::plugin_basename_for_slug( (string) $slug );

		return $this->file_op( 'replace_in_file', $path, $after, $third_party, $target_type, $target );
	}

	/**
	 * Replace a whole third-party file. Approval requires a second confirmation.
	 *
	 * @param array<string, mixed> $operation Operation.
	 * @param string               $rung Rung.
	 * @return array<string, mixed>
	 */
	private function rewrite_file( array $operation, string $rung ): array {
		if ( 'third_party_patch' !== $rung ) {
			throw new UserException( __( 'Replacing a whole third-party file is only allowed on the patch step, and it still needs an extra confirmation when you approve.', 'wp-ai-agent' ) );
		}
		$path = self::assert_file_type( Paths::relative( (string) ( $operation['path'] ?? '' ) ) );
		$slug = Paths::plugin_slug( $path );
		if ( Paths::SELF_SLUG === $slug || ( null !== $slug && Paths::is_owned_slug( $slug ) ) ) {
			throw new UserException( __( 'Owned plugins can be rewritten with write_file. rewrite_file is for third-party files.', 'wp-ai-agent' ) );
		}
		$absolute = Paths::absolute( $path );
		if ( ! is_file( $absolute ) ) {
			throw new UserException( __( 'That file does not exist.', 'wp-ai-agent' ) );
		}
		$contents = (string) ( $operation['contents'] ?? '' );
		$this->assert_size( $contents );
		$this->assert_safe_php( $path, $contents, (string) file_get_contents( $absolute ) );
		$target_type = null !== Paths::theme_slug( $path ) ? 'theme' : 'plugin';
		$target      = 'theme' === $target_type ? (string) Paths::theme_slug( $path ) : Paths::plugin_basename_for_slug( (string) $slug );
		$op          = $this->file_op( 'rewrite_file', $path, $contents, true, $target_type, $target );
		$op['rewrite'] = true;
		return $op;
	}

	/**
	 * @param array<string, mixed> $operation Operation.
	 * @return array<string, mixed>
	 */
	private function update_option( array $operation ): array {
		$name = (string) ( $operation['name'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_:-]{1,191}$/', $name ) ) {
			throw new UserException( __( 'That option name is not allowed.', 'wp-ai-agent' ) );
		}
		if ( in_array( $name, self::BLOCKED_OPTIONS, true ) || str_starts_with( $name, 'wpaa_' ) ) {
			throw new UserException( __( 'That option is protected.', 'wp-ai-agent' ) );
		}
		if ( preg_match( '/pass(word)?|secret|api[_-]?key|auth_key|salt|nonce|token/i', $name ) ) {
			throw new UserException( __( 'Options that look like secrets cannot be changed by the agent.', 'wp-ai-agent' ) );
		}
		if ( ! array_key_exists( 'value', $operation ) ) {
			throw new UserException( __( 'The option update is missing a value.', 'wp-ai-agent' ) );
		}
		$value = $operation['value'];
		if ( is_object( $value ) ) {
			throw new UserException( __( 'Option values must be text, numbers, or arrays.', 'wp-ai-agent' ) );
		}
		$encoded = wp_json_encode( $value );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > 100000 ) {
			throw new UserException( __( 'That option value is too large.', 'wp-ai-agent' ) );
		}

		$existed = $this->option_exists( $name );
		$before  = $existed ? (string) wp_json_encode( get_option( $name ) ) : '';
		return array(
			'type'    => 'update_option',
			'name'    => $name,
			'value'   => $value,
			'diff'    => Differ::diff( $before, (string) $encoded, 'option:' . $name ),
			'existed' => $existed,
		);
	}

	/**
	 * @param array<string, mixed> $operation Operation.
	 * @return array<string, mixed>
	 */
	private function update_post_content( array $operation ): array {
		$post_id = (int) ( $operation['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new UserException( __( 'That post does not exist.', 'wp-ai-agent' ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			throw new UserException( __( 'You cannot edit that post.', 'wp-ai-agent' ) );
		}
		$content = (string) ( $operation['content'] ?? '' );
		$this->assert_size( $content );
		if ( str_contains( $content, '<!-- wp:' ) && function_exists( 'parse_blocks' ) ) {
			$blocks = parse_blocks( $content );
			if ( ! $blocks ) {
				throw new UserException( __( 'That block markup could not be parsed.', 'wp-ai-agent' ) );
			}
			$content = serialize_blocks( $blocks );
		}
		return array(
			'type'    => 'update_post_content',
			'post_id' => $post_id,
			'content' => $content,
			'diff'    => Differ::diff( (string) $post->post_content, $content, 'post:' . $post_id ),
		);
	}

	/**
	 * @param array<string, mixed> $operation Operation.
	 * @return array<string, mixed>
	 */
	private function update_elementor( array $operation ): array {
		$post_id = (int) ( $operation['post_id'] ?? 0 );
		if ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			throw new UserException( __( 'That post does not exist.', 'wp-ai-agent' ) );
		}
		$data = $operation['data'] ?? '';
		if ( is_array( $data ) ) {
			$data = wp_json_encode( $data );
		}
		$data = (string) $data;
		$this->assert_size( $data );
		$decoded = json_decode( $data, true );
		if ( ! is_array( $decoded ) ) {
			throw new UserException( __( 'Elementor data must be a JSON array.', 'wp-ai-agent' ) );
		}
		$before = (string) get_post_meta( $post_id, '_elementor_data', true );
		return array(
			'type'    => 'update_elementor_data',
			'post_id' => $post_id,
			'data'    => $data,
			'diff'    => Differ::diff( $before, $data, 'post:' . $post_id . ':_elementor_data' ),
		);
	}

	/**
	 * @param array<string, mixed> $operation Operation.
	 * @param string               $rung Rung.
	 * @return array<string, mixed>
	 */
	private function install_plugin( array $operation, string $rung ): array {
		if ( 'install_from_wporg' !== $rung ) {
			throw new UserException( __( 'Installing a plugin is only allowed on the WordPress.org step of the ladder.', 'wp-ai-agent' ) );
		}
		$slug = sanitize_key( (string) ( $operation['slug'] ?? '' ) );
		if ( ! preg_match( '/^[a-z0-9-]{2,60}$/', $slug ) ) {
			throw new UserException( __( 'That plugin slug is not valid.', 'wp-ai-agent' ) );
		}
		if ( Paths::SELF_SLUG === $slug ) {
			throw new UserException( __( 'That plugin cannot be installed by the agent.', 'wp-ai-agent' ) );
		}
		return array(
			'type'     => 'install_plugin',
			'slug'     => $slug,
			'activate' => ! empty( $operation['activate'] ),
			'diff'     => sprintf( "+ install %s from WordPress.org\n", $slug ),
		);
	}

	/**
	 * @param array<string, mixed> $operation Operation.
	 * @return array<string, mixed>
	 */
	private function activate_plugin( array $operation ): array {
		$plugin = (string) ( $operation['plugin'] ?? '' );
		if ( ! preg_match( '#^[a-z0-9\-]+(/[a-z0-9\-]+\.php)?$#', $plugin ) && ! preg_match( '#^[a-z0-9\-]+\.php$#', $plugin ) ) {
			throw new UserException( __( 'That plugin file cannot be activated.', 'wp-ai-agent' ) );
		}
		if ( str_starts_with( $plugin, Paths::SELF_SLUG . '/' ) ) {
			throw new UserException( __( 'WP AI Agent will not change its own activation.', 'wp-ai-agent' ) );
		}
		return array(
			'type'   => 'activate_plugin',
			'plugin' => $plugin,
			'diff'   => sprintf( "+ activate %s\n", $plugin ),
		);
	}

	/**
	 * New plugin directories must include a plugin header.
	 *
	 * @param array<int, array<string, mixed>> $operations Operations.
	 * @param string                           $rung Rung.
	 */
	private function assert_new_plugins( array $operations, string $rung ): void {
		$slugs = array();
		foreach ( $operations as $operation ) {
			if ( 'write_file' !== $operation['type'] ) {
				continue;
			}
			$slug = Paths::plugin_slug( (string) $operation['path'] );
			if ( null === $slug || Paths::is_owned_slug( $slug ) || Paths::plugin_exists( $slug ) ) {
				continue;
			}
			$slugs[ $slug ] = true;
		}
		foreach ( array_keys( $slugs ) as $slug ) {
			if ( 'new_plugin' !== $rung ) {
				throw new UserException( __( 'Creating a plugin directory requires the new-plugin step.', 'wp-ai-agent' ) );
			}
			$header = false;
			foreach ( $operations as $operation ) {
				if ( 'write_file' === $operation['type'] && Paths::plugin_slug( (string) $operation['path'] ) === $slug && preg_match( '/Plugin Name\s*:/i', (string) $operation['contents'] ) ) {
					$header = true;
				}
			}
			if ( ! $header ) {
				throw new UserException( __( 'A new plugin needs a main file with a Plugin Name header.', 'wp-ai-agent' ) );
			}
		}
	}

	/**
	 * Build a file operation with a diff against the current file.
	 *
	 * @param string $type Operation type.
	 * @param string $path Relative path.
	 * @param string $contents New contents.
	 * @param bool   $patch Whether to store a re-applicable patch.
	 * @param string $target_type plugin or theme.
	 * @param string $target Upgrade target.
	 * @return array<string, mixed>
	 */
	private function file_op( string $type, string $path, string $contents, bool $patch, string $target_type, string $target ): array {
		$absolute = Paths::absolute( $path );
		$before   = is_file( $absolute ) ? (string) file_get_contents( $absolute ) : '';
		return array(
			'type'        => $type,
			'path'        => $path,
			'contents'    => $contents,
			'base_hash'   => is_file( $absolute ) ? sha1( $before ) : '',
			'diff'        => Differ::diff( $before, $contents, $path ),
			'patch'         => $patch,
			'target_type'   => $target_type,
			'target'        => $target,
			'base_contents' => $patch ? $before : '',
		);
	}

	/**
	 * @param string $contents File contents.
	 */
	private function assert_size( string $contents ): void {
		if ( strlen( $contents ) > 400000 ) {
			throw new UserException( __( 'That file is larger than 400KB.', 'wp-ai-agent' ) );
		}
	}

	/**
	 * Only known text file types, and no dot-files or dot-directories (.htaccess, .user.ini).
	 *
	 * @param string $path Relative path that already passed Paths::relative().
	 * @return string The same path.
	 */
	public static function assert_file_type( string $path ): string {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( str_starts_with( $segment, '.' ) ) {
				throw new UserException( __( 'The agent cannot write dot-files or files inside dot-folders, such as .htaccess or .user.ini.', 'wp-ai-agent' ) );
			}
		}
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, self::ALLOWED_EXTENSIONS, true ) ) {
			throw new UserException(
				sprintf(
					/* translators: %s: list of file extensions */
					__( 'The agent can only write these file types: %s.', 'wp-ai-agent' ),
					implode( ', ', self::ALLOWED_EXTENSIONS )
				)
			);
		}
		return $path;
	}

	/**
	 * Reject dangerous generated PHP.
	 *
	 * For patches to existing files, $before is the current file: only constructs that
	 * the change adds are rejected, so third-party code that already uses, say,
	 * call_user_func can still be patched.
	 *
	 * @param string $path Relative path.
	 * @param string $contents File contents.
	 * @param string $before Current contents of the file being patched, if any.
	 */
	private function assert_safe_php( string $path, string $contents, string $before = '' ): void {
		if ( ! str_ends_with( strtolower( $path ), '.php' ) ) {
			return;
		}
		foreach ( self::BLOCKED_CODE as $pattern ) {
			$added = (int) preg_match_all( $pattern, $contents );
			$had   = '' === $before ? 0 : (int) preg_match_all( $pattern, $before );
			if ( $added > $had ) {
				throw new UserException( __( 'Generated PHP cannot use eval, shell commands, or similar functions. Ask for a WordPress API instead.', 'wp-ai-agent' ) );
			}
		}

		$new = array_count_values( self::php_violations( $contents ) );
		$old = '' === $before ? array() : array_count_values( self::php_violations( $before ) );
		foreach ( $new as $violation => $count ) {
			if ( $count > ( $old[ $violation ] ?? 0 ) ) {
				throw new UserException( self::violation_message( (string) $violation ) );
			}
		}
	}

	/**
	 * Token-level scan for calls that a regex can miss.
	 *
	 * @param string $code PHP source.
	 * @return array<int, string> One entry per violation, such as "call:system" or "variable-call".
	 */
	public static function php_violations( string $code ): array {
		$tokens = array();
		foreach ( token_get_all( $code ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

		$blocked  = array_merge( self::BLOCKED_FUNCTIONS, self::BLOCKED_CALLERS );
		$fq_name  = defined( 'T_NAME_FULLY_QUALIFIED' ) ? T_NAME_FULLY_QUALIFIED : -1;
		$nullsafe = defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ? T_NULLSAFE_OBJECT_OPERATOR : -1;
		$out      = array();
		$count    = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$prev  = $i > 0 ? $tokens[ $i - 1 ] : null;
			$next  = $i + 1 < $count ? $tokens[ $i + 1 ] : null;

			if ( '`' === $token ) {
				$out[] = 'backtick';
				continue;
			}

			if ( '(' === $token && null !== $prev ) {
				// $f(...), $obj->$m(...), Cls::$m(...), $arr['k'](...), (expr)(...), f()(...).
				if ( is_array( $prev ) && T_VARIABLE === $prev[0] ) {
					$before_var = $i > 1 ? $tokens[ $i - 2 ] : null;
					if ( ! ( is_array( $before_var ) && T_NEW === $before_var[0] ) ) {
						$out[] = 'variable-call';
					}
				} elseif ( ']' === $prev || ')' === $prev ) {
					$out[] = 'variable-call';
				}
				continue;
			}

			if ( ! is_array( $token ) ) {
				continue;
			}

			if ( T_EVAL === $token[0] ) {
				$out[] = 'call:eval';
				continue;
			}

			if ( in_array( $token[0], array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ), true ) ) {
				$j = $i + 1;
				while ( $j < $count && '(' === $tokens[ $j ] ) {
					++$j;
				}
				if ( $j < $count && is_array( $tokens[ $j ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
					$target = self::string_value( $tokens[ $j ][1] );
					if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $target ) || preg_match( '#^(data|php|phar|expect|zip|glob|ftp)s?:#i', $target ) ) {
						$out[] = 'remote-include';
					}
				}
				continue;
			}

			if ( T_STRING === $token[0] || $fq_name === $token[0] ) {
				$name = strtolower( ltrim( $token[1], '\\' ) );
				if ( str_contains( $name, '\\' ) || ! in_array( $name, $blocked, true ) ) {
					continue;
				}
				// Method calls, declarations, and class constants are not the global function.
				if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, $nullsafe, T_DOUBLE_COLON, T_FUNCTION, T_CONST ), true ) ) {
					continue;
				}
				if ( in_array( $name, self::BLOCKED_CALLERS, true ) ) {
					$out[] = 'caller:' . $name;
				} elseif ( '(' === $next ) {
					$out[] = 'call:' . $name;
				}
				continue;
			}

			if ( T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
				// Only start at the first literal of a 'a' . 'b' chain.
				if ( '.' === $prev && $i > 1 && is_array( $tokens[ $i - 2 ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i - 2 ][0] ) {
					continue;
				}
				$value = self::string_value( $token[1] );
				$j     = $i;
				while ( $j + 2 < $count && '.' === $tokens[ $j + 1 ] && is_array( $tokens[ $j + 2 ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j + 2 ][0] ) {
					$value .= self::string_value( $tokens[ $j + 2 ][1] );
					$j     += 2;
				}
				$name = strtolower( ltrim( trim( $value ), '\\' ) );
				if ( in_array( $name, $blocked, true ) ) {
					$out[] = 'string:' . $name;
				}
			}
		}
		return $out;
	}

	/**
	 * Value of a quoted PHP string literal, close enough for name matching.
	 *
	 * @param string $literal Literal including quotes.
	 */
	private static function string_value( string $literal ): string {
		$quote = substr( $literal, 0, 1 );
		$inner = substr( $literal, 1, -1 );
		if ( '"' === $quote ) {
			return stripcslashes( $inner );
		}
		return str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner );
	}

	/**
	 * Plain-language reason for a violation.
	 *
	 * @param string $violation Violation key.
	 */
	private static function violation_message( string $violation ): string {
		if ( 'variable-call' === $violation ) {
			return __( 'Generated PHP cannot call a function through a variable (for example $f()). Call the WordPress function by name instead.', 'wp-ai-agent' );
		}
		if ( 'remote-include' === $violation ) {
			return __( 'Generated PHP cannot include or require remote URLs or stream wrappers.', 'wp-ai-agent' );
		}
		if ( str_starts_with( $violation, 'caller:' ) ) {
			return __( 'Generated PHP cannot use call_user_func, call_user_func_array, or forward_static_call. Call the function by name instead.', 'wp-ai-agent' );
		}
		if ( str_starts_with( $violation, 'string:' ) ) {
			return __( 'Generated PHP cannot pass eval, shell commands, or similar functions as a callback name.', 'wp-ai-agent' );
		}
		return __( 'Generated PHP cannot use eval, shell commands, or similar functions. Ask for a WordPress API instead.', 'wp-ai-agent' );
	}

	/**
	 * Whether an option row exists, including options whose value is false.
	 *
	 * @param string $name Option name.
	 */
	private function option_exists( string $name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null !== $found;
	}
}
