<?php
/**
 * Réglages d'administration : historique, contexte, prompt_admin_max_tokens, cases à cocher.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'history settings: defaults, bounds and warning',
	static function (): void {
		$GLOBALS['wpia_options']['wpia_admin_settings'] = array();
		$defaults = WPIA\Admin\AdminSettings::defaults();
		assertSameValue( 1, $defaults['history_enabled'], 'history enabled by default' );
		assertSameValue( 6, $defaults['history_max_messages'], 'default maximum messages' );
		assertSameValue( 1500, $defaults['history_token_budget'], 'default token budget' );
		assertSameValue( 100000, $defaults['daily_token_limit'], 'default daily limit' );
		assertSameValue( 40000, $defaults['max_tokens_conversation'], 'default conversation limit' );

		$GLOBALS['wpia_settings_errors'] = array();
		$saved = WPIA\Admin\AdminSettings::sanitize( array( 'history_max_messages' => '25', 'history_token_budget' => '50', 'max_tokens_conversation' => '100' ) );
		assertSameValue( 20, $saved['history_max_messages'], 'maximum messages is bounded' );
		assertSameValue( 100, $saved['history_token_budget'], 'token budget is bounded' );
		assertSameValue( 0, $saved['history_enabled'], 'unchecked box disables the history' );
		assertSameValue( array(), $GLOBALS['wpia_settings_errors'], 'no warning when the history is disabled' );

		$saved = WPIA\Admin\AdminSettings::sanitize( array( 'history_enabled' => '1', 'max_tokens_conversation' => '100' ) );
		assertSameValue( 1, $saved['history_enabled'], 'checked box enables the history' );
		assertSameValue( 'wpia_low_conversation_limit', $GLOBALS['wpia_settings_errors'][0]['code'], 'low conversation limit warning' );
		assertSameValue( 'warning', $GLOBALS['wpia_settings_errors'][0]['type'], 'warning type' );
		$GLOBALS['wpia_options']['wpia_admin_settings'] = array();
	}
);

$run(
	'context settings: defaults and bounds',
	static function (): void {
		$GLOBALS['wpia_options']['wpia_admin_settings'] = array();
		$defaults = WPIA\Admin\AdminSettings::defaults();
		assertSameValue( 6000, $defaults['context_token_budget'], 'default budget' );
		assertSameValue( 1500, $defaults['context_fixed_max_tokens'], 'default fixed context limit' );

		$saved = WPIA\Admin\AdminSettings::sanitize( array( 'context_token_budget' => '1', 'context_fixed_max_tokens' => '999999' ) );
		assertSameValue( 500, $saved['context_token_budget'], 'budget lower bound' );
		assertSameValue( 20000, $saved['context_fixed_max_tokens'], 'fixed limit upper bound' );
		$GLOBALS['wpia_options']['wpia_admin_settings'] = array();
	}
);

$run(
	'setting prompt_admin_max_tokens: default and bounds',
	static function (): void {
		assertSameValue( 1000, WPIA\Admin\AdminSettings::defaults()['prompt_admin_max_tokens'], 'default' );
		assertSameValue( 100, WPIA\Admin\AdminSettings::sanitize( array( 'prompt_admin_max_tokens' => '5' ) )['prompt_admin_max_tokens'], 'lower bound' );
		assertSameValue( 10000, WPIA\Admin\AdminSettings::sanitize( array( 'prompt_admin_max_tokens' => '99999' ) )['prompt_admin_max_tokens'], 'upper bound' );
		assertSameValue( 2500, WPIA\Admin\AdminSettings::sanitize( array( 'prompt_admin_max_tokens' => '2500' ) )['prompt_admin_max_tokens'], 'valid value kept' );
	}
);

$run(
	'admin settings: the second sanitize pass of add_option() keeps the checked boxes',
	static function (): void {
		$saved = $GLOBALS['wpia_options']['wpia_admin_settings'] ?? null;
		try {
			unset( $GLOBALS['wpia_options']['wpia_admin_settings'] );
			$form   = array( 'chatbot_enabled' => '1', 'history_enabled' => '1', 'chatbot_template' => '', 'log_retention' => 'monthly' );
			$GLOBALS['wpia_settings_errors'] = array();
			// Premier enregistrement : update_option() -> add_option() rappelle sanitize() sur la valeur nettoyée.
			$stored = WPIA\Admin\AdminSettings::sanitize( WPIA\Admin\AdminSettings::sanitize( $form ) );
			assertSameValue( 1, $stored['chatbot_enabled'], 'chatbot stays enabled' );
			assertSameValue( 1, $stored['history_enabled'], 'history stays enabled' );
			assertSameValue( 'monthly', $stored['log_retention'], 'other fields unchanged' );
			assertTrue( ! array_filter( $GLOBALS['wpia_settings_errors'], static fn( array $e ): bool => 'error' === $e['type'] ), 'no validation error' );

			$unchecked = WPIA\Admin\AdminSettings::sanitize( WPIA\Admin\AdminSettings::sanitize( array( 'log_retention' => 'weekly' ) ) );
			assertSameValue( array( 0, 0 ), array( $unchecked['chatbot_enabled'], $unchecked['history_enabled'] ), 'unchecked boxes stay off' );

			$GLOBALS['wpia_settings_errors'] = array();
			WPIA\Admin\AdminSettings::sanitize( array( 'chatbot_enabled' => 'oui', 'history_enabled' => array( '1' ) ) );
			assertSameValue( array( 'wpia_invalid_chatbot_enabled', 'wpia_invalid_history_enabled' ), array_column( $GLOBALS['wpia_settings_errors'], 'code' ), 'invalid values still reported' );
		} finally {
			$GLOBALS['wpia_options']['wpia_admin_settings'] = $saved;
		}
	}
);
