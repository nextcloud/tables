<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\Events\RemovingCircleMemberEvent;
use OCA\Circles\Model\Member;
use OCA\Tables\BackgroundJob\HandleTeamMembershipLoss;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Service\TableService;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<Event> */
class TeamOwnershipListener implements IEventListener {
	/** @var array<string, string[]> */
	private array $groupUsersBeforeDeletion = [];

	public function __construct(
		private readonly TableService $tableService,
		private readonly LoggerInterface $logger,
		private readonly IJobList $jobList,
		private readonly TableMapper $tableMapper,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof CircleDestroyedEvent) {
			try {
				$this->tableService->deleteTeamOwnedTables($event->getCircle()->getSingleId());
			} catch (\Throwable $e) {
				$this->logger->error('Could not delete tables owned by a destroyed team: ' . $e->getMessage(), [
					'exception' => $e,
				]);
			}
		} elseif ($event instanceof RemovingCircleMemberEvent) {
			$this->queueMembershipChecks($this->getAffectedUserIds($event->getMember()));
		} elseif ($event instanceof UserRemovedEvent) {
			$this->queueMembershipChecks([$event->getUser()->getUID()]);
		} elseif ($event instanceof BeforeGroupDeletedEvent) {
			$group = $event->getGroup();
			$this->groupUsersBeforeDeletion[$group->getGID()] = array_map(static fn (IUser $user) => $user->getUID(), array_values($group->getUsers()));
		} elseif ($event instanceof GroupDeletedEvent) {
			$groupId = $event->getGroup()->getGID();
			$userIds = $this->groupUsersBeforeDeletion[$groupId] ?? [];
			unset($this->groupUsersBeforeDeletion[$groupId]);
			$this->queueMembershipChecks($userIds);
		}
	}

	/** @return string[] */
	private function getAffectedUserIds(Member $removedMember): array {
		if ($removedMember->getUserType() === Member::TYPE_USER) {
			return $removedMember->isLocal() ? [$removedMember->getUserId()] : [];
		}
		if ($removedMember->getUserType() !== Member::TYPE_CIRCLE) {
			return [];
		}

		// Circles represents both linked groups and linked teams as team members.
		$linkedTeam = $removedMember->getBasedOn();
		if ($linkedTeam === null) {
			$this->logger->warning('Could not list users of a removed linked team', ['circleId' => $removedMember->getSingleId()]);
			return [];
		}

		$userIds = [];
		foreach ($linkedTeam->getInheritedMembers() as $member) {
			if ($member->getUserType() === Member::TYPE_USER && $member->isLocal()) {
				$userIds[] = $member->getUserId();
			}
		}
		return $userIds;
	}

	/** @param string[] $userIds */
	private function queueMembershipChecks(array $userIds): void {
		if ($userIds === []) {
			return;
		}

		try {
			$owners = $this->tableMapper->findTeamTableOwners($userIds);
		} catch (Exception $e) {
			$this->logger->error('Could not find team table owners after a membership change', ['exception' => $e]);
			return;
		}

		foreach ($owners as $userId) {
			$this->jobList->add(HandleTeamMembershipLoss::class, ['userId' => $userId]);
		}
	}
}
