<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\TableTemplateService;
use OCA\Tables\Service\ViewService;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TableServiceFindAllTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private TableMapper&MockObject $mapper;
	private ShareService&MockObject $shareService;
	private ContextService&MockObject $contextService;
	private TableService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->permissionsService->method('preCheckUserId')->willReturn('reader');
		$this->mapper = $this->createMock(TableMapper::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->contextService = $this->createMock(ContextService::class);

		$this->service = new TableService(
			$this->permissionsService,
			$this->createMock(LoggerInterface::class),
			'reader',
			$this->mapper,
			$this->createMock(TableTemplateService::class),
			$this->createMock(ColumnService::class),
			$this->createMock(RowService::class),
			$this->createMock(ViewService::class),
			$this->shareService,
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->contextService,
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(Defaults::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(FederationService::class),
			$this->createMock(AuditLogServiceInterface::class),
		);
	}

	private function table(int $id, string $owner): Table {
		$table = new Table();
		$table->setId($id);
		$table->setTitle('Table ' . $id);
		$table->setOwnership($owner);
		return $table;
	}

	private function application(int $id, array $tableIds): Context {
		$context = new Context();
		$context->setId($id);
		$context->setNodes(array_map(static fn (int $tableId): array => [
			'node_id' => $tableId,
			'node_type' => Application::NODE_TYPE_TABLE,
			'permissions' => 1,
		], $tableIds));
		return $context;
	}

	public function testUnreadableApplicationTableIsLeftOutAndOwnTablesStay(): void {
		$this->mapper->method('findAll')->with('reader')->willReturn([$this->table(1, 'reader')]);
		$this->shareService->method('findTablesSharedWithMe')->willReturn([$this->table(2, 'other')]);
		$this->contextService->method('findAll')->willReturn([$this->application(50, [10, 11])]);
		$this->permissionsService->method('canAccessNodeById')
			->willReturnCallback(static fn (int $type, int $id): bool => $type === Application::NODE_TYPE_TABLE && $id === 10);
		$this->permissionsService->method('canReadTable')
			->willReturnCallback(static fn (Table $table): bool => $table->getId() !== 11);
		$this->mapper->method('find')->willReturnCallback(fn (int $id): Table => $this->table($id, 'manager'));

		$ids = array_map(static fn (Table $table): int => $table->getId(), $this->service->findAll('reader', true));

		$this->assertSame([1, 2, 10], $ids);
	}

	public function testUnreadableNodeIsNeverLoaded(): void {
		$this->mapper->method('findAll')->willReturn([$this->table(1, 'reader')]);
		$this->shareService->method('findTablesSharedWithMe')->willReturn([]);
		$this->contextService->method('findAll')->willReturn([$this->application(50, [11])]);
		$this->permissionsService->method('canAccessNodeById')->willReturn(false);
		$this->mapper->expects($this->never())->method('find');

		$tables = $this->service->findAll('reader', true);

		$this->assertCount(1, $tables);
		$this->assertSame(1, $tables[0]->getId());
	}
}
