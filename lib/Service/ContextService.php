<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use InvalidArgumentException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\MenuItem;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContent;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\ColumnSettings;
use OCA\Tables\Model\ContextScheme;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\SortRuleSet;
use OCA\Tables\Model\ViewSettings;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

class ContextService {
	/** The most pages a scheme import brings; the rest are skipped. */
	public const MAX_SCHEME_PAGES = 50;

	public function __construct(
		private ContextMapper $contextMapper,
		private ContextNodeRelationMapper $contextNodeRelMapper,
		private PageMapper $pageMapper,
		private PageContentMapper $pageContentMapper,
		private LoggerInterface $logger,
		private PermissionsService $permissionsService,
		private IUserManager $userManager,
		private AuditLogServiceInterface $auditLogService,
		private IDBConnection $dbc,
		private ShareService $shareService,
		private bool $isCLI,
		protected INavigationManager $navigationManager,
		protected IURLGenerator $urlGenerator,
		private TableMapper $tableMapper,
		private ViewMapper $viewMapper,
		private WidgetService $widgetService,
		private GridWidgetTypes $gridWidgetTypes,
		private MenuItemMapper $menuItemMapper,
		private MenuService $menuService,
	) {
	}

	use TTransactional;

	/**
	 * @return Context[]
	 * @throws Exception
	 * @throws InternalError
	 */
	public function findAll(?string $userId, bool $withAllPages = true): array {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}
		return $this->contextMapper->findAll($userId, $withAllPages);
	}

	public function findForNavigation(string $userId): array {
		return $this->contextMapper->findForNavBar($userId);
	}

	public function addToNavigation(string $userId): void {
		$contexts = $this->findForNavigation($userId);
		foreach ($contexts as $context) {
			$iconRelPath = 'material/' . $context->getIcon() . '.svg';
			if (file_exists(__DIR__ . '/../../img/' . $iconRelPath)) {
				$iconUrl = $this->urlGenerator->imagePath(Application::APP_ID, $iconRelPath);
			} else {
				$iconUrl = $this->urlGenerator->imagePath('core', 'places/default-app-icon.svg');
			}

			$contextUrl = $this->urlGenerator->linkToRoute('tables.page.context', ['contextId' => $context->getId()]);

			$this->navigationManager->add([
				'id' => Application::APP_ID . '_application_' . $context->getId(),
				'name' => $context->getName(),
				'href' => $contextUrl,
				'icon' => $iconUrl,
				'order' => 500,
				'type' => 'link',
			]);
		}
	}

	/**
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findById(int $id, ?string $userId, bool $withAllPages = true): Context {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}

		return $this->contextMapper->findById($id, $userId, $withAllPages);
	}

	/**
	 * Creates an application with its start page and a menu of one item, without a
	 * title, opening the start page.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int}> $nodes
	 * @throws Exception|PermissionError|InvalidArgumentException
	 */
	public function create(string $name, string $iconName, string $description, array $nodes, string $ownerId, int $ownerType): Context {
		$context = new Context();
		$context->setName(trim($name));
		$context->setIcon(trim($iconName));
		$context->setDescription(trim($description));
		$context->setOwnerId($ownerId);
		$context->setOwnerType($ownerType);

		$this->atomic(function () use ($context, $nodes): void {
			$this->contextMapper->insert($context);

			if (!empty($nodes)) {
				$context->resetUpdatedFields();
				$this->insertNodesFromArray($context, $nodes);
			}
			$this->insertPage($context);

			$this->menuItemMapper->insert(MenuItem::forStartPage($context->getId(), (int)array_key_first($context->getPages())));
		}, $this->dbc);
		$this->auditLogService->log(Operation::ContextCreated, 'Tables application with ID %s was created for user %s', [
			'contextId' => $context->getId(),
			'ownerId' => $ownerId,
			'nodes' => array_map(static fn (array $node): array => ['nodeType' => (int)$node['type'], 'nodeId' => (int)$node['id']], $nodes),
		]);

		return $context;
	}

	/**
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int}> $nodes
	 * @throws Exception
	 * @throws DoesNotExistException
	 * @throws PermissionError|MultipleObjectsReturnedException
	 */
	public function update(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes): Context {
		// a refused or failing request changes nothing
		[$context, $changes] = $this->atomic(fn (): array => $this->updateInTransaction($contextId, $userId, $name, $iconName, $description, $nodes), $this->dbc);
		$this->auditLogService->log(Operation::ContextUpdated, 'Tables application with ID %s was updated', ['contextId' => $contextId] + $changes);
		return $context;
	}

	/**
	 * @return array{Context, array{addedNodes: list<array{nodeType: int, nodeId: int, permissions: int}>, removedNodes: list<array{nodeType: int, nodeId: int}>, updatedNodes: list<array{nodeType: int, nodeId: int, previousPermissions: int, permissions: int}>}} the saved application and what changed, for the audit log
	 * @throws Exception|PermissionError|NotFoundError
	 */
	private function updateInTransaction(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes): array {
		$this->contextMapper->lock($contextId);
		$context = $this->contextMapper->findById($contextId, $userId);

		if ($name !== null) {
			$context->setName(trim($name));
		}
		if ($iconName !== null) {
			$context->setIcon(trim($iconName));
		}
		if ($description !== null) {
			$context->setDescription(trim($description));
		}

		$hasUpdatedNodeInformation = false;
		$addedNodes = [];
		$removedNodes = [];
		$updatedNodes = [];
		if ($nodes !== null) {
			$currentNodes = $context->getNodes();
			$currentPages = $context->getPages();

			$nodesBeingRemoved = [];
			$nodesBeingAdded = [];
			$nodesBeingKept = [];
			$nodeOrders = [];

			// new node relationships do not have an ID. We can recognize them
			// through their nodeType and nodeIds. For this we need to transform
			// the known relationships` keys to a compatible format.
			$oldNodeResolvableIdMapper = [];
			foreach ($currentNodes as $i => $oldNode) {
				$key = sprintf('t%di%d', $oldNode['node_type'], $oldNode['node_id']);
				$oldNodeResolvableIdMapper[$key] = $i;
			}

			foreach ($nodes as $index => $node) {
				$key = sprintf('t%di%d', $node['type'], $node['id']);
				$nodeOrders[$key] = isset($node['order']) ? (int)$node['order'] : ($index + 1) * 10;
				if (isset($oldNodeResolvableIdMapper[$key])) {
					$nodesBeingKept[$key] = $node;
					// a node that is kept without permissions keeps the ones it has
					if (isset($node['permissions']) && $node['permissions'] !== $currentNodes[$oldNodeResolvableIdMapper[$key]]['permissions']) {
						$nodeRel = $this->contextNodeRelMapper->findById($currentNodes[$oldNodeResolvableIdMapper[$key]]['id']);
						$updatedNodes[] = [
							'nodeType' => $nodeRel->getNodeType(),
							'nodeId' => $nodeRel->getNodeId(),
							'previousPermissions' => $nodeRel->getPermissions(),
							'permissions' => (int)$node['permissions'],
						];
						$nodeRel->setPermissions($node['permissions']);
						$this->contextNodeRelMapper->update($nodeRel);
						$currentNodes[$oldNodeResolvableIdMapper[$key]]['permissions'] = $nodeRel->getPermissions();
						$hasUpdatedNodeInformation = true;
					}
					unset($oldNodeResolvableIdMapper[$key]);
					continue;
				}
				$nodesBeingAdded[$key] = $node;
			}

			foreach (array_diff_key($oldNodeResolvableIdMapper, $nodesBeingAdded, $nodesBeingKept) as $toRemoveId) {
				$nodesBeingRemoved[$toRemoveId] = $currentNodes[$toRemoveId];
			}
			unset($nodesBeingKept);

			$hasUpdatedNodeInformation = $hasUpdatedNodeInformation || !empty($nodesBeingAdded) || !empty($nodesBeingRemoved);

			foreach ($nodesBeingAdded as $node) {
				if (!$this->permissionsService->canManageNodeById((int)$node['type'], (int)$node['id'], $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', (int)$node['id'], (int)$node['type']));
				}
			}

			foreach ($nodesBeingRemoved as $node) {
				$removedNodes[] = ['nodeType' => (int)$node['node_type'], 'nodeId' => (int)$node['node_id']];
				/** @var ContextNodeRelation $removedNode */
				/** @var PageContent[] $removedContents */
				[$removedNode, $removedContents] = $this->removeNodeFromContextAndPages($node['id']);
				foreach ($removedContents as $removedContent) {
					unset($currentPages[$removedContent->getPageId()]['content'][$removedContent->getId()]);
				}
				unset($currentNodes[$removedNode->getId()]);
			}
			unset($nodesBeingRemoved);

			foreach ($nodesBeingAdded as $key => $node) {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);
				$permissions = (int)($node['permissions'] ?? Application::PERMISSION_READ);
				$addedNodes[] = ['nodeType' => $nodeType, 'nodeId' => $nodeId, 'permissions' => $permissions];

				/** @var ContextNodeRelation $addedNode */
				/** @var PageContent $updatedContent */
				[$addedNode, $updatedContent] = $this->addNodeToContextAndStartpage(
					$contextId,
					$node['id'],
					$node['type'],
					$permissions,
					$nodeOrders[$key],
					$userId
				);
				// The same shape as the nodes and contents the mapper loads
				$currentNodes[$addedNode->getId()] = [
					'id' => $addedNode->getId(),
					'node_id' => $addedNode->getNodeId(),
					'node_type' => $addedNode->getNodeType(),
					'permissions' => $addedNode->getPermissions(),
				];
				$currentPages[$updatedContent->getPageId()]['content'][$updatedContent->getId()] = [
					'order' => $updatedContent->getOrder(),
					'node_rel_id' => $updatedContent->getNodeRelId(),
				];
			}
			unset($nodesBeingAdded);

			// Update order of nodes
			$startPageId = null;
			foreach ($currentPages as $page) {
				if ($page['page_type'] === Page::TYPE_STARTPAGE) {
					$startPageId = $page['id'];
					break;
				}
			}

			if ($startPageId !== null && isset($currentPages[$startPageId]['content'])) {
				$nodeTypeIdToRelId = [];
				foreach ($currentNodes as $relId => $nodeData) {
					$key = sprintf('t%di%d', $nodeData['node_type'], $nodeData['node_id']);
					$nodeTypeIdToRelId[$key] = $relId;
				}

				$relIdToContentId = [];
				foreach ($currentPages[$startPageId]['content'] as $contentId => $content) {
					$relIdToContentId[$content['node_rel_id']] = $contentId;
				}

				$contentsToUpdate = [];
				foreach ($nodes as $node) {
					$key = sprintf('t%di%d', $node['type'], $node['id']);
					if (isset($nodeTypeIdToRelId[$key])) {
						$relId = $nodeTypeIdToRelId[$key];
						if (isset($relIdToContentId[$relId])) {
							$contentId = $relIdToContentId[$relId];
							$newOrder = $nodeOrders[$key];

							if ($currentPages[$startPageId]['content'][$contentId]['order'] !== $newOrder) {
								$contentsToUpdate[] = [
									'id' => $contentId,
									'order' => $newOrder
								];
								$currentPages[$startPageId]['content'][$contentId]['order'] = $newOrder;
								$hasUpdatedNodeInformation = true;
							}
						}
					}
				}

				// a failed write fails the update, so the answer never shows an order that was not saved
				foreach ($contentsToUpdate as $content) {
					$this->updatePageContent($startPageId, $content['id'], $content['order']);
				}
			}
		}

		$context = $this->contextMapper->update($context);
		if (isset($currentNodes, $currentPages) && $hasUpdatedNodeInformation) {
			$context->setNodes($currentNodes);
			$context->setPages($currentPages);
		}

		return [$context, [
			'addedNodes' => $addedNodes,
			'removedNodes' => $removedNodes,
			'updatedNodes' => $updatedNodes,
		]];
	}

	/**
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function delete(int $contextId, string $userId): Context {
		$context = $this->contextMapper->findById($contextId, $userId);

		$this->atomic(function () use ($context): void {
			// a page added in the meantime waits for this and then finds no application,
			// and a delete that waited for another one finds it gone
			if (!$this->contextMapper->lock($context->getId())) {
				throw new NotFoundError('Application ' . $context->getId() . ' does not exist');
			}
			$this->shareService->deleteAllForContext($context);
			$this->contextNodeRelMapper->deleteAllByContextId($context->getId());
			$pageIds = $this->pageMapper->getPageIdsForContext($context->getId());
			$this->widgetService->deleteByPageIds($pageIds);
			foreach ($pageIds as $pageId) {
				$this->pageContentMapper->deleteByPageId($pageId);
				$this->pageMapper->deleteByPageId($pageId);
			}
			$this->menuItemMapper->deleteByContextId($context->getId());
			$this->contextMapper->delete($context);
		}, $this->dbc);
		$this->auditLogService->log(Operation::ContextDeleted, 'Tables application with ID %s was deleted', [
			'contextId' => $context->getId(),
			'ownerId' => $context->getOwnerId(),
		]);
		return $context;
	}

	public function deleteNodeRel(int $nodeId, int $nodeType): void {
		try {
			$this->atomic(function () use ($nodeId, $nodeType): void {
				$this->lockContexts($this->contextNodeRelMapper->getContextIdsForNode($nodeId, $nodeType));
				$nodeRelIds = $this->contextNodeRelMapper->getRelIdsForNode($nodeId, $nodeType);
				$this->widgetService->deleteSourcesByNodeRelIds($nodeRelIds);
				$this->pageContentMapper->deleteByNodeRelIds($nodeRelIds);
				$this->menuItemMapper->deleteByNodeRelIds($nodeRelIds);
				$this->contextNodeRelMapper->deleteByNodeRelIds($nodeRelIds);
			}, $this->dbc);
		} catch (Exception $e) {
			$this->logger->error('Something went wrong while deleting node relation for node id: ' . (string)$nodeId . ' and node type ' . (string)$nodeType, ['exception' => $e]);
		}
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws BadRequestError
	 */
	public function transfer(int $contextId, string $newOwnerId, int $newOwnerType): Context {
		$context = $this->contextMapper->findById($contextId);

		// the owner type check can be dropped as soon as NC 29 is the lowest supported version,
		// as the int range as defined in the Controller will be enforced by the Http/Dispatcher.
		if ($newOwnerType !== Application::OWNER_TYPE_USER) {
			throw new BadRequestError('Unsupported owner type');
		}

		if (!$this->userManager->userExists($newOwnerId)) {
			throw new BadRequestError('User does not exist');
		}

		$oldOwnerId = $context->getOwnerId();
		$context->setOwnerId($newOwnerId);
		$context->setOwnerType($newOwnerType);

		try {
			$context = $this->atomic(function () use ($context, $contextId, $newOwnerId, $oldOwnerId) {
				$context = $this->contextMapper->update($context);
				$this->shareService->transferSharesForContext($contextId, $newOwnerId, $oldOwnerId);
				return $context;
			}, $this->dbc);
		} catch (\Exception $e) {
			$this->logger->error('Failed to transfer context ownership: ' . $e->getMessage(), ['exception' => $e]);
			throw new InternalError('Failed to transfer context ownership: ' . $e->getMessage());
		}

		$this->auditLogService->log(Operation::ContextTransferred, 'Tables application with ID %s was transferred to user %s', [
			'contextId' => $contextId,
			'toUserId' => $newOwnerId,
			'fromUserId' => $oldOwnerId,
		]);

		return $context;
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function addNodeToContextById(int $contextId, int $nodeId, int $nodeType, int $permissions, ?string $userId): ContextNodeRelation {
		$context = $this->contextMapper->findById($contextId, $userId, false);
		return $this->addNodeToContext($context, $nodeId, $nodeType, $permissions);
	}

	/**
	 * @throws Exception
	 */
	public function removeNodeFromContext(ContextNodeRelation $nodeRelation): ContextNodeRelation {
		return $this->contextNodeRelMapper->delete($nodeRelation);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function removeNodeFromContextById(int $nodeRelationId): ContextNodeRelation {
		$nodeRelation = $this->contextNodeRelMapper->findById($nodeRelationId);
		return $this->contextNodeRelMapper->delete($nodeRelation);
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function addNodeToContextAndStartpage(int $contextId, int $nodeId, int $nodeType, int $permissions, int $order, string $userId): array {
		$relation = $this->addNodeToContextById($contextId, $nodeId, $nodeType, $permissions, $userId);
		$pageContent = $this->addNodeRelToPage($relation, $order);
		return [$relation, $pageContent];
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function removeNodeFromContextAndPages(int $nodeRelationId): array {
		return $this->atomic(function () use ($nodeRelationId): array {
			// the order of deleteNodeRel(): application, widget sources, page contents, menu items, relation
			$nodeRelation = $this->contextNodeRelMapper->findById($nodeRelationId);
			$this->lockContexts([$nodeRelation->getContextId()]);
			$this->widgetService->deleteSourcesByNodeRelIds([$nodeRelationId]);
			$contents = $this->pageContentMapper->findByNodeRelation($nodeRelationId);
			$this->pageContentMapper->deleteByNodeRelIds([$nodeRelationId]);
			$this->menuItemMapper->deleteByNodeRelIds([$nodeRelationId]);
			$nodeRelation = $this->removeNodeFromContext($nodeRelation);
			return [$nodeRelation, $contents];
		}, $this->dbc);
	}

	/**
	 * Locks application rows until the transaction ends, in ascending id order. A write
	 * that removes tables or views from applications takes them before it touches widgets,
	 * contents or relations, the order of a page save and of an application delete, so
	 * neither waits for the other while holding what the other needs.
	 *
	 * @param list<int> $contextIds
	 * @throws Exception
	 */
	private function lockContexts(array $contextIds): void {
		$contextIds = array_values(array_unique($contextIds));
		sort($contextIds);
		foreach ($contextIds as $contextId) {
			$this->contextMapper->lock($contextId);
		}
	}

	/**
	 * @throws Exception
	 */
	public function addNodeToContext(Context $context, int $nodeId, int $nodeType, int $permissions): ContextNodeRelation {
		$contextNodeRel = new ContextNodeRelation();
		$contextNodeRel->setContextId($context->getId());
		$contextNodeRel->setNodeId($nodeId);
		$contextNodeRel->setNodeType($nodeType);
		$contextNodeRel->setPermissions($permissions);

		return $this->contextNodeRelMapper->insert($contextNodeRel);
	}

	public function addNodeRelToPage(ContextNodeRelation $nodeRel, ?int $order = null, ?int $pageId = null): PageContent {
		if ($pageId === null) {
			// when no page is given, find the startpage to add it to
			$context = $this->contextMapper->findById($nodeRel->getContextId(), null, false);
			$pages = $context->getPages();
			foreach ($pages as $page) {
				if ($page['page_type'] === 'startpage') {
					$pageId = $page['id'];
					break;
				}
			}
		}

		$pageContent = $this->pageContentMapper->findByPageAndNodeRelation($pageId, $nodeRel->getId());

		if ($pageContent === null) {
			$pageContent = new PageContent();
			$pageContent->setPageId($pageId);
			$pageContent->setNodeRelId($nodeRel->getId());
			$pageContent->setOrder($order ?? 100); //FIXME: demand or calc order

			$pageContent = $this->pageContentMapper->insert($pageContent);
		}
		return $pageContent;
	}

	public function updateContentOrder(int $pageId, array $contents): array {
		$updated = [];
		foreach ($contents as $content) {
			try {
				$updated[] = $this->updatePageContent($pageId, $content['id'], $content['order']);
			} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception|InvalidArgumentException $e) {
				$this->logger->info('Could not updated order of content with ID {cID}', [
					'cID' => $content['id'],
					'exception' => $e,
				]);
			}
		}
		return $updated;
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InvalidArgumentException
	 */
	protected function updatePageContent(int $pageId, int $contentId, int $order): PageContent {
		$pageContent = $this->pageContentMapper->findById($contentId);
		if ($pageContent->getPageId() !== $pageId) {
			throw new InvalidArgumentException('Content does not belong to given page');
		}
		$pageContent->setOrder($order);
		return $this->pageContentMapper->update($pageContent);
	}

	protected function insertPage(Context $context): void {
		$page = new Page();
		$page->setContextId($context->getId());
		$page->setPageType(Page::TYPE_STARTPAGE);
		$page->setSlug(Page::START_PAGE_SLUG);
		$this->pageMapper->insert($page);

		$addedPage = $page->jsonSerialize();

		$i = 1;
		$contextNodes = $context->getNodes();
		if ($contextNodes) {
			foreach ($contextNodes as $node) {
				$pageContent = new PageContent();
				$pageContent->setPageId($page->getId());
				$pageContent->setNodeRelId($node['id']);
				$pageContent->setOrder(10 * $i++);

				$this->pageContentMapper->insert($pageContent);

				$addedPage['content'][$pageContent->getId()] = $pageContent->jsonSerialize();
				// the content is already embedded in the page
				unset($addedPage['content'][$pageContent->getId()]['pageId']);
			}
		}

		$this->insertStartPageWidgets($page->getId());

		$context->setPages([$addedPage['id'] => $addedPage]);
	}

	/**
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int}> $nodes
	 * @throws PermissionError|InvalidArgumentException
	 */
	protected function insertNodesFromArray(Context $context, array $nodes): void {
		$addedNodes = [];

		$userId = $context->getOwnerType() === Application::OWNER_TYPE_USER ? $context->getOwnerId() : null;
		foreach ($nodes as $node) {
			try {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);

				if (!$this->permissionsService->canManageNodeById($nodeType, $nodeId, $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', $nodeId, $nodeType));
				}
				$contextNodeRel = $this->addNodeToContext($context, $nodeId, $nodeType, $node['permissions'] ?? Application::PERMISSION_READ);
				$addedNodes[] = $contextNodeRel->jsonSerialize();
			} catch (Exception $e) {
				$this->logger->warning('Could not add node {ntype}/{nid} to context {cid}, skipping.', [
					'app' => Application::APP_ID,
					'ntype' => $node['type'],
					'nid' => $node['id'],
					'permissions' => $node['permissions'] ?? '',
					'cid' => $context->getId(),
					'exception' => $e,
				]);
			}
		}
		$context->setNodes($addedNodes);
	}

	/**
	 * The exported pages that can be imported: a start page or a grid page, and at most
	 * one start page. Others are skipped with a warning.
	 *
	 * @param array<array-key, mixed> $pages exported pages
	 * @return array<array-key, array<array-key, mixed>>
	 */
	private function importablePages(array $pages): array {
		$importable = [];
		$hasStartPage = false;
		foreach ($pages as $key => $pageArr) {
			$reason = self::pageSkipReason($pageArr, $hasStartPage);
			if ($reason !== null) {
				$this->logger->warning('Skipping an imported page: ' . $reason . '.');
				continue;
			}
			$importable[$key] = $pageArr;
		}
		return $importable;
	}

	/**
	 * Why an exported page cannot be imported, or null when it can: it must be a start
	 * page or a grid page, and an application has one start page.
	 *
	 * @param bool $hasStartPage whether an earlier page of the import is the start page; set when this one is
	 */
	private static function pageSkipReason(mixed $pageArr, bool &$hasStartPage): ?string {
		$type = is_array($pageArr) ? ($pageArr['page_type'] ?? null) : null;
		if ($type !== Page::TYPE_STARTPAGE && $type !== Page::TYPE_GRID) {
			return 'its type is not ' . Page::TYPE_STARTPAGE . ' or ' . Page::TYPE_GRID;
		}
		if ($type === Page::TYPE_STARTPAGE && $hasStartPage) {
			return 'an application has one start page';
		}
		$hasStartPage = $hasStartPage || $type === Page::TYPE_STARTPAGE;
		return null;
	}

	/**
	 * Imports an application of a user's data that holds the given table. Its menu keeps
	 * the links, the items for its pages and the items for the table, found by the uuid
	 * it was exported with. Items for other tables and for views of the application are
	 * left out, as each table brings its own copy of the application. Without a menu, when
	 * none of its items is kept, or when none of the kept items opens the start page, the
	 * menu gets only the item that opens the start page.
	 *
	 * @param Table $table
	 * @param array $context
	 * @param int $tableOldId
	 * @param string|null $tableOldUuid
	 *
	 * @return Context|null
	 *
	 * @throws \Exception
	 */
	public function importContext(Table $table, array $context, int $tableOldId, ?string $tableOldUuid = null): ?Context {
		// checking if any node in $context['nodes'] matches the old table id
		$hasMatchingNode = false;
		if (!empty($context['nodes'])) {
			foreach ($context['nodes'] as $nodeArr) {
				if (($nodeArr['node_id'] ?? null) == $tableOldId) {
					$hasMatchingNode = true;
					break;
				}
			}
		}

		if (!$hasMatchingNode) {
			return null;
		}

		return $this->atomic(fn (): Context => $this->insertImportedContext($table, $context, $tableOldId, $tableOldUuid), $this->dbc);
	}

	/**
	 * Inserts an exported application with its node relations, pages and page contents,
	 * and a menu that opens its start page.
	 *
	 * @throws Exception
	 */
	private function insertImportedContext(Table $table, array $context, int $tableOldId, ?string $tableOldUuid): Context {
		$newContext = new Context();
		$newContext->setName($context['name'] ?? '');
		$newContext->setIcon($context['iconName'] ?? '');
		$newContext->setDescription($context['description'] ?? '');
		$newContext->setOwnerId($table->getOwnership() ?? '');
		$newContext->setOwnerType($context['ownerType'] ?? 0);
		$this->contextMapper->insert($newContext);

		// insert nodes
		$nodeRelMap = [];
		// the relations of the table being imported, the only node a widget source can keep
		$sourceRelMap = [];
		if (!empty($context['nodes'])) {
			foreach ($context['nodes'] as $nodeArr) {
				$nodeType = $nodeArr['node_type'] ?? $nodeArr['nodeType'] ?? 0;
				$contextNodeRel = new ContextNodeRelation();
				$contextNodeRel->setContextId($newContext->getId());
				$contextNodeRel->setNodeId($table->getId());
				$contextNodeRel->setNodeType($nodeType);
				$contextNodeRel->setPermissions($nodeArr['permissions'] ?? 0);
				$contextNodeRel = $this->contextNodeRelMapper->insert($contextNodeRel);
				$oldRelId = self::importedKey($nodeArr['id'] ?? null);
				if ($oldRelId === null) {
					continue;
				}
				$nodeRelMap[$oldRelId] = $contextNodeRel;
				$oldNodeId = $nodeArr['node_id'] ?? $nodeArr['nodeId'] ?? null;
				if (is_numeric($nodeType) && (int)$nodeType === Application::NODE_TYPE_TABLE && is_numeric($oldNodeId) && (int)$oldNodeId === $tableOldId) {
					$sourceRelMap[$oldRelId] = $contextNodeRel;
				}
			}
		}

		// insert pages
		$pageIdsBySlug = [];
		$pages = $this->importablePages(is_array($context['pages'] ?? null) ? $context['pages'] : []);
		$slugs = $this->importedPageSlugs($pages);
		$startPageId = null;
		foreach ($pages as $pageKey => $pageArr) {
			$page = new Page();
			$page->setContextId($newContext->getId());
			$page->setPageType($pageArr['page_type'] ?? '');
			$page->setTitle($this->importedText($pageArr['title'] ?? null, TextHelper::TITLE_MAX_LENGTH, 'page title'));
			$page->setIcon($this->importedIcon($pageArr['icon'] ?? null));
			$page->setDescription($this->importedText($pageArr['description'] ?? null, TextHelper::DESCRIPTION_MAX_LENGTH, 'page description'));
			if ($slugs[$pageKey] === null) {
				$page = $this->pageMapper->insertWithDefaultName($page);
			} else {
				$page->setSlug($slugs[$pageKey]);
				$page = $this->pageMapper->insert($page);
			}
			if ($startPageId === null && $page->getPageType() === Page::TYPE_STARTPAGE) {
				$startPageId = $page->getId();
			}
			if ($page->getPageType() === Page::TYPE_GRID && trim((string)$page->getTitle()) === '') {
				// a grid page is named by its title, so it never stays without one
				$page->resetUpdatedFields();
				$page->setTitle((string)$page->getSlug());
				$this->pageMapper->update($page);
			}
			if (is_string($pageArr['slug'] ?? null)) {
				$pageIdsBySlug[$pageArr['slug']] ??= $page->getId();
			}

			// insert page conten
			if (!empty($pageArr['content'])) {
				foreach ($pageArr['content'] as $contentArr) {
					$oldNodeRelId = self::importedKey($contentArr['node_rel_id'] ?? $contentArr['nodeRelId'] ?? null);
					$newNodeRel = $oldNodeRelId !== null ? ($nodeRelMap[$oldNodeRelId] ?? null) : null;
					if ($newNodeRel === null) {
						continue;
					}
					$pageContent = new PageContent();
					$pageContent->setPageId($page->getId());
					$pageContent->setNodeRelId($newNodeRel->getId());
					$pageContent->setOrder($contentArr['order'] ?? 100);
					$this->pageContentMapper->insert($pageContent);
				}
			}

			// A start page exported before pages held widgets starts filled, like a new one
			if ($page->getPageType() === Page::TYPE_STARTPAGE && !array_key_exists('widgets', $pageArr)) {
				$this->insertStartPageWidgets($page->getId());
			}

			$widgets = is_array($pageArr['widgets'] ?? null) ? array_values($pageArr['widgets']) : [];
			if (count($widgets) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
				$this->logger->warning('Skipping ' . (count($widgets) - GridWidgetTypes::MAX_WIDGETS_PER_PAGE) . ' imported widgets: a page holds at most ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . '.');
			}
			$this->importWidgets($page->getId(), array_slice($widgets, 0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE), $sourceRelMap);
		}

		if ($startPageId === null) {
			$this->logger->warning('An imported application had no start page; it gets a new one.');
			$startPageId = $this->insertImportedStartPage($newContext->getId(), in_array(Page::START_PAGE_SLUG, $slugs, true), array_values($nodeRelMap));
		}

		$menuKept = false;
		if (is_array($context['menu'] ?? null)) {
			$tableRelation = reset($sourceRelMap);
			try {
				$this->logSkippedMenuItems($this->menuService->import(
					$this->contextMapper->findById($newContext->getId()),
					$context['menu'],
					static fn (string $kind, string $uuid): int => $kind === 'table' && $uuid === $tableOldUuid && $tableRelation !== false
						? $tableRelation->getId()
						: throw new BadRequestError('Its ' . $kind . ' ' . $uuid . ' is not the table of this copy: the account import brings one table per copy of the application.'),
					static fn (string $slug): ?int => $pageIdsBySlug[$slug] ?? null,
				));
			} catch (BadRequestError $e) {
				$this->logger->warning('Skipping an imported menu: ' . $e->getMessage());
			}
			$menuKept = $this->menuItemMapper->findByContextId($newContext->getId()) !== [];
		}
		if (!$menuKept) {
			$this->menuItemMapper->insert(MenuItem::forStartPage($newContext->getId(), $startPageId));
		}

		return $newContext;
	}

	/**
	 * A start page for an imported application that came without one, holding all of its
	 * tables and views. It is named `dashboard` unless an imported page took that name.
	 *
	 * @param list<ContextNodeRelation> $nodeRelations
	 * @return int the id of the start page
	 * @throws Exception
	 */
	private function insertImportedStartPage(int $contextId, bool $startPageNameTaken, array $nodeRelations): int {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_STARTPAGE);
		if ($startPageNameTaken) {
			$page = $this->pageMapper->insertWithDefaultName($page);
		} else {
			$page->setSlug(Page::START_PAGE_SLUG);
			$page = $this->pageMapper->insert($page);
		}
		foreach ($nodeRelations as $i => $nodeRelation) {
			$pageContent = new PageContent();
			$pageContent->setPageId($page->getId());
			$pageContent->setNodeRelId($nodeRelation->getId());
			$pageContent->setOrder(10 * ($i + 1));
			$this->pageContentMapper->insert($pageContent);
		}
		$this->insertStartPageWidgets($page->getId());
		return $page->getId();
	}

	/**
	 * Fills a new start page with a widget that lists the tables and views of its application.
	 *
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function insertStartPageWidgets(int $pageId): void {
		$this->widgetService->insertAll($pageId, $this->gridWidgetTypes->startPageWidgets());
	}

	/**
	 * @param list<array{index: int, title: ?string, reason: string}> $skipped
	 */
	private function logSkippedMenuItems(array $skipped): void {
		if ($skipped !== []) {
			$this->logger->warning('Skipping imported menu items: ' . implode('; ', array_map(static fn (array $item): string => $item['index'] . ': ' . $item['reason'], $skipped)));
		}
	}

	/**
	 * The table or view (by kind, `table` or `view`) with a uuid, or null when it is not here.
	 *
	 * @throws Exception
	 */
	private function findNodeByUuid(string $kind, string $uuid): Table|View|null {
		try {
			return $kind === 'table' ? $this->tableMapper->findByUuid($uuid) : $this->viewMapper->findByUuid($uuid);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * The slugs of the pages of an imported application, by page key. A valid
	 * exported name is kept unless an earlier page of the import uses it or it has the
	 * reserved form `page_<id>`, a start page without one gets `dashboard` while it is
	 * free, and null leaves the default name.
	 *
	 * @param array<array-key, mixed> $pages exported pages
	 * @return array<array-key, ?string>
	 */
	private function importedPageSlugs(array $pages): array {
		$names = [];
		$taken = [];
		foreach ($pages as $key => $pageArr) {
			$name = is_array($pageArr) ? ($pageArr['slug'] ?? null) : null;
			$names[$key] = null;
			if (is_string($name) && TechnicalNameValidator::isValid($name) && !Page::isDefaultSlug($name) && !isset($taken[$name])) {
				$names[$key] = $name;
				$taken[$name] = true;
			}
		}
		foreach ($pages as $key => $pageArr) {
			$isStartPage = is_array($pageArr) && ($pageArr['page_type'] ?? '') === Page::TYPE_STARTPAGE;
			if ($names[$key] === null && $isStartPage && !isset($taken[Page::START_PAGE_SLUG])) {
				$names[$key] = Page::START_PAGE_SLUG;
				$taken[Page::START_PAGE_SLUG] = true;
			}
		}
		return $names;
	}

	/**
	 * The pages of an application, each with its widgets.
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws Exception
	 */
	public function getPagesWithWidgets(Context $context): array {
		$pages = $context->getPages() ?? [];
		$widgets = $this->widgetService->findByPageIds(array_keys($pages));
		foreach ($pages as $pageId => $page) {
			$pages[$pageId]['widgets'] = $widgets[$pageId] ?? [];
		}
		return $pages;
	}

	/**
	 * Gives every page of the applications its widgets, with one query for all of them.
	 *
	 * @param Context[] $contexts
	 * @throws Exception
	 */
	public function addWidgetsToPages(array $contexts): void {
		$pageIds = [];
		foreach ($contexts as $context) {
			array_push($pageIds, ...array_keys($context->getPages() ?? []));
		}
		$widgets = $this->widgetService->findByPageIds($pageIds);
		foreach ($contexts as $context) {
			$pages = $context->getPages() ?? [];
			foreach ($pages as $pageId => $page) {
				$pages[$pageId]['widgets'] = $widgets[$pageId] ?? [];
			}
			$context->setPages($pages);
		}
	}

	/**
	 * Imports the widgets of a page the way the API would save them: a widget that does
	 * not pass is skipped with the reason, and a data widget keeps its source only when
	 * that table or view came along. A widget in a tab goes into the imported tabs widget
	 * it was in, and onto the page when that tabs widget or tab did not come along.
	 *
	 * @param list<mixed> $widgets
	 * @param array<array-key, ContextNodeRelation> $nodeRelMap new node relations by exported id
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function importWidgets(int $pageId, array $widgets, array $nodeRelMap): void {
		$inputs = [];
		foreach ($widgets as $index => $widgetArr) {
			try {
				$input = $this->gridWidgetTypes->readWidget($index, is_array($widgetArr) ? $this->prepareImportedWidget($widgetArr) : $widgetArr);
			} catch (BadRequestError $e) {
				$this->logger->warning('Skipping an imported widget: ' . $e->getMessage());
				continue;
			}
			$newNodeRel = $input->nodeRelId !== null ? ($nodeRelMap[$input->nodeRelId] ?? null) : null;
			$inputs[] = $input->withNodeRelId($newNodeRel?->getId());
		}
		$this->widgetService->insertAll($pageId, $this->placeImportedWidgets($inputs));
	}

	/**
	 * Puts each imported widget in the imported tabs widget it was in, named by its
	 * exported id, and onto the page when that tabs widget or tab did not come along.
	 *
	 * @param list<WidgetInput> $inputs the imported widgets with their exported ids
	 * @return list<WidgetInput> the widgets without ids, a widget in a tab naming its tabs widget by position
	 */
	private function placeImportedWidgets(array $inputs): array {
		$exportedIds = array_filter(array_map(static fn (WidgetInput $input): ?int => $input->id, $inputs), static fn (?int $id): bool => $id !== null);
		foreach ($inputs as $position => $input) {
			if ($input->parentId !== null && !in_array($input->parentId, $exportedIds, true)) {
				$this->logger->warning('Putting imported widget ' . $position . ' on the page: its tabs widget did not come along.');
				$inputs[$position] = $input->withParent(null, null);
			}
		}
		$inputs = GridWidgetTypes::resolveParents($inputs);
		// tabs widgets first: one that moves to the page can still hold the widgets of its tabs
		foreach ([true, false] as $tabsWidgets) {
			foreach ($inputs as $position => $input) {
				if (($input->type === GridWidgetTypes::TYPE_TABS) !== $tabsWidgets) {
					continue;
				}
				try {
					GridWidgetTypes::validateParent($position, $inputs);
				} catch (BadRequestError $e) {
					$this->logger->warning('Putting imported widget ' . $position . ' on the page: ' . $e->getMessage());
					$inputs[$position] = $input->withParent(null, null);
				}
			}
		}
		return array_map(static fn (WidgetInput $input): WidgetInput => $input->withId(null), $inputs);
	}

	/**
	 * A widget of an exported scheme read the way the API reads one, with its source set
	 * aside: a scheme names a table or view by uuid, which the caller resolves. It keeps its
	 * exported id until {@see self::placeImportedWidgets()} has put it in its tab.
	 *
	 * @return array{widget: WidgetInput, source: mixed}
	 * @throws BadRequestError
	 */
	private function readImportedWidget(int $index, mixed $widgetArr): array {
		if (!is_array($widgetArr)) {
			throw new BadRequestError('Widget ' . $index . ' must be an object.');
		}
		$widgetArr = $this->prepareImportedWidget($widgetArr);
		// the exported id only places the widgets of a tab, so one of another type is dropped
		if (!is_int($widgetArr['id'] ?? null)) {
			unset($widgetArr['id']);
		}
		$source = $widgetArr['source'] ?? null;
		$widgetArr['source'] = null;
		return ['widget' => $this->gridWidgetTypes->readWidget($index, $widgetArr), 'source' => $source];
	}

	/**
	 * An exported widget made ready for {@see GridWidgetTypes::readWidget()}. An unknown
	 * icon, or a source on a type that shows none, is dropped rather than the widget, and
	 * so is a parentIndex, as an export names the tabs widget by its id.
	 *
	 * @param array<array-key, mixed> $widgetArr
	 * @return array<array-key, mixed>
	 */
	private function prepareImportedWidget(array $widgetArr): array {
		unset($widgetArr['parentIndex']);
		if (isset($widgetArr['icon'])) {
			$widgetArr['icon'] = $this->importedIcon($widgetArr['icon']);
		}
		if (is_string($widgetArr['type'] ?? null) && !($this->gridWidgetTypes->all()[$widgetArr['type']]['hasSource'] ?? true)) {
			$widgetArr['source'] = null;
		}
		return $widgetArr;
	}

	/**
	 * An exported id usable as an array key, or null for a value of another type.
	 */
	private static function importedKey(mixed $id): int|string|null {
		return is_int($id) || is_string($id) ? $id : null;
	}

	/**
	 * An exported text, trimmed, or null when it is empty, not a text or too long.
	 */
	private function importedText(mixed $text, int $maxLength, string $what): ?string {
		try {
			return TextHelper::optional($text, $maxLength);
		} catch (\InvalidArgumentException $e) {
			$this->logger->warning('Dropping an imported ' . $what . ': it is ' . $e->getMessage() . '.');
			return null;
		}
	}

	/**
	 * An exported icon name, or null when this instance has no such icon.
	 */
	private function importedIcon(mixed $icon): ?string {
		return is_string($icon) && IconHelper::isValid($icon) ? $icon : null;
	}

	/**
	 * @param int $contextId
	 *
	 * @return ContextScheme
	 *
	 * @throws ContainerExceptionInterface
	 * @throws Exception
	 * @throws NotFoundError
	 * @throws NotFoundExceptionInterface
	 */
	public function getScheme(int $contextId, string $userId): ContextScheme {
		$context = $this->contextMapper->findById($contextId);
		$tableService = \OCP\Server::get(TableService::class);
		$viewService = \OCP\Server::get(ViewService::class);
		$nodes = $context->getNodes();
		$tables = [];

		foreach ($nodes as &$node) {
			if ($node['node_type'] === Application::NODE_TYPE_TABLE) {
				try {
					$table = $tableService->find($node['node_id']);
					$tableScheme = $tableService->getScheme($node['node_id'], $userId)->jsonSerialize();
					$tables[$node['node_id']] = $tableScheme;
					$node['node_uuid'] = $table->getUuid();
					$node['node_title'] = $table->getTitle();
				} catch (InternalError|PermissionError|NotFoundError $e) {
					$this->logger->error('Failed to enhance context scheme for table node: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
			if ($node['node_type'] === Application::NODE_TYPE_VIEW) {
				try {
					$view = $viewService->find($node['node_id']);
					$node['node_uuid'] = $view->getUuid();
					$node['node_title'] = $view->getTitle();
					if (isset($tables[$view->getTableId()])) {
						continue;
					}
					$tables[$view->getTableId()] = $tableService->getScheme($view->getTableId(), $userId)->jsonSerialize();
				} catch (InternalError|PermissionError|NotFoundError $e) {
					$this->logger->error('Failed to enhance context scheme for view node: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
		}

		return new ContextScheme(
			$context->getName(),
			$context->getIcon(),
			$context->getDescription(),
			array_values($nodes),
			self::exportPages($this->getPagesWithWidgets($context), $nodes),
			array_values($tables),
			$this->menuService->export($context),
		);
	}

	/**
	 * The pages of an application as a scheme carries them: the source of a widget also
	 * names its table or view by `targetType` and `targetUuid`, which an import resolves.
	 *
	 * @param array<int, array<string, mixed>> $pages the pages with their widgets
	 * @param array<array-key, array<string, mixed>> $nodes the nodes of the scheme, with their uuid
	 * @return array<int, array<string, mixed>>
	 */
	private static function exportPages(array $pages, array $nodes): array {
		$targets = [];
		foreach ($nodes as $node) {
			if (isset($node['node_uuid'])) {
				$targets[$node['id']] = [
					'targetType' => $node['node_type'] === Application::NODE_TYPE_TABLE ? 'table' : 'view',
					'targetUuid' => $node['node_uuid'],
				];
			}
		}
		foreach ($pages as $pageId => $page) {
			foreach ($page['widgets'] ?? [] as $index => $widget) {
				if (is_array($widget['source'] ?? null)) {
					$pages[$pageId]['widgets'][$index]['source'] += $targets[$widget['source']['nodeRelId']] ?? [];
				}
			}
		}
		return $pages;
	}

	/**
	 * @param int $contextId
	 * @param array $updateScheme
	 *
	 * @return array|array[]
	 *
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 * @throws BadRequestError
	 */
	public function compareSchemeChanges(int $contextId, array $updateScheme, string $userId): array {
		$context = $this->contextMapper->findById($contextId);
		$currentScheme = $this->getScheme($contextId, $userId);
		$tableService = \OCP\Server::get(TableService::class);

		$changes = [
			'name' => [
				'from' => $context->getName(),
				'to' => $updateScheme['name'] ?? $context->getName()
			],
			'icon' => [
				'from' => $context->getIcon(),
				'to' => $updateScheme['icon'] ?? $context->getIcon()
			],
			'description' => [
				'from' => $context->getDescription(),
				'to' => $updateScheme['description'] ?? $context->getDescription()
			],
			'nodes' => [
				'from' => $currentScheme->getNodes(),
				'to' => $updateScheme['nodes'] ?? $currentScheme->getNodes()
			],
		];

		$tables = $tableService->findAll();
		$tablesMap = [];
		foreach ($tables as $table) {
			$tablesMap[$table->getUuid()] = $table;
		}

		$updateSchemeTables = $updateScheme['tables'] ?? [];
		$changes['addTables'] = [];
		$changes['modifyTables'] = [];

		// Detect new tables
		foreach ($updateSchemeTables as $table) {
			if (!isset($tablesMap[$table['uuid']])) {
				$changes['addTables'][] = $table;
			}
		}

		// Detect modify tables
		foreach ($updateSchemeTables as $tableUpdateScheme) {
			if (isset($tablesMap[$tableUpdateScheme['uuid']])) {
				$tableLocalId = $tablesMap[$tableUpdateScheme['uuid']]->getId();
				$tableChanges = $tableService->compareTableSchemeChanges($tableLocalId, $tableUpdateScheme);
				if ($tableChanges['hasChanges']) {
					$changes['modifyTables'][$tableUpdateScheme['uuid']] = $tableChanges;
				}
			}
		}

		$pagesGiven = is_array($updateScheme['pages'] ?? null);
		$menuGiven = is_array($updateScheme['menu'] ?? null);
		if ($pagesGiven && !self::areSchemePages($updateScheme['pages'])) {
			throw new BadRequestError('The pages of a scheme must be objects.');
		}
		$schemeNodes = [];
		if (($pagesGiven && $updateScheme['pages'] !== []) || ($menuGiven && $updateScheme['menu'] !== [])) {
			$schemeNodes = $this->previewSchemeNodes(
				$currentScheme->getNodes() ?? [],
				is_array($updateScheme['nodes'] ?? null) ? $updateScheme['nodes'] : [],
				is_array($updateSchemeTables) ? $updateSchemeTables : [],
				$tablesMap,
				$userId,
			);
		}
		$schemePageIds = [];
		$addedPagePositions = [];
		if ($pagesGiven) {
			['pages' => $pages, 'skipped' => $skipped] = $this->resolveSchemePages($context, array_values($updateScheme['pages']), $schemeNodes);
			$changes['pages'] = [
				'to' => array_column($pages, 'entry'),
				'summary' => array_map(static fn (array $page): array => [
					'action' => $page['pageId'] === null ? 'add' : 'update',
					'pageType' => $page['pageType'],
					'title' => $page['title'],
					'currentTitle' => $page['currentTitle'],
					'slug' => $page['slug'],
					'widgetCount' => count($page['widgets']),
					'unlinkedWidgetCount' => $page['unlinkedWidgetCount'],
				], $pages),
				'skipped' => $skipped,
			];
			foreach ($pages as $position => $page) {
				if ($page['exportedSlug'] !== null) {
					$schemePageIds[$page['exportedSlug']] = $page['pageId'];
					if ($page['pageId'] === null) {
						$addedPagePositions[$page['exportedSlug']] = $position;
					}
				}
			}
		}
		if ($menuGiven && $updateScheme['menu'] !== []) {
			$changes['menu'] = ['from' => $currentScheme->getMenu()] + $this->menuService->previewSchemeImport(
				$context,
				$updateScheme['menu'],
				$schemePageIds,
				$schemeNodes,
				$addedPagePositions,
			);
			$currentNodes = $currentScheme->getNodes() ?? [];
			$changes['menu']['withCurrentNodes'] = $this->menuService->previewSchemeImport(
				$context,
				$updateScheme['menu'],
				$schemePageIds,
				$this->previewSchemeNodes($currentNodes, $currentNodes, [], $tablesMap, $userId),
				$addedPagePositions,
			);
		}

		return $changes;
	}

	/**
	 * Whether the pages of a scheme are all objects, in a list or by exported id as the
	 * export gives them.
	 *
	 * @psalm-assert-if-true array<array-key, array<array-key, mixed>> $pages
	 */
	public static function areSchemePages(mixed $pages): bool {
		return is_array($pages) && array_filter($pages, static fn (mixed $page): bool => !is_array($page)) === [];
	}

	/**
	 * The nodes of a scheme that an import makes nodes of the application, by node type and
	 * uuid (`<type>:<uuid>`) as {@see self::resolveSchemePages()} takes them, with their id
	 * when they are here: a node the application has, one the import adds and one here that
	 * the user can manage. Views of different tables can share a uuid, so a view is looked
	 * up only within its table among the tables of the scheme.
	 *
	 * @param array<array-key, mixed> $currentNodes the nodes of the application as its scheme lists them, with their uuid
	 * @param array<array-key, mixed> $schemeNodes
	 * @param array<array-key, mixed> $schemeTables
	 * @param array<string, Table> $localTables the tables here by uuid
	 * @return array<string, ?int>
	 * @throws Exception
	 */
	private function previewSchemeNodes(array $currentNodes, array $schemeNodes, array $schemeTables, array $localTables, string $userId): array {
		$current = [];
		foreach ($currentNodes as $node) {
			if (is_array($node) && is_string($node['node_uuid'] ?? null)) {
				$current[$node['node_type'] . ':' . $node['node_uuid']] = (int)$node['node_id'];
			}
		}
		$schemeTableUuids = [];
		$tableUuidOfView = [];
		foreach ($schemeTables as $table) {
			if (!is_array($table) || !is_string($table['uuid'] ?? null)) {
				continue;
			}
			$schemeTableUuids[$table['uuid']] = true;
			foreach (is_array($table['views'] ?? null) ? $table['views'] : [] as $view) {
				if (is_array($view) && is_string($view['uuid'] ?? null)) {
					$tableUuidOfView[$view['uuid']] = $table['uuid'];
				}
			}
		}

		$wanted = [];
		$lookUp = [];
		foreach ($schemeNodes as $node) {
			$nodeType = is_array($node) ? ($node['node_type'] ?? null) : null;
			$uuid = is_array($node) ? ($node['node_uuid'] ?? null) : null;
			if (($nodeType !== Application::NODE_TYPE_TABLE && $nodeType !== Application::NODE_TYPE_VIEW) || !is_string($uuid)) {
				continue;
			}
			$wanted[$nodeType . ':' . $uuid] = [$nodeType, $uuid];
			$table = $nodeType === Application::NODE_TYPE_VIEW ? ($localTables[$tableUuidOfView[$uuid] ?? ''] ?? null) : null;
			if ($table !== null && !isset($current[$nodeType . ':' . $uuid])) {
				$lookUp[$table->getId()][$uuid] = true;
			}
		}
		$localViews = [];
		if ($lookUp !== []) {
			$uuids = array_keys(array_merge(...array_values($lookUp)));
			foreach ($this->viewMapper->findByTableIdsAndUuids(array_keys($lookUp), $uuids) as $view) {
				$localViews[$view->getTableId() . ':' . $view->getUuid()] = $view->getId();
			}
		}

		$nodes = [];
		foreach ($wanted as $key => [$nodeType, $uuid]) {
			if (isset($current[$key])) {
				$nodes[$key] = $current[$key];
				continue;
			}
			if ($nodeType === Application::NODE_TYPE_TABLE) {
				$id = isset($localTables[$uuid]) ? $localTables[$uuid]->getId() : null;
				$added = $id === null && isset($schemeTableUuids[$uuid]);
			} else {
				$table = $localTables[$tableUuidOfView[$uuid] ?? ''] ?? null;
				$id = $table !== null ? ($localViews[$table->getId() . ':' . $uuid] ?? null) : null;
				$added = $id === null && isset($tableUuidOfView[$uuid]);
			}
			if ($id === null ? $added : $this->permissionsService->canManageNodeById($nodeType, $id, $userId)) {
				$nodes[$key] = $id;
			}
		}
		return $nodes;
	}

	/**
	 * Checks the pages of a scheme against an application of this instance. Pages follow
	 * {@see self::pageSkipReason()}: the start page of the scheme is the start page of the
	 * application, and a grid page is the grid page with its slug, or a new one,
	 * which keeps that name unless the start page has it. An automatic `page_<id>` slug
	 * holds the id of a page, which is unique on the instance, so it is the grid page of the
	 * application with that slug, or a new page with the default name. A scheme brings at most {@see self::MAX_SCHEME_PAGES} pages. A widget is checked as the
	 * API would save it, and the table or view it shows, named by uuid, must be a node of
	 * the application once the nodes of the scheme are imported; a widget never adds a
	 * node, and one whose table or view is not a node is kept without it. A widget that
	 * does not pass is skipped with the reason, and so is a page that cannot be imported;
	 * the pages past the limit, and the widgets of a page past
	 * {@see GridWidgetTypes::MAX_WIDGETS_PER_PAGE}, are skipped with one entry each.
	 *
	 * Each page comes with the id the scheme gives it, the id of the page it updates, its
	 * slug (null for a new page that gets the default name), the title it gets
	 * (the slug for a grid page without one) and its entry with the kept
	 * widgets only. The entry of a page added while the application has its slug leaves
	 * the slug out, so an import of the entry names no page of the application by it.
	 *
	 * @param list<array<array-key, mixed>> $schemePages
	 * @param array<string, ?int> $nodes the nodes of the application after the import, by node type and uuid (`<type>:<uuid>`), with their id when it is known
	 * @return array{pages: list<array{entry: array<array-key, mixed>, exportedSlug: ?string, pageId: ?int, pageType: string, slug: ?string, title: ?string, currentTitle: ?string, icon: ?string, description: ?string, widgets: list<array{widget: WidgetInput, source: ?array{0: int, 1: ?int}}>, unlinkedWidgetCount: int}>, skipped: list<array{pageIndex: int, page: mixed, widgetIndex: ?int, widget: mixed, reason: string}>}
	 */
	private function resolveSchemePages(Context $context, array $schemePages, array $nodes): array {
		$startPageId = null;
		$pageIdsByName = [];
		$takenNames = [];
		$currentPages = $context->getPages() ?? [];
		foreach ($currentPages as $pageId => $page) {
			$isStartPage = ($page['page_type'] ?? null) === Page::TYPE_STARTPAGE;
			if ($isStartPage) {
				$startPageId ??= (int)$pageId;
			}
			if (is_string($page['slug'] ?? null)) {
				$takenNames[$page['slug']] = true;
				if (!$isStartPage) {
					$pageIdsByName[$page['slug']] = (int)$pageId;
				}
			}
		}

		$pages = [];
		$skipped = [];
		$skip = static function (int $pageIndex, mixed $pageArr, string $reason, ?int $widgetIndex = null, mixed $widget = null) use (&$skipped): void {
			$skipped[] = [
				'pageIndex' => $pageIndex,
				'page' => is_array($pageArr) ? ($pageArr['title'] ?? $pageArr['slug'] ?? null) : null,
				'widgetIndex' => $widgetIndex,
				'widget' => is_array($widget) ? ($widget['title'] ?? null) : null,
				'reason' => $reason,
			];
		};
		if (count($schemePages) > self::MAX_SCHEME_PAGES) {
			$skip(self::MAX_SCHEME_PAGES, null, (count($schemePages) - self::MAX_SCHEME_PAGES) . ' pages past the limit of ' . self::MAX_SCHEME_PAGES . ' pages of a scheme');
			$schemePages = array_slice($schemePages, 0, self::MAX_SCHEME_PAGES);
		}
		$usedNames = [];
		$hasStartPage = false;
		foreach ($schemePages as $pageIndex => $pageArr) {
			$reason = self::pageSkipReason($pageArr, $hasStartPage);
			if ($reason !== null) {
				$skip($pageIndex, $pageArr, $reason);
				continue;
			}
			$pageType = $pageArr['page_type'] === Page::TYPE_STARTPAGE ? Page::TYPE_STARTPAGE : Page::TYPE_GRID;
			$name = $pageArr['slug'] ?? null;
			$name = is_string($name) && TechnicalNameValidator::isValid($name) && !isset($usedNames[$name]) ? $name : null;
			$pageId = null;
			$slug = null;
			if ($pageType === Page::TYPE_STARTPAGE) {
				if ($startPageId === null) {
					$skip($pageIndex, $pageArr, 'the application has no start page');
					continue;
				}
				$pageId = $startPageId;
			} elseif ($name !== null && isset($pageIdsByName[$name])) {
				$pageId = $pageIdsByName[$name];
			} elseif ($name !== null && !Page::isDefaultSlug($name) && !isset($takenNames[$name])) {
				$slug = $name;
			}
			if ($name !== null) {
				$usedNames[$name] = true;
			}
			if ($pageId !== null) {
				$slug = $currentPages[$pageId]['slug'] ?? null;
			}

			$widgets = [];
			$keptEntries = [];
			$unlinked = 0;
			$widgetArrs = is_array($pageArr['widgets'] ?? null) ? array_values($pageArr['widgets']) : [];
			if (count($widgetArrs) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
				$skip($pageIndex, $pageArr, (count($widgetArrs) - GridWidgetTypes::MAX_WIDGETS_PER_PAGE) . ' widgets past the limit of ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . ' widgets of a page');
				$widgetArrs = array_slice($widgetArrs, 0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE);
			}
			foreach ($widgetArrs as $widgetIndex => $widgetArr) {
				try {
					$widget = $this->readImportedWidget($widgetIndex, $widgetArr);
				} catch (BadRequestError $e) {
					$skip($pageIndex, $pageArr, $e->getMessage(), $widgetIndex, $widgetArr);
					continue;
				}
				$source = $widget['source'];
				$node = null;
				if ($source !== null) {
					$targetType = is_array($source) ? ($source['targetType'] ?? null) : null;
					$targetUuid = is_array($source) ? ($source['targetUuid'] ?? null) : null;
					$nodeType = $targetType === 'table' ? Application::NODE_TYPE_TABLE : Application::NODE_TYPE_VIEW;
					if (($targetType === 'table' || $targetType === 'view') && is_string($targetUuid) && array_key_exists($nodeType . ':' . $targetUuid, $nodes)) {
						$node = [$nodeType, $nodes[$nodeType . ':' . $targetUuid]];
					} else {
						$unlinked++;
					}
				}
				$widgets[] = ['widget' => $widget['widget'], 'source' => $node];
				$keptEntries[] = $widgetArr;
			}

			$title = $this->importedText($pageArr['title'] ?? null, TextHelper::TITLE_MAX_LENGTH, 'page title');
			$entry = ['widgets' => $keptEntries] + $pageArr;
			if ($pageId === null && $name !== null && isset($takenNames[$name])) {
				$entry['slug'] = null;
			}
			$pages[] = [
				'entry' => $entry,
				'exportedSlug' => $name,
				'pageId' => $pageId,
				'pageType' => $pageType,
				'slug' => $slug,
				// a grid page is named by its title, so it never stays without one
				'title' => $title ?? ($pageType === Page::TYPE_GRID ? $slug : null),
				'currentTitle' => $pageId !== null ? ($currentPages[$pageId]['title'] ?? null) : null,
				'icon' => $this->importedIcon($pageArr['icon'] ?? null),
				'description' => $this->importedText($pageArr['description'] ?? null, TextHelper::DESCRIPTION_MAX_LENGTH, 'page description'),
				'widgets' => $widgets,
				'unlinkedWidgetCount' => $unlinked,
			];
		}
		return ['pages' => $pages, 'skipped' => $skipped];
	}

	/**
	 * Saves the pages of a scheme as {@see self::resolveSchemePages()} resolved them. A page
	 * takes the title, icon and description of the scheme, and its widgets replace the
	 * widgets of the page. A new page without a free slug gets the default name,
	 * and a new grid page without a title gets that name as its title. Like a save through
	 * {@see PageService}, the import raises the version of every page it updates, so a save
	 * based on the version from before the import is refused.
	 *
	 * @param Context $context the application, loaded after its nodes were imported
	 * @param list<array{exportedSlug: ?string, pageId: ?int, pageType: string, slug: ?string, title: ?string, icon: ?string, description: ?string, widgets: list<array{widget: WidgetInput, source: ?array{0: int, 1: ?int}}>, ...}> $pages
	 * @return list<int> ids of the pages, in the order of `$pages`
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function importSchemePages(Context $context, array $pages): array {
		$relIds = [];
		foreach ($context->getNodes() ?? [] as $relId => $node) {
			$relIds[sprintf('t%di%d', $node['node_type'], $node['node_id'])] = (int)$relId;
		}
		$currentPages = $context->getPages() ?? [];
		$pageIds = [];
		foreach ($pages as $resolved) {
			$widgets = $this->placeImportedWidgets(array_map(
				static fn (array $kept): WidgetInput => $kept['widget']->withNodeRelId($kept['source'] !== null ? ($relIds[sprintf('t%di%d', $kept['source'][0], $kept['source'][1])] ?? null) : null),
				$resolved['widgets'],
			));
			$pageId = $resolved['pageId'];
			if ($pageId !== null) {
				$this->pageMapper->raiseVersion($pageId, null);
				$current = $currentPages[$pageId] ?? [];
				$page = Page::fromRow(['id' => $pageId, 'title' => $current['title'] ?? null, 'icon' => $current['icon'] ?? null, 'description' => $current['description'] ?? null]);
				$page->setTitle($resolved['title']);
				$page->setIcon($resolved['icon']);
				$page->setDescription($resolved['description']);
				if ($page->getUpdatedFields() !== []) {
					$this->pageMapper->update($page);
				}
				$this->widgetService->syncPage($pageId, $widgets);
			} else {
				$page = new Page();
				$page->setContextId($context->getId());
				$page->setPageType(Page::TYPE_GRID);
				$page->setTitle($resolved['title']);
				$page->setIcon($resolved['icon']);
				$page->setDescription($resolved['description']);
				if ($resolved['slug'] === null) {
					$page = $this->pageMapper->insertWithDefaultName($page);
				} else {
					$page->setSlug($resolved['slug']);
					$page = $this->pageMapper->insert($page);
				}
				if ($resolved['title'] === null) {
					$page->resetUpdatedFields();
					$page->setTitle((string)$page->getSlug());
					$this->pageMapper->update($page);
				}
				$pageId = $page->getId();
				$this->widgetService->insertAll($pageId, $widgets);
			}
			$pageIds[] = $pageId;
		}
		return $pageIds;
	}

	/**
	 * @param int $contextId
	 * @param string $name
	 * @param string $iconName
	 * @param string $description
	 * @param array $nodes
	 * @param array $tables
	 * @param string $userId
	 * @param list<mixed>|null $menu the menu of the scheme, see {@see MenuService::readExported()}; a page target names a page of `$pages` by its slug there before a page of the application, or a page the import adds by `#<position>` as {@see MenuService::previewSchemeImport()} names it; null leaves the menu alone
	 * @param array<array-key, array<array-key, mixed>>|null $pages the pages of the scheme, see {@see self::resolveSchemePages()}; null leaves the pages alone
	 *
	 * @return array{context: Context, menuSkipped: list<array{index: int, title: ?string, reason: string}>} the application and the menu items the import skipped
	 *
	 * @throws BadRequestError
	 * @throws ContainerExceptionInterface
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InternalError
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundError
	 * @throws NotFoundExceptionInterface
	 * @throws PermissionError
	 */
	public function importScheme(int $contextId, string $name, string $iconName, string $description, array $nodes, array $tables, string $userId, ?array $menu = null, ?array $pages = null): array {
		// Validate the structure of the columns and views arrays
		if (!isset($tables['addTables']) || !is_array($tables['addTables'])
			|| !isset($tables['modifyTables']) || !is_array($tables['modifyTables'])) {
			throw new BadRequestError('Invalid tables structure provided.');
		}

		$tableService = \OCP\Server::get(TableService::class);
		$viewService = \OCP\Server::get(ViewService::class);
		$columnService = \OCP\Server::get(ColumnService::class);

		foreach ($tables['addTables'] as $tableScheme) {
			$tableService->validateTableScheme($tableScheme);
			$table = $tableService->importTable($tableScheme, $userId);
			foreach ($tableScheme['columns'] as $columnData) {
				$columnService->importColumn($table, $columnData);
			}
			$newColumns = $columnService->findAllByTable($table->getId(), $userId, $table);
			$columnsMap = [];
			foreach ($newColumns as $column) {
				$columnsMap[$column->getUuid()] = $column;
			}
			foreach ($tableScheme['views'] as $viewData) {
				$viewData['viewSettings'] = ViewSettings::createFromInputArray($viewData['viewSettings'] ?? [], $columnsMap)->jsonSerialize();
				$viewData['columnSettings'] = ColumnSettings::createViewSettingsFromInputArray($viewData['columnSettings'], $columnsMap)->jsonSerialize();
				$viewData['sort'] = SortRuleSet::createFromInputArray($viewData['sort'], $columnsMap)->jsonSerialize();
				$viewData['filter'] = FilterSet::createFromInputArray($viewData['filter'], $columnsMap)->jsonSerialize();
				$viewService->importView($table->getId(), $viewData, $userId);
			}
		}

		foreach ($tables['modifyTables'] as $tableScheme) {
			if (!isset($tableScheme['uuid'])) {
				throw new BadRequestError('Table scheme must include a UUID for modification.');
			}
			$tableService->validateTableScheme($tableScheme);
			$table = $this->tableMapper->findByUuid($tableScheme['uuid']);
			$tableService->updateTableStructure($table->getId(), $tableScheme['columns'], $tableScheme['views'], $tableScheme['columnOrder'], $tableScheme['sort'], $userId);
		}

		// Resolve node ids for the new tables and views
		$resolvedNodes = [];
		$nodeIds = [];
		foreach ($nodes as $node) {
			if ($node['node_type'] === Application::NODE_TYPE_TABLE) {
				$table = $this->tableMapper->findByUuid($node['node_uuid']);
				$resolvedNodes[] = [
					'id' => $table->getId(),
					'type' => $node['node_type'],
					'permissions' => $node['permissions'],
				];
				$nodeIds[$node['node_type'] . ':' . $node['node_uuid']] = $table->getId();
			} elseif ($node['node_type'] === Application::NODE_TYPE_VIEW) {
				$view = $this->viewMapper->findByUuid($node['node_uuid']);
				$resolvedNodes[] = [
					'id' => $view->getId(),
					'type' => $node['node_type'],
					'permissions' => $node['permissions'],
				];
				$nodeIds[$node['node_type'] . ':' . $node['node_uuid']] = $view->getId();
			}
		}

		// the application stays locked by update() until the caller's transaction ends, so
		// the pages are written in order with a delete of the application
		$context = $this->update($contextId, $userId, $name, $iconName, $description, $resolvedNodes);
		if ($pages === null && $menu === null) {
			return ['context' => $context, 'menuSkipped' => []];
		}
		$withNodes = $this->contextMapper->findById($contextId, $userId);
		$schemePageIds = [];
		$importedPageIds = [];
		if ($pages !== null) {
			['pages' => $schemePages, 'skipped' => $skipped] = $this->resolveSchemePages($withNodes, array_values($pages), $nodeIds);
			foreach ($skipped as $skip) {
				$this->logger->warning('Skipping ' . ($skip['widgetIndex'] === null ? '' : 'widget ' . $skip['widgetIndex'] . ' of ') . 'page ' . $skip['pageIndex'] . ' of an imported scheme: ' . $skip['reason']);
			}
			$importedPageIds = $this->importSchemePages($withNodes, $schemePages);
			foreach ($schemePages as $position => $schemePage) {
				if ($schemePage['exportedSlug'] !== null) {
					$schemePageIds[$schemePage['exportedSlug']] = $importedPageIds[$position];
				}
			}
		}
		$menuSkipped = [];
		if ($menu !== null) {
			$nodeRelIds = $this->menuService->nodeRelIdsByUuid($withNodes);
			$pageIds = array_flip(array_map(static fn (array $page): string => (string)$page['slug'], $withNodes->getPages() ?? []));
			$menuSkipped = $this->menuService->import(
				$withNodes,
				$menu,
				static fn (string $kind, string $uuid): ?int => $nodeRelIds[$kind][$uuid] ?? null,
				static fn (string $slug): ?int => MenuService::addedPagePosition($slug) !== null
					? ($importedPageIds[MenuService::addedPagePosition($slug)] ?? null)
					: ($schemePageIds[$slug] ?? $pageIds[$slug] ?? null),
			);
			$this->logSkippedMenuItems($menuSkipped);
		}

		return ['context' => $pages !== null ? $this->contextMapper->findById($contextId, $userId) : $context, 'menuSkipped' => $menuSkipped];
	}
}
