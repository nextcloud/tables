<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds a slug to applications and to the tables and views in them, and
 * fills it in for the existing ones. Once every row has a slug,
 * Version3000Date20261215000001 makes both columns NOT NULL, an application's
 * slug unique on the instance and a node's slug unique within its application.
 *
 * Adds the column only when it is missing and fills in only the rows without
 * a slug, so running it again changes nothing.
 */
#[AddColumn(table: 'tables_contexts_context', name: 'slug', type: ColumnType::STRING, description: 'unique on the instance', notes: ['existing applications are filled in: "application_<id>"'])]
#[AddColumn(table: 'tables_contexts_rel_context_node', name: 'slug', type: ColumnType::STRING, description: 'unique per application', notes: ['existing nodes are filled in: "table_<node id>" or "view_<node id>", with a suffix "_2", "_3", ... when taken'])]
class Version3000Date20261215000000 extends SimpleMigrationStep {
	private const CONTEXT_TABLE = 'tables_contexts_context';
	private const NODE_REL_TABLE = 'tables_contexts_rel_context_node';
	// Application::NODE_TYPE_VIEW, copied so a change to the constant cannot change this backfill
	private const NODE_TYPE_VIEW = 1;

	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		foreach ([self::CONTEXT_TABLE, self::NODE_REL_TABLE] as $tableName) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$table = $schema->getTable($tableName);
			if (!$table->hasColumn('slug')) {
				$table->addColumn('slug', Types::STRING, [
					'notnull' => false,
					'length' => 200,
				]);
			}
		}

		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$contextCount = $this->backfillContexts();
		$nodeCount = $this->backfillNodeRelations();

		$output->info('Version3000Date20261215000000: backfilled slug for ' . $contextCount . ' applications and ' . $nodeCount . ' application nodes.');
	}

	private function backfillContexts(): int {
		$select = $this->connection->getQueryBuilder();
		$select->select('id')
			->from(self::CONTEXT_TABLE)
			->where($select->expr()->isNull('slug'));
		$result = $select->executeQuery();
		$contextIds = [];
		while ($row = $result->fetchAssociative()) {
			$contextIds[] = (int)$row['id'];
		}
		$result->closeCursor();

		$update = $this->connection->getQueryBuilder();
		$update->update(self::CONTEXT_TABLE)
			->set('slug', $update->createParameter('slug'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		// the id is unique, and the form application_<number> is reserved for these slugs
		$count = 0;
		$this->connection->beginTransaction();
		try {
			foreach ($contextIds as $contextId) {
				$update->setParameter('slug', 'application_' . $contextId);
				$update->setParameter('id', $contextId, IQueryBuilder::PARAM_INT);
				$count += $update->executeStatement();
			}
			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
		return $count;
	}

	private function backfillNodeRelations(): int {
		$select = $this->connection->getQueryBuilder();
		$select->select('id', 'context_id', 'node_id', 'node_type', 'slug')
			->from(self::NODE_REL_TABLE)
			->orderBy('context_id')
			->addOrderBy('id');
		$result = $select->executeQuery();
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();

		$slugs = self::backfillNodeSlugs($rows);

		$update = $this->connection->getQueryBuilder();
		$update->update(self::NODE_REL_TABLE)
			->set('slug', $update->createParameter('slug'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		$count = 0;
		$this->connection->beginTransaction();
		try {
			foreach ($slugs as $nodeRelId => $slug) {
				$update->setParameter('slug', $slug);
				$update->setParameter('id', $nodeRelId, IQueryBuilder::PARAM_INT);
				$count += $update->executeStatement();
			}
			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
		return $count;
	}

	/**
	 * The slugs for the relations that have none: table_{node_id} or view_{node_id},
	 * with a suffix when the application already uses that slug. The same node can be
	 * in an application twice, so the suffix is needed even without renamed nodes.
	 *
	 * @param list<array{id: int|string, context_id: int|string, node_id: int|string, node_type: int|string, slug: ?string}> $rows
	 * @return array<int, string> the new slug by relation id
	 */
	public static function backfillNodeSlugs(array $rows): array {
		$takenByContext = [];
		foreach ($rows as $row) {
			if ($row['slug'] !== null && $row['slug'] !== '') {
				$takenByContext[(int)$row['context_id']][$row['slug']] = true;
			}
		}

		$slugs = [];
		foreach ($rows as $row) {
			if ($row['slug'] !== null && $row['slug'] !== '') {
				continue;
			}
			$contextId = (int)$row['context_id'];
			$base = ((int)$row['node_type'] === self::NODE_TYPE_VIEW ? 'view_' : 'table_') . (int)$row['node_id'];
			$slug = $base;
			for ($suffix = 2; isset($takenByContext[$contextId][$slug]); $suffix++) {
				$slug = $base . '_' . $suffix;
			}
			$takenByContext[$contextId][$slug] = true;
			$slugs[(int)$row['id']] = $slug;
		}
		return $slugs;
	}
}
