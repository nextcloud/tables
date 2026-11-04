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
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Model\ColumnSettings;
use OCA\Tables\Model\ContextScheme;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\SortRuleSet;
use OCA\Tables\Model\ViewSettings;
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
	public function findAll(?string $userId): array {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}
		return $this->contextMapper->findAll($userId);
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
	public function findById(int $id, ?string $userId): Context {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}

		return $this->contextMapper->findById($id, $userId);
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

			$startPageItem = new MenuItem();
			$startPageItem->setContextId($context->getId());
			$startPageItem->setOrder(0);
			$startPageItem->setPageId((int)array_key_first($context->getPages()));
			$this->menuItemMapper->insert($startPageItem);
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

			// new node relationships do not have an ID. We can recognize them
			// through their nodeType and nodeIds. For this we need to transform
			// the known relationships` keys to a compatible format.
			$oldNodeResolvableIdMapper = [];
			foreach ($currentNodes as $i => $oldNode) {
				$key = sprintf('t%di%d', $oldNode['node_type'], $oldNode['node_id']);
				$oldNodeResolvableIdMapper[$key] = $i;
			}

			foreach ($nodes as $node) {
				$key = sprintf('t%di%d', $node['type'], $node['id']);
				if (isset($oldNodeResolvableIdMapper[$key])) {
					$nodesBeingKept[$key] = $node;
					if ($node['permissions'] !== $currentNodes[$oldNodeResolvableIdMapper[$key]]['permissions']) {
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

			foreach ($nodesBeingAdded as $node) {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);
				if (!$this->permissionsService->canManageNodeById($nodeType, $nodeId, $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', $nodeId, $nodeType));
				}
				$addedNodes[] = ['nodeType' => $nodeType, 'nodeId' => $nodeId];

				/** @var ContextNodeRelation $addedNode */
				/** @var PageContent $updatedContent */
				[$addedNode, $updatedContent] = $this->addNodeToContextAndStartpage(
					$contextId,
					$node['id'],
					$node['type'],
					$node['permissions'],
					$node['order'] ?? 100,
					$userId
				);
				$currentNodes[$addedNode->getId()] = $addedNode->jsonSerialize();
				$currentPages[$updatedContent->getPageId()]['content'][$updatedContent->getId()] = $updatedContent->jsonSerialize();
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
				foreach ($nodes as $index => $node) {
					$key = sprintf('t%di%d', $node['type'], $node['id']);
					if (isset($nodeTypeIdToRelId[$key])) {
						$relId = $nodeTypeIdToRelId[$key];
						if (isset($relIdToContentId[$relId])) {
							$contentId = $relIdToContentId[$relId];
							$newOrder = ($index + 1) * 10;

							// Optimistic check: if order is already correct in memory, we might skip?
							// However, simpler to just add to update list, updateContentOrder should handle exceptions.
							// But to avoid DB writes if nothing changed:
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

				if (!empty($contentsToUpdate)) {
					$this->updateContentOrder($startPageId, $contentsToUpdate);
				}
			}
		}

		$context = $this->contextMapper->update($context);
		if (isset($currentNodes, $currentPages) && $hasUpdatedNodeInformation) {
			$context->setNodes($currentNodes);
			$context->setPages($currentPages);
		}
		$this->auditLogService->log(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
			'contextId' => $contextId,
			'addedNodes' => $addedNodes,
			'removedNodes' => $removedNodes,
			'updatedNodes' => $updatedNodes,
		]);

		return $context;
	}

	/**
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function delete(int $contextId, string $userId): Context {
		$context = $this->contextMapper->findById($contextId, $userId);

		$this->atomic(function () use ($context): void {
			$this->shareService->deleteAllForContext($context);
			$this->menuItemMapper->deleteByContextId($context->getId());
			$this->contextNodeRelMapper->deleteAllByContextId($context->getId());
			$pageIds = $this->pageMapper->getPageIdsForContext($context->getId());
			$this->widgetService->deleteByPageIds($pageIds);
			foreach ($pageIds as $pageId) {
				$this->pageContentMapper->deleteByPageId($pageId);
				$this->pageMapper->deleteByPageId($pageId);
			}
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
			$nodeRelIds = $this->contextNodeRelMapper->getRelIdsForNode($nodeId, $nodeType);
			$this->atomic(function () use ($nodeRelIds): void {
				$this->widgetService->deleteSourcesByNodeRelIds($nodeRelIds);
				$this->menuItemMapper->deleteByNodeRelIds($nodeRelIds);
				$this->pageContentMapper->deleteByNodeRelIds($nodeRelIds);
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
		$context = $this->contextMapper->findById($contextId, $userId);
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
			$this->widgetService->deleteSourcesByNodeRelIds([$nodeRelationId]);
			$this->menuItemMapper->deleteByNodeRelIds([$nodeRelationId]);
			$nodeRelation = $this->removeNodeFromContextById($nodeRelationId);
			$contents = $this->removeNodeRelFromAllPages($nodeRelation);
			return [$nodeRelation, $contents];
		}, $this->dbc);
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
			$context = $this->contextMapper->findById($nodeRel->getContextId());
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

	public function removeNodeRelFromAllPages(ContextNodeRelation $nodeRelation): array {
		$contents = $this->pageContentMapper->findByNodeRelation($nodeRelation->getId());
		/** @var PageContent $content */
		foreach ($contents as $content) {
			try {
				$this->pageContentMapper->delete($content);
			} catch (Exception $e) {
				$this->logger->warning('Failed to delete Contexts page content with ID {pcId}', [
					'pcId' => $content->getId(),
					'exception' => $e,
				]);
			}
		}
		return $contents;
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
		$page->setTechnicalName(Page::START_PAGE_NAME);
		$this->pageMapper->insert($page);

		$addedPage = $page->jsonSerialize();

		$i = 1;
		$nodeRelIds = [];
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
				$nodeRelIds[] = (int)$node['id'];
			}
		}

		foreach (GridWidgetTypes::startPageWidgets($context->getName(), $context->getDescription(), $nodeRelIds) as $widget) {
			$this->widgetService->insert($page->getId(), $widget['type'], null, $widget['position'], $widget['settings'], $widget['nodeRelId']);
		}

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
					'cid' => $context['id'],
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
			$type = is_array($pageArr) ? ($pageArr['page_type'] ?? $pageArr['pageType'] ?? null) : null;
			if ($type !== Page::TYPE_STARTPAGE && $type !== Page::TYPE_GRID) {
				$this->logger->warning('Skipping an imported page: its type is not ' . Page::TYPE_STARTPAGE . ' or ' . Page::TYPE_GRID . '.');
				continue;
			}
			if ($type === Page::TYPE_STARTPAGE && $hasStartPage) {
				$this->logger->warning('Skipping an imported page: an application has one start page.');
				continue;
			}
			$hasStartPage = $hasStartPage || $type === Page::TYPE_STARTPAGE;
			$importable[$key] = $pageArr;
		}
		return $importable;
	}

	/**
	 * Imports an application of a user's data that holds the given table. Its menu keeps
	 * the links, the items for its pages and the items for the table, found by the uuid
	 * it was exported with.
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
		$pageMap = [];
		if (!empty($context['pages'])) {
			$pages = $this->importablePages($context['pages']);
			$technicalNames = $this->importedPageNames($pages);
			foreach ($pages as $pageKey => $pageArr) {
				$page = new Page();
				$page->setContextId($newContext->getId());
				$page->setPageType($pageArr['page_type'] ?? $pageArr['pageType'] ?? '');
				$page->setTitle($this->importedText($pageArr['title'] ?? null, Page::TITLE_MAX_LENGTH, 'page title'));
				$page->setIcon($this->importedIcon($pageArr['icon'] ?? null));
				$page->setDescription($this->importedText($pageArr['description'] ?? null, Page::DESCRIPTION_MAX_LENGTH, 'page description'));
				if ($technicalNames[$pageKey] === null) {
					$page = $this->pageMapper->insertWithDefaultName($page);
				} else {
					$page->setTechnicalName($technicalNames[$pageKey]);
					$page = $this->pageMapper->insert($page);
				}
				$pageMap[$pageArr['id'] ?? null] = $page;

				// insert page conten
				$contentRelIds = [];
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
						$contentRelIds[] = $newNodeRel->getId();
					}
				}

				// A start page exported before pages held widgets starts filled, like a new one
				if ($page->getPageType() === Page::TYPE_STARTPAGE && !array_key_exists('widgets', $pageArr)) {
					foreach (GridWidgetTypes::startPageWidgets($newContext->getName(), $newContext->getDescription(), array_values(array_unique($contentRelIds))) as $widget) {
						$this->widgetService->insert($page->getId(), $widget['type'], null, $widget['position'], $widget['settings'], $widget['nodeRelId']);
					}
				}

				$widgets = is_array($pageArr['widgets'] ?? null) ? array_values($pageArr['widgets']) : [];
				if (count($widgets) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
					$this->logger->warning('Skipping ' . (count($widgets) - GridWidgetTypes::MAX_WIDGETS_PER_PAGE) . ' imported widgets: a page holds at most ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . '.');
				}
				$this->importWidgets($page->getId(), array_slice($widgets, 0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE), $sourceRelMap);
			}
		}

		if (is_array($context['menu'] ?? null)) {
			$tableRelation = reset($sourceRelMap);
			$this->logSkippedMenuItems($this->menuService->import(
				$this->contextMapper->findById($newContext->getId()),
				$context['menu'],
				static fn (string $kind, string $uuid): ?int => $kind === 'table' && $uuid === $tableOldUuid && $tableRelation !== false ? $tableRelation->getId() : null,
			));
		}

		return $newContext;
	}

	/**
	 * @param list<array{index: int, title: ?string, reason: string}> $skipped
	 */
	private function logSkippedMenuItems(array $skipped): void {
		foreach ($skipped as $item) {
			$this->logger->warning('Skipping imported menu item ' . $item['index'] . ': ' . $item['reason']);
		}
	}

	/**
	 * The node relation of an application for an exported table or view, found by uuid.
	 */
	private function nodeRelIdByUuid(Context $context, string $kind, string $uuid): ?int {
		try {
			$node = $kind === 'table' ? $this->tableMapper->findByUuid($uuid) : $this->viewMapper->findByUuid($uuid);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($node === null) {
			return null;
		}
		$nodeType = $kind === 'table' ? Application::NODE_TYPE_TABLE : Application::NODE_TYPE_VIEW;
		foreach ($context->getNodes() ?? [] as $relId => $relation) {
			if ($relation['node_type'] === $nodeType && $relation['node_id'] === $node->getId()) {
				return (int)$relId;
			}
		}
		return null;
	}

	/**
	 * The technical names of the pages of an imported application, by page key. A valid
	 * exported name is kept unless an earlier page of the import uses it or it has the
	 * reserved form `page_<id>`, a start page without one gets `dashboard` while it is
	 * free, and null leaves the default name.
	 *
	 * @param array<array-key, mixed> $pages exported pages
	 * @return array<array-key, ?string>
	 */
	private function importedPageNames(array $pages): array {
		$names = [];
		$taken = [];
		foreach ($pages as $key => $pageArr) {
			$name = is_array($pageArr) ? ($pageArr['technical_name'] ?? $pageArr['technicalName'] ?? null) : null;
			$names[$key] = null;
			if (is_string($name) && TechnicalNameValidator::isValid($name) && !Page::isDefaultName($name) && !isset($taken[$name])) {
				$names[$key] = $name;
				$taken[$name] = true;
			}
		}
		foreach ($pages as $key => $pageArr) {
			$isStartPage = is_array($pageArr) && ($pageArr['page_type'] ?? $pageArr['pageType'] ?? '') === Page::TYPE_STARTPAGE;
			if ($names[$key] === null && $isStartPage && !isset($taken[Page::START_PAGE_NAME])) {
				$names[$key] = Page::START_PAGE_NAME;
				$taken[Page::START_PAGE_NAME] = true;
			}
		}
		return $names;
	}

	/**
	 * The pages of an application with the widgets of each page under `widgets`.
	 *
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
	 * Inserts the exported widgets of a page: those on the page first, then those in a tab,
	 * which go into the imported tabs widget they were in. A widget whose tabs widget or tab
	 * did not come along, or that would nest tabs, is skipped.
	 *
	 * @param list<mixed> $widgets exported widgets
	 * @param array<array-key, ContextNodeRelation> $nodeRelMap imported node relations of the table by their exported id
	 * @throws Exception
	 */
	private function importWidgets(int $pageId, array $widgets, array $nodeRelMap): void {
		$parentOf = static fn (mixed $widgetArr): mixed => is_array($widgetArr) ? ($widgetArr['parentId'] ?? null) : null;
		$tabsWidgets = [];
		foreach ($widgets as $index => $widgetArr) {
			if ($parentOf($widgetArr) !== null) {
				continue;
			}
			$widget = $this->importWidget($pageId, $index, $widgetArr, $nodeRelMap);
			$oldId = self::importedKey($widgetArr['id'] ?? null);
			if ($widget !== null && $oldId !== null && $widget->getType() === GridWidgetTypes::TYPE_TABS) {
				$tabsWidgets[$oldId] = $widget;
			}
		}
		foreach ($widgets as $index => $widgetArr) {
			$oldParentId = $parentOf($widgetArr);
			if ($oldParentId === null) {
				continue;
			}
			$parent = is_int($oldParentId) || is_string($oldParentId) ? ($tabsWidgets[$oldParentId] ?? null) : null;
			$parentTab = $widgetArr['parentTab'] ?? null;
			if ($parent === null || ($widgetArr['type'] ?? null) === GridWidgetTypes::TYPE_TABS
				|| !is_int($parentTab) || $parentTab < 0 || $parentTab >= count(GridWidgetTypes::tabTitles($parent->getSettings() ?? []))) {
				$this->logger->warning('Skipping imported widget ' . $index . ': its tabs widget or tab did not come along.');
				continue;
			}
			$widget = $this->importWidget($pageId, $index, $widgetArr, $nodeRelMap);
			if ($widget !== null) {
				$this->widgetService->setParent($widget, $parent->getId(), $parentTab);
			}
		}
	}

	/**
	 * Inserts an exported widget on a page. Its source is remapped to the imported node
	 * relation of the table being imported, and dropped when it showed another node. A
	 * widget that would not be saved through the API, for its type, settings, title,
	 * description, place on the grid or the shape of its source, is skipped.
	 *
	 * @param array<array-key, ContextNodeRelation> $nodeRelMap imported node relations of the table by their exported id
	 * @throws Exception
	 */
	private function importWidget(int $pageId, int $index, mixed $widgetArr, array $nodeRelMap): ?Widget {
		if (!is_array($widgetArr) || !is_string($widgetArr['type'] ?? null)) {
			return null;
		}
		try {
			$hasSource = $this->gridWidgetTypes->get($widgetArr['type'])['hasSource'];
			$settings = $this->gridWidgetTypes->sanitizeSettings($widgetArr['type'], $widgetArr['settings'] ?? null);
			$title = $this->gridWidgetTypes->validateTitle($index, $widgetArr['title'] ?? null);
			$description = $this->gridWidgetTypes->validateDescription($index, $widgetArr['description'] ?? null);
			$position = $this->gridWidgetTypes->validatePosition($index, $widgetArr);
			$source = $widgetArr['source'] ?? null;
			$oldNodeRelId = is_array($source) ? ($source['nodeRelId'] ?? null) : null;
			if (($source !== null && !is_array($source)) || ($oldNodeRelId !== null && !is_int($oldNodeRelId))) {
				throw new BadRequestError('The source of widget ' . $index . ' must be an object with a numeric nodeRelId.');
			}
		} catch (BadRequestError $e) {
			$this->logger->warning('Skipping an imported widget: ' . $e->getMessage(), ['exception' => $e]);
			return null;
		}
		$newNodeRel = $hasSource && $oldNodeRelId !== null ? ($nodeRelMap[$oldNodeRelId] ?? null) : null;
		return $this->widgetService->insert(
			$pageId,
			$widgetArr['type'],
			$title,
			$position,
			$settings,
			$newNodeRel?->getId(),
			$this->importedIcon($widgetArr['icon'] ?? null),
			$description,
		);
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
		if ($text === null) {
			return null;
		}
		if (!is_string($text) || mb_strlen(trim($text)) > $maxLength) {
			$this->logger->warning('Dropping an imported ' . $what . ': it is not a text of at most ' . $maxLength . ' characters.');
			return null;
		}
		$text = trim($text);
		return $text === '' ? null : $text;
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
			$this->getPagesWithWidgets($context),
			array_values($tables),
			$this->menuService->export($context),
		);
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

		if (is_array($updateScheme['menu'] ?? null)) {
			$schemeUuids = [];
			foreach ($changes['nodes']['to'] ?? [] as $node) {
				$kind = ($node['node_type'] ?? null) === Application::NODE_TYPE_VIEW ? 'view' : 'table';
				$schemeUuids[$kind][(string)($node['node_uuid'] ?? '')] = true;
			}
			['items' => $items, 'skipped' => $skipped] = $this->menuService->readExported(
				$context,
				$updateScheme['menu'],
				static fn (string $kind, string $uuid): ?int => isset($schemeUuids[$kind][$uuid]) ? 0 : null,
			);
			$changes['menu'] = [
				'from' => $currentScheme->getMenu(),
				'to' => array_column($items, 'entry'),
				'skipped' => $skipped,
			];
		}

		return $changes;
	}

	/**
	 * @param int $contextId
	 * @param string $name
	 * @param string $iconName
	 * @param string $description
	 * @param array $nodes
	 * @param array $tables
	 * @param string $userId
	 *
	 * @return Context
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
	public function importScheme(int $contextId, string $name, string $iconName, string $description, array $nodes, array $tables, string $userId, ?array $menu = null): Context {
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
		foreach ($nodes as $node) {
			if ($node['node_type'] === Application::NODE_TYPE_TABLE) {
				$table = $this->tableMapper->findByUuid($node['node_uuid']);
				$resolvedNodes[] = [
					'id' => $table->getId(),
					'type' => $node['node_type'],
					'permissions' => $node['permissions'],
				];
			} elseif ($node['node_type'] === Application::NODE_TYPE_VIEW) {
				$view = $this->viewMapper->findByUuid($node['node_uuid']);
				$resolvedNodes[] = [
					'id' => $view->getId(),
					'type' => $node['node_type'],
					'permissions' => $node['permissions'],
				];
			}
		}

		$context = $this->update($contextId, $userId, $name, $iconName, $description, $resolvedNodes);
		if ($menu !== null) {
			$withNodes = $this->contextMapper->findById($contextId, $userId);
			$this->logSkippedMenuItems($this->menuService->import(
				$withNodes,
				$menu,
				fn (string $kind, string $uuid): ?int => $this->nodeRelIdByUuid($withNodes, $kind, $uuid),
			));
		}

		return $context;
	}
}
