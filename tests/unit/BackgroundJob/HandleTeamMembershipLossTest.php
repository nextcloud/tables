<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\BackgroundJob;

use OCA\Tables\BackgroundJob\HandleTeamMembershipLoss;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\TableService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class HandleTeamMembershipLossTest extends TestCase {
	private const ARGUMENT = ['userId' => 'alice'];
	private CircleHelper&MockObject $circleHelper;
	private TableService&MockObject $tableService;
	private IJobList&MockObject $jobList;
	private HandleTeamMembershipLoss $job;

	protected function setUp(): void {
		parent::setUp();
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->job = new HandleTeamMembershipLoss(
			$this->createMock(ITimeFactory::class),
			$this->circleHelper,
			$this->tableService,
			$this->jobList,
		);
	}

	public function testSuccessfulRunChecksTheTeamTablesAndRemovesTheJob(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturn(true);
		$handled = false;
		$this->tableService->expects(self::once())->method('handleTeamMembershipLoss')->with('alice')
			->willReturnCallback(static function () use (&$handled): void {
				$handled = true;
			});
		$this->jobList->expects(self::once())->method('remove')->with(HandleTeamMembershipLoss::class, self::ARGUMENT)
			->willReturnCallback(static function () use (&$handled): void {
				self::assertTrue($handled);
			});

		$this->job->run(self::ARGUMENT);
	}

	public function testJobStaysQueuedWhileCirclesIsUnavailable(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturn(false);
		$this->tableService->expects(self::never())->method('handleTeamMembershipLoss');
		$this->jobList->expects(self::never())->method('remove');

		$this->job->run(self::ARGUMENT);
	}

	public function testFailedRunStaysQueuedForARetry(): void {
		$this->circleHelper->method('isCirclesEnabled')->willReturn(true);
		$this->tableService->method('handleTeamMembershipLoss')->willThrowException(new InternalError('lookup failed'));
		$this->jobList->expects(self::never())->method('remove');

		$this->expectException(InternalError::class);
		$this->job->run(self::ARGUMENT);
	}
}
