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
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowServiceUpdateSetTest extends TestCase {
	public function testUpdatingARowOfATableThatNoLongerExistsIsNotFound(): void {
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$column = new Column();
		$column->setId(1);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturn([$column]);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willThrowException(new DoesNotExistException('missing'));
		$row = new Row2();
		$row->setId(7);
		$row->setTableId(3);
		$row2Mapper = $this->createMock(Row2Mapper::class);
		$row2Mapper->method('getTableIdForRow')->willReturn(3);
		$row2Mapper->method('find')->willReturn($row);
		$row2Mapper->expects($this->never())->method('update');

		$rowService = new RowService(
			$this->createMock(LoggerInterface::class),
			'user1',
			$permissionsService,
			$columnMapper,
			$this->createMock(ViewMapper::class),
			$tableMapper,
			$row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
		);

		$this->expectException(NotFoundError::class);
		$rowService->updateSet(7, null, [['columnId' => 1, 'value' => 'x']], 'user1', 3);
	}
}
