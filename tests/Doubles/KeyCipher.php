<?php

declare(strict_types=1);

/**
 * Chiffreur réel dont la constante WPIA_ENCRYPTION_KEY est simulée (null : non définie).
 */
class KeyCipher extends WPIA\Service\Securite\SecretCipher {
	private ?string $constant;

	public function __construct( ?string $constant = null ) {
		$this->constant = $constant;
	}

	protected function configuredKey(): ?string {
		return $this->constant;
	}
}
