<?php

declare(strict_types=1);

/**
 * Assembleur de remplacement : ne renvoie que les consignes du chatbot, comme avant 006.
 * Les tests du service et des limites gardent ainsi leurs estimations de tokens ;
 * l'assemblage réel est testé à part.
 */
class PlainAssembler extends WPIA\Service\Prompt\PromptAssembler {
	public function __construct() {
	}

	public function assembler( array $chatbot, string $nom_site, string $question, ?array $reglages = null ): array {
		return array(
			'systeme' => array( 'stable' => (string) $chatbot['system_prompt'], 'variable' => '' ),
			'releve'  => array( 'mode' => 'aucun', 'version' => 'test', 'tokens' => array(), 'sections' => array() ),
		);
	}
}
