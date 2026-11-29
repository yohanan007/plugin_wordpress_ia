<?php
/**
 * Limites de consommation (issue #11). Paramètres des critères d'acceptation :
 * daily_token_limit = 1000, max_messages_user = 3, max_tokens_conversation = 600,
 * max_tokens = 100.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

use WPIA\Service\Usage\UsageKey;
use WPIA\Service\Usage\UsageLimiter;
use WPIA\Service\Usage\VisitorIdentity;

$GLOBALS['wpia_options']['admin_email'] = 'admin@example.test';

/**
 * Prépare un service réel branché sur un store en mémoire et un fournisseur
 * simulé qui compte ses appels.
 *
 * @return array{0:WPIA\Service\Ia\AiGenerationService,1:InMemoryUsageStore,2:TestClock,3:object}
 */
function limitedService( TestCipher $cipher, array|WP_Error|null $response = null ): array {
	limitSettings();
	activeOpenAi();
	$store   = new InMemoryUsageStore();
	$clock   = new TestClock( '2026-01-01 12:00:00' );
	$counter = new class() {
		public int $calls = 0;
	};
	$response = $response ?? response( 200, '{"choices":[{"message":{"content":"ok"}}],"usage":{"prompt_tokens":5,"completion_tokens":3}}' );
	$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( $counter, $response ): array|WP_Error {
		++$counter->calls;
		return $response;
	};

	return array( service( $cipher, new UsageLimiter( $store, $clock ) ), $store, $clock, $counter );
}

$run(
	'4th message of the same visitor is refused (429, visiteur) without provider call',
	static function () use ( $cipher ): void {
		list( $service, , , $counter ) = limitedService( $cipher );
		for ( $i = 1; $i <= 3; ++$i ) {
			assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:7' ) ) ), "message {$i} should pass" );
		}
		$result = $service->generate( 'Bonjour', array( 'visiteur' => 'u:7' ) );
		assertTrue( is_wp_error( $result ), '4th message should be refused' );
		assertSameValue( 'wpia_limit_reached', $result->get_error_code(), 'refusal code' );
		assertSameValue( array( 'status' => 429, 'portee' => 'visiteur' ), $result->get_error_data(), 'refusal data' );
		assertSameValue( 3, $counter->calls, 'provider must not be called for a refused message' );

		assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:8' ) ) ), 'another visitor should still pass' );
		assertSameValue( 4, $counter->calls, 'second visitor reaches the provider' );
	}
);

$run(
	'site budget refuses every visitor with portee = site',
	static function () use ( $cipher ): void {
		// Sans usage renvoyé, chaque message garde son estimation (108 tokens).
		list( $service, $store, , $counter ) = limitedService( $cipher, response( 200, '{"choices":[{"message":{"content":"ok"}}]}' ) );
		for ( $i = 1; $i <= 9; ++$i ) {
			assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:' . $i ) ) ), "visitor {$i} should pass" );
		}
		assertSameValue( 972, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'site counter keeps estimates' );
		foreach ( array( 'u:100', 'u:101' ) as $visitor ) {
			$result = $service->generate( 'Bonjour', array( 'visiteur' => $visitor ) );
			assertTrue( is_wp_error( $result ), 'site budget should refuse ' . $visitor );
			assertSameValue( 'site', $result->get_error_data()['portee'], 'refused scope' );
		}
		assertSameValue( 9, $counter->calls, 'no provider call once the budget is reached' );
		assertSameValue( 0, $store->messages( UsageKey::visiteur( 1, 'u:100', '2026-01-01' ) ), 'refused visitor is not charged' );
	}
);

$run(
	'next day the same visitor can send 3 messages again, without cron',
	static function () use ( $cipher ): void {
		list( $service, , $clock ) = limitedService( $cipher );
		for ( $i = 1; $i <= 3; ++$i ) {
			$service->generate( 'Bonjour', array( 'visiteur' => 'u:7' ) );
		}
		assertTrue( is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:7' ) ) ), 'refused on day J' );
		$clock->now += DAY_IN_SECONDS;
		for ( $i = 1; $i <= 3; ++$i ) {
			assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:7' ) ) ), "J+1 message {$i} should pass" );
		}
	}
);

$run(
	'two reservations exceeding the remaining budget: first passes, second refused',
	static function (): void {
		limitSettings();
		$store   = new InMemoryUsageStore();
		$limiter = new UsageLimiter( $store, new TestClock( '2026-01-01 12:00:00' ) );
		$first   = $limiter->reserver( 1, array( 'visiteur' => 'u:1' ), 600 );
		$second  = $limiter->reserver( 1, array( 'visiteur' => 'u:2' ), 600 );
		assertTrue( is_array( $first ), 'first reservation passes' );
		assertTrue( is_wp_error( $second ), 'second reservation is refused' );
		assertSameValue( 600, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'only the first reservation is counted' );
		assertSameValue( 0, $store->messages( UsageKey::visiteur( 1, 'u:2', '2026-01-01' ) ), 'refused visitor row is untouched' );
	}
);

$run(
	'repository reserves with a single conditional UPDATE',
	static function (): void {
		$wpdb       = new RecordingWpdb();
		$repository = new WPIA\Repository\LimiteUtilisationRepository( $wpdb );
		$wpdb->results = array( 0, 1, 0, 0 );
		$passed = $repository->reserve( UsageKey::site( '2026-01-01' ), 600, 1, 1000, null, '2026-01-01 12:00:00' );
		assertTrue( $passed, 'one affected row means the reservation passed' );
		assertTrue( str_starts_with( $wpdb->queries[0], 'INSERT IGNORE INTO wp_wpia_limite_utilisation' ), 'row is created idempotently' );
		assertTrue( str_contains( $wpdb->queries[1], 'SET nb_tokens = nb_tokens + 600' ), 'increment in the UPDATE' );
		assertTrue( str_contains( $wpdb->queries[1], "portee = 'site' AND identifiant = '' AND jour = '2026-01-01' AND nb_tokens + 600 <= 1000" ), 'ceiling checked in the same statement' );

		$refused = $repository->reserve( UsageKey::site( '2026-01-01' ), 600, 1, 1000, null, '2026-01-01 12:00:00' );
		assertTrue( ! $refused, 'zero affected rows means refusal' );

		$wpdb->queries = array();
		$repository->adjust( UsageKey::site( '2026-01-01' ), -50, -1, '2026-01-01 12:00:00' );
		assertTrue( str_contains( $wpdb->queries[1], 'nb_tokens = IF(nb_tokens > 50, nb_tokens - 50, 0)' ), 'negative correction is floored at 0' );

		$wpdb->queries = array();
		$repository->purgeInactiveBefore( '2025-12-25 12:00:00' );
		assertSameValue( "DELETE FROM wp_wpia_limite_utilisation WHERE portee IN ('visiteur', 'session') AND date_maj < '2025-12-25 12:00:00'", $wpdb->queries[0], 'purge query' );
	}
);

$run(
	'provider total_tokens replaces the estimate',
	static function (): void {
		limitSettings();
		$store       = new InMemoryUsageStore();
		$limiter     = new UsageLimiter( $store, new TestClock( '2026-01-01 12:00:00' ) );
		$reservation = $limiter->reserver( 1, array( 'visiteur' => 'u:1', 'session' => 's:abc' ), 150 );
		assertSameValue( 150, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'estimate reserved' );
		$limiter->confirmer( $reservation, 40 );
		assertSameValue( 40, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'site counter uses real usage' );
		assertSameValue( 40, $store->tokens( UsageKey::session( 1, 's:abc' ) ), 'session counter uses real usage' );
		assertSameValue( 1, $store->messages( UsageKey::visiteur( 1, 'u:1', '2026-01-01' ) ), 'message is counted' );
	}
);

$run(
	'missing provider usage keeps the estimate, 2xx invalid response stays billed',
	static function () use ( $cipher ): void {
		list( $service, $store ) = limitedService( $cipher, response( 200, '{"choices":[{"message":{"content":"ok"}}]}' ) );
		$service->generate( 'Bonjour', array( 'visiteur' => 'u:1' ) );
		assertSameValue( 108, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'estimate kept without usage' );

		list( $service, $store ) = limitedService( $cipher, response( 200, '{"choices":[{"message":{"content":""}}]}' ) );
		assertTrue( is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:1' ) ) ), 'empty answer fails' );
		assertSameValue( 108, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'a 2xx answer was billed: estimate kept' );
	}
);

$run(
	'timeout releases the reservation',
	static function () use ( $cipher ): void {
		list( $service, $store, , $counter ) = limitedService( $cipher, new WP_Error( 'http_request_failed', 'cURL error: operation timed out' ) );
		$result = $service->generate( 'Bonjour', array( 'visiteur' => 'u:1', 'session' => 'jeton' ) );
		assertSameValue( 'wpia_timeout', $result->get_error_code(), 'timeout error' );
		assertSameValue( 1, $counter->calls, 'provider was called' );
		assertSameValue( 0, $store->tokens( UsageKey::site( '2026-01-01' ) ), 'site tokens restored' );
		assertSameValue( 0, $store->messages( UsageKey::site( '2026-01-01' ) ), 'site messages restored' );
		assertSameValue( 0, $store->messages( UsageKey::visiteur( 1, 'u:1', '2026-01-01' ) ), 'visitor messages restored' );
	}
);

$run(
	'conversation budget refuses with portee = session',
	static function () use ( $cipher ): void {
		list( $service, , , $counter ) = limitedService( $cipher, response( 200, '{"choices":[{"message":{"content":"ok"}}]}' ) );
		limitSettings( array( 'max_messages_user' => 100 ) );
		for ( $i = 1; $i <= 5; ++$i ) {
			assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:1', 'session' => 'jeton' ) ) ), "message {$i} fits in 600 tokens" );
		}
		$result = $service->generate( 'Bonjour', array( 'visiteur' => 'u:1', 'session' => 'jeton' ) );
		assertSameValue( 'session', $result->get_error_data()['portee'], 'conversation scope refused' );
		assertTrue( ! is_wp_error( $service->generate( 'Bonjour', array( 'visiteur' => 'u:1', 'session' => 'autre' ) ) ), 'a new conversation can start' );
		assertSameValue( 6, $counter->calls, 'no provider call on refusal' );
	}
);

$run(
	'alert e-mail is sent once a day at the threshold',
	static function (): void {
		limitSettings();
		$GLOBALS['wpia_mails'] = array();
		unset( $GLOBALS['wpia_options'][ UsageLimiter::ALERT_OPTION ] );
		$clock   = new TestClock( '2026-01-01 12:00:00' );
		$limiter = new UsageLimiter( new InMemoryUsageStore(), $clock );
		$limiter->confirmer( $limiter->reserver( 1, array(), 790 ), null );
		assertSameValue( 0, count( $GLOBALS['wpia_mails'] ), 'no mail below 80 %' );
		for ( $i = 0; $i < 10; ++$i ) {
			$reservation = $limiter->reserver( 1, array(), 10 );
			if ( is_array( $reservation ) ) {
				$limiter->confirmer( $reservation, null );
			}
		}
		assertSameValue( 1, count( $GLOBALS['wpia_mails'] ), 'a single mail on the same day' );
		assertSameValue( 'admin@example.test', $GLOBALS['wpia_mails'][0]['to'], 'mail recipient' );
		assertSameValue( '2026-01-01 12:00:00', $GLOBALS['wpia_options'][ UsageLimiter::ALERT_OPTION ], 'last alert date stored' );

		$clock->now += DAY_IN_SECONDS;
		$limiter->confirmer( $limiter->reserver( 1, array(), 850 ), null );
		assertSameValue( 2, count( $GLOBALS['wpia_mails'] ), 'a new mail the next day' );
	}
);

$run(
	'no plain IP is stored; IPv6 is counted per /64',
	static function () use ( $cipher ): void {
		$identity = new VisitorIdentity();
		$id       = $identity->forIp( '203.0.113.7' );
		assertTrue( str_starts_with( $id, 'ip:' ) && 67 === strlen( $id ), 'HMAC identifier' );
		assertTrue( ! str_contains( $id, '203.0.113.7' ), 'IP is not in the identifier' );
		assertSameValue( '', $identity->forIp( 'not-an-ip' ), 'invalid IP is ignored' );
		assertSameValue( $identity->forIp( '2001:db8:1:2::aaaa' ), $identity->forIp( '2001:db8:1:2:ffff::1' ), 'same /64 prefix' );
		assertTrue( $identity->forIp( '2001:db8:1:2::1' ) !== $identity->forIp( '2001:db8:1:3::1' ), 'different /64 prefix' );
		assertTrue( ! str_contains( $identity->forSession( 'jeton-secret' ), 'jeton-secret' ), 'session token is hashed' );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		list( $service, $store ) = limitedService( $cipher );
		$service->generate( 'Bonjour', array( 'session' => 'jeton-secret' ) );
		unset( $_SERVER['REMOTE_ADDR'] );
		$dump = serialize( $store->rows );
		assertTrue( ! str_contains( $dump, '203.0.113.7' ), 'no plain IP in usage rows' );
		assertTrue( ! str_contains( $dump, 'jeton-secret' ), 'no plain session token in usage rows' );
		assertSameValue( 1, $store->messages( UsageKey::visiteur( 1, $id, '2026-01-01' ) ), 'anonymous visitor counted by IP hash' );
	}
);

$run(
	'storage failure refuses (503) without calling the provider',
	static function () use ( $cipher ): void {
		limitSettings();
		activeOpenAi();
		$store = new InMemoryUsageStore();
		$store->failNext = true;
		$called = false;
		$GLOBALS['wpia_http_callback'] = static function () use ( &$called ): array {
			$called = true;
			return response( 200, '{}' );
		};
		$result = service( $cipher, new UsageLimiter( $store, new TestClock( '2026-01-01 12:00:00' ) ) )->generate( 'Bonjour', array( 'visiteur' => 'u:1' ) );
		assertSameValue( 'wpia_usage_unavailable', $result->get_error_code(), 'fail closed' );
		assertSameValue( 503, $result->get_error_data()['status'], 'service unavailable' );
		assertTrue( ! $called, 'provider not called' );
	}
);

$run(
	'purge removes inactive visitor and session rows, keeps site rows',
	static function (): void {
		limitSettings();
		$store = new InMemoryUsageStore();
		$clock = new TestClock( '2026-01-01 12:00:00' );
		$old   = new UsageLimiter( $store, $clock );
		$old->reserver( 1, array( 'visiteur' => 'u:1', 'session' => 's:old' ), 10 );

		$clock->now += 6 * DAY_IN_SECONDS;
		$old->reserver( 1, array( 'visiteur' => 'u:2', 'session' => 's:recent' ), 10 );

		$clock->now += 2 * DAY_IN_SECONDS;
		$deleted = $old->purger( 7 );
		assertSameValue( 2, $deleted, 'old visitor and session rows deleted' );
		assertSameValue( 0, $store->messages( UsageKey::visiteur( 1, 'u:1', '2026-01-01' ) ), 'old visitor row purged' );
		assertSameValue( 1, $store->messages( UsageKey::visiteur( 1, 'u:2', '2026-01-07' ) ), 'recent visitor row kept' );
		assertSameValue( 1, $store->messages( UsageKey::session( 1, 's:recent' ) ), 'recent session kept' );
		assertSameValue( 1, $store->messages( UsageKey::site( '2026-01-01' ) ), 'site history kept' );
	}
);
