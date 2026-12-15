<?php
/**
 * Trial, license states, the HTTP client, and premium gating.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Tests;

use CodeSaucer\WpAiAgent\Activator;
use CodeSaucer\WpAiAgent\Agent\AgentLoop;
use CodeSaucer\WpAiAgent\Agent\ToolRegistry;
use CodeSaucer\WpAiAgent\Licensing\Access;
use CodeSaucer\WpAiAgent\Licensing\Clock;
use CodeSaucer\WpAiAgent\Licensing\Config;
use CodeSaucer\WpAiAgent\Licensing\Gate;
use CodeSaucer\WpAiAgent\Licensing\HttpLicenseClient;
use CodeSaucer\WpAiAgent\Licensing\LicenseClientInterface;
use CodeSaucer\WpAiAgent\Licensing\LicenseManager;
use CodeSaucer\WpAiAgent\Licensing\LicenseResult;
use CodeSaucer\WpAiAgent\Licensing\MockLicenseClient;
use CodeSaucer\WpAiAgent\Licensing\Trial;
use CodeSaucer\WpAiAgent\UserException;

/**
 * Runs against the live dev site: every option touched is saved and restored.
 */
class LicensingTest extends PluginTestCase {

	/**
	 * Options saved in setUp.
	 *
	 * @var array<string, mixed>
	 */
	private array $saved = array();

	/**
	 * Fake hosts whose trial records must be removed.
	 *
	 * @var array<int, Trial>
	 */
	private array $trials = array();

	/**
	 * Filters added by a test.
	 *
	 * @var array<int, array{0: string, 1: callable}>
	 */
	private array $filters = array();

	/**
	 * Save state.
	 */
	protected function setUp(): void {
		parent::setUp();
		foreach ( array( LicenseManager::OPTION, Trial::SERVER_OPTION ) as $name ) {
			$this->saved[ $name ] = get_option( $name, null );
		}
		$this->saved['cron'] = wp_next_scheduled( LicenseManager::CRON_HOOK );
	}

	/**
	 * Restore state.
	 */
	protected function tearDown(): void {
		Clock::freeze( null );
		foreach ( $this->filters as $filter ) {
			remove_filter( $filter[0], $filter[1] );
		}
		foreach ( $this->trials as $trial ) {
			$trial->forget();
		}
		foreach ( array( LicenseManager::OPTION, Trial::SERVER_OPTION ) as $name ) {
			if ( null === $this->saved[ $name ] ) {
				delete_option( $name );
			} else {
				update_option( $name, $this->saved[ $name ], false );
			}
		}
		if ( $this->saved['cron'] && ! wp_next_scheduled( LicenseManager::CRON_HOOK ) ) {
			LicenseManager::schedule();
		}
		parent::tearDown();
	}

	/**
	 * Trial for a unique fake host, forgotten in tearDown.
	 */
	private function fake_trial( string $suffix = '' ): Trial {
		$trial          = new Trial( 'wpaa-test-' . wp_generate_password( 8, false ) . $suffix . '.example' );
		$this->trials[] = $trial;
		return $trial;
	}

	/**
	 * Inject a license client.
	 *
	 * @param LicenseClientInterface $client Client.
	 */
	private function use_client( LicenseClientInterface $client ): void {
		$callback        = static function () use ( $client ) {
			return $client;
		};
		$this->filters[] = array( 'wp_ai_agent_license_client', $callback );
		add_filter( 'wp_ai_agent_license_client', $callback );
	}

	/**
	 * Fake HTTP responses.
	 *
	 * @param callable $responder function(array $args, string $url): array|\WP_Error.
	 */
	private function fake_http( callable $responder ): void {
		$callback        = static function ( $pre, $args, $url ) use ( $responder ) {
			unset( $pre );
			return $responder( $args, $url );
		};
		$this->filters[] = array( 'pre_http_request', $callback );
		add_filter( 'pre_http_request', $callback, 10, 3 );
	}

	/**
	 * JSON HTTP response.
	 *
	 * @param int                  $code Status.
	 * @param array<string, mixed> $body Body.
	 * @return array<string, mixed>
	 */
	private function json_response( int $code, array $body ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Remove the stored license.
	 */
	private function no_license(): void {
		delete_option( LicenseManager::OPTION );
	}

	// ----- Trial -----------------------------------------------------------------

	/**
	 * Starts on first use, runs for three days, then ends.
	 */
	public function test_trial_starts_and_expires_after_three_days(): void {
		$t0 = time();
		Clock::freeze( $t0 );
		$trial = $this->fake_trial();
		$this->assertSame( $t0, $trial->ensure_started() );
		$this->assertTrue( $trial->is_active() );
		$this->assertSame( $t0 + 3 * DAY_IN_SECONDS, $trial->ends_at() );
		$this->assertSame( 3 * DAY_IN_SECONDS, $trial->remaining_seconds() );

		Clock::freeze( $t0 + 3 * DAY_IN_SECONDS - 1 );
		$this->assertTrue( $trial->is_active() );

		Clock::freeze( $t0 + 3 * DAY_IN_SECONDS );
		$this->assertFalse( $trial->is_active() );
		$this->assertSame( 0, $trial->remaining_seconds() );
		$this->assertFalse( $trial->tampered() );
	}

	/**
	 * A second ensure_started and deactivate+activate do not reset the trial.
	 */
	public function test_trial_does_not_reset(): void {
		$real_start = ( new Trial() )->start_time();
		$t0         = time() - DAY_IN_SECONDS;
		Clock::freeze( $t0 );
		$trial = $this->fake_trial();
		$trial->ensure_started();

		Clock::freeze( $t0 + 2 * DAY_IN_SECONDS );
		$this->assertSame( $t0, $trial->ensure_started() );

		Activator::deactivate();
		Activator::activate();
		$this->assertSame( $t0, ( new Trial( $trial->host() ) )->start_time() );
		$this->assertSame( $real_start, ( new Trial() )->start_time() );
		$this->assertNotFalse( wp_next_scheduled( LicenseManager::CRON_HOOK ) );
	}

	/**
	 * Deleting one or two copies keeps the start and heals the missing copies.
	 */
	public function test_trial_survives_deleted_copies(): void {
		$t0 = time() - 3600;
		Clock::freeze( $t0 );
		$trial = $this->fake_trial();
		$trial->ensure_started();
		$this->assertNotContains( null, $trial->read_copies(), 'All three copies written.' );
		Clock::freeze( $t0 + 600 );

		// One copy.
		wp_delete_file( $trial->file_path() );
		$this->assertSame( $t0, $trial->start_time() );
		$this->assertNotContains( null, $trial->read_copies(), 'File copy re-written.' );

		// Two copies.
		delete_option( $trial->shadow_option() );
		$stored = get_option( Trial::OPTION );
		unset( $stored[ $trial->host() ] );
		update_option( Trial::OPTION, $stored, false );
		$this->assertSame( $t0, $trial->start_time() );
		$copies = $trial->read_copies();
		$this->assertNotContains( null, $copies );
		$this->assertSame( $trial->sign( $t0 ), $copies['option'] );
	}

	/**
	 * A copy edited to a later (validly signed) time, or an earlier forged time, does not move the start.
	 */
	public function test_earliest_valid_copy_wins(): void {
		$t0 = time() - 2 * DAY_IN_SECONDS;
		Clock::freeze( $t0 );
		$trial = $this->fake_trial();
		$trial->ensure_started();
		Clock::freeze( $t0 + DAY_IN_SECONDS );

		// Later time, valid signature, in two copies.
		$later  = $trial->sign( $t0 + DAY_IN_SECONDS );
		$stored = get_option( Trial::OPTION );
		$stored[ $trial->host() ] = $later;
		update_option( Trial::OPTION, $stored, false );
		update_option( $trial->shadow_option(), $later, false );
		$this->assertSame( $t0, $trial->start_time() );
		$this->assertSame( $trial->sign( $t0 ), get_option( $trial->shadow_option() ), 'Later copy healed back.' );

		// Later time in the file and a forged earlier time elsewhere.
		file_put_contents( $trial->file_path(), $trial->sign( $t0 + 5 * DAY_IN_SECONDS ) ); // phpcs:ignore
		update_option( $trial->shadow_option(), ( $t0 + 9 * DAY_IN_SECONDS ) . '|forged', false );
		$this->assertSame( $t0, $trial->start_time() );
	}

	/**
	 * Copies that exist but are all invalid count as an expired trial and are not restarted.
	 */
	public function test_all_invalid_signatures_expire_the_trial(): void {
		$trial = $this->fake_trial();
		$trial->ensure_started();
		$forged = time() . '|' . str_repeat( 'a', 64 );
		$stored = get_option( Trial::OPTION );
		$stored[ $trial->host() ] = $forged;
		update_option( Trial::OPTION, $stored, false );
		update_option( $trial->shadow_option(), $forged, false );
		file_put_contents( $trial->file_path(), 'garbage' ); // phpcs:ignore

		$this->assertTrue( $trial->tampered() );
		$this->assertFalse( $trial->is_active() );
		$this->assertSame( 0, $trial->start_time() );
		$this->assertSame( 0, $trial->ensure_started() );
		$this->assertTrue( $trial->tampered(), 'Not restarted.' );
	}

	/**
	 * Another host gets its own trial.
	 */
	public function test_other_host_has_its_own_trial(): void {
		$t0 = time() - 10 * DAY_IN_SECONDS;
		Clock::freeze( $t0 );
		$first = $this->fake_trial( '-a' );
		$first->ensure_started();

		Clock::freeze( $t0 + 5 * DAY_IN_SECONDS );
		$second = $this->fake_trial( '-b' );
		$this->assertSame( $t0 + 5 * DAY_IN_SECONDS, $second->ensure_started() );
		$this->assertTrue( $second->is_active() );
		$this->assertFalse( $first->is_active() );
		$this->assertNotSame( $first->shadow_option(), $second->shadow_option() );
		$this->assertNotSame( $first->file_path(), $second->file_path() );
	}

	/**
	 * A server start earlier than the local one wins.
	 */
	public function test_server_trial_start_wins_when_earlier(): void {
		$t0 = time();
		Clock::freeze( $t0 );
		$this->use_client(
			new class() implements LicenseClientInterface {
				public function activate( string $key, array $site ): LicenseResult {
					return new LicenseResult( 'invalid' );
				}
				public function deactivate( string $key, array $site ): LicenseResult {
					return new LicenseResult( 'deactivated' );
				}
				public function validate( string $key, array $site ): LicenseResult {
					return new LicenseResult( 'invalid' );
				}
				public function register_trial( array $site, int $local_start ): ?int {
					return $local_start - 2 * DAY_IN_SECONDS;
				}
			}
		);
		$trial = $this->fake_trial();
		$this->assertSame( $t0 - 2 * DAY_IN_SECONDS, $trial->ensure_started() );
		$this->assertSame( $trial->sign( $t0 - 2 * DAY_IN_SECONDS ), $trial->read_copies()['file'] );
	}

	// ----- License states ---------------------------------------------------------

	/**
	 * Active mock key.
	 */
	public function test_license_active(): void {
		$this->use_client( new MockLicenseClient() );
		$this->no_license();
		$state = ( new LicenseManager() )->activate( 'WPAA-MOCK-PRO-1234' );
		$this->assertSame( 'active', $state['status'] );
		$this->assertSame( 'pro', $state['plan'] );
		$this->assertStringEndsWith( '1234', $state['key_masked'] );
		$this->assertStringNotContainsString( 'WPAA-MOCK', (string) wp_json_encode( get_option( LicenseManager::OPTION ) ), 'Key stored encrypted.' );
		$this->assertSame( 'active', ( new LicenseManager() )->recheck()['status'] );

		// Past expires_at counts as expired.
		Clock::freeze( Clock::now() + YEAR_IN_SECONDS + DAY_IN_SECONDS );
		$this->assertSame( 'expired', ( new LicenseManager() )->status() );
	}

	/**
	 * Expired key is refused and its state shown.
	 */
	public function test_license_expired(): void {
		$this->use_client( new MockLicenseClient() );
		$this->no_license();
		try {
			( new LicenseManager() )->activate( 'WPAA-MOCK-EXPIRED-1' );
			$this->fail( 'Expired key activated.' );
		} catch ( UserException $e ) {
			$this->assertStringContainsString( 'expired', $e->getMessage() );
		}
		$this->assertSame( 'expired', ( new LicenseManager() )->status() );
		$this->assertFalse( ( new LicenseManager() )->is_valid() );
	}

	/**
	 * Invalid key throws and stores nothing.
	 */
	public function test_license_invalid(): void {
		$this->use_client( new MockLicenseClient() );
		$this->no_license();
		$this->expectException( UserException::class );
		try {
			( new LicenseManager() )->activate( 'NOT-A-REAL-KEY' );
		} finally {
			$this->assertSame( 'none', ( new LicenseManager() )->status() );
		}
	}

	/**
	 * Keys are sanitized.
	 */
	public function test_license_key_sanitized(): void {
		$this->assertSame( 'WPAA-MOCK-PRO-1_a', LicenseManager::sanitize_key( " WPAA-MOCK-PRO-1_a<>!/\"'\n" ) );
		$this->assertSame( 100, strlen( LicenseManager::sanitize_key( str_repeat( 'A', 150 ) ) ) );
	}

	/**
	 * Offline: active, grace after 3 days, unverified after 2 + grace + 1 days.
	 */
	public function test_license_offline_grace_then_unverified(): void {
		$this->use_client( new MockLicenseClient() );
		$this->no_license();
		$t0 = time();
		Clock::freeze( $t0 );
		$manager = new LicenseManager();
		$this->assertSame( 'active', $manager->activate( 'WPAA-MOCK-OFFLINE-1' )['status'] );

		Clock::freeze( $t0 + 3 * DAY_IN_SECONDS );
		$state = $manager->recheck();
		$this->assertSame( 'grace', $state['status'] );
		$this->assertTrue( $state['valid'] );
		$this->assertStringContainsString( 'unreachable', $state['message'] );

		Clock::freeze( $t0 + ( 2 + Config::grace_days() + 1 ) * DAY_IN_SECONDS );
		$state = $manager->recheck();
		$this->assertSame( 'unverified', $state['status'] );
		$this->assertFalse( $state['valid'] );
	}

	/**
	 * Deactivate forgets the key.
	 */
	public function test_license_deactivate(): void {
		$this->use_client( new MockLicenseClient() );
		$this->no_license();
		$manager = new LicenseManager();
		$manager->activate( 'WPAA-MOCK-AGENCY-9' );
		$this->assertSame( 'none', $manager->deactivate()['status'] );
		$this->assertFalse( get_option( LicenseManager::OPTION ) );
	}

	// ----- HTTP client -------------------------------------------------------------

	/**
	 * Success JSON from the server.
	 */
	public function test_http_client_success(): void {
		$seen = array();
		$this->fake_http(
			function ( $args, $url ) use ( &$seen ) {
				$seen = array(
					'url'  => $url,
					'body' => json_decode( (string) $args['body'], true ),
				);
				return $this->json_response(
					200,
					array(
						'status'     => 'active',
						'plan'       => 'agency',
						'expires_at' => '2030-01-01T00:00:00Z',
						'message'    => 'OK',
					)
				);
			}
		);
		$result = ( new HttpLicenseClient( 'https://licenses.example/api' ) )->activate( 'KEY-1', Config::site() );
		$this->assertTrue( $result->is_active() );
		$this->assertSame( 'agency', $result->plan );
		$this->assertSame( strtotime( '2030-01-01T00:00:00Z' ), $result->expires_at );
		$this->assertFalse( $result->network_error );
		$this->assertSame( 'https://licenses.example/api/licenses/activate', $seen['url'] );
		$this->assertSame( 'KEY-1', $seen['body']['license_key'] );
		$this->assertSame( Config::site_host(), $seen['body']['host'] );
	}

	/**
	 * HTTP 500 is a network error.
	 */
	public function test_http_client_500_is_network_error(): void {
		$this->fake_http(
			function () {
				return $this->json_response( 500, array( 'status' => 'active' ) );
			}
		);
		$result = ( new HttpLicenseClient( 'https://licenses.example/api' ) )->validate( 'KEY-1', Config::site() );
		$this->assertTrue( $result->network_error );
		$this->assertFalse( $result->is_active() );
	}

	/**
	 * WP_Error is a network error.
	 */
	public function test_http_client_wp_error_is_network_error(): void {
		$this->fake_http(
			static function () {
				return new \WP_Error( 'http_request_failed', 'Connection refused' );
			}
		);
		$result = ( new HttpLicenseClient( 'https://licenses.example/api' ) )->validate( 'KEY-1', Config::site() );
		$this->assertTrue( $result->network_error );
		$this->assertSame( 'Connection refused', $result->message );
	}

	/**
	 * register_trial parses trial_started_at (unix or ISO 8601).
	 */
	public function test_http_client_register_trial(): void {
		$this->fake_http(
			function ( $args, $url ) {
				$this->assertStringEndsWith( '/trials/register', $url );
				$body = json_decode( (string) $args['body'], true );
				$this->assertSame( 1700000000, $body['local_started_at'] );
				return $this->json_response(
					200,
					array(
						'trial_started_at' => '2023-11-14T00:00:00Z',
						'trial_ends_at'    => '2023-11-17T00:00:00Z',
					)
				);
			}
		);
		$client = new HttpLicenseClient( 'https://licenses.example/api' );
		$this->assertSame( strtotime( '2023-11-14T00:00:00Z' ), $client->register_trial( Config::site(), 1700000000 ) );
	}

	// ----- Gating --------------------------------------------------------------------

	/**
	 * After the real trial ends with no license, premium routes and the agent are locked.
	 */
	public function test_gating_after_trial_end(): void {
		$this->no_license();
		$real = new Trial();
		$this->assertGreaterThan( 0, $real->ends_at() );
		Clock::freeze( $real->ends_at() + 60 );
		$this->assertFalse( Access::premium() );

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp-ai-agent/v1/bootstrap' ) );
		$this->assertSame( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'wpaa_premium_required', $data['code'] );
		$this->assertSame( Access::upgrade_url(), $data['data']['upgrade_url'] );

		$license = rest_do_request( new \WP_REST_Request( 'GET', '/wp-ai-agent/v1/license' ) );
		$this->assertSame( 200, $license->get_status() );
		$this->assertFalse( $license->get_data()['premium'] );

		$this->assertTrue( Gate::ajax_blocked( 'wpaa_anything' ) );
		$this->assertFalse( Gate::ajax_blocked( 'wpaa_license_activate' ) );
		$this->assertFalse( Gate::ajax_blocked( 'heartbeat' ) );

		$tools = new ToolRegistry();
		$tools->register( 'noop', 'noop', array( 'type' => 'object' ), static fn() => array( 'ok' => true ) );
		$this->assertFalse( $tools->dispatch( 'noop', array(), 1, '' )['ok'] );

		try {
			( new AgentLoop() )->send( 1, 'add a footer credit' );
			$this->fail( 'AgentLoop::send ran while locked.' );
		} catch ( UserException $e ) {
			$this->assertStringContainsString( 'wp-ai-agent-license', $e->getMessage() );
		}

		// Non-admins get a plain refusal.
		wp_set_current_user( 0 );
		$anon = rest_do_request( new \WP_REST_Request( 'GET', '/wp-ai-agent/v1/license' ) );
		$this->assertContains( $anon->get_status(), array( 401, 403 ) );
		wp_set_current_user( 1 );

		// A license unlocks everything again.
		$this->use_client( new MockLicenseClient() );
		$request = new \WP_REST_Request( 'POST', '/wp-ai-agent/v1/license/activate' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'license_key' => 'WPAA-MOCK-PERSONAL-1' ) ) );
		$activated = rest_do_request( $request );
		$this->assertSame( 200, $activated->get_status(), (string) wp_json_encode( $activated->get_data() ) );
		$this->assertTrue( Access::premium() );
		$this->assertFalse( Gate::ajax_blocked( 'wpaa_anything' ) );
		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'GET', '/wp-ai-agent/v1/bootstrap' ) )->get_status() );
	}
}
