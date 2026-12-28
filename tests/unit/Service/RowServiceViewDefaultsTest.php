<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RowServiceViewDefaultsTest extends TestCase {
	private const TABLE_ID = 7;
	private const VIEW_ID = 3;
	private const MEMBER_COLUMN_ID = 42;

	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private Row2Mapper&MockObject $row2Mapper;
	private array $insertedData = [];

	protected function setUp(): void {
		parent::setUp();
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAll')->willReturn([]);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->row2Mapper->method('insert')->willReturnCallback(function (Row2 $row): Row2 {
			$this->insertedData = $row->getData() ?? [];
			$row->setId(1);
			return $row;
		});
	}

	private function createService(string $userId): RowService {
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canCreateRows')->willReturn(true);

		return new RowService(
			$this->createMock(LoggerInterface::class),
			$userId,
			$permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$this->createMock(TableMapper::class),
			$this->row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			$this->createMock(RowQueryResolver::class),
			$this->createMock(RowObjectInputConverter::class),
		);
	}

	private function mockView(string $operator, string $value): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::TABLE_ID);
		$view->setColumns(json_encode([]));
		$view->setFilter(json_encode([[['columnId' => self::MEMBER_COLUMN_ID, 'operator' => $operator, 'value' => $value]]]));
		$this->viewMapper->method('find')->willReturn($view);
	}

	private function mockMemberColumn(int $tableId = self::TABLE_ID, string $type = Column::TYPE_USERGROUP, bool $selectUsers = true): void {
		$column = new Column();
		$column->setId(self::MEMBER_COLUMN_ID);
		$column->setTableId($tableId);
		$column->setType($type);
		$column->setUsergroupSelectUsers($selectUsers);
		$this->columnMapper->method('find')->willReturn($column);
	}

	/**
	 * @return list<mixed> values written to the member column
	 */
	private function memberValuesOfCreatedRow(string $userId): array {
		$this->createService($userId)->create(null, self::VIEW_ID, []);
		$values = [];
		foreach ($this->insertedData as $cell) {
			if ($cell['columnId'] === self::MEMBER_COLUMN_ID) {
				$values[] = $cell['value'];
			}
		}
		return $values;
	}

	public static function presetOperators(): array {
		return [
			'contains' => ['contains'],
			'is-equal' => ['is-equal'],
		];
	}

	#[DataProvider('presetOperators')]
	public function testMeFilterOnHiddenUsergroupColumnPresetsCreatingUser(string $operator): void {
		$this->mockView($operator, '@me');
		$this->mockMemberColumn();

		$this->assertSame(
			[[['id' => 'alice', 'type' => UsergroupType::USER]]],
			$this->memberValuesOfCreatedRow('alice'),
		);
	}

	public static function notPresetCases(): array {
		return [
			'contains, other filter value' => ['contains', '@my-name', self::TABLE_ID, Column::TYPE_USERGROUP, true],
			'contains, column of another table' => ['contains', '@me', 99, Column::TYPE_USERGROUP, true],
			'contains, not a usergroup column' => ['contains', '@me', self::TABLE_ID, Column::TYPE_TEXT, true],
			'contains, column does not allow users' => ['contains', '@me', self::TABLE_ID, Column::TYPE_USERGROUP, false],
			'is-equal, column of another table' => ['is-equal', '@me', 99, Column::TYPE_USERGROUP, true],
			'is-equal, column does not allow users' => ['is-equal', '@me', self::TABLE_ID, Column::TYPE_USERGROUP, false],
		];
	}

	#[DataProvider('notPresetCases')]
	public function testMeFilterIsNotPresetWhenUnsuitable(string $operator, string $value, int $tableId, string $type, bool $selectUsers): void {
		$this->mockView($operator, $value);
		$this->mockMemberColumn($tableId, $type, $selectUsers);

		$this->assertSame([], $this->memberValuesOfCreatedRow('alice'));
	}

	public function testIsNotEqualMeDoesNotPresetCreatingUser(): void {
		$this->mockView('is-not-equal', '@me');
		$this->mockMemberColumn();

		$this->assertNotContains(
			[['id' => 'alice', 'type' => UsergroupType::USER]],
			$this->memberValuesOfCreatedRow('alice'),
		);
	}

	#[DataProvider('presetOperators')]
	public function testMeFilterIsNotPresetWithoutUser(string $operator): void {
		$this->mockView($operator, '@me');
		$this->mockMemberColumn();

		$service = $this->createService('');
		$service->setPublicContext();
		$service->create(null, self::VIEW_ID, []);

		$this->assertSame([], $this->insertedData);
	}
}
