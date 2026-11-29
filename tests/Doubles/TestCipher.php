<?php

declare(strict_types=1);

class TestCipher extends WPIA\Service\Securite\SecretCipher {
	public int $decryptCalls = 0;

	public function decrypt( string $value ): string {
		++$this->decryptCalls;
		if ( 'wpia:v1:encrypted-test-key' !== $value ) {
			throw new RuntimeException( 'Unexpected test secret.' );
		}

		return 'test-secret-never-log';
	}
}
