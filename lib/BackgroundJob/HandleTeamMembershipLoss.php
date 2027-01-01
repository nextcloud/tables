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

/**
 * Rechecks all teams the user owns tables for after a direct or inherited membership change.
 * This runs outside the event so Circles can finish updating memberships first.
 * The job stays queued until a run succeeds.
 */
class HandleTeamMembershipLoss extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly CircleHelper $circleHelper,
		private readonly TableService $tableService,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	/**
	 * @param array{userId: string} $argument
	 */
	#[\Override]
	public function run($argument): void {
		if (!$this->circleHelper->isCirclesEnabled()) {
			return;
		}

		$this->tableService->handleTeamMembershipLoss($argument['userId']);
		$this->jobList->remove(self::class, $argument);
	}
}
