<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Tests\Unit\Db\Row2MapperTestDependencies;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Lists the five people of the shared Row2Mapper test table through RowService::findPage.
 */
class RowServiceFindPageTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private const COLUMNS = ['name', 'age', 'birthday', 'department', 'score', 'surname', 'status', 'skills', 'is_available', 'experience_years'];
	private const VIEW_ID = 1;

	private RowService $rowService;
	private ViewMapper&MockObject $viewMapper;
	/** @var array<string, Column> */
	private array $columnsByName = [];

	private bool $canRead = true;
	private Table $table;

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->setupRealColumnMapper(self::$testTableId);

		foreach (self::COLUMNS as $index => $technicalName) {
			$column = $this->columnMapper->find(self::$testColumnIds[$index]);
			$column->setTechnicalName($technicalName);
			$this->columnsByName[$technicalName] = $column;
		}
		$this->columnsByName['status']->setSelectionOptions(json_encode([['id' => 0, 'label' => 'Active'], ['id' => 1, 'label' => 'Inactive'], ['id' => 2, 'label' => 'Pending']]));
		$this->columnsByName['skills']->setSelectionOptions(json_encode(array_map(
			static fn (int $id, string $label): array => ['id' => $id, 'label' => $label],
			range(0, 13),
			['PHP', 'JavaScript', 'SQL', 'Python', 'Java', 'React', 'Node.js', 'MongoDB', 'Docker', 'Management', 'Communication', 'Excel', 'Accounting', 'Analysis'],
		)));
		$columns = array_values($this->columnsByName);
		// the database gives the columns of a table in no particular order
		$shuffled = [$columns[3], $columns[0], $columns[9], $columns[5], $columns[1], $columns[8], $columns[2], $columns[7], $columns[4], $columns[6]];
		$this->columnMapper->method('findAllByTable')->willReturnCallback(
			static fn (int $tableId): array => $tableId === self::$testTableId ? $shuffled : [],
		);
		$this->columnMapper->method('findAll')->willReturnCallback(
			fn (array $columnIds): array => array_values(array_filter($shuffled, static fn (Column $column): bool => in_array($column->getId(), $columnIds, true))),
		);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturnCallback(fn (): bool => $this->canRead);
		$tableMapper = $this->createMock(TableMapper::class);
		$this->table = new Table();
		$tableMapper->method('find')->willReturnCallback(fn (): Table => $this->table);
		$this->viewMapper = $this->createMock(ViewMapper::class);

		$this->rowService = new RowService(
			$this->logger,
			'test_user',
			$permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$tableMapper,
			$this->mapper,
			$this->createMock(IEventDispatcher::class),
			$this->columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
		);
	}

	/**
	 * @return array{names: list<string>, total: int}
	 */
	private function listTable(array $parameters): array {
		return $this->namesOf($this->rowService->findPage($this->query($parameters), self::$testTableId, null, 'test_user'));
	}

	private function query(array $parameters): RowListQuery {
		return RowListQuery::createFromRequest(
			$parameters['page'] ?? null,
			$parameters['offset'] ?? null,
			$parameters['limit'] ?? null,
			$parameters['sort'] ?? null,
			$parameters['search'] ?? null,
			$parameters['fields'] ?? null,
			$parameters['filter'] ?? null,
		);
	}

	/**
	 * @return array{names: list<string>, total: int}
	 */
	private function namesOf(array $found): array {
		$nameColumnId = $this->columnsByName['name']->getId();
		$names = [];
		foreach ($found['rows'] as $row) {
			foreach ($row->getData() as $cell) {
				if ($cell['columnId'] === $nameColumnId) {
					$names[] = $cell['value'];
				}
			}
		}
		return ['names' => $names, 'total' => $found['total']];
	}

	public function testConsecutivePagesHaveNoDuplicatesAndSkipNoRows(): void {
		$seen = [];
		for ($page = 1; $page <= 3; $page++) {
			$result = $this->listTable(['page' => (string)$page, 'limit' => '2', 'sort' => 'age']);
			$this->assertSame(5, $result['total']);
			array_push($seen, ...$result['names']);
		}

		$this->assertSame(['Charlie', 'Diana', 'Alice', 'Eve', 'Bob'], $seen);
	}

	public function testListedRowsCarryTheirUuid(): void {
		$found = $this->rowService->findPage($this->query(['limit' => '5']), self::$testTableId, null, 'test_user');

		$this->assertCount(5, $found['rows']);
		foreach ($found['rows'] as $row) {
			$uuid = (string)$row->jsonSerialize()['uuid'];
			$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
			$this->assertSame($this->rowSleeveMapper->find($row->getId())->getUuid(), $uuid);
		}
	}

	public function testOffsetStartsAtTheGivenRow(): void {
		$this->assertSame(['Diana', 'Alice'], $this->listTable(['offset' => '1', 'limit' => '2', 'sort' => 'age'])['names']);
	}

	public function testSortDescending(): void {
		$this->assertSame(['Bob', 'Eve', 'Alice'], $this->listTable(['limit' => '3', 'sort' => '-age'])['names']);
	}

	public function testFilterWithoutOperator(): void {
		$this->assertSame(['names' => ['Alice'], 'total' => 1], $this->listTable(['filter' => ['name' => 'Alice']]));
	}

	public function testFiltersAreCombinedWithAnd(): void {
		$result = $this->listTable(['filter' => ['age' => ['is-greater-than' => '27'], 'department' => 'IT'], 'sort' => 'name']);

		$this->assertSame(['names' => ['Alice', 'Eve'], 'total' => 2], $result);
	}

	public function testTheTotalCountsAllPages(): void {
		$result = $this->listTable(['filter' => ['department' => 'IT'], 'limit' => '1', 'sort' => 'name']);

		$this->assertSame(['names' => ['Alice'], 'total' => 3], $result);
	}

	public function testSearchMatchesTextCells(): void {
		$this->assertSame(['names' => ['Alice', 'Bob'], 'total' => 2], $this->listTable(['search' => 'thompson', 'sort' => 'name']));
	}

	public function testSearchMatchesSelectionLabels(): void {
		$this->assertSame(['names' => ['Bob'], 'total' => 1], $this->listTable(['search' => 'inact']));
	}

	public function testASearchWithoutMatchesIsEmpty(): void {
		$this->assertSame(['names' => [], 'total' => 0], $this->listTable(['search' => 'zzz-no-match']));
	}

	public function testARequestFilterValueIsNotAPlaceholder(): void {
		$found = $this->rowService->findPage($this->query(['filter' => ['createdBy' => '@me']]), self::$testTableId, null, 'user_alice');

		$this->assertSame(['names' => [], 'total' => 0], $this->namesOf($found));
	}

	public function testTheViewFilterStillResolvesItsPlaceholders(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId()]));
		$view->setFilter(json_encode([[['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'is-equal', 'value' => '@me']]]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query([]), null, self::VIEW_ID, 'user_alice');

		$this->assertSame(['names' => ['Alice'], 'total' => 1], $this->namesOf($found));
	}

	/**
	 * @return list<string>
	 */
	private function columnNamesOfFirstRow(array $found): array {
		return array_keys($found['rows'][0]->getColumnsByAlias());
	}

	public function testWithoutAColumnOrderTheColumnsOfATableComeAsCreated(): void {
		$found = $this->rowService->findPage($this->query(['limit' => '1']), self::$testTableId, null, 'test_user');

		$this->assertSame(self::COLUMNS, $this->columnNamesOfFirstRow($found));
	}

	public function testTheColumnsOfATableFollowItsColumnOrder(): void {
		$this->table->setColumnOrder(json_encode([
			['columnId' => $this->columnsByName['status']->getId(), 'order' => 2],
			['columnId' => $this->columnsByName['age']->getId(), 'order' => 1],
		]));

		$found = $this->rowService->findPage($this->query(['limit' => '1']), self::$testTableId, null, 'test_user');

		$this->assertSame(
			['age', 'status', 'name', 'birthday', 'department', 'score', 'surname', 'skills', 'is_available', 'experience_years'],
			$this->columnNamesOfFirstRow($found),
		);
	}

	public function testTheColumnsOfAViewFollowItsColumnOrder(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([
			['columnId' => $this->columnsByName['name']->getId(), 'order' => 3],
			['columnId' => $this->columnsByName['skills']->getId(), 'order' => 1],
			['columnId' => $this->columnsByName['age']->getId(), 'order' => 2],
		]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query(['limit' => '1']), null, self::VIEW_ID, 'test_user');

		$this->assertSame(['skills', 'age', 'name'], $this->columnNamesOfFirstRow($found));
	}

	public function testATableWithoutReadAccessIsForbidden(): void {
		$this->canRead = false;

		$this->expectException(PermissionError::class);
		$this->listTable([]);
	}

	public function testAViewWithoutReadAccessIsForbidden(): void {
		$this->canRead = false;
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$this->viewMapper->method('find')->willReturn($view);

		$this->expectException(PermissionError::class);
		$this->rowService->findPage($this->query([]), null, self::VIEW_ID, 'test_user');
	}

	public static function filterThatDoesNotFitProvider(): array {
		return [
			'contains on createdAt' => [['createdAt' => ['contains' => '2023']]],
			'a number that is no number' => [['age' => 'abc']],
			'contains on a number' => [['age' => ['contains' => '3']]],
		];
	}

	#[DataProvider('filterThatDoesNotFitProvider')]
	public function testAFilterThatDoesNotFitTheFieldIsABadRequest(array $filter): void {
		$this->expectException(BadRequestError::class);
		$this->listTable(['filter' => $filter]);
	}

	public function testASearchTermIsNotAPlaceholder(): void {
		$found = $this->rowService->findPage($this->query(['search' => '@my-name']), self::$testTableId, null, 'Alice');

		$this->assertSame(['names' => [], 'total' => 0], $this->namesOf($found));
	}

	public function testFieldsLimitTheReturnedColumns(): void {
		$found = $this->rowService->findPage($this->query(['fields' => 'name', 'sort' => 'name', 'limit' => '1']), self::$testTableId, null, 'test_user');

		$this->assertSame([$this->columnsByName['name']->getId()], array_column($found['rows'][0]->getData(), 'columnId'));
		$this->assertSame(['name'], array_keys($found['rows'][0]->getColumnsByAlias()));
	}

	public function testOnlyMetadataStillReturnsTheRows(): void {
		$found = $this->rowService->findPage($this->query(['fields' => 'id']), self::$testTableId, null, 'test_user');

		$this->assertCount(5, $found['rows']);
		$this->assertSame([], $found['rows'][0]->getData());
		$this->assertSame([], $found['rows'][0]->getColumnsByAlias());
	}

	public function testEveryReturnedColumnIsCarriedWithTheRow(): void {
		$found = $this->rowService->findPage($this->query([]), self::$testTableId, null, 'test_user');

		foreach ($found['rows'] as $row) {
			$this->assertSame(array_keys($this->columnsByName), array_keys($row->getColumnsByAlias()));
		}
	}

	public static function sharedColumnMapProvider(): array {
		return [
			'all columns' => [[], null],
			'fields' => [['fields' => 'name,age'], null],
			'metadata only' => [['fields' => 'id'], null],
			'view' => [[], ['name', 'department']],
		];
	}

	/**
	 * @param list<string>|null $viewColumns
	 */
	#[DataProvider('sharedColumnMapProvider')]
	public function testTheRowsOfOneListingShareOneColumnMap(array $parameters, ?array $viewColumns): void {
		$viewId = null;
		if ($viewColumns !== null) {
			$view = new View();
			$view->setId(self::VIEW_ID);
			$view->setTableId(self::$testTableId);
			$view->setColumns(json_encode(array_map(fn (string $name): int => $this->columnsByName[$name]->getId(), $viewColumns)));
			$this->viewMapper->method('find')->willReturn($view);
			$viewId = self::VIEW_ID;
		}

		$found = $this->rowService->findPage($this->query($parameters), $viewId === null ? self::$testTableId : null, $viewId, 'test_user');
		$this->assertCount(5, $found['rows']);
		$columnsByAlias = $found['rows'][0]->getColumnsByAlias();
		foreach ($found['rows'] as $row) {
			$this->assertSame($columnsByAlias, $row->getColumnsByAlias());
		}
		if ($columnsByAlias === []) {
			return;
		}

		ob_start();
		debug_zval_dump($columnsByAlias);
		$dump = (string)ob_get_clean();
		$this->assertSame(1, preg_match('/^array\(\d+\) refcount\((\d+)\)/', $dump, $matches), $dump);
		$this->assertGreaterThan(count($found['rows']), (int)$matches[1], 'Each row holds its own copy of the column map.');
	}

	/**
	 * A table without columns, with rows created by user_a, user_b and user_c in that order.
	 *
	 * @return array{tableId: int, rowIds: list<int>}
	 */
	private function createTableWithoutColumns(): array {
		$tableId = $this->createTestTable(['title' => 'Without columns'])['id'];
		$rowIds = [];
		foreach (['user_a', 'user_b', 'user_c'] as $index => $user) {
			$rowIds[] = $this->createTestRow($tableId, ['created_by' => $user, 'created_at' => '2024-01-0' . ($index + 1) . ' 10:00:00'])['id'];
		}
		return ['tableId' => $tableId, 'rowIds' => $rowIds];
	}

	public function testATableWithoutColumnsListsItsRowsWithTheirMetadata(): void {
		['tableId' => $tableId, 'rowIds' => $rowIds] = $this->createTableWithoutColumns();

		$found = $this->rowService->findPage($this->query([]), $tableId, null, 'test_user');

		$this->assertSame(3, $found['total']);
		$this->assertSame($rowIds, array_map(static fn ($row): int => $row->getId(), $found['rows']));
		foreach ($found['rows'] as $row) {
			$this->assertSame($tableId, $row->getTableId());
			$this->assertSame([], $row->getData());
			$this->assertSame([], $row->getColumnsByAlias());
		}
	}

	public function testATableWithoutColumnsPagesAndSortsByMetadata(): void {
		['tableId' => $tableId, 'rowIds' => $rowIds] = $this->createTableWithoutColumns();

		$found = $this->rowService->findPage($this->query(['sort' => '-createdBy', 'offset' => '1', 'limit' => '1']), $tableId, null, 'test_user');

		$this->assertSame(3, $found['total']);
		$this->assertSame([$rowIds[1]], array_map(static fn ($row): int => $row->getId(), $found['rows']));
	}

	public function testATableWithoutColumnsFiltersByMetadata(): void {
		['tableId' => $tableId, 'rowIds' => $rowIds] = $this->createTableWithoutColumns();

		$found = $this->rowService->findPage($this->query(['filter' => ['createdBy' => 'user_c']]), $tableId, null, 'test_user');

		$this->assertSame(1, $found['total']);
		$this->assertSame([$rowIds[2]], array_map(static fn ($row): int => $row->getId(), $found['rows']));
	}

	public function testASearchInATableWithoutColumnsReturnsNothing(): void {
		['tableId' => $tableId] = $this->createTableWithoutColumns();

		$found = $this->rowService->findPage($this->query(['search' => 'user']), $tableId, null, 'test_user');

		$this->assertSame(['rows' => [], 'total' => 0], $found);
	}

	public function testAViewWhoseColumnsAreAllGoneListsItsRowsWithTheirMetadata(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([999999]));
		$view->setFilter(json_encode([[['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'is-equal', 'value' => 'user_bob']]]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query([]), null, self::VIEW_ID, 'test_user');

		$this->assertSame(1, $found['total']);
		$this->assertSame([self::$testRowIds[1]], array_map(static fn ($row): int => $row->getId(), $found['rows']));
		$this->assertSame([], $found['rows'][0]->getData());
	}

	public function testARequestFilterNeverWidensTheView(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId(), $this->columnsByName['department']->getId()]));
		$view->setFilter(json_encode([[['columnId' => $this->columnsByName['department']->getId(), 'operator' => 'is-equal', 'value' => 'IT']]]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query(['filter' => ['name' => ['is-not-equal' => 'Charlie']], 'sort' => 'name']), null, self::VIEW_ID, 'test_user');

		$this->assertSame(['names' => ['Alice', 'Eve'], 'total' => 2], $this->namesOf($found));
	}

	public function testAViewCarriesOnlyItsOwnColumnsWithItsRows(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId(), $this->columnsByName['department']->getId()]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query(['sort' => 'name']), null, self::VIEW_ID, 'test_user');
		$this->assertNotSame([], $found['rows']);
		foreach ($found['rows'] as $row) {
			$this->assertSame(['name', 'department'], array_keys($row->getColumnsByAlias()));
		}

		$single = $this->rowService->findInNode($found['rows'][0]->getId(), null, self::VIEW_ID, 'test_user');
		$this->assertSame(['name', 'department'], array_keys($single->getColumnsByAlias()));
	}

	public function testASingleRowOfAViewLeavesOutTheCellsOfHiddenColumns(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId(), $this->columnsByName['department']->getId()]));
		$this->viewMapper->method('find')->willReturn($view);
		$stored = $this->rowService->findPage($this->query(['filter' => ['name' => 'Alice']]), self::$testTableId, null, 'test_user')['rows'][0];
		$this->assertContains($this->columnsByName['age']->getId(), array_column($stored->getData(), 'columnId'));

		$row = $this->rowService->findInNode($stored->getId(), null, self::VIEW_ID, 'test_user');

		$visible = [$this->columnsByName['name']->getId(), $this->columnsByName['department']->getId()];
		$this->assertEqualsCanonicalizing($visible, array_column($row->getData(), 'columnId'));
		$this->assertEqualsCanonicalizing($visible, array_column($row->jsonSerialize()['data'], 'columnId'));
		$this->assertEqualsCanonicalizing(['name', 'department'], array_keys($row->getDataByAlias()));
		$this->assertSame(['name', 'department'], array_keys($row->getColumnsByAlias()));
	}

	/**
	 * A stored view filter may hold an empty group, as in [[department = IT], []].
	 */
	private function viewOfTheItDepartmentWithAnEmptyGroup(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId(), $this->columnsByName['surname']->getId(), $this->columnsByName['department']->getId()]));
		$view->setFilter(json_encode([[['columnId' => $this->columnsByName['department']->getId(), 'operator' => 'is-equal', 'value' => 'IT']], []]));
		$this->viewMapper->method('find')->willReturn($view);
	}

	public function testAnEmptyViewGroupDoesNotWidenTheViewForARequestFilter(): void {
		$this->viewOfTheItDepartmentWithAnEmptyGroup();

		$found = $this->rowService->findPage($this->query(['filter' => ['name' => ['is-not-equal' => 'Charlie']], 'sort' => 'name']), null, self::VIEW_ID, 'test_user');

		$this->assertSame(['names' => ['Alice', 'Eve'], 'total' => 2], $this->namesOf($found));
	}

	public function testAnEmptyViewGroupDoesNotWidenTheViewForASearch(): void {
		$this->viewOfTheItDepartmentWithAnEmptyGroup();

		$found = $this->rowService->findPage($this->query(['search' => 'thompson', 'sort' => 'name']), null, self::VIEW_ID, 'test_user');

		$this->assertSame(['names' => ['Alice'], 'total' => 1], $this->namesOf($found));
	}

	public static function searchOverSelectionsProvider(): array {
		return [
			'a single selection, option ids 0 and 1' => ['active', ['Alice', 'Bob', 'Charlie', 'Eve']],
			'a single selection, one option' => ['pending', ['Diana']],
			'a multi selection, option id 0' => ['php', ['Alice']],
			'a multi selection, option id 1 and not 10' => ['javascript', ['Alice']],
			'a multi selection, option id 10 and not 1' => ['communication', ['Bob']],
			'a multi selection, two options' => ['java', ['Alice']],
			'a multi selection, in several rows' => ['python', ['Alice', 'Charlie']],
		];
	}

	#[DataProvider('searchOverSelectionsProvider')]
	public function testSearchOverSelections(string $search, array $names): void {
		$this->assertSame(['names' => $names, 'total' => count($names)], $this->listTable(['search' => $search, 'sort' => 'name']));
	}

	private function insertCell(string $type, int $rowId, string $columnName, string $value): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('tables_row_cells_' . $type)
			->setValue('row_id', $qb->createNamedParameter($rowId))
			->setValue('column_id', $qb->createNamedParameter($this->columnsByName[$columnName]->getId()))
			->setValue('value', $qb->createNamedParameter($value))
			->setValue('last_edit_at', $qb->createNamedParameter(date('Y-m-d H:i:s')))
			->setValue('last_edit_by', $qb->createNamedParameter('user1'))
			->executeStatement();
	}

	/**
	 * Option ids 0, 1 and 10, with Frank added as a row whose status is option 10 and whose
	 * skills are [10]. Bob's status is 1 and his skills include 10; Alice's include 0 and 1.
	 */
	public function testASearchMatchesSelectionOptionIdsExactly(): void {
		$options = json_encode([['id' => 0, 'label' => 'Qzero'], ['id' => 1, 'label' => 'Qone'], ['id' => 10, 'label' => 'Qten']]);
		$this->columnsByName['status']->setSelectionOptions($options);
		$this->columnsByName['skills']->setSelectionOptions($options);
		$frankId = $this->createTestRow(self::$testTableId)['id'];
		$this->insertCell('text', $frankId, 'name', 'Frank');
		$this->insertCell('selection', $frankId, 'status', '10');
		$this->insertCell('selection', $frankId, 'skills', '[10]');

		try {
			$this->assertSame(['names' => ['Alice', 'Charlie', 'Eve'], 'total' => 3], $this->listTable(['search' => 'qzero', 'sort' => 'name']));
			$this->assertSame(['names' => ['Alice', 'Bob'], 'total' => 2], $this->listTable(['search' => 'qone', 'sort' => 'name']));
			$this->assertSame(['names' => ['Bob', 'Frank'], 'total' => 2], $this->listTable(['search' => 'qten', 'sort' => 'name']));
		} finally {
			foreach (['text', 'selection'] as $type) {
				$qb = $this->connection->getQueryBuilder();
				$qb->delete('tables_row_cells_' . $type)->where($qb->expr()->eq('row_id', $qb->createNamedParameter($frankId)))->executeStatement();
			}
			$qb = $this->connection->getQueryBuilder();
			$qb->delete('tables_row_sleeves')->where($qb->expr()->eq('id', $qb->createNamedParameter($frankId)))->executeStatement();
		}
	}

	public function testASearchInAViewWithSeveralGroupsStaysInTheView(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode(array_map(fn (string $name): int => $this->columnsByName[$name]->getId(), ['name', 'surname', 'department', 'status'])));
		$view->setFilter(json_encode([
			[['columnId' => $this->columnsByName['department']->getId(), 'operator' => 'is-equal', 'value' => 'IT']],
			[['columnId' => $this->columnsByName['name']->getId(), 'operator' => 'is-equal', 'value' => 'Diana']],
		]));
		$this->viewMapper->method('find')->willReturn($view);

		$list = fn (array $parameters): array => $this->namesOf($this->rowService->findPage($this->query($parameters + ['sort' => 'name']), null, self::VIEW_ID, 'test_user'));

		$this->assertSame(['names' => ['Alice'], 'total' => 1], $list(['search' => 'thompson']));
		$this->assertSame(['names' => ['Diana'], 'total' => 1], $list(['search' => 'pending']));
		$this->assertSame(['names' => ['Alice', 'Charlie', 'Eve'], 'total' => 3], $list(['search' => 'active']));
		$this->assertSame(['names' => ['Alice'], 'total' => 2], $list(['search' => 'active', 'filter' => ['name' => ['is-not-equal' => 'Eve']], 'limit' => '1']));
	}

	public function testASearchInAViewWithoutSearchableColumnsReturnsNothing(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['age']->getId(), $this->columnsByName['score']->getId()]));
		$this->viewMapper->method('find')->willReturn($view);

		$found = $this->rowService->findPage($this->query(['search' => 'Alice']), null, self::VIEW_ID, 'test_user');

		$this->assertSame([], $found['rows']);
		$this->assertSame(0, $found['total']);
	}

	public function testAViewOnlyAcceptsItsOwnColumns(): void {
		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::$testTableId);
		$view->setColumns(json_encode([$this->columnsByName['name']->getId()]));
		$this->viewMapper->method('find')->willReturn($view);

		$this->expectException(BadRequestError::class);
		$this->rowService->findPage($this->query(['sort' => 'age']), null, self::VIEW_ID, 'test_user');
	}
}
