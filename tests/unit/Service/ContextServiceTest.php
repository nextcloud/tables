<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use InvalidArgumentException;
use OC\DB\Exceptions\DbalException;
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
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\MenuItemInput;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Tests\Unit\Database\DbErrorStub;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContextServiceTest extends TestCase {
	private ContextService $service;
	private MockObject $contextMapper;
	private MockObject $contextNodeRelMapper;
	private MockObject $pageMapper;
	private MockObject $pageContentMapper;
	private MockObject $userManager;
	private MockObject $auditLogService;
	private MockObject $widgetService;
	private MockObject $menuItemMapper;
	private MockObject $permissionsService;
	private MockObject $shareService;
	private MockObject $logger;
	private MockObject $dbConnection;
	private MockObject $tableMapper;
	private MockObject $viewMapper;

	protected function setUp(): void {
		parent::setUp();

		$this->contextMapper = $this->createMock(ContextMapper::class);
		$this->contextNodeRelMapper = $this->createMock(ContextNodeRelationMapper::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageContentMapper = $this->createMock(PageContentMapper::class);
		$this->logger = $logger = $this->createMock(LoggerInterface::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);
		$this->dbConnection = $this->createMock(IDBConnection::class);
		$this->widgetService = $this->createMock(WidgetService::class);
		$this->menuItemMapper = $this->createMock(MenuItemMapper::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$translations = $this->createMock(IL10N::class);
		$translations->method('t')->willReturnCallback(static fn (string $text): string => 'translated ' . $text);
		$this->shareService = $this->createMock(ShareService::class);
		$navigationManager = $this->createMock(INavigationManager::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);

		$this->service = new ContextService(
			$this->contextMapper,
			$this->contextNodeRelMapper,
			$this->pageMapper,
			$this->pageContentMapper,
			$logger,
			$this->permissionsService,
			$this->userManager,
			$this->auditLogService,
			$this->dbConnection,
			$this->shareService,
			false,
			$navigationManager,
			$urlGenerator,
			$this->tableMapper,
			$this->viewMapper,
			$this->widgetService,
			new GridWidgetTypes($l10n),
			$this->menuItemMapper,
			$translations,
		);
	}

	public function testTransferLogsPreviousAndNewOwner(): void {
		$context = new Context();
		$context->setId(7);
		$context->setOwnerId('alice');
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$this->contextMapper->method('findById')->with(7)->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->userManager->method('userExists')->with('bob')->willReturn(true);

		$this->auditLogService->expects($this->once())
			->method('log')
			->with(
				Operation::ContextTransferred,
				'Tables application with ID %s was transferred to user %s',
				['contextId' => 7, 'toUserId' => 'bob', 'fromUserId' => 'alice'],
			);

		$this->service->transfer(7, 'bob', Application::OWNER_TYPE_USER);
	}

	public function testUpdateReordersStartPageContentsFromSubmittedNodes(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([
			101 => [
				'id' => 101,
				'node_type' => 0,
				'node_id' => 11,
				'permissions' => 1,
			],
			102 => [
				'id' => 102,
				'node_type' => 0,
				'node_id' => 12,
				'permissions' => 1,
			],
		]);
		$context->setPages([
			301 => [
				'id' => 301,
				'page_type' => Page::TYPE_STARTPAGE,
				'content' => [
					501 => [
						'id' => 501,
						'node_rel_id' => 101,
						'order' => 10,
					],
					502 => [
						'id' => 502,
						'node_rel_id' => 102,
						'order' => 20,
					],
				],
			],
		]);

		$pageContentsById = [
			501 => $this->buildPageContent(501, 301, 101, 10),
			502 => $this->buildPageContent(502, 301, 102, 20),
		];
		$updatedOrders = [];

		$this->contextMapper
			->expects($this->once())
			->method('findById')
			->with(7, 'user-1')
			->willReturn($context);

		$this->pageContentMapper
			->expects($this->exactly(2))
			->method('findById')
			->willReturnCallback(static fn (int $contentId): PageContent => $pageContentsById[$contentId]);

		$this->pageContentMapper
			->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(function (PageContent $pageContent) use (&$updatedOrders): PageContent {
				$updatedOrders[$pageContent->getId()] = $pageContent->getOrder();
				return $pageContent;
			});

		$this->contextMapper
			->expects($this->once())
			->method('update')
			->with($context)
			->willReturn($context);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [],
			]);

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			[
				'id' => 12,
				'type' => 0,
				'permissions' => 1,
			],
			[
				'id' => 11,
				'type' => 0,
				'permissions' => 1,
			],
		]);

		self::assertCount(2, $updatedOrders);
		self::assertSame(20, $updatedOrders[501]);
		self::assertSame(10, $updatedOrders[502]);
		self::assertSame(20, $updatedContext->getPages()[301]['content'][501]['order']);
		self::assertSame(10, $updatedContext->getPages()[301]['content'][502]['order']);
	}

	public function testUpdateLogsRemovedNodes(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$nodeRelation = new ContextNodeRelation();
		$nodeRelation->id = 101;
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->contextNodeRelMapper->method('delete')->willReturnArgument(0);
		$this->pageContentMapper->method('findByNodeRelation')->willReturn([]);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [['nodeType' => 0, 'nodeId' => 11]],
				'updatedNodes' => [],
			]);

		$this->service->update(7, 'user-1', null, null, null, []);
	}

	public function testUpdateLogsNodePermissionChanges(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$nodeRelation = new ContextNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setNodeType(0);
		$nodeRelation->setNodeId(11);
		$nodeRelation->setPermissions(1);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->contextNodeRelMapper->expects($this->once())->method('update')->with($nodeRelation)->willReturnArgument(0);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [['nodeType' => 0, 'nodeId' => 11, 'previousPermissions' => 1, 'permissions' => 3]],
			]);

		$this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0, 'permissions' => 3],
		]);

		self::assertSame(3, $nodeRelation->getPermissions());
	}

	public function testCreateLogsCriticalAction(): void {
		$this->contextMapper->method('insert')->willReturnCallback(function (Context $context): Context {
			$context->id = 9;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(function (Page $page): Page {
			$page->id = 1;
			return $page;
		});
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextCreated, 'Tables application with ID %s was created for user %s', [
				'contextId' => 9,
				'ownerId' => 'alice',
				'nodes' => [],
			]);

		$this->service->create('Projects', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER);
	}

	public function testDeleteLogsCriticalAction(): void {
		$context = new Context();
		$context->id = 9;
		$context->setOwnerId('alice');
		$this->contextMapper->method('findById')->with(9, 'alice')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->willReturn([]);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextDeleted, 'Tables application with ID %s was deleted', [
				'contextId' => 9,
				'ownerId' => 'alice',
			]);

		$this->service->delete(9, 'alice');
	}

	public function testDeleteRemovesTheWidgetsOfEveryPage(): void {
		$context = new Context();
		$context->id = 7;
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([301, 302]);

		$this->widgetService->expects($this->once())->method('deleteByPageIds')->with([301, 302]);
		$this->pageMapper->expects($this->exactly(2))->method('deleteByPageId');
		$this->contextMapper->expects($this->once())->method('delete')->with($context);

		$this->service->delete(7, 'user-1');
	}

	public function testDeleteRemovesTheApplicationBeforeWhatBelongsToIt(): void {
		$context = new Context();
		$context->id = 7;
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->willReturn([301]);
		$calls = [];
		$this->contextMapper->method('delete')->willReturnCallback(static function (Context $deleted) use (&$calls): Context {
			$calls[] = 'application';
			return $deleted;
		});
		$this->menuItemMapper->method('deleteAllByContextId')->with(7)->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'menu';
		});
		$this->contextNodeRelMapper->method('deleteAllByContextId')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'nodes';
		});
		$this->widgetService->method('deleteByPageIds')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'widgets';
		});
		$this->pageMapper->method('deleteByPageId')->willReturnCallback(static function () use (&$calls): int {
			$calls[] = 'page';
			return 1;
		});

		$this->service->delete(7, 'alice');

		$this->assertSame(['application', 'menu', 'nodes', 'widgets', 'page'], $calls);
	}

	public function testDeletingANodeUnlinksItsWidgets(): void {
		$this->contextNodeRelMapper->method('getRelIdsForNode')->with(11, 0)->willReturn([101, 102]);

		$this->widgetService->expects($this->once())->method('deleteSourcesByNodeRelIds')->with([101, 102]);
		$this->pageContentMapper->expects($this->once())->method('deleteByNodeRelIds')->with([101, 102]);

		$this->service->deleteNodeRel(11, 0);
	}

	public function testAFailedNodeRemovalRollsBackTheDeletedSources(): void {
		$this->contextNodeRelMapper->method('findById')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$this->widgetService->expects($this->once())->method('deleteSourcesByNodeRelIds')->with([101]);
		$this->dbConnection->expects($this->once())->method('rollBack');
		$this->dbConnection->expects($this->never())->method('commit');

		$this->expectException(\OCP\AppFramework\Db\DoesNotExistException::class);
		$this->service->removeNodeFromContextAndPages(101);
	}

	public function testImportContextRemapsSourcesAndSkipsInvalidWidgets(): void {
		$table = new Table();
		$table->id = 77;
		$table->setOwnership('user-1');
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ContextNodeRelation $relation): ContextNodeRelation {
			$relation->id = 501;
			return $relation;
		});
		$insertedPages = [];
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$insertedPages): Page {
			$page->id = 600 + count($insertedPages);
			$insertedPages[] = $page;
			return $page;
		});

		$insertedContents = [];
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content) use (&$insertedContents): PageContent {
			$insertedContents[] = [$content->getPageId(), $content->getNodeRelId(), $content->getOrder()];
			return $content;
		});

		$inserted = [];
		$this->widgetService->method('insert')->willReturnCallback(function (...$args) use (&$inserted) {
			$inserted[] = $args;
			return new \OCA\Tables\Db\Widget();
		});

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'technical_name' => 'overview',
				'title' => '  Overview ',
				'icon' => 'star',
				'description' => 'At a glance',
				'content' => [['node_rel_id' => 101, 'order' => 10], ['node_rel_id' => 999, 'order' => 20]],
				'widgets' => [
					['type' => 'data', 'title' => 'Tasks', 'icon' => 'star', 'description' => 'Open tasks', 'gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => ['unknown' => 10], 'source' => ['nodeRelId' => 101]],
					['type' => 'data', 'title' => null, 'gridX' => 0, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 5, 'settings' => [], 'source' => ['nodeRelId' => 999]],
					['type' => 'text', 'title' => null, 'gridX' => 6, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi'], 'source' => ['nodeRelId' => 101]],
					['type' => 'header', 'title' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 2, 'settings' => ['heading' => ''], 'source' => null],
					['type' => 'chart', 'title' => null, 'gridX' => 0, 'gridY' => 9, 'gridWidth' => 12, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					['type' => 'text', 'title' => null, 'gridX' => 8, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					['type' => 'text', 'title' => '  Notes ', 'gridX' => 6, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
				],
			]],
		], 5);

		self::assertSame(['overview', 'Overview', 'star', 'At a glance'], [$insertedPages[0]->getTechnicalName(), $insertedPages[0]->getTitle(), $insertedPages[0]->getIcon(), $insertedPages[0]->getDescription()]);
		self::assertCount(4, $inserted);
		self::assertSame(['Notes', ['gridX' => 6, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2]], [$inserted[3][2], $inserted[3][3]]);
		self::assertSame([[600, 501, 10]], $insertedContents);
		self::assertSame([600, 'data', 'Tasks', ['gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5], [], 501, 'star', 'Open tasks'], $inserted[0]);
		self::assertNull($inserted[1][5]);
		self::assertSame([600, 'text', null, ['gridX' => 6, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 2], ['text' => 'Hi'], null, null, null], $inserted[2]);
	}

	public function testANewApplicationGetsAStartPageNamedDashboard(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 7;
			return $context;
		});
		$inserted = [];
		$this->pageMapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (Page $page) use (&$inserted): Page {
				$page->id = 70;
				$inserted[] = $page;
				return $page;
			});

		$context = $this->service->create('Projects', 'star', '', [], 'user-1', 0);

		self::assertSame(Page::TYPE_STARTPAGE, $inserted[0]->getPageType());
		self::assertSame('dashboard', $inserted[0]->getTechnicalName());
		self::assertSame('dashboard', $context->getPages()[70]['technicalName']);
	}

	public static function importedPages(): array {
		$start = Page::TYPE_STARTPAGE;
		$grid = Page::TYPE_GRID;
		return [
			'free names are kept, the rest get the default' => [
				[
					['id' => 1, 'page_type' => $start],
					['id' => 2, 'page_type' => $grid, 'technical_name' => 'sales'],
					['id' => 3, 'page_type' => $grid, 'technical_name' => 'sales'],
					['id' => 4, 'page_type' => $grid, 'technical_name' => 'Bad Name'],
					['id' => 5, 'page_type' => $grid],
					['id' => 6, 'page_type' => $grid, 'technical_name' => 'page_2'],
				],
				[80 => [$start, 'dashboard'], 81 => [$grid, 'sales'], 82 => [$grid, 'page_82'], 83 => [$grid, 'page_83'], 84 => [$grid, 'page_84'], 85 => [$grid, 'page_85']],
			],
			'the start page leaves dashboard to the page exported with it' => [
				[['id' => 1, 'page_type' => $start], ['id' => 2, 'page_type' => $grid, 'technical_name' => 'dashboard']],
				[80 => [$start, 'page_80'], 81 => [$grid, 'dashboard']],
			],
			'only one start page and grid pages are imported' => [
				[
					['id' => 1, 'pageType' => $start, 'technicalName' => 'home'],
					['id' => 2, 'page_type' => $start],
					['id' => 3, 'page_type' => 'chart'],
					['id' => 4],
					'not a page',
					['id' => 5, 'page_type' => $grid],
				],
				[80 => [$start, 'home'], 81 => [$grid, 'page_81']],
			],
		];
	}

	/**
	 * @dataProvider importedPages
	 * @param array<int, array{0: string, 1: string}> $expected type and technical name by page id
	 */
	public function testImportedPages(array $pages, array $expected): void {
		$table = new Table();
		$table->id = 40;
		$table->setOwnership('user-1');
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$inserted = [];
		$pageId = 80;
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$inserted, &$pageId): Page {
			$page->id = $pageId++;
			$inserted[$page->getId()] = [$page->getPageType(), $page->getTechnicalName()];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use (&$inserted, &$pageId): Page {
			$page->id = $pageId++;
			$inserted[$page->getId()] = [$page->getPageType(), 'page_' . $page->getId()];
			return $page;
		});

		$this->service->importContext($table, ['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => $pages], 4);

		self::assertSame($expected, $inserted);
	}

	private function contextWithMenu(int $id, array $menuItems): Context {
		$context = new Context();
		$context->id = $id;
		$context->setName('Intake portal');
		$context->setOwnerId('user-1');
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$context->setNodes([]);
		$context->setPages([]);
		$context->setMenuItems($menuItems);
		return $context;
	}

	/**
	 * @param list<MenuItem> $inserted collects the stored items
	 */
	private function expectMenuReplacement(int $contextId, array &$inserted): void {
		$this->menuItemMapper->expects($this->once())->method('deleteAllByContextId')->with($contextId);
		$this->menuItemMapper->method('insert')->willReturnCallback(static function (MenuItem $item) use (&$inserted): MenuItem {
			$item->id = count($inserted) + 1;
			$inserted[] = $item;
			return $item;
		});
		$this->menuItemMapper->method('insertWithDefaultName')->willReturnCallback(static function (MenuItem $item) use (&$inserted): MenuItem {
			$item->id = count($inserted) + 1;
			$item->setTechnicalName('item_' . $item->getId());
			$inserted[] = $item;
			return $item;
		});
		$this->menuItemMapper->method('findByContextId')->willReturnCallback(static function () use (&$inserted): array {
			return $inserted;
		});
	}

	private function expectExistingTargets(array $views, array $tables): void {
		$this->viewMapper->method('findMany')->willReturnCallback(static fn (array $ids): array => array_intersect_key($views, array_flip($ids)));
		$this->tableMapper->method('findMany')->willReturnCallback(static fn (array $ids): array => array_intersect_key($tables, array_flip($ids)));
	}

	private function expectNodeInsertion(array &$relations): void {
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ContextNodeRelation $relation) use (&$relations): ContextNodeRelation {
			$relation->id = 200 + count($relations);
			$relations[] = $relation;
			return $relation;
		});
	}

	public function testUpdateReplacesTheMenuInOrderAndNamesUnnamedItemsByTheirId(): void {
		$context = $this->contextWithMenu(7, []);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->expectExistingTargets([6 => new View()], [4 => new Table()]);
		$relations = [];
		$this->expectNodeInsertion($relations);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$updated = $this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Intake home', 'targetType' => 'view', 'targetId' => 6, 'technicalName' => 'home'],
			['label' => 'Welcome table!', 'targetType' => 'table', 'targetId' => 4],
			['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://docs.nextcloud.com'],
		]));

		$this->assertSame([10, 20, 30], array_map(static fn (MenuItem $item) => $item->getOrder(), $inserted));
		$this->assertSame(['home', 'item_2', 'item_3'], array_map(static fn (MenuItem $item) => $item->getTechnicalName(), $inserted));
		$this->assertSame([6, 4, null], array_map(static fn (MenuItem $item) => $item->getTargetId(), $inserted));
		$this->assertSame([null, null, 'https://docs.nextcloud.com'], array_map(static fn (MenuItem $item) => $item->getUrl(), $inserted));
		$this->assertCount(3, $updated->getMenuItems());
		$this->assertSame('Welcome table!', $updated->getMenuItems()[1]['label']);
	}

	public function testMenuTargetsBecomeNodesSoRecipientsCanOpenThem(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setNodes([101 => ['id' => 101, 'node_id' => 4, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1]]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->expectExistingTargets([6 => new View()], [4 => new Table()]);
		$relations = [];
		$this->expectNodeInsertion($relations);
		$this->pageContentMapper->method('findByPageAndNodeRelation')->willReturn(null);
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content): PageContent {
			$content->id = 501;
			return $content;
		});
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$updated = $this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Home', 'targetType' => 'view', 'targetId' => 6],
			['label' => 'Requests', 'targetType' => 'table', 'targetId' => 4],
		]));

		// the table already is a node, only the view is added, with read permission
		$this->assertCount(1, $relations);
		$this->assertSame([6, Application::NODE_TYPE_VIEW, Application::PERMISSION_READ], [$relations[0]->getNodeId(), $relations[0]->getNodeType(), $relations[0]->getPermissions()]);
		// a node added by a save comes back as its relation, as the update has always returned it
		$this->assertSame(['id' => 200, 'contextId' => 7, 'nodeId' => 6, 'nodeType' => Application::NODE_TYPE_VIEW, 'permissions' => Application::PERMISSION_READ], $updated->getNodes()[200]);
		$this->assertSame(200, $updated->getPages()[301]['content'][501]['nodeRelId']);
	}

	public static function unusableNewTargets(): array {
		return [
			'exists but cannot be managed' => [[4 => new Table()]],
			'does not exist' => [[]],
		];
	}

	/**
	 * Both get the same answer, so a save reveals nothing about which ids exist.
	 *
	 * @dataProvider unusableNewTargets
	 */
	public function testANewMenuTargetThatCannotBeUsedIsRefusedTheSameWay(array $tables): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->expectExistingTargets([], $tables);
		$this->permissionsService->method('canManageNodeById')->willReturn(false);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('Owner cannot manage node 4 (type 0)');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Requests', 'targetType' => 'table', 'targetId' => 4],
		]));
	}

	public function testAStoredMenuTargetThatNoLongerExistsIsKeptWithoutANode(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, [
			['targetType' => 'view', 'targetId' => 99, 'url' => null, 'technicalName' => 'gone'],
		]));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->expectExistingTargets([], []);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Gone', 'targetType' => 'view', 'targetId' => 99],
		]));

		$this->assertSame([99], array_map(static fn (MenuItem $item) => $item->getTargetId(), $inserted));
	}

	public function testAnItemSentWithoutANameKeepsTheStoredNameOfItsTarget(): void {
		$context = $this->contextWithMenu(7, [
			['targetType' => 'view', 'targetId' => 6, 'url' => null, 'technicalName' => 'home'],
			['targetType' => 'url', 'targetId' => null, 'url' => 'https://example.org/a', 'technicalName' => 'docs'],
			['targetType' => 'url', 'targetId' => null, 'url' => 'https://example.org/b', 'technicalName' => 'docs_2'],
		]);
		$context->setNodes([101 => ['id' => 101, 'node_id' => 6, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		// the view is renamed, the two links swap places and a new link is added
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Start', 'targetType' => 'view', 'targetId' => 6],
			['label' => 'Docs', 'url' => 'https://example.org/b'],
			['label' => 'Docs', 'url' => 'https://example.org/a'],
			['label' => 'Docs', 'url' => 'https://example.org/c'],
		]));

		$this->assertSame(['home', 'docs_2', 'docs', 'item_4'], array_map(static fn (MenuItem $item) => $item->getTechnicalName(), $inserted));
	}

	public function testUnnamedItemsAreNamedByTheirIdBesideGivenNames(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org/a'],
			['label' => 'Docs', 'url' => 'https://example.org/b'],
			['label' => 'Other', 'url' => 'https://example.org/c', 'technicalName' => 'docs_2'],
		]));

		$this->assertSame(['item_1', 'item_2', 'docs_2'], array_map(static fn (MenuItem $item) => $item->getTechnicalName(), $inserted));
	}

	public function testTwoMenuItemsWithTheSameTechnicalNameAreRefused(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('share the technical name "home"');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'A', 'url' => 'https://example.org/a', 'technicalName' => 'home'],
			['label' => 'B', 'url' => 'https://example.org/b', 'technicalName' => 'home'],
		]));
	}

	public function testAGivenNameOfTheAutomaticFormIsRefused(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, [
			['targetType' => 'url', 'targetId' => null, 'url' => 'https://example.org/a', 'technicalName' => 'item_3'],
		]));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The technical name item_3 is reserved for automatic names.');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'B', 'url' => 'https://example.org/b', 'technicalName' => 'item_3'],
		]));
	}

	public function testAnItemSentBackWithItsStoredAutomaticNameKeepsIt(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, [
			['targetType' => 'url', 'targetId' => null, 'url' => 'https://example.org/a', 'technicalName' => 'item_3'],
		]));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'A', 'url' => 'https://example.org/a', 'technicalName' => 'item_3'],
		]));

		$this->assertSame(['item_3'], array_map(static fn (MenuItem $item) => $item->getTechnicalName(), $inserted));
	}

	public function testUpdateRunsAgainWhenTheDatabaseAsksForARetry(): void {
		$locked = $this->createMock(DbalException::class);
		$locked->method('isRetryable')->willReturn(true);
		$this->contextMapper->expects($this->exactly(2))->method('findById')
			->willReturnOnConsecutiveCalls($this->throwException($locked), $this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);

		$updated = $this->service->update(7, 'user-1', 'Renamed', null, null, null);

		$this->assertSame('Renamed', $updated->getName());
	}

	public function testUpdateLeavesTheMenuAloneWhenNoneIsGiven(): void {
		$context = $this->contextWithMenu(7, [['id' => 1, 'label' => 'Keep me']]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$updated = $this->service->update(7, 'user-1', 'Renamed', null, null, null);

		$this->assertSame('Renamed', $updated->getName());
		$this->assertSame('Keep me', $updated->getMenuItems()[0]['label']);
	}

	public function testCreateStoresTheMenuItems(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 3;
			return $page;
		});
		$inserted = [];
		$this->expectMenuReplacement(8, $inserted);

		$created = $this->service->create('Intake portal', 'heart', ' desc ', [], 'user-1', 0, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org'],
		], allowNewStartPage: true));

		$this->assertSame('desc', $created->getDescription());
		$this->assertCount(1, $created->getMenuItems());
		$this->assertSame(['item_1'], array_map(static fn (MenuItem $item) => $item->getTechnicalName(), $inserted));
	}

	/**
	 * @param list<MenuItem> $inserted collects the stored items
	 */
	private function expectCreation(int $contextId, int $startPageId, array &$inserted): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context) use ($contextId): Context {
			$context->id = $contextId;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use ($startPageId): Page {
			$page->id = $startPageId;
			return $page;
		});
		$this->expectMenuReplacement($contextId, $inserted);
	}

	/**
	 * @param list<MenuItem> $items
	 * @return list<array{string, string, ?int, string, ?string}>
	 */
	private static function describeMenu(array $items): array {
		return array_map(static fn (MenuItem $item): array => [
			$item->getLabel(), $item->getTargetType(), $item->getTargetId(), $item->getTechnicalName(), $item->getIcon(),
		], $items);
	}

	public function testCreateWithoutAMenuAddsADashboardItemForTheStartPage(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$created = $this->service->create('Intake portal', 'heart', '', [], 'user-1', 0);

		$this->assertSame([['translated Dashboard', 'page', 3, 'dashboard', null]], self::describeMenu($inserted));
		$this->assertSame(3, $created->getMenuItems()[0]['targetId']);
	}

	public function testCreateWithAnEmptyMenuStoresNoItems(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$created = $this->service->create('Intake portal', 'heart', '', [], 'user-1', 0, []);

		$this->assertSame([], $inserted);
		$this->assertSame([], $created->getMenuItems());
	}

	public function testCreateStoresAMenuWithoutAStartPageItemAsSubmitted(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$this->service->create('Intake portal', 'heart', '', [], 'user-1', 0, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org', 'technicalName' => 'dashboard'],
			['label' => 'Guide', 'url' => 'https://example.org/guide'],
		], allowNewStartPage: true));

		$this->assertSame([
			['Docs', 'url', null, 'dashboard', null],
			['Guide', 'url', null, 'item_2', null],
		], self::describeMenu($inserted));
	}

	public function testCreateResolvesAPageItemWithoutAnIdToTheStartPage(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$this->service->create('Intake portal', 'heart', '', [], 'user-1', 0, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org'],
			['label' => 'Overview', 'targetType' => 'page', 'icon' => 'home'],
		], allowNewStartPage: true));

		$this->assertSame([
			['Docs', 'url', null, 'item_1', null],
			['Overview', 'page', 3, 'item_2', 'home'],
		], self::describeMenu($inserted));
	}

	public function testAPageOfTheApplicationIsAcceptedAndAddsNoNode(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$this->pageContentMapper->expects($this->never())->method('insert');
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$updated = $this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Dashboard', 'targetType' => 'page', 'targetId' => 301],
		]));

		$this->assertSame([['Dashboard', 'page', 301, 'item_1', null]], self::describeMenu($inserted));
		$this->assertSame([], $updated->getNodes());
	}

	public function testAPageOfAnotherApplicationIsRefused(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('a page of its own application');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Elsewhere', 'targetType' => 'page', 'targetId' => 302],
		]));
	}

	public function testAStoredPageItemWhosePageIsGoneIsKept(): void {
		$context = $this->contextWithMenu(7, [
			['targetType' => 'page', 'targetId' => 302, 'url' => null, 'technicalName' => 'overview', 'broken' => true],
		]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Overview', 'targetType' => 'page', 'targetId' => 302],
			['label' => 'Docs', 'url' => 'https://example.org'],
		]));

		$this->assertSame([['Overview', 'page', 302, 'overview', null], ['Docs', 'url', null, 'item_2', null]], self::describeMenu($inserted));
	}

	public static function newPageTargetsOutsideTheApplication(): array {
		return [
			'page of another application' => [302],
			'page id that does not exist' => [9999],
		];
	}

	/**
	 * @dataProvider newPageTargetsOutsideTheApplication
	 */
	public function testANewPageTargetOutsideTheApplicationIsRefusedEvenWithABrokenStoredOne(int $pageId): void {
		// the stored item points at a page that is gone; that does not let other pages in
		$context = $this->contextWithMenu(7, [
			['targetType' => 'page', 'targetId' => 303, 'url' => null, 'technicalName' => 'gone', 'broken' => true],
		]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('a page of its own application');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Gone', 'targetType' => 'page', 'targetId' => 303],
			['label' => 'Elsewhere', 'targetType' => 'page', 'targetId' => $pageId],
		]));
	}

	public function testUpdateRefusesAPageItemWithoutAnId(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('a page of its own application');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Dashboard', 'targetType' => 'page'],
		], allowNewStartPage: true));
	}

	public function testUpdateAddsNoDashboardItem(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org'],
		]));

		$this->assertSame([['Docs', 'url', null, 'item_1', null]], self::describeMenu($inserted));
	}

	public function testAGivenMenuNameTakenByAConcurrentSaveIsRefused(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->once())->method('insert')->willThrowException(DbErrorStub::uniqueViolation());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('already used');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org', 'technicalName' => 'docs'],
		]));
	}

	public function testMenuItemsKeepTheirIconAndDescription(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org', 'icon' => 'book', 'description' => 'How it works'],
		]));

		$this->assertSame([['book', 'How it works']], array_map(static fn (MenuItem $item): array => [$item->getIcon(), $item->getDescription()], $inserted));
	}

	public function testUpdateStoresAChildUnderItsParentAndKeepsTheOrder(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->expectExistingTargets([6 => new View()], [4 => new Table()]);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$relations = [];
		$this->expectNodeInsertion($relations);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$updated = $this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray([
			['label' => 'Cases', 'targetType' => 'table', 'targetId' => 4],
			['label' => 'Open cases', 'targetType' => 'view', 'targetId' => 6, 'parentIndex' => 0],
			['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org'],
		]));

		$byLabel = [];
		foreach ($inserted as $item) {
			$byLabel[$item->getLabel()] = $item;
		}
		$this->assertNull($byLabel['Cases']->getParentId());
		$this->assertSame($byLabel['Cases']->getId(), $byLabel['Open cases']->getParentId());
		$this->assertSame([10, 20, 30], [$byLabel['Cases']->getOrder(), $byLabel['Open cases']->getOrder(), $byLabel['Docs']->getOrder()]);
		$this->assertCount(3, $updated->getMenuItems());
	}

	public function testReplaceMenuRefusesAChildUnderAChild(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('top-level');
		$this->service->update(7, 'user-1', null, null, null, null, [
			new MenuItemInput('A', null, null, 'url', null, 'https://a.example', null),
			new MenuItemInput('B', null, null, 'url', null, 'https://b.example', null, 0),
			new MenuItemInput('C', null, null, 'url', null, 'https://c.example', null, 1),
		]);
	}

	/**
	 * @param list<MenuItem> $items
	 * @return array<string, ?string> the label of each item's parent, by label
	 */
	private static function parentLabels(array $items): array {
		$labels = [];
		foreach ($items as $item) {
			$labels[$item->getId()] = $item->getLabel();
		}
		$parents = [];
		foreach ($items as $item) {
			$parents[$item->getLabel()] = $item->getParentId() === null ? null : $labels[$item->getParentId()];
		}
		return $parents;
	}

	public function testCreateKeepsChildrenOfASubmittedMenuUnderTheirParent(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$this->service->create('Intake portal', 'heart', '', [], 'user-1', 0, MenuItemInput::createListFromInputArray([
			['label' => 'Docs', 'url' => 'https://example.org/docs'],
			['label' => 'Guide', 'url' => 'https://example.org/guide', 'parentIndex' => 0],
		], allowNewStartPage: true));

		$this->assertSame(['Docs' => null, 'Guide' => 'Docs'], self::parentLabels($inserted));
	}

	public function testCreateStoresChildrenUnderTheStartPageItem(): void {
		$inserted = [];
		$this->expectCreation(8, 3, $inserted);

		$this->service->create('Intake portal', 'heart', '', [], 'user-1', 0, MenuItemInput::createListFromInputArray([
			['label' => 'Overview', 'targetType' => 'page'],
			['label' => 'Docs', 'url' => 'https://example.org/docs', 'parentIndex' => 0],
		], allowNewStartPage: true));

		$this->assertSame(['Overview' => null, 'Docs' => 'Overview'], self::parentLabels($inserted));
		$this->assertSame([3, null], array_map(static fn (MenuItem $item) => $item->getTargetId(), $inserted));
	}

	public function testTheSchemeCarriesTheMenuByUuidAndTechnicalName(): void {
		$context = $this->contextWithMenu(7, [
			['id' => 1, 'label' => 'Dashboard', 'icon' => 'home', 'description' => null, 'targetType' => 'page', 'targetId' => 301, 'url' => null, 'technicalName' => 'dashboard', 'order' => 10, 'parentId' => null, 'broken' => false],
			['id' => 2, 'label' => 'Docs', 'icon' => null, 'description' => 'How it works', 'targetType' => 'url', 'targetId' => null, 'url' => 'https://example.org', 'technicalName' => 'docs', 'order' => 20, 'parentId' => 1, 'broken' => false],
			['id' => 3, 'label' => 'Gone', 'icon' => null, 'description' => null, 'targetType' => 'view', 'targetId' => 99, 'url' => null, 'technicalName' => 'gone', 'order' => 30, 'parentId' => null, 'broken' => true],
			['id' => 4, 'label' => 'Not exported', 'icon' => null, 'description' => null, 'targetType' => 'table', 'targetId' => 98, 'url' => null, 'technicalName' => 'hidden', 'order' => 40, 'parentId' => null, 'broken' => false],
		]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard', 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);

		$menu = $this->service->getScheme(7, 'user-1')->getMenuItems();

		$this->assertSame([
			['label' => 'Dashboard', 'icon' => 'home', 'description' => null, 'targetType' => 'page', 'technicalName' => 'dashboard', 'url' => null, 'targetUuid' => null, 'targetPage' => 'dashboard', 'parent' => null],
			['label' => 'Docs', 'icon' => null, 'description' => 'How it works', 'targetType' => 'url', 'technicalName' => 'docs', 'url' => 'https://example.org', 'targetUuid' => null, 'targetPage' => null, 'parent' => 'dashboard'],
		], $menu);
	}

	public function testImportingASchemeReplacesTheMenuWithWhatCanBeUsedHere(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard', 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$relations = [];
		$this->expectNodeInsertion($relations);
		$this->expectExistingTargets([], [4 => new Table()]);
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content): PageContent {
			$content->id = 501;
			return $content;
		});
		$table = new Table();
		$table->id = 4;
		$this->tableMapper->method('findByUuid')->willReturnMap([['table-uuid', $table], ['missing-uuid', null]]);
		$this->viewMapper->method('findByUuid')->willReturn(null);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', [
			['label' => 'Dashboard', 'targetType' => 'page', 'targetPage' => 'dashboard', 'technicalName' => 'dashboard'],
			['label' => 'Requests', 'targetType' => 'table', 'targetUuid' => 'table-uuid', 'technicalName' => 'requests', 'parent' => 'dashboard'],
			['label' => 'Missing table', 'targetType' => 'table', 'targetUuid' => 'missing-uuid'],
			['label' => 'Missing view', 'targetType' => 'view', 'targetUuid' => 'view-uuid'],
			['label' => 'Missing page', 'targetType' => 'page', 'targetPage' => 'overview'],
			['label' => 'Bad link', 'targetType' => 'url', 'url' => 'javascript:alert(1)'],
			['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org', 'technicalName' => 'requests', 'parent' => 'missing'],
			['label' => 'Guide', 'targetType' => 'url', 'url' => 'https://example.org/guide', 'technicalName' => 'item_4'],
		]);

		$this->assertSame([
			['Dashboard', 'page', 301, 'dashboard', null],
			['Docs', 'url', null, 'item_2', null],
			['Guide', 'url', null, 'item_3', null],
			['Requests', 'table', 4, 'requests', null],
		], self::describeMenu($inserted));
		$this->assertSame([null, null, null, 1], array_map(static fn (MenuItem $item) => $item->getParentId(), $inserted));
		$this->assertSame([10, 30, 40, 20], array_map(static fn (MenuItem $item) => $item->getOrder(), $inserted));
		$this->assertSame([[4, Application::NODE_TYPE_TABLE]], array_map(static fn (ContextNodeRelation $relation): array => [$relation->getNodeId(), $relation->getNodeType()], $relations));
	}

	public function testImportingSchemePagesKeepsWhatCanBeUsedAndSkipsTheRestWithAReason(): void {
		$context = $this->contextWithMenu(7, []);
		$context->setPages([
			301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard', 'content' => []],
			302 => ['id' => 302, 'page_type' => Page::TYPE_GRID, 'technical_name' => 'overview', 'content' => []],
		]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->pageMapper->method('findById')->willReturnCallback(static function (int $id): Page {
			$page = new Page();
			$page->id = $id;
			$page->resetUpdatedFields();
			return $page;
		});
		$updated = [];
		$this->pageMapper->method('update')->willReturnCallback(static function (Page $page) use (&$updated): Page {
			$updated[] = [$page->getId(), $page->getTitle(), $page->getIcon()];
			return $page;
		});
		$inserted = [];
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$inserted): Page {
			$page->id = 400 + count($inserted);
			$inserted[] = [$page->getTechnicalName(), $page->getTitle(), $page->getPageType()];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use (&$inserted): Page {
			$page->id = 400 + count($inserted);
			$inserted[] = ['page_' . $page->getId(), $page->getTitle(), $page->getPageType()];
			return $page;
		});
		$synced = [];
		$this->widgetService->method('syncPage')->willReturnCallback(static function (int $pageId, array $widgets) use (&$synced): void {
			$synced[$pageId] = array_map(static fn (array $widget): array => [$widget['type'], $widget['title'], $widget['nodeRelId']], $widgets);
		});
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});
		$text = static fn (?string $title): array => ['type' => 'text', 'title' => $title, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi']];

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', null, [
			['page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard', 'title' => 'Home', 'icon' => 'star', 'widgets' => [$text('On the start page')]],
			['page_type' => Page::TYPE_STARTPAGE, 'title' => 'Second start'],
			['page_type' => Page::TYPE_GRID, 'technical_name' => 'overview', 'title' => 'Overview', 'widgets' => [
				$text('Kept'),
				['type' => 'data', 'title' => 'Without source', 'gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => null],
				['type' => 'data', 'title' => 'Old source', 'gridX' => 0, 'gridY' => 7, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['nodeRelId' => 5]],
				['type' => 'chart', 'title' => 'Unknown type', 'gridX' => 0, 'gridY' => 12, 'gridWidth' => 12, 'gridHeight' => 5],
			]],
			['page_type' => Page::TYPE_GRID, 'technical_name' => 'overview', 'title' => 'Same name'],
			'not a page',
			['page_type' => Page::TYPE_GRID, 'technical_name' => 'reports', 'title' => 'Reports', 'widgets' => array_fill(0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE + 1, $text(null))],
		]);

		$this->assertSame([[301, 'Home', 'star'], [302, 'Overview', null]], $updated);
		$this->assertSame([['page_400', 'Same name', Page::TYPE_GRID], ['reports', 'Reports', Page::TYPE_GRID]], $inserted);
		$this->assertSame([['text', 'Kept', null], ['data', 'Without source', null]], $synced[302]);
		$this->assertSame([], $synced[400]);
		$this->assertCount(GridWidgetTypes::MAX_WIDGETS_PER_PAGE, $synced[401]);
		$this->assertArrayNotHasKey(301, $synced);
		$this->assertSame([
			'Skipping widget 0 of page 0 of an imported scheme: only grid pages hold widgets',
			'Skipping page 1 of an imported scheme: an application has one start page',
			'Skipping widget 2 of page 2 of an imported scheme: its source names no table or view by uuid',
			'Skipping widget 3 of page 2 of an imported scheme: Unknown widget type "chart", expected one of: header, text, data',
			'Skipping page 4 of an imported scheme: its type is not startpage or grid',
			'Skipping widget 100 of page 5 of an imported scheme: a page holds at most 100 widgets',
		], $warnings);
	}

	public function testImportingASchemeWithoutAMenuLeavesTheMenuAlone(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithMenu(7, []));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1');
	}

	public function testImportingASchemeRefusesToModifyATableThatIsNotHere(): void {
		$this->tableMapper->method('findByUuid')->willReturn(null);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('does not exist');
		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => [['uuid' => 'missing-uuid', 'title' => 'T', 'columns' => [], 'views' => [], 'columnOrder' => [], 'sort' => []]]], 'user-1');
	}

	public function testAnImportedApplicationKeepsTheMenuItemsItCanUse(): void {
		$table = new Table();
		$table->id = 40;
		$table->setOwnership('user-1');
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 80;
			return $page;
		});
		$inserted = [];
		$this->menuItemMapper->method('insert')->willReturnCallback(static function (MenuItem $item) use (&$inserted): MenuItem {
			$item->id = 900 + count($inserted);
			$inserted[] = $item;
			return $item;
		});
		$this->menuItemMapper->method('insertWithDefaultName')->willReturnCallback(static function (MenuItem $item) use (&$inserted): MenuItem {
			$item->id = 900 + count($inserted);
			$item->setTechnicalName('item_' . $item->getId());
			$inserted[] = $item;
			return $item;
		});

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]],
			'pages' => [3 => ['id' => 3, 'page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard']],
			'menuItems' => [
				['id' => 11, 'label' => 'Dashboard', 'targetType' => 'page', 'targetId' => 3, 'technicalName' => 'dashboard', 'parentId' => null],
				['id' => 12, 'label' => 'Tasks', 'targetType' => 'table', 'targetId' => 4, 'technicalName' => 'tasks', 'parentId' => 11],
				['id' => 13, 'label' => 'Other table', 'targetType' => 'table', 'targetId' => 5, 'technicalName' => 'other', 'parentId' => null],
				['id' => 14, 'label' => 'A view', 'targetType' => 'view', 'targetId' => 6, 'technicalName' => 'a_view', 'parentId' => null],
				['id' => 15, 'label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org', 'icon' => 'book', 'technicalName' => 'tasks', 'parentId' => 13],
				['id' => 16, 'label' => 'Guide', 'targetType' => 'url', 'url' => 'https://example.org/guide', 'technicalName' => 'item_903', 'parentId' => null],
			],
		], 4);

		$this->assertSame([
			['Dashboard', 'page', 80, 'dashboard', null],
			['Docs', 'url', null, 'item_901', 'book'],
			['Guide', 'url', null, 'item_902', null],
			['Tasks', 'table', 40, 'tasks', null],
		], self::describeMenu($inserted));
		$this->assertSame([null, null, null, 900], array_map(static fn (MenuItem $item) => $item->getParentId(), $inserted));
	}

	private function buildPageContent(int $id, int $pageId, int $nodeRelId, int $order): PageContent {
		$pageContent = new PageContent();
		$pageContent->id = $id;
		$pageContent->setPageId($pageId);
		$pageContent->setNodeRelId($nodeRelId);
		$pageContent->setOrder($order);

		return $pageContent;
	}

	/**
	 * Mocks the inserts of an import and returns what they write.
	 *
	 * @return \ArrayObject<string, list<mixed>> pages, relations and widgets as inserted
	 */
	private function recordImport(): \ArrayObject {
		$record = new \ArrayObject(['pages' => [], 'relations' => [], 'widgets' => []]);
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ContextNodeRelation $relation) use ($record): ContextNodeRelation {
			$relation->id = 501 + count($record['relations']);
			$record['relations'] = [...$record['relations'], $relation];
			return $relation;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use ($record): Page {
			$page->id = 600 + count($record['pages']);
			$record['pages'] = [...$record['pages'], $page];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use ($record): Page {
			$page->id = 600 + count($record['pages']);
			$record['pages'] = [...$record['pages'], $page];
			return $page;
		});
		$this->widgetService->method('insert')->willReturnCallback(static function (...$args) use ($record): \OCA\Tables\Db\Widget {
			$record['widgets'] = [...$record['widgets'], $args];
			return new \OCA\Tables\Db\Widget();
		});
		return $record;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function dataWidget(int $gridY, mixed $source): array {
		return ['type' => 'data', 'title' => null, 'gridX' => 0, 'gridY' => $gridY, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => $source];
	}

	public function testAnImportedWidgetSourceKeepsOnlyTheTableBeingImported(): void {
		$exported = [
			'name' => 'Projects',
			'nodes' => [
				['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1],
				['id' => 102, 'node_id' => 6, 'node_type' => 0, 'permissions' => 1],
			],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'technical_name' => 'overview',
				'content' => [],
				'widgets' => [self::dataWidget(0, ['nodeRelId' => 101]), self::dataWidget(5, ['nodeRelId' => 102])],
			]],
		];
		$record = $this->recordImport();
		$table = new Table();
		$table->id = 78;
		$table->setOwnership('user-1');

		// the migrator imports the application once per table it holds; this is table 6
		$this->service->importContext($table, $exported, 6);

		$relationOfTable6 = $record['relations'][1];
		self::assertSame([null, $relationOfTable6->getId()], array_column($record['widgets'], 5));
	}

	public function testABrokenExportFileSkipsTheWidgetInsteadOfFailing(): void {
		$record = $this->recordImport();
		$table = new Table();
		$table->id = 77;
		$table->setOwnership('user-1');

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => [101], 'node_id' => 5, 'node_type' => 0, 'permissions' => 1], ['id' => 102, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'technical_name' => 'overview',
				'title' => ['Overview'],
				'description' => str_repeat('a', 2001),
				'content' => [['node_rel_id' => [102], 'order' => 10]],
				'widgets' => [
					self::dataWidget(0, ['nodeRelId' => [102]]),
					self::dataWidget(5, 'a source'),
					self::dataWidget(10, ['nodeRelId' => '102']),
					['type' => 'text', 'title' => null, 'description' => str_repeat('a', 2001), 'gridX' => 0, 'gridY' => 15, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					self::dataWidget(20, ['nodeRelId' => 102]),
				],
			]],
		], 5);

		self::assertSame([null, null], [$record['pages'][0]->getTitle(), $record['pages'][0]->getDescription()]);
		self::assertCount(1, $record['widgets']);
		self::assertSame([20, 502], [$record['widgets'][0][3]['gridY'], $record['widgets'][0][5]]);
	}

	public function testAnImportedPageKeepsAtMostTheMaximumNumberOfWidgets(): void {
		$record = $this->recordImport();
		$table = new Table();
		$table->id = 77;
		$table->setOwnership('user-1');
		$widgets = [];
		for ($i = 0; $i < GridWidgetTypes::MAX_WIDGETS_PER_PAGE + 5; $i++) {
			$widgets[] = ['type' => 'text', 'title' => null, 'gridX' => 0, 'gridY' => $i * 2, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null];
		}

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [['id' => 301, 'page_type' => Page::TYPE_GRID, 'technical_name' => 'one', 'content' => [], 'widgets' => $widgets]],
		], 5);

		self::assertCount(GridWidgetTypes::MAX_WIDGETS_PER_PAGE, $record['widgets']);
	}

	public function testAMenuItemIsBrokenForAReaderWhoCannotOpenItsTarget(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([101 => ['id' => 101, 'node_id' => 11, 'node_type' => 0, 'permissions' => 1]]);
		$context->setMenuItems([
			['id' => 1, 'targetType' => 'table', 'targetId' => 11, 'broken' => false],
			['id' => 2, 'targetType' => 'table', 'targetId' => 5, 'broken' => false],
			['id' => 3, 'targetType' => 'view', 'targetId' => 6, 'broken' => false],
			['id' => 4, 'targetType' => 'url', 'targetId' => null, 'broken' => false],
			['id' => 5, 'targetType' => 'table', 'targetId' => 9, 'broken' => true],
		]);
		$this->contextMapper->method('findById')->willReturnCallback(static fn (): Context => clone $context);
		$this->contextMapper->method('findAll')->willReturnCallback(static fn (): array => [clone $context]);
		$this->permissionsService->method('canAccessNodeById')->willReturnCallback(
			static fn (int $nodeType, int $nodeId, string $userId): bool => $userId === 'owner' || ($nodeType === 1 && $nodeId === 6),
		);

		self::assertSame([false, false, false, false, true], array_column($this->service->findById(7, 'owner')->getMenuItems(), 'broken'));
		self::assertSame([false, true, false, false, true], array_column($this->service->findById(7, 'sharee')->getMenuItems(), 'broken'));
		self::assertSame([false, true, false, false, true], array_column($this->service->findAll('sharee')[0]->getMenuItems(), 'broken'));
	}

	public function testDeletingAnApplicationRetriesATransientDatabaseError(): void {
		$context = new Context();
		$context->id = 7;
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->willReturn([]);
		$deadlock = \OC\DB\Exceptions\DbalException::wrap(new \Doctrine\DBAL\Exception\DeadlockException(
			\Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('deadlock')),
			null,
		));
		$attempts = 0;
		$this->shareService->method('deleteAllForContext')->willReturnCallback(static function () use (&$attempts, $deadlock): void {
			if (++$attempts === 1) {
				throw $deadlock;
			}
		});
		$this->contextMapper->expects($this->exactly(2))->method('delete');
		$this->dbConnection->expects($this->once())->method('rollBack');

		$this->service->delete(7, 'alice');

		self::assertSame(2, $attempts);
	}

	public function testAMenuOfMoreThanTheMaximumNumberOfItemsIsRefused(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([]);
		$context->setPages([]);
		$context->setMenuItems([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->never())->method('deleteAllByContextId');
		$items = array_fill(0, MenuItem::MAX_ITEMS_PER_APPLICATION + 1, ['label' => 'Docs', 'url' => 'https://example.org']);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('at most 200 items');
		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray($items));
	}

	public function testAMenuOfTheMaximumNumberOfItemsIsSaved(): void {
		$context = new Context();
		$context->id = 7;
		$context->setNodes([]);
		$context->setPages([]);
		$context->setMenuItems([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->menuItemMapper->expects($this->exactly(MenuItem::MAX_ITEMS_PER_APPLICATION))->method('insertWithDefaultName');
		$items = array_fill(0, MenuItem::MAX_ITEMS_PER_APPLICATION, ['label' => 'Docs', 'url' => 'https://example.org']);

		$this->service->update(7, 'user-1', null, null, null, null, MenuItemInput::createListFromInputArray($items));
	}

	/**
	 * Mocks the inserts of an imported application and collects its menu items.
	 *
	 * @param list<MenuItem> $inserted
	 */
	private function recordImportedMenu(array &$inserted): Table {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 80;
			return $page;
		});
		$record = static function (MenuItem $item) use (&$inserted): MenuItem {
			$item->id = 900 + count($inserted);
			$item->setTechnicalName($item->getTechnicalName() ?? 'item_' . $item->getId());
			$inserted[] = $item;
			return $item;
		};
		$this->menuItemMapper->method('insert')->willReturnCallback($record);
		$this->menuItemMapper->method('insertWithDefaultName')->willReturnCallback($record);
		$table = new Table();
		$table->id = 40;
		$table->setOwnership('user-1');
		return $table;
	}

	public function testAnImportedApplicationMenuStaysOneLevelDeep(): void {
		$inserted = [];
		$table = $this->recordImportedMenu($inserted);
		$url = static fn (int $id, ?int $parentId): array => ['id' => $id, 'label' => 'Item ' . $id, 'targetType' => 'url', 'url' => 'https://example.org/' . $id, 'parentId' => $parentId];

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]],
			'menuItems' => [$url(11, null), $url(12, 11), $url(13, 12), $url(14, 13)],
		], 4);

		$byLabel = [];
		foreach ($inserted as $item) {
			$byLabel[$item->getLabel()] = $item;
		}
		$this->assertNull($byLabel['Item 11']->getParentId());
		$this->assertSame($byLabel['Item 11']->getId(), $byLabel['Item 12']->getParentId());
		$this->assertNull($byLabel['Item 13']->getParentId());
		$this->assertNull($byLabel['Item 14']->getParentId());
	}

	public function testABrokenMenuInAnExportFileIsSkippedWithAReason(): void {
		$inserted = [];
		$table = $this->recordImportedMenu($inserted);
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$this->service->importContext($table, [
			'name' => 'Projects',
			'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]],
			'pages' => [['id' => [3], 'page_type' => Page::TYPE_STARTPAGE, 'technical_name' => 'dashboard']],
			'menuItems' => [
				'not an item',
				['id' => [11], 'label' => 'Array id', 'targetType' => 'url', 'url' => 'https://example.org'],
				['id' => 12, 'label' => 'Array parent', 'targetType' => 'url', 'url' => 'https://example.org', 'parentId' => ['x']],
				['id' => 13, 'label' => 'Array target', 'targetType' => 'page', 'targetId' => [3]],
				['id' => 14, 'label' => 'Other table', 'targetType' => 'table', 'targetId' => 5],
				['id' => 15, 'label' => 'Kept', 'targetType' => 'url', 'url' => 'https://example.org'],
			],
		], 4);

		$this->assertSame(['Kept'], array_map(static fn (MenuItem $item): string => $item->getLabel(), $inserted));
		$skips = array_values(array_filter($warnings, static fn (string $message): bool => str_starts_with($message, 'Skipping imported menu item')));
		$this->assertCount(5, $skips);
		$this->assertStringContainsString('not a number', $skips[1]);
		$this->assertStringContainsString('table is not part of this import', $skips[4]);
	}

	public function testAnImportedMenuKeepsAtMostTheMaximumNumberOfItems(): void {
		$inserted = [];
		$table = $this->recordImportedMenu($inserted);
		$items = [];
		for ($i = 1; $i <= MenuItem::MAX_ITEMS_PER_APPLICATION + 3; $i++) {
			$items[] = ['id' => $i, 'label' => 'Item ' . $i, 'targetType' => 'url', 'url' => 'https://example.org/' . $i];
		}

		$this->service->importContext($table, ['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'menuItems' => $items], 4);

		$this->assertCount(MenuItem::MAX_ITEMS_PER_APPLICATION, $inserted);
	}

	public function testASchemeMenuStaysOneLevelDeepAndKeepsAutomaticallyNamedParents(): void {
		$context = $this->contextWithMenu(7, []);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);
		$url = static fn (string $label, string $name, ?string $parent): array => ['label' => $label, 'targetType' => 'url', 'url' => 'https://example.org/' . $label, 'technicalName' => $name, 'parent' => $parent];

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', [
			$url('A', 'item_7', null),
			$url('B', 'item_8', 'item_7'),
			$url('C', 'item_9', 'item_8'),
		]);

		$byLabel = [];
		foreach ($inserted as $item) {
			$byLabel[$item->getLabel()] = $item;
		}
		$this->assertSame($byLabel['A']->getId(), $byLabel['B']->getParentId());
		$this->assertNull($byLabel['C']->getParentId());
		$this->assertNull($byLabel['A']->getParentId());
	}

	public function testASchemeItemWithAnInvalidNameIsKeptUnderANameOfItsOwn(): void {
		$context = $this->contextWithMenu(7, []);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', [
			['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org', 'technicalName' => 'Not Valid!'],
		]);

		$this->assertSame([['Docs', 'url', null, 'item_1', null]], self::describeMenu($inserted));
	}

	public function testASchemeItemWhoseParentWasSkippedMovesUpAndCanBeAParent(): void {
		$context = $this->contextWithMenu(7, []);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);
		$url = static fn (string $label, string $name, ?string $parent): array => ['label' => $label, 'targetType' => 'url', 'url' => 'https://example.org/' . $label, 'technicalName' => $name, 'parent' => $parent];

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', [
			$url('A', 'a', 'missing'),
			$url('B', 'b', 'a'),
		]);

		$byLabel = [];
		foreach ($inserted as $item) {
			$byLabel[$item->getLabel()] = $item;
		}
		$this->assertNull($byLabel['A']->getParentId());
		$this->assertSame($byLabel['A']->getId(), $byLabel['B']->getParentId());
	}

	public function testASchemeMenuKeepsAtMostTheMaximumNumberOfItems(): void {
		$context = $this->contextWithMenu(7, []);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$inserted = [];
		$this->expectMenuReplacement(7, $inserted);
		$items = array_fill(0, MenuItem::MAX_ITEMS_PER_APPLICATION + 2, ['label' => 'Docs', 'targetType' => 'url', 'url' => 'https://example.org']);

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', $items);

		$this->assertCount(MenuItem::MAX_ITEMS_PER_APPLICATION, $inserted);
	}
}
