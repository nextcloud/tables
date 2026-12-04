<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\BackgroundJob\RetryTeamTableHandover;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Listener\UserDeletedListener;
use OCA\Tables\Service\TableService;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class UserDeletedListenerTest extends TestCase {
	public function testFailedTeamHandoverDoesNotDeleteTeamTablesOrPreventPersonalCleanup(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');
		$teamTable = new Table();
		$teamTable->setId(1);
		$teamTable->setTeamId('team');
		$personalTable = new Table();
		$personalTable->setId(2);
		$tableService = $this->createMock(TableService::class);
		$tableService->method('handleTeamStewardDeparture')->with('team', 'alice')->willThrowException(new InternalError('handover failed'));
		$tableService->method('findAll')->willReturn([$teamTable, $personalTable]);
		$tableService->expects(self::once())->method('delete')->with(2, 'alice')->willReturn($personalTable);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('error');
		$circleHelper = $this->createMock(CircleHelper::class);
		$circleHelper->method('isCirclesEnabled')->willReturn(true);

		(new UserDeletedListener($tableService, $logger, $circleHelper, $this->createMock(IJobList::class)))->handle(new BeforeUserDeletedEvent($user));
	}

	public function testCirclesDowntimeDefersHandoverUntilAfterUserDeletion(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$teamTable = new Table();
		$teamTable->setId(1);
		$teamTable->setTeamId('team');
		$secondTeamTable = clone $teamTable;
		$secondTeamTable->setId(2);
		$personalTable = new Table();
		$personalTable->setId(3);

		$tableService = $this->createMock(TableService::class);
		$tableService->expects(self::exactly(2))->method('findAll')->with('alice', true, true, false)
			->willReturnOnConsecutiveCalls([$teamTable, $secondTeamTable, $personalTable], [$teamTable, $secondTeamTable]);
		$tableService->expects(self::never())->method('handleTeamStewardDeparture');
		$tableService->expects(self::once())->method('delete')->with(3, 'alice')->willReturn($personalTable);
		$circleHelper = $this->createMock(CircleHelper::class);
		$circleHelper->method('isCirclesEnabled')->willReturn(false);
		$jobList = $this->createMock(IJobList::class);
		$jobQueued = false;
		$jobList->expects(self::once())->method('add')->with(RetryTeamTableHandover::class, ['teamId' => 'team', 'userId' => 'alice'])
			->willReturnCallback(static function () use (&$jobQueued): void {
				$jobQueued = true;
			});
		$listener = new UserDeletedListener($tableService, $this->createMock(LoggerInterface::class), $circleHelper, $jobList);

		$listener->handle(new BeforeUserDeletedEvent($user));
		self::assertFalse($jobQueued);
		$listener->handle(new UserDeletedEvent($user));
		self::assertTrue($jobQueued);
	}
}
