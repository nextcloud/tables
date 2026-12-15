<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTime;
use Exception;
use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Constants\ColumnType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\SelectionOptions;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\Title;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesColumn from ResponseDefinitions
 */
class ColumnService extends SuperService {
	/** @var array<int, int[]> Per-request cache of sorted column-id order, keyed by tableId. */
	private array $columnOrderCache = [];

	public function __construct(
		PermissionsService $permissionsService,
		LoggerInterface $logger,
		?string $userId,
		private readonly ColumnMapper $mapper,
		private readonly TableMapper $tableMapper,
		private readonly ViewService $viewService,
		private readonly RowService $rowService,
		private readonly ActivityManager $activityManager,
		private readonly NotificationHelper $notificationHelper,
		private readonly IL10N $l,
		private readonly UserHelper $userHelper,
		private readonly ColumnDtoValidator $columnDtoValidator,
		private readonly AuditLogServiceInterface $auditLogService,
	) {
		parent::__construct($logger, $userId, $permissionsService);
	}

	/**
	 * @return Column[]
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function findAllByTable(int $tableId, ?string $userId = null, ?Table $table = null): array {
		if ($this->permissionsService->canReadColumnsByTableId($tableId, $userId)) {
			try {
				$columns = $this->enhanceColumns($this->mapper->findAllByTable($tableId));

				// Apply table-level default column order when set.
				// Use a per-request cache to avoid a redundant DB fetch when the
				// caller did not pass the Table entity and the TableMapper cache
				// is cold (e.g. CLI/migration paths with $userId = '').
				if (!array_key_exists($tableId, $this->columnOrderCache)) {
					$entity = $table ?? $this->tableMapper->find($tableId);
					$this->columnOrderCache[$tableId] = $entity->getColumnOrderArray();
				}
				$columnOrder = $this->columnOrderCache[$tableId];
				if (!empty($columnOrder)) {
					$indexed = [];
					foreach ($columns as $column) {
						$indexed[$column->getId()] = $column;
					}
					$ordered = [];
					foreach ($columnOrder as $id) {
						if (isset($indexed[$id])) {
							$ordered[] = $indexed[$id];
							unset($indexed[$id]);
						}
					}
					// append any columns not listed in the order (e.g. newly added)
					foreach ($indexed as $column) {
						$ordered[] = $column;
					}
					return $ordered;
				}

				return $columns;
			} catch (\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new PermissionError('no read access to table id = ' . $tableId);
		}
	}

	/**
	 * @throws InternalError
	 * @throws PermissionError
	 * @return Column[]
	 */
	public function findAllByManagedView(View $view, string $userId): array {
		if ($this->permissionsService->canManageView($view, $userId)) {
			try {
				return $this->enhanceColumns($this->mapper->findAllByTable($view->getTableId()), $view);
			} catch (\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new PermissionError('no manage access to view id = ' . $view->getId());
		}
	}

	/**
	 * @param int $viewId
	 * @param string|null $userId
	 * @return Column[]
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function findAllByView(int $viewId, ?string $userId = null): array {
		// No need to check for columns outside the view since they cannot be addressed
		try {
			$view = $this->viewService->find($viewId, true, $userId);
		} catch (InternalError|MultipleObjectsReturnedException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (PermissionError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		$this->rowService->assertTemplateView($view);
		$viewColumns = $this->mapper->findAll($view->getColumnIds());

		return $this->enhanceColumns($viewColumns, $view);
	}

	/**
	 * @param Column[] $columns
	 * @return TablesColumn[]
	 */
	public function formatColumns(array $columns): array {
		return array_map(fn (Column $item) => $item->jsonSerialize(), $columns);
	}

	/**
	 * @param Column[] $columns
	 * @return array
	 */
	public function formatColumnsForPublicShare(array $columns): array {
		return array_map(static function (Column $column): array {
			$columnData = $column->jsonSerialize();
			unset($columnData['tableId']);
			unset($columnData['createdBy']);
			unset($columnData['createdByDisplayName']);
			unset($columnData['lastEditBy']);
			unset($columnData['lastEditByDisplayName']);
			return $columnData;
		}, $columns);
	}

	/**
	 * @throws NotFoundError
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function find(int $id, ?string $userId = null): Column {
		try {
			/** @var Column $column */
			$column = $this->mapper->find($id);

			// security
			if (!$this->permissionsService->canReadColumnsByTableId($column->getTableId(), $userId)) {
				throw new PermissionError('PermissionError: can not read column with id ' . $id);
			}

			return $this->enhanceColumn($column);
		} catch (DoesNotExistException $e) {
			$this->logger->warning($e->getMessage());
			throw new NotFoundError($e->getMessage());
		} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * @noinspection DuplicatedCode
	 *
	 * @param string|null $userId
	 * @param int|null $tableId
	 * @param int|null $viewId
	 * @param ColumnDto $columnDto
	 * @param array $selectedViewIds
	 * @return Column
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws PermissionError|NotFoundError
	 */
	public function create(
		?string $userId,
		?int $tableId,
		?int $viewId,
		ColumnDto $columnDto,
		array $selectedViewIds = [],
	):Column {
		if (ColumnType::tryFrom($columnDto->getType()) === null) {
			throw new BadRequestError('Column type ' . $columnDto->getType() . ' does not exist.');
		}
		$this->columnDtoValidator->validate($columnDto, true);
		$columnTitle = $this->normalizeTitle($columnDto->getTitle(), true);
		if ($columnTitle === null) {
			throw new BadRequestError('Title is missing.');
		}

		// security
		if ($viewId) {
			try {
				$view = $this->viewService->find($viewId, true, $userId);
			} catch (InternalError|MultipleObjectsReturnedException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (PermissionError $e) {
				throw new PermissionError('Can not load given view, no permission.');
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			try {
				$table = $this->tableMapper->find($view->getTableId());
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} elseif ($tableId) {
			try {
				$table = $this->tableMapper->find($tableId);
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new InternalError('Cannot create column without table or view in context');
		}

		if (!$this->permissionsService->canCreateColumns($table, $userId)) {
			throw new PermissionError('create column for the table id = ' . $table->getId() . ' is not allowed.');
		}

		// Add number to title to avoid duplicate
		$columns = $this->mapper->findAllByTable($table->getId());
		$i = 1;
		$newTitle = $columnTitle;
		while (true) {
			$found = false;
			foreach ($columns as $column) {
				if ($column->getTitle() === $newTitle) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				break;
			}
			$newTitle = $columnTitle . ' (' . $i . ')';
			$i++;
		}

		$this->validateCustomSettings($columnDto->getCustomSettings());

		$item = Column::fromDto($columnDto);
		$item->setTitle($newTitle);
		$item->setTableId($table->getId());
		$item->setCustomSettings($this->authorizeRelationTarget($item->getCustomSettings(), $userId));
		$this->compileTemplateColumn($item, $columns);
		$this->updateMetadata($item, $userId, true);

		try {
			$viewUpdates = [];
			$entity = $this->rowService->withTemplateWriteTransaction($item->getTableId(), function () use ($item, $userId, $viewId, $selectedViewIds, &$viewUpdates): Column {
				$this->compileTemplateColumn($item, $this->mapper->findAllByTable($item->getTableId()));
				$entity = $this->mapper->insert($item);
				if ($entity->getSubtype() === Column::SUBTYPE_TEXT_TEMPLATE) {
					$this->rowService->recalculateTemplateColumn($entity, (string)($userId ?? $this->userId));
					if ($entity->getTechnicalName() === null || $entity->getTechnicalName() === '') {
						$entity->setTechnicalName($this->buildDefaultTechnicalName($entity->getId()));
						$entity = $this->mapper->update($entity);
					}
					$targetViews = array_unique(array_map(intval(...), array_merge($viewId ? [$viewId] : [], $selectedViewIds)));
					foreach ($targetViews as $targetViewId) {
						$viewUpdates[] = $this->viewService->addCalculatedColumnToViewInTransaction($targetViewId, $entity, $userId);
					}
				}
				return $entity;
			});
		} catch (\OCP\DB\Exception $e) {
			$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
		}
		if ($entity->getTechnicalName() === null || $entity->getTechnicalName() === '') {
			$entity->setTechnicalName($this->buildDefaultTechnicalName($entity->getId()));
			try {
				$entity = $this->mapper->update($entity);
			} catch (\OCP\DB\Exception $e) {
				$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		}
		if ($entity->getSubtype() === Column::SUBTYPE_TEXT_TEMPLATE) {
			$this->viewService->notifyCalculatedColumnAddedToViews($viewUpdates);
		} else {
			if (isset($view) && $view) {
				// Add columns to view(s)
				$this->viewService->addColumnToView($view, $entity, $userId);
			}
			foreach ($selectedViewIds as $viewId) {
				try {
					$view = $this->viewService->find($viewId);
				} catch (InternalError|MultipleObjectsReturnedException $e) {
					$this->logger->error($e->getMessage(), ['exception' => $e]);
					throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
				} catch (PermissionError) {
					throw new PermissionError('Can not add column to view, no permission.');
				} catch (DoesNotExistException $e) {
					$this->logger->error($e->getMessage(), ['exception' => $e]);
					throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
				}

				$this->viewService->addColumnToView($view, $entity, $userId);
			}
		}

		$this->activityManager->triggerEvent(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $entity,
			subject: ActivityManager::SUBJECT_COLUMN_CREATE,
			author: $userId ?? $this->userId,
		);
		$this->notificationHelper->sendNotification(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $entity,
			subject: ActivityManager::SUBJECT_COLUMN_CREATE,
			author: $userId ?? $this->userId,
		);

		return $this->enhanceColumn($entity);
	}

	/**
	 * @noinspection DuplicatedCode
	 * @param int $columnId
	 * @param int|null $tableId
	 * @param string|null $userId
	 * @param ColumnDto $columnDto
	 * @return Column
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function update(
		int $columnId,
		?string $userId,
		ColumnDto $columnDto,
	):Column {
		try {
			/** @var Column $item */
			$item = $this->mapper->find($columnId);

			// security
			if (!$this->permissionsService->canUpdateColumnsByTableId($item->getTableId())) {
				throw new PermissionError('update column id = ' . $columnId . ' is not allowed.');
			}
			try {
				$updatedColumn = $this->rowService->withTemplateWriteTransaction($item->getTableId(), function () use ($columnId, $columnDto, $userId): Column {
					$item = $this->mapper->find($columnId);
					if (!$this->permissionsService->canUpdateColumnsByTableId($item->getTableId())) {
						throw new PermissionError('update column id = ' . $columnId . ' is not allowed.');
					}
					$calculator = new TemplateCalculationService();
					$previousDefault = $calculator->sourceDefault($item);
					// Initially support creation and template editing, not conversion of existing columns.
					$wasTemplate = $item->getSubtype() === Column::SUBTYPE_TEXT_TEMPLATE;
					$willBeTemplate = ($columnDto->getSubtype() ?? $item->getSubtype()) === Column::SUBTYPE_TEXT_TEMPLATE;
					if ($wasTemplate !== $willBeTemplate || ($wasTemplate && $columnDto->getType() !== null && $columnDto->getType() !== Column::TYPE_TEXT)) {
						throw new BadRequestError($this->l->t('Conversion to or from calculated text columns is not supported.'));
					}
					$this->columnDtoValidator->validate($columnDto);
					if (($columnDto->getType() !== null && $columnDto->getType() !== $item->getType())
						|| ($columnDto->getSubtype() !== null && $columnDto->getSubtype() !== $item->getSubtype())) {
						$this->assertTemplateSourceUnused($item);
					}
					$title = $this->normalizeTitle($columnDto->getTitle(), false);

					if ($title !== null) {
						$item->setTitle($title);
					}
					if ($columnDto->getTechnicalName() !== null) {
						$item->setTechnicalName($columnDto->getTechnicalName());
					}
					if ($columnDto->getType() !== null) {
						$item->setType($columnDto->getType());
					}
					if ($columnDto->getSubtype() !== null) {
						$item->setSubtype($columnDto->getSubtype());
					}
					if ($columnDto->getNumberPrefix() !== null) {
						$item->setNumberPrefix($columnDto->getNumberPrefix());
					}
					if ($columnDto->getNumberSuffix() !== null) {
						$item->setNumberSuffix($columnDto->getNumberSuffix());
					}
					if ($columnDto->isMandatory() !== null) {
						$item->setMandatory($columnDto->isMandatory());
					}
					$item->setDescription($columnDto->getDescription());
					$item->setTextDefault($columnDto->getTextDefault());
					$item->setTextAllowedPattern($columnDto->getTextAllowedPattern());
					$item->setTextMaxLength($columnDto->getTextMaxLength());
					$item->setTextUnique($columnDto->getTextUnique());
					$item->setNumberDefault($columnDto->getNumberDefault());
					$item->setNumberMin($columnDto->getNumberMin());
					$item->setNumberMax($columnDto->getNumberMax());
					$item->setNumberDecimals($columnDto->getNumberDecimals());
					if ($columnDto->getSelectionOptions() !== null || $columnDto->getSelectionDefault() !== null) {
						$selectionOptions = SelectionOptions::createFromInputJsonString(
							$columnDto->getSelectionOptions(),
							$columnDto->getSelectionDefault(),
						);
						$selectionOptions->assignServerManagedUuids($item->getSelectionOptionsCollection());
						$item->setSelectionOptionsCollection($selectionOptions);
					}
					$item->setDatetimeDefault($columnDto->getDatetimeDefault());

					if ($columnDto->getUsergroupDefault() !== null) {
						$item->setUsergroupDefault($columnDto->getUsergroupDefault());
					}
					$item->setUsergroupMultipleItems($columnDto->getUsergroupMultipleItems());
					$item->setUsergroupSelectUsers($columnDto->getUsergroupSelectUsers());
					$item->setUsergroupSelectGroups($columnDto->getUsergroupSelectGroups());
					$item->setUsergroupSelectTeams($columnDto->getUsergroupSelectTeams());
					$item->setShowUserStatus($columnDto->getShowUserStatus());
					$this->validateCustomSettings($columnDto->getCustomSettings());
					$previousSettings = $item->getCustomSettingsArray();
					$item->setCustomSettings($this->authorizeRelationTarget($columnDto->getCustomSettings(), $userId, $item->getCustomSettings()));
					$this->compileTemplateColumn($item, $this->mapper->findAllByTable($item->getTableId()), $previousSettings);

					$this->updateMetadata($item, $userId);
					$updatedColumn = $this->mapper->update($item);
					if ($updatedColumn->getSubtype() === Column::SUBTYPE_TEXT_TEMPLATE) {
						$this->rowService->recalculateTemplateColumn($updatedColumn, (string)($userId ?? $this->userId));
					} elseif ($previousDefault !== $calculator->sourceDefault($updatedColumn)) {
						foreach ($this->mapper->findAllByTable($updatedColumn->getTableId()) as $candidate) {
							if ($candidate->getSubtype() === Column::SUBTYPE_TEXT_TEMPLATE && in_array($updatedColumn->getId(), $candidate->getCustomSettingsArray()['bindings'] ?? [], true)) {
								$this->rowService->recalculateTemplateColumn($candidate, (string)($userId ?? $this->userId));
							}
						}
					}
					return $updatedColumn;
				});

				$this->activityManager->triggerEvent(
					objectType: ActivityManager::TABLES_OBJECT_COLUMN,
					object: $updatedColumn,
					subject: ActivityManager::SUBJECT_COLUMN_UPDATE,
					author: $userId ?? $this->userId,
				);
				$this->notificationHelper->sendNotification(
					objectType: ActivityManager::TABLES_OBJECT_COLUMN,
					object: $updatedColumn,
					subject: ActivityManager::SUBJECT_COLUMN_UPDATE,
					author: $userId ?? $this->userId,
				);

				return $this->enhanceColumn($updatedColumn);
			} catch (\OCP\DB\Exception $e) {
				$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
			}
		} catch (BadRequestError|PermissionError|NotFoundError $e) {
			throw $e;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/** Reject removal or incompatible type changes of a referenced source. */
	private function assertTemplateSourceUnused(Column $source): void {
		foreach ($this->mapper->findAllByTable($source->getTableId()) as $candidate) {
			if ($candidate->getSubtype() !== Column::SUBTYPE_TEXT_TEMPLATE) {
				continue;
			}
			$bindings = $candidate->getCustomSettingsArray()['bindings'] ?? [];
			if (in_array($source->getId(), $bindings, true)) {
				throw new BadRequestError($this->l->t('Column is referenced by calculated column "%s".', [$candidate->getTitle()]));
			}
		}
	}

	/** Compile only template subtype settings; never persist supplied binding IDs. */
	private function compileTemplateColumn(Column $column, array $columns, array $previous = []): void {
		if ($column->getSubtype() !== Column::SUBTYPE_TEXT_TEMPLATE) {
			return;
		}
		if ($column->getType() !== Column::TYPE_TEXT || $column->getMandatory() || $column->getTextUnique()) {
			throw new BadRequestError($this->l->t('Calculated columns must be optional, non-unique text columns.'));
		}
		try {
			$settings = (new TemplateCalculationService())->compileSettings(
				$column->getCustomSettingsArray(),
				$columns,
				$column->getId(),
				$previous,
			);
			$column->setCustomSettings(json_encode($settings, JSON_THROW_ON_ERROR));
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e instanceof \OCA\Tables\Errors\TemplateCalculationError ? $e->localize($this->l) : $e->getMessage(), 0, $e);
		}
	}

	/**
	 * Validate custom settings
	 *
	 * @param string|null $customSettings JSON encoded custom settings
	 * @throws BadRequestError
	 */
	private function validateCustomSettings(?string $customSettings): void {
		if ($customSettings === null) {
			return;
		}

		$settings = json_decode($customSettings, true);
		if (!is_array($settings)) {
			return;
		}

		if (isset($settings['width'])) {
			$width = $settings['width'];
			if (!is_numeric($width) || $width < 50 || $width > 1000) {
				$translatedMessage = $this->l->t('Column width must be between %1$s and %2$s.', [50, 1000]);
				throw new BadRequestError(
					$translatedMessage,
					0,
					null,
					$translatedMessage
				);
			}
		}

		if (isset($settings['showPreview']) && !is_bool($settings['showPreview'])) {
			$translatedMessage = $this->l->t('Show preview must be a boolean value.');
			throw new BadRequestError(
				$translatedMessage,
				0,
				null,
				$translatedMessage
			);
		}

		if (isset($settings['imagePreviewSize'])) {
			$size = $settings['imagePreviewSize'];
			if (!is_numeric($size) || $size < 32 || $size > 192) {
				$translatedMessage = $this->l->t('Image preview size must be between %1$s and %2$s.', [32, 192]);
				throw new BadRequestError(
					$translatedMessage,
					0,
					null,
					$translatedMessage
				);
			}
		}
	}

	private function hasRelationTarget(array $settings): bool {
		return !empty($settings[Column::RELATION_TYPE])
			&& !empty($settings[Column::RELATION_TARGET_ID])
			&& !empty($settings[Column::RELATION_LABEL_COLUMN]);
	}

	/**
	 * @return array{type: string, targetId: int, labelColumn: int}|null
	 */
	private function parseRelationTarget(?string $customSettings): ?array {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		if (!is_array($settings) || !$this->hasRelationTarget($settings)) {
			return null;
		}

		return [
			'type' => (string)$settings[Column::RELATION_TYPE],
			'targetId' => (int)$settings[Column::RELATION_TARGET_ID],
			'labelColumn' => (int)$settings[Column::RELATION_LABEL_COLUMN],
		];
	}

	private function setRelationTargetAuthor(?string $customSettings, ?string $userId): ?string {
		if ($customSettings === null) {
			return null;
		}
		$settings = json_decode($customSettings, true);
		if (!is_array($settings)) {
			return $customSettings;
		}

		unset($settings[Column::RELATION_TARGET_SET_BY]);
		if ((string)$userId !== '' && $this->hasRelationTarget($settings)) {
			$settings[Column::RELATION_TARGET_SET_BY] = $userId;
		}

		return json_encode($settings, JSON_THROW_ON_ERROR);
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function authorizeRelationTarget(?string $customSettings, ?string $userId, ?string $storedSettings = null): ?string {
		$target = $this->parseRelationTarget($customSettings);
		if ($target !== null && $target === $this->parseRelationTarget($storedSettings)) {
			return $this->setRelationTargetAuthor($customSettings, $this->getRelationTargetAuthor($storedSettings));
		}
		if ($target !== null) {
			$this->assertCanReadRelationTarget($target['type'], $target['targetId'], $target['labelColumn'], $userId);
		}
		return $this->setRelationTargetAuthor($customSettings, $userId);
	}

	private function getRelationTargetAuthor(?string $customSettings): ?string {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		return is_array($settings) && isset($settings[Column::RELATION_TARGET_SET_BY]) ? (string)$settings[Column::RELATION_TARGET_SET_BY] : null;
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertCanReadRelationTarget(string $relationType, int $targetId, int $labelColumnId, ?string $userId): void {
		if (!in_array($relationType, [Column::RELATION_TYPE_TABLE, Column::RELATION_TYPE_VIEW], true)) {
			throw new BadRequestError('Unknown relation type ' . $relationType . '.');
		}
		if (!$this->permissionsService->canReadRelationTarget($relationType, $targetId, $userId)) {
			throw new PermissionError('No permission to use ' . $relationType . ' ' . $targetId . ' as relation target.');
		}

		if ($relationType === Column::RELATION_TYPE_VIEW) {
			$view = $this->viewService->find($targetId, true, $userId);
			if (!in_array($labelColumnId, $view->getColumnIds(), true)) {
				throw new BadRequestError('Relation label column does not belong to the relation target.');
			}
			return;
		}

		try {
			$labelColumn = $this->mapper->find($labelColumnId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception) {
			throw new BadRequestError('Relation label column does not belong to the relation target.');
		}
		if ($labelColumn->getTableId() !== $targetId) {
			throw new BadRequestError('Relation label column does not belong to the relation target.');
		}
	}

	private function normalizeTitle(?string $title, bool $required): ?string {
		if ($title === null) {
			if ($required) {
				throw new BadRequestError('Title is missing.');
			}
			return null;
		}

		try {
			return (string)new Title($title);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage(), 0, $e);
		}
	}

	private function updateMetadata(Column $column, ?string $userId, bool $setCreateData = false): void {
		if ($userId) {
			$column->setLastEditBy($userId);
		} else {
			if ($this->userId) {
				$column->setLastEditBy($this->userId);
			} else {
				$e = new Exception('Could not update LastEditBy, no user id given.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		$time = new DateTime();
		$column->setLastEditAt($time->format('Y-m-d H:i:s'));

		if ($setCreateData) {
			$column->setCreatedAt($time->format('Y-m-d H:i:s'));
			if ($userId) {
				$column->setCreatedBy($userId);
			} else {
				if ($this->userId) {
					$column->setCreatedBy($this->userId);
				} else {
					$e = new Exception('Could not update CreatedBy, no user id given.');
					$this->logger->error($e->getMessage(), ['exception' => $e]);
				}
			}
		}
	}

	/**
	 * @param int $id
	 * @param bool $skipRowCleanup
	 * @param null|string $userId
	 * @return Column
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function delete(int $id, bool $skipRowCleanup = false, ?string $userId = null): Column {
		try {
			/** @var Column $item */
			$item = $this->mapper->find($id);
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// security
		if (!$this->permissionsService->canDeleteColumnsByTableId($item->getTableId(), $userId)) {
			throw new PermissionError('delete column id = ' . $id . ' is not allowed.');
		}

		[$item, $viewUpdates] = $this->rowService->withTemplateWriteTransaction($item->getTableId(), function () use ($id, $skipRowCleanup, $userId): array {
			$item = $this->mapper->find($id);
			if (!$this->permissionsService->canDeleteColumnsByTableId($item->getTableId(), $userId)) {
				throw new PermissionError('delete column id = ' . $id . ' is not allowed.');
			}
			$table = null;
			if (!$skipRowCleanup) {
				$this->assertTemplateSourceUnused($item);
				try {
					$this->rowService->deleteColumnDataFromRows($item);
				} catch (InternalError $e) {
					$this->logger->error($e->getMessage(), ['exception' => $e]);
					throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
				}
				try {
					$table = $this->tableMapper->find($item->getTableId());
				} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
					$this->logger->error($e->getMessage(), ['exception' => $e]);
					throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
				}
			}

			try {
				$this->mapper->delete($item);
			} catch (\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			$viewUpdates = $skipRowCleanup ? [] : $this->viewService->removeColumnFromViewsInTransaction($id, $table);
			return [$item, $viewUpdates];
		});

		$this->activityManager->triggerEvent(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $item,
			subject: ActivityManager::SUBJECT_COLUMN_DELETE,
			author: $userId ?? $this->userId,
		);
		$this->notificationHelper->sendNotification(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $item,
			subject: ActivityManager::SUBJECT_COLUMN_DELETE,
			author: $userId ?? $this->userId,
		);

		if (!$skipRowCleanup) {
			$this->viewService->notifyColumnRemovalFromViews($viewUpdates);
			$this->auditLogService->log(Operation::ColumnDeleted, 'Column with ID: %s of table with ID: %s was deleted', [
				'columnId' => $id,
				'tableId' => $item->getTableId(),
			]);
		}

		return $this->enhanceColumn($item);
	}

	/**
	 * @param int|null $tableId
	 * @param int|null $viewId
	 * @param array $titles example ['Test column 1', 'And so on', '3rd column title']
	 * @param array $dataTypes example ['datetime', 'number', 'text']
	 * @param string|null $userId
	 * @param bool $createUnknownColumns
	 * @param int $countCreatedColumns
	 * @param int $countMatchingColumns
	 * @return array with column object or null for given columns
	 * @throws DoesNotExistException
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function findOrCreateColumnsByTitleForTableAsArray(?int $tableId, ?int $viewId, array $titles, array $dataTypes, ?string $userId, bool $createUnknownColumns, int &$countCreatedColumns, int &$countMatchingColumns): array {
		$result = [];

		$userId ??= $this->userId;
		if ($viewId) {
			$allColumns = $this->findAllByView($viewId, $userId);
		} elseif ($tableId) {
			$allColumns = $this->findAllByTable($tableId, $userId);
		} else {
			$e = new Exception('Either tableId nor viewId is given.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$i = -1;
		foreach ($titles as $title) {
			$i++;
			foreach ($allColumns as $column) {
				if ($column->getTitle() === $title) {
					$result[$i] = $column;
					$countMatchingColumns++;
					continue 2;
				}
				$result[$i] = '';
			}
			$result[$i] ??= '';
			// if column was not found
			if ($result[$i] === '' && $createUnknownColumns && $dataTypes[$i]['type'] !== Column::TYPE_META_ID) {
				$description = $this->l->t('This column was automatically created by the import service.');
				$result[$i] = $this->create(
					$userId,
					$tableId,
					$viewId,
					new ColumnDto(
						title: $title,
						type: $dataTypes[$i]['type'],
						subtype: $dataTypes[$i]['subtype'] ?? '',
						mandatory: false,
						description: $description,
						numberDecimals: $dataTypes[$i]['number_decimals'] ?? null,
						numberPrefix: $dataTypes[$i]['number_prefix'] ?? null,
						numberSuffix: $dataTypes[$i]['number_suffix'] ?? null,
						selectionDefault: $dataTypes[$i]['selection_default'] ?? null
					),
				);
				$countCreatedColumns++;
			}
		}
		return $this->enhanceColumns($result);
	}

	/**
	 * @param int $tableId
	 * @param string|null $userId
	 * @return int
	 * @throws PermissionError
	 */
	public function getColumnsCount(int $tableId, ?string $userId = null): int {
		if ($this->permissionsService->canReadColumnsByTableId($tableId, $userId)) {
			return $this->mapper->countColumns($tableId);
		} else {
			throw new PermissionError('no read access for counting to table id = ' . $tableId);
		}
	}

	/**
	 * add some basic values related to this column in context
	 *
	 * $userId can be set or ''
	 * @param Column $column
	 *
	 * @return Column
	 */
	private function enhanceColumn(Column $column, ?ViewColumnInformation $viewColumnInformation = null): Column {
		// add created by display name for UI usage
		$column->setCreatedByDisplayName($this->userHelper->getUserDisplayName($column->getCreatedBy()));
		$column->setLastEditByDisplayName($this->userHelper->getUserDisplayName($column->getLastEditBy()));

		if ($viewColumnInformation) {
			$column->setViewColumnInformation($viewColumnInformation);
		}

		return $column;
	}

	private function enhanceColumns(?array $columns, ?View $view = null): array {
		if ($columns === null) {
			return [];
		}

		foreach ($columns as $column) {
			if ($column instanceof Column) {
				$this->enhanceColumn($column, $view?->findColumnSettingsForColumn($column->getId()));
			}
		}
		return $columns;
	}

	/**
	 * @param Table $table
	 * @param array $column
	 *
	 * @return int
	 *
	 * @throws InternalError
	 */
	public function importColumn(Table $table, array $column): int {
		if (($column['subtype'] ?? null) === Column::SUBTYPE_TEXT_TEMPLATE) {
			throw new BadRequestError($this->l->t('Import of calculated text columns is not supported yet.'));
		}
		$item = new Column();
		if (isset($column['uuid'])) {
			$uuid = (string)$column['uuid'];
			if ($uuid === '') {
				$uuid = null;
			} elseif (!Uuid::isValid($uuid)) {
				throw new \InvalidArgumentException('Invalid UUID provided');
			}
		}
		$item->setUuid($uuid ?? null);
		$item->setTableId($table->getId());
		$item->setTitle($column['title']);
		$item->setTechnicalName($column['technicalName'] ?? null);
		$item->setCreatedBy($table->getOwnership());
		$item->setCreatedAt($column['createdAt']);
		$item->setLastEditBy($table->getOwnership());
		$item->setLastEditAt($column['lastEditAt']);
		$item->setType($column['type']);
		$item->setSubtype($column['subtype']);
		$item->setMandatory($column['mandatory']);
		$item->setDescription($column['description']);
		$item->setNumberDefault($column['numberDefault']);
		$item->setNumberMin($column['numberMin']);
		$item->setNumberMax($column['numberMax']);
		$item->setNumberDecimals($column['numberDecimals']);
		$item->setNumberPrefix($column['numberPrefix']);
		$item->setNumberSuffix($column['numberSuffix']);
		$item->setTextDefault($column['textDefault']);
		$item->setTextAllowedPattern($column['textAllowedPattern']);
		$item->setTextMaxLength($column['textMaxLength']);
		$item->setTextUnique($column['textUnique']);
		$item->setSelectionOptionsCollection(SelectionOptions::createFromInputArray($column['selectionOptions'], $column['selectionDefault']));
		$item->setDatetimeDefault($column['datetimeDefault']);
		$item->setUsergroupDefault(json_encode($column['usergroupDefault']));
		$item->setUsergroupMultipleItems($column['usergroupMultipleItems']);
		$item->setUsergroupSelectUsers($column['usergroupSelectUsers']);
		$item->setUsergroupSelectGroups($column['usergroupSelectGroups']);
		$item->setUsergroupSelectTeams($column['usergroupSelectTeams']);
		$item->setShowUserStatus($column['showUserStatus']);
		$item->setCustomSettings($this->setRelationTargetAuthor(json_encode($column['customSettings']) ?: null, $this->userId));

		try {
			$newColumn = $this->mapper->insert($item);
			if ($newColumn->getTechnicalName() === null || $newColumn->getTechnicalName() === '') {
				$newColumn->setTechnicalName($this->buildDefaultTechnicalName($newColumn->getId()));
				$newColumn = $this->mapper->update($newColumn);
			}
		} catch (BadRequestError $e) {
			throw $e;
		} catch (\OCP\DB\Exception $e) {
			$this->handleColumnPersistDbException($e, 'importColumn insert error');
		} catch (\Exception $e) {
			$this->logger->error('importColumn insert error: ' . $e->getMessage());
			throw new InternalError('importColumn insert error: ' . $e->getMessage());
		}
		return $newColumn->getId();
	}

	private function buildDefaultTechnicalName(int $columnId): string {
		return 'column_' . $columnId;
	}

	/**
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function handleColumnPersistDbException(\OCP\DB\Exception $e, string $context): never {
		if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			throw new BadRequestError('Technical name must be unique in the table.');
		}

		$this->logger->error($e->getMessage(), ['exception' => $e]);
		throw new InternalError($context . ': ' . $e->getMessage());
	}
}
