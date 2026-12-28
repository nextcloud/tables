<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnTypes\IColumnTypeBusiness;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RowServiceUpdateAliasTest extends TestCase {
	private const TABLE_ID = 5;
	private const VIEW_ID = 3;
	private const ROW_ID = 13;

	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private Row2Mapper&MockObject $row2Mapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	private RowService $service;

	protected function setUp(): void {
		parent::setUp();

		$visible = $this->column(1, 'tech_a');
		$hidden = $this->column(2, 'tech_b');

		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAll')->willReturn([$visible]);
		$this->columnMapper->method('findAllByTable')->willReturn([$visible, $hidden]);

		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::TABLE_ID);
		$view->setColumns(json_encode([['columnId' => 1, 'order' => 0]]));
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->viewMapper->method('find')->willReturn($view);

		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->row2Mapper->method('getTableIdForRow')->willReturn(self::TABLE_ID);
		$this->row2Mapper->method('find')->willReturnCallback(fn () => $this->row());
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(true);
		$this->row2Mapper->method('update')->willReturnArgument(0);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByViewId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByTableId')->willReturn(true);

		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')->willReturn($this->createMock(IColumnTypeBusiness::class));

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);

		$this->service = new RowService(
			new NullLogger(),
			'alice',
			$permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$this->createMock(\OCA\Tables\Db\TableMapper::class),
			$this->row2Mapper,
			$this->eventDispatcher,
			$columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			$this->createMock(RowQueryResolver::class),
			$this->createMock(RowObjectInputConverter::class),
		);
	}

	private function column(int $id, string $technicalName): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTableId(self::TABLE_ID);
		$column->setType('text');
		$column->setTechnicalName($technicalName);
		return $column;
	}

	private function row(): Row2 {
		$row = new Row2();
		$row->setId(self::ROW_ID);
		$row->setTableId(self::TABLE_ID);
		$row->setData([['columnId' => 1, 'value' => 'old'], ['columnId' => 2, 'value' => 'hidden']]);
		return $row;
	}

	private function captureUpdatedEvent(): \ArrayObject {
		$captured = new \ArrayObject();
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use ($captured): void {
			if ($event instanceof RowUpdatedEvent) {
				$captured['event'] = $event;
			}
		});
		return $captured;
	}

	public function testUpdateThroughViewUsesTechnicalNamesOfHiddenColumnsInEvent(): void {
		$captured = $this->captureUpdatedEvent();

		$result = $this->service->updateSet(self::ROW_ID, self::VIEW_ID, [['columnId' => 1, 'value' => 'new']], 'alice', null);

		$dataByAlias = $captured['event']->getWebhookSerializable()['dataByAlias'];
		$this->assertSame(['tech_a', 'tech_b'], array_keys($dataByAlias));
		$this->assertSame(['tech_a'], array_keys($result->getDataByAlias()));
	}

	public function testUpdateThroughTableKeepsTechnicalNamesInEvent(): void {
		$captured = $this->captureUpdatedEvent();

		$result = $this->service->updateSet(self::ROW_ID, null, [['columnId' => 1, 'value' => 'new']], 'alice', self::TABLE_ID);

		$dataByAlias = $captured['event']->getWebhookSerializable()['dataByAlias'];
		$this->assertSame(['tech_a', 'tech_b'], array_keys($dataByAlias));
		$this->assertSame(['tech_a', 'tech_b'], array_keys($result->getDataByAlias()));
	}
}
