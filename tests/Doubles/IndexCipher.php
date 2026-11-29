<?php

declare(strict_types=1);

class IndexCipher extends WPIA\Service\Securite\SecretCipher {
	public function encrypt( string $plaintext ): string {
		return 'wpia:v1:' . base64_encode( $plaintext );
	}
}
