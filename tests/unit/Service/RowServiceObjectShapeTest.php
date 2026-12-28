<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowCellUsergroupMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnTypes\IColumnTypeBusiness;
use OCA\Tables\Service\ColumnTypes\RelationBusiness;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Tests\Unit\Db\Row2MapperTestDependencies;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Writes and reads rows of the shared Row2Mapper test table in the object shape, through
 * the real column types.
 */
class RowServiceObjectShapeTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private const COLUMNS = ['name', 'age', 'birthday', 'department', 'score', 'surname', 'status', 'skills', 'is_available', 'experience_years'];
	private const VIEW_ID = 1;
	/** columns this test adds to the shared table, as technical name => [type, subtype] */
	private const EXTRA_COLUMNS = [
		'owner' => [Column::TYPE_USERGROUP, ''],
		'website' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINK],
		'mentor' => [Column::TYPE_RELATION, ''],
	];

	/** @var array<string, int> */
	private static array $extraColumnIds = [];

	private RowService $rowService;
	private RowObjectSerializer $serializer;
	private ViewMapper&MockObject $viewMapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	/** @var array<string, Column> */
	private array $columnsByName = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		if (self::$extraColumnIds === []) {
			foreach (self::EXTRA_COLUMNS as $technicalName => [$type, $subtype]) {
				self::$extraColumnIds[$technicalName] = $this->createTestColumn(self::$testTableId, ['title' => ucfirst($technicalName), 'type' => $type, 'subtype' => $subtype])['id'];
			}
		}
		$this->setupRealColumnMapper(self::$testTableId);

		$columnIds = array_combine(self::COLUMNS, self::$testColumnIds) + self::$extraColumnIds;
		foreach ($columnIds as $technicalName => $columnId) {
			$column = $this->columnMapper->find($columnId);
			$column->setTechnicalName($technicalName);
			$column->setMandatory(false);
			// the shared table leaves the subtype of its text columns empty, which no text column type handles
			if ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === '') {
				$column->setSubtype(Column::SUBTYPE_TEXT_LINE);
			}
			$this->columnsByName[$technicalName] = $column;
		}
		$this->columnsByName['status']->setSelectionOptions(json_encode([['id' => 0, 'label' => 'Active'], ['id' => 1, 'label' => 'Inactive'], ['id' => 2, 'label' => 'Pending']]));
		$this->columnsByName['skills']->setSelectionOptions(json_encode([['id' => 0, 'label' => 'PHP'], ['id' => 1, 'label' => 'JavaScript'], ['id' => 2, 'label' => 'SQL']]));
		$this->columnsByName['website']->setTextAllowedPattern('url');
		$this->columnsByName['score']->setNumberDecimals(1);
		$this->columnsByName['mentor']->setCustomSettings(json_encode([
			Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE,
			Column::RELATION_TARGET_ID => self::$testTableId,
			Column::RELATION_LABEL_COLUMN => $this->columnsByName['name']->getId(),
		]));
		$columns = array_values($this->columnsByName);
		$this->columnMapper->method('findAllByTable')->willReturn($columns);
		$this->columnMapper->method('findAll')->willReturnCallback(
			fn (array $columnIds): array => array_values(array_filter($columns, static fn (Column $column): bool => in_array($column->getId(), $columnIds, true))),
		);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$permissionsService->method('canCreateRows')->willReturn(true);
		$permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByViewId')->willReturn(true);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn(new Table());

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('Europe/Amsterdam');
		$instanceTimezone = new InstanceTimezone($config);

		// the relation column type reads its targets with the permissions of the session user, which a unit test does not have
		$relationService = $this->createMock(RelationService::class);
		$relationService->method('getRelationData')->willReturnCallback(fn (): array => $this->relationTargets());
		$relationBusiness = new RelationBusiness($this->logger, $relationService);
		$columnsHelper = $this->getMockBuilder(ColumnsHelper::class)
			->setConstructorArgs([$this->userHelper, $this->circleHelper])
			->onlyMethods(['getColumnBusinessObject'])
			->getMock();
		$columnsHelper->method('getColumnBusinessObject')->willReturnCallback(
			fn (Column $column): IColumnTypeBusiness => $column->getType() === Column::TYPE_RELATION ? $relationBusiness : $this->columnsHelper->getColumnBusinessObject($column),
		);

		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->serializer = new RowObjectSerializer($this->rowSleeveMapper, $this->createMock(RowCellUsergroupMapper::class), $this->logger);
		$this->rowService = new RowService(
			$this->logger,
			'test_user',
			$permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$tableMapper,
			$this->mapper,
			$this->eventDispatcher,
			$columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			new RowObjectInputConverter($instanceTimezone, $this->serializer),
		);
	}

	/**
	 * The rows of the table, as the relation column offers them.
	 *
	 * @return array<int, array{id: int, label: string}>
	 */
	private function relationTargets(): array {
		$targets = [];
		foreach ($this->mapper->findAll([$this->columnsByName['name']->getId()], self::$testTableId, userId: 'test_user') as $row) {
			$targets[$row->getId()] = ['id' => $row->getId(), 'label' => (string)($row->getData()[0]['value'] ?? '')];
		}
		return $targets;
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, string>
	 */
	private function errorsOfCreating(array $values, ?int $viewId = null): array {
		try {
			$this->rowService->create($viewId === null ? self::$testTableId : null, $viewId, new RowObjectInput($values));
		} catch (RowValidationError $e) {
			return $e->errors;
		}
		$this->fail('The row was created although it has invalid values.');
	}

	public function testEveryInvalidPropertyIsReported(): void {
		$errors = $this->errorsOfCreating([
			'name' => 'Zed',
			'age' => 'many',
			'birthday' => 'yesterday',
			'status' => 99,
			'nickname' => 'Z',
		]);

		ksort($errors);
		$this->assertSame(['age', 'birthday', 'nickname', 'status'], array_keys($errors));
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function multiSelectionThatIsNotAList(): array {
		return [
			'ids as a string' => ['0,2'],
			'one id' => [1],
			'labels' => ['a,zzz'],
		];
	}

	#[DataProvider('multiSelectionThatIsNotAList')]
	public function testMultiSelectionThatIsNotAListIsReported(mixed $skills): void {
		$this->assertArrayHasKey('skills', $this->errorsOfCreating(['name' => 'Zed', 'skills' => $skills]));
	}

	public function testMultiSelectionWithoutOptionZeroStoresTheGivenIds(): void {
		$this->columnsByName['skills']->setSelectionOptions(json_encode([['id' => 1, 'label' => 'JavaScript'], ['id' => 2, 'label' => 'SQL'], ['id' => 3, 'label' => 'Go']]));

		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Zed', 'skills' => [1, 2]]));

		$this->assertSame([1, 2], $this->readObject($created->getId())['skills']);
	}

	public function testErrorsAreInTheSameOrderWhetherARelationRowIdExistsOrNot(): void {
		$otherTableId = $this->createTestTable()['id'];
		$foreignRowId = $this->createTestRow($otherTableId)['id'];

		$foreign = $this->errorsOfCreating(['status' => 99, 'mentor' => $foreignRowId]);
		$unknown = $this->errorsOfCreating(['status' => 99, 'mentor' => $foreignRowId + 1000000]);

		$this->assertSame(array_keys($unknown), array_keys($foreign));
		$this->assertSame($unknown['mentor'], $foreign['mentor']);
	}

	public function testARelationByTheUuidOfItsTargetIsRefusedAsAnUnknownLabel(): void {
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Uma']));
		$this->assertNotNull($target->getUuid());

		$byUuid = $this->errorsOfCreating(['name' => 'Vic', 'mentor' => $target->getUuid()]);
		$byUnknownLabel = $this->errorsOfCreating(['name' => 'Vic', 'mentor' => 'nobody has this label']);

		$this->assertSame(['mentor'], array_keys($byUuid));
		$this->assertSame($byUnknownLabel['mentor'], $byUuid['mentor']);
	}

	public function testARelationByLabelIsStoredAsTheRowIdOfTheFirstRowWithThatLabel(): void {
		// the database outlives a test run, so the label differs per run
		$label = 'Twin ' . bin2hex(random_bytes(4));
		$this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => $label]));
		$this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => $label]));
		$first = array_key_first(array_filter($this->relationTargets(), static fn (array $target): bool => $target['label'] === $label));

		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Wim', 'mentor' => $label]));

		$this->assertEquals($first, $this->storedValue($created->getId(), 'mentor'));
		$this->assertSame($first, $this->readObject($created->getId())['mentor']);
	}

	public function testAnEmptyRelationClearsItAlsoWhenATargetHasNoLabel(): void {
		$this->storeRow(['age' => 1]);
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Vera']));
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Vic', 'mentor' => $target->getId()]));

		$this->rowService->updateSet($created->getId(), null, new RowObjectInput(['mentor' => '']), 'test_user', self::$testTableId);

		$this->assertNull($this->readObject($created->getId())['mentor']);
	}

	public function testListForATextColumnIsReported(): void {
		$this->assertSame(['name'], array_keys($this->errorsOfCreating(['name' => ['a']])));
	}

	public function testLimitViolationIsReportedWithTheOtherInvalidValues(): void {
		$this->columnsByName['age']->setNumberMax(150.0);

		$errors = $this->errorsOfCreating(['name' => 'Zed', 'age' => 500, 'birthday' => 'yesterday']);

		ksort($errors);
		$this->assertSame(['age', 'birthday'], array_keys($errors));
	}

	public function testCellsInputReportsOnlyTheFirstMissingMandatoryColumn(): void {
		$this->columnsByName['department']->setMandatory(true);
		$this->columnsByName['surname']->setMandatory(true);

		try {
			$this->rowService->create(self::$testTableId, null, (new RowDataInput())->add($this->columnsByName['name']->getId(), 'Zed'));
			$this->fail('The row was created without its mandatory values.');
		} catch (BadRequestError $e) {
			$this->assertNotInstanceOf(RowValidationError::class, $e);
			$this->assertSame('Mandatory column "Department" cannot be empty.', $e->getMessage());
		}
	}

	public function testMissingMandatoryValueIsReportedOnItsProperty(): void {
		$this->columnsByName['surname']->setMandatory(true);

		$this->assertArrayHasKey('surname', $this->errorsOfCreating(['name' => 'Zed', 'age' => 'many']));
	}

	public function testZeroAsADecimalStringIsStored(): void {
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Zero', 'age' => '0.0']));

		$this->assertEquals(0, $this->readObject($created->getId())['age']);
	}

	public function testCellsInputStaysLenient(): void {
		$row = $this->rowService->create(self::$testTableId, null, (new RowDataInput())
			->add($this->columnsByName['name']->getId(), 'Zed')
			->add($this->columnsByName['age']->getId(), 'many'));

		$this->assertNotNull($row->getId());
	}

	public function testWhatIsReadCanBeWrittenBackUnchanged(): void {
		$this->columnsByName['experience_years']->setTechnicalName('');
		$experienceKey = 'column_' . $this->columnsByName['experience_years']->getId();
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Xavier']));
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput([
			'name' => 'Yara',
			'age' => 41,
			'birthday' => '2026-10-16T12:30:00Z',
			'score' => 7.5,
			'status' => 1,
			'skills' => [0, 2],
			'is_available' => true,
			'owner' => [['id' => 'admin', 'type' => 0]],
			'website' => ['title' => 'Nextcloud', 'url' => 'https://nextcloud.com', 'providerId' => 'url'],
			'mentor' => $target->getId(),
			$experienceKey => 12,
		]));

		$read = $this->readObject($created->getId());
		$this->assertSame('2026-10-16T14:30:00+02:00', $read['birthday']);
		$this->assertTrue($read['is_available']);
		$this->assertSame([0, 2], $read['skills']);
		$this->assertSame(1, $read['status']);
		$this->assertSame('admin', $read['owner'][0]['id']);
		$this->assertArrayHasKey('displayName', $read['owner'][0]);
		$this->assertSame(['title' => 'Nextcloud', 'url' => 'https://nextcloud.com', 'providerId' => 'url'], $read['website']);
		$this->assertSame($this->readObject($target->getId())['@self']['id'], $read['mentor']);
		$this->assertEquals(12, $read[$experienceKey]);

		$updated = $this->rowService->updateSet($created->getId(), null, new RowObjectInput($read), 'test_user', self::$testTableId);
		$this->assertSame([], $updated->getChangedCells());
		$this->assertSameObject($read, $this->readObject($created->getId()));

		$this->useView(['owner']);
		$this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput($read), 'test_user', null);
		$this->assertSameObject($read, $this->readObject($created->getId()));
	}

	public function testAnUncheckedCheckboxAndTheFirstOptionAreWrittenBackUnchanged(): void {
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput([
			'name' => 'Zoe',
			'status' => 0,
			'is_available' => false,
		]));

		$read = $this->readObject($created->getId());
		$this->assertFalse($read['is_available']);
		$this->assertSame(0, $read['status']);

		$this->useView(['status', 'is_available']);
		$updated = $this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput($read), 'test_user', null);
		$this->assertSame([], $updated->getChangedCells());
		$this->assertSameObject($read, $this->readObject($created->getId()));
	}

	public function testWriteBackAfterTheRelationTargetWasDeletedClearsTheRelation(): void {
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Gone']));
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Ida', 'mentor' => $target->getId()]));
		$this->mapper->delete($target);

		$read = $this->readObject($created->getId());
		$this->assertNull($read['mentor']);
		$this->assertEquals($target->getId(), $this->storedValue($created->getId(), 'mentor'));

		$this->rowService->updateSet($created->getId(), null, new RowObjectInput($read), 'test_user', self::$testTableId);

		$this->assertNull($this->readObject($created->getId())['mentor']);
		$this->assertNull($this->storedValue($created->getId(), 'mentor'));
	}

	public function testWriteBackOfADeletedReadOnlyRelationTargetSucceeds(): void {
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Gone']));
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Ida', 'mentor' => $target->getId()]));
		$this->mapper->delete($target);
		$this->useView(['mentor']);

		$read = $this->readObject($created->getId());
		$this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput($read), 'test_user', null);

		$this->assertNull($this->readObject($created->getId())['mentor']);
		$this->assertEquals($target->getId(), $this->storedValue($created->getId(), 'mentor'));
	}

	/**
	 * @return array<string, array{bool, bool}>
	 */
	public static function mandatoryRelation(): array {
		return [
			'mandatory in the table' => [true, false],
			'mandatory in the view' => [false, true],
		];
	}

	#[DataProvider('mandatoryRelation')]
	public function testWriteBackOfADeletedMandatoryRelationTargetKeepsTheRelation(bool $mandatoryInTable, bool $mandatoryInView): void {
		$target = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Gone']));
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Ida', 'mentor' => $target->getId()]));
		$this->mapper->delete($target);
		$this->columnsByName['mentor']->setMandatory($mandatoryInTable);
		$this->useView([], $mandatoryInView ? ['mentor'] : []);

		$read = $this->readObject($created->getId());
		$read['name'] = 'Ida B';
		$this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput($read), 'test_user', null);

		$this->assertSame('Ida B', $this->readObject($created->getId())['name']);
		$this->assertEquals($target->getId(), $this->storedValue($created->getId(), 'mentor'));
	}

	public function testWriteBackOfALinkStoredAsAPlainUrlLeavesItAsItIs(): void {
		$rowId = $this->storeRow(['name' => 'Lea', 'website' => 'https://nextcloud.com/legacy']);
		$read = $this->readObject($rowId);
		$this->assertSame('https://nextcloud.com/legacy', $read['website']);

		$updated = $this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);

		$this->assertSame([], $updated->getChangedCells());
		$this->assertSame('https://nextcloud.com/legacy', $this->storedValue($rowId, 'website'));
	}

	public function testWriteBackOfARelationOutsideItsTargetLeavesItAsItIs(): void {
		$otherTableId = $this->createTestTable()['id'];
		$foreignRowId = $this->createTestRow($otherTableId)['id'];
		$rowId = $this->storeRow(['name' => 'Otto', 'mentor' => $foreignRowId]);
		$read = $this->readObject($rowId);
		$this->assertSame($foreignRowId, $read['mentor']);
		$this->assertArrayHasKey('mentor', $this->errorsOfCreating(['name' => 'Otto', 'mentor' => $foreignRowId]));

		$updated = $this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);

		$this->assertSame([], $updated->getChangedCells());
		$this->assertEquals($foreignRowId, $this->storedValue($rowId, 'mentor'));
	}

	/**
	 * @return array<string, array{list<string>, ?string, bool}>
	 */
	public static function missingCheckboxes(): array {
		return [
			'checkbox read-only' => [['is_available'], null, false],
			'checkbox writable' => [[], null, false],
			'checkbox read-only, checked by default' => [['is_available'], 'true', true],
			'checkbox writable, checked by default' => [[], 'true', true],
		];
	}

	/**
	 * @param list<string> $readOnlyNames
	 */
	#[DataProvider('missingCheckboxes')]
	public function testMissingCheckboxIsWrittenBackThroughAViewAsItsDefault(array $readOnlyNames, ?string $default, bool $expected): void {
		$this->columnsByName['is_available']->setSelectionDefault($default);
		$this->useView($readOnlyNames);
		$rowId = $this->storeRow(['name' => 'Una']);
		$read = $this->readObject($rowId);
		$this->assertSame($expected, $read['is_available']);

		$updated = $this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput($read), 'test_user', null);

		$this->assertSame([], $updated->getChangedCells());
		$this->assertNull($this->storedCell($rowId, 'is_available'));
		$this->assertSame($expected, $this->readObject($rowId)['is_available']);
	}

	/**
	 * @param list<string> $readOnlyNames
	 */
	#[DataProvider('missingCheckboxes')]
	public function testMissingCheckboxWrittenAsTheOppositeOfItsDefaultIsAChange(array $readOnlyNames, ?string $default, bool $expected): void {
		$this->columnsByName['is_available']->setSelectionDefault($default);
		$this->useView($readOnlyNames);
		$rowId = $this->storeRow(['name' => 'Una']);
		$read = $this->readObject($rowId);
		$read['is_available'] = !$expected;

		if ($readOnlyNames !== []) {
			try {
				$this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput($read), 'test_user', null);
				$this->fail('A changed read-only checkbox was accepted.');
			} catch (RowValidationError $e) {
				$this->assertSame(['is_available' => 'This column is read-only in this view.'], $e->errors);
			}
			$this->assertNull($this->storedCell($rowId, 'is_available'));
			$this->assertSame($expected, $this->readObject($rowId)['is_available']);
			return;
		}

		$this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput($read), 'test_user', null);

		$this->assertSame($expected ? 'false' : 'true', $this->storedValue($rowId, 'is_available'));
		$this->assertSame(!$expected, $this->readObject($rowId)['is_available']);
	}

	public function testTheCreatedAndUpdatedRowsCarryTheirMetadata(): void {
		$created = $this->serializer->serialize($this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Una'])));

		$this->assertSame('test_user', $created['@self']['createdBy']);
		$this->assertNotNull($created['@self']['createdAt']);
		$this->assertSame($this->readObject($created['@self']['id'])['@self'], $created['@self']);

		$updated = $this->serializer->serialize($this->rowService->updateSet($created['@self']['id'], null, new RowObjectInput(['name' => 'Ursula']), 'other_user', self::$testTableId));

		$this->assertSame('other_user', $updated['@self']['updatedBy']);
		$this->assertSame($this->readObject($created['@self']['id'])['@self'], $updated['@self']);
	}

	public function testNullForAUniqueTextColumnClearsItWithoutAUniquenessCheck(): void {
		$this->columnsByName['surname']->setTextUnique(true);
		$first = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Una', 'surname' => 'Unique-1']));
		$second = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Vic', 'surname' => 'Unique-2']));
		$third = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Wes', 'surname' => null]));

		$this->rowService->updateSet($first->getId(), null, new RowObjectInput(['surname' => null]), 'test_user', self::$testTableId);
		$this->rowService->updateSet($second->getId(), null, new RowObjectInput(['surname' => null]), 'test_user', self::$testTableId);

		$this->assertNull($this->readObject($first->getId())['surname']);
		$this->assertNull($this->readObject($second->getId())['surname']);
		$this->assertNull($this->readObject($third->getId())['surname']);
	}

	public function testATakenValueOfAUniqueTextColumnIsStillReported(): void {
		$this->columnsByName['surname']->setTextUnique(true);
		$this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Una', 'surname' => 'Taken']));

		$this->assertArrayHasKey('surname', $this->errorsOfCreating(['name' => 'Vic', 'surname' => 'Taken']));
	}

	/**
	 * @return array<string, array{?string, mixed, ?string}>
	 */
	public static function checkboxesOnCreate(): array {
		return [
			'checked, checked by default' => ['true', true, 'true'],
			'unchecked, unchecked by default' => ['false', false, 'false'],
			'unchecked, without a default' => [null, false, 'false'],
			'checked, unchecked by default' => ['false', true, 'true'],
			'null, checked by default, an empty cell' => ['true', null, ''],
		];
	}

	#[DataProvider('checkboxesOnCreate')]
	public function testACheckboxGivenOnCreateIsStoredAlsoWhenItIsTheDefault(?string $default, ?bool $given, ?string $stored): void {
		$this->columnsByName['is_available']->setSelectionDefault($default);

		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Una', 'is_available' => $given]));

		$this->assertSame($stored, $this->storedCell($created->getId(), 'is_available')['value'] ?? null);
		$this->columnsByName['is_available']->setSelectionDefault($default === 'true' ? 'false' : 'true');
		$this->assertSame($given ?? $default !== 'true', $this->readObject($created->getId())['is_available']);
	}

	public function testACheckboxGivenAsItsDefaultOnCreateIsLeftOutWhenItIsReadOnlyInTheView(): void {
		$this->columnsByName['is_available']->setSelectionDefault('true');
		$this->useView(['is_available']);

		$created = $this->rowService->create(null, self::VIEW_ID, new RowObjectInput(['name' => 'Una', 'is_available' => true]));

		$this->assertNull($this->storedCell($created->getId(), 'is_available'));
	}

	/**
	 * @return array<string, array{string, ?array, bool, array}>
	 */
	public static function emptyLists(): array {
		$cases = [];
		foreach (['skills' => [1], 'owner' => [['id' => 'admin', 'type' => 0]]] as $name => $filled) {
			foreach (['an empty list' => [], 'null' => null] as $emptyName => $empty) {
				foreach (['object' => true, 'cells' => false] as $shape => $isObject) {
					$cases["$name, $emptyName, $shape"] = [$name, $empty, $isObject, $filled];
				}
			}
		}
		return $cases;
	}

	#[DataProvider('emptyLists')]
	public function testAListColumnWrittenEmptyIsReadAsAnEmptyList(string $name, ?array $empty, bool $isObject, array $filled): void {
		$input = fn (mixed $value): RowObjectInput|RowDataInput => $isObject
			? new RowObjectInput(['name' => 'Una', $name => $value])
			: (new RowDataInput())->add($this->columnsByName['name']->getId(), 'Una')->add($this->columnsByName[$name]->getId(), $value);

		$created = $this->rowService->create(self::$testTableId, null, $input($empty));
		$this->assertSame([], $this->readObject($created->getId())[$name]);

		$filledRow = $this->rowService->create(self::$testTableId, null, $input($filled));
		$this->assertNotSame([], $this->readObject($filledRow->getId())[$name]);
		$update = $isObject ? new RowObjectInput([$name => $empty]) : [['columnId' => $this->columnsByName[$name]->getId(), 'value' => $empty]];
		$this->rowService->updateSet($filledRow->getId(), null, $update, 'test_user', self::$testTableId);
		$this->assertSame([], $this->readObject($filledRow->getId())[$name]);
	}

	public function testAListColumnWithoutACellIsReadAsAnEmptyList(): void {
		$rowId = $this->storeRow(['name' => 'Una']);

		$read = $this->readObject($rowId);

		$this->assertSame([], $read['skills']);
		$this->assertSame([], $read['owner']);
	}

	/**
	 * @param array<string, mixed> $expected
	 * @param array<string, mixed> $actual
	 */
	private function assertSameObject(array $expected, array $actual): void {
		unset($expected['@self'], $actual['@self']);
		$this->assertSame($expected, $actual);
	}

	/**
	 * @return array{columnId: int, value: mixed}|null the stored cell, null when the row has none for the column
	 */
	private function storedCell(int $rowId, string $technicalName): ?array {
		$columnId = $this->columnsByName[$technicalName]->getId();
		foreach ($this->rowService->findInNode($rowId, self::$testTableId, null, 'test_user')->getData() as $cell) {
			if ($cell['columnId'] === $columnId) {
				return $cell;
			}
		}
		return null;
	}

	private function storedValue(int $rowId, string $technicalName): mixed {
		return $this->storedCell($rowId, $technicalName)['value'] ?? null;
	}

	/**
	 * A view with every column of the table, of which the given ones are read-only or mandatory.
	 *
	 * @param list<string> $readOnlyNames
	 * @param list<string> $mandatoryNames
	 */
	private function useView(array $readOnlyNames, array $mandatoryNames = []): void {
		$settings = [];
		foreach (array_values($this->columnsByName) as $index => $column) {
			$name = RowObjectInputConverter::nameOf($column);
			$settings[] = ['columnId' => $column->getId(), 'order' => $index + 1, 'readonly' => in_array($name, $readOnlyNames, true), 'mandatory' => in_array($name, $mandatoryNames, true)];
		}
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode($settings));
		$this->viewMapper->method('find')->willReturn($view);
	}

	/**
	 * A view with name and the read-only age, without the other columns of the table.
	 */
	private function useViewWithReadOnlyAge(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([
			['columnId' => $this->columnsByName['name']->getId(), 'order' => 1],
			['columnId' => $this->columnsByName['age']->getId(), 'order' => 2, 'readonly' => true],
		]));
		$this->viewMapper->method('find')->willReturn($view);
	}

	public function testUnchangedReadOnlyValueOfAViewIsWrittenBack(): void {
		$this->useViewWithReadOnlyAge();
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Vera', 'age' => 30]));

		$this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput(['name' => 'Vera B', 'age' => 30]), 'test_user', null);

		$read = $this->readObject($created->getId());
		$this->assertSame('Vera B', $read['name']);
		$this->assertEquals(30, $read['age']);
	}

	public function testChangedReadOnlyValueOfAViewIsReported(): void {
		$this->useViewWithReadOnlyAge();
		$created = $this->rowService->create(self::$testTableId, null, new RowObjectInput(['name' => 'Vera', 'age' => 30]));

		try {
			$this->rowService->updateSet($created->getId(), self::VIEW_ID, new RowObjectInput(['name' => 'Vera B', 'age' => 31]), 'test_user', null);
			$this->fail('A changed read-only value was accepted.');
		} catch (RowValidationError $e) {
			$this->assertSame(['age' => 'This column is read-only in this view.'], $e->errors);
		}
		$this->assertSame(['age' => 'This column is read-only in this view.'], $this->errorsOfCreating(['name' => 'Wim', 'age' => 31], self::VIEW_ID));
		$this->assertSame('Vera', $this->readObject($created->getId())['name']);
	}

	public function testColumnOutsideTheViewIsReported(): void {
		$this->useViewWithReadOnlyAge();

		$this->assertSame(
			['department' => 'There is no column with this technical name.'],
			$this->errorsOfCreating(['name' => 'Wim', 'department' => 'IT'], self::VIEW_ID),
		);
	}

	/**
	 * Stores a row with the given cells as they are, without the checks of the column types.
	 *
	 * @param array<string, mixed> $valuesByName
	 */
	private function storeRow(array $valuesByName): int {
		$row = new Row2();
		$row->setTableId(self::$testTableId);
		$data = [];
		foreach ($valuesByName as $technicalName => $value) {
			$data[] = ['columnId' => $this->columnsByName[$technicalName]->getId(), 'value' => $value];
		}
		$row->setData($data);
		return $this->mapper->insert($row, 'test_user')->getId();
	}

	public function testALinkStoredByTheUiIsWrittenBackWithoutBeingRewritten(): void {
		$uiLink = '{"title":"Nextcloud","subline":"URL","providerId":"url","value":"https://nextcloud.com/a/b"}';
		$rowId = $this->storeRow(['name' => 'Lars', 'website' => $uiLink]);
		$read = $this->readObject($rowId);
		$this->assertSame(['title' => 'Nextcloud', 'url' => 'https://nextcloud.com/a/b', 'providerId' => 'url'], $read['website']);

		$updated = $this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);
		$this->assertSame([], $updated->getChangedCells());
		$this->assertSame($uiLink, $this->storedValue($rowId, 'website'));

		$this->useView(['website']);
		$this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput($read), 'test_user', null);
		$this->assertSame($uiLink, $this->storedValue($rowId, 'website'));
	}

	/**
	 * @return array<string, array{string, mixed, mixed}>
	 */
	public static function staleValue(): array {
		return [
			'a user that no longer exists' => ['owner', [['id' => 'no_such_user', 'type' => 0]], [['id' => 'no_such_user', 'type' => 0, 'displayName' => 'no_such_user']]],
			'a number above the lowered maximum' => ['age', 500, 500],
			'a datetime with seconds' => ['birthday', '2026-10-16 14:30:15', '2026-10-16T14:30:15+02:00'],
			'a datetime in the daylight saving gap' => ['birthday', '2026-03-29 02:30', '2026-03-29T03:30:00+02:00'],
			'a datetime in an unknown format' => ['birthday', 'soon', 'soon'],
			'a selection option that no longer exists' => ['status', 5, 5],
		];
	}

	#[DataProvider('staleValue')]
	public function testAStaleValueOfAReadOnlyColumnIsWrittenBackUnchanged(string $technicalName, mixed $stored, mixed $read): void {
		$rowId = $this->storeRow(['name' => 'Stan', $technicalName => $stored]);
		$this->columnsByName['age']->setNumberMax(150.0);
		$storedBefore = $this->storedValue($rowId, $technicalName);
		$object = $this->readObject($rowId);
		$this->assertEquals($read, $object[$technicalName]);
		$this->useView([$technicalName]);

		$object['name'] = 'Stan B';
		$this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput($object), 'test_user', null);

		$this->assertSame('Stan B', $this->readObject($rowId)['name']);
		$this->assertSame($storedBefore, $this->storedValue($rowId, $technicalName));
	}

	#[DataProvider('staleValue')]
	public function testAStaleValueOfAWritableColumnIsWrittenBackUnchanged(string $technicalName, mixed $stored): void {
		$rowId = $this->storeRow(['name' => 'Stan', $technicalName => $stored]);
		$this->columnsByName['age']->setNumberMax(150.0);
		$storedBefore = $this->storedValue($rowId, $technicalName);
		$object = $this->readObject($rowId);

		$object['name'] = 'Stan B';
		$updated = $this->rowService->updateSet($rowId, null, new RowObjectInput($object), 'test_user', self::$testTableId);

		$this->assertSame([$this->columnsByName['name']->getId()], array_column($updated->getChangedCells(), 'columnId'));
		$this->assertSame($storedBefore, $this->storedValue($rowId, $technicalName));
	}

	public function testAValueTheConverterRefusesIsReportedAlsoWhenItReadsLikeTheStoredOne(): void {
		$rowId = $this->storeRow(['name' => 'Rolf', 'birthday' => '2026-03-02 14:30', 'skills' => [0, 2]]);

		try {
			$this->rowService->updateSet($rowId, null, new RowObjectInput(['birthday' => '2026-02-30T14:30', 'skills' => ['0', '2']]), 'test_user', self::$testTableId);
			$this->fail('A value the converter refuses was taken for the stored one.');
		} catch (RowValidationError $e) {
			$this->assertSame(['birthday', 'skills'], array_keys($e->errors));
		}
	}

	public function testAChangedValueOfAColumnWithAStaleValueIsValidated(): void {
		$rowId = $this->storeRow(['name' => 'Stan', 'age' => 500]);
		$this->columnsByName['age']->setNumberMax(150.0);

		try {
			$this->rowService->updateSet($rowId, null, new RowObjectInput(['age' => 501]), 'test_user', self::$testTableId);
			$this->fail('A changed value above the maximum was accepted.');
		} catch (RowValidationError $e) {
			$this->assertSame(['age'], array_keys($e->errors));
		}
		$this->useView(['age']);
		try {
			$this->rowService->updateSet($rowId, self::VIEW_ID, new RowObjectInput(['age' => 100]), 'test_user', null);
			$this->fail('A changed read-only value was accepted.');
		} catch (RowValidationError $e) {
			$this->assertSame(['age' => 'This column is read-only in this view.'], $e->errors);
		}
		$this->assertEquals(500, $this->storedValue($rowId, 'age'));
	}

	public function testAWriteBackWithTheUpdatedAtAsReadIsWritten(): void {
		$rowId = $this->storeRow(['name' => 'Olga', 'age' => 30]);
		$read = $this->readObject($rowId);
		$read['age'] = 31;

		$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);

		$this->assertSame(31, $this->readObject($rowId)['age']);
	}

	public function testAWriteBackAfterAnotherChangeIsAConflict(): void {
		$rowId = $this->storeRow(['name' => 'Olga', 'age' => 30]);
		$read = $this->readObject($rowId);
		$read['@self']['updatedAt'] = '2000-01-01T00:00:00Z';
		$read['age'] = 31;

		try {
			$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);
			$this->fail('A write based on an outdated read was accepted.');
		} catch (ConflictError) {
		}
		$this->assertSame('Olga', $this->readObject($rowId)['name']);
		$this->assertSame(30, $this->readObject($rowId)['age']);
	}

	public function testTheUpdatedAtIsComparedAsAMoment(): void {
		$rowId = $this->storeRow(['name' => 'Olga']);
		$read = $this->readObject($rowId);
		$updatedAt = new \DateTimeImmutable($read['@self']['updatedAt']);
		$read['@self']['updatedAt'] = $updatedAt->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format(\DateTimeInterface::ATOM);
		$read['name'] = 'Olga B';

		$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);

		$this->assertSame('Olga B', $this->readObject($rowId)['name']);
	}

	public function testAWriteWithoutUpdatedAtIsNotChecked(): void {
		$rowId = $this->storeRow(['name' => 'Olga']);
		$read = $this->readObject($rowId);
		unset($read['@self']['updatedAt']);
		$read['name'] = 'Olga B';
		$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);
		$this->rowService->updateSet($rowId, null, new RowObjectInput(['name' => 'Olga C']), 'test_user', self::$testTableId);

		$this->assertSame('Olga C', $this->readObject($rowId)['name']);
	}

	public function testAnUpdatedAtThatIsNotADatetimeIsReported(): void {
		$rowId = $this->storeRow(['name' => 'Olga']);

		try {
			$this->rowService->updateSet($rowId, null, new RowObjectInput(['@self' => ['updatedAt' => 'yesterday-ish'], 'name' => 'Olga B']), 'test_user', self::$testTableId);
			$this->fail('An updatedAt that is not a datetime was accepted.');
		} catch (RowValidationError $e) {
			$this->assertSame(['@self'], array_keys($e->errors));
		}
	}

	public function testAnUnchangedWriteBackSendsNoUpdateEvent(): void {
		$rowId = $this->storeRow(['name' => 'Emil', 'age' => 30]);
		$read = $this->readObject($rowId);

		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');
		$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);
	}

	public function testAChangedWriteBackSendsAnUpdateEvent(): void {
		$rowId = $this->storeRow(['name' => 'Emil', 'age' => 30]);
		$read = $this->readObject($rowId);
		$read['age'] = 31;

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with($this->isInstanceOf(RowUpdatedEvent::class));
		$this->rowService->updateSet($rowId, null, new RowObjectInput($read), 'test_user', self::$testTableId);
	}

	public function testANumberWithMoreDecimalsThanItsColumnIsReported(): void {
		$rowId = $this->storeRow(['name' => 'Nina', 'age' => 30]);

		try {
			$this->rowService->updateSet($rowId, null, new RowObjectInput(['age' => 30.5, 'score' => 7.25]), 'test_user', self::$testTableId);
			$this->fail('A number with more decimals than its column was accepted.');
		} catch (RowValidationError $e) {
			$this->assertSame(['age', 'score'], array_keys($e->errors));
		}
		$this->assertSame(30, $this->readObject($rowId)['age']);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readObject(int $rowId): array {
		return $this->serializer->serialize($this->rowService->findInNode($rowId, self::$testTableId, null, 'test_user'));
	}
}
