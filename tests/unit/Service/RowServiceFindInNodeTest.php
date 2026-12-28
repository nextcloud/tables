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
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowServiceFindInNodeTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private TableMapper&MockObject $tableMapper;
	private Row2Mapper&MockObject $row2Mapper;
	private RowService $rowService;

	protected function setUp(): void {
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->rowService = new RowService(
			$this->createMock(LoggerInterface::class),
			'user1',
			$this->permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$this->tableMapper,
			$this->row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
		);
	}

	private function view(int $viewId, int $tableId): View {
		$view = new View();
		$view->setId($viewId);
		$view->setTableId($tableId);
		return $view;
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<Column>
	 */
	private function columns(array $columnIds): array {
		return array_map(static function (int $columnId): Column {
			$column = new Column();
			$column->setId($columnId);
			$column->setTechnicalName('c' . $columnId);
			return $column;
		}, $columnIds);
	}

	private function row(int $rowId): Row2 {
		$row = new Row2();
		$row->setId($rowId);
		return $row;
	}

	public function testFindInNodeReturnsARowOfTheTable(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(7)->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->with(3, 'table', 'user1')->willReturn(true);
		$columns = $this->columns([1]);
		$this->columnMapper->method('findAllByTable')->with(3)->willReturn($columns);
		$this->row2Mapper->method('find')->with(7, $columns)->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, 3, null, 'user1');

		$this->assertSame(7, $row->getId());
	}

	public function testFindInNodeReturnsARowOfATableWithoutColumnsWithItsMetadata(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(7)->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->with(3, 'table', 'user1')->willReturn(true);
		$this->columnMapper->method('findAllByTable')->with(3)->willReturn([]);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->row2Mapper->expects($this->once())->method('findWithoutValues')->with(7)->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, 3, null, 'user1');

		$this->assertSame(7, $row->getId());
		$this->assertSame([], $row->getColumnsByAlias());
	}

	public function testFindInNodeDoesNotFindARowOfATableThatNoLongerExists(): void {
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException('missing'));
		$this->row2Mapper->expects($this->never())->method('find');

		$this->expectException(NotFoundError::class);
		$this->rowService->findInNode(7, 3, null, 'user1');
	}

	public function testFindInNodeDoesNotFindARowOfAnotherTable(): void {
		$this->row2Mapper->method('getTableIdForRow')->with(7)->willReturn(4);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->row2Mapper->expects($this->never())->method('find');

		$this->expectException(NotFoundError::class);
		$this->rowService->findInNode(7, 3, null, 'user1');
	}

	public function testFindInNodeDoesNotFindAnUnknownRow(): void {
		$this->row2Mapper->method('getTableIdForRow')->willThrowException(new DoesNotExistException('missing'));

		$this->expectException(NotFoundError::class);
		$this->rowService->findInNode(7, 3, null, 'user1');
	}

	public function testFindInNodeDoesNotFindARowWithoutReadPermission(): void {
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(false);
		$this->row2Mapper->expects($this->never())->method('find');

		$this->expectException(NotFoundError::class);
		$this->rowService->findInNode(7, 3, null, 'user1');
	}

	public function testFindInNodeReturnsARowOfTheView(): void {
		$view = $this->view(5, 3);
		$this->viewMapper->method('find')->with(5)->willReturn($view);
		$this->permissionsService->method('canReadRowsByElementId')->with(5, 'view', 'user1')->willReturn(true);
		$this->row2Mapper->method('isRowInViewPresent')->with(7, $view, 'user1')->willReturn(true);
		$this->columnMapper->method('findAll')->willReturn($this->columns([1]));
		$this->row2Mapper->method('find')->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, null, 5, 'user1');

		$this->assertSame(7, $row->getId());
	}

	public function testFindInNodeReturnsARowOfAViewWithoutColumnsWithItsMetadata(): void {
		$view = $this->view(5, 3);
		$this->viewMapper->method('find')->with(5)->willReturn($view);
		$this->permissionsService->method('canReadRowsByElementId')->with(5, 'view', 'user1')->willReturn(true);
		$this->row2Mapper->method('isRowInViewPresent')->with(7, $view, 'user1')->willReturn(true);
		$this->columnMapper->method('findAll')->willReturn([]);
		$this->row2Mapper->expects($this->never())->method('find');
		$this->row2Mapper->expects($this->once())->method('findWithoutValues')->with(7)->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, null, 5, 'user1');

		$this->assertSame(7, $row->getId());
		$this->assertSame([], $row->getColumnsByAlias());
	}

	public function testFindInNodeDoesNotFindARowOutsideTheView(): void {
		$this->viewMapper->method('find')->willReturn($this->view(5, 3));
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(false);
		$this->row2Mapper->expects($this->never())->method('find');

		$this->expectException(NotFoundError::class);
		$this->rowService->findInNode(7, null, 5, 'user1');
	}

	/**
	 * @return array<string, array{?string, list<string>}>
	 */
	public static function tableColumnOrders(): array {
		return [
			'the listed columns first, then the others as created' => ['[{"columnId":9,"order":1},{"columnId":2,"order":2}]', ['c9', 'c2', 'c1', 'c4']],
			'listed out of order' => ['[{"columnId":2,"order":5},{"columnId":4,"order":1},{"columnId":1,"order":3},{"columnId":9,"order":2}]', ['c4', 'c9', 'c1', 'c2']],
			'no column order: as created' => [null, ['c1', 'c2', 'c4', 'c9']],
		];
	}

	/**
	 * @param list<string> $expected
	 */
	#[DataProvider('tableColumnOrders')]
	public function testARowOfTheTableHasItsColumnsInTheOrderOfTheTable(?string $columnOrder, array $expected): void {
		$table = new Table();
		$table->setId(3);
		$table->setColumnOrder($columnOrder);
		$this->tableMapper->method('find')->with(3)->willReturn($table);
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->columnMapper->method('findAllByTable')->willReturn($this->columns([4, 2, 9, 1]));
		$this->row2Mapper->method('find')->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, 3, null, 'user1');

		$this->assertSame($expected, array_keys($row->getColumnsByAlias()));
	}

	public function testARowOfTheViewHasItsColumnsInTheOrderOfTheView(): void {
		$view = $this->view(5, 3);
		$view->setColumns('[{"columnId":4,"order":2},{"columnId":1,"order":3},{"columnId":9,"order":1}]');
		$this->viewMapper->method('find')->willReturn($view);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(true);
		$this->columnMapper->method('findAll')->willReturn($this->columns([1, 4, 9]));
		$this->row2Mapper->method('find')->willReturn($this->row(7));

		$row = $this->rowService->findInNode(7, null, 5, 'user1');

		$this->assertSame(['c9', 'c4', 'c1'], array_keys($row->getColumnsByAlias()));
	}
}
