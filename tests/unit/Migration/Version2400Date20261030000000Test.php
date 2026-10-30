<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OCA\Tables\Migration\Version2400Date20261030000000;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Filling the start pages of existing applications, against the database.
 */
class Version2400Date20261030000000Test extends DatabaseTestCase {
	private Version2400Date20261030000000 $migration;

	protected function setUp(): void {
		parent::setUp();
		$this->cleanupTablesData();
		$this->migration = new Version2400Date20261030000000($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testAnEmptyStartPageGetsAHeaderAndItsTablesInPageOrderAndASecondRunChangesNothing(): void {
		$contextId = $this->insertContext('Intake portal', 'Requests from residents');
		$startPage = $this->insertPage($contextId, 'startpage');
		$gridPage = $this->insertPage($contextId, 'grid');
		$tasks = $this->insertNode($contextId, 0, 11);
		$openTasks = $this->insertNode($contextId, 1, 12);
		$this->insertContent($startPage, $tasks, 20);
		$this->insertContent($startPage, $openTasks, 10);
		$this->insertContent($startPage, 999999, 30);

		$this->migrate();

		$expected = [
			['header', 0, 0, 12, 2, ['heading' => 'Intake portal', 'subheading' => 'Requests from residents', 'textAlign' => 'left', 'backgroundColor' => '', 'textColor' => ''], null],
			['data', 0, 2, 12, 5, [], $openTasks],
			['data', 0, 7, 12, 5, [], $tasks],
		];
		$this->assertSame($expected, $this->widgets($startPage));
		$this->assertSame([], $this->widgets($gridPage));

		$this->migrate();
		$this->assertSame($expected, $this->widgets($startPage));
	}

	public function testAStartPageWithWidgetsIsLeftAlone(): void {
		$contextId = $this->insertContext('Arranged', '');
		$startPage = $this->insertPage($contextId, 'startpage');
		$this->insertContent($startPage, $this->insertNode($contextId, 0, 11), 10);
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_widget')
			->values([
				'page_id' => $qb->createNamedParameter($startPage, IQueryBuilder::PARAM_INT),
				'type' => $qb->createNamedParameter('text'),
				'grid_width' => $qb->createNamedParameter(6, IQueryBuilder::PARAM_INT),
				'grid_height' => $qb->createNamedParameter(2, IQueryBuilder::PARAM_INT),
				'settings' => $qb->createNamedParameter('{"text":"Mine"}'),
			])
			->executeStatement();

		$this->migrate();

		$this->assertSame([['text', 0, 0, 6, 2, ['text' => 'Mine'], null]], $this->widgets($startPage));
	}

	public function testAStartPageWithoutTablesGetsOnlyTheHeader(): void {
		$startPage = $this->insertPage($this->insertContext('Empty', ''), 'startpage');

		$this->migrate();

		$this->assertSame(['header'], array_column($this->widgets($startPage), 0));
	}

	private function migrate(): void {
		$this->migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);
	}

	private function insertContext(string $name, string $description): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_context')
			->values([
				'name' => $qb->createNamedParameter($name),
				'icon' => $qb->createNamedParameter('apps'),
				'description' => $qb->createNamedParameter($description),
				'owner_id' => $qb->createNamedParameter('alice'),
				'owner_type' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function insertPage(int $contextId, string $pageType): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_page')
			->values([
				'context_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'page_type' => $qb->createNamedParameter($pageType),
			])
			->executeStatement();
		$pageId = $qb->getLastInsertId();
		$name = $this->connectionAdapter->getQueryBuilder();
		$name->update('tables_contexts_page')
			->set('technical_name', $name->createNamedParameter($pageType === 'startpage' ? 'dashboard' : 'page_' . $pageId))
			->where($name->expr()->eq('id', $name->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return $pageId;
	}

	private function insertNode(int $contextId, int $nodeType, int $nodeId): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_rel_context_node')
			->values([
				'context_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter($nodeType, IQueryBuilder::PARAM_INT),
				'node_id' => $qb->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT),
				'permissions' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function insertContent(int $pageId, int $nodeRelId, int $order): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_page_content')
			->values([
				'page_id' => $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT),
				'node_rel_id' => $qb->createNamedParameter($nodeRelId, IQueryBuilder::PARAM_INT),
				'order' => $qb->createNamedParameter($order, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	/**
	 * @return list<array{string, int, int, int, int, array<string, mixed>, ?int}> type, place, settings and source of each widget
	 */
	private function widgets(int $pageId): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('w.type', 'w.grid_x', 'w.grid_y', 'w.grid_width', 'w.grid_height', 'w.settings', 's.node_rel_id')
			->from('tables_contexts_widget', 'w')
			->leftJoin('w', 'tables_contexts_widget_source', 's', $qb->expr()->eq('s.widget_id', 'w.id'))
			->where($qb->expr()->eq('w.page_id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)))
			->orderBy('w.grid_y')
			->addOrderBy('w.id');
		$result = $qb->executeQuery();
		$widgets = [];
		while ($row = $result->fetchAssociative()) {
			$widgets[] = [
				$row['type'], (int)$row['grid_x'], (int)$row['grid_y'], (int)$row['grid_width'], (int)$row['grid_height'],
				json_decode((string)$row['settings'], true), $row['node_rel_id'] === null ? null : (int)$row['node_rel_id'],
			];
		}
		$result->closeCursor();
		return $widgets;
	}
}
