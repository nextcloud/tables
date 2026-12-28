<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use DateTime;
use DateTimeImmutable;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\Server;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Row2Mapper {
	use TTransactional;

	public function __construct(
		private ?string $userId,
		private IDBConnection $db,
		private LoggerInterface $logger,
		protected UserHelper $userHelper,
		private RowSleeveMapper $rowSleeveMapper,
		private ColumnsHelper $columnsHelper,
		protected ColumnMapper $columnMapper,
	) {
	}

	public function importSleeve(RowSleeve $sleeve, ?string $archivedUuid): RowSleeve {
		return $this->rowSleeveMapper->insertImported($sleeve, $archivedUuid);
	}

	/**
	 * Deletes the row, its cells and the relation cells of other rows that point at it.
	 *
	 * @param Row2 $row
	 * @return Row2
	 * @throws Exception
	 */
	public function delete(Row2 $row): Row2 {
		$this->db->beginTransaction();
		try {
			foreach ($this->columnsHelper->columns as $columnType) {
				$this->getCellMapperFromType($columnType)->deleteAllForRow($row->getId());
			}
			$this->getRelationCellMapper()->deleteAllPointingToRow($row->getId());
			$this->rowSleeveMapper->deleteById($row->getId());
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new Exception(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		return $row;
	}

	/**
	 * @throws InternalError
	 */
	private function getRelationCellMapper(): RowCellRelationMapper {
		$cellMapper = $this->getCellMapperFromType(Column::TYPE_RELATION);
		if (!$cellMapper instanceof RowCellRelationMapper) {
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': no relation cell mapper');
		}
		return $cellMapper;
	}

	/**
	 * @param int $id
	 * @param Column[] $columns
	 * @return Row2
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function find(int $id, array $columns): Row2 {
		$columnIdsArray = array_map(fn (Column $column) => $column->getId(), $columns);
		$rows = $this->getRows([$id], $columnIdsArray);

		if (count($rows) === 1) {
			return $rows[0];
		}

		if (count($rows) === 0) {
			$e = new Exception('Wanted row not found.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$e = new Exception('Too many results for one wanted row.');
		$this->logger->error($e->getMessage(), ['exception' => $e]);
		throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
	}

	/**
	 * A row with its metadata and without values, for a row read without columns.
	 *
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findWithoutValues(int $id): Row2 {
		try {
			return $this->rowFromSleeve($this->rowSleeveMapper->find($id));
		} catch (DoesNotExistException) {
			throw new NotFoundError('Row not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @throws InternalError
	 */
	public function findNextId(int $offsetId = -1): ?int {
		try {
			$rowSleeve = $this->rowSleeveMapper->findNext($offsetId);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException) {
			return null;
		}
		return $rowSleeve->getId();
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTableIdForRow(int $rowId): ?int {
		$rowSleeve = $this->rowSleeveMapper->find($rowId);
		return $rowSleeve->getTableId();
	}

	public function setUserId(string $userId): void {
		$this->userId = $userId;
	}

	/**
	 * @param array|null $search a list of OR groups the rows have to match as well as the filter
	 * @return int[]
	 * @throws InternalError
	 */
	private function getWantedRowIds(string $userId, int $tableId, ?array $filter = null, ?array $sort = null, ?int $limit = null, ?int $offset = null, ?array $search = null, ?int $viewId = null): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));

		if ($filter) {
			$this->addFilterToQuery($qb, $filter, $userId, $viewId);
		}
		if ($search) {
			$this->addFilterToQuery($qb, $search, $userId, null);
		}

		$this->addSortQueryForMultipleSleeveFinder($qb, 'sleeves', $sort);
		// Tie-breaker: without a total order the database may return rows in a
		// different order for every LIMIT/OFFSET, so pages overlap and skip rows.
		$qb->addOrderBy('sleeves.id', 'ASC');

		$qb->groupBy('sleeves.id');

		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}
		if ($offset !== null) {
			$qb->setFirstResult($offset);
		}

		try {
			$result = $this->db->executeQuery($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), );
		}

		return array_map(fn (array $item) => $item['id'], $result->fetchAllAssociative());
	}

	/**
	 * @param int[] $showColumnIds
	 * @param int $tableId
	 * @param int|null $limit
	 * @param int|null $offset
	 * @param array|null $filter
	 * @param array|null $sort
	 * @param string|null $userId
	 * @param int|null $viewId
	 * @param array|null $search a list of OR groups the rows have to match as well as the filter
	 * @return Row2[]
	 * @throws InternalError
	 */
	public function findAll(array $showColumnIds, int $tableId, ?int $limit = null, ?int $offset = null, ?array $filter = null, ?array $sort = null, ?string $userId = null, ?int $viewId = null, ?array $search = null): array {
		try {
			$this->columnMapper->preloadColumns($showColumnIds, [...($filter ?? []), ...($search ?? [])], $sort);

			$wantedRowIdsArray = $this->getWantedRowIds($userId, $tableId, $filter, $sort, $limit, $offset, $search, $viewId);

			// Get rows without SQL sorting
			$rows = $this->getRows($wantedRowIdsArray, $showColumnIds);

			// Sort rows in PHP to preserve the order from getWantedRowIds
			return $this->sortRowsByIds($rows, $wantedRowIdsArray);
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * The rows of a table that match a filter, in the order of the sort, with their
	 * metadata and without values. Unlike findAll(), this also finds the rows when there
	 * are no columns to load.
	 *
	 * @param array|null $filter a list of OR groups, each a list of filters that must all match
	 * @param array|null $sort
	 * @param array|null $search a list of OR groups the rows have to match as well as the filter
	 * @param int|null $viewId the view the filter belongs to, to log an invalid stored filter
	 * @return Row2[]
	 * @throws InternalError
	 */
	public function findAllWithoutValues(int $tableId, string $userId, ?int $limit = null, ?int $offset = null, ?array $filter = null, ?array $sort = null, ?array $search = null, ?int $viewId = null): array {
		try {
			$this->columnMapper->preloadColumns([], [...($filter ?? []), ...($search ?? [])], $sort);
			$wantedRowIds = $this->getWantedRowIds($userId, $tableId, $filter, $sort, $limit, $offset, $search, $viewId);

			$rows = [];
			foreach (array_chunk($wantedRowIds, Application::MAX_IN_PARAMETERS) as $rowIdChunk) {
				foreach ($this->rowSleeveMapper->findMultiple($rowIdChunk) as $sleeve) {
					$rows[] = $this->rowFromSleeve($sleeve);
				}
			}
			return $this->sortRowsByIds($rows, $wantedRowIds);
		} catch (DoesNotExistException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param array $rowIds
	 * @param array $columnIds
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function getRows(array $rowIds, array $columnIds): array {
		if (empty($rowIds) || empty($columnIds)) {
			return [];
		}

		$allRows = [];
		foreach (array_chunk($rowIds, Application::MAX_IN_PARAMETERS) as $rowIdChunk) {
			$allRows[] = $this->getRowsChunk($rowIdChunk, $columnIds);
		}
		return array_merge(...$allRows);
	}

	/**
	 * @param array $rowIds
	 * @param array $columnIds
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function getRowsChunk(array $rowIds, array $columnIds): array {
		$qb = $this->db->getQueryBuilder();

		$qbSqlForColumnTypes = null;
		foreach ($this->columnsHelper->columns as $columnType) {
			$qbTmp = $this->db->getQueryBuilder();
			$qbTmp->select('row_id', 'column_id', 'last_edit_at', 'last_edit_by')
				->selectAlias($qb->expr()->castColumn('value', IQueryBuilder::PARAM_STR), 'value');

			// This is not ideal but I cannot think of a good way to abstract this away into the mapper right now
			// Ideally we dynamically construct this query depending on what additional selects the column type requires
			// however the union requires us to match the exact number of selects for each column type
			if ($columnType === Column::TYPE_USERGROUP) {
				$qbTmp->selectAlias($qb->expr()->castColumn('value_type', IQueryBuilder::PARAM_STR), 'value_type');
			} else {
				$qbTmp->selectAlias($qbTmp->createFunction('NULL'), 'value_type');
			}

			$qbTmp
				->from('tables_row_cells_' . $columnType)
				->where($qb->expr()->in('column_id', $qb->createNamedParameter($columnIds, IQueryBuilder::PARAM_INT_ARRAY, ':columnIds')))
				->andWhere($qb->expr()->in('row_id', $qb->createNamedParameter($rowIds, IQueryBuilder::PARAM_INT_ARRAY, ':rowsIds')));

			if ($qbSqlForColumnTypes) {
				$qbSqlForColumnTypes .= ' UNION ALL ' . $qbTmp->getSQL() . ' ';
			} else {
				$qbSqlForColumnTypes = '(' . $qbTmp->getSQL();
			}
		}
		$qbSqlForColumnTypes .= ')';

		$qb->select('row_id', 'column_id', 'created_by', 'created_at', 't1.last_edit_by', 't1.last_edit_at', 'value', 'table_id')
			// Also should be more generic (see above)
			->addSelect('value_type')
			->from($qb->createFunction($qbSqlForColumnTypes), 't1')
			->innerJoin('t1', 'tables_row_sleeves', 'rs', 'rs.id = t1.row_id');

		try {
			$result = $qb->executeQuery();
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), );
		}

		try {
			$sleeves = $this->rowSleeveMapper->findMultiple($rowIds);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		return $this->parseEntities($result, $sleeves);
	}

	/**
	 * @throws InternalError
	 */
	private function addFilterToQuery(IQueryBuilder $qb, array $filters, string $userId, ?int $viewId, ?int $rowId = null): void {
		// A malformed stored filter must never broaden access to a shared view.
		if (!ColumnsHelper::areFilterValuesValid($filters)) {
			if ($viewId !== null) {
				$this->logger->warning('View {viewId} has an invalid filter and will return no rows', ['viewId' => $viewId]);
			}
			$qb->andWhere('1 = 0');
			return;
		}

		// TODO move this into service
		$this->replacePlaceholderValues($filters, $userId);

		if (count($filters) > 0) {
			$rowIdParameter = $rowId !== null ? $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT) : null;
			$qb->andWhere(
				$qb->expr()->orX(
					...$this->getFilterGroups($qb, $filters, $rowIdParameter)
				)
			);
		}
	}

	/**
	 * This method is passed to RowSleeveMapper::findMultiple() when the rows need sorting. The RowSleeveMapper does not have
	 * knowledge about the column information, as they reside in this class, and the mapper is called from here.
	 *
	 * @throws InternalError
	 */
	private function addSortQueryForMultipleSleeveFinder(IQueryBuilder $qb, string $sleevesAlias, ?array $sort): void {
		if ($sort === null) {
			return;
		}

		$i = 1;
		foreach ($sort as $sortData) {
			if (!in_array($sortData['mode'], ['ASC', 'DESC'])) {
				continue;
			}
			try {
				$column = $sortData['columnId'] > 0 ? $this->columnMapper->find($sortData['columnId']) : null;
			} catch (DoesNotExistException) {
				$this->logger->debug('No column found to build filter with for id ' . $sortData['columnId']);
				continue;
			}

			// if is normal column
			if ($sortData['columnId'] >= 0) {
				$valueTable = 'tables_row_cells_' . $column->getType();
				$alias = 'sort' . $i;
				$qb->leftJoin($sleevesAlias, $valueTable, $alias,
					$qb->expr()->andX(
						$qb->expr()->eq($sleevesAlias . '.id', $alias . '.row_id'),
						$qb->expr()->eq($alias . '.column_id', $qb->createNamedParameter($sortData['columnId']))
					)
				);
				$qb->addOrderBy($qb->func()->max($alias . '.value'), $sortData['mode']);
			} elseif (Column::isValidMetaTypeId($sortData['columnId'])) {
				$fieldName = match ($sortData['columnId']) {
					Column::TYPE_META_ID => 'id',
					Column::TYPE_META_CREATED_BY => 'created_by',
					Column::TYPE_META_CREATED_AT => 'created_at',
					Column::TYPE_META_UPDATED_BY => 'last_edit_by',
					Column::TYPE_META_UPDATED_AT => 'last_edit_at',
					default => null,
				};

				if ($fieldName === null) {
					// Can happen, when–
					// … a new meta column was introduced, but not considered here
					// … a meta column was removed and existing sort rules are not being adapted
					// those case are being ignored, but would require developer attention
					$this->logger->error('No meta column (ID: {columnId}) found for sorting id', [
						'columnId' => $sortData['columnId'],
					]);
					continue;
				}

				$qb->addOrderBy($qb->func()->max($sleevesAlias . '.' . $fieldName), $sortData['mode']);
			}
			$i++;
		}
	}

	/**
	 * Resolves the placeholders (@me, @selection-id-…) of view filters. A filter marked
	 * literal, from a request or a search, compares its value as given.
	 */
	private function replacePlaceholderValues(array &$filters, string $userId): void {
		foreach ($filters as &$filterGroup) {
			foreach ($filterGroup as &$filter) {
				if (is_array($filter['value']) || ($filter['literal'] ?? false)) {
					continue;
				}
				if (str_starts_with((string)$filter['value'], '@')) {
					$columnId = (int)($filter['columnId'] ?? 0);
					$column = $columnId > 0 ? $this->columnMapper->find($columnId) : null;
					$filter['value'] = $this->columnsHelper->resolveSearchValue($filter['value'], $userId, $column);
				}
			}
		}
	}

	/**
	 * @throws InternalError
	 */
	private function getFilterGroups(IQueryBuilder $qb, array $filters, ?IParameter $rowIdParameter = null): array {
		$filterGroups = [];
		foreach ($filters as $filterGroup) {
			$filterGroups[] = $qb->expr()->andX(...$this->getFilter($qb, $filterGroup, $rowIdParameter));
		}
		return $filterGroups;
	}

	/**
	 * @throws InternalError
	 */
	private function getFilter(IQueryBuilder $qb, array $filterGroup, ?IParameter $rowIdParameter = null): array {
		$filterExpressions = [];
		foreach ($filterGroup as $filter) {
			$columnId = $filter['columnId'];
			try {
				$column = $columnId > 0 ? $this->columnMapper->find($columnId) : null;
			} catch (DoesNotExistException) {
				$column = null;
			}
			// Fail if the filter is for a column that is not in the list and no meta column
			if ($column === null && $columnId > 0) {
				throw new InternalError('No column found to build filter with for id ' . $columnId);
			}

			// if is normal column
			if ($columnId >= 0) {
				$sql = $qb->expr()->in(
					'sleeves.id',
					$qb->createFunction($this->getFilterExpression($qb, $column, $filter['operator'], $filter['value'], $rowIdParameter, $filter['literal'] ?? false)->getSQL())
				);

				// if is meta data column
			} elseif ($columnId < 0) {
				$sql = $qb->expr()->in(
					'sleeves.id',
					$qb->createFunction($this->getMetaFilterExpression($qb, $columnId, $filter['operator'], $filter['value'], $rowIdParameter)->getSQL())
				);

				// if column id is unknown
			} else {
				$e = new Exception('Needed column (' . $columnId . ') not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			$filterExpressions[] = $sql;
		}
		return $filterExpressions;
	}

	/**
	 * @param bool $literal whether the filter compares its value as given (a request
	 *                      filter) rather than a resolved view filter placeholder
	 * @throws InternalError
	 */
	private function getFilterExpression(IQueryBuilder $qb, Column $column, string $operator, string|array $value, ?IParameter $rowIdParameter = null, bool $literal = false): IQueryBuilder {
		$paramType = $this->getColumnDbParamType($column);
		try {
			$value = $this->getCellMapper($column)->filterValueToQueryParam($column, $value);
		} catch (DoesNotExistException $e) {
			$this->logger->error('Cannot filter, because the column does not exist', ['exception' => $e]);
			throw new InternalError(static::class . '::' . __FUNCTION__ . ': Cannot filter, because the column does not exist');
		}

		// We try to match the requested value against the default before building the query
		// so we know if we shall include rows that have no entry in the column_TYPE tables upfront
		$defaultValue = $this->getFormattedDefaultValue($column);

		// The usergroup "is (not) equal" check reads the cells in its own subqueries
		$isUsergroupEqualityFilter = is_array($value)
			&& $column->getType() === Column::TYPE_USERGROUP
			&& in_array($operator, ['is-equal', 'is-not-equal'], true);
		$isLiteralUsergroupEqualityFilter = $literal
			&& !is_array($value)
			&& $column->getType() === Column::TYPE_USERGROUP
			&& in_array($operator, ['is-equal', 'is-not-equal'], true);
		$isLink = $column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK;

		$qb2 = $this->db->getQueryBuilder();
		$qb2->selectAlias('sl.id', 'row_id')
			->from('tables_row_sleeves', 'sl');
		if (!$isUsergroupEqualityFilter && !$isLiteralUsergroupEqualityFilter) {
			$qb2->leftJoin('sl', 'tables_row_cells_' . $column->getType(), 'v', $qb->expr()->andX(
				$qb->expr()->eq('sl.id', 'v.row_id'),
				$qb->expr()->eq('v.column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)),
			));
		}
		$qb2->where(
			$qb->expr()->eq('sl.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT))
		);
		if ($rowIdParameter !== null) {
			$qb2->andWhere($qb->expr()->eq('sl.id', $rowIdParameter));
		}

		switch ($operator) {
			case 'begins-with':
				$includeDefault = str_starts_with((string)($defaultValue ?? ''), (string)$value);
				$parameter = $qb->createNamedParameter($this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'ends-with':
				$includeDefault = str_ends_with((string)($defaultValue ?? ''), (string)$value);
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value), $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'contains':
				$filterExpressions = [];
				if (is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					$filterExpressions[] = $qb2->expr()->andX(
						$qb->expr()->eq('value', $qb->createNamedParameter($value[UsergroupType::USER])),
						$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT))
					);
					if (!empty($value[UsergroupType::GROUP])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::GROUP], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::GROUP, IQueryBuilder::PARAM_INT))
						);
					}
					if (!empty($value[UsergroupType::CIRCLE])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::CIRCLE], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::CIRCLE, IQueryBuilder::PARAM_INT))
						);
					}
					$filterExpression = $qb2->expr()->orX(...$filterExpressions);
					$includeDefault = false;

					break;
				}

				$includeDefault = str_contains((string)($defaultValue ?? ''), (string)$value);
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ',%')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ']%')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ',%'))
					);
					break;
				}
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'contains-item':
				$filterItems = $value;
				if (!is_array($filterItems)) {
					$filterItems = json_decode((string)$filterItems, true) ?? null;
					if (is_string($filterItems)) {
						$filterItems = json_decode($filterItems, true) ?? null;
					}
					if (!is_array($filterItems) || $filterItems === []) {
						$filterItems = [(string)$value];
					}
				}

				// The value may be a list of option objects (e.g. from the UI)
				// or a list of plain ids. Make sure we work with the option ids.
				$filterItems = array_map(static function ($filterItem) {
					if (is_array($filterItem) && isset($filterItem['id'])) {
						return (string)$filterItem['id'];
					}
					if (is_object($filterItem) && isset($filterItem->id)) {
						return (string)$filterItem->id;
					}
					return (string)$filterItem;
				}, $filterItems);

				$filterExpressions = [];
				$includeDefault = false;
				foreach ($filterItems as $filterItem) {
					if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
						$filterItem = str_replace(['"', '\''], '', $filterItem);
						$filterExpressions[] = $qb2->expr()->orX(
							$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($filterItem) . ']')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($filterItem) . ',%')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($filterItem) . ']%')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($filterItem) . ',%'))
						);
						$includeDefault = $includeDefault || str_contains((string)($defaultValue ?? ''), $filterItem);
					} elseif ($column->getType() === Column::TYPE_USERGROUP) {
						$filterExpressions[] = $qb->expr()->eq('value', $qb->createNamedParameter($filterItem, $paramType));
						$includeDefault = $includeDefault || in_array($filterItem, $this->getUsergroupDefaultIds($column), true);
					} else {
						$filterExpressions[] = $qb->expr()->eq('value', $qb->createNamedParameter($filterItem, $paramType));
						$includeDefault = $includeDefault || ((string)($defaultValue ?? '') === (string)$filterItem);
					}
				}
				$filterExpression = $qb2->expr()->orX(...$filterExpressions);
				break;
			case 'does-not-contain':
				if (is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					$filterExpressions = [];
					$filterExpressions[] = $qb2->expr()->andX(
						$qb->expr()->eq('value', $qb->createNamedParameter($value[UsergroupType::USER])),
						$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT))
					);
					if (!empty($value[UsergroupType::GROUP])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::GROUP], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::GROUP, IQueryBuilder::PARAM_INT))
						);
					}
					if (!empty($value[UsergroupType::CIRCLE])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::CIRCLE], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::CIRCLE, IQueryBuilder::PARAM_INT))
						);
					}

					$qb2->andWhere($qb2->expr()->orX(...$filterExpressions));

					$emptyRowsQuery = $this->db->getQueryBuilder()
						->selectAlias('sl3.id', 'row_id')
						->from('tables_row_sleeves', 'sl3')
						->where(
							$qb->expr()->eq('sl3.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT))
						)
						->andWhere(
							$qb->expr()->notIn('sl3.id', $qb->createFunction($qb2->getSQL()))
						);
					if ($rowIdParameter !== null) {
						$emptyRowsQuery->andWhere($qb->expr()->eq('sl3.id', $rowIdParameter));
					}
					return $emptyRowsQuery;
				}
				if ($literal && !is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					return $this->getUsergroupDoesNotContainQuery($qb, $column, (string)$value, $rowIdParameter);
				}
				$includeDefault = !str_contains((string)($defaultValue ?? ''), (string)$value);
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb2->expr()->andX(
						$this->notILike($qb, 'value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ',%')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ']%')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ',%'))
					);
					break;
				}
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMismatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $this->notILike($qb, 'value', $parameter);
				break;
			case 'is-equal':
				if ($isLiteralUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = $this->getUsergroupIsOnlyValueExpression($qb, $column, (string)$value);
					break;
				}
				if ($isUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = $this->getUsergroupIsOnlyUserExpression($qb, $column, $value[UsergroupType::USER]);
					break;
				}
				$includeDefault = $defaultValue === $value;
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb->expr()->eq('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']', $paramType));
					break;
				}
				$parameter = $qb->createNamedParameter($value, $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->eq($part, $parameter))
					: $qb->expr()->eq('value', $parameter);
				break;
			case 'is-not-equal':
				if ($isLiteralUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = 'NOT (' . $this->getUsergroupIsOnlyValueExpression($qb, $column, (string)$value) . ')';
					break;
				}
				if ($isUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = 'NOT (' . $this->getUsergroupIsOnlyUserExpression($qb, $column, $value[UsergroupType::USER]) . ')';
					break;
				}
				$includeDefault = $defaultValue === $value;
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb->expr()->neq('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']', $paramType));
					break;
				}
				$parameter = $qb->createNamedParameter($value, $paramType);
				$filterExpression = $isLink
					? $this->getLinkMismatchExpression($qb, static fn ($part): string => $qb->expr()->eq($part, $parameter))
					: $qb->expr()->neq('value', $parameter);
				break;
			case 'is-greater-than':
				$includeDefault = $column->getNumberDefault() > (float)$value;
				$filterExpression = $qb->expr()->gt('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-greater-than-or-equal':
				$includeDefault = $column->getNumberDefault() >= (float)$value;
				$filterExpression = $qb->expr()->gte('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-lower-than':
				$includeDefault = $column->getNumberDefault() < (float)$value;
				$filterExpression = $qb->expr()->lt('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-lower-than-or-equal':
				$includeDefault = $column->getNumberDefault() <= (float)$value;
				$filterExpression = $qb->expr()->lte('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-empty':
				$includeDefault = empty($defaultValue);
				if ($column->getType() === Column::TYPE_TEXT) {
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->isNull('value'),
						$qb->expr()->eq('value', $qb->createNamedParameter('', $paramType))
					);
				} elseif ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->isNull('value'),
						$qb->expr()->eq('value', $qb->createNamedParameter('[]', $paramType))
					);
				} else {
					$filterExpression = $qb->expr()->isNull('value');
				}
				break;
			case 'is-not-empty':
				$includeDefault = !empty($defaultValue);
				if ($column->getType() === Column::TYPE_TEXT) {
					$filterExpression = $qb2->expr()->andX(
						$qb->expr()->isNotNull('value'),
						$qb->expr()->neq('value', $qb->createNamedParameter('', $paramType))
					);
				} elseif ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$filterExpression = $qb2->expr()->andX(
						$qb->expr()->isNotNull('value'),
						$qb->expr()->neq('value', $qb->createNamedParameter('[]', $paramType))
					);
				} else {
					$filterExpression = $qb->expr()->isNotNull('value');
				}
				break;
			default:
				throw new InternalError('Operator ' . $operator . ' is not supported.');
		}

		return $qb2->andWhere(
			$qb->expr()->orX(
				...array_values(array_filter([
					$filterExpression,
					$includeDefault ? $qb->expr()->isNull('value') : null
				])),
			),
		);
	}

	/**
	 * Matches a row (`sl.id`) whose usergroup cell holds the given user and nothing
	 * else, as the client-side "is equal" filter does. A row without a stored cell
	 * matches when the column default is that user alone.
	 *
	 * The subqueries are correlated with the row so they use the (column_id, row_id)
	 * index; PostgreSQL cannot turn a NOT IN over all cells of the column into an anti-join.
	 */
	private function getUsergroupIsOnlyUserExpression(IQueryBuilder $qb, Column $column, string $userId): string {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);
		$userIdParameter = $qb->createNamedParameter($userId);
		$userTypeParameter = $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT);

		$otherEntriesQuery = $this->db->getQueryBuilder()
			->select('ugo.row_id')
			->from('tables_row_cells_usergroup', 'ugo')
			->where($qb->expr()->eq('ugo.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugo.row_id', 'sl.id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->neq('ugo.value', $userIdParameter),
				$qb->expr()->neq('ugo.value_type', $userTypeParameter),
			));
		$hasNoOtherEntry = 'NOT EXISTS (' . $otherEntriesQuery->getSQL() . ')';

		$default = $column->getUsergroupDefaultArray();
		$isDefaultOnlyUser = count($default) === 1
			&& ($default[0]['id'] ?? null) === $userId
			&& ($default[0]['type'] ?? null) === UsergroupType::USER;
		if ($isDefaultOnlyUser) {
			return $hasNoOtherEntry;
		}

		$userEntryQuery = $this->db->getQueryBuilder()
			->select('ugu.row_id')
			->from('tables_row_cells_usergroup', 'ugu')
			->where($qb->expr()->eq('ugu.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugu.row_id', 'sl.id'))
			->andWhere($qb->expr()->eq('ugu.value', $userIdParameter))
			->andWhere($qb->expr()->eq('ugu.value_type', $userTypeParameter));
		return 'EXISTS (' . $userEntryQuery->getSQL() . ') AND ' . $hasNoOtherEntry;
	}

	/**
	 * The rows of the column's table without a usergroup entry whose value contains the
	 * given text. A row without a stored cell is one of them unless an entry of the
	 * column default contains the text.
	 */
	private function getUsergroupDoesNotContainQuery(IQueryBuilder $qb, Column $column, string $value, ?IParameter $rowIdParameter): IQueryBuilder {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);
		$matchingEntryQuery = $this->db->getQueryBuilder()
			->select('ugm.row_id')
			->from('tables_row_cells_usergroup', 'ugm')
			->where($qb->expr()->eq('ugm.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugm.row_id', 'sl.id'))
			->andWhere($qb->expr()->iLike('ugm.value', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%')));

		$rowsQuery = $this->db->getQueryBuilder()
			->selectAlias('sl.id', 'row_id')
			->from('tables_row_sleeves', 'sl')
			->where($qb->expr()->eq('sl.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT)))
			->andWhere('NOT EXISTS (' . $matchingEntryQuery->getSQL() . ')');
		if ($rowIdParameter !== null) {
			$rowsQuery->andWhere($qb->expr()->eq('sl.id', $rowIdParameter));
		}

		$defaultContainsValue = array_filter(
			$this->getUsergroupDefaultIds($column),
			static fn (string $id): bool => mb_stripos($id, $value) !== false,
		) !== [];
		if ($defaultContainsValue) {
			$anyEntryQuery = $this->db->getQueryBuilder()
				->select('uga.row_id')
				->from('tables_row_cells_usergroup', 'uga')
				->where($qb->expr()->eq('uga.column_id', $columnIdParameter))
				->andWhere($qb->expr()->eq('uga.row_id', 'sl.id'));
			$rowsQuery->andWhere('EXISTS (' . $anyEntryQuery->getSQL() . ')');
		}
		return $rowsQuery;
	}

	/**
	 * @return list<string> the ids of the entries of the column default
	 */
	private function getUsergroupDefaultIds(Column $column): array {
		return array_values(array_map(
			static fn (array $entry): string => (string)($entry['id'] ?? ''),
			array_filter($column->getUsergroupDefaultArray(), is_array(...)),
		));
	}

	/**
	 * Matches a row (`sl.id`) whose usergroup cell holds exactly one entry, with the
	 * given value, whether that entry is a user, a group or a team. A row without a
	 * stored cell matches when the column default is exactly one entry with that value.
	 *
	 * Like getUsergroupIsOnlyUserExpression, the subqueries are correlated with the row
	 * so they use the (column_id, row_id) index.
	 */
	private function getUsergroupIsOnlyValueExpression(IQueryBuilder $qb, Column $column, string $value): string {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);

		$otherEntriesQuery = $this->db->getQueryBuilder()
			->select('ugo.row_id')
			->from('tables_row_cells_usergroup', 'ugo')
			->where($qb->expr()->eq('ugo.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugo.row_id', 'sl.id'))
			->andWhere($qb->expr()->neq('ugo.id', 'ugv.id'));
		$onlyEntryQuery = $this->db->getQueryBuilder()
			->select('ugv.row_id')
			->from('tables_row_cells_usergroup', 'ugv')
			->where($qb->expr()->eq('ugv.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugv.row_id', 'sl.id'))
			->andWhere($qb->expr()->eq('ugv.value', $qb->createNamedParameter($value)))
			->andWhere('NOT EXISTS (' . $otherEntriesQuery->getSQL() . ')');
		$holdsOnlyValue = 'EXISTS (' . $onlyEntryQuery->getSQL() . ')';

		$default = $column->getUsergroupDefaultArray();
		$isDefaultOnlyValue = count($default) === 1 && (string)($default[0]['id'] ?? '') === $value;
		if (!$isDefaultOnlyValue) {
			return $holdsOnlyValue;
		}

		$anyEntryQuery = $this->db->getQueryBuilder()
			->select('uga.row_id')
			->from('tables_row_cells_usergroup', 'uga')
			->where($qb->expr()->eq('uga.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('uga.row_id', 'sl.id'));
		return '(' . $holdsOnlyValue . ' OR NOT EXISTS (' . $anyEntryQuery->getSQL() . '))';
	}

	/**
	 * @throws InternalError
	 */
	private function getMetaFilterExpression(IQueryBuilder $qb, int $columnId, string $operator, string $value, ?IParameter $rowIdParameter = null): IQueryBuilder {
		$qb2 = $this->db->getQueryBuilder();
		$qb2->select('id');
		$qb2->from('tables_row_sleeves');

		match ($columnId) {
			Column::TYPE_META_ID => $qb2->where($this->getSqlOperator($operator, $qb, 'id', (int)$value, IQueryBuilder::PARAM_INT)),
			Column::TYPE_META_CREATED_BY => $qb2->where($this->getSqlOperator($operator, $qb, 'created_by', $value, IQueryBuilder::PARAM_STR)),
			Column::TYPE_META_CREATED_AT => $qb2->where($this->getSqlOperator($operator, $qb, 'created_at', new DateTimeImmutable($value), IQueryBuilder::PARAM_DATE)),
			Column::TYPE_META_UPDATED_BY => $qb2->where($this->getSqlOperator($operator, $qb, 'last_edit_by', $value, IQueryBuilder::PARAM_STR)),
			Column::TYPE_META_UPDATED_AT => $qb2->where($this->getSqlOperator($operator, $qb, 'last_edit_at', new DateTimeImmutable($value), IQueryBuilder::PARAM_DATE)),
			default => $qb2,
		};
		if ($rowIdParameter !== null) {
			$qb2->andWhere($qb->expr()->eq('id', $rowIdParameter));
		}
		return $qb2;
	}

	/**
	 * Matches a stored link cell whose title or URL matches. A link is stored as JSON
	 * ({"title": …, "value": …, "providerId": …}); a value that is not a JSON object is a
	 * plain URL, as older versions stored it, and is compared as a whole.
	 *
	 * @param callable(IQueryFunction): string $matches the comparison of one part
	 */
	private function getLinkMatchExpression(IQueryBuilder $qb, callable $matches): string {
		$value = $qb->getColumnName('value', 'v');
		$isObject = match ($this->db->getDatabaseProvider()) {
			IDBConnection::PLATFORM_POSTGRES => $value . " LIKE '{%'",
			IDBConnection::PLATFORM_SQLITE => 'CASE WHEN json_valid(' . $value . ') THEN json_type(' . $value . ") END = 'object'",
			IDBConnection::PLATFORM_ORACLE => $value . ' IS JSON',
			default => 'CASE WHEN JSON_VALID(' . $value . ') THEN JSON_TYPE(' . $value . ") END = 'OBJECT'",
		};
		$object = 'CASE WHEN ' . $isObject . ' THEN ' . $value . ' END';
		$parts = [];
		foreach (['title', 'value'] as $key) {
			$parts[] = match ($this->db->getDatabaseProvider()) {
				IDBConnection::PLATFORM_POSTGRES => 'CAST(' . $object . " AS json) ->> '" . $key . "'",
				IDBConnection::PLATFORM_SQLITE => 'json_extract(' . $object . ", '$." . $key . "')",
				IDBConnection::PLATFORM_ORACLE => 'JSON_VALUE(' . $value . ", '$." . $key . "')",
				// in the character set of the connection, which the case-insensitive comparison expects
				default => 'CONVERT(JSON_UNQUOTE(JSON_EXTRACT(' . $object . ", '$." . $key . "')) USING " . ($this->db->supports4ByteText() ? 'utf8mb4' : 'utf8') . ')',
			};
		}
		$parts[] = 'CASE WHEN ' . $isObject . ' THEN NULL ELSE ' . $value . ' END';

		return '(' . implode(' OR ', array_map(
			static fn (string $part): string => '((' . $part . ') IS NOT NULL AND ' . $matches($qb->createFunction('(' . $part . ')')) . ')',
			$parts,
		)) . ')';
	}

	/**
	 * Matches a stored link cell whose title and URL both do not match.
	 *
	 * @param callable(IQueryFunction): string $matches the comparison of one part
	 */
	private function getLinkMismatchExpression(IQueryBuilder $qb, callable $matches): string {
		return '(' . $qb->getColumnName('value', 'v') . ' IS NOT NULL AND NOT ' . $this->getLinkMatchExpression($qb, $matches) . ')';
	}

	/**
	 * Helper method to use notILike if available, otherwise fall back to not(iLike(...))
	 */
	private function notILike(IQueryBuilder $qb, string $column, \OCP\DB\QueryBuilder\IParameter $parameter): string {
		$expr = $qb->expr();
		// Nextcloud v35 introduced shortcut method
		if (method_exists($expr, 'notILike')) {
			return $expr->notILike($column, $parameter);
		}

		return 'NOT (' . $expr->iLike($column, $parameter) . ')';
	}

	/**
	 * @param string $operator
	 * @param IQueryBuilder $qb
	 * @param string $columnName
	 * @param mixed $value
	 * @param mixed $paramType
	 * @return string
	 * @throws InternalError
	 */
	private function getSqlOperator(string $operator, IQueryBuilder $qb, string $columnName, $value, $paramType): string {
		return match ($operator) {
			'begins-with' => $qb->expr()->iLike($columnName, $qb->createNamedParameter($this->db->escapeLikeParameter($value) . '%', $paramType)),
			'ends-with' => $qb->expr()->iLike($columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value), $paramType)),
			'contains' => $qb->expr()->iLike($columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType)),
			'does-not-contain' => $this->notILike($qb, $columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType)),
			'is-equal' => $qb->expr()->eq($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-not-equal' => $qb->expr()->neq($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-greater-than' => $qb->expr()->gt($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-greater-than-or-equal' => $qb->expr()->gte($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-lower-than' => $qb->expr()->lt($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-lower-than-or-equal' => $qb->expr()->lte($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-empty' => $qb->expr()->isNull($columnName),
			'is-not-empty' => $qb->expr()->isNotNull($columnName),
			default => throw new InternalError('Operator ' . $operator . ' is not supported.'),
		};
	}

	/**
	 * @param IResult $result
	 * @param RowSleeve[] $sleeves
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function parseEntities(IResult $result, array $sleeves): array {
		$rows = [];
		foreach ($sleeves as $sleeve) {
			$rows[$sleeve->getId()] = $this->rowFromSleeve($sleeve);
		}

		$rowValues = [];
		$columns = [];
		$cellMappers = [];

		while ($rowData = $result->fetchAssociative()) {
			$rowId = $rowData['row_id'] ?? null;
			if ($rowId === null || !isset($rows[$rowId])) {
				break;
			}

			$columnId = $rowData['column_id'];
			$column = $columns[$columnId] ??= $this->columnMapper->find($columnId);
			$mapper = $cellMappers[$columnId] ??= $this->getCellMapper($column);
			$value = $mapper->formatRowData($column, $rowData);
			if ($mapper->hasMultipleValues()) {
				$rowValues[$rowId][$columnId][] = $value;
			} else {
				$rowValues[$rowId][$columnId] = $value;
			}
		}

		foreach ($rows as $rowId => $row) {
			foreach ($rowValues[$rowId] ?? [] as $columnId => $value) {
				$row->addCell($columnId, $value);
			}
			unset($rowValues[$rowId]);
		}

		return array_values($rows);
	}

	private function rowFromSleeve(RowSleeve $sleeve): Row2 {
		$row = new Row2();
		$row->setId($sleeve->getId());
		$row->setUuid($sleeve->getUuid());
		$row->setCreatedBy($sleeve->getCreatedBy());
		$row->setCreatedAt($sleeve->getCreatedAt());
		$row->setLastEditBy($sleeve->getLastEditBy());
		$row->setLastEditAt($sleeve->getLastEditAt());
		$row->setTableId($sleeve->getTableId());
		return $row;
	}

	/**
	 * @throws InternalError
	 */
	public function isRowInViewPresent(int $rowId, View $view, string $userId): bool {
		$filter = $view->getFilterArray();

		$qb = $this->db->getQueryBuilder();
		$qb->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('sleeves.id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('sleeves.table_id', $qb->createNamedParameter($view->getTableId(), IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		if ($filter) {
			$this->addFilterToQuery($qb, $filter, $userId, $view->getId(), $rowId);
		}

		try {
			$result = $qb->executeQuery();
			$found = $result->fetchOne() !== false;
			$result->closeCursor();
			return $found;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param array<string> $userIds
	 * @return list<string>
	 */
	public function filterUsersSeeingRow(int $rowId, View $view, array $userIds): array {
		$userIds = array_values($userIds);
		if ($userIds === []) {
			return [];
		}

		try {
			$filter = $view->getFilterArray();
			if ($filter === []) {
				return $userIds;
			}

			if (!$this->isFilterUserDependent($filter)) {
				return $this->isRowInViewPresent($rowId, $view, $userIds[0]) ? $userIds : [];
			}

			// one query per user, only for filters with user placeholders
			return array_values(array_filter(
				$userIds,
				fn (string $userId): bool => $this->isRowInViewPresent($rowId, $view, $userId),
			));
		} catch (\Throwable $e) {
			$this->logger->error('Could not evaluate visibility of row ' . $rowId . ' in view ' . $view->getId(), ['exception' => $e]);
			return [];
		}
	}

	private function isFilterUserDependent(array $filter): bool {
		foreach ($filter as $filterGroup) {
			foreach ($filterGroup as $filterItem) {
				$value = $filterItem['value'] ?? null;
				if (is_string($value) && $this->columnsHelper->isUserDependentPlaceholder($value)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @param Row2 $row
	 * @param string|null $userId
	 * @return Row2
	 * @throws InternalError
	 * @throws Exception
	 */
	public function insert(Row2 $row, ?string $userId = null): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		if ($row->getId()) {
			// if row has an id from migration or import etc.
			$rowSleeve = $this->createRowSleeveFromExistingData($row->getId(), $row->getTableId(), $row->getCreatedAt(), $row->getCreatedBy(), $row->getLastEditBy(), $row->getLastEditAt());
		} else {
			// create a new row sleeve to get a new rowId
			$rowSleeve = $this->createNewRowSleeve($row->getTableId());
			$row->setId($rowSleeve->getId());
		}

		$row->setUuid($rowSleeve->getUuid());
		$this->copyMetaData($rowSleeve, $row, true);

		// write all cells to its db-table
		foreach ($row->getData() as $cell) {
			$this->insertCell($rowSleeve->getId(), $cell['columnId'], $cell['value'], $rowSleeve->getLastEditAt(), $rowSleeve->getLastEditBy());
		}
		$this->addUsergroupDisplayNames($row, $row->getData());

		return $row;
	}

	/**
	 * @param Row2 $row
	 * @param string|null $userId
	 * @return Row2
	 * @throws InternalError
	 */
	public function update(Row2 $row, ?string $userId = null): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		$changedCells = $row->getChangedCells();
		// if nothing has changed
		if (count($changedCells) === 0) {
			return $row;
		}

		// update meta data for sleeve
		try {
			$sleeve = $this->rowSleeveMapper->find($row->getId());
			$this->updateMetaData($sleeve);
			$this->rowSleeveMapper->update($sleeve);
			$this->copyMetaData($sleeve, $row, false);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$this->columnMapper->preloadColumns(array_column($changedCells, 'columnId'));

		// write all changed cells to its db-table
		foreach ($changedCells as $cell) {
			$this->insertOrUpdateCell($sleeve->getId(), $cell['columnId'], $cell['value']);
		}
		$this->addUsergroupDisplayNames($row, $changedCells);

		return $row;
	}

	/**
	 * Adds display names to the given usergroup cells of the returned row object, as find() does.
	 * Display names are resolved from the stored ids and never written to the database.
	 *
	 * @param list<array{columnId: int, value: mixed}> $cells
	 * @throws InternalError
	 */
	private function addUsergroupDisplayNames(Row2 $row, array $cells): void {
		foreach ($cells as $cell) {
			if (!is_array($cell['value'])) {
				continue;
			}
			$column = $this->columnMapper->find($cell['columnId']);
			if ($column->getType() !== Column::TYPE_USERGROUP) {
				continue;
			}
			$cellMapper = $this->getCellMapper($column);
			$row->insertOrUpdateCell([
				'columnId' => $cell['columnId'],
				'value' => array_map(
					static fn (array $item): array => $cellMapper->formatRowData($column, ['value' => $item['id'], 'value_type' => $item['type']]),
					$cell['value'],
				),
			]);
		}
	}

	/**
	 * @throws Exception
	 */
	private function createNewRowSleeve(int $tableId): RowSleeve {
		$rowSleeve = new RowSleeve();
		$rowSleeve->setTableId($tableId);
		$this->updateMetaData($rowSleeve, true);
		return $this->rowSleeveMapper->insert($rowSleeve);
	}

	/**
	 * @throws Exception
	 */
	private function createRowSleeveFromExistingData(int $id, int $tableId, string $createdAt, string $createdBy, string $lastEditBy, string $lastEditAt): RowSleeve {
		$rowSleeve = new RowSleeve();
		$rowSleeve->setId($id);
		$rowSleeve->setTableId($tableId);
		$rowSleeve->setCreatedBy($createdBy);
		$rowSleeve->setCreatedAt($createdAt);
		$rowSleeve->setLastEditBy($lastEditBy);
		$rowSleeve->setLastEditAt($lastEditAt);
		return $this->rowSleeveMapper->insert($rowSleeve);
	}

	/**
	 * Gives the returned row the metadata of its sleeve as it is stored.
	 */
	private function copyMetaData(RowSleeve $sleeve, Row2 $row, bool $withCreate): void {
		if ($withCreate) {
			$row->setCreatedBy((string)$sleeve->getCreatedBy());
			$row->setCreatedAt((string)$sleeve->getCreatedAt());
		}
		$row->setLastEditBy((string)$sleeve->getLastEditBy());
		$row->setLastEditAt((string)$sleeve->getLastEditAt());
	}

	/**
	 * Updates the last_edit_by and last_edit_at data
	 * optional adds the created_by and created_at data
	 *
	 * @param RowSleeve|RowCellSuper $entity
	 * @param bool $setCreate
	 * @param string|null $lastEditAt
	 * @param string|null $lastEditBy
	 * @return void
	 */
	private function updateMetaData($entity, bool $setCreate = false, ?string $lastEditAt = null, ?string $lastEditBy = null): void {
		$time = new DateTime();
		if ($setCreate) {
			$entity->setCreatedBy($this->userId);
			$entity->setCreatedAt($time->format('Y-m-d H:i:s'));
		}
		$entity->setLastEditBy($lastEditBy ?: $this->userId);
		$entity->setLastEditAt($lastEditAt ?: $time->format('Y-m-d H:i:s'));
	}

	/**
	 * Insert a cell to its specific db-table
	 *
	 * @throws InternalError
	 */
	private function insertCell(int $rowId, int $columnId, $value, ?string $lastEditAt = null, ?string $lastEditBy = null): void {
		try {
			$column = $this->columnMapper->find($columnId);
		} catch (DoesNotExistException $e) {
			$this->logger->error('Can not insert cell, because the given column-id is not known', ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// insert new cell
		$cellMapper = $this->getCellMapper($column);

		try {
			$cellClassName = 'OCA\Tables\Db\RowCell' . ucfirst($column->getType());
			if ($cellMapper->hasMultipleValues()) {
				foreach ($value as $val) {
					/** @var RowCellSuper $cell */
					$cell = new $cellClassName();
					$cell->setRowIdWrapper($rowId);
					$cell->setColumnIdWrapper($columnId);
					$this->updateMetaData($cell, false, $lastEditAt, $lastEditBy);
					$cellMapper->applyDataToEntity($column, $cell, $val);
					$cellMapper->insert($cell);
				}
			} else {
				/** @var RowCellSuper $cell */
				$cell = new $cellClassName();
				$cell->setRowIdWrapper($rowId);
				$cell->setColumnIdWrapper($columnId);
				$this->updateMetaData($cell, false, $lastEditAt, $lastEditBy);
				$cellMapper->applyDataToEntity($column, $cell, $value);
				$cellMapper->insert($cell);
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError('Failed to insert column: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * @param RowCellSuper $cell
	 * @param RowCellMapperSuper $mapper
	 * @param mixed $value the value should be parsed to the correct format within the row service
	 * @param Column $column
	 * @throws InternalError
	 */
	private function updateCell(RowCellSuper $cell, RowCellMapperSuper $mapper, $value, Column $column): void {
		$this->getCellMapper($column)->applyDataToEntity($column, $cell, $value);
		$this->updateMetaData($cell);
		$mapper->updateWrapper($cell);
	}

	/**
	 * @throws InternalError
	 */
	private function insertOrUpdateCell(int $rowId, int $columnId, $value): void {
		$column = $this->columnMapper->find($columnId);
		$cellMapper = $this->getCellMapper($column);
		try {
			if ($cellMapper->hasMultipleValues()) {
				$this->atomic(function () use ($cellMapper, $rowId, $columnId, $value): void {
					// For a usergroup field with mutiple values, each is inserted as a new cell
					// we need to delete all previous cells for this row and column, otherwise we get duplicates
					$cellMapper->deleteAllForColumnAndRow($columnId, $rowId);
					$this->insertCell($rowId, $columnId, $value);
				}, $this->db);
			} else {
				$cell = $cellMapper->findByRowAndColumn($rowId, $columnId);
				$this->updateCell($cell, $cellMapper, $value, $column);
			}
		} catch (DoesNotExistException) {
			$this->insertCell($rowId, $columnId, $value);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	private function getCellMapper(Column $column): RowCellMapperSuper {
		return $this->getCellMapperFromType($column->getType());
	}

	private function getCellMapperFromType(string $columnType): RowCellMapperSuper {
		$cellMapperClassName = 'OCA\Tables\Db\RowCell' . ucfirst($columnType) . 'Mapper';
		/** @var RowCellMapperSuper $cellMapper */
		try {
			return Server::get($cellMapperClassName);
		} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @throws InternalError
	 */
	private function getColumnDbParamType(Column $column): int {
		return $this->getCellMapper($column)->getDbParamType();
	}

	/**
	 * @throws InternalError
	 */
	public function deleteDataForColumn(Column $column): void {
		try {
			$this->getCellMapper($column)->deleteAllForColumn($column->getId());
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * Deletes the rows of the table, their cells and the relation cells of other rows that
	 * point at them.
	 *
	 * @param int $tableId
	 * @param Column[] $columns
	 * @return void
	 */
	public function deleteAllForTable(int $tableId, array $columns): void {
		foreach ($columns as $column) {
			try {
				$this->deleteDataForColumn($column);
			} catch (InternalError $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		try {
			$this->getRelationCellMapper()->deleteAllPointingToTable($tableId);
		} catch (InternalError|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
		}
		try {
			$this->rowSleeveMapper->deleteAllForTable($tableId);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
		}
	}

	public function countRowsForTable(int $tableId): int {
		return $this->rowSleeveMapper->countRows($tableId);
	}

	/**
	 * @param int[] $tableIds
	 * @return array<int, int>
	 */
	public function countRowsForTables(array $tableIds): array {
		return $this->rowSleeveMapper->countRowsByTableIds($tableIds);
	}

	/**
	 * @param View $view
	 * @param string $userId
	 * @return int
	 */
	public function countRowsForView(View $view, string $userId): int {
		try {
			return $this->countRows($view->getTableId(), $view->getColumnsArray(), $view->getFilterArray(), $userId, viewId: $view->getId());
		} catch (InternalError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return 0;
		}
	}

	/**
	 * Counts the rows of a table that match a filter.
	 *
	 * @param int[] $columnIds the columns the filter may refer to
	 * @param array $filter a list of OR groups, each a list of filters that must all match
	 * @param array $search a list of OR groups the rows have to match as well as the filter
	 * @param int|null $viewId the view the filter belongs to, to log an invalid stored filter
	 * @throws InternalError
	 */
	public function countRows(int $tableId, array $columnIds, array $filter, string $userId, array $search = [], ?int $viewId = null): int {
		if ($filter === [] && $search === []) {
			return $this->countRowsForTable($tableId);
		}

		try {
			$this->columnMapper->preloadColumns($columnIds, [...$filter, ...$search]);

			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*', 'counter'))
				->from('tables_row_sleeves', 'sleeves')
				->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
			$this->addFilterToQuery($qb, $filter, $userId, $viewId);
			$this->addFilterToQuery($qb, $search, $userId, null);

			$result = $this->db->executeQuery($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
			$count = (int)$result->fetchOne();
			$result->closeCursor();
			return $count;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	private function getFormattedDefaultValue(Column $column) {
		$defaultValue = null;
		$defaultValue = match ($column->getType()) {
			Column::TYPE_SELECTION => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getSelectionDefault()),
			Column::TYPE_DATETIME => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getDatetimeDefault()),
			Column::TYPE_NUMBER => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getNumberDefault()),
			Column::TYPE_TEXT => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getTextDefault()),
			Column::TYPE_USERGROUP => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getUsergroupDefault()),
			default => $defaultValue,
		};
		return $defaultValue;
	}

	/**
	 * Sort rows array by the order specified in wantedRowIds
	 * @param Row2[] $rows
	 * @param int[] $wantedRowIds
	 * @return Row2[]
	 */
	private function sortRowsByIds(array $rows, array $wantedRowIds): array {
		// Create a map of row ID to row object for quick lookup
		$rowMap = [];
		foreach ($rows as $row) {
			$rowMap[$row->getId()] = $row;
		}

		// Build sorted array in the order specified by wantedRowIds
		$sortedRows = [];
		foreach ($wantedRowIds as $rowId) {
			if (isset($rowMap[$rowId])) {
				$sortedRows[] = $rowMap[$rowId];
			}
		}

		return $sortedRows;
	}
}
