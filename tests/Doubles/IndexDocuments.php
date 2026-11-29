<?php

declare(strict_types=1);

class IndexDocuments extends WPIA\Repository\DocumentRepository {
	public array $row = array( 'id' => 5, 'fichier' => 'a.wpia', 'statut_indexation' => 'pending' );

	public function getById( int $id ): ?array {
		return $this->row;
	}

	public function update( int $id, array $data ): int {
		$this->row = array_merge( $this->row, $data );
		return 1;
	}
}
