<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\Events\RemovingCircleMemberEvent;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Tables\BackgroundJob\HandleTeamMembershipLoss;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Listener\TeamOwnershipListener;
use OCA\Tables\Service\TableService;
use OCP\BackgroundJob\IJobList;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroup;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TeamOwnershipListenerTest extends TestCase {
	private TableService&MockObject $service;
	private TableMapper&MockObject $mapper;
	private IJobList&MockObject $jobList;
	private TeamOwnershipListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(TableService::class);
		$this->mapper = $this->createMock(TableMapper::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->listener = new TeamOwnershipListener($this->service, $this->createMock(LoggerInterface::class), $this->jobList, $this->mapper);
	}

	/**
	 * @dataProvider localMemberProvider
	 */
	public function testRemovingALocalUserFromATeamQueuesARecheckAcrossAllTeams(bool $local): void {
		$this->requireCircles();
		$this->service->expects(self::never())->method('handleTeamMemberRemoval');
		$this->mapper->expects($local ? self::once() : self::never())
			->method('findTeamTableOwners')->with(['alice'])->willReturn(['alice']);
		$this->jobList->expects($local ? self::once() : self::never())
			->method('add')->with(HandleTeamMembershipLoss::class, ['userId' => 'alice']);

		$this->removeCircleMember($this->circleUser('alice', $local));
	}

	public static function localMemberProvider(): array {
		return [
			'local user' => [true],
			'remote user' => [false],
		];
	}

	/**
	 * @dataProvider linkedTeamSourceProvider
	 */
	public function testUnlinkingATeamOrGroupQueuesItsLocalTeamTableOwners(bool $isGroup): void {
		$this->requireCircles();
		$linkedTeam = (new Circle())->setSource($isGroup ? Member::TYPE_GROUP : 0)->setInheritedMembers([
			$this->circleUser('alice'),
			$this->circleUser('bob'),
			$this->circleUser('remote', false),
		], false);
		$member = (new Member())->setUserType(Member::TYPE_CIRCLE)->setBasedOn($linkedTeam);
		$this->mapper->expects(self::once())->method('findTeamTableOwners')->with(['alice', 'bob'])->willReturn(['bob']);
		$this->jobList->expects(self::once())->method('add')->with(HandleTeamMembershipLoss::class, ['userId' => 'bob']);

		$this->removeCircleMember($member);
	}

	public static function linkedTeamSourceProvider(): array {
		return [
			'nested team' => [false],
			'linked group' => [true],
		];
	}

	public function testDestroyedTeamDeletesItsTables(): void {
		$this->requireCircles();
		$event = $this->createMock(CircleDestroyedEvent::class);
		$event->method('getCircle')->willReturn((new Circle())->setSingleId('team'));
		$this->service->expects(self::once())->method('deleteTeamOwnedTables')->with('team');

		$this->listener->handle($event);
	}

	/**
	 * @dataProvider teamTableOwnerProvider
	 */
	public function testLeavingAGroupOnlyQueuesUsersWithTeamTables(bool $hasTeamTables): void {
		$this->mapper->expects(self::once())->method('findTeamTableOwners')->with(['alice'])->willReturn($hasTeamTables ? ['alice'] : []);
		$this->jobList->expects($hasTeamTables ? self::once() : self::never())
			->method('add')->with(HandleTeamMembershipLoss::class, ['userId' => 'alice']);

		$this->listener->handle(new UserRemovedEvent($this->createMock(IGroup::class), $this->user('alice')));
	}

	public static function teamTableOwnerProvider(): array {
		return [
			'team table owner' => [true],
			'no team tables' => [false],
		];
	}

	public function testGroupDeletionSnapshotsMembersButQueuesOnlyAfterDeletion(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('team-group');
		$group->expects(self::once())->method('getUsers')->willReturn([
			'alice' => $this->user('alice'),
			'bob' => $this->user('bob'),
		]);
		$this->mapper->expects(self::once())->method('findTeamTableOwners')->with(['alice', 'bob'])->willReturn(['alice']);
		$deleted = false;
		$this->jobList->expects(self::once())->method('add')
			->with(HandleTeamMembershipLoss::class, ['userId' => 'alice'])
			->willReturnCallback(static function () use (&$deleted): void {
				self::assertTrue($deleted);
			});

		$this->listener->handle(new BeforeGroupDeletedEvent($group));
		$deleted = true;
		$this->listener->handle(new GroupDeletedEvent($group));
	}

	private function requireCircles(): void {
		if (!class_exists(RemovingCircleMemberEvent::class)) {
			self::markTestSkipped('The Circles app is required for this test');
		}
	}

	private function removeCircleMember(Member $member): void {
		$event = $this->createMock(RemovingCircleMemberEvent::class);
		$event->method('getMember')->willReturn($member);
		$this->listener->handle($event);
	}

	private function circleUser(string $userId, bool $local = true): Member {
		$member = $this->getMockBuilder(Member::class)->onlyMethods(['isLocal'])->getMock();
		$member->method('isLocal')->willReturn($local);
		return $member->setUserType(Member::TYPE_USER)->setUserId($userId);
	}

	private function user(string $userId): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		return $user;
	}
}
