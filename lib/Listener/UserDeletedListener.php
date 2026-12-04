<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\BackgroundJob\RetryTeamTableHandover;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\TableService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event|BeforeUserDeletedEvent|UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private readonly TableService $tableService,
		private readonly LoggerInterface $logger,
		private readonly CircleHelper $circleHelper,
		private readonly IJobList $jobList,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof BeforeUserDeletedEvent || $event instanceof UserDeletedEvent)) {
			return;
		}

		$userId = $event->getUser()->getUID();
		try {
			$tables = $this->tableService->findAll($userId, true, true, false);
		} catch (InternalError $e) {
			$this->logger->error('Could not list tables for user deletion', [
				'userId' => $userId,
				'exception' => $e,
			]);
			return;
		}

		$teamIds = [];
		foreach ($tables as $table) {
			$teamId = $table->getTeamId();
			if ($teamId !== null) {
				$teamIds[] = $teamId;
			} elseif ($event instanceof BeforeUserDeletedEvent) {
				try {
					$this->tableService->delete($table->getId(), $userId);
				} catch (InternalError|NotFoundError|PermissionError $e) {
					$this->logger->error('Could not clean up a personal table for a deleted user', [
						'tableId' => $table->getId(), 'userId' => $userId, 'exception' => $e,
					]);
				}
			}
		}

		foreach (array_unique($teamIds) as $teamId) {
			if ($event instanceof UserDeletedEvent) {
				$this->jobList->add(RetryTeamTableHandover::class, ['teamId' => $teamId, 'userId' => $userId]);
			} elseif ($this->circleHelper->isCirclesEnabled()) {
				try {
					$this->tableService->handleTeamStewardDeparture($teamId, $userId);
				} catch (InternalError|NotFoundError|PermissionError $e) {
					$this->logger->error('Could not hand over team tables before user deletion', [
						'teamId' => $teamId, 'userId' => $userId, 'exception' => $e,
					]);
				}
			}
		}
	}
}
