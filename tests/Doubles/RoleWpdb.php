<?php

declare(strict_types=1);

class RoleWpdb extends wpdb {
	public array $assoc = array();
	public array $queries = array();

	public function get_results( string $query, string $output ): array {
		return array_values( $this->assoc );
	}

	public function query( string $query ): int {
		$this->queries[] = $query;
		return 1;
	}

	public function delete( string $table, array $where, array $formats ): int {
		$this->assoc = array();
		return 1;
	}

	public function insert( string $table, array $data, array $formats ): int {
		$this->assoc[ $data['document_id'] ] = $data;
		return 1;
	}

	public function update( string $table, array $data, array $where, array $formats, array $where_formats ): int {
		$this->assoc[ $where['document_id'] ] = array_merge( $this->assoc[ $where['document_id'] ], $data );
		return 1;
	}
}
