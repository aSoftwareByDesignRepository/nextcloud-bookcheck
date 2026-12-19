<?php

declare(strict_types=1);

namespace OCA\BookCheck\Repair;

use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\SchemaWrapper;
use OCA\BookCheck\Migration\Schema;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use RuntimeException;

final class EnsureSchema implements IRepairStep {
	public function __construct(private readonly IDBConnection $db) {
	}

	public function getName(): string {
		return 'Ensure BookCheck schema';
	}

	public function run(IOutput $output): void {
		$connection = $this->db;
		if ($connection instanceof ConnectionAdapter) {
			$connection = $connection->getInner();
		}
		if (!$connection instanceof Connection) {
			throw new RuntimeException('BookCheck schema repair requires OC\\DB\\Connection (got ' . get_debug_type($connection) . ').');
		}
		$schema = new SchemaWrapper($connection);
		Schema::create($schema);
		Schema::ensureColumns($schema);
		$this->db->migrateToSchema($schema->getWrappedSchema());
		$output->info('BookCheck: schema ensured.');
	}
}
