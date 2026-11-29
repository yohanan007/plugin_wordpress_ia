<?php
/**
 * Assertions : une assertion qui échoue lève une RuntimeException et arrête le lanceur.
 */

declare(strict_types=1);

function assertTrue( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function assertSameValue( mixed $expected, mixed $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}
