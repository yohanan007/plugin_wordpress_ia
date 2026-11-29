<?php

declare(strict_types=1);

class TokensWpdb extends wpdb {
	public function get_results( string $query, string $output ): array {
		return array(
			array( 'document_id' => '4', 'role' => 'contexte', 'tokens' => '300' ),
			array( 'document_id' => '5', 'role' => 'complet', 'tokens' => '3000' ),
		);
	}

	public function get_var( string $query ): ?string {
		return '1200';
	}
}
