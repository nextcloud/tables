<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\BackgroundJob;

use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\TableService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use OCP\IUserManager;

class RetryTeamTableHandover extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly CircleHelper $circleHelper,
		private readonly TableService $tableService,
		private readonly IJobList $jobList,
		private readonly IUserManager $userManager,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	/**
	 * @param array{teamId: string, userId: string} $argument
	 */
	#[\Override]
	public function run($argument): void {
		if (!$this->circleHelper->isCirclesEnabled()) {
			return;
		}
		if ($this->userManager->userExists($argument['userId'])) {
			$this->jobList->remove(self::class, $argument);
			return;
		}

		$this->tableService->handleTeamStewardDeparture($argument['teamId'], $argument['userId']);
		$this->jobList->remove(self::class, $argument);
	}
}
