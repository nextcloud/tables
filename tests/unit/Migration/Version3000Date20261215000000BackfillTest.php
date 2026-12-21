<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Migration\Version3000Date20261215000000;
use OCA\Tables\Migration\Version3000Date20261215000001;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Filling in the slugs of existing applications and their nodes, against the
 * database. The slug columns are made nullable for each test, as they are
 * before the backfill, and Version3000Date20261215000001 makes them NOT NULL
 * again afterwards, which only works once every row has a slug.
 */
class Version3000Date20261215000000BackfillTest extends DatabaseTestCase {
	private const SLUG_TABLES = ['tables_contexts_context', 'tables_contexts_rel_context_node'];

	private Version3000Date20261215000000 $migration;
	/** @var list<int> */
	private array $contextIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->migration = new Version3000Date20261215000000($this->connectionAdapter);
		$schema = $this->schema();
		foreach (self::SLUG_TABLES as $tableName) {
			$schema->getTable($tableName)->getColumn('slug')->setNotnull(false);
		}
		$this->connection->migrateToSchema($schema->getWrappedSchema());
	}

	protected function tearDown(): void {
		if ($this->contextIds !== []) {
			foreach (['rel_context_node' => 'context_id', 'context' => 'id'] as $table => $column) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$qb->delete('tables_contexts_' . $table)
					->where($qb->expr()->in($column, $qb->createNamedParameter($this->contextIds, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
		}
		$this->restoreNotNull();
		parent::tearDown();
	}

	public function testFillsInEveryMissingSlugAndASecondRunChangesNothing(): void {
		$migrated = $this->insertContext(null);
		$keptSlug = 'backfill_kept_' . bin2hex(random_bytes(6));
		$kept = $this->insertContext($keptSlug);
		$table = $this->insertRelation($migrated, Application::NODE_TYPE_TABLE, 5, null);
		$sameTable = $this->insertRelation($migrated, Application::NODE_TYPE_TABLE, 5, null);
		$view = $this->insertRelation($migrated, Application::NODE_TYPE_VIEW, 7, null);
		$named = $this->insertRelation($migrated, Application::NODE_TYPE_TABLE, 8, 'table_6');
		$clashing = $this->insertRelation($migrated, Application::NODE_TYPE_TABLE, 6, null);
		$otherApplication = $this->insertRelation($kept, Application::NODE_TYPE_TABLE, 5, null);

		$this->migrate();

		$expectedContexts = [$migrated => 'application_' . $migrated, $kept => $keptSlug];
		$expectedNodes = [
			$table => 'table_5',
			$sameTable => 'table_5_2',
			$view => 'view_7',
			$named => 'table_6',
			$clashing => 'table_6_2',
			$otherApplication => 'table_5',
		];
		$this->assertSame($expectedContexts, $this->slugs('context', 'id'));
		$this->assertSame($expectedNodes, $this->slugs('rel_context_node', 'context_id'));

		$this->migrate();

		$this->assertSame($expectedContexts, $this->slugs('context', 'id'));
		$this->assertSame($expectedNodes, $this->slugs('rel_context_node', 'context_id'));

		$this->restoreNotNull();
		foreach (self::SLUG_TABLES as $tableName) {
			$this->assertTrue($this->schema()->getTable($tableName)->getColumn('slug')->getNotnull());
		}
	}

	private function migrate(): void {
		$this->migration->postSchemaChange(new NullOutput(), fn () => $this->schema(), []);
	}

	private function restoreNotNull(): void {
		$schema = $this->schema();
		(new Version3000Date20261215000001())->changeSchema(new NullOutput(), static fn () => $schema, []);
		$this->connection->migrateToSchema($schema->getWrappedSchema());
	}

	private function schema(): SchemaWrapper {
		return new SchemaWrapper($this->connection);
	}

	private function insertContext(?string $slug): int {
		$id = $this->insert('context', ['name' => 'Backfill', 'icon' => 'apps', 'description' => '', 'owner_id' => 'alice', 'owner_type' => 0, 'slug' => $slug]);
		$this->contextIds[] = $id;
		return $id;
	}

	private function insertRelation(int $contextId, int $nodeType, int $nodeId, ?string $slug): int {
		return $this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => $nodeType, 'node_id' => $nodeId, 'permissions' => 1, 'slug' => $slug]);
	}

	/**
	 * @param array<string, int|string|null> $values
	 */
	private function insert(string $table, array $values): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_' . $table)
			->values(array_map(static fn (int|string|null $value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @return array<int, ?string> slug by row id, of the rows of this test's applications
	 */
	private function slugs(string $table, string $contextColumn): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('id', 'slug')
			->from('tables_contexts_' . $table)
			->where($qb->expr()->in($contextColumn, $qb->createNamedParameter($this->contextIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id');
		$result = $qb->executeQuery();
		$slugs = [];
		while ($row = $result->fetchAssociative()) {
			$slugs[(int)$row['id']] = $row['slug'];
		}
		$result->closeCursor();
		return $slugs;
	}
}
