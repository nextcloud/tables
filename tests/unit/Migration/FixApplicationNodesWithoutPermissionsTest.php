<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\FixApplicationNodesWithoutPermissions;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Migration\IOutput;

/**
 * Repairing application nodes without permissions, against the database.
 */
class FixApplicationNodesWithoutPermissionsTest extends DatabaseTestCase {
	private FixApplicationNodesWithoutPermissions $step;

	protected function setUp(): void {
		parent::setUp();
		// the step repairs every node it finds; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
		$this->step = new FixApplicationNodesWithoutPermissions($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testANodeWithoutPermissionsGetsReadAndASecondRunChangesNothing(): void {
		$contextId = $this->insert('context', ['name' => 'Intake portal', 'icon' => 'apps', 'description' => '', 'owner_id' => 'alice', 'owner_type' => 0]);
		$none = $this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 0, 'node_id' => 11, 'permissions' => 0]);
		$noneView = $this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 1, 'node_id' => 12, 'permissions' => 0]);
		$read = $this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 0, 'node_id' => 13, 'permissions' => 1]);
		$all = $this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 0, 'node_id' => 14, 'permissions' => 31]);

		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame([$none => 1, $noneView => 1, $read => 1, $all => 31], $this->permissions($contextId));

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('0 application nodes without permissions now have read permissions.');
		$this->step->run($output);

		$this->assertSame([$none => 1, $noneView => 1, $read => 1, $all => 31], $this->permissions($contextId));
	}

	/**
	 * @param array<string, int|string> $values
	 */
	private function insert(string $table, array $values): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_' . $table)
			->values(array_map(static fn (int|string $value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @return array<int, int> permissions by node relation id
	 */
	private function permissions(int $contextId): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('id', 'permissions')
			->from('tables_contexts_rel_context_node')
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		$result = $qb->executeQuery();
		$permissions = [];
		while ($row = $result->fetchAssociative()) {
			$permissions[(int)$row['id']] = (int)$row['permissions'];
		}
		$result->closeCursor();
		return $permissions;
	}
}
