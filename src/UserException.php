<?php
/**
 * A failure that is safe to show to an administrator.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Expected failure with a message an administrator can act on.
 */
class UserException extends \RuntimeException {
}
