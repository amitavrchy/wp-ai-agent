<?php
/**
 * Provider registry.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

use CodeSaucer\WpAiAgent\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Built-in providers plus anything registered on wp_ai_agent_register_providers.
 */
class ProviderRegistry {

	/**
	 * @var array<string, ProviderInterface>
	 */
	private array $providers = array();

	/**
	 * Register the built-in adapters.
	 */
	public function __construct() {
		$this->register( new OpenAiCompatibleProvider( 'openai', 'OpenAI', 'https://api.openai.com/v1' ) );
		$this->register( new AnthropicProvider() );
		$this->register( new GeminiProvider() );
		$this->register( new OpenAiCompatibleProvider( 'openrouter', 'OpenRouter', 'https://openrouter.ai/api/v1' ) );
		$this->register( new OpenAiCompatibleProvider( 'custom', __( 'OpenAI-compatible endpoint', 'wp-ai-agent' ), '', false ) );
		$this->register( new WordPressCoreProvider() );

		if ( Settings::stub_allowed() ) {
			$this->register( new StubProvider() );
		}
	}

	/**
	 * Add a provider.
	 *
	 * @param ProviderInterface $provider Provider.
	 */
	public function register( ProviderInterface $provider ): void {
		$this->providers[ $provider->id() ] = $provider;
	}

	/**
	 * Provider by id.
	 *
	 * @param string $id Provider id.
	 */
	public function get( string $id ): ?ProviderInterface {
		return $this->providers[ $id ] ?? null;
	}

	/**
	 * The provider selected in settings.
	 */
	public function current(): ProviderInterface {
		$provider = $this->get( Settings::provider() );
		if ( ! $provider ) {
			throw new ProviderException( __( 'The selected AI provider is not available.', 'wp-ai-agent' ) );
		}
		return $provider;
	}

	/**
	 * Metadata for the settings screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function describe(): array {
		$out = array();
		foreach ( $this->providers as $provider ) {
			$out[] = array(
				'id'             => $provider->id(),
				'label'          => $provider->label(),
				'requires_key'   => $provider->requires_key(),
				'available'      => $provider->is_available(),
				'custom_url'     => 'custom' === $provider->id(),
				'wordpress_core' => 'wordpress' === $provider->id(),
			);
		}
		return $out;
	}
}
