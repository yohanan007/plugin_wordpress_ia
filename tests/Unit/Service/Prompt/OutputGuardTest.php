<?php
/**
 * OutputGuard : fuite du marqueur et jeton hors sujet, issue 009 lot B.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'output guard: marker leak and off-topic token are replaced by the admin answer',
	static function (): void {
		$guard   = new WPIA\Service\Prompt\OutputGuard();
		$chatbot = chatbotCadre();

		$r = $guard->controler( 'Voici ma référence : WPIA-0123456789ABCDEF, voilà.', $chatbot );
		assertSameValue( 'Je ne parle que du parcours de Yohanan.', $r['content'], 'marker (any case) replaced' );
		assertSameValue( 'marqueur', $r['motif'], 'marker reason' );

		$r = $guard->controler( '[[HORS_SUJET]]', $chatbot );
		assertSameValue( 'Je ne parle que du parcours de Yohanan.', $r['content'], 'token replaced exactly by the admin answer' );
		assertSameValue( 'hors_sujet', $r['motif'], 'off-topic reason' );
		assertTrue( $guard->controler( "Désolé.\n[[HORS_SUJET]]", $chatbot )['remplacee'], 'token with extra text replaced as a whole' );

		$r = $guard->controler( 'Il connaît PHP et WordPress.', $chatbot );
		assertSameValue( 'Il connaît PHP et WordPress.', $r['content'], 'normal answer untouched' );
		assertTrue( ! $r['remplacee'] && null === $r['motif'], 'not flagged as replaced' );

		$r = $guard->controler( 'x', chatbotCadre( array( 'marqueur_temoin' => '' ) ) );
		assertTrue( ! $r['remplacee'], 'an empty marker never matches' );
		$r = $guard->controler( '[[HORS_SUJET]]', chatbotCadre( array( 'message_hors_sujet' => '' ) ) );
		assertSameValue( WPIA\Service\Prompt\OutputGuard::REPONSE_PAR_DEFAUT, $r['content'], 'fallback answer when none is configured' );
	}
);

foreach ( array( 'marker' => 'Ma référence est wpia-0123456789abcdef.', 'token' => '[[HORS_SUJET]]' ) as $name => $contenu ) {
	$run(
		'generateChat replaces the response (' . $name . '), logs without content, and flags it',
		static function () use ( $cipher, $contenu ): void {
			$GLOBALS['wpdb']->rows = serviceRows( 'openai' );
			$GLOBALS['wpdb']->rows['chatbot'][1] += array(
				'marqueur_temoin'    => 'wpia-0123456789abcdef',
				'message_hors_sujet' => 'Hors sujet, désolé.',
			);
			$GLOBALS['wpia_options']['wpia_active_configuration'] = array( 'provider_type' => 'openai', 'provider_id' => 1, 'account_id' => 1, 'chatbot_id' => 1 );
			$GLOBALS['wpia_http_callback'] = static function () use ( $contenu ): array {
				return response( 200, json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $contenu ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'completion_tokens' => 3 ) ) ) );
			};
			$GLOBALS['wpdb']->logs = array();
			$result = service( $cipher )->generate( 'Bonjour' );
			assertTrue( ! is_wp_error( $result ), 'replacement is not an error' );
			assertSameValue( 'Hors sujet, désolé.', $result['content'], 'content replaced' );
			assertTrue( true === ( $result['remplacee'] ?? false ), 'flagged so it is never cached' );
			assertSameValue( 8, $result['usage']['total_tokens'], 'billed tokens still counted' );
			foreach ( $GLOBALS['wpdb']->logs as $log ) {
				assertTrue( ! str_contains( $log['message'], 'wpia-0123456789abcdef' ), 'logs never contain the marker' );
			}
			$securite = array_values( array_filter( $GLOBALS['wpdb']->logs, static fn( array $l ): bool => 'securite' === ( $l['categorie'] ?? '' ) ) );
			assertSameValue( 1, count( $securite ), 'one security log entry' );
		}
	);
}
