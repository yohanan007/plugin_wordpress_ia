<?php
/**
 * TokenEstimator.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'token estimator counts characters, not bytes',
	static function (): void {
		assertSameValue( 0, WPIA\Service\Prompt\TokenEstimator::estimer( '' ), 'empty text' );
		assertSameValue( 1, WPIA\Service\Prompt\TokenEstimator::estimer( 'abcd' ), '4 ascii chars' );
		assertSameValue( 2, WPIA\Service\Prompt\TokenEstimator::estimer( 'abcde' ), 'rounded up' );
		assertSameValue( 1, WPIA\Service\Prompt\TokenEstimator::estimer( 'éèàù' ), '4 accented chars = 1 token (strlen would give 2)' );
		assertSameValue( 4, WPIA\Service\Prompt\TokenEstimator::caracteres( 'éèàù' ), 'character count' );
	}
);

$run(
	'token estimator: counts characters, not bytes',
	static function (): void {
		assertSameValue( 100, WPIA\Service\Prompt\TokenEstimator::estimer( str_repeat( 'é', 400 ) ), 'accented text' );
		assertSameValue( 0, WPIA\Service\Prompt\TokenEstimator::estimer( '' ), 'empty text' );
	}
);
