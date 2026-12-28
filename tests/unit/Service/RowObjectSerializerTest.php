<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowCellUsergroupMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowObjectSerializer;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowObjectSerializerTest extends TestCase {
	private const ROW_UUID = '0199f1a0-7c3e-7d2a-9b1e-4f5a6b7c8d9e';

	private RowSleeveMapper&MockObject $rowSleeveMapper;
	private LoggerInterface&MockObject $logger;
	private RowCellUsergroupMapper&MockObject $usergroupMapper;
	private InstanceTimezone $instanceTimezone;
	private RowObjectSerializer $serializer;
	/** @var array<int, Column> */
	private array $columns = [];

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('default_timezone', 'UTC')->willReturn('Europe/Amsterdam');
		$this->instanceTimezone = new InstanceTimezone($config);

		$this->columns = [
			1 => $this->column(1, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'name'),
			2 => $this->column(2, Column::TYPE_DATETIME, '', 'meeting'),
			3 => $this->column(3, Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE, 'birthday'),
			4 => $this->column(4, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINK, 'website'),
			5 => $this->column(5, Column::TYPE_RELATION, '', 'project'),
			6 => $this->column(6, Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK, 'is_active'),
			7 => $this->column(7, Column::TYPE_NUMBER, '', 'age'),
			8 => $this->column(8, Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_TIME, 'starts_at'),
			9 => $this->column(9, Column::TYPE_SELECTION, '', 'status'),
			10 => $this->column(10, Column::TYPE_SELECTION, 'multi', 'labels'),
			11 => $this->column(11, Column::TYPE_USERGROUP, '', 'owners'),
		];
		$this->rowSleeveMapper = $this->createMock(RowSleeveMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->usergroupMapper = $this->createMock(RowCellUsergroupMapper::class);
		$this->usergroupMapper->method('formatRowData')->willReturnCallback(
			static fn (Column $column, array $row): array => ['id' => $row['value'], 'type' => $row['value_type'], 'displayName' => ucfirst($row['value'])],
		);
		$this->serializer = new RowObjectSerializer($this->rowSleeveMapper, $this->usergroupMapper, $this->logger);
	}

	private function column(int $id, string $type, string $subtype, string $technicalName): Column {
		$column = new Column();
		$column->setId($id);
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setTechnicalName($technicalName);
		return $column;
	}

	/**
	 * A row read with the given columns (all columns by default), holding cells for the given values.
	 *
	 * @param array<int, mixed> $valuesByColumnId
	 * @param int[]|null $columnIds
	 */
	private function row(array $valuesByColumnId, ?array $columnIds = null): Row2 {
		$row = new Row2();
		$row->setId(12);
		$row->setUuid(self::ROW_UUID);
		$row->setTableId(3);
		$row->setCreatedBy('alice');
		$row->setCreatedAt('2026-10-16 12:30:00');
		$row->setLastEditBy('bob');
		$row->setLastEditAt('2026-01-16 08:00:00');
		$columnsByAlias = [];
		foreach ($columnIds ?? array_keys($this->columns) as $columnId) {
			$columnsByAlias[$this->columns[$columnId]->getTechnicalName()] = $this->columns[$columnId];
		}
		$row->setColumnsByAlias($columnsByAlias);
		$dataByAlias = [];
		foreach ($valuesByColumnId as $columnId => $value) {
			$dataByAlias[$this->columns[$columnId]->getTechnicalName()] = ['columnId' => $columnId, 'value' => $value];
		}
		$row->setDataByAlias($dataByAlias);
		return $row;
	}

	public function testSelfCarriesTheMetadataInUtcWithTheRowIdAsIdAndTheUuid(): void {
		$this->assertSame([
			'id' => 12,
			'uuid' => self::ROW_UUID,
			'tableId' => 3,
			'createdBy' => 'alice',
			'createdAt' => '2026-10-16T12:30:00+00:00',
			'updatedBy' => 'bob',
			'updatedAt' => '2026-01-16T08:00:00+00:00',
		], $this->serializer->serialize($this->row([]))['@self']);
	}

	public function testEveryColumnHasAPropertyAlsoWithoutAStoredCell(): void {
		$object = $this->serializer->serialize($this->row([1 => 'Alice']));

		$this->assertSame(['@self', 'name', 'meeting', 'birthday', 'website', 'project', 'is_active', 'age', 'starts_at', 'status', 'labels', 'owners'], array_keys($object));
		$this->assertSame('Alice', $object['name']);
		$this->assertNull($object['age']);
	}

	public function testOnlyTheColumnsTheRowIsReadWithArePresent(): void {
		$object = $this->serializer->serialize($this->row([1 => 'Alice', 7 => 42], [7]));

		$this->assertSame(['@self', 'age'], array_keys($object));
	}

	public function testAColumnNamedLikeTheMetadataDoesNotReplaceIt(): void {
		$row = $this->row([]);
		$row->setColumnsByAlias(['@self' => $this->columns[1]]);
		$row->setDataByAlias(['@self' => ['columnId' => 1, 'value' => 'Alice']]);

		$this->assertSame(12, $this->serializer->serialize($row)['@self']['id']);
	}

	public function testSelfHasANullUuidForARowWithoutOne(): void {
		$row = $this->row([]);
		$row->setUuid(null);

		$self = $this->serializer->serialize($row)['@self'];

		$this->assertSame(12, $self['id']);
		$this->assertNull($self['uuid']);
	}

	public function testDatetimesAreIsoWithoutAnOffset(): void {
		$object = $this->serializer->serialize($this->row([2 => '2026-10-16 14:30', 3 => '2026-10-16']));
		$this->assertSame('2026-10-16T14:30:00', $object['meeting']);
		$this->assertSame('2026-10-16', $object['birthday']);
	}

	public function testADatetimeWithSecondsKeepsThem(): void {
		$this->assertSame('2026-10-16T14:30:15', $this->serializer->serialize($this->row([2 => '2026-10-16 14:30:15']))['meeting']);
	}

	public static function plainDatetimeProvider(): array {
		return [
			'with seconds' => ['2026-12-23T10:00:00', true],
			'without seconds' => ['2026-12-23T10:00', true],
			'with an offset' => ['2026-12-23T10:00:00+00:00', false],
			'in UTC' => ['2026-12-23T10:00:00Z', false],
			'with fractions of a second' => ['2026-12-23T10:00:00.000', false],
			'with a space' => ['2026-12-23 10:00', false],
			'a date that does not exist' => ['2026-02-30T10:00:00', false],
			'only a date' => ['2026-12-23', false],
		];
	}

	#[DataProvider('plainDatetimeProvider')]
	public function testIsPlainDatetime(string $value, bool $expected): void {
		$this->assertSame($expected, RowObjectSerializer::isPlainDatetime($value));
	}

	public function testATimeIsReturnedAsItIsStored(): void {
		$this->logger->expects($this->never())->method('warning');

		$this->assertSame('09:30', $this->serializer->serialize($this->row([8 => '09:30']))['starts_at']);
	}

	public function testADatetimeInADaylightSavingGapIsReadAsStored(): void {
		$object = $this->serializer->serialize($this->row([2 => '2026-03-29 02:30']));
		$this->assertSame('2026-03-29T02:30:00', $object['meeting']);
	}

	public function testUnknownDatetimeFormatsAreLoggedOncePerCall(): void {
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->anything(), $this->callback(static fn (array $context): bool => $context['count'] === 2 && $context['example'] === 'soon'));

		$objects = $this->serializer->serializeAll([$this->row([2 => 'soon']), $this->row([2 => 'later'])]);

		$this->assertSame('soon', $objects[0]['meeting']);
	}

	public function testLinkBecomesAnObject(): void {
		$stored = json_encode(['title' => 'Nextcloud', 'value' => 'https://nextcloud.com', 'providerId' => 'url']);
		$this->assertSame(
			['title' => 'Nextcloud', 'url' => 'https://nextcloud.com', 'providerId' => 'url'],
			$this->serializer->serialize($this->row([4 => $stored]))['website'],
		);
	}

	public function testAPlainUrlBecomesALinkToThatUrl(): void {
		$this->assertSame(
			['title' => 'https://nextcloud.com', 'url' => 'https://nextcloud.com', 'providerId' => 'url'],
			$this->serializer->serialize($this->row([4 => 'https://nextcloud.com']))['website'],
		);
	}

	public function testALinkObjectWithoutAUrlIsNull(): void {
		$this->assertNull($this->serializer->serialize($this->row([4 => '{"title":"Nextcloud"}']))['website']);
	}

	public function testRelationBecomesTheRowIdOfItsTarget(): void {
		$this->rowSleeveMapper->expects($this->once())
			->method('findExistingIds')
			->with([42, 43])
			->willReturn([42 => true]);

		$objects = $this->serializer->serializeAll([$this->row([5 => '42']), $this->row([5 => 43])]);

		$this->assertSame(42, $objects[0]['project']);
		// a target that no longer exists is no relation
		$this->assertNull($objects[1]['project']);
	}

	public function testRowsWithoutRelationsLookNothingUp(): void {
		$this->rowSleeveMapper->expects($this->never())->method('findExistingIds');

		$this->assertNull($this->serializer->serialize($this->row([1 => 'Alice']))['project']);
	}

	public function testOtherValuesAndEmptyCells(): void {
		$object = $this->serializer->serialize($this->row([1 => 'Alice', 7 => 42, 2 => '']));
		$this->assertSame('Alice', $object['name']);
		$this->assertSame(42, $object['age']);
		$this->assertNull($object['meeting']);
	}

	public function testWhatIsReadCanBeWrittenBackUnchanged(): void {
		$this->rowSleeveMapper->method('findExistingIds')->willReturn([42 => true]);
		$this->columns[4]->setTextAllowedPattern('url');
		$converter = new RowObjectInputConverter($this->instanceTimezone, $this->serializer);
		$stored = [
			1 => 'Alice',
			2 => '2026-10-16 14:30',
			3 => '2026-10-16',
			4 => json_encode(['title' => 'Nextcloud', 'value' => 'https://nextcloud.com', 'providerId' => 'url']),
			5 => 42,
			6 => 'true',
			7 => 42,
			9 => 3,
			10 => [1, 3],
		];

		$result = $converter->toCells(new RowObjectInput($this->serializer->serialize($this->row($stored))), array_values($this->columns));

		$this->assertSame([], $result['errors']);
		$written = [];
		foreach ($result['cells'] as $cell) {
			$written[$cell['columnId']] = $cell['value'];
		}
		// every column without a stored value is read as null and written back as null, a
		// usergroup column as an empty list
		$expected = array_map(static fn (int $columnId): mixed => $stored[$columnId] ?? null, array_combine(array_keys($this->columns), array_keys($this->columns)));
		$expected[11] = [];
		$this->assertSame($expected, $written);
	}

	public static function checkboxProvider(): array {
		return [
			'checked' => ['true', true],
			'unchecked' => ['false', false],
			'checked as a boolean' => [true, true],
			'unchecked as a boolean' => [false, false],
			'unknown text' => ['yes', false],
			'empty' => ['', false],
			'no cell' => [null, false],
		];
	}

	#[DataProvider('checkboxProvider')]
	public function testCheckboxIsABoolean(mixed $stored, ?bool $expected): void {
		$this->assertSame($expected, $this->serializer->serialize($this->row([6 => $stored]))['is_active']);
	}

	public static function checkboxDefaultProvider(): array {
		return [
			'no cell, checked by default' => [null, 'true', true],
			'empty, checked by default' => ['', 'true', true],
			'no cell, unchecked by default' => [null, 'false', false],
			'no cell, without a default' => [null, null, false],
			'a stored value over a checked default' => ['false', 'true', false],
		];
	}

	#[DataProvider('checkboxDefaultProvider')]
	public function testCheckboxWithoutAValueReadsAsItsDefault(mixed $stored, ?string $default, bool $expected): void {
		$this->columns[6]->setSelectionDefault($default);
		$values = $stored === null ? [] : [6 => $stored];
		$this->assertSame($expected, $this->serializer->serialize($this->row($values))['is_active']);
	}

	public static function selectionProvider(): array {
		return [
			'option id' => [3, 3],
			'option id as text' => ['3', 3],
			'not an option id' => ['open', null],
			'a fraction' => ['1.5', null],
			'empty' => ['', null],
			'no cell' => [null, null],
		];
	}

	#[DataProvider('selectionProvider')]
	public function testSingleSelectionIsTheIdOfItsOption(mixed $stored, ?int $expected): void {
		$this->assertSame($expected, $this->serializer->serialize($this->row([9 => $stored]))['status']);
	}

	public function testMultipleSelectionIsAListOfOptionIds(): void {
		$object = $this->serializer->serialize($this->row([10 => [1, 3]]));
		$this->assertSame([1, 3], $object['labels']);
	}

	public static function emptyListProvider(): array {
		return [
			'multiple selection without a cell' => [10, 'labels', null],
			'multiple selection, an empty list' => [10, 'labels', []],
			'multiple selection, empty text' => [10, 'labels', ''],
			'usergroup without a cell' => [11, 'owners', null],
			'usergroup, an empty list' => [11, 'owners', []],
			'usergroup, empty text' => [11, 'owners', ''],
		];
	}

	#[DataProvider('emptyListProvider')]
	public function testAnEmptyListColumnReadsAsAnEmptyList(int $columnId, string $name, mixed $stored): void {
		$values = $stored === null ? [] : [$columnId => $stored];
		$this->assertSame([], $this->serializer->serialize($this->row($values))[$name]);
	}

	public function testAUsergroupIsTheListOfItsEntries(): void {
		$owners = [['id' => 'alice', 'type' => 0, 'displayName' => 'Alice']];
		$this->assertSame($owners, $this->serializer->serialize($this->row([11 => $owners]))['owners']);
	}

	public function testAMissingCellReadsAsTheColumnDefault(): void {
		$this->columns[1]->setTextDefault('Nobody');
		$this->columns[4]->setTextDefault('https://nextcloud.com');
		$this->columns[7]->setNumberDefault(7.0);
		$this->columns[9]->setSelectionDefault('2');
		$this->columns[10]->setSelectionDefault('[1,3]');
		$this->columns[11]->setUsergroupDefault(json_encode([['id' => 'alice', 'type' => 0]]));

		$object = $this->serializer->serialize($this->row([]));

		$this->assertSame('Nobody', $object['name']);
		$this->assertSame(['title' => 'https://nextcloud.com', 'url' => 'https://nextcloud.com', 'providerId' => 'url'], $object['website']);
		$this->assertSame(7, $object['age']);
		$this->assertSame(2, $object['status']);
		$this->assertSame([1, 3], $object['labels']);
		$this->assertSame([['id' => 'alice', 'type' => 0, 'displayName' => 'Alice']], $object['owners']);
	}

	public function testANumberDefaultKeepsTheDecimalsOfTheColumn(): void {
		$this->columns[7]->setNumberDefault(2.345);
		$this->columns[7]->setNumberDecimals(2);

		$this->assertSame(2.35, $this->serializer->serialize($this->row([]))['age']);
	}

	public function testAStoredValueWinsOverTheDefault(): void {
		$this->columns[1]->setTextDefault('Nobody');
		$this->columns[9]->setSelectionDefault('2');

		$object = $this->serializer->serialize($this->row([1 => 'Alice', 9 => '1']));

		$this->assertSame('Alice', $object['name']);
		$this->assertSame(1, $object['status']);
	}

	public static function selectionDefaultProvider(): array {
		return [
			'a single selection with the text null' => [9, 'status', 'null', null],
			'a multiple selection with the text null' => [10, 'labels', 'null', []],
			'a single selection with an empty default' => [9, 'status', '', null],
			'a single selection with an option id as JSON text' => [9, 'status', '"2"', 2],
		];
	}

	#[DataProvider('selectionDefaultProvider')]
	public function testASelectionDefault(int $columnId, string $name, string $default, array|int|null $expected): void {
		$this->columns[$columnId]->setSelectionDefault($default);
		$this->assertSame($expected, $this->serializer->serialize($this->row([]))[$name]);
	}

	public function testADatetimeDefaultIsNotAValue(): void {
		$this->columns[2]->setDatetimeDefault('now');
		$this->assertNull($this->serializer->serialize($this->row([]))['meeting']);
	}
}
