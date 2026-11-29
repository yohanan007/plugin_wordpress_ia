<?php

declare(strict_types=1);

class ContextCipher extends WPIA\Service\Securite\SecretCipher {
	public int $decryptCalls = 0;

	public function decrypt( string $value ): string {
		++$this->decryptCalls;
		return base64_decode( substr( $value, 8 ), true );
	}
}
