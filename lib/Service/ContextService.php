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
use OCA\Tables\Service\ValueObject\ContextNodeInput;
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
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param ?string $slug unique on the instance; application_{id} when null
	 * @throws Exception|PermissionError|InvalidArgumentException|BadRequestError
	 */
	public function create(string $name, string $iconName, string $description, array $nodes, string $ownerId, int $ownerType, ?string $slug = null): Context {
		if ($slug !== null) {
			$this->assertApplicationSlugValid($slug);
			if (isset($this->contextMapper->findSlugsWithBase($slug)[$slug])) {
				throw new BadRequestError('The slug ' . $slug . ' is already used by another application.');
			}
		}

		$context = new Context();
		$context->setName(trim($name));
		$context->setIcon(trim($iconName));
		$context->setDescription(trim($description));
		$context->setOwnerId($ownerId);
		$context->setOwnerType($ownerType);

		$this->atomic(function () use ($context, $nodes, $slug): void {
			$this->insertContext($context, $slug);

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
	 * Slugs are fixed once given: the application and a node it keeps cannot get a
	 * new slug. A node gets another slug only by being removed and added again,
	 * which deletes its menu items, widget sources and page placements and gives
	 * it a new relation id. The slugs in the request are checked against the nodes the
	 * application has after the update, before anything is written, so an added
	 * node can take the slug of a node removed in the same request. All changes
	 * are written in one transaction.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param ?string $slug the current slug of the application; another slug is refused
	 * @throws Exception
	 * @throws DoesNotExistException
	 * @throws PermissionError|MultipleObjectsReturnedException|BadRequestError
	 */
	public function update(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug = null): Context {
		return $this->updateAndLog($contextId, $userId, $name, $iconName, $description, $nodes, $slug, false);
	}

	/**
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>|null $nodes
	 * @param bool $slugsFromScheme whether a new node whose slug cannot be used gets the default slug, instead of the update being refused
	 * @throws Exception|PermissionError|NotFoundError|BadRequestError
	 */
	private function updateAndLog(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug, bool $slugsFromScheme): Context {
		// a refused or failing request changes nothing
		[$context, $changes] = $this->atomic(fn (): array => $this->updateInTransaction($contextId, $userId, $name, $iconName, $description, $nodes, $slug, $slugsFromScheme), $this->dbc);
		$this->auditLogService->log(Operation::ContextUpdated, 'Tables application with ID %s was updated', ['contextId' => $contextId] + $changes);
		return $context;
	}

	/**
	 * @return array{Context, array{addedNodes: list<array{nodeType: int, nodeId: int, permissions: int}>, removedNodes: list<array{nodeType: int, nodeId: int}>, updatedNodes: list<array{nodeType: int, nodeId: int, previousPermissions: int, permissions: int}>}} the saved application and what changed, for the audit log
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>|null $nodes
	 * @throws Exception|PermissionError|NotFoundError|BadRequestError
	 */
	private function updateInTransaction(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug, bool $slugsFromScheme): array {
		$this->contextMapper->lock($contextId);
		$context = $this->contextMapper->findById($contextId, $userId);

		if ($slug !== null && $slug !== $context->getSlug()) {
			throw new BadRequestError('The slug of an application cannot be changed.');
		}

		if ($name !== null) {
			$context->setName(trim($name));
		}
		if ($iconName !== null) {
			$context->setIcon(trim($iconName));
		}
		if ($description !== null) {
			$context->setDescription(trim($description));
		}

		$keptSlugs = [];
		if ($nodes !== null) {
			$keptSlugs = $this->slugsKeptByUpdate($contextId, $context->getNodes() ?? [], $nodes);
			if ($slugsFromScheme) {
				$nodes = $this->withImportableNodeSlugs($nodes, $context->getNodes() ?? [], $keptSlugs);
			}
			$this->assertNodeSlugsAfterUpdate($context->getNodes() ?? [], $nodes, $keptSlugs);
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
			$oldNodeResolvableIdMapper = self::relationIdsByNodeKey($currentNodes);

			foreach ($nodes as $index => $node) {
				$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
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

			// removals go first, so their slugs are free for the nodes that are added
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

			// a default slug must not take a slug that a later node of this request asks for
			$requestedSlugs = self::requestedSlugs($nodesBeingAdded);
			// after the removals the application holds exactly the kept slugs
			$takenSlugs = $keptSlugs;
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
					$userId,
					$node['slug'] ?? null,
					$requestedSlugs,
					$takenSlugs,
				);
				$takenSlugs[$addedNode->getSlug()] = true;
				// The same shape as the nodes and contents the mapper loads
				$currentNodes[$addedNode->getId()] = [
					'id' => $addedNode->getId(),
					'node_id' => $addedNode->getNodeId(),
					'node_type' => $addedNode->getNodeType(),
					'permissions' => $addedNode->getPermissions(),
					'slug' => $addedNode->getSlug(),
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
					$key = ContextNodeInput::nodeKey($nodeData['node_type'], $nodeData['node_id']);
					$nodeTypeIdToRelId[$key] = $relId;
				}

				$relIdToContentId = [];
				foreach ($currentPages[$startPageId]['content'] as $contentId => $content) {
					$relIdToContentId[$content['node_rel_id']] = $contentId;
				}

				$contentsToUpdate = [];
				foreach ($nodes as $node) {
					$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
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
	 * A node the application keeps may repeat the slug of any of its relations,
	 * and a node that is added may only take a slug that no relation staying in
	 * the application has.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param array<string, true> $keptSlugs the slugs of every relation that stays
	 * @throws BadRequestError
	 */
	private function assertNodeSlugsAfterUpdate(array $currentNodes, array $nodes, array $keptSlugs): void {
		$currentSlugs = self::slugsByNodeKey($currentNodes);

		// the API refuses a node listed more than once; for any other caller the last entry counts
		$nodesByKey = [];
		foreach ($nodes as $node) {
			$nodesByKey[ContextNodeInput::nodeKey($node['type'], $node['id'])] = $node;
		}

		$slugsAfterUpdate = $keptSlugs;
		foreach ($nodesByKey as $key => $node) {
			$requestedSlug = $node['slug'] ?? null;
			if (isset($currentSlugs[$key])) {
				if ($requestedSlug !== null && !isset($currentSlugs[$key][$requestedSlug])) {
					throw new BadRequestError('The slug of a node in an application cannot be changed.');
				}
				continue;
			}
			if ($requestedSlug === null) {
				continue;
			}
			$this->assertNodeSlugValid($requestedSlug);
			if (isset($slugsAfterUpdate[$requestedSlug])) {
				throw new BadRequestError('The slug ' . $requestedSlug . ' is already used in this application.');
			}
			$slugsAfterUpdate[$requestedSlug] = true;
		}
	}

	/**
	 * The slugs of the relations that stay in the application after an update with
	 * the given nodes: all of its relations, also those no page shows, except the
	 * relation the update removes for each node it does not list. Read after the
	 * application is locked.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @return array<string, true>
	 * @throws Exception
	 */
	private function slugsKeptByUpdate(int $contextId, array $currentNodes, array $nodes): array {
		$listedKeys = [];
		foreach ($nodes as $node) {
			$listedKeys[ContextNodeInput::nodeKey($node['type'], $node['id'])] = true;
		}
		$removedSlugs = [];
		foreach (array_diff_key(self::relationIdsByNodeKey($currentNodes), $listedKeys) as $relationId) {
			$removedSlug = $currentNodes[$relationId]['slug'] ?? null;
			if ($removedSlug !== null) {
				$removedSlugs[$removedSlug] = true;
			}
		}
		return array_diff_key($this->contextNodeRelMapper->findSlugsByContextId($contextId), $removedSlugs);
	}

	/**
	 * The relation an update resolves for each node: of several relations to one
	 * node, the last one.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @return array<string, int> the relation id by node key
	 */
	private static function relationIdsByNodeKey(array $currentNodes): array {
		$relationIds = [];
		foreach ($currentNodes as $relationId => $currentNode) {
			$relationIds[ContextNodeInput::nodeKey($currentNode['node_type'], $currentNode['node_id'])] = $relationId;
		}
		return $relationIds;
	}

	/**
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @return array<string, array<string, true>> the slugs of all relations to each node, by node key
	 */
	private static function slugsByNodeKey(array $currentNodes): array {
		$slugs = [];
		foreach ($currentNodes as $currentNode) {
			$key = ContextNodeInput::nodeKey($currentNode['node_type'], $currentNode['node_id']);
			$slugs[$key] ??= [];
			$slug = $currentNode['slug'] ?? null;
			if ($slug !== null) {
				$slugs[$key][$slug] = true;
			}
		}
		return $slugs;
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
	public function addNodeToContextById(int $contextId, int $nodeId, int $nodeType, int $permissions, ?string $userId, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): ContextNodeRelation {
		$context = $this->contextMapper->findById($contextId, $userId, false);
		return $this->addNodeToContext($context, $nodeId, $nodeType, $permissions, $slug, $reservedSlugs, $takenSlugs);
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
	public function addNodeToContextAndStartpage(int $contextId, int $nodeId, int $nodeType, int $permissions, int $order, string $userId, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): array {
		$relation = $this->addNodeToContextById($contextId, $nodeId, $nodeType, $permissions, $userId, $slug, $reservedSlugs, $takenSlugs);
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
	 * @param ?string $slug unique within the application; table_{id} or view_{id} when null
	 * @param array<string, true> $reservedSlugs slugs a default slug must avoid, because other nodes of the same request ask for them
	 * @param ?array<string, true> $takenSlugs the slugs the application's relations have; read from the database when null
	 * @throws Exception
	 * @throws BadRequestError
	 */
	public function addNodeToContext(Context $context, int $nodeId, int $nodeType, int $permissions, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): ContextNodeRelation {
		$takenSlugs ??= $this->contextNodeRelMapper->findSlugsByContextId($context->getId());
		if ($slug === null) {
			$slug = self::uniqueSlug(self::defaultNodeSlug($nodeType, $nodeId), $takenSlugs + $reservedSlugs);
		} else {
			$this->assertNodeSlugAvailable($slug, $takenSlugs);
		}

		$contextNodeRel = new ContextNodeRelation();
		$contextNodeRel->setContextId($context->getId());
		$contextNodeRel->setNodeId($nodeId);
		$contextNodeRel->setNodeType($nodeType);
		$contextNodeRel->setPermissions($permissions);
		$contextNodeRel->setSlug($slug);

		try {
			return $this->contextNodeRelMapper->insert($contextNodeRel);
		} catch (Exception $e) {
			throw $this->toSlugConflict($e, 'The slug ' . $slug . ' is already used in this application.');
		}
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

	/**
	 * Inserts the context under the given slug, or under
	 * application_{id} when it is null. The id only exists after the insert, so the
	 * row first gets a random slug that no client can choose; the caller runs it in
	 * a transaction, so the random slug never stays.
	 *
	 * @throws Exception
	 * @throws BadRequestError when another request took the slug
	 */
	protected function insertContext(Context $context, ?string $slug): void {
		if ($slug !== null) {
			$context->setSlug($slug);
			try {
				$this->contextMapper->insert($context);
			} catch (Exception $e) {
				throw $this->toSlugConflict($e, 'The slug ' . $slug . ' is already used by another application.');
			}
			return;
		}

		$context->setSlug('_' . bin2hex(random_bytes(16)));
		$this->contextMapper->insert($context);
		$defaultSlug = Context::DEFAULT_SLUG_PREFIX . $context->getId();
		$context->setSlug(self::uniqueSlug($defaultSlug, $this->contextMapper->findSlugsWithBase($defaultSlug)));
		$this->contextMapper->update($context);
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertSlugValid(string $slug): void {
		if (TechnicalNameValidator::isTooLong($slug)) {
			throw new BadRequestError('Slug must not exceed ' . TechnicalNameValidator::MAX_LENGTH . ' characters.');
		}
		if (!TechnicalNameValidator::hasValidCharacters($slug)) {
			throw new BadRequestError('Slug must start with a lowercase letter and contain only lowercase letters, numbers, and underscores.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertApplicationSlugValid(string $slug): void {
		$this->assertSlugValid($slug);
		if (Context::isDefaultSlug($slug)) {
			throw new BadRequestError('Slug must not have the form application_<number>, which is reserved for automatic slugs.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertNodeSlugValid(string $slug): void {
		$this->assertSlugValid($slug);
		if (ContextNodeRelation::isDefaultSlug($slug)) {
			throw new BadRequestError('Slug must not have the form table_<number> or view_<number>, which is reserved for automatic slugs.');
		}
	}

	/**
	 * @param array<string, true> $takenSlugs
	 * @throws BadRequestError
	 */
	private function assertNodeSlugAvailable(string $slug, array $takenSlugs): void {
		$this->assertNodeSlugValid($slug);
		if (isset($takenSlugs[$slug])) {
			throw new BadRequestError('The slug ' . $slug . ' is already used in this application.');
		}
	}

	/**
	 * A unique constraint violation means another request took the slug
	 * after it was checked.
	 */
	private function toSlugConflict(Exception $e, string $message): BadRequestError|Exception {
		if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return new BadRequestError($message, 0, $e);
		}
		return $e;
	}

	public static function defaultNodeSlug(int $nodeType, int $nodeId): string {
		return ($nodeType === Application::NODE_TYPE_VIEW
			? ContextNodeRelation::DEFAULT_VIEW_SLUG_PREFIX
			: ContextNodeRelation::DEFAULT_TABLE_SLUG_PREFIX) . $nodeId;
	}

	/**
	 * The base slug, or the base with the lowest free suffix _2, _3, ...
	 *
	 * @param array<string, true> $taken
	 */
	public static function uniqueSlug(string $base, array $taken): string {
		$slug = $base;
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = $base . '_' . $suffix;
		}
		return $slug;
	}

	/**
	 * The valid, unreserved slugs the given nodes ask for.
	 *
	 * @param array<array-key, array<string, mixed>> $nodes
	 * @return array<string, true>
	 */
	private static function requestedSlugs(array $nodes): array {
		$slugs = [];
		foreach ($nodes as $node) {
			if (isset($node['slug']) && is_string($node['slug']) && self::isAvailableForNode($node['slug'])) {
				$slugs[$node['slug']] = true;
			}
		}
		return $slugs;
	}

	private static function isAvailableForNode(string $slug): bool {
		return TechnicalNameValidator::isValid($slug) && !ContextNodeRelation::isDefaultSlug($slug);
	}

	/**
	 * The requested application slug when it is valid and unreserved, with the
	 * lowest free suffix when another application has it. Null when it is invalid
	 * or reserved, or when its suffixed form is too long or reserved.
	 *
	 * @throws Exception
	 */
	private function importableApplicationSlug(mixed $requested): ?string {
		if (!is_string($requested) || !TechnicalNameValidator::isValid($requested) || Context::isDefaultSlug($requested)) {
			return null;
		}
		$slug = self::uniqueSlug($requested, $this->contextMapper->findSlugsWithBase($requested));
		if (!TechnicalNameValidator::isValid($slug) || Context::isDefaultSlug($slug)) {
			return null;
		}
		return $slug;
	}

	/**
	 * The requested node slug when it is valid, unreserved and free, else null.
	 *
	 * @param array<string, true> $taken
	 */
	private static function availableNodeSlug(mixed $requested, array $taken): ?string {
		if (!is_string($requested) || !self::isAvailableForNode($requested) || isset($taken[$requested])) {
			return null;
		}
		return $requested;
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
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @throws PermissionError|InvalidArgumentException|BadRequestError
	 */
	protected function insertNodesFromArray(Context $context, array $nodes): void {
		$addedNodes = [];

		$userId = $context->getOwnerType() === Application::OWNER_TYPE_USER ? $context->getOwnerId() : null;
		$requestedSlugs = self::requestedSlugs($nodes);
		$takenSlugs = $this->contextNodeRelMapper->findSlugsByContextId($context->getId());
		foreach ($nodes as $node) {
			try {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);

				if (!$this->permissionsService->canManageNodeById($nodeType, $nodeId, $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', $nodeId, $nodeType));
				}
				$contextNodeRel = $this->addNodeToContext($context, $nodeId, $nodeType, $node['permissions'] ?? Application::PERMISSION_READ, $node['slug'] ?? null, $requestedSlugs, $takenSlugs);
				$takenSlugs[$contextNodeRel->getSlug()] = true;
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
			$type = is_array($pageArr) ? ($pageArr['page_type'] ?? null) : null;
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
	 * @param Table $table
	 * @param array $context
	 * @param int $tableOldId
	 *
	 * @return Context|null
	 *
	 * @throws \Exception
	 */
	public function importContext(Table $table, array $context, int $tableOldId): ?Context {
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

		return $this->atomic(fn (): Context => $this->insertImportedContext($table, $context, $tableOldId), $this->dbc);
	}

	/**
	 * Inserts an exported application with its node relations, pages and page contents,
	 * and a menu that opens its start page.
	 *
	 * @throws Exception
	 */
	private function insertImportedContext(Table $table, array $context, int $tableOldId): Context {
		$newContext = new Context();
		$newContext->setName($context['name'] ?? '');
		$newContext->setIcon($context['iconName'] ?? '');
		$newContext->setDescription($context['description'] ?? '');
		$newContext->setOwnerId($table->getOwnership() ?? '');
		$newContext->setOwnerType($context['ownerType'] ?? 0);
		$this->insertContext($newContext, $this->importableApplicationSlug($context['slug'] ?? null));

		// insert nodes
		$nodeRelMap = [];
		// the relations of the table being imported, the only node a widget source can keep
		$sourceRelMap = [];
		if (!empty($context['nodes'])) {
			$takenNodeSlugs = [];
			$requestedSlugs = self::requestedSlugs($context['nodes']);
			foreach ($context['nodes'] as $nodeArr) {
				$nodeType = (int)($nodeArr['node_type'] ?? $nodeArr['nodeType'] ?? 0);
				$slug = self::availableNodeSlug($nodeArr['slug'] ?? null, $takenNodeSlugs)
					?? self::uniqueSlug(self::defaultNodeSlug($nodeType, $table->getId()), $takenNodeSlugs + $requestedSlugs);
				$takenNodeSlugs[$slug] = true;

				$contextNodeRel = new ContextNodeRelation();
				$contextNodeRel->setContextId($newContext->getId());
				$contextNodeRel->setNodeId($table->getId());
				$contextNodeRel->setNodeType($nodeType);
				$contextNodeRel->setPermissions($nodeArr['permissions'] ?? 0);
				$contextNodeRel->setSlug($slug);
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
			$exportedPageId = self::importedKey($pageArr['id'] ?? null);
			if ($exportedPageId !== null) {
				$pageMap[$exportedPageId] = $page;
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
		$this->menuItemMapper->insert(MenuItem::forStartPage($newContext->getId(), $startPageId));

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
			// an unknown icon, or a source on a type that shows none, is dropped, not the widget
			if (is_array($widgetArr) && isset($widgetArr['icon']) && (!is_string($widgetArr['icon']) || !IconHelper::isValid($widgetArr['icon']))) {
				$widgetArr['icon'] = null;
			}
			if (is_array($widgetArr) && is_string($widgetArr['type'] ?? null) && !($this->gridWidgetTypes->all()[$widgetArr['type']]['hasSource'] ?? true)) {
				$widgetArr['source'] = null;
			}
			if (is_array($widgetArr)) {
				// an export names the tabs widget by its id
				unset($widgetArr['parentIndex']);
			}
			try {
				$input = $this->gridWidgetTypes->readWidget($index, $widgetArr);
			} catch (BadRequestError $e) {
				$this->logger->warning('Skipping an imported widget: ' . $e->getMessage());
				continue;
			}
			$newNodeRel = $input->nodeRelId !== null ? ($nodeRelMap[$input->nodeRelId] ?? null) : null;
			$inputs[] = $input->withNodeRelId($newNodeRel?->getId());
		}

		// a widget whose tabs widget or tab did not come along keeps its content on the page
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
		$this->widgetService->insertAll($pageId, array_map(static fn (WidgetInput $input): WidgetInput => $input->withId(null), $inputs));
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
			$this->getPagesWithWidgets($context),
			array_values($tables),
			$context->getSlug(),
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
	public function importScheme(int $contextId, string $name, string $iconName, string $description, array $nodes, array $tables, string $userId): Context {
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
				$nodeId = $this->tableMapper->findByUuid($node['node_uuid'])->getId();
			} elseif ($node['node_type'] === Application::NODE_TYPE_VIEW) {
				$nodeId = $this->viewMapper->findByUuid($node['node_uuid'])->getId();
			} else {
				continue;
			}
			$resolvedNode = [
				'id' => $nodeId,
				'type' => $node['node_type'],
				'permissions' => $node['permissions'],
			];
			if (is_string($node['slug'] ?? null)) {
				$resolvedNode['slug'] = $node['slug'];
			}
			$resolvedNodes[] = $resolvedNode;
		}

		return $this->updateAndLog($contextId, $userId, $name, $iconName, $description, $resolvedNodes, null, true);
	}

	/**
	 * Nodes the application already has keep their slug. A new node takes the
	 * slug from the scheme when it is valid, unreserved and not taken by a
	 * relation that stays in the application, else it gets the default.
	 * A node the scheme lists more than once is imported once, with its last entry and at its place.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes the relations of the application by id
	 * @param array<string, true> $takenSlugs the slugs of the relations that stay
	 * @return list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>
	 */
	private function withImportableNodeSlugs(array $nodes, array $currentNodes, array $takenSlugs): array {
		$currentKeys = self::relationIdsByNodeKey($currentNodes);

		// the update takes every node only once, so a node listed more than once keeps its last entry, values and position
		$nodesByKey = [];
		foreach ($nodes as $node) {
			$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
			unset($nodesByKey[$key]);
			$nodesByKey[$key] = $node;
		}

		$importableNodes = [];
		foreach ($nodesByKey as $key => $node) {
			$requestedSlug = $node['slug'] ?? null;
			unset($node['slug']);
			$slug = isset($currentKeys[$key]) ? null : self::availableNodeSlug($requestedSlug, $takenSlugs);
			if ($slug !== null) {
				$node['slug'] = $slug;
				$takenSlugs[$slug] = true;
			}
			$importableNodes[] = $node;
		}
		return $importableNodes;
	}
}
