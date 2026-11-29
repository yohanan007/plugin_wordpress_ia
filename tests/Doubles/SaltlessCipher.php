<?php

declare(strict_types=1);

class SaltlessCipher extends KeyCipher {
	public function isAvailable(): bool {
		return false;
	}
}
