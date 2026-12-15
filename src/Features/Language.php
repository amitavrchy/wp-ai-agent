<?php
/**
 * Reply language, including Bangla and Banglish.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides which language the agent should answer in.
 */
class Language {

	/**
	 * Banglish words that are not ordinary English.
	 *
	 * @var array<int, string>
	 */
	private const BANGLISH = array(
		'ami', 'tumi', 'amra', 'tomra', 'koro', 'korte', 'chai', 'chay', 'hobe', 'hobey',
		'keno', 'kivabe', 'kemon', 'bhalo', 'kharap', 'dorkar', 'lagbe', 'dao', 'din',
		'ekta', 'eta', 'ota', 'plugin ta', 'site ta', 'thik', 'kore', 'paro', 'parba',
		'bole', 'bolen', 'jan', 'jani', 'ache', 'nei', 'na', 'ki',
	);

	/**
	 * Language code for a message: bn or en.
	 *
	 * @param string $message User text.
	 */
	public static function detect( string $message ): string {
		$choice = Settings::chat_language();
		if ( 'bn' === $choice || 'en' === $choice ) {
			return $choice;
		}
		if ( preg_match( '/\p{Bengali}/u', $message ) ) {
			return 'bn';
		}
		$lower = strtolower( $message );
		$hits  = 0;
		foreach ( self::BANGLISH as $word ) {
			if ( preg_match( '/\b' . preg_quote( $word, '/' ) . '\b/u', $lower ) ) {
				++$hits;
			}
		}
		return $hits >= 2 ? 'bn' : 'en';
	}

	/**
	 * Extra system instruction.
	 *
	 * @param string $message User text.
	 */
	public static function instruction( string $message ): string {
		if ( 'bn' === self::detect( $message ) ) {
			return 'The administrator is writing in Bangla or Banglish. Reply in Bangla (Bengali script). Keep code, file paths, hook names, and diffs in their original form. Explain the safety steps in Bangla.';
		}
		return 'Reply in the same language the administrator used. If they wrote English, reply in English.';
	}
}
