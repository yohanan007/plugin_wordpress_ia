<?php

declare(strict_types=1);

class UnavailableCipher extends TestCipher {
	public function isAvailable(): bool {
		return false;
	}
}
