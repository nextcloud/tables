<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\View;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Test class for Row2Mapper filtering functionality
 *
 * Tests various filter operations including text filters, number filters,
 * datetime filters, meta column filters, and edge cases.
 */
class Row2MapperFilterTest extends \OCA\Tables\Tests\Unit\Database\DatabaseTestCase {
	use Row2MapperTestDependencies;

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
	}

	/**
	 * Converts filter column names (test identifiers) to actual column IDs
	 *
	 * This method handles both regular columns and meta columns (created_by, created_at, etc.)
	 * by mapping test identifiers to their corresponding database column IDs.
	 *
	 * @param array $filters Array of filters with column names as test identifiers
	 * @return array Array of filters with resolved column IDs
	 * @throws \InvalidArgumentException If column name is not found
	 */
	private function convertFilterColumnNamesToIds(array $filters): array {
		$columnMapping = $this->extractTestIdentMapping(self::$testDataResult['columns']);

		$result = [];
		foreach ($filters as $filter) {
			$columnName = $filter['columnId'];
			$operator = $filter['operator'];
			$value = $filter['value'];

			if ($columnName === 'created_by') {
				$result[] = ['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => $operator, 'value' => $value];
			} elseif ($columnName === 'created_at') {
				$result[] = ['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => $operator, 'value' => $value];
			} elseif ($columnName === 'updated_by') {
				$result[] = ['columnId' => Column::TYPE_META_UPDATED_BY, 'operator' => $operator, 'value' => $value];
			} elseif ($columnName === 'updated_at') {
				$result[] = ['columnId' => Column::TYPE_META_UPDATED_AT, 'operator' => $operator, 'value' => $value];
			} elseif (isset($columnMapping[$columnName])) {
				$result[] = ['columnId' => $columnMapping[$columnName], 'operator' => $operator, 'value' => $value];
			} else {
				throw new \InvalidArgumentException("Unknown column name: $columnName");
			}
		}

		return $result;
	}

	/**
	 * Data provider for filter tests
	 *
	 * Provides test cases for various filter operations including:
	 * - Text filters (begins-with, ends-with, contains, etc.)
	 * - Number filters (greater-than, lower-than)
	 * - DateTime filters
	 * - Multiple filters (AND combinations)
	 * - Meta column filters
	 *
	 * @return array Array of test cases with filters, expected results, and descriptions
	 */
	public static function filterDataProvider(): array {
		return [
			'stored selection list with scalar operator' => [
				[['columnId' => 'status', 'operator' => 'contains', 'value' => [['id' => 1, 'label' => 'open']]]],
				[],
				'An incompatible selection filter must not expose rows'
			],
			'stored invalid creation date' => [
				[['columnId' => 'created_at', 'operator' => 'is-equal', 'value' => 'garbage']],
				[],
				'An invalid creation date must not expose rows'
			],
			'stored invalid update date' => [
				[['columnId' => 'updated_at', 'operator' => 'is-equal', 'value' => '@datetime-exact-date:garbage']],
				[],
				'An invalid update date must not expose rows'
			],
			// Text filters
			'begins-with matching' => [
				[['columnId' => 'name', 'operator' => 'begins-with', 'value' => 'Al']],
				['Alice'],
				'Filter names beginning with "Al"'
			],
			'begins-with no match' => [
				[['columnId' => 'name', 'operator' => 'begins-with', 'value' => 'Zz']],
				[],
				'Filter names beginning with "Zz" (no matches)'
			],
			'ends-with matching' => [
				[['columnId' => 'name', 'operator' => 'ends-with', 'value' => 'e']],
				['Alice', 'Charlie', 'Eve'],
				'Filter names ending with "e"'
			],
			'contains matching' => [
				[['columnId' => 'name', 'operator' => 'contains', 'value' => 'li']],
				['Alice', 'Charlie'],
				'Filter names containing "li"'
			],
			'does-not-contain matching' => [
				[['columnId' => 'name', 'operator' => 'does-not-contain', 'value' => 'li']],
				['Bob', 'Diana', 'Eve'],
				'Filter names not containing "li"'
			],
			'is-equal matching' => [
				[['columnId' => 'name', 'operator' => 'is-equal', 'value' => 'Bob']],
				['Bob'],
				'Filter names equal to "Bob"'
			],
			'is-not-equal matching' => [
				[['columnId' => 'name', 'operator' => 'is-not-equal', 'value' => 'Bob']],
				['Alice', 'Charlie', 'Diana', 'Eve'],
				'Filter names not equal to "Bob"'
			],
			'is-empty matching' => [
				[['columnId' => 'department', 'operator' => 'is-empty', 'value' => '']],
				[], // Assuming no empty departments in test data
				'Filter empty departments'
			],

			// Number filters
			'is-greater-than age' => [
				[['columnId' => 'age', 'operator' => 'is-greater-than', 'value' => '29']],
				['Bob', 'Eve'], // Ages 32, 30
				'Filter age greater than 29'
			],
			'is-lower-than age' => [
				[['columnId' => 'age', 'operator' => 'is-lower-than', 'value' => '27']],
				['Charlie', 'Diana'], // Ages 25, 25
				'Filter age lower than 27'
			],

			// DateTime filters
			'is-greater-than birthday' => [
				[['columnId' => 'birthday', 'operator' => 'is-greater-than', 'value' => '1995-01-01']],
				['Charlie', 'Diana', 'Alice'], // Born 1998
				'Filter birthday after 1995-01-01'
			],

			// Multiple filters (AND within group)
			'multiple filters AND' => [
				[
					['columnId' => 'department', 'operator' => 'is-equal', 'value' => 'IT'],
					['columnId' => 'age', 'operator' => 'is-greater-than', 'value' => '27']
				],
				['Alice', 'Eve'], // IT department AND age > 27
				'Filter IT department AND age > 27'
			],

			// Several conditions, so the row id is bound into more than one subquery
			'two text conditions in one group' => [
				[
					['columnId' => 'department', 'operator' => 'is-equal', 'value' => 'IT'],
					['columnId' => 'name', 'operator' => 'begins-with', 'value' => 'E'],
				],
				['Eve'],
				'Filter IT department AND names beginning with "E"'
			],
			'text and meta condition in one group' => [
				[
					['columnId' => 'name', 'operator' => 'contains', 'value' => 'li'],
					['columnId' => 'created_by', 'operator' => 'is-equal', 'value' => 'user_charlie'],
				],
				['Charlie'],
				'Filter names containing "li" AND created by user_charlie'
			],
			'two groups' => [
				[
					[['columnId' => 'name', 'operator' => 'is-equal', 'value' => 'Bob']],
					[['columnId' => 'department', 'operator' => 'is-equal', 'value' => 'Finance']],
				],
				['Bob', 'Diana'],
				'Filter name Bob OR department Finance'
			],

			// Meta column filters
			'meta created_by filter' => [
				[['columnId' => 'created_by', 'operator' => 'is-equal', 'value' => 'user_alice']],
				['Alice'],
				'Filter by created_by meta column'
			],

			// Text column (surname): hyphenated edge case and a real empty match
			'surname contains son' => [
				[['columnId' => 'surname', 'operator' => 'contains', 'value' => 'son']],
				['Alice', 'Bob', 'Charlie'],
				'Filter surnames containing son'
			],
			'surname ends-with son' => [
				[['columnId' => 'surname', 'operator' => 'ends-with', 'value' => 'son']],
				['Bob', 'Charlie'],
				'Filter surnames ending with son (Thompson-Jones excluded)'
			],
			'surname is-empty' => [
				[['columnId' => 'surname', 'operator' => 'is-empty', 'value' => '']],
				['Diana'],
				'Filter empty surname'
			],

			// Number column (experience_years): equality, >=, <= and empty (Bob has none)
			'experience is-equal 5' => [
				[['columnId' => 'experience_years', 'operator' => 'is-equal', 'value' => '5']],
				['Alice'],
				'Filter experience years equal to 5'
			],
			'experience gte 5' => [
				[['columnId' => 'experience_years', 'operator' => 'is-greater-than-or-equal', 'value' => '5']],
				['Alice', 'Eve'],
				'Filter experience years greater than or equal to 5'
			],
			'experience lte 5' => [
				[['columnId' => 'experience_years', 'operator' => 'is-lower-than-or-equal', 'value' => '5']],
				['Alice', 'Bob', 'Charlie', 'Diana'],
				'Filter experience years lower than or equal to 5 (Bob included via default)'
			],
			'experience is-empty' => [
				[['columnId' => 'experience_years', 'operator' => 'is-empty', 'value' => '']],
				['Bob'],
				'Filter empty experience years'
			],

			// Selection single column (status)
			'status is-equal Inactive' => [
				[['columnId' => 'status', 'operator' => 'is-equal', 'value' => '@selection-id-1']],
				['Bob'],
				'Filter status equal to Inactive (id 1)'
			],
			'status contains Active' => [
				[['columnId' => 'status', 'operator' => 'contains', 'value' => '@selection-id-0']],
				['Alice', 'Charlie', 'Eve'],
				'Filter status containing Active (id 0)'
			],

			// Selection multi column (skills)
			'skills contains PHP' => [
				[['columnId' => 'skills', 'operator' => 'contains', 'value' => '@selection-id-0']],
				['Alice'],
				'Filter skills containing PHP (id 0)'
			],
			'skills is-equal Python' => [
				[['columnId' => 'skills', 'operator' => 'is-equal', 'value' => '@selection-id-3']],
				['Charlie'],
				'Filter skills equal to exactly Python (id 3)'
			],
			'skills is-empty' => [
				[['columnId' => 'skills', 'operator' => 'is-empty', 'value' => '']],
				['Diana'],
				'Filter empty skills'
			],
			'skills is-not-empty' => [
				[['columnId' => 'skills', 'operator' => 'is-not-empty', 'value' => '']],
				['Alice', 'Bob', 'Charlie', 'Eve'],
				'Filter non-empty skills'
			],

			'status contains-item Active,Pending' => [
				[['columnId' => 'status', 'operator' => 'contains-item', 'value' => '[{"id":0,"label":"Active"},{"id":2,"label":"Pending"}]']],
				['Alice', 'Charlie', 'Diana', 'Eve'],
				'Filter status containing one of Active (0) or Pending (2)'
			],

			'skills contains-item PHP,SQL' => [
				[['columnId' => 'skills', 'operator' => 'contains-item', 'value' => '[{"id":0,"label":"PHP"},{"id":2,"label":"SQL"}]']],
				['Alice'],
				'Filter skills containing one of PHP (0) or SQL (2)'
			],

			'status contains-item Active,Pending by ids' => [
				[['columnId' => 'status', 'operator' => 'contains-item', 'value' => '[0,2]']],
				['Alice', 'Charlie', 'Diana', 'Eve'],
				'Filter status containing one of Active (0) or Pending (2) by plain ids'
			],

			'skills contains-item PHP,SQL by ids' => [
				[['columnId' => 'skills', 'operator' => 'contains-item', 'value' => '[0,2]']],
				['Alice'],
				'Filter skills containing one of PHP (0) or SQL (2) by plain ids'
			],

			// Selection checkbox column (is_available)
			'available is checked' => [
				[['columnId' => 'is_available', 'operator' => 'is-equal', 'value' => '@checked']],
				['Alice', 'Charlie'],
				'Filter available is checked'
			],
			'available is unchecked' => [
				[['columnId' => 'is_available', 'operator' => 'is-equal', 'value' => '@unchecked']],
				['Bob', 'Diana'],
				'Filter available is unchecked'
			],
			'available is-empty' => [
				[['columnId' => 'is_available', 'operator' => 'is-empty', 'value' => '']],
				['Eve'],
				'Filter available is empty'
			],
		];
	}

	/**
	 * Test various filter operations using data provider
	 *
	 * @param array $filter Filter configuration to apply
	 * @param array $expectedNameOrder Expected names in result order
	 * @param string $description Test case description
	 */
	#[DataProvider('filterDataProvider')]
	public function testFindAllWithVariousFilters($filter, array $expectedNameOrder, string $description): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$convertedFilter = [];
		if (isset($filter[0]) && is_array($filter[0]) && isset($filter[0][0])) {
			// Handle nested filter groups (OR between groups, AND within groups)
			foreach ($filter as $filterGroup) {
				$convertedFilter[] = $this->convertFilterColumnNamesToIds($filterGroup);
			}
		} else {
			// Handle single filter group
			$convertedFilter[] = $this->convertFilterColumnNamesToIds($filter);
		}

		$rows = $this->mapper->findAll(self::$testColumnIds, self::$testTableId, null, null, $convertedFilter, null, 'test_user');

		$this->assertCount(count($expectedNameOrder), $rows, 'Should return ' . count($expectedNameOrder) . " rows for: $description");

		if (count($expectedNameOrder) > 0) {
			// Get the name column mapping to verify results
			$columnMapping = $this->extractTestIdentMapping(self::$testDataResult['columns']);
			$nameColumnId = $columnMapping['name'];

			$actualNameOrder = array_map(
				fn ($row) => $this->getCellValue($row, $nameColumnId),
				$rows
			);

			$this->assertEqualsCanonicalizing(
				$expectedNameOrder,
				$actualNameOrder,
				"Failed filter test (ignoring order): $description"
			);
		}
	}

	/**
	 * Test special characters in filter values to ensure SQL injection protection
	 */
	public function testFilterWithSpecialCharacters(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		// Test SQL injection protection
		$columnMapping = $this->extractTestIdentMapping(self::$testDataResult['columns']);
		$nameColumnId = $columnMapping['name'];

		$filter = [[['columnId' => $nameColumnId, 'operator' => 'contains', 'value' => "'; DROP TABLE test; --"]]];

		// Should not throw exception and return no results
		$rows = $this->mapper->findAll(self::$testColumnIds, self::$testTableId, null, null, $filter, null, 'test_user');
		$this->assertIsArray($rows, 'Filter with special characters should not cause SQL injection');
		$this->assertEmpty($rows, 'Filter with SQL injection attempt should return no results');
	}

	/**
	 * Test combined filter and sort functionality
	 */
	public function testCombinedFilterAndSort(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		// Get column mappings for score column
		$columnMapping = $this->extractTestIdentMapping(self::$testDataResult['columns']);
		$scoreColumnId = $columnMapping['score'];

		$filter = [[['columnId' => $scoreColumnId, 'operator' => 'is-greater-than', 'value' => '80']]]; // score > 80
		$sort = [['columnId' => $scoreColumnId, 'mode' => 'DESC']]; // sort by score descending

		$rows = $this->mapper->findAll(self::$testColumnIds, self::$testTableId, null, null, $filter, $sort, 'test_user');

		$this->assertGreaterThan(0, count($rows), 'Combined filter and sort should return results');

		// Check that results are both filtered and sorted
		$scores = array_map(fn ($row) => (float)$this->getCellValue($row, $scoreColumnId), $rows);

		// All scores should be > 80
		foreach ($scores as $score) {
			$this->assertGreaterThan(80, $score, 'All results should match filter criteria');
		}

		// Scores should be in descending order
		$sortedScores = $scores;
		rsort($sortedScores);
		$this->assertEquals($sortedScores, $scores, 'Results should be sorted in descending order');
	}

	/**
	 * Test empty filter array
	 */
	public function testEmptyFilter(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$rows = $this->mapper->findAll(
			self::$testColumnIds,
			self::$testTableId,
			null,
			null,
			[], // Empty filter
			null,
			'test_user'
		);

		// Should return all test rows when no filter is applied
		$this->assertCount(5, $rows, 'Empty filter should return all rows');
	}

	private function buildConvertedFilter(array $filter): array {
		$convertedFilter = [];
		if (isset($filter[0]) && is_array($filter[0]) && isset($filter[0][0])) {
			foreach ($filter as $filterGroup) {
				$convertedFilter[] = $this->convertFilterColumnNamesToIds($filterGroup);
			}
		} else {
			$convertedFilter[] = $this->convertFilterColumnNamesToIds($filter);
		}
		return $convertedFilter;
	}

	#[DataProvider('filterDataProvider')]
	public function testCountRowsForViewMatchesFilteredRows($filter, array $expectedNameOrder, string $description): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$convertedFilter = $this->buildConvertedFilter($filter);

		$view = new View();
		$view->setTableId(self::$testTableId);
		$view->setFilterArray($convertedFilter);

		$rows = $this->mapper->findAll(self::$testColumnIds, self::$testTableId, null, null, $convertedFilter, null, 'test_user');
		$count = $this->mapper->countRowsForView($view, 'test_user');

		$this->assertSame(count($expectedNameOrder), $count, 'countRowsForView should return ' . count($expectedNameOrder) . " for: $description");
		$this->assertSame(count($rows), $count, "countRowsForView should match findAll row count for: $description");
	}

	public function testCountRowsForViewWithoutFilter(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$view = new View();
		$view->setTableId(self::$testTableId);
		$view->setFilterArray([]);

		$this->assertSame(5, $this->mapper->countRowsForView($view, 'test_user'), 'View without filters should count all table rows');
	}

	#[DataProvider('filterDataProvider')]
	public function testIsRowInViewPresentMatchesFilteredRows($filter, array $expectedNameOrder, string $description): void {
		$this->setupRealColumnMapper(self::$testTableId);
		$nameColumnId = $this->extractTestIdentMapping(self::$testDataResult['columns'])['name'];

		$view = new View();
		$view->setTableId(self::$testTableId);
		$view->setFilterArray($this->buildConvertedFilter($filter));

		$allRows = $this->mapper->findAll(self::$testColumnIds, self::$testTableId, null, null, [], null, 'test_user');
		$visibleNames = [];
		foreach ($allRows as $row) {
			if ($this->mapper->isRowInViewPresent($row->getId(), $view, 'test_user')) {
				$visibleNames[] = $this->getCellValue($row, $nameColumnId);
			}
		}

		$this->assertEqualsCanonicalizing($expectedNameOrder, $visibleNames, "isRowInViewPresent mismatch for: $description");
	}

	public function testIsRowInViewPresentRejectsRowOfOtherTable(): void {
		$view = new View();
		$view->setTableId(self::$testTableId + 1);
		$view->setFilterArray([]);

		$this->assertFalse($this->mapper->isRowInViewPresent(self::$testRowIds[0], $view, 'test_user'));
	}

	public function testFilterUsersSeeingRowWithoutUserPlaceholder(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$view = new View();
		$view->setTableId(self::$testTableId);
		$view->setFilterArray($this->buildConvertedFilter([['columnId' => 'name', 'operator' => 'is-equal', 'value' => 'Alice']]));

		$aliceRowId = self::$testRowIds[0];
		$bobRowId = self::$testRowIds[1];

		$this->assertSame(['u1', 'u2'], $this->mapper->filterUsersSeeingRow($aliceRowId, $view, ['u1', 'u2']));
		$this->assertSame([], $this->mapper->filterUsersSeeingRow($bobRowId, $view, ['u1', 'u2']));
		$this->assertSame([], $this->mapper->filterUsersSeeingRow($aliceRowId, $view, []));
	}

	public function testFilterUsersSeeingRowResolvesUserPlaceholderPerUser(): void {
		$this->setupRealColumnMapper(self::$testTableId);
		$this->userHelper->method('getUserDisplayName')->willReturnMap([
			['user_alice', 'Alice'],
			['user_bob', 'Bob'],
		]);

		$view = new View();
		$view->setTableId(self::$testTableId);
		$view->setFilterArray($this->buildConvertedFilter([['columnId' => 'name', 'operator' => 'is-equal', 'value' => '@my-name']]));

		$aliceRowId = self::$testRowIds[0];

		$this->assertSame(['user_alice'], $this->mapper->filterUsersSeeingRow($aliceRowId, $view, ['user_bob', 'user_alice']));
	}

	public function testFilterUsersSeeingRowFailsClosedForMissingFilterColumn(): void {
		$this->setupRealColumnMapper(self::$testTableId);

		$view = new View();
		$view->setId(99);
		$view->setTableId(self::$testTableId);
		$view->setFilterArray([[['columnId' => 999999, 'operator' => 'is-equal', 'value' => '@me']]]);

		$this->assertSame([], $this->mapper->filterUsersSeeingRow(self::$testRowIds[0], $view, ['u1', 'u2']));
	}

	public static function usergroupMeFilterDataProvider(): array {
		$meAsDefault = json_encode([['id' => 'test_user', 'type' => UsergroupType::USER]]);
		$groupNamedLikeMeAsDefault = json_encode([['id' => 'test_user', 'type' => UsergroupType::GROUP]]);
		return [
			'is-equal' => ['is-equal', '', ['only_me']],
			'is-not-equal' => ['is-not-equal', '', ['me_and_other', 'other', 'similar_name', 'group_named_like_me', 'me_and_group_named_like_me', 'empty']],
			'is-equal, me as default' => ['is-equal', $meAsDefault, ['only_me', 'empty']],
			'is-not-equal, me as default' => ['is-not-equal', $meAsDefault, ['me_and_other', 'other', 'similar_name', 'group_named_like_me', 'me_and_group_named_like_me']],
			'is-equal, group named like me as default' => ['is-equal', $groupNamedLikeMeAsDefault, ['only_me']],
		];
	}

	#[DataProvider('usergroupMeFilterDataProvider')]
	public function testUsergroupFilterWithMePlaceholder(string $operator, string $usergroupDefault, array $expectedRows): void {
		$tableId = $this->createTestTable()['id'];
		$columnId = $this->createTestColumn($tableId, ['type' => Column::TYPE_USERGROUP, 'usergroup_default' => $usergroupDefault])['id'];
		$cellsByRow = [
			'only_me' => [['test_user', UsergroupType::USER]],
			'me_and_other' => [['test_user', UsergroupType::USER], ['user_bob', UsergroupType::USER]],
			'other' => [['user_bob', UsergroupType::USER]],
			'similar_name' => [['test_user2', UsergroupType::USER]],
			'group_named_like_me' => [['test_user', UsergroupType::GROUP]],
			'me_and_group_named_like_me' => [['test_user', UsergroupType::USER], ['test_user', UsergroupType::GROUP]],
			'empty' => [],
		];
		$insertCell = $this->connection->getQueryBuilder();
		$insertCell->insert('tables_row_cells_usergroup')
			->setValue('row_id', $insertCell->createParameter('rowId'))
			->setValue('column_id', $insertCell->createNamedParameter($columnId, IQueryBuilder::PARAM_INT))
			->setValue('value', $insertCell->createParameter('value'))
			->setValue('value_type', $insertCell->createParameter('valueType'))
			->setValue('last_edit_at', $insertCell->createNamedParameter(date('Y-m-d H:i:s')))
			->setValue('last_edit_by', $insertCell->createNamedParameter('user1'));
		$rowIdents = [];
		foreach ($cellsByRow as $rowIdent => $cells) {
			$rowId = $this->createTestRow($tableId)['id'];
			$rowIdents[$rowId] = $rowIdent;
			foreach ($cells as [$value, $valueType]) {
				$insertCell->setParameter('rowId', $rowId, IQueryBuilder::PARAM_INT)
					->setParameter('value', $value)
					->setParameter('valueType', $valueType, IQueryBuilder::PARAM_INT)
					->executeStatement();
			}
		}
		$this->setupRealColumnMapper($tableId);
		$filter = [[['columnId' => $columnId, 'operator' => $operator, 'value' => '@me']]];

		$rows = $this->mapper->findAll([$columnId], $tableId, null, null, $filter, null, 'test_user');
		$this->assertEqualsCanonicalizing($expectedRows, array_map(fn ($row) => $rowIdents[$row->getId()], $rows));

		$view = new View();
		$view->setTableId($tableId);
		$view->setFilterArray($filter);
		$rowsInView = array_filter(
			array_keys($rowIdents),
			fn (int $rowId) => $this->mapper->isRowInViewPresent($rowId, $view, 'test_user'),
		);
		$this->assertEqualsCanonicalizing($expectedRows, array_map(fn (int $rowId) => $rowIdents[$rowId], $rowsInView));
	}

	public static function usergroupLiteralFilterDataProvider(): array {
		$aliceAsDefault = json_encode([['id' => 'alice', 'type' => UsergroupType::USER]]);
		$groupAliceAsDefault = json_encode([['id' => 'alice', 'type' => UsergroupType::GROUP]]);
		$aliceAndBobAsDefault = json_encode([['id' => 'alice', 'type' => UsergroupType::USER], ['id' => 'bob', 'type' => UsergroupType::USER]]);
		$all = ['only_alice', 'alice_and_bob', 'group_alice', 'team_alice', 'user_and_group_alice', 'bob', 'similar_name', 'empty'];
		$equal = ['only_alice', 'group_alice', 'team_alice'];
		$holdsAlice = ['only_alice', 'alice_and_bob', 'group_alice', 'team_alice', 'user_and_group_alice'];
		return [
			'is-equal' => ['is-equal', '', $equal],
			'is-not-equal' => ['is-not-equal', '', array_values(array_diff($all, $equal))],
			'is-equal, alice as default' => ['is-equal', $aliceAsDefault, [...$equal, 'empty']],
			'is-not-equal, alice as default' => ['is-not-equal', $aliceAsDefault, array_values(array_diff($all, [...$equal, 'empty']))],
			'is-equal, group alice as default' => ['is-equal', $groupAliceAsDefault, [...$equal, 'empty']],
			'is-equal, alice and bob as default' => ['is-equal', $aliceAndBobAsDefault, $equal],
			'is-not-equal, alice and bob as default' => ['is-not-equal', $aliceAndBobAsDefault, array_values(array_diff($all, $equal))],
			'does-not-contain' => ['does-not-contain', '', ['bob', 'empty']],
			'does-not-contain, alice as default' => ['does-not-contain', $aliceAsDefault, ['bob']],
			'does-not-contain, alice and bob as default' => ['does-not-contain', $aliceAndBobAsDefault, ['bob']],
			'contains-item' => ['contains-item', '', $holdsAlice],
			'contains-item, alice as default' => ['contains-item', $aliceAsDefault, [...$holdsAlice, 'empty']],
			'contains-item, group alice as default' => ['contains-item', $groupAliceAsDefault, [...$holdsAlice, 'empty']],
			'contains-item, alice and bob as default' => ['contains-item', $aliceAndBobAsDefault, [...$holdsAlice, 'empty']],
		];
	}

	/**
	 * A request filter (literal) on a usergroup column compares values: is-equal matches a
	 * cell holding exactly one entry with that value, whether a user, a group or a team;
	 * contains-item a cell with any entry with that value; does-not-contain a cell without
	 * an entry containing the value. A row without a cell counts as the column default.
	 */
	#[DataProvider('usergroupLiteralFilterDataProvider')]
	public function testUsergroupLiteralEqualityFilter(string $operator, string $usergroupDefault, array $expectedRows): void {
		[$tableId, $columnId, $rowIdents] = $this->createUsergroupRows($usergroupDefault, [
			'only_alice' => [['alice', UsergroupType::USER]],
			'alice_and_bob' => [['alice', UsergroupType::USER], ['bob', UsergroupType::USER]],
			'group_alice' => [['alice', UsergroupType::GROUP]],
			'team_alice' => [['alice', UsergroupType::CIRCLE]],
			'user_and_group_alice' => [['alice', UsergroupType::USER], ['alice', UsergroupType::GROUP]],
			'bob' => [['bob', UsergroupType::USER]],
			'similar_name' => [['alice2', UsergroupType::USER]],
			'empty' => [],
		]);
		$filter = [[['columnId' => $columnId, 'operator' => $operator, 'value' => 'alice', 'literal' => true]]];

		$rows = $this->mapper->findAll([$columnId], $tableId, null, null, $filter, null, 'test_user');
		$this->assertEqualsCanonicalizing($expectedRows, array_map(fn ($row) => $rowIdents[$row->getId()], $rows));
		$this->assertSame(count($expectedRows), $this->mapper->countRows($tableId, [$columnId], $filter, 'test_user'));
	}

	public static function linkFilterDataProvider(): array {
		$all = ['example', 'nextcloud', 'plain', 'empty'];
		return [
			'is-equal url' => ['is-equal', 'https://example.com', ['example']],
			'is-equal title' => ['is-equal', 'Example site', ['example']],
			'is-equal plain url' => ['is-equal', 'https://plain.org', ['plain']],
			'is-equal json key' => ['is-equal', 'url', []],
			'is-not-equal url' => ['is-not-equal', 'https://example.com', ['nextcloud', 'plain']],
			'begins-with' => ['begins-with', 'https', ['example', 'nextcloud', 'plain']],
			'begins-with title' => ['begins-with', 'example', ['example']],
			'ends-with' => ['ends-with', '.com', ['example']],
			'ends-with plain url' => ['ends-with', '.org', ['plain']],
			'contains' => ['contains', 'EXAMPLE', ['example', 'nextcloud']],
			'contains json key' => ['contains', 'providerId', []],
			'contains title' => ['contains', 'files', ['nextcloud']],
			'does-not-contain' => ['does-not-contain', 'example', ['plain', 'empty']],
			'does-not-contain json key' => ['does-not-contain', 'title', $all],
		];
	}

	/**
	 * A filter on a link column compares the link's title and URL, not the stored JSON. A
	 * plain URL, as older versions stored it, is compared as a whole.
	 */
	#[DataProvider('linkFilterDataProvider')]
	public function testLinkFilter(string $operator, string $value, array $expectedRows): void {
		$tableId = $this->createTestTable()['id'];
		$columnId = $this->createTestColumn($tableId, ['subtype' => 'link'])['id'];
		$cellsByRow = [
			'example' => '{"title":"Example site","value":"https:\\/\\/example.com","providerId":"url"}',
			'nextcloud' => '{"value":"https://cloud.example.org/f/1","title":"files of nextcloud","providerId":"files"}',
			'plain' => 'https://plain.org',
			'empty' => null,
		];
		$rowIdents = [];
		foreach ($cellsByRow as $rowIdent => $cellValue) {
			$rowId = $this->createTestRow($tableId)['id'];
			$rowIdents[$rowId] = $rowIdent;
			if ($cellValue !== null) {
				$insertCell = $this->connection->getQueryBuilder();
				$insertCell->insert('tables_row_cells_text')
					->setValue('row_id', $insertCell->createNamedParameter($rowId, IQueryBuilder::PARAM_INT))
					->setValue('column_id', $insertCell->createNamedParameter($columnId, IQueryBuilder::PARAM_INT))
					->setValue('value', $insertCell->createNamedParameter($cellValue))
					->setValue('last_edit_at', $insertCell->createNamedParameter(date('Y-m-d H:i:s')))
					->setValue('last_edit_by', $insertCell->createNamedParameter('user1'))
					->executeStatement();
			}
		}
		$this->setupRealColumnMapper($tableId);
		$filter = [[['columnId' => $columnId, 'operator' => $operator, 'value' => $value, 'literal' => true]]];

		$rows = $this->mapper->findAll([$columnId], $tableId, null, null, $filter, null, 'test_user');
		$this->assertEqualsCanonicalizing($expectedRows, array_map(fn ($row) => $rowIdents[$row->getId()], $rows));
		$this->assertSame(count($expectedRows), $this->mapper->countRows($tableId, [$columnId], $filter, 'test_user'));
	}

	/**
	 * @param array<string, list<array{string, int}>> $cellsByRow entries (value, value type) per row ident
	 * @return array{int, int, array<int, string>} the table id, the column id and the row idents by row id
	 */
	private function createUsergroupRows(string $usergroupDefault, array $cellsByRow): array {
		$tableId = $this->createTestTable()['id'];
		$columnId = $this->createTestColumn($tableId, ['type' => Column::TYPE_USERGROUP, 'usergroup_default' => $usergroupDefault])['id'];
		$insertCell = $this->connection->getQueryBuilder();
		$insertCell->insert('tables_row_cells_usergroup')
			->setValue('row_id', $insertCell->createParameter('rowId'))
			->setValue('column_id', $insertCell->createNamedParameter($columnId, IQueryBuilder::PARAM_INT))
			->setValue('value', $insertCell->createParameter('value'))
			->setValue('value_type', $insertCell->createParameter('valueType'))
			->setValue('last_edit_at', $insertCell->createNamedParameter(date('Y-m-d H:i:s')))
			->setValue('last_edit_by', $insertCell->createNamedParameter('user1'));
		$rowIdents = [];
		foreach ($cellsByRow as $rowIdent => $cells) {
			$rowId = $this->createTestRow($tableId)['id'];
			$rowIdents[$rowId] = $rowIdent;
			foreach ($cells as [$value, $valueType]) {
				$insertCell->setParameter('rowId', $rowId, IQueryBuilder::PARAM_INT)
					->setParameter('value', $value)
					->setParameter('valueType', $valueType, IQueryBuilder::PARAM_INT)
					->executeStatement();
			}
		}
		$this->setupRealColumnMapper($tableId);
		return [$tableId, $columnId, $rowIdents];
	}

	public function testCountRowsForTables(): void {
		$this->assertSame([], $this->mapper->countRowsForTables([]), 'Empty input should return an empty map');

		$counts = $this->mapper->countRowsForTables([self::$testTableId, 999999]);
		$this->assertSame(5, $counts[self::$testTableId] ?? 0, 'Batch count should match the table row count');
		$this->assertArrayNotHasKey(999999, $counts, 'Tables without rows should be absent from the map');
	}
}
