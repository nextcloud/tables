<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\TemplateCalculationService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use Psr\Log\LoggerInterface;

class CalculatedTextIntegrationTest extends DatabaseTestCase {
	private Row2Mapper $mapper;
	private ColumnMapper $columns;
	private int $tableId;
	private int $sourceId;
	private int $targetId;
	private array $rowIds = [];

	protected function setUp(): void {
		parent::setUp();
		$logger = $this->createMock(LoggerInterface::class);
		$user = $this->createMock(UserHelper::class);
		$this->columns = new ColumnMapper($this->connectionAdapter, $logger);
		$this->mapper = new Row2Mapper('test_user', $this->connectionAdapter, $logger, $user,
			new RowSleeveMapper($this->connectionAdapter, $logger),
			new ColumnsHelper($user, $this->createMock(CircleHelper::class)), $this->columns);
		$this->tableId = $this->createTestTable()['id'];
		$this->sourceId = $this->createTestColumn($this->tableId, ['title' => 'Name', 'subtype' => 'line'])['id'];
		$this->targetId = $this->createTestColumn($this->tableId, [
			'title' => 'Display',
			'subtype' => 'template',
			'custom_settings' => json_encode(['template' => '{Name}!', 'bindings' => ['Name' => $this->sourceId]], JSON_THROW_ON_ERROR),
		])['id'];
		foreach (['Anna', 'Berta'] as $name) {
			$this->rowIds[] = $this->createTestRowWithData($this->tableId, [], [$this->sourceId => $name])['id'];
		}
	}

	protected function tearDown(): void {
		if (isset($this->tableId)) {
			foreach (['tables_views', 'tables_row_cells_text', 'tables_row_sleeves', 'tables_columns', 'tables_tables'] as $table) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$field = $table === 'tables_tables' ? 'id' : 'table_id';
				if ($table === 'tables_row_cells_text') {
					$qb->delete($table)->where($qb->expr()->in('column_id', $qb->createNamedParameter([$this->sourceId, $this->targetId], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
				} else {
					$qb->delete($table)->where($qb->expr()->eq($field, $qb->createNamedParameter($this->tableId)));
				}
				$qb->executeStatement();
			}
		}
		parent::tearDown();
	}

	private function backfill(): void {
		$this->mapper->recalculateTemplateColumn($this->columns->find($this->targetId), $this->columns->findAllByTable($this->tableId), 'test_user');
	}

	private function results(): array {
		$rows = $this->mapper->findAll([$this->sourceId, $this->targetId], $this->tableId, userId: 'test_user');
		return array_map(fn ($row) => array_column($row->getData(), 'value', 'columnId')[$this->targetId] ?? null, $rows);
	}

	public function testBackfillAndTemplateChange(): void {
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());
		$this->assertSame(['Anna!', 'Berta!'], $this->results());
		$column = $this->columns->find($this->targetId);
		$this->mapper->withTemplateWriteTransaction($this->tableId, function () use ($column): void {
			$column->setCustomSettings(json_encode(['template' => 'Hello {Name}', 'bindings' => ['Name' => $this->sourceId]], JSON_THROW_ON_ERROR));
			$this->columns->update($column);
			$this->backfill();
		});
		$this->assertSame(['Hello Anna', 'Hello Berta'], $this->results());
	}

	public function testRollbackAfterBackfill(): void {
		try {
			$this->mapper->withTemplateWriteTransaction($this->tableId, function (): void {
				$this->backfill();
				throw new \RuntimeException('rollback sentinel');
			});
			$this->fail('Expected rollback');
		} catch (\RuntimeException $e) {
			$this->assertSame('rollback sentinel', $e->getMessage());
		}
		$this->assertSame([null, null], $this->results());
	}

	public function testHiddenSourceDeniesProjection(): void {
		$this->expectException(PermissionError::class);
		(new TemplateCalculationService())->assertProjection($this->columns->findAllByTable($this->tableId), [$this->targetId]);
	}

	public function testHiddenCalculatedFilterIsDenied(): void {
		$this->expectException(PermissionError::class);
		(new TemplateCalculationService())->assertProjection($this->columns->findAllByTable($this->tableId), [$this->sourceId], [$this->targetId]);
	}
	public function testSchemaCacheRefreshesAfterExternalUpdate(): void {
		$this->assertSame('Name', $this->columns->find($this->sourceId)->getTitle());
		$other = new ColumnMapper($this->connectionAdapter, $this->createMock(LoggerInterface::class));
		$source = $other->find($this->sourceId);
		$source->setTitle('Renamed');
		$other->update($source);
		$this->mapper->withTemplateWriteTransaction($this->tableId, function (): void {
			$this->assertSame('Renamed', $this->columns->find($this->sourceId)->getTitle());
			$this->backfill();
		});
		$this->assertSame(['Anna!', 'Berta!'], $this->results());
	}

	public function testRolledBackSchemaDoesNotRemainCached(): void {
		$this->columns->find($this->targetId);
		try {
			$this->mapper->withTemplateWriteTransaction($this->tableId, function (): void {
				$column = $this->columns->find($this->targetId);
				$column->setCustomSettings(json_encode(['template' => 'Changed {Name}', 'bindings' => ['Name' => $this->sourceId]], JSON_THROW_ON_ERROR));
				$this->columns->update($column);
				$this->backfill();
				throw new \RuntimeException('rollback schema');
			});
			$this->fail('Expected rollback');
		} catch (\RuntimeException $e) {
			$this->assertSame('rollback schema', $e->getMessage());
		}
		$this->assertSame('{Name}!', $this->columns->find($this->targetId)->getCustomSettingsArray()['template']);
		$this->assertSame([null, null], $this->results());
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());
		$this->assertSame(['Anna!', 'Berta!'], $this->results());
	}

	public function testColumnDeletionRollsBackCellsAndSchema(): void {
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());
		try {
			$this->mapper->withTemplateWriteTransaction($this->tableId, function (): void {
				$column = $this->columns->find($this->targetId);
				$this->mapper->deleteDataForColumn($column);
				$this->columns->delete($column);
				throw new \RuntimeException('rollback deletion');
			});
			$this->fail('Expected rollback');
		} catch (\RuntimeException $e) {
			$this->assertSame('rollback deletion', $e->getMessage());
		}
		$this->assertSame('template', $this->columns->find($this->targetId)->getSubtype());
		$this->assertSame(['Anna!', 'Berta!'], $this->results());
	}

	public function testCommittedColumnDeletionRemovesOnlyDerivedCells(): void {
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());
		$this->mapper->withTemplateWriteTransaction($this->tableId, function (): void {
			$column = $this->columns->find($this->targetId);
			$this->mapper->deleteDataForColumn($column);
			$this->columns->delete($column);
		});
		$rows = $this->mapper->findAll([$this->sourceId], $this->tableId, userId: 'test_user');
		$this->assertSame(['Anna', 'Berta'], array_map(fn ($row) => array_column($row->getData(), 'value', 'columnId')[$this->sourceId], $rows));
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('tables_row_cells_text')
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($this->targetId)));
		$this->assertSame(0, (int)$qb->executeQuery()->fetchOne());
		$this->expectException(\OCP\AppFramework\Db\DoesNotExistException::class);
		$this->columns->find($this->targetId);
	}
	public function testColumnServiceRollsBackWhenViewCleanupFails(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$user = $this->createMock(UserHelper::class);
		$tables = new \OCA\Tables\Db\TableMapper($this->connectionAdapter, $user);
		$views = new \OCA\Tables\Db\ViewMapper($this->connectionAdapter, $user);
		$view = new \OCA\Tables\Db\View();
		$view->setUuid(null);
		$view->setTableId($this->tableId);
		$view->setTitle('Rollback view');
		$view->setDescription('Rollback integration fixture');
		$view->setEmoji('');
		$view->setSort('[]');
		$view->setFilter('[]');
		$view->setViewSettings('{}');
		$view->setCreatedBy('user1');
		$view->setLastEditBy('user1');
		$view->setCreatedAt(date('Y-m-d H:i:s'));
		$view->setLastEditAt(date('Y-m-d H:i:s'));
		$view->setColumns(json_encode([$this->sourceId, $this->targetId], JSON_THROW_ON_ERROR));
		$view = $views->insert($view);
		$viewId = $view->getId();
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());

		$permissions = $this->createMock(\OCA\Tables\Service\PermissionsService::class);
		$permissions->method('canDeleteColumnsByTableId')->willReturn(true);
		$rowService = $this->createMock(\OCA\Tables\Service\RowService::class);
		$rowService->method('withTemplateWriteTransaction')->willReturnCallback(fn ($id, $operation) => $this->mapper->withTemplateWriteTransaction($id, $operation));
		$rowService->method('deleteColumnDataFromRows')->willReturnCallback(fn ($column) => $this->mapper->deleteDataForColumn($column));
		$viewService = $this->createMock(\OCA\Tables\Service\ViewService::class);
		$viewService->expects($this->once())->method('removeColumnFromViewsInTransaction')
			->willReturnCallback(function () use ($views, $viewId): array {
				$view = $views->find($viewId);
				$view->setColumns(json_encode([$this->sourceId], JSON_THROW_ON_ERROR));
				$views->update($view);
				throw new \RuntimeException('view cleanup failed');
			});
		$viewService->expects($this->never())->method('notifyColumnRemovalFromViews');
		$activity = $this->createMock(\OCA\Tables\Activity\ActivityManager::class);
		$activity->expects($this->never())->method('triggerEvent');
		$service = new \OCA\Tables\Service\ColumnService(
			$permissions, $logger, 'user1', $this->columns, $tables, $viewService, $rowService,
			$activity, $this->createMock(\OCA\Tables\Notification\NotificationHelper::class),
			$this->createMock(\OCP\IL10N::class), $user,
			$this->createMock(\OCA\Tables\Validation\ColumnDtoValidator::class),
			$this->createMock(\OCA\Tables\Service\Support\AuditLogServiceInterface::class),
		);
		try {
			$service->delete($this->targetId, false, 'user1');
			$this->fail('Expected view cleanup failure');
		} catch (\RuntimeException $e) {
			$this->assertSame('view cleanup failed', $e->getMessage());
		}
		$this->assertSame('template', $this->columns->find($this->targetId)->getSubtype());
		$this->assertSame(['Anna!', 'Berta!'], $this->results());
		$freshViews = new \OCA\Tables\Db\ViewMapper($this->connectionAdapter, $user);
		$this->assertSame([$this->sourceId, $this->targetId], $freshViews->find($viewId)->getColumnIds());
	}
	public function testEventRecipientsCannotObserveHiddenCalculatedDependencies(): void {
		$this->mapper->withTemplateWriteTransaction($this->tableId, fn () => $this->backfill());
		$view = new \OCA\Tables\Db\View();
		$view->setId(42);
		$view->setTableId($this->tableId);
		$view->setColumnsArray([$this->targetId]);
		$this->assertSame([], $this->mapper->filterUsersSeeingRow($this->rowIds[0], $view, ['alice', 'bob']));
		$view->setColumnsArray([$this->sourceId]);
		$view->setFilterArray([[['columnId' => $this->targetId, 'operator' => 'contains', 'value' => 'Anna']]]);
		$this->assertSame([], $this->mapper->filterUsersSeeingRow($this->rowIds[0], $view, ['alice', 'bob']));
		$view->setColumnsArray([$this->sourceId, $this->targetId]);
		$this->assertSame(['alice', 'bob'], $this->mapper->filterUsersSeeingRow($this->rowIds[0], $view, ['alice', 'bob']));
		$this->assertSame([], $this->mapper->filterUsersSeeingRow($this->rowIds[1], $view, ['alice', 'bob']));
		$view->setFilterArray([]);
		$this->assertSame(['alice', 'bob'], $this->mapper->filterUsersSeeingRow($this->rowIds[1], $view, ['alice', 'bob']));
	}

	/** @dataProvider assignmentOutcomes */
	public function testCalculatedCreationAndViewAssignmentAreAtomic(bool $fail): void {
		$logger = $this->createMock(LoggerInterface::class);
		$user = $this->createMock(UserHelper::class);
		$tables = new \OCA\Tables\Db\TableMapper($this->connectionAdapter, $user);
		$views = new \OCA\Tables\Db\ViewMapper($this->connectionAdapter, $user);
		$view = new \OCA\Tables\Db\View();
		$view->setUuid(null);
		$view->setTableId($this->tableId);
		$view->setTitle('Assignment view');
		$view->setDescription('Integration fixture');
		$view->setEmoji('');
		$view->setSort('[]');
		$view->setFilter('[]');
		$view->setViewSettings('{}');
		$view->setCreatedBy('user1');
		$view->setLastEditBy('user1');
		$view->setCreatedAt(date('Y-m-d H:i:s'));
		$view->setLastEditAt(date('Y-m-d H:i:s'));
		$view->setColumnsArray([$this->sourceId]);
		$viewId = $views->insert($view)->getId();
		$permissions = $this->createMock(\OCA\Tables\Service\PermissionsService::class);
		$permissions->method('canCreateColumns')->willReturn(true);
		$rowService = $this->createMock(\OCA\Tables\Service\RowService::class);
		$rowService->method('withTemplateWriteTransaction')->willReturnCallback(fn ($id, $operation) => $this->mapper->withTemplateWriteTransaction($id, $operation));
		$rowService->method('recalculateTemplateColumn')->willReturnCallback(function ($column, $userId): void {
			$this->mapper->recalculateTemplateColumn($column, $this->columns->findAllByTable($this->tableId), $userId);
		});
		$newId = null;
		$viewService = $this->createMock(\OCA\Tables\Service\ViewService::class);
		$viewService->expects($this->once())->method('addCalculatedColumnToViewInTransaction')
			->willReturnCallback(function ($id, $column) use ($views, $viewId, $fail, &$newId): array {
				$this->assertSame($viewId, $id);
				$newId = $column->getId();
				$view = $views->find($id);
				$view->setColumnsArray([$this->sourceId, $newId]);
				$views->update($view);
				$rows = $this->mapper->findAll([$newId], $this->tableId, userId: 'user1');
				$this->assertSame(['Anna?', 'Berta?'], array_map(fn ($row) => $row->getData()[0]['value'], $rows));
				if ($fail) {
					throw new \RuntimeException('assignment failed after writing view');
				}
				return [];
			});
		$viewService->expects($fail ? $this->never() : $this->once())->method('notifyCalculatedColumnAddedToViews');
		$activity = $this->createMock(\OCA\Tables\Activity\ActivityManager::class);
		$activity->expects($fail ? $this->never() : $this->once())->method('triggerEvent');
		$notification = $this->createMock(\OCA\Tables\Notification\NotificationHelper::class);
		$notification->expects($fail ? $this->never() : $this->once())->method('sendNotification');
		$service = new \OCA\Tables\Service\ColumnService(
			$permissions, $logger, 'user1', $this->columns, $tables, $viewService, $rowService,
			$activity, $notification, $this->createMock(\OCP\IL10N::class), $user,
			$this->createMock(\OCA\Tables\Validation\ColumnDtoValidator::class),
			$this->createMock(\OCA\Tables\Service\Support\AuditLogServiceInterface::class),
		);
		try {
			$dto = new \OCA\Tables\Dto\Column(title: 'New display', type: 'text', subtype: 'template', customSettings: '{"template":"{Name}?"}');
			try {
				$created = $service->create('user1', $this->tableId, null, $dto, [$viewId, $viewId]);
				$this->assertFalse($fail, 'Expected rollback');
				$this->assertSame($newId, $created->getId());
			} catch (\RuntimeException $e) {
				$this->assertTrue($fail);
				$this->assertSame('assignment failed after writing view', $e->getMessage());
			}
			$this->assertNotNull($newId);
			$freshViews = new \OCA\Tables\Db\ViewMapper($this->connectionAdapter, $user);
			$this->assertSame($fail ? [$this->sourceId] : [$this->sourceId, $newId], $freshViews->find($viewId)->getColumnIds());
			$ids = array_map(fn ($column) => $column->getId(), $this->columns->findAllByTable($this->tableId));
			$this->assertSame(!$fail, in_array($newId, $ids, true));
			$qb = $this->connectionAdapter->getQueryBuilder();
			$qb->select($qb->func()->count('*'))->from('tables_row_cells_text')
				->where($qb->expr()->eq('column_id', $qb->createNamedParameter($newId)));
			$this->assertSame($fail ? 0 : 2, (int)$qb->executeQuery()->fetchOne());
		} finally {
			if ($newId !== null) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$qb->delete('tables_row_cells_text')->where($qb->expr()->eq('column_id', $qb->createNamedParameter($newId)))->executeStatement();
			}
		}
	}

	public static function assignmentOutcomes(): array {
		return ['commit' => [false], 'rollback' => [true]];
	}

	public function testLateSourceDefaultAndDefaultChangesRecalculateExistingRows(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$user = $this->createMock(UserHelper::class);
		$permissions = $this->createMock(\OCA\Tables\Service\PermissionsService::class);
		$permissions->method('canUpdateColumnsByTableId')->willReturn(true);
		$permissions->method('canCreateColumns')->willReturn(true);
		$rowService = $this->createMock(\OCA\Tables\Service\RowService::class);
		$rowService->method('withTemplateWriteTransaction')->willReturnCallback(fn ($id, $operation) => $this->mapper->withTemplateWriteTransaction($id, $operation));
		$rowService->method('recalculateTemplateColumn')->willReturnCallback(function ($column, $userId): void {
			$this->mapper->recalculateTemplateColumn($column, $this->columns->findAllByTable($this->tableId), $userId);
		});
		$service = new \OCA\Tables\Service\ColumnService(
			$permissions, $logger, 'user1', $this->columns, new \OCA\Tables\Db\TableMapper($this->connectionAdapter, $user),
			$this->createMock(\OCA\Tables\Service\ViewService::class), $rowService,
			$this->createMock(\OCA\Tables\Activity\ActivityManager::class),
			$this->createMock(\OCA\Tables\Notification\NotificationHelper::class),
			$this->createMock(\OCP\IL10N::class), $user,
			$this->createMock(\OCA\Tables\Validation\ColumnDtoValidator::class),
			$this->createMock(\OCA\Tables\Service\Support\AuditLogServiceInterface::class),
		);
		$this->backfill();
		$source = $service->create('user1', $this->tableId, null, new \OCA\Tables\Dto\Column(title: 'Company', type: 'text', subtype: 'line', textDefault: 'Nord'));
		$service->update($this->targetId, 'user1', new \OCA\Tables\Dto\Column(customSettings: '{"template":"{Name} - {Company}"}'));
		$this->assertSame(['Anna - Nord', 'Berta - Nord'], $this->results());
		$service->update($source->getId(), 'user1', new \OCA\Tables\Dto\Column(textDefault: 'Sued'));
		$this->assertSame(['Anna - Sued', 'Berta - Sued'], $this->results());
		$service->update($source->getId(), 'user1', new \OCA\Tables\Dto\Column(textDefault: ''));
		$this->assertSame(['Anna - ', 'Berta - '], $this->results());
		$rows = $this->mapper->findAll([$source->getId()], $this->tableId, userId: 'user1');
		foreach ($rows as $row) {
			$this->assertArrayNotHasKey($source->getId(), array_column($row->getData(), 'value', 'columnId'));
		}
	}

}
