<?php

declare(strict_types=1);

class IndexSections extends WPIA\Repository\DocumentSectionRepository {
	public array $stored = array();

	public function replaceForDocument( int $document_id, array $sections ): void {
		$this->stored[ $document_id ] = $sections;
	}

	public function deleteByDocument( int $document_id ): void {
		unset( $this->stored[ $document_id ] );
	}
}
