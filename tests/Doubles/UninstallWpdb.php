<?php

declare(strict_types=1);

/**
 * Faux wpdb : SHOW TABLES et SELECT option_name appliquent réellement le motif
 * LIKE reçu (avec ses échappements), DROP TABLE retire la table.
 */
class UninstallWpdb extends wpdb {
	public string $options = 'wp_options';
	public array $tables = array();
	/** @var array<int, array<int, string>> noms d'options par site */
	public array $optionNames = array();
	public array $queries = array();
	private array $lastArgs = array();

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, ...$args ): string {
		$this->lastArgs = $args;
		return $query;
	}

	public function get_blog_prefix( int $id = 0 ): string {
		return $id > 1 ? 'wp_' . $id . '_' : 'wp_';
	}

	public function get_col( string $query ): array {
		$this->queries[] = $query;
		$source          = str_starts_with( $query, 'SHOW TABLES' ) ? $this->tables : ( $this->optionNames[ get_current_blog_id() ] ?? array() );
		$regexes         = array_map( array( self::class, 'likeToRegex' ), $this->lastArgs );

		return array_values( array_filter( $source, static fn( string $name ): bool => (bool) array_filter( $regexes, static fn( string $r ): bool => 1 === preg_match( $r, $name ) ) ) );
	}

	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		if ( preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $sql, $m ) ) {
			$this->tables = array_values( array_diff( $this->tables, array( $m[1] ) ) );
		}
		return 1;
	}

	public static function likeToRegex( string $like ): string {
		$regex = '';
		for ( $i = 0, $n = strlen( $like ); $i < $n; $i++ ) {
			$char = $like[ $i ];
			if ( '\\' === $char && $i + 1 < $n ) {
				$regex .= preg_quote( $like[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}
		return '/^' . $regex . '$/s';
	}
}
