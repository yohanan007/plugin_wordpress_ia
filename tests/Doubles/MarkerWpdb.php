<?php

declare(strict_types=1);

class MarkerWpdb extends RecordingWpdb {
	public array $ids = array();

	public function get_col( string $query ): array {
		$this->queries[] = $query;
		return $this->ids;
	}
}
