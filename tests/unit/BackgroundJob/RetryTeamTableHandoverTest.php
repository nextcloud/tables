<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\BackgroundJob;

use OCA\Tables\BackgroundJob\RetryTeamTableHandover;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\TableService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RetryTeamTableHandoverTest extends TestCase {
	private const ARGUMENT = ['teamId' => 'team', 'userId' => 'alice'];
	private CircleHelper&MockObject $circleHelper;
	private TableService&MockObject $tableService;
	private IJobList&MockObject $jobList;
	private IUserManager&MockObject $userManager;
	private RetryTeamTableHandover $job;

	protected function setUp(): void {
		parent::setUp();
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->job = new RetryTeamTableHandover(
			$this->createMock(ITimeFactory::class),
			$this->circleHelper,
			$this->tableService,
			$this->jobList,
			$this->userManager,
		);
	}

	public function testHandoverStaysQueuedUntilCirclesReturns(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturnOnConsecutiveCalls(false, true);
		$this->userManager->method('userExists')->with('alice')->willReturn(false);
		$handoverAttempted = false;
		$this->tableService->expects(self::once())->method('handleTeamStewardDeparture')->with('team', 'alice')
			->willReturnCallback(static function () use (&$handoverAttempted): void {
				$handoverAttempted = true;
			});
		$this->jobList->expects(self::once())->method('remove')->with(RetryTeamTableHandover::class, self::ARGUMENT)
			->willReturnCallback(static function () use (&$handoverAttempted): void {
				self::assertTrue($handoverAttempted);
			});

		$this->job->run(self::ARGUMENT);
		self::assertFalse($handoverAttempted);
		$this->job->run(self::ARGUMENT);
		self::assertTrue($handoverAttempted);
	}

	public function testFailedHandoverStaysQueued(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturn(true);
		$this->userManager->method('userExists')->willReturn(false);
		$this->tableService->method('handleTeamStewardDeparture')->willThrowException(new InternalError('lookup failed'));
		$this->jobList->expects(self::never())->method('remove');

		$this->expectException(InternalError::class);
		$this->job->run(self::ARGUMENT);
	}

	public function testRetryDoesNotTouchTablesIfTheUserIdHasBeenReused(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturn(true);
		$this->userManager->method('userExists')->with('alice')->willReturn(true);
		$this->tableService->expects(self::never())->method('handleTeamStewardDeparture');
		$this->jobList->expects(self::once())->method('remove')->with(RetryTeamTableHandover::class, self::ARGUMENT);

		$this->job->run(self::ARGUMENT);
	}
}
