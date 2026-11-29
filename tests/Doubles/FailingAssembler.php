<?php

declare(strict_types=1);

class FailingAssembler extends WPIA\Service\Prompt\PromptAssembler {
	public function __construct() {
	}

	public function assembler( array $chatbot, string $nom_site, string $question, ?array $reglages = null ): array {
		throw new RuntimeException( 'database down' );
	}
}
