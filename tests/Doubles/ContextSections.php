<?php

declare(strict_types=1);

class ContextSections extends WPIA\Repository\DocumentSectionRepository {
	public array $rows = array();
	public int $queries = 0;

	public function getForChatbot( int $chatbot_id ): array {
		++$this->queries;
		return $this->rows;
	}
}
