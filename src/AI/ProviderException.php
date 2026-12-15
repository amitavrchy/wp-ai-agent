<?php
/**
 * Provider call failure.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The model request failed before a completion existed.
 */
class ProviderException extends \RuntimeException {
}
