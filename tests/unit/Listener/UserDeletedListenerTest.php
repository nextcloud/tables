<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Listener\UserDeletedListener;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\TableService;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UserDeletedListenerTest extends TestCase {
	private TableService&MockObject $tableService;
	private ContextService&MockObject $contextService;
	private LoggerInterface&MockObject $logger;
	private UserDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->tableService = $this->createMock(TableService::class);
		$this->contextService = $this->createMock(ContextService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new UserDeletedListener($this->tableService, $this->contextService, $this->logger);
	}

	public function testDeletesTheApplicationsTheUserOwnsAndLeavesSharedOnes(): void {
		$this->contextService->expects($this->once())->method('findAll')->with('alice', false)->willReturn([
			$this->context(7, 'alice'),
			$this->context(8, 'bob'),
			$this->context(9, 'alice'),
		]);
		$deleted = [];
		$this->contextService->expects($this->exactly(2))->method('delete')
			->willReturnCallback(function (int $contextId, string $userId) use (&$deleted): Context {
				$deleted[] = [$contextId, $userId];
				return $this->context($contextId, $userId);
			});

		$this->listener->handle($this->event('alice'));

		$this->assertSame([[7, 'alice'], [9, 'alice']], $deleted);
	}

	public function testAnApplicationThatCannotBeDeletedLeavesTheOthersAndTheTablesToBeDeleted(): void {
		$this->contextService->method('findAll')->willReturn([$this->context(7, 'alice'), $this->context(9, 'alice')]);
		$deleted = [];
		$this->contextService->method('delete')
			->willReturnCallback(function (int $contextId, string $userId) use (&$deleted): Context {
				if ($contextId === 7) {
					throw new NotFoundError('Application 7 does not exist');
				}
				$deleted[] = $contextId;
				return $this->context($contextId, $userId);
			});
		$this->logger->expects($this->once())->method('error');
		$table = new Table();
		$table->setId(3);
		$this->tableService->method('findAll')->willReturn([$table]);
		$this->tableService->expects($this->once())->method('delete')->with(3, 'alice');

		$this->listener->handle($this->event('alice'));

		$this->assertSame([9], $deleted);
	}

	private function context(int $id, string $ownerId): Context {
		$context = new Context();
		$context->setId($id);
		$context->setOwnerId($ownerId);
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		return $context;
	}

	private function event(string $userId): BeforeUserDeletedEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		return new BeforeUserDeletedEvent($user);
	}
}
