<?php

declare(strict_types=1);

class TestClock {
	public int $now;

	public function __construct( string $date ) {
		$this->now = strtotime( $date . ' UTC' );
	}

	public function __invoke(): int {
		return $this->now;
	}
}
