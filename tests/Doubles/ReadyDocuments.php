<?php

declare(strict_types=1);

class ReadyDocuments extends WPIA\Repository\ChatbotDocumentRepository {
	public array $rows = array();

	public function getReadyDocuments( int $chatbot_id ): array {
		return $this->rows;
	}
}
