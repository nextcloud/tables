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
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ViewService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ViewServiceFindSharedViewsTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private ViewMapper&MockObject $mapper;
	private ShareService&MockObject $shareService;
	private ContextService&MockObject $contextService;
	private ViewService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->permissionsService->method('preCheckUserId')->willReturn('reader');
		$this->mapper = $this->createMock(ViewMapper::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->contextService = $this->createMock(ContextService::class);

		$this->service = new ViewService(
			$this->permissionsService,
			$this->createMock(LoggerInterface::class),
			'reader',
			$this->mapper,
			$this->shareService,
			$this->createMock(RowService::class),
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->contextService,
			$this->createMock(IL10N::class),
			$this->createMock(FederationService::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(AuditLogServiceInterface::class),
		);
	}

	private function view(int $id): View {
		$view = new View();
		$view->setId($id);
		$view->setTableId(5);
		$view->setTitle('View ' . $id);
		$view->setOwnership('reader');
		return $view;
	}

	public function testUnreadableApplicationViewIsLeftOut(): void {
		$this->shareService->method('findViewsSharedWithMe')->willReturn([3 => $this->view(3)]);
		$context = new Context();
		$context->setId(50);
		$context->setNodes([
			['node_id' => 20, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1],
			['node_id' => 21, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 0],
		]);
		$this->contextService->method('findAll')->willReturn([$context]);
		$this->permissionsService->method('canAccessNodeById')
			->willReturnCallback(static fn (int $type, int $id): bool => $type === Application::NODE_TYPE_VIEW && $id === 20);
		$this->permissionsService->method('canAccessView')
			->willReturnCallback(static fn (View $view): bool => $view->getId() !== 21);
		$this->mapper->method('find')->willReturnCallback(fn (int $id): View => $this->view($id));

		$ids = array_map(static fn (View $view): int => $view->getId(), $this->service->findSharedViewsWithMe('reader'));

		$this->assertSame([3, 20], $ids);
	}
}
