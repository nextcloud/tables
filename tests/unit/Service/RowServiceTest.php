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
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RowServiceTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $columnMapper;
	private Row2Mapper&MockObject $row2Mapper;
	private RowService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);

		$this->service = new RowService(
			$this->createMock(LoggerInterface::class),
			'user1',
			$this->permissionsService,
			$this->columnMapper,
			$this->createMock(ViewMapper::class),
			$this->createMock(TableMapper::class),
			$this->row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(RowVisibilityService::class),
		);
	}

	public function testUpdateRejectsWrongTableBeforeLoadingRow(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(42)->willReturn(2);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->permissionsService->expects($this->never())->method('canReadRowsByElementId');

		$this->expectException(InternalError::class);
		$this->service->updateSet(42, null, [], 'user1', 1);
	}

	public function testUpdateRejectsMissingReadPermissionBeforeLoadingRow(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(42)->willReturn(1);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->permissionsService->method('canReadRowsByElementId')->with(1, 'table', 'user1')->willReturn(false);

		$this->expectException(NotFoundError::class);
		$this->service->updateSet(42, null, [], 'user1', 1);
	}

	public function testSuccessfulTableUpdateLoadsColumnsOnce(): void {
		$column = new Column();
		$row = new Row2();
		$row->setId(42);
		$row->setTableId(1);
		$row->markAsLoaded();

		$this->row2Mapper->method('getTableIdForRow')->with(42)->willReturn(1);
		$this->permissionsService->method('canReadRowsByElementId')->with(1, 'table', 'user1')->willReturn(true);
		$this->permissionsService->method('canUpdateRowsByTableId')->with(1, 'user1')->willReturn(true);
		$this->columnMapper->expects($this->once())->method('findAllByTable')->with(1)->willReturn([$column]);
		$this->row2Mapper->expects($this->once())->method('find')->with(42, [$column])->willReturn($row);
		$this->row2Mapper->expects($this->once())->method('update')->with($row, 'user1')->willReturn($row);

		$this->assertSame($row, $this->service->updateSet(42, null, [], 'user1', 1));
	}

	public function testDeleteRejectsWrongTableBeforeLoadingRow(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(42)->willReturn(2);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->permissionsService->expects($this->never())->method('canReadRowsByElementId');

		$this->expectException(InternalError::class);
		$this->service->delete(42, null, 'user1', 1);
	}

	public function testDeleteRejectsMissingDeletePermissionBeforeLoadingRow(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(42)->willReturn(1);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->permissionsService->method('canReadRowsByElementId')->with(1, 'table', 'user1')->willReturn(true);
		$this->permissionsService->method('canDeleteRowsByTableId')->with(1, 'user1')->willReturn(false);

		$this->expectException(\OCA\Tables\Errors\PermissionError::class);
		$this->service->delete(42, null, 'user1', 1);
	}
}
