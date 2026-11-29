<?php

declare(strict_types=1);

class IndexStorage extends WPIA\Service\Document\DocumentStorage {
	public int $reads = 0;
	public ?string $content = '';

	public function __construct() {
	}

	public function read( string $filename ): string {
		++$this->reads;
		if ( null === $this->content ) {
			throw new RuntimeException( 'The stored document is missing or unreadable.' );
		}

		return $this->content;
	}
}
