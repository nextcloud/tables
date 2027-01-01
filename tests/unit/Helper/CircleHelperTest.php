<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\CircleHelper;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

final class CircleHelperTest extends TestCase {
	private CircleHelper $helper;
	private CirclesManager&MockObject $circlesManager;
	private Circle $circle;

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(CirclesManager::class)) {
			self::markTestSkipped('The Circles app is required for these tests');
		}
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturnCallback(static fn (string $userId): bool => $userId !== 'deleted');
		$this->helper = new CircleHelper($this->createMock(LoggerInterface::class), $appManager, $this->createMock(IL10N::class), $userManager);
		$this->circlesManager = $this->createMock(CirclesManager::class);
		$this->circle = new Circle();
		$this->circlesManager->method('getCircle')->with('team')->willReturn($this->circle);
		(new ReflectionProperty(CircleHelper::class, 'circlesEnabled'))->setValue($this->helper, true);
		(new ReflectionProperty(CircleHelper::class, 'circlesManager'))->setValue($this->helper, $this->circlesManager);
	}

	public function testUsesTheTeamOwnerWithoutListingMembers(): void {
		$this->circle->setOwner($this->member('owner', Member::LEVEL_OWNER));
		$this->circle->setInheritedMembers([$this->member('bob', Member::LEVEL_ADMIN)], false);

		self::assertSame('owner', $this->helper->findSuccessorUserId('team', 'alice'));
	}

	/**
	 * @dataProvider ineligibleOwnerProvider
	 */
	public function testFallsBackWhenTheTeamOwnerIsIneligible(string $userId, bool $local, string $status): void {
		$this->circle->setOwner($this->member($userId, Member::LEVEL_OWNER, local: $local, status: $status));
		$this->circle->setInheritedMembers([
			$this->member('bob', Member::LEVEL_MEMBER),
			$this->member('carol', Member::LEVEL_ADMIN),
		], false);

		self::assertSame('carol', $this->helper->findSuccessorUserId('team', 'alice'));
	}

	public static function ineligibleOwnerProvider(): array {
		return [
			'departing owner' => ['alice', true, 'Member'],
			'remote owner' => ['owner', false, 'Member'],
			'inactive owner' => ['owner', true, 'Invited'],
			'empty user ID' => ['', true, 'Member'],
			'deleted owner still listed in Circles' => ['deleted', true, 'Member'],
		];
	}

	public function testSelectsTheHighestRankedActiveLocalSuccessor(): void {
		$this->circle->setInheritedMembers([
			$this->member('alice', 9),
			$this->member('bob', 1),
			$this->member('carol', 8),
			$this->member('remote', 9, local: false),
			$this->member('invited', 9, status: Member::STATUS_INVITED),
			$this->member('group', 9, type: Member::TYPE_GROUP),
			$this->member('deleted', 9),
		], false);

		self::assertSame('carol', $this->helper->findSuccessorUserId('team', 'alice'));
	}

	public function testNoRemainingEligibleMemberReturnsNull(): void {
		$this->circle->setInheritedMembers([$this->member('alice', 9)], false);

		self::assertNull($this->helper->findSuccessorUserId('team', 'alice'));
	}

	public function testReadsTheTeamWithoutLeavingTheSessionChanged(): void {
		$initiator = $this->createMock(FederatedUser::class);
		$this->circlesManager->method('getCurrentFederatedUser')->willReturn($initiator);
		$this->circle->setInheritedMembers([], false);
		$calls = [];
		$this->circlesManager->method('startSuperSession')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'super';
		});
		$this->circlesManager->method('stopSession')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'stop';
		});
		$this->circlesManager->method('startSession')->willReturnCallback(static function (?FederatedUser $user) use (&$calls, $initiator): void {
			$calls[] = $user === $initiator ? 'restore' : 'other';
		});

		$this->helper->findSuccessorUserId('team', 'alice');

		self::assertSame(['super', 'stop', 'restore'], $calls);
	}

	public function testTeamLookupFailureDoesNotLookLikeAnEmptyTeam(): void {
		$circlesManager = $this->createMock(CirclesManager::class);
		$circlesManager->method('getCircle')->willThrowException(new \RuntimeException('unavailable'));
		(new ReflectionProperty(CircleHelper::class, 'circlesManager'))->setValue($this->helper, $circlesManager);

		$this->expectException(InternalError::class);
		$this->helper->findSuccessorUserId('team', 'alice');
	}

	public function testDisabledCirclesDoesNotLookLikeAnEmptyTeam(): void {
		(new ReflectionProperty(CircleHelper::class, 'circlesEnabled'))->setValue($this->helper, false);

		$this->expectException(InternalError::class);
		$this->helper->findSuccessorUserId('team', 'alice');
	}

	public function testMembersInheritedThroughAGroupBelongToTheTeam(): void {
		$this->circle->setInheritedMembers([$this->member('alice', 1), $this->member('remote', 1, local: false)], false);

		self::assertTrue($this->helper->isTeamMember('team', 'alice'));
		self::assertFalse($this->helper->isTeamMember('team', 'bob'));
		self::assertFalse($this->helper->isTeamMember('team', 'remote'));
	}

	private function member(string $userId, int $level, bool $local = true, string $status = Member::STATUS_MEMBER, int $type = Member::TYPE_USER): Member {
		$member = $this->getMockBuilder(Member::class)->onlyMethods(['isLocal'])->getMock();
		$member->method('isLocal')->willReturn($local);
		return $member->setUserId($userId)->setLevel($level)->setStatus($status)->setUserType($type);
	}
}
