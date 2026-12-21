<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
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
use OCA\Tables\Model\ContextScheme;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContextServiceSlugTest extends TestCase {
	private ContextService $service;
	private ContextMapper&MockObject $contextMapper;
	private ContextNodeRelationMapper&MockObject $contextNodeRelMapper;
	private IUserManager&MockObject $userManager;
	private ShareService&MockObject $shareService;
	private PageMapper&MockObject $pageMapper;
	private IDBConnection&MockObject $dbc;
	private PermissionsService&MockObject $permissionsService;
	private PageContentMapper&MockObject $pageContentMapper;
	private TableMapper&MockObject $tableMapper;

	protected function setUp(): void {
		parent::setUp();

		$this->contextMapper = $this->createMock(ContextMapper::class);
		$this->contextNodeRelMapper = $this->createMock(ContextNodeRelationMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->dbc = $this->createMock(IDBConnection::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->pageContentMapper = $this->createMock(PageContentMapper::class);
		$this->tableMapper = $this->createMock(TableMapper::class);

		$this->service = new ContextService(
			$this->contextMapper,
			$this->contextNodeRelMapper,
			$this->pageMapper,
			$this->pageContentMapper,
			$this->createMock(LoggerInterface::class),
			$this->permissionsService,
			$this->userManager,
			$this->createMock(AuditLogServiceInterface::class),
			$this->dbc,
			$this->shareService,
			false,
			$this->createMock(INavigationManager::class),
			$this->createMock(IURLGenerator::class),
			$this->tableMapper,
			$this->createMock(ViewMapper::class),
			$this->createMock(WidgetService::class),
			$this->createMock(GridWidgetTypes::class),
			$this->createMock(MenuItemMapper::class),
		);
	}

	public function testDefaultNodeNameDependsOnTheNodeType(): void {
		$this->assertSame('table_5', ContextService::defaultNodeSlug(Application::NODE_TYPE_TABLE, 5));
		$this->assertSame('view_5', ContextService::defaultNodeSlug(Application::NODE_TYPE_VIEW, 5));
	}

	public function testUniqueNameTakesTheLowestFreeSuffix(): void {
		$this->assertSame('table_5', ContextService::uniqueSlug('table_5', []));
		$this->assertSame('table_5_3', ContextService::uniqueSlug('table_5', ['table_5' => true, 'table_5_2' => true]));
	}

	/**
	 * @dataProvider invalidSlugs
	 */
	public function testCreateRefusesAnInvalidName(string $slug): void {
		$this->contextMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, $slug);
	}

	public static function invalidSlugs(): array {
		return [
			'empty' => [''],
			'starts with a digit' => ['1crm'],
			'upper case' => ['Crm'],
			'dash' => ['my-crm'],
			'leading underscore' => ['_crm'],
			'too long' => [str_repeat('a', 201)],
			'reserved application form' => ['application_12'],
		];
	}

	public function testCreateNamesTheReservedFormInItsMessage(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Slug must not have the form application_<number>, which is reserved for automatic slugs.');
		$this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, 'application_12');
	}

	/**
	 * @dataProvider reservedNodeSlugs
	 */
	public function testUpdateRefusesAReservedSlugForAnAddedNodeBeforeWritingAnything(string $slug): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers']));
		$this->expectNothingWritten();

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Slug must not have the form table_<number> or view_<number>, which is reserved for automatic slugs.');
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE],
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'slug' => $slug],
		]);
	}

	/**
	 * @dataProvider reservedNodeSlugs
	 */
	public function testAddNodeRefusesAReservedSlug(string $slug): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn([]);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, $slug);
	}

	public static function reservedNodeSlugs(): array {
		return [
			'table form' => ['table_9'],
			'view form' => ['view_9'],
		];
	}

	/**
	 * @dataProvider unreservedSlugsResemblingTheDefaults
	 */
	public function testAddNodeAcceptsASlugThatOnlyResemblesTheDefaults(string $slug): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn([]);
		$this->contextNodeRelMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$relation = $this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, $slug);

		$this->assertSame($slug, $relation->getSlug());
	}

	public static function unreservedSlugsResemblingTheDefaults(): array {
		return [
			'suffixed default' => ['table_9_2'],
			'prefix only' => ['table'],
			'prefix with a word' => ['table_orders'],
			'application form' => ['application_9'],
			'page form' => ['page_9'],
		];
	}

	public function testImportedContextFallsBackToTheDefaultForReservedSlugs(): void {
		$this->givePagesIds();
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[] = $relation->getSlug();
				return $relation;
			});

		$context = $this->service->importContext($this->table(5), [
			'name' => 'CRM',
			'slug' => 'application_3',
			'nodes' => [
				['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'table_3'],
				['id' => 2, 'node_id' => 4, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'view_4'],
			],
		], 3);

		$this->assertSame('application_7', $context->getSlug());
		$this->assertSame(['table_5', 'table_5_2'], $insertedSlugs);
	}

	public function testSchemeImportFallsBackToTheDefaultForAReservedSlug(): void {
		$this->prepareSchemeImport();
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'table_99'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'table_6'], $insertedSlugs);
	}

	/**
	 * @dataProvider validSlugs
	 */
	public function testCreateAcceptsATechnicalNameAsSlug(string $slug): void {
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->expects($this->once())->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->setId(1);
			return $page;
		});

		$context = $this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, $slug);

		$this->assertSame($slug, $context->getSlug());
	}

	public static function validSlugs(): array {
		return [
			'single word' => ['crm'],
			'with underscores' => ['my_crm_2'],
			'with a double underscore' => ['my__crm'],
			'longest' => [str_repeat('a', 200)],
		];
	}

	public function testCreateRefusesASlugAnotherApplicationUses(): void {
		$this->contextMapper->method('findSlugsWithBase')->with('crm')->willReturn(['crm' => true]);
		$this->contextMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The slug crm is already used by another application.');
		$this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, 'crm');
	}

	public function testCreateAcceptsASlugThatOnlyHasATakenSlugAsBase(): void {
		$this->contextMapper->method('findSlugsWithBase')->with('crm')->willReturn(['crm_2' => true]);
		$this->contextMapper->expects($this->once())->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->givePagesIds();

		$context = $this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, 'crm');

		$this->assertSame('crm', $context->getSlug());
	}

	public function testUpdateKeepsTheApplicationSlug(): void {
		$this->givenApplication($this->context(7, 'crm', 'alice'));
		$this->contextMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$updated = $this->service->update(7, 'alice', 'CRM 2', null, null, null);

		$this->assertSame('crm', $updated->getSlug());
		$this->assertSame('CRM 2', $updated->getName());
	}

	public function testUpdateAcceptsTheCurrentApplicationSlug(): void {
		$this->givenApplication($this->context(7, 'crm', 'alice'));
		$this->contextMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$updated = $this->service->update(7, 'alice', 'CRM 2', null, null, null, 'crm');

		$this->assertSame('crm', $updated->getSlug());
	}

	public function testUpdateRefusesAnotherApplicationSlugBeforeWritingAnything(): void {
		$this->givenApplication($this->context(7, 'crm', 'alice'));
		$this->expectNothingWritten();
		$this->dbc->expects($this->once())->method('rollBack');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The slug of an application cannot be changed.');
		$this->service->update(7, 'alice', 'CRM 2', null, null, null, 'crm3');
	}

	public function testUpdateRefusesToChangeTheSlugOfAKeptNode(): void {
		$this->givenApplication($this->contextWithTable(7, 5, 'customers'));
		$this->expectNothingWritten();
		$this->contextNodeRelMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => 'clients'],
		]);
	}

	public function testUpdateAcceptsTheCurrentSlugOfAKeptNode(): void {
		$this->givenApplication($this->contextWithTable(7, 5, 'customers'));
		$this->contextNodeRelMapper->method('findById')->willReturnCallback(fn (int $id): ContextNodeRelation => $this->relation($id));
		$this->contextNodeRelMapper->expects($this->once())->method('update')
			->with($this->callback(static fn (ContextNodeRelation $relation): bool => $relation->getPermissions() === Application::PERMISSION_MANAGE && $relation->getSlug() === null))
			->willReturnArgument(0);
		$this->contextMapper->method('update')->willReturnArgument(0);

		$updated = $this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_MANAGE, 'order' => 10, 'slug' => 'customers'],
		]);

		$this->assertSame('customers', $updated->getNodes()[1]['slug']);
	}

	public function testTransferKeepsTheSlugWithoutLookingAtTheNewOwner(): void {
		$this->prepareTransfer();
		$this->contextMapper->expects($this->never())->method('findSlugsWithBase');
		$this->contextMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$context = $this->service->transfer(7, 'bob', Application::OWNER_TYPE_USER);

		$this->assertSame(['crm', 'bob'], [$context->getSlug(), $context->getOwnerId()]);
	}

	public function testAddNodeGetsTheDefaultNameWithASuffixWhenTaken(): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->with(7)->willReturn(['table_5' => true]);
		$this->contextNodeRelMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$relation = $this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 5, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ);

		$this->assertSame('table_5_2', $relation->getSlug());
	}

	public function testAddNodeKeepsAFreeGivenName(): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn(['table_5' => true]);
		$this->contextNodeRelMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$relation = $this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, 'customers');

		$this->assertSame('customers', $relation->getSlug());
	}

	public function testAddNodeRefusesAGivenNameThatIsTaken(): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn(['customers' => true]);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, 'customers');
	}

	public function testUpdateRefusesToSwapTheSlugsOfTwoKeptNodes(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers', 6 => 'clients']));
		$this->expectNothingWritten();
		$this->contextNodeRelMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => 'clients'],
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20, 'slug' => 'customers'],
		]);
	}

	public function testUpdateRefusesAKeptNodeTheSlugOfANodeRemovedInTheSameRequest(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers', 6 => 'clients']));
		$this->expectNothingWritten();
		$this->contextNodeRelMapper->expects($this->never())->method('delete');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => 'customers'],
		]);
	}

	public function testUpdateRefusesTwoAddedNodesWithTheSameSlugBeforeWritingAnything(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers']));
		$this->expectNothingWritten();
		$this->contextNodeRelMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => 'orders'],
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20, 'slug' => 'orders'],
		]);
	}

	public function testUpdateRefusesAnAddedNodeTakingTheSlugOfAKeptNodeBeforeWritingAnything(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers']));
		$this->expectNothingWritten();
		$this->contextNodeRelMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10],
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20, 'slug' => 'customers'],
		]);
	}

	public function testUpdateRollsBackEarlierChangesWhenALaterWriteFails(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers', 6 => 'clients']));
		$this->contextNodeRelMapper->method('findById')->willReturnCallback(fn (int $id): ContextNodeRelation => $this->relation($id));
		$this->contextNodeRelMapper->method('update')->willReturnArgument(0);
		$this->contextMapper->method('update')->willThrowException($this->createMock(Exception::class));
		$this->dbc->expects($this->once())->method('beginTransaction');
		$this->dbc->expects($this->once())->method('rollBack');
		$this->dbc->expects($this->never())->method('commit');

		$this->expectException(Exception::class);
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_MANAGE, 'order' => 10],
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20],
		]);
	}

	public function testRemovingANodeFreesItsSlugForAnAddedNode(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers']));
		$this->contextNodeRelMapper->method('findById')->willReturnCallback(fn (int $id): ContextNodeRelation => $this->relation($id));
		$this->contextNodeRelMapper->method('delete')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$existingContent = new PageContent();
		$existingContent->setId(9);
		$existingContent->setPageId(4);
		$this->pageContentMapper->method('findByPageAndNodeRelation')->willReturn($existingContent);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (ContextNodeRelation $relation): bool => $relation->getNodeId() === 6 && $relation->getSlug() === 'customers'))
			->willReturnCallback(static function (ContextNodeRelation $relation): ContextNodeRelation {
				$relation->setId(2);
				return $relation;
			});

		$this->service->update(7, 'alice', null, null, null, [
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => 'customers'],
		]);
	}

	public function testSchemeCarriesTheSlug(): void {
		$scheme = new ContextScheme('CRM', 'icon', '', [], [], [], 'crm');

		$this->assertSame('crm', $scheme->jsonSerialize()['slug']);
	}

	public function testSchemeExportCarriesTheApplicationSlug(): void {
		$context = $this->context(7, 'crm', 'alice');
		$context->setNodes([]);
		$context->setPages([]);
		$this->givenApplication($context);

		$this->assertSame('crm', $this->service->getScheme(7, 'alice')->jsonSerialize()['slug']);
	}

	public function testSchemeImportGivesNewNodesTheirSlugFromTheScheme(): void {
		$this->prepareSchemeImport();
		$this->contextNodeRelMapper->expects($this->never())->method('update');
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ, 'slug' => 'renamed'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'clients'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-8', 'permissions' => Application::PERMISSION_READ, 'slug' => 'customers'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-9', 'permissions' => Application::PERMISSION_READ, 'slug' => 'Not A Slug'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'clients', 8 => 'table_8', 9 => 'table_9'], $insertedSlugs);
	}

	/**
	 * A user migration ties every imported node to the imported table, so an
	 * application can have several relations to one node.
	 */
	public function testSchemeImportCountsTheSlugsOfAllRelationsToANodeAsTaken(): void {
		$this->prepareSchemeImport([], $this->contextWithRelations(7, [[5, 'customers'], [5, 'orders']]));
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'customers'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-8', 'permissions' => Application::PERMISSION_READ, 'slug' => 'orders'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'table_6', 8 => 'table_8'], $insertedSlugs);
	}

	/**
	 * Of several relations to a node the scheme does not list, the update removes
	 * one; the slugs of the others stay taken.
	 */
	public function testSchemeImportLeavesOnlyTheSlugOfTheRemovedRelationOfAnUnlistedNodeToANewNode(): void {
		$this->prepareSchemeImport([], $this->contextWithRelations(7, [[5, 'customers'], [5, 'orders']]));
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'customers'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-8', 'permissions' => Application::PERMISSION_READ, 'slug' => 'orders'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'table_6', 8 => 'orders'], $insertedSlugs);
	}

	/**
	 * A user migration can leave a relation without a place on the start page,
	 * so findById() does not list it.
	 */
	public function testSchemeImportCountsTheSlugOfARelationTheStartPageDoesNotShowAsTaken(): void {
		$this->prepareSchemeImport(['invoices' => true]);
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'invoices'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'table_6'], $insertedSlugs);
	}

	public function testUpdateRefusesAnAddedNodeTheSlugOfARelationTheStartPageDoesNotShowBeforeWritingAnything(): void {
		$this->givenApplication($this->contextWithTables(7, [5 => 'customers']), ['invoices' => true]);
		$this->expectNothingWritten();

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The slug invoices is already used in this application.');
		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10],
			['id' => 6, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20, 'slug' => 'invoices'],
		]);
	}

	/**
	 * @dataProvider slugsOfTwoRelationsToOneNode
	 */
	public function testUpdateKeepsANodeWithTheSlugOfAnyOfItsRelations(string $slug): void {
		$this->givenApplication($this->contextWithRelations(7, [[5, 'customers'], [5, 'orders']]));
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$this->contextNodeRelMapper->expects($this->never())->method('update');
		$this->contextNodeRelMapper->expects($this->never())->method('delete');
		$this->contextMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$updated = $this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => $slug],
		]);

		$this->assertSame(['customers', 'orders'], array_column($updated->getNodes(), 'slug'));
	}

	public static function slugsOfTwoRelationsToOneNode(): array {
		return [
			'the first relation' => ['customers'],
			'the last relation' => ['orders'],
		];
	}

	public function testSchemeImportLeavesTheSlugOfARemovedNodeToANewNode(): void {
		$this->prepareSchemeImport([], $this->contextWithRelations(7, [[5, 'customers']]));
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[$relation->getNodeId()] = $relation->getSlug();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'customers'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([6 => 'customers'], $insertedSlugs);
	}

	public function testImportedContextNeverKeepsTheRandomSlug(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->method('update')->willThrowException($this->createMock(Exception::class));
		$this->dbc->expects($this->once())->method('beginTransaction');
		$this->dbc->expects($this->once())->method('rollBack');

		$this->expectException(Exception::class);
		$this->service->importContext($this->table(5), ['name' => 'CRM', 'nodes' => [['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE]]], 3);
	}

	public function testCreateWithoutASlugGivesTheApplicationItsDefaultSlug(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn(['application_7' => true]);
		$this->givePagesIds();
		$this->contextMapper->expects($this->once())->method('update')
			->with($this->callback(static fn (Context $context): bool => $context->getSlug() === 'application_7_2'))
			->willReturnArgument(0);

		$context = $this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER);

		$this->assertSame('application_7_2', $context->getSlug());
	}

	public function testCreatedContextNeverKeepsTheRandomSlug(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->method('update')->willThrowException($this->createMock(Exception::class));
		$this->dbc->expects($this->once())->method('beginTransaction');
		$this->dbc->expects($this->once())->method('rollBack');
		$this->dbc->expects($this->never())->method('commit');

		$this->expectException(Exception::class);
		$this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER);
	}

	public function testImportedContextKeepsAFreeSlugAndFallsBackForTakenOrInvalidOnes(): void {
		$this->givePagesIds();
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn(['crm' => true]);
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[] = $relation->getSlug();
				return $relation;
			});

		$context = $this->service->importContext($this->table(5), [
			'name' => 'CRM',
			'slug' => 'sales',
			'nodes' => [
				['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'clients'],
				['id' => 2, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'clients'],
				['id' => 3, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'Not A Slug'],
			],
		], 3);

		$this->assertSame('sales', $context->getSlug());
		$this->assertSame(['clients', 'table_5', 'table_5_2'], $insertedSlugs);
	}

	public function testImportedContextTakesTheLowestFreeSuffixWhenAnotherApplicationUsesItsSlug(): void {
		$this->givePagesIds();
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->with('crm')->willReturn(['crm' => true, 'crm_2' => true]);
		$this->contextMapper->expects($this->never())->method('update');

		$context = $this->service->importContext($this->table(5), ['name' => 'CRM', 'slug' => 'crm', 'nodes' => [['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE]]], 3);

		$this->assertSame('crm_3', $context->getSlug());
	}

	/**
	 * @dataProvider slugsWithoutAFreeSuffixedForm
	 */
	public function testImportedContextFallsBackToTheDefaultWhenNoSuffixedFormOfItsSlugIsUsable(string $slug): void {
		$this->givePagesIds();
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturnCallback(static fn (string $base): array => $base === $slug ? [$slug => true] : []);
		$this->contextMapper->method('update')->willReturnArgument(0);

		$context = $this->service->importContext($this->table(5), ['name' => 'CRM', 'slug' => $slug, 'nodes' => [['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE]]], 3);

		$this->assertSame('application_7', $context->getSlug());
	}

	public static function slugsWithoutAFreeSuffixedForm(): array {
		return [
			'suffix gives the reserved form' => ['application'],
			'suffix makes it too long' => [str_repeat('a', 200)],
		];
	}

	public function testAddNodeTurnsAUniqueViolationIntoABadRequest(): void {
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn([]);
		$this->contextNodeRelMapper->method('insert')->willThrowException($this->uniqueConstraintViolation());

		$this->expectException(BadRequestError::class);
		$this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, 'customers');
	}

	public function testAddNodePassesOtherDatabaseErrorsOn(): void {
		$failure = $this->createMock(Exception::class);
		$failure->method('getReason')->willReturn(Exception::REASON_DATABASE_OBJECT_NOT_FOUND);
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn([]);
		$this->contextNodeRelMapper->method('insert')->willThrowException($failure);

		try {
			$this->service->addNodeToContext($this->context(7, 'crm', 'alice'), 6, Application::NODE_TYPE_TABLE, Application::PERMISSION_READ, 'customers');
			$this->fail('The database error was swallowed.');
		} catch (Exception $e) {
			$this->assertSame($failure, $e);
		}
	}

	public function testCreateTurnsALostRaceForTheSlugIntoABadRequest(): void {
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->method('insert')->willThrowException($this->uniqueConstraintViolation());

		$this->expectException(BadRequestError::class);
		$this->service->create('CRM', 'icon', '', [], 'alice', Application::OWNER_TYPE_USER, 'crm');
	}

	public function testTransferReportsOtherDatabaseErrorsAsInternalErrors(): void {
		$this->prepareTransfer();
		$this->contextMapper->method('update')->willThrowException($this->createMock(Exception::class));

		$this->expectException(InternalError::class);
		$this->service->transfer(7, 'bob', Application::OWNER_TYPE_USER);
	}

	private function prepareTransfer(): void {
		$this->givenApplication($this->context(7, 'crm', 'alice'));
		$this->userManager->method('userExists')->willReturn(true);
	}

	public function testSchemeImportAddsANodeListedTwiceOnceWithItsLastEntry(): void {
		$this->prepareSchemeImport();
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$inserted): ContextNodeRelation {
				$inserted[] = [$relation->getSlug(), $relation->getPermissions()];
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ, 'slug' => 'Not A Slug'],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_MANAGE, 'slug' => 'clients'],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([['clients', Application::PERMISSION_MANAGE]], $inserted);
	}

	public function testSchemeImportPlacesANodeListedTwiceAtItsLastEntry(): void {
		$this->prepareSchemeImport();
		$insertedNodeIds = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedNodeIds): ContextNodeRelation {
				$insertedNodeIds[] = $relation->getNodeId();
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->importScheme(7, 'CRM', 'icon', '', [
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-5', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-7', 'permissions' => Application::PERMISSION_READ],
			['node_type' => Application::NODE_TYPE_TABLE, 'node_uuid' => 'uuid-6', 'permissions' => Application::PERMISSION_READ],
		], ['addTables' => [], 'modifyTables' => []], 'alice');

		$this->assertSame([7, 6], $insertedNodeIds);
	}

	public function testUpdateKeepsTheOrderOfAddedNodesAndLeavesARequestedSlugToItsNode(): void {
		$this->prepareSchemeImport(['table_8' => true]);
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$inserted): ContextNodeRelation {
				$inserted[] = [$relation->getNodeId(), $relation->getSlug()];
				$relation->setId(10 + $relation->getNodeId());
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->update(7, 'alice', null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10],
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 20],
			['id' => 9, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 30, 'slug' => 'table_8_2'],
		]);

		$this->assertSame([[8, 'table_8_3'], [9, 'table_8_2']], $inserted);
	}

	public function testCreateLeavesARequestedSlugToTheNodeThatAsksForIt(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturn(['table_8' => true]);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->givePagesIds();
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$inserted): ContextNodeRelation {
				$inserted[] = [$relation->getNodeId(), $relation->getSlug()];
				return $relation;
			});

		$this->service->create('CRM', 'icon', '', [
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE],
			['id' => 9, 'type' => Application::NODE_TYPE_TABLE, 'slug' => 'table_8_2'],
		], 'alice', Application::OWNER_TYPE_USER);

		$this->assertSame([[8, 'table_8_3'], [9, 'table_8_2']], $inserted);
	}

	public function testCreateReadsTheTakenNodeSlugsOnceForAllNodes(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->once())->method('findSlugsByContextId')->willReturn([]);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->givePagesIds();
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$inserted): ContextNodeRelation {
				$inserted[] = $relation->getSlug();
				return $relation;
			});

		$this->service->create('CRM', 'icon', '', [
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE],
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE],
			['id' => 9, 'type' => Application::NODE_TYPE_TABLE, 'slug' => 'orders'],
		], 'alice', Application::OWNER_TYPE_USER);

		$this->assertSame(['table_8', 'table_8_2', 'orders'], $inserted);
	}

	public function testUpdateReadsTheTakenNodeSlugsOnceForAllAddedNodes(): void {
		$this->prepareSchemeImport(['table_8' => true]);
		$this->contextNodeRelMapper->expects($this->once())->method('findSlugsByContextId');
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$inserted): ContextNodeRelation {
				$inserted[] = $relation->getSlug();
				$relation->setId(10 + count($inserted));
				return $relation;
			});
		$this->contextMapper->method('update')->willReturnArgument(0);

		$this->service->update(7, 'alice', null, null, null, [
			['id' => 8, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ],
			['id' => 8, 'type' => Application::NODE_TYPE_VIEW, 'permissions' => Application::PERMISSION_READ],
			['id' => 9, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => 'orders'],
		]);

		$this->assertSame(['table_8_2', 'view_8', 'orders'], $inserted);
	}

	public function testImportedContextLeavesARequestedSlugToTheNodeThatAsksForIt(): void {
		$this->givePagesIds();
		$this->contextMapper->method('insert')->willReturnCallback(static function (Context $context): Context {
			$context->setId(7);
			return $context;
		});
		$this->contextMapper->method('findSlugsWithBase')->willReturn([]);
		$insertedSlugs = [];
		$this->contextNodeRelMapper->method('insert')
			->willReturnCallback(static function (ContextNodeRelation $relation) use (&$insertedSlugs): ContextNodeRelation {
				$insertedSlugs[] = $relation->getSlug();
				return $relation;
			});

		$this->service->importContext($this->table(5), [
			'name' => 'CRM',
			'slug' => 'crm',
			'nodes' => [
				['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE],
				['id' => 2, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE],
				['id' => 3, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'slug' => 'table_5_2'],
			],
		], 3);

		$this->assertSame(['table_5', 'table_5_3', 'table_5_2'], $insertedSlugs);
	}

	/**
	 * The slugs are checked in the transaction of the update, after the application is
	 * locked; a refused update writes nothing and is rolled back.
	 */
	private function expectNothingWritten(): void {
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$this->contextNodeRelMapper->expects($this->never())->method('update');
		$this->contextNodeRelMapper->expects($this->never())->method('delete');
		$this->contextMapper->expects($this->never())->method('update');
		$this->dbc->expects($this->never())->method('commit');
	}

	private function givePagesIds(): void {
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->setId(3);
			return $page;
		});
		$contentId = 20;
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content) use (&$contentId): PageContent {
			$content->setId($contentId++);
			return $content;
		});
	}

	/**
	 * @param array<string, true> $takenNodeSlugs
	 */
	private function prepareSchemeImport(array $takenNodeSlugs = [], ?Context $context = null): void {
		$this->givenApplication($context ?? $this->contextWithTables(7, [5 => 'customers']), $takenNodeSlugs);
		$this->tableMapper->method('findByUuid')->willReturnCallback(static function (string $uuid): Table {
			$table = new Table();
			$table->setId((int)substr($uuid, 5));
			return $table;
		});
		$this->contextNodeRelMapper->method('findById')->willReturnCallback(fn (int $id): ContextNodeRelation => $this->relation($id));
		$this->contextNodeRelMapper->method('delete')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$existingContent = new PageContent();
		$existingContent->setId(9);
		$existingContent->setPageId(4);
		$this->pageContentMapper->method('findByPageAndNodeRelation')->willReturn($existingContent);
	}

	/**
	 * The application as findById() loads it, and the slugs of all its relations
	 * as the relation table holds them, without the relations deleted since.
	 *
	 * @param array<string, true> $hiddenNodeSlugs the slugs of relations the start page does not show
	 */
	private function givenApplication(Context $context, array $hiddenNodeSlugs = []): void {
		$this->contextMapper->method('findById')->willReturn($context);
		$slugsByRelationId = [];
		foreach ($context->getNodes() ?? [] as $relationId => $node) {
			$slugsByRelationId[$relationId] = $node['slug'];
		}
		$this->contextNodeRelMapper->method('delete')->willReturnCallback(static function (ContextNodeRelation $relation) use (&$slugsByRelationId): ContextNodeRelation {
			unset($slugsByRelationId[$relation->getId()]);
			return $relation;
		});
		$this->contextNodeRelMapper->method('findSlugsByContextId')->willReturnCallback(static function () use (&$slugsByRelationId, $hiddenNodeSlugs): array {
			return $hiddenNodeSlugs + array_fill_keys(array_values($slugsByRelationId), true);
		});
	}

	/**
	 * @param array<int, string> $nodeSlugsByTableId
	 */
	private function contextWithTables(int $contextId, array $nodeSlugsByTableId): Context {
		$context = $this->context($contextId, 'crm', 'alice');
		$nodes = [];
		$relationId = 1;
		foreach ($nodeSlugsByTableId as $tableId => $nodeSlug) {
			$nodes[$relationId] = ['id' => $relationId, 'node_id' => $tableId, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => $nodeSlug];
			$relationId++;
		}
		$context->setNodes($nodes);
		$context->setPages([3 => ['id' => 3, 'page_type' => Page::TYPE_STARTPAGE]]);
		return $context;
	}

	/**
	 * @param list<array{int, string}> $relations the table id and slug of each relation
	 */
	private function contextWithRelations(int $contextId, array $relations): Context {
		$context = $this->context($contextId, 'crm', 'alice');
		$nodes = [];
		foreach ($relations as $index => [$tableId, $nodeSlug]) {
			$relationId = $index + 1;
			$nodes[$relationId] = ['id' => $relationId, 'node_id' => $tableId, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => $nodeSlug];
		}
		$context->setNodes($nodes);
		$context->setPages([3 => ['id' => 3, 'page_type' => Page::TYPE_STARTPAGE]]);
		return $context;
	}

	private function table(int $id): Table {
		$table = new Table();
		$table->setId($id);
		$table->setOwnership('alice');
		return $table;
	}

	private function relation(int $id): ContextNodeRelation {
		$relation = new ContextNodeRelation();
		$relation->setId($id);
		$relation->setContextId(7);
		$relation->setPermissions(Application::PERMISSION_READ);
		return $relation;
	}

	private function uniqueConstraintViolation(): Exception {
		$exception = $this->createMock(Exception::class);
		$exception->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		return $exception;
	}

	private function contextWithTable(int $contextId, int $tableId, string $nodeSlug): Context {
		$context = $this->context($contextId, 'crm', 'alice');
		$context->setNodes([
			1 => ['id' => 1, 'node_id' => $tableId, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => $nodeSlug],
		]);
		$context->setPages([]);
		return $context;
	}

	private function context(int $id, string $slug, string $ownerId): Context {
		$context = new Context();
		$context->setId($id);
		$context->setSlug($slug);
		$context->setOwnerId($ownerId);
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$context->resetUpdatedFields();
		return $context;
	}
}
