<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @noinspection DuplicatedCode */

namespace OCA\Tables\Service;

use DateTime;
use Exception;
use InvalidArgumentException;
use JsonSerializable;
use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Activity\ChangeSet;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Constants\ViewLayout;
use OCA\Tables\Constants\ViewUpdatableParameters;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Event\ViewDeletedEvent;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\ColumnSettings;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\Permissions;
use OCA\Tables\Model\SortRuleSet;
use OCA\Tables\Model\ViewSettings;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesView from ResponseDefinitions
 */
class ViewService extends SuperService {
	public function __construct(
		PermissionsService $permissionsService,
		LoggerInterface $logger,
		?string $userId,
		private readonly ViewMapper $mapper,
		private readonly ShareService $shareService,
		private readonly RowService $rowService,
		protected UserHelper $userHelper,
		protected FavoritesService $favoritesService,
		protected IEventDispatcher $eventDispatcher,
		private readonly ContextService $contextService,
		protected IL10N $l,
		private readonly FederationService $federationService,
		private readonly ActivityManager $activityManager,
		private readonly AuditLogServiceInterface $auditLogService,
	) {
		parent::__construct($logger, $userId, $permissionsService);
	}

	/**
	 * @param Table $table
	 * @param string|null $userId
	 * @return array
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function findAll(Table $table, ?string $userId = null): array {
		$userId = $this->permissionsService->preCheckUserId($userId); // $userId can be set or ''

		try {
			// security
			if (!$this->permissionsService->canManageTable($table, $userId)) {
				throw new PermissionError('PermissionError: can not read views for tableId ' . $table->getId());
			}

			$allViews = $this->mapper->findAll($table->getId());
			foreach ($allViews as $view) {
				$this->enhanceView($view, $userId);
			}
			return $allViews;
		} catch (\OCP\DB\Exception|InternalError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError($e->getMessage());
		} catch (PermissionError $e) {
			$this->logger->debug('permission error during looking for views', ['exception' => $e]);
			throw new PermissionError($e->getMessage());
		}
	}

	/**
	 * @param View[] $items
	 * @return TablesView[]
	 */
	public function formatViews(array $items): array {
		return array_map(fn (View $item) => $item->jsonSerialize(), $items);
	}

	/**
	 * @param int $id
	 * @param bool $skipEnhancement
	 * @param string|null $userId (null -> take from session, '' -> no user in context)
	 * @return View
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws NotFoundError
	 */
	public function find(int $id, bool $skipEnhancement = false, ?string $userId = null): View {
		/** @var string $userId */
		$userId = $this->permissionsService->preCheckUserId($userId); // $userId can be set or ''

		try {
			$view = $this->mapper->find($id);
		} catch (InternalError|\OCP\DB\Exception|MultipleObjectsReturnedException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// security

		if (!$this->permissionsService->canAccessView($view, $userId)) {
			throw new PermissionError('PermissionError: can not read view with id ' . $id);
		}
		if (!$skipEnhancement) {
			$this->enhanceView($view, $userId);
		}

		return $view;
	}

	/**
	 * @throws InternalError
	 */
	public function findSharedViewsWithMe(?string $userId = null): array {
		/** @var string $userId */
		$userId = $this->permissionsService->preCheckUserId($userId); // $userId can be set or ''
		if ($userId === '') {
			return [];
		}

		$sharedViews = $this->shareService->findViewsSharedWithMe($userId);
		$contexts = $this->contextService->findAll($userId, false);
		foreach ($contexts as $context) {
			$nodes = $context->getNodes();
			foreach ($nodes as $node) {
				if ($node['node_type'] !== Application::NODE_TYPE_VIEW
					|| isset($sharedViews[$node['node_id']])
				) {
					continue;
				}
				// All shared views are enhanced once in the final loop below.
				$sharedViews[$node['node_id']] = $this->find($node['node_id'], true, $userId);
			}
		}

		foreach ($sharedViews as $view) {
			$this->enhanceView($view, $userId);
		}
		return array_values($sharedViews);
	}

	/**
	 * @param string $title
	 * @param string|null $emoji
	 * @param Table $table
	 * @param string|null $userId
	 * @param string|null $technicalName
	 * @return View
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	public function create(
		string $title,
		?string $emoji,
		Table $table,
		?string $userId = null,
		?string $technicalName = null,
		?string $uuid = null,
		?string $layout = null,
	): View {
		/** @var string $userId */
		$userId = $this->permissionsService->preCheckUserId($userId, false); // $userId is set

		// security
		if (!$this->permissionsService->canManageTable($table, $userId)) {
			throw new PermissionError('PermissionError: can not create view');
		}

		$time = new DateTime();
		$item = new View();
		$item->setUuid($uuid);
		$item->setTitle($title);
		if ($emoji) {
			$item->setEmoji($emoji);
		}
		$item->setDescription('');
		try {
			$item->setLayout(ViewUpdateInput::normalizeLayout($layout));
		} catch (InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage());
		}
		$item->setTableId($table->getId());
		$item->setCreatedBy($userId);
		$item->setLastEditBy($userId);
		$item->setCreatedAt($time->format('Y-m-d H:i:s'));
		$item->setLastEditAt($time->format('Y-m-d H:i:s'));
		if ($technicalName !== null) {
			$this->assertTechnicalNameValid($technicalName);
			$item->setTechnicalName($technicalName);
		}
		// ownership is not stored with the record, but it might be necessary upon
		// further interaction with the view in the running process, as the instance
		// is cached now. The ownership is always inherited from the table.
		$item->setOwnership($table->getOwnership());
		try {
			$newItem = $this->mapper->insert($item);
		} catch (\OCP\DB\Exception $e) {
			$this->handleViewPersistDbException($e, 'create view insert error');
		}
		if ($newItem->getTechnicalName() === null || $newItem->getTechnicalName() === '') {
			$newItem->setTechnicalName($this->buildDefaultTechnicalName($newItem->getId()));
			try {
				$newItem = $this->mapper->update($newItem);
			} catch (\OCP\DB\Exception $e) {
				$this->handleViewPersistDbException($e, 'create view update error');
			}
		}

		$this->activityManager->triggerEvent(
			objectType: ActivityManager::TABLES_OBJECT_VIEW,
			object: $newItem,
			subject: ActivityManager::SUBJECT_VIEW_CREATE,
			additionalParams: [],
			author: $userId,
		);
		$this->auditLogService->log(Operation::ViewCreated, 'View with ID: %s was created on table with ID: %s', [
			'viewId' => $newItem->getId(),
			'tableId' => $table->getId(),
		]);

		return $newItem;
	}

	/**
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws InvalidArgumentException
	 */
	public function update(int $id, ViewUpdateInput $data, ?string $userId = null, bool $skipTableEnhancement = false): View {
		$userId = $this->permissionsService->preCheckUserId($userId);

		try {
			$view = $this->mapper->find($id);
			$changes = new ChangeSet($view);

			// security
			if (!$this->permissionsService->canManageView($view, $userId)) {
				throw new PermissionError('PermissionError: can not update view with id ' . $id);
			}

			[$view, $changes, $changedDataScope] = $this->rowService->withTemplateWriteTransaction($view->getTableId(), fn (): array => $this->persistViewUpdate($id, $data, $userId));

			// notify federated shares about view metadata update
			$this->federationService->notifyNodeUpdate($view, 'view');

			if (!$skipTableEnhancement) {
				$this->enhanceView($view, $userId);
			}
			$changes->setAfter($view);
			$this->activityManager->triggerUpdateEvents(
				objectType: ActivityManager::TABLES_OBJECT_VIEW,
				changeSet: $changes,
				subject: ActivityManager::SUBJECT_VIEW_UPDATE,
			);
			if ($changedDataScope !== []) {
				$this->auditLogService->log(Operation::ViewUpdated, 'View with ID: %s of table with ID: %s was updated', [
					'viewId' => $view->getId(),
					'tableId' => $view->getTableId(),
					'changedSettings' => $changedDataScope,
				]);
			}
			return $view;
		} catch (BadRequestError|InvalidArgumentException $e) {
			throw $e;
		} catch (\OCP\DB\Exception $e) {
			$this->handleViewPersistDbException($e, 'update view error');
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * Caller owns the table transaction; no notifications are sent here.
	 * @return array{View, ChangeSet, array}
	 */
	private function persistViewUpdate(int $id, ViewUpdateInput $data, string $userId): array {
		$view = $this->mapper->find($id);
		if (!$this->permissionsService->canManageView($view, $userId)) {
			throw new PermissionError('PermissionError: can not update view with id ' . $id);
		}
		$changes = new ChangeSet($view);
		$cardSourcesRequested = false;
		// Resolved at most once: the column check and the card source rules both need it,
		// and it costs a query.
		$managedColumnIds = null;
		$columnSelectionChanged = false;
		$changedDataScope = [];
		foreach ($data->updateDetail() as $parameter => $value) {
			if (in_array($parameter, [ViewUpdatableParameters::FILTER, ViewUpdatableParameters::COLUMN_SETTINGS, ViewUpdatableParameters::VIEW_SETTINGS], true)) {
				$changedDataScope[] = $parameter->value;
			}

			if ($parameter === ViewUpdatableParameters::COLUMN_SETTINGS
				&& $value instanceof ColumnSettings
			) {
				$managedColumnIds ??= $this->findManagedColumnIds($view, $userId);
				$this->assertInputColumnsAreValid($value, $managedColumnIds);
				$columnSelectionChanged = true;
			}

			if ($parameter === ViewUpdatableParameters::VIEW_SETTINGS) {
				$cardSourcesRequested = true;
			}

			if ($parameter === ViewUpdatableParameters::TECHNICAL_NAME) {
				$this->assertTechnicalNameValid($value);
			}

			$insertableValue = $value instanceof JsonSerializable
				? json_encode($value)
				: $value;

			$setterMethod = 'set' . ucfirst((string)$parameter->value);
			$view->$setterMethod($insertableValue);
		}

		if ($cardSourcesRequested || $columnSelectionChanged) {
			$candidateIds = $view->getColumnIds();
			if (empty($candidateIds)) {
				$managedColumnIds ??= $this->findManagedColumnIds($view, $userId);
				$candidateIds = $managedColumnIds;
			}

			if ($cardSourcesRequested) {
				$this->assertCardSourceColumnsAreValid($view, $candidateIds);
			} else {
				$this->dropOrphanedCardSources($view, $candidateIds);
			}
		}

		$time = new DateTime();
		$view->setLastEditBy($userId);
		$view->setLastEditAt($time->format('Y-m-d H:i:s'));
		$this->rowService->assertTemplateView($view);
		$view = $this->mapper->update($view);

		return [$view, $changes, $changedDataScope];
	}

	/**
	 * The ids of the columns the view may use.
	 *
	 * ColumnService depends on this service, so it is looked up rather than injected.
	 *
	 * @return list<int>
	 */
	private function findManagedColumnIds(View $view, string $userId): array {
		$columnService = \OCP\Server::get(ColumnService::class);

		return array_map(static fn (Column $column) => $column->getId(), $columnService->findAllByManagedView($view, $userId));
	}

	/**
	 * @param list<int> $availableColumnIds
	 */
	protected function assertInputColumnsAreValid(ColumnSettings $columnSettings, array $availableColumnIds): void {
		foreach ($columnSettings->columnInformation() as $columnInfo) {
			if (!in_array($columnInfo->getId(), $availableColumnIds, true)
				&& !Column::isValidMetaTypeId($columnInfo->getId())
			) {
				throw new InvalidArgumentException('Invalid column ID provided: ' . $columnInfo->getId());
			}
		}
	}

	/**
	 * Ensures that card view settings reference columns that are part of the view.
	 *
	 * @param list<int> $viewColumnIds the columns a card source may point at
	 * @throws InvalidArgumentException
	 */
	protected function assertCardSourceColumnsAreValid(View $view, array $viewColumnIds): void {
		$viewSettings = $view->getViewSettingsObject();

		$backgroundSource = $viewSettings->getCardBackgroundSource();
		if ($backgroundSource !== null && !in_array($backgroundSource, $viewColumnIds, true)) {
			throw new InvalidArgumentException('Invalid cardBackgroundSource column ID: ' . $backgroundSource);
		}

		$titleSource = $viewSettings->getCardTitleSource();
		if ($titleSource !== null && !in_array($titleSource, $viewColumnIds, true)) {
			throw new InvalidArgumentException('Invalid cardTitleSource column ID: ' . $titleSource);
		}
	}

	/**
	 * Clears card sources that the updated column set no longer contains.
	 */
	protected function dropOrphanedCardSources(View $view, array $viewColumnIds): void {
		// Unlike the assertion, this one writes: with no candidates to compare against it
		// leaves the stored sources alone rather than clearing them on a bad lookup.
		if (empty($viewColumnIds)) {
			return;
		}

		$viewSettings = $view->getViewSettingsObject();
		$backgroundSource = $viewSettings->getCardBackgroundSource();
		$titleSource = $viewSettings->getCardTitleSource();

		$keptBackgroundSource = in_array($backgroundSource, $viewColumnIds, true) ? $backgroundSource : null;
		$keptTitleSource = in_array($titleSource, $viewColumnIds, true) ? $titleSource : null;

		if ($keptBackgroundSource === $backgroundSource && $keptTitleSource === $titleSource) {
			return;
		}

		$view->setViewSettings(json_encode(new ViewSettings(
			cardBackgroundSource: $keptBackgroundSource,
			cardTitleSource: $keptTitleSource,
		)));
	}

	/**
	 * @param int $id
	 * @param string|null $userId
	 * @return View
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws NotFoundError
	 */
	public function delete(int $id, ?string $userId = null): View {
		$userId = $this->permissionsService->preCheckUserId($userId); // assume $userId is set or ''

		try {
			$view = $this->mapper->find($id);
		} catch (InternalError|MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// security
		if (!$this->permissionsService->canManageView($view, $userId)) {
			throw new PermissionError('PermissionError: can not delete view with id ' . $id);
		}

		try {
			$deletedView = $this->rowService->withTemplateWriteTransaction($view->getTableId(), function () use ($id, $userId): View {
				$view = $this->mapper->find($id);
				if (!$this->permissionsService->canManageView($view, $userId)) {
					throw new PermissionError('PermissionError: can not delete view with id ' . $id);
				}
				$this->shareService->deleteAllForView($view);
				$this->contextService->deleteNodeRel($id, Application::NODE_TYPE_VIEW);
				return $this->mapper->delete($view);
			});
			$view = $deletedView;
			// Notify remote recipients only after the local transaction commits.
			$this->federationService->notifyNodeDelete($view, 'view');

			$event = new ViewDeletedEvent(view: $view);

			$this->eventDispatcher->dispatchTyped($event);
			$this->activityManager->triggerEvent(
				objectType: ActivityManager::TABLES_OBJECT_VIEW,
				object: $view,
				subject: ActivityManager::SUBJECT_VIEW_DELETE,
				additionalParams: [],
				author: $userId,
			);

			return $deletedView;
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param View $view
	 * @param string|null $userId
	 * @return View
	 * @throws InternalError
	 */
	public function deleteByObject(View $view, ?string $userId = null): View {
		/** @var string $userId */
		$userId = $this->permissionsService->preCheckUserId($userId); // $userId is set or ''

		try {
			// security
			if (!$this->permissionsService->canManageView($view, $userId)) {
				throw new PermissionError('PermissionError: can not delete view with id ' . $view->getId());
			}
			$view = $this->rowService->withTemplateWriteTransaction($view->getTableId(), function () use ($view, $userId): View {
				$view = $this->mapper->find($view->getId());
				if (!$this->permissionsService->canManageView($view, $userId)) {
					throw new PermissionError('PermissionError: can not delete view with id ' . $view->getId());
				}
				$this->shareService->deleteAllForView($view);
				$this->contextService->deleteNodeRel($view->getId(), Application::NODE_TYPE_VIEW);
				$this->mapper->delete($view);
				return $view;
			});

			$event = new ViewDeletedEvent(view: $view);

			$this->eventDispatcher->dispatchTyped($event);

			return $view;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * add some basic values related to this view in context
	 *
	 * $userId can be set or ''
	 */
	private function enhanceView(View $view, string $userId): void {
		if ($view->isFederated()) {
			$this->enhanceFederatedView($view, $userId);
			return;
		}

		// add owner display name for UI
		$view->setOwnerDisplayName($this->userHelper->getUserDisplayName($view->getOwnership()));

		$this->setIsSharedState($view, $userId);

		if (!$this->permissionsService->canReadRowsByElement($view, 'view', $userId)) {
			return;
		}
		// add the rows count
		try {
			$view->setRowsCount($this->rowService->getViewRowsCount($view, $userId));
		} catch (InternalError|PermissionError) {
		}

		// Filter and sort details are withheld from share recipients by
		// View::jsonSerialize(). They must not be stripped from the entity here:
		// ViewMapper caches it for the whole request, so the row queries built
		// from it would lose the filter and return excluded rows.

		if ($this->favoritesService->isFavorite(Application::NODE_TYPE_VIEW, $view->getId())) {
			$view->setFavorite(true);
		}
	}

	private function enhanceFederatedView(View $view, string $userId): void {
		$view->setOwnership($view->getCreatedBy());
		$view->setOwnerDisplayName($view->getCreatedBy() ?? '');
		$view->setIsShared(true);
		$permissions = $this->shareService->getSharedPermissionsIfSharedWithMe($view->getId(), 'view', $userId);
		$view->setOnSharePermissions(new Permissions(
			read: $permissions->read,
			create: $permissions->create,
			update: $permissions->update,
			delete: $permissions->delete,
			manage: false,
			manageTable: false,
		));
	}

	private function setIsSharedState(View $view, string $userId): void {
		// set if this is a shared table with you (somebody else shared it with you)
		// (senseless if we have no user in context)
		if ($userId !== '') {
			if ($userId !== $view->getOwnership()) {
				try {
					try {
						$permissions = $this->shareService->getSharedPermissionsIfSharedWithMe($view->getId(), 'view', $userId);
					} catch (NotFoundError) {
						$permissions = $this->permissionsService->getPermissionArrayForNodeFromContexts($view->getId(), 'view', $userId);
					}
					$view->setIsShared(true);
					$canManageTable = false;
					try {
						try {
							$manageTableShare = $this->shareService->getSharedPermissionsIfSharedWithMe($view->getTableId(), 'table', $userId);
						} catch (NotFoundError) {
							$manageTableShare = $this->permissionsService->getPermissionArrayForNodeFromContexts($view->getTableId(), 'table', $userId);
						}
						$canManageTable = $manageTableShare->manage;
					} catch (NotFoundError $e) {
					} catch (\Exception $e) {
						throw new InternalError($e->getMessage());
					}
					$view->setOnSharePermissions(new Permissions(
						read: $permissions->read,
						create: $permissions->create,
						update: $permissions->update,
						delete: $permissions->delete,
						manage: $permissions->manage,
						manageTable: $canManageTable,
					));
				} catch (NotFoundError) {
				} catch (\Exception $e) {
					$this->logger->warning('Exception occurred while setting shared permissions: ' . $e->getMessage() . ' No permissions granted.');
					$view->setOnSharePermissions(new Permissions());
				}
			} else {
				// set hasShares if this table is shared by you (you share it with somebody else)
				// (senseless if we have no user in context)
				try {
					$allShares = $this->shareService->findAll('view', $view->getId());
					$view->setHasShares(count($allShares) !== 0);
				} catch (InternalError) {
				}
			}
		} else {
			$view->setIsShared($this->shareService->hasLinkShare($view));
			$view->setOnSharePermissions(new Permissions(read: true));
		}
	}

	/**
	 * @param Table $table
	 * @param null|string $userId
	 * @return void
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function deleteAllByTable(Table $table, ?string $userId = null): void {
		// security
		if (!$this->permissionsService->canManageTable($table, $userId)) {
			throw new PermissionError('delete all rows for table id = ' . $table->getId() . ' is not allowed.');
		}
		$views = $this->findAll($table, $userId);
		foreach ($views as $view) {
			$this->federationService->notifyNodeDelete($view, 'view');
			$this->deleteByObject($view, $userId);
		}
	}

	/**
	 * @param int $columnId
	 * @param Table $table
	 * @return void
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function deleteColumnDataFromViews(int $columnId, Table $table): void {
		$updates = $this->rowService->withTemplateWriteTransaction($table->getId(), fn () => $this->removeColumnFromViewsInTransaction($columnId, $table));
		$this->notifyColumnRemovalFromViews($updates);
	}

	/** Internal operation: caller owns the table transaction. */
	public function removeColumnFromViewsInTransaction(int $columnId, Table $table): array {
		$userId = $this->permissionsService->preCheckUserId(null);
		$updates = [];
		try {
			$views = $this->mapper->findAll($table->getId());
		} catch (\OCP\DB\Exception $e) {
			throw new InternalError($e->getMessage());
		}
		foreach ($views as $view) {
			$filteredSortingRules = array_filter($view->getSortArray(), static fn (array $sort) => $sort['columnId'] !== $columnId);
			$filteredSortingRules = array_values($filteredSortingRules);

			$applicableFilterArray = $this->removeColumnFromFilters($view->getFilterArray(), $columnId);

			$applicableViewColumnInformationRecords = array_filter(
				$view->getColumnsSettingsArray(),
				static fn (ViewColumnInformation $viewColumnInformation): bool => $viewColumnInformation->getId() !== $columnId
			);

			$viewUpdateInput = new ViewUpdateInput(
				columnSettings: new ColumnSettings($applicableViewColumnInformationRecords),
				filterSet: FilterSet::createFromInputArray($applicableFilterArray),
				sortRuleSet: SortRuleSet::createFromInputArray($filteredSortingRules),
				viewSettings: $this->removeColumnFromViewSettings($view->getViewSettingsObject(), $columnId),
			);

			$updates[] = $this->persistViewUpdate($view->getId(), $viewUpdateInput, $userId);
		}
		return $updates;
	}

	/** Publish side effects only after the caller has committed. */
	public function notifyColumnRemovalFromViews(array $updates): void {
		foreach ($updates as [$view, $changes, $changedDataScope]) {
			$this->federationService->notifyNodeUpdate($view, 'view');
			$changes->setAfter($view);
			$this->activityManager->triggerUpdateEvents(objectType: ActivityManager::TABLES_OBJECT_VIEW, changeSet: $changes, subject: ActivityManager::SUBJECT_VIEW_UPDATE);
			$this->auditLogService->log(Operation::ViewUpdated, 'View with ID: %s of table with ID: %s was updated', ['viewId' => $view->getId(), 'tableId' => $view->getTableId(), 'changedSettings' => $changedDataScope]);
		}
	}

	private function removeColumnFromViewSettings(ViewSettings $viewSettings, int $columnId): ViewSettings {
		return new ViewSettings(
			cardBackgroundSource: $viewSettings->getCardBackgroundSource() === $columnId
				? null
				: $viewSettings->getCardBackgroundSource(),
			cardTitleSource: $viewSettings->getCardTitleSource() === $columnId
				? null
				: $viewSettings->getCardTitleSource(),
		);
	}

	protected function removeColumnFromFilters(array $originalFilterSetArray, int $columnId): array {
		$applicableFilterSetArray = [];
		foreach ($originalFilterSetArray as $filterGroupArray) {
			$currentGroup = [];
			foreach ($filterGroupArray as $filterArray) {
				if ($filterArray['columnId'] === $columnId) {
					continue;
				}
				$currentGroup[] = $filterArray;
			}
			if (empty($currentGroup)) {
				continue;
			}
			$applicableFilterSetArray[] = $currentGroup;
		}
		return $applicableFilterSetArray;
	}

	/**
	 * @param string $term
	 * @param int $limit
	 * @param int $offset
	 * @param string|null $userId
	 * @return View[]
	 */
	public function search(string $term, int $limit = 100, int $offset = 0, ?string $userId = null): array {
		try {
			/** @var string $userId */
			$userId = $this->permissionsService->preCheckUserId($userId);
			$views = $this->mapper->search($term, $userId, $limit, $offset);
			foreach ($views as $view) {
				$this->enhanceView($view, $userId);
			}
			return $views;
		} catch (InternalError|\OCP\DB\Exception) {
			return [];
		}
	}

	/**
	 * Add a column to a view's settings
	 *
	 * @param View $view The view object
	 * @param Column $column The column object to add
	 * @param string|null $userId The user ID performing the action
	 * @return void
	 * @throws InternalError
	 */
	public function addColumnToView(View $view, Column $column, ?string $userId = null): void {
		try {
			$viewColumnInformation = $view->getColumnsSettingsArray();

			$orders = array_map(fn (ViewColumnInformation $setting) => $setting->getOrder(), $viewColumnInformation);
			$nextOrder = $orders ? max($orders) + 1 : 0;

			$viewColumnInformation[] = new ViewColumnInformation($column->getId(), $nextOrder);
			$columnSettings = new ColumnSettings($viewColumnInformation);

			$viewUpdate = new ViewUpdateInput(columnSettings: $columnSettings);
			$this->update($view->getId(), $viewUpdate, $userId, true);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError($e->getMessage());
		}
	}

	/** Add a calculated column under the caller's table lock, without publishing events. */
	public function addCalculatedColumnToViewInTransaction(int $viewId, Column $column, ?string $userId): array {
		$userId = $this->permissionsService->preCheckUserId($userId);
		$view = $this->mapper->find($viewId);
		if ($view->getTableId() !== $column->getTableId() || !$this->permissionsService->canManageView($view, $userId)) {
			throw new PermissionError('Cannot add calculated column to this view.');
		}
		$settings = $view->getColumnsSettingsArray();
		$orders = array_map(fn (ViewColumnInformation $setting) => $setting->getOrder(), $settings);
		$settings[] = new ViewColumnInformation($column->getId(), $orders ? max($orders) + 1 : 0);
		return $this->persistViewUpdate($viewId, new ViewUpdateInput(columnSettings: new ColumnSettings($settings)), $userId);
	}

	/** Publish committed view updates using the existing notification path. */
	public function notifyCalculatedColumnAddedToViews(array $updates): void {
		$this->notifyColumnRemovalFromViews($updates);
	}

	/**
	 * @param int $tableId
	 * @param array $view
	 * @param string $userId
	 *
	 * @return View
	 *
	 * @throws InternalError
	 */
	public function importView(int $tableId, array $view, string $userId): View {
		$item = new View();
		$item->setUuid((isset($view['uuid']) && Uuid::isValid($view['uuid'])) ? $view['uuid'] : null);
		$item->setTableId($tableId);
		$item->setTitle($view['title']);
		$item->setEmoji($view['emoji']);
		$technicalName = $view['technicalName'] ?? null;
		if ($technicalName !== null) {
			// names stored before 2.5 could end in one newline, which the rule now refuses
			$technicalName = str_ends_with($technicalName, "\n") ? substr($technicalName, 0, -1) : $technicalName;
			$this->assertTechnicalNameValid($technicalName);
			$item->setTechnicalName($technicalName);
		}
		$item->setOwnership($userId);
		$item->setCreatedBy($userId);
		$item->setCreatedAt($view['createdAt']);
		$item->setLastEditBy($userId);
		$item->setLastEditAt($view['lastEditAt']);
		$item->setDescription($view['description']);
		$item->setColumns(json_encode($view['columnSettings']));
		$item->setSort(json_encode($view['sort']));
		$item->setFilter(json_encode($view['filter']));
		// A scheme may carry a layout this version does not know, which is dropped rather
		// than rejected so the rest of the view still imports.
		// Resolved the same way the write path resolves it, so import and create agree: an
		// explicit layout is stored as given, anything absent or unknown stays null.
		$item->setLayout(ViewLayout::tryFromMixed($view['layout'] ?? null)?->value);
		$item->setViewSettings(json_encode($this->createImportedViewSettings($view)));
		try {
			return $this->rowService->withTemplateWriteTransaction($tableId, function () use ($item): View {
				$this->rowService->assertTemplateView($item);
				$importedView = $this->mapper->insert($item);
				if ($item->getTechnicalName() === null || $item->getTechnicalName() === '') {
					$item->setTechnicalName($this->buildDefaultTechnicalName($item->getId()));
					$importedView = $this->mapper->update($item);
				}
				return $importedView;
			});
		} catch (\OCP\DB\Exception $e) {
			$this->handleViewPersistDbException($e, 'importView insert error');
		} catch (\Exception $e) {
			$this->logger->error('userMigrationImport insert error: ' . $e->getMessage());
			throw new InternalError('userMigrationImport insert error: ' . $e->getMessage());
		}
	}

	private function buildDefaultTechnicalName(int $viewId): string {
		return 'view_' . $viewId;
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertTechnicalNameValid(string $technicalName): void {
		if (TechnicalNameValidator::isTooLong($technicalName)) {
			throw new BadRequestError('Technical name must not exceed ' . TechnicalNameValidator::MAX_LENGTH . ' characters.');
		}
		if (!TechnicalNameValidator::hasValidCharacters($technicalName)) {
			throw new BadRequestError('Technical name must start with a lowercase letter and contain only lowercase letters, numbers, and underscores.');
		}
	}

	/**
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function handleViewPersistDbException(\OCP\DB\Exception $e, string $context): never {
		if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			throw new BadRequestError('Technical name must be unique in the table.');
		}

		$this->logger->error($e->getMessage(), ['exception' => $e]);
		throw new InternalError($context . ': ' . $e->getMessage());
	}

	private function createImportedViewSettings(array $view): ViewSettings {
		if (isset($view['viewSettings']) && is_array($view['viewSettings'])) {
			return ViewSettings::createFromInputArray($view['viewSettings']);
		}

		return new ViewSettings();
	}
}
