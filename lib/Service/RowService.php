<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeve;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ColumnTypes\IColumnTypeBusiness;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Vendor\Symfony\Component\Uid\UuidV7;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesRow from ResponseDefinitions
 * @psalm-import-type TablesPublicRow from ResponseDefinitions
 */
class RowService extends SuperService {
	private array $tmpRows = []; // holds already loaded rows as a small cache

	public function __construct(
		LoggerInterface $logger,
		?string $userId,
		PermissionsService $permissionsService,
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
		private readonly TableMapper $tableMapper,
		private readonly Row2Mapper $row2Mapper,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly ColumnsHelper $columnsHelper,
		private readonly ActivityManager $activityManager,
		private readonly NotificationHelper $notificationHelper,
		private readonly RowVisibilityService $rowVisibility,
		private readonly RowQueryResolver $rowQueryResolver,
		private readonly RowObjectInputConverter $rowObjectInputConverter,
	) {
		parent::__construct($logger, $userId, $permissionsService);

	}

	/**
	 * @param Row2[] $rows
	 * @psalm-return TablesRow[]
	 */
	public function formatRows(array $rows): array {
		return array_map(fn (Row2 $row) => $row->jsonSerialize(), $rows);
	}

	/**
	 * @param Row2[] $rows
	 * @psalm-return TablesPublicRow[]
	 */
	public function formatRowsForPublicShare(array $rows): array {
		return array_map(static function (Row2 $row): array {
			$rowData = $row->jsonSerialize();
			unset($rowData['tableId'], $rowData['createdBy'], $rowData['lastEditBy']);
			/** @var TablesPublicRow $rowData */
			return $rowData;
		}, $rows);
	}

	/**
	 * @param int $tableId
	 * @param string $userId
	 * @param ?int $limit
	 * @param ?int $offset
	 * @return Row2[]
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function findAllByTable(int $tableId, string $userId, ?int $limit = null, ?int $offset = null): array {
		try {
			if ($this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
				$tableColumns = $this->columnMapper->findAllByTable($tableId);
				$showColumnIds = array_map(fn (Column $column) => $column->getId(), $tableColumns);

				$table = $this->tableMapper->find($tableId);
				$sort = $table->getSortArray() ?: null;

				$rows = $this->row2Mapper->findAll($showColumnIds, $tableId, $limit, $offset, null, $sort, $userId);
				$this->attachAliasPayloads($rows, $tableColumns);
				return $rows;
			} else {
				throw new PermissionError('no read access to table id = ' . $tableId);
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * @param int $viewId
	 * @param string $userId
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return Row2[]
	 * @throws DoesNotExistException
	 * @throws InternalError
	 * @throws MultipleObjectsReturnedException
	 * @throws PermissionError
	 */
	public function findAllByView(int $viewId, string $userId, ?int $limit = null, ?int $offset = null): array {
		try {
			if ($this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)) {
				$view = $this->viewMapper->find($viewId);

				$rows = $this->row2Mapper->findAll(
					$view->getColumnIds(),
					$view->getTableId(),
					$limit,
					$offset,
					$view->getFilterArray(),
					$view->getSortArray(),
					$this->resolveFilterUserId($userId, $view),
					$viewId,
				);

				$viewColumns = $this->columnMapper->findAll($view->getColumnIds());
				$this->attachAliasPayloads($rows, $viewColumns);
				return $rows;
			} else {
				throw new PermissionError('no read access to view id = ' . $viewId);
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * Lists a page of the rows of a table or view, filtered, searched and sorted by the query.
	 *
	 * @return array{rows: Row2[], total: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function findPage(RowListQuery $query, ?int $tableId, ?int $viewId, string $userId): array {
		if ($viewId !== null) {
			$view = $this->findViewOrFail($viewId);
			if (!$this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)) {
				throw new PermissionError('no read access to view id = ' . $viewId);
			}
			$tableId = $view->getTableId();
			$columns = $this->inViewOrder($this->findColumns($view->getColumnIds()), $view);
			$viewFilter = $view->getFilterArray();
			$defaultSort = $view->getSortArray();
			$filterUserId = $this->resolveFilterUserId($userId, $view);
		} elseif ($tableId !== null) {
			if (!$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
				throw new PermissionError('no read access to table id = ' . $tableId);
			}
			try {
				$table = $this->tableMapper->find($tableId);
				$columns = $this->inTableOrder($this->columnMapper->findAllByTable($tableId), $table);
				$defaultSort = $table->getSortArray();
			} catch (DoesNotExistException) {
				throw new NotFoundError('Table not found.');
			} catch (MultipleObjectsReturnedException|Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			$viewFilter = [];
			$filterUserId = $userId;
		} else {
			throw new InternalError('Rows are listed without a table or view.');
		}

		$criteria = $this->rowQueryResolver->resolve($query, $columns, $viewFilter, $defaultSort);
		if ($criteria['matchesNothing']) {
			return ['rows' => [], 'total' => 0];
		}

		$allColumnIds = array_map(static fn (Column $column): int => $column->getId(), $columns);
		$total = $this->row2Mapper->countRows($tableId, $allColumnIds, $criteria['filter'], $filterUserId, $criteria['search'], $viewId);
		// without columns to return, as for metadata only or a table or view without columns,
		// the rows are read from their sleeves
		if ($criteria['columnIds'] === []) {
			$rows = $this->row2Mapper->findAllWithoutValues(
				$tableId,
				$filterUserId,
				$query->limit,
				$query->offset,
				$criteria['filter'] ?: null,
				$criteria['sort'] ?: null,
				$criteria['search'] ?: null,
				$viewId,
			);
		} else {
			$rows = $this->row2Mapper->findAll(
				$criteria['columnIds'],
				$tableId,
				$query->limit,
				$query->offset,
				$criteria['filter'] ?: null,
				$criteria['sort'] ?: null,
				$filterUserId,
				$viewId,
				$criteria['search'] ?: null,
			);
		}
		$returnedColumnIds = $criteria['columnIds'];
		$this->attachAliasPayloads($rows, array_values(array_filter(
			$columns,
			static fn (Column $column): bool => in_array($column->getId(), $returnedColumnIds, true),
		)));
		return ['rows' => $rows, 'total' => $total];
	}

	/**
	 * Finds a row within the table or view it is requested through.
	 *
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findInNode(int $rowId, ?int $tableId, ?int $viewId, string $userId): Row2 {
		if ($viewId !== null) {
			return $this->findInView($rowId, $viewId, $userId);
		}
		if ($tableId === null) {
			throw new InternalError('A row is requested without a table or view.');
		}
		return $this->findInTable($rowId, $tableId, $userId);
	}

	/**
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	private function findInTable(int $rowId, int $tableId, string $userId): Row2 {
		try {
			$rowTableId = $this->row2Mapper->getTableIdForRow($rowId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundError('Row not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		if ($rowTableId !== $tableId || !$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
			throw new NotFoundError('Row not found.');
		}

		try {
			$columns = $this->inTableOrder($this->columnMapper->findAllByTable($tableId), $this->tableMapper->find($tableId));
		} catch (DoesNotExistException) {
			throw new NotFoundError('Row not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		$row = $this->findWithColumns($rowId, $columns);
		$this->attachAliasPayload($row, $columns);
		return $row;
	}

	/**
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	private function findInView(int $rowId, int $viewId, string $userId): Row2 {
		$view = $this->findViewOrFail($viewId);
		if (!$this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)
			|| !$this->row2Mapper->isRowInViewPresent($rowId, $view, $userId)) {
			throw new NotFoundError('Row not found.');
		}

		try {
			$columns = $this->inViewOrder($this->columnMapper->findAll($view->getColumnIds()), $view);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		$row = $this->findWithColumns($rowId, $columns);
		$this->attachAliasPayload($row, $columns);
		return $this->filterRowResult($view, $row);
	}

	/**
	 * The row with the values of the given columns; without columns, the row with only its
	 * metadata.
	 *
	 * @param Column[] $columns
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	private function findWithColumns(int $rowId, array $columns): Row2 {
		if ($columns === []) {
			return $this->row2Mapper->findWithoutValues($rowId);
		}
		return $this->row2Mapper->find($rowId, $columns);
	}

	/**
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	private function findViewOrFail(int $viewId): View {
		try {
			return $this->viewMapper->find($viewId);
		} catch (DoesNotExistException) {
			throw new NotFoundError('View not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param int[] $columnIds
	 * @return Column[]
	 * @throws InternalError
	 */
	private function findColumns(array $columnIds): array {
		try {
			return $this->columnMapper->findAll($columnIds);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * resolve  userid used for field placeholders in view filters.
	 * if the request is made in a public and no userid is provided,use the view created_by id as fallback
	 */
	private function resolveFilterUserId(string $userId, View $view): string {
		if ($userId === '' && $this->isPublicContext) {
			return $view->getCreatedBy() ?? '';
		}

		return $userId;
	}

	/**
	 * @param int $rowId
	 * @return Row2
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function find(int $rowId): Row2 {
		try {
			$tableId = $this->row2Mapper->getTableIdForRow($rowId);

			if (!$this->permissionsService->canReadRowsByElementId($tableId, 'table')) {
				throw new PermissionError('PermissionError: can not read row with id ' . $rowId);
			}

			$columns = $this->columnMapper->findAllByTable($tableId);
			$row = $this->row2Mapper->find($rowId, $columns);
		} catch (Exception|MultipleObjectsReturnedException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (NotFoundError|DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$this->attachAliasPayload($row, $columns);
		return $row;
	}

	/**
	 * Data in the object shape is validated strictly: every property that cannot be stored
	 * as given is reported in one RowValidationError instead of being stored as empty.
	 *
	 * @param int|null $tableId
	 * @param int|null $viewId
	 * @param RowDataInput|RowObjectInput|list<array{columnId: int, value: mixed}> $data
	 * @param string|null $userId
	 * @return Row2
	 *
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 * @throws InternalError
	 * @throws RowValidationError
	 */
	public function create(?int $tableId, ?int $viewId, RowDataInput|RowObjectInput|array $data, ?string $userId = null): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		if ($this->userId === null || ($this->userId === '' && !$this->isPublicContext)) {
			$e = new \Exception('No user id in context, but needed.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$view = null;

		if ($viewId) {
			try {
				$view = $this->viewMapper->find($viewId);
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError('Given view could not be found. More details can be found in the log.');
			} catch (InternalError|Exception|MultipleObjectsReturnedException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// security
			if (!$this->permissionsService->canCreateRows($view, 'view', $this->userId)) {
				throw new PermissionError('create row at the view id = ' . $viewId . ' is not allowed.');
			}

			$columns = $this->inViewOrder($this->columnMapper->findAll($view->getColumnIds()), $view);
		}
		if ($tableId) {
			try {
				$table = $this->tableMapper->find($tableId);
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError('Given table could not be found. More details can be found in the log.');
			} catch (MultipleObjectsReturnedException|Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// security
			if (!$this->permissionsService->canCreateRows($table, 'table', $this->userId)) {
				throw new PermissionError('create row at the table id = ' . $tableId . ' is not allowed.');
			}

			$columns = $this->inTableOrder($this->columnMapper->findAllByTable($tableId), $table);
		}

		if (!$viewId && !$tableId) {
			throw new InternalError('Cannot create row without table or view in context');
		}

		$tableId ??= $view->getTableId();

		[$data, $conversionErrors] = $this->toRowDataInput($data, $columns, $view, null);
		$data = $this->cleanupAndValidateData($data, $columns, $tableId, $viewId, null, $conversionErrors);
		$data = $this->enhanceWithViewDefaults($view, $data);

		$row2 = new Row2();
		$row2->setTableId($tableId);
		$row2->setData($data);
		try {
			$insertedRow = $this->row2Mapper->insert($row2, $this->userId);
			$this->attachAliasPayload($insertedRow, $columns);

			$this->eventDispatcher->dispatchTyped(new RowAddedEvent($insertedRow));
			$this->activityManager->triggerEvent(
				objectType: ActivityManager::TABLES_OBJECT_ROW,
				object: $insertedRow,
				subject: ActivityManager::SUBJECT_ROW_CREATE,
				author: $this->userId,
			);
			$this->notificationHelper->sendNotification(
				objectType: ActivityManager::TABLES_OBJECT_ROW,
				object: $insertedRow,
				subject: ActivityManager::SUBJECT_ROW_CREATE,
				author: $this->userId
			);

			return $this->filterRowResult($view, $insertedRow);
		} catch (InternalError|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} finally {
			if (isset($insertedRow)) {
				$this->rowVisibility->forget($insertedRow->getId());
			}
		}
	}

	/**
	 * When inserting rows into views we try to prefill columns that are not
	 * accessible by reasonable defaults
	 *
	 * This might not work in all cases, but for single filter rules this is
	 * the sanest to ensure the row is actually part of the view
	 */
	private function enhanceWithViewDefaults(?View $view, RowDataInput $data): RowDataInput {
		if ($view === null) {
			return $data;
		}

		$filters = $view->getFilterArray();
		if (empty($filters)) {
			return $data;
		}

		// Process each filter rule group (AND groups)
		foreach ($filters as $filterRules) {
			if (!is_array($filterRules)) {
				continue;
			}

			// Process each filter within the group (OR conditions)
			foreach ($filterRules as $filter) {
				if (!is_array($filter) || !isset($filter['columnId'], $filter['operator'], $filter['value'])) {
					continue;
				}

				// Skip if the column is already visible in the view
				if (in_array($filter['columnId'], $view->getColumnIds())) {
					continue;
				}

				// For meta columns, we don't need to add them to the data since they are handled separately
				if (Column::isValidMetaTypeId($filter['columnId'])) {
					continue;
				}

				if (in_array($filter['operator'], ['contains', 'is-equal'], true)) {
					$usergroupColumn = $this->findUsergroupColumnFilteredByMe($view, (int)$filter['columnId'], (string)$filter['value']);
					if ($usergroupColumn !== null) {
						$this->addCurrentUserToUsergroupColumn($view, $data, $usergroupColumn);
						continue;
					}
				}

				// Only handle simple equality filters for now
				if (!in_array($filter['operator'], ['is-equal', 'is-not-equal'], true)) {
					continue;
				}

				// Only set the default if the column hasn't been set yet
				if (!$data->hasColumn($filter['columnId'])) {
					$data->add($filter['columnId'], $this->columnsHelper->resolveSearchValue((string)$filter['value'], $this->userId));
				}
			}
		}
		return $data;
	}

	/**
	 * Returns the column of a filter rule comparing a usergroup column with @me, null otherwise.
	 */
	private function findUsergroupColumnFilteredByMe(View $view, int $columnId, string $filterValue): ?Column {
		if ($filterValue !== '@me') {
			return null;
		}

		try {
			$column = $this->columnMapper->find($columnId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->warning('Filter column {columnId} of view {viewId} could not be loaded', [
				'columnId' => $columnId,
				'viewId' => $view->getId(),
				'exception' => $e,
			]);
			return null;
		}

		return $column->getType() === Column::TYPE_USERGROUP ? $column : null;
	}

	/**
	 * Presets a usergroup column hidden from the view with the creating user,
	 * so that a row created through a "contains @me" or "is-equal @me" view stays visible in it.
	 */
	private function addCurrentUserToUsergroupColumn(View $view, RowDataInput $data, Column $column): void {
		if (!$this->userId
			|| $data->hasColumn($column->getId())
			|| $column->getTableId() !== $view->getTableId()
			|| !$column->getUsergroupSelectUsers()
		) {
			return;
		}

		$data->add($column->getId(), [['id' => $this->userId, 'type' => UsergroupType::USER]]);
	}

	/**
	 * @return array<int, true>
	 */
	private function extractColumnsByProperty(View $view, string $property): array {
		return array_reduce(
			$view->getColumnsSettingsArray(),
			static function (array $carry, ViewColumnInformation $column) use ($property) {
				if (method_exists($column, $property) && $column->{$property}()) {
					$carry[$column->getId()] = true;
				}
				return $carry;
			},
			[]
		);
	}

	/**
	 * @param Column[] $columns
	 * @param array<string, string>|null $conversionErrors null for cells, which are validated leniently and stored as empty when they cannot be parsed; for the object shape the errors of its conversion, which turn on strict validation
	 * @throws InternalError
	 * @throws BadRequestError
	 * @throws RowValidationError when validating strictly and a property cannot be stored as given
	 */
	private function cleanupAndValidateData(RowDataInput $data, array $columns, ?int $tableId, ?int $viewId, ?int $rowId = null, ?array $conversionErrors = null): RowDataInput {
		$isStrict = $conversionErrors !== null;
		$errors = $conversionErrors ?? [];
		$view = $viewId ? $this->viewMapper->find($viewId) : null;
		$readOnlyColumns = $view ? $this->extractColumnsByProperty($view, 'isReadonly') : [];
		$mandatoryColumns = [];
		foreach ($columns as $column) {
			if ($column->getMandatory()) {
				$mandatoryColumns[$column->getId()] = true;
			}
		}
		if ($view) {
			$mandatoryColumns += $this->extractColumnsByProperty($view, 'isMandatory');
		}

		$out = new RowDataInput();
		foreach ($data as $entry) {
			$columnId = (int)$entry['columnId'];

			// Skip metadata columns
			if (Column::isValidMetaTypeId($columnId)) {
				continue;
			}

			$column = $this->getColumnFromColumnsArray($columnId, $columns);

			if ($column) {
				try {
					$this->validateColumnValueLimits($column, $entry['value']);
					// the object shape stores null as an empty cell, which has no value to validate
					if (!$isStrict || $entry['value'] !== null) {
						$columnBusiness = $this->columnsHelper->getColumnBusinessObject($column);
						$columnBusiness->validateValue($entry['value'], $column, $this->userId, $tableId, $rowId);
					}
				} catch (BadRequestError $e) {
					if (!$isStrict) {
						throw $e;
					}
					$errors[RowObjectInputConverter::nameOf($column)] = $e->translatedMessage ?: $e->getMessage();
					continue;
				}
			}

			// check if it is allowed to insert a value for the requested column
			if (!$column && $viewId) {
				throw new InternalError('Column with id ' . $entry['columnId'] . ' is not part of view with id ' . $viewId);
			} elseif (!$column && $tableId) {
				throw new InternalError('Column with id ' . $entry['columnId'] . ' is not part of table with id ' . $tableId);
			}

			if (!$column) {
				$e = new \Exception('No column found, can not parse value.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// the object shape leaves out read-only columns before, in leaveOutUnwrittenValues()
			if (!empty($readOnlyColumns[$entry['columnId']])) {
				continue;
			}

			// parse given value to respect the column type value format
			$parsedValue = $this->parseValueByColumnType($column, $entry['value']);
			// a checkbox parses null as "false", while the object shape reads a missing cell as null;
			// null is stored as an empty cell, which reads as null again
			if ($isStrict && $entry['value'] === null && !self::isEmptyCellValue($parsedValue)) {
				$parsedValue = null;
			}
			if ($isStrict && $this->isBlankedByParsing($entry['value'], $parsedValue)) {
				$errors[RowObjectInputConverter::nameOf($column)] = 'The value cannot be stored in a column of type ' . $column->getType() . ($column->getSubtype() ? '/' . $column->getSubtype() : '') . '.';
				continue;
			}
			$out->add((int)$entry['columnId'], $parsedValue);
		}

		if (!empty($mandatoryColumns)) {
			$mandatoryErrors = $this->findMandatoryColumnErrors($mandatoryColumns, $out, $columns, $rowId !== null);
			if (!$isStrict && $mandatoryErrors !== []) {
				throw reset($mandatoryErrors);
			}
			foreach ($mandatoryErrors as $columnId => $mandatoryError) {
				$column = $this->getColumnFromColumnsArray($columnId, $columns);
				$errors[$column ? RowObjectInputConverter::nameOf($column) : 'column_' . $columnId] ??= $mandatoryError->translatedMessage ?: $mandatoryError->getMessage();
			}
		}

		if ($errors !== []) {
			// sorted by key, so that the order does not tell which check found an error
			ksort($errors, SORT_STRING);
			throw new RowValidationError($errors);
		}
		return $out;
	}

	/**
	 * Whether parsing turned a given value into an empty one, which the lenient path stores
	 * silently.
	 */
	private function isBlankedByParsing(mixed $given, mixed $parsed): bool {
		return !self::isEmptyCellValue($given) && self::isEmptyCellValue($parsed);
	}

	private static function isEmptyCellValue(mixed $value): bool {
		return $value === null || $value === '' || $value === [];
	}

	/**
	 * Refuses an object-shape update whose @self.updatedAt is not the time the row was last
	 * changed, so that a row that was read is not written back over a change made since.
	 * Without @self.updatedAt the row is written as it is.
	 *
	 * @throws ConflictError when the row was changed after the given time
	 * @throws RowValidationError when the given time is not a datetime
	 */
	private function refuseOutdatedWrite(RowObjectInput $input, Row2 $row): void {
		$self = $input->values[RowObjectInput::SELF_KEY] ?? null;
		if (!is_array($self) || !isset($self['updatedAt'])) {
			return;
		}
		$given = $self['updatedAt'];
		try {
			$givenAt = is_string($given) ? new \DateTimeImmutable($given, new \DateTimeZone('UTC')) : null;
		} catch (\Exception) {
			$givenAt = null;
		}
		if ($givenAt === null) {
			throw new RowValidationError([RowObjectInput::SELF_KEY => 'Expected updatedAt as the ISO 8601 datetime the row was read with.']);
		}
		try {
			$storedAt = new \DateTimeImmutable($row->getLastEditAt(), new \DateTimeZone('UTC'));
		} catch (\Exception $e) {
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		if ($givenAt->getTimestamp() !== $storedAt->getTimestamp()) {
			throw new ConflictError('The row was changed after it was read, at ' . $storedAt->format(\DateTimeInterface::ATOM) . '. Read it again and apply the change to it.');
		}
	}

	/**
	 * @param RowDataInput|RowObjectInput|list<array{columnId: string|int, value: mixed}> $data
	 * @param Column[] $columns
	 * @param list<array{columnId: int, value: mixed}>|null $previousData the cells of the row that is updated, null when a row is created
	 * @return array{0: RowDataInput, 1: array<string, string>|null} the cells, and for the object shape the errors of its conversion
	 * @throws InternalError
	 */
	private function toRowDataInput(RowDataInput|RowObjectInput|array $data, array $columns, ?View $view, ?array $previousData): array {
		if ($data instanceof RowObjectInput) {
			[$data, $errors] = $this->leaveOutUnwrittenValues($data, $columns, $view, $previousData);
			$converted = $this->rowObjectInputConverter->toCells($data, $columns);
			return [$converted['cells'], $errors + $converted['errors']];
		}
		return [$data instanceof RowDataInput ? $data : RowDataInput::fromArray($data), null];
	}

	/**
	 * Leaves out the properties of a row in the object shape that are not written, before
	 * they are converted and validated. A value that is the one the cell is read as is left
	 * out, so that a row that was read can be written back unchanged, also when a cell holds
	 * a value that would no longer be accepted, and an unchanged cell is not rewritten. A
	 * null for a cell that is read as null but still holds a value, a relation to a row that
	 * no longer exists, is kept, so that it clears a writable cell, unless the column is
	 * mandatory, which keeps the stored value. A column that is read-only in the view is
	 * always left out, and reported when its value differs from the one it is read as.
	 * When a row is created, a value is only left out as the one its cell is read as when
	 * it is empty, so that a checkbox given as its column default is stored, and keeps
	 * its value when the default changes.
	 *
	 * @param Column[] $columns
	 * @param list<array{columnId: int, value: mixed}>|null $previousData the cells of the row that is updated, null when a row is created
	 * @return array{0: RowObjectInput, 1: array<string, string>} the properties that are written, and the errors of those that are not
	 * @throws InternalError
	 */
	private function leaveOutUnwrittenValues(RowObjectInput $input, array $columns, ?View $view, ?array $previousData): array {
		$isNewRow = $previousData === null;
		$readOnlyColumns = $view ? $this->extractColumnsByProperty($view, 'isReadonly') : [];
		$mandatoryInView = $view ? $this->extractColumnsByProperty($view, 'isMandatory') : [];
		$columnsByName = [];
		foreach ($columns as $column) {
			$columnsByName[RowObjectInputConverter::nameOf($column)] = $column;
		}
		$storedValues = [];
		foreach ($previousData ?? [] as $cell) {
			$storedValues[(int)$cell['columnId']] = $cell['value'];
		}

		$valuesAsRead = $this->rowObjectInputConverter->findValuesAsRead($input->values, $columnsByName, $storedValues);

		$values = [];
		$errors = [];
		foreach ($input->values as $name => $value) {
			$column = $columnsByName[(string)$name] ?? null;
			if ($column === null) {
				$values[$name] = $value;
				continue;
			}
			$stored = $storedValues[$column->getId()] ?? null;
			$isReadOnly = !empty($readOnlyColumns[$column->getId()]);
			$clearsAStaleCell = self::isEmptyCellValue($value) && !self::isEmptyCellValue($stored)
				&& !$column->getMandatory() && empty($mandatoryInView[$column->getId()]);
			$isGivenOnANewRow = $isNewRow && !self::isEmptyCellValue($value);
			if (isset($valuesAsRead[(string)$name]) && ($isReadOnly || (!$clearsAStaleCell && !$isGivenOnANewRow))) {
				continue;
			}
			if ($isReadOnly) {
				$errors[(string)$name] = 'This column is read-only in this view.';
				continue;
			}
			$values[$name] = $value;
		}
		return [new RowObjectInput($values), $errors];
	}

	/**
	 * @param array<int, bool> $mandatoryColumns
	 * @param RowDataInput $data
	 * @param Column[] $columns
	 * @param bool $isExistingRow Whether the data updates an existing row instead of creating one
	 * @return array<int, BadRequestError> the error per mandatory column id that has no valid value
	 * @throws InternalError
	 */
	private function findMandatoryColumnErrors(array $mandatoryColumns, RowDataInput $data, array $columns, bool $isExistingRow): array {
		$errors = [];
		foreach ($mandatoryColumns as $columnId => $isMandatory) {
			if (!$isMandatory) {
				continue;
			}

			$column = $this->getColumnFromColumnsArray($columnId, $columns);
			if (!$column) {
				continue;
			}

			$hasValue = false;
			$value = null;

			foreach ($data as $entry) {
				if ($entry['columnId'] === $columnId) {
					$value = $entry['value'];
					$hasValue = true;
					break;
				}
			}

			if (!$hasValue) {
				// Updates carry only the cells that actually change, so a column that is
				// not part of the request keeps its stored value and must not be validated.
				if ($isExistingRow) {
					continue;
				}
				$errors[$columnId] = new BadRequestError(
					'Mandatory column "' . $column->getTitle() . '" cannot be empty.'
				);
				continue;
			}

			try {
				$columnBusiness = $this->columnsHelper->getColumnBusinessObject($column);
				if (!$this->isValueValidForMandatoryColumn($value, $column, $columnBusiness)) {
					$errors[$columnId] = new BadRequestError(
						'Mandatory column "' . $column->getTitle() . '" cannot be empty or invalid.'
					);
				}
			} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
				$this->logger->debug('Column type business class not found for mandatory validation', ['exception' => $e]);
			}
		}
		return $errors;
	}

	private function isValueValidForMandatoryColumn($value, Column $column, IColumnTypeBusiness $columnBusiness): bool {
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			return true;
		}

		if ($value === null || $value === '') {
			return false;
		}
		if ($column->getType() === Column::TYPE_SELECTION) {
			if (is_array($value)) {
				return count($value) > 0;
			}
			if (is_numeric($value) && $value > 0) {
				return true;
			}
			return $column->getSelectionDefault() !== null && $column->getSelectionDefault() !== '';
		}
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_MULTI) {
			if (is_array($value)) {
				return count($value) > 0;
			}
			$defaultValue = $column->getSelectionDefault();
			return $defaultValue !== null && $defaultValue !== '' && $defaultValue !== '[]';
		}
		return $value !== [];
	}

	/**
	 * @param Column $column
	 * @param string|array|int|float|bool|null $value
	 * @return array|string|int|float|null
	 */
	private function parseValueByColumnType(Column $column, $value = null) {
		try {
			$columnBusiness = $this->columnsHelper->getColumnBusinessObject($column);
			if ($columnBusiness->canBeParsed($value, $column)) {
				return json_decode($columnBusiness->parseValue($value, $column), true);
			}
		} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
			$this->logger->debug('Column type business class not found', ['exception' => $e]);
		}
		$this->logger->warning('Value could not be parsed for column ' . $column->getTitle(), [$value]);
		return null;
	}

	/**
	 * @param int $columnId
	 * @param Column[] $columns
	 * @return Column|null
	 */
	private function getColumnFromColumnsArray(int $columnId, array $columns): ?Column {
		foreach ($columns as $column) {
			if ($column->getId() === $columnId) {
				return $column;
			}
		}
		return null;
	}

	/**
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	private function getRowById(int $rowId): Row2 {
		if (isset($this->tmpRows[$rowId])) {
			return $this->tmpRows[$rowId];
		}

		try {
			if ($this->row2Mapper->getTableIdForRow($rowId) === null) {
				$e = new \Exception('No table id in row, but needed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			$row = $this->row2Mapper->find($rowId, $this->columnMapper->findAllByTable($this->row2Mapper->getTableIdForRow($rowId)));
			$row->markAsLoaded();
		} catch (InternalError|DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (NotFoundError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		$this->tmpRows[$rowId] = $row;
		return $row;
	}

	/**
	 * Update multiple cells in a row
	 *
	 * @param int $id
	 * @param int|null $viewId
	 * @param list<array{columnId: string|int, value: mixed}>|RowObjectInput $data cells, or the object shape, which is validated strictly
	 * @param string $userId
	 * @return Row2
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @noinspection DuplicatedCode
	 */
	public function updateSet(
		int $id,
		?int $viewId,
		array|RowObjectInput $data,
		string $userId,
		?int $tableId,
	): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		if ($this->userId === null || ($this->userId === '' && !$this->isPublicContext)) {
			$e = new \Exception('No user id in context, but needed.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		try {
			$item = $this->getRowById($id);
		} catch (InternalError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (NotFoundError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		if ($viewId) {
			// security
			if (!$this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)) {
				$e = new \Exception('Row not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			if (!$this->permissionsService->canUpdateRowsByViewId($viewId, $userId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			try {
				$view = $this->viewMapper->find($viewId);
			} catch (InternalError|MultipleObjectsReturnedException|Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// is row in view?
			if (!$this->row2Mapper->isRowInViewPresent($id, $view, $userId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// fetch all needed columns
			try {
				$columns = $this->inViewOrder($this->columnMapper->findAll($view->getColumnIds()), $view);
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			$tableId ??= $item->getTableId();
			if ($tableId !== $item->getTableId()) {
				$e = new \Exception('Row does not belong to table with id ' . $tableId);
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// security
			if (!$this->permissionsService->canReadRowsByElementId($item->getTableId(), 'table', $userId)) {
				$e = new \Exception('Row not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			if (!$this->permissionsService->canUpdateRowsByTableId($tableId, $userId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			try {
				$columns = $this->inTableOrder($this->columnMapper->findAllByTable($tableId), $this->tableMapper->find($tableId));
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (MultipleObjectsReturnedException|Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		}

		$previousData = $item->getData();
		$isObjectShape = $data instanceof RowObjectInput;
		if ($data instanceof RowObjectInput) {
			$this->refuseOutdatedWrite($data, $item);
		}
		[$data, $conversionErrors] = $this->toRowDataInput($data, $columns, $view ?? null, $previousData ?? []);
		$data = $this->cleanupAndValidateData($data, $columns, $item->getTableId(), $viewId, $id, $conversionErrors);

		foreach ($data as $entry) {
			// Check whether the column of which the value should change is part of the table / view
			$column = $this->getColumnFromColumnsArray($entry['columnId'], $columns);
			if ($column) {
				$item->insertOrUpdateCell($entry);
			} else {
				$this->logger->warning('Column to update row not found, will continue and ignore this.');
			}
		}

		$updatedRow = $this->row2Mapper->update($item, $this->userId);
		$aliasColumns = isset($view) ? $this->columnMapper->findAllByTable($item->getTableId()) : $columns;
		$this->attachAliasPayload($updatedRow, $aliasColumns);

		try {
			$isChanged = $updatedRow->getData() !== $previousData;
			// an object-shape write sends the whole row as it was read, mostly unchanged
			if ($isChanged || !$isObjectShape) {
				$this->eventDispatcher->dispatchTyped(new RowUpdatedEvent($updatedRow, $previousData));
			}

			if ($isChanged) {
				$this->activityManager->triggerEvent(
					objectType: ActivityManager::TABLES_OBJECT_ROW,
					object: $updatedRow,
					subject: ActivityManager::SUBJECT_ROW_UPDATE,
					additionalParams: [
						'before' => $previousData,
						'after' => $updatedRow->getData(),
					],
					author: $this->userId
				);
				$this->notificationHelper->sendNotification(
					objectType: ActivityManager::TABLES_OBJECT_ROW,
					object: $updatedRow,
					subject: ActivityManager::SUBJECT_ROW_UPDATE,
					additionalParams: [
						'before' => $previousData,
						'after' => $updatedRow->getData(),
					],
					author: $this->userId
				);
			}
		} finally {
			$this->rowVisibility->forget($updatedRow->getId());
		}

		return $this->filterRowResult($view ?? null, $updatedRow);
	}

	/**
	 * @param int $id
	 * @param int|null $viewId
	 * @param string $userId
	 * @return Row2
	 *
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @noinspection DuplicatedCode
	 */
	public function delete(int $id, ?int $viewId, string $userId, ?int $tableId = null): Row2 {
		try {
			$item = $this->getRowById($id);
		} catch (InternalError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (NotFoundError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		if ($viewId) {
			// security
			if (!$this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)) {
				$e = new \Exception('Row not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			if (!$this->permissionsService->canDeleteRowsByViewId($viewId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			try {
				$view = $this->viewMapper->find($viewId);
			} catch (InternalError|DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			if (!$this->row2Mapper->isRowInViewPresent($id, $view, $userId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			if ($tableId !== null && $tableId !== $item->getTableId()) {
				$e = new \Exception('Row does not belong to table with id ' . $tableId);
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			// security
			if (!$this->permissionsService->canReadRowsByElementId($item->getTableId(), 'table', $userId)) {
				$e = new \Exception('Row not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			if (!$this->permissionsService->canDeleteRowsByTableId($item->getTableId(), $userId)) {
				$e = new \Exception('Update row is not allowed.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		}

		try {
			$columns = $this->loadColumnsForData($item->getData() ?? []);
			// Delete activities and notifications only learn their view recipients from this snapshot, because the
			// row is gone when they are sent. Any other code path deleting rows has to take the snapshot first.
			$this->activityManager->snapshotRowVisibility($item);
			$deletedRow = $this->row2Mapper->delete($item);
			$this->attachAliasPayload($item, $columns);

			$event = new RowDeletedEvent($item, $item->getData());

			$this->eventDispatcher->dispatchTyped($event);
			$this->activityManager->triggerEvent(
				objectType: ActivityManager::TABLES_OBJECT_ROW,
				object: $deletedRow,
				subject: ActivityManager::SUBJECT_ROW_DELETE,
				author: $userId,
			);
			$this->notificationHelper->sendNotification(
				objectType: ActivityManager::TABLES_OBJECT_ROW,
				object: $deletedRow,
				subject: ActivityManager::SUBJECT_ROW_DELETE,
				author: $this->userId,
			);

			return $this->filterRowResult($view ?? null, $deletedRow);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} finally {
			$this->rowVisibility->forget($id);
		}
	}

	/**
	 * @param int $tableId
	 * @param null|string $userId
	 *
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function deleteAllByTable(int $tableId, ?string $userId = null): void {
		// security
		if (!$this->permissionsService->canDeleteRowsByTableId($tableId, $userId)) {
			throw new PermissionError('delete all rows for table id = ' . $tableId . ' is not allowed.');
		}

		$columns = $this->columnMapper->findAllByTable($tableId);

		$this->row2Mapper->deleteAllForTable($tableId, $columns);
	}

	/**
	 * This deletes all data for a column, eg if the columns gets removed
	 *
	 * >>> SECURITY <<<
	 * We do not check if you are allowed to remove this data. That has to be
	 * done before! Why? Mostly this check will have be run before and we can
	 * pass this here due to performance reasons.
	 *
	 * @param Column $column
	 * @throws InternalError
	 */
	public function deleteColumnDataFromRows(Column $column):void {
		$this->row2Mapper->deleteDataForColumn($column);
	}

	/**
	 * @param int $tableId
	 * @param string|null $userId
	 * @return int
	 *
	 * @throws PermissionError
	 */
	public function getRowsCount(int $tableId, ?string $userId = null): int {
		if ($this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
			return $this->row2Mapper->countRowsForTable($tableId);
		} else {
			throw new PermissionError('no read access for counting to table id = ' . $tableId);
		}
	}

	/**
	 * @param int[] $tableIds
	 * @return array<int, int>
	 */
	public function getRowsCountForTables(array $tableIds): array {
		$readableTableIds = array_values(array_filter(
			$tableIds,
			fn (int $tableId): bool => $this->permissionsService->canReadRowsByElementId($tableId, 'table'),
		));

		$counts = $this->row2Mapper->countRowsForTables($readableTableIds);

		$result = [];
		foreach ($tableIds as $tableId) {
			$result[$tableId] = $counts[$tableId] ?? 0;
		}
		return $result;
	}

	/**
	 * @param View $view
	 * @param string $userId
	 * @return int
	 *
	 * @throws PermissionError
	 */
	public function getViewRowsCount(View $view, string $userId): int {
		if ($this->permissionsService->canReadRowsByElementId($view->getId(), 'view', $userId)) {
			try {
				return $this->row2Mapper->countRowsForView($view, $userId);
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				return 0;
			}
		} else {
			throw new PermissionError('no read access for counting to view id = ' . $view->getId());
		}
	}

	/**
	 * @param int $rowId
	 * @param int $viewId
	 * @param string $userId
	 * @return bool
	 *
	 * @throws PermissionError
	 */
	public function isRowInViewPresent(int $rowId, int $viewId, string $userId): bool {
		if (!$this->permissionsService->canReadRowsByElementId($viewId, 'view', $userId)) {
			$e = new \Exception('Row not found.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$view = $this->viewMapper->find($viewId);
		return $this->row2Mapper->isRowInViewPresent($rowId, $view, $userId);
	}

	private function filterRowResult(?View $view, Row2 $row): Row2 {
		if ($view === null) {
			return $row;
		}

		$columnIds = $view->getColumnIds();
		$row->filterDataByColumns($columnIds);
		$row->filterDataByAliasByColumns($columnIds);

		return $row;
	}

	/**
	 * The columns in the order the table shows them: as its column order lists them, then
	 * the columns it does not list in the order they were created.
	 *
	 * @param Column[] $columns
	 * @return list<Column>
	 */
	private function inTableOrder(array $columns, Table $table): array {
		return $this->inOrder($columns, $table->getColumnOrderArray());
	}

	/**
	 * The columns in the order the view shows them, by the order of its column settings.
	 *
	 * @param Column[] $columns
	 * @return list<Column>
	 */
	private function inViewOrder(array $columns, View $view): array {
		return $this->inOrder($columns, $view->getColumnsArray());
	}

	/**
	 * @param Column[] $columns
	 * @param int[] $orderedIds the ids that come first, in this order; the other columns
	 *                          follow by id, which is the order in which they were created
	 * @return list<Column>
	 */
	private function inOrder(array $columns, array $orderedIds): array {
		$position = array_flip(array_values($orderedIds));
		usort($columns, static fn (Column $a, Column $b): int
			=> [isset($position[$a->getId()]) ? 0 : 1, $position[$a->getId()] ?? 0, $a->getId()]
			<=> [isset($position[$b->getId()]) ? 0 : 1, $position[$b->getId()] ?? 0, $b->getId()]);
		return $columns;
	}

	/**
	 * @param Row2[] $rows
	 * @param Column[] $columns
	 */
	private function attachAliasPayloads(array $rows, array $columns): void {
		$aliasByColumnId = $this->buildAliasByColumnId($columns);
		$columnsByAlias = $this->buildColumnsByAlias($columns, $aliasByColumnId);
		foreach ($rows as $row) {
			$this->attachAliasPayloadByAlias($row, $aliasByColumnId, $columnsByAlias);
		}
	}

	/**
	 * @param Column[] $columns
	 */
	private function attachAliasPayload(Row2 $row, array $columns): void {
		$aliasByColumnId = $this->buildAliasByColumnId($columns);
		$this->attachAliasPayloadByAlias($row, $aliasByColumnId, $this->buildColumnsByAlias($columns, $aliasByColumnId));
	}

	/**
	 * @param Column[] $columns
	 * @param array<int, string> $aliasByColumnId
	 * @return array<string, Column>
	 */
	private function buildColumnsByAlias(array $columns, array $aliasByColumnId): array {
		$columnsByAlias = [];
		foreach ($columns as $column) {
			$columnsByAlias[$aliasByColumnId[$column->getId()] ?? ('column_' . $column->getId())] = $column;
		}
		return $columnsByAlias;
	}

	/**
	 * The rows of one call share the same alias maps, so that a long listing does not hold
	 * a copy per row.
	 *
	 * @param array<int, string> $aliasByColumnId
	 * @param array<string, Column> $columnsByAlias
	 */
	private function attachAliasPayloadByAlias(Row2 $row, array $aliasByColumnId, array $columnsByAlias): void {
		$row->setColumnsByAlias($columnsByAlias);

		$data = $row->getData() ?? [];
		if ($data === []) {
			$row->setDataByAlias([]);
			return;
		}

		$dataByAlias = [];
		foreach ($data as $cell) {
			$columnId = (int)$cell['columnId'];
			$alias = $aliasByColumnId[$columnId] ?? ('column_' . $columnId);
			$dataByAlias[$alias] = [
				'columnId' => $columnId,
				'value' => $cell['value'],
			];
		}

		$row->setDataByAlias($dataByAlias);
	}

	/**
	 * Loads Column entities for the column IDs found in a row's data cells,
	 * skipping meta column IDs (<= 0).
	 *
	 * @param array<array{columnId: int|string, value: mixed}> $data
	 * @return Column[]
	 */
	private function loadColumnsForData(array $data): array {
		$columnIds = array_values(array_unique(array_map(static fn (array $cell): int => (int)$cell['columnId'], $data)));
		$columnIds = array_values(array_filter($columnIds, static fn (int $id): bool => $id > 0));
		return $columnIds === [] ? [] : $this->columnMapper->findAll($columnIds);
	}

	/**
	 * Builds a map of column ID => technical name for alias resolution.
	 *
	 * @param Column[] $columns
	 * @return array<int, string>
	 */
	private function buildAliasByColumnId(array $columns): array {
		$aliasByColumnId = [];
		foreach ($columns as $column) {
			$technicalName = $column->getTechnicalName();
			if ($technicalName !== null && $technicalName !== '') {
				$aliasByColumnId[$column->getId()] = $technicalName;
			}
		}
		return $aliasByColumnId;
	}

	/**
	 * @param Table $table
	 * @param array $row
	 *
	 * @return int
	 *
	 * @throws InternalError
	 */
	public function importRow(Table $table, array $row): int {
		$tableId = $table->getId();
		$owner = $table->getOwnership();
		if ($tableId === null || $owner === null) {
			throw new \InvalidArgumentException('An imported row requires a stored destination table and owner.');
		}

		$archivedUuid = $row['uuid'] ?? null;
		$archivedUuid = is_string($archivedUuid) && UuidV7::isValid($archivedUuid) ? strtolower($archivedUuid) : null;

		$sleeve = new RowSleeve();
		$sleeve->setTableId($tableId);
		$sleeve->setCreatedBy($owner);
		$sleeve->setCreatedAt($row['createdAt']);
		$sleeve->setLastEditBy($owner);
		$sleeve->setLastEditAt($row['lastEditAt']);
		try {
			return $this->row2Mapper->importSleeve($sleeve, $archivedUuid)->getId();
		} catch (\Exception $e) {
			$this->logger->error('userMigrationImport insert error: ' . $e->getMessage());
			throw new InternalError('userMigrationImport insert error: ' . $e->getMessage());
		}
	}

	/**
	 * validate column value constraints (textMaxLength, numberMin, numberMax).
	 *
	 * @param Column $column
	 * @param mixed $value
	 *
	 * @throws BadRequestError
	 */
	private function validateColumnValueLimits(Column $column, $value): void {
		$textMaxLength = $column->getTextMaxLength();
		if ($textMaxLength !== null && is_string($value) && mb_strlen($value) > $textMaxLength) {
			throw new BadRequestError('Value for column ' . $column->getTitle() . ' exceeds maximum length of ' . $textMaxLength);
		}
		$numberMin = $column->getNumberMin();
		if ($numberMin !== null && is_numeric($value) && $value < $numberMin) {
			throw new BadRequestError('Value for column ' . $column->getTitle() . ' is less than minimum allowed value of ' . $numberMin);
		}
		$numberMax = $column->getNumberMax();
		if ($numberMax !== null && is_numeric($value) && $value > $numberMax) {
			throw new BadRequestError('Value for column ' . $column->getTitle() . ' exceeds maximum allowed value of ' . $numberMax);
		}
	}
}
