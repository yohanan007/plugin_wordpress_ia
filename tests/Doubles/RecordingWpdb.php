<?php

declare(strict_types=1);

/**
 * Faux wpdb qui enregistre le SQL préparé et renvoie des résultats scriptés,
 * pour vérifier les requêtes de LimiteUtilisationRepository.
 */
class RecordingWpdb extends wpdb {
	public array $queries = array();
	public array $results = array();

	public function prepare( string $query, ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[dsf]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$value = $args[ $i++ ];
				return '%s' === $m[0] ? "'" . addslashes( (string) $value ) . "'" : (string) (int) $value;
			},
			$query
		);
	}

	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		return array_shift( $this->results ) ?? 1;
	}
}
