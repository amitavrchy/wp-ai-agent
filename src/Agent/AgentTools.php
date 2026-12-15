<?php
/**
 * Built-in agent tools.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Agent;

use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Features\FeatureTools;
use CodeSaucer\WpAiAgent\Decision\DecisionLadder;
use CodeSaucer\WpAiAgent\Decision\DecisionStore;
use CodeSaucer\WpAiAgent\Debug\DebugCenter;
use CodeSaucer\WpAiAgent\Files\FileTools;
use CodeSaucer\WpAiAgent\Plugins\WordPressOrg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the tools the decision ladder and safety pipeline expose.
 */
class AgentTools {

	/**
	 * Fill a registry.
	 *
	 * @param ToolRegistry $tools Registry.
	 */
	public static function register( ToolRegistry $tools ): void {
		$object = array(
			'type'       => 'object',
			'properties' => array(),
		);

		$tools->register(
			'evaluate_request',
			'Run the decision ladder. Call this before any other tool. Follow the rung it returns.',
			array(
				'type'       => 'object',
				'properties' => array(
					'request'    => array(
						'type'        => 'string',
						'description' => 'The administrator request, in their words.',
					),
					'allow_code' => array(
						'type'        => 'boolean',
						'description' => 'True only after search_wordpress_org found nothing that fits.',
					),
				),
				'required'   => array( 'request' ),
			),
			static function ( array $args, int $user_id, string $preferred ): array {
				$request = (string) ( $args['request'] ?? '' );
				$allow   = ! empty( $args['allow_code'] );
				$result  = ( new DecisionLadder() )->evaluate( $request, $preferred, $allow );
				DecisionStore::remember( $user_id, $result );
				return array(
					'ok'       => true,
					'decision' => $result,
				);
			}
		);

		$tools->register(
			'list_installed_plugins',
			'List installed plugins and whether they are active.',
			$object,
			static function (): array {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$items = array();
				foreach ( get_plugins() as $file => $data ) {
					$items[] = array(
						'file'   => $file,
						'name'   => (string) ( $data['Name'] ?? $file ),
						'active' => is_plugin_active( $file ),
					);
				}
				return array(
					'ok'      => true,
					'plugins' => $items,
				);
			}
		);

		$tools->register(
			'search_wordpress_org',
			'Search the WordPress.org plugin directory. Does not install anything.',
			array(
				'type'       => 'object',
				'properties' => array(
					'query' => array( 'type' => 'string' ),
				),
				'required'   => array( 'query' ),
			),
			static function ( array $args ): array {
				return array(
					'ok'      => true,
					'plugins' => ( new WordPressOrg() )->search( (string) ( $args['query'] ?? '' ) ),
				);
			}
		);

		$tools->register(
			'list_files',
			'List a directory under wp-content. Path is relative to wp-content.',
			array(
				'type'       => 'object',
				'properties' => array(
					'path' => array( 'type' => 'string' ),
				),
			),
			static function ( array $args ): array {
				return array(
					'ok'    => true,
					'files' => ( new FileTools() )->list_dir( (string) ( $args['path'] ?? '' ) ),
				);
			}
		);

		$tools->register(
			'read_file',
			'Read a text file under wp-content. Writes are not allowed with this tool.',
			array(
				'type'       => 'object',
				'properties' => array(
					'path' => array( 'type' => 'string' ),
				),
				'required'   => array( 'path' ),
			),
			static function ( array $args ): array {
				$contents = ( new FileTools() )->read( (string) ( $args['path'] ?? '' ) );
				if ( strlen( $contents ) > 20000 ) {
					$contents = substr( $contents, 0, 20000 ) . "\n…";
				}
				return array(
					'ok'       => true,
					'contents' => $contents,
				);
			}
		);

		$tools->register(
			'search_files',
			'Search plugins and themes for a substring.',
			array(
				'type'       => 'object',
				'properties' => array(
					'query' => array( 'type' => 'string' ),
					'path'  => array( 'type' => 'string' ),
				),
				'required'   => array( 'query' ),
			),
			static function ( array $args ): array {
				return array(
					'ok'   => true,
					'hits' => ( new FileTools() )->search( (string) ( $args['query'] ?? '' ), (string) ( $args['path'] ?? '' ) ),
				);
			}
		);

		$tools->register(
			'read_post',
			'Read a post, including Gutenberg content and Elementor JSON when present.',
			array(
				'type'       => 'object',
				'properties' => array(
					'post_id' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'post_id' ),
			),
			static function ( array $args ): array {
				$post_id = (int) ( $args['post_id'] ?? 0 );
				$post    = get_post( $post_id );
				if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
					return array(
						'ok'    => false,
						'error' => 'That post is not available.',
					);
				}
				$elementor = get_post_meta( $post_id, '_elementor_data', true );
				return array(
					'ok'             => true,
					'post_title'     => $post->post_title,
					'post_type'      => $post->post_type,
					'post_content'   => $post->post_content,
					'elementor_data' => is_string( $elementor ) ? $elementor : '',
				);
			}
		);

		$tools->register(
			'stage_change_set',
			'Stage a change for the administrator to approve. This does not write any files. Stop after one successful stage.',
			array(
				'type'       => 'object',
				'properties' => array(
					'title'      => array( 'type' => 'string' ),
					'summary'    => array( 'type' => 'string' ),
					'rung'       => array( 'type' => 'string' ),
					'operations' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
				'required'   => array( 'title', 'rung', 'operations' ),
			),
			static function ( array $args, int $user_id ): array {
				$change = ( new Pipeline() )->stage( $user_id, $args );
				return array(
					'ok'            => true,
					'change_set_id' => $change['id'],
					'change_set'    => $change,
					'note'          => 'Staged only. The administrator must approve before anything is written.',
				);
			}
		);

		$tools->register(
			'read_debug_log',
			'Read the tail of wp-content/debug.log and captured admin errors.',
			$object,
			static function (): array {
				return array(
					'ok'    => true,
					'debug' => ( new DebugCenter() )->snapshot(),
				);
			}
		);

		FeatureTools::register( $tools );
	}
}
