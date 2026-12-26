<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\CircleHelper;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UsergroupBusinessTest extends TestCase {
	private const USER_ID = '01a21953-b8b8-7208-875c-3a39129dc106';
	private UsergroupBusiness $usergroupBusiness;

	protected function setUp(): void {
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(
			fn (string $id): ?IUser => in_array($id, ['alice', 'shared', self::USER_ID], true) ? $this->createMock(IUser::class) : null,
		);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('get')->willReturnCallback(
			fn (string $id): ?IGroup => in_array($id, ['staff', 'shared'], true) ? $this->createMock(IGroup::class) : null,
		);
		$circleHelper = $this->createMock(CircleHelper::class);
		$circleHelper->method('circleExists')->willReturnCallback(
			fn (string $id, string $userId): bool => $id === 'team1' && $userId === 'alice',
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->usergroupBusiness = new UsergroupBusiness(
			$this->createMock(LoggerInterface::class),
			$circleHelper,
			$userManager,
			$groupManager,
			$session,
		);
	}

	private function validate(array $value): void {
		$this->usergroupBusiness->validateValue($value, new Column(), 'alice', 1, null);
	}

	public function testParseExportedEntries(): void {
		$column = new Column();
		$column->setUsergroupSelectUsers(true);
		$column->setUsergroupSelectGroups(true);
		$column->setUsergroupSelectTeams(true);
		$user = ['id' => 'alice', 'type' => UsergroupType::USER];
		$group = ['id' => 'staff', 'type' => UsergroupType::GROUP];
		$team = ['id' => 'team1', 'type' => UsergroupType::CIRCLE];

		foreach ([
			'alice' => [$user],
			self::USER_ID => [['id' => self::USER_ID, 'type' => UsergroupType::USER]],
			'staff' => [$group],
			'team1' => [$team],
			'alice, staff, team1' => [$user, $group, $team],
			'[{"id":"alice","type":0}]' => [$user],
		] as $value => $expected) {
			$this->assertTrue($this->usergroupBusiness->canBeParsedDisplayValue($value, $column));
			$this->assertSame(json_encode($expected), $this->usergroupBusiness->parseDisplayValue($value, $column));
		}
	}

	public function testMatchingUserTakesPrecedenceOverGroupUnlessDisabled(): void {
		$column = new Column();
		$column->setUsergroupSelectUsers(true);
		$column->setUsergroupSelectGroups(true);
		$this->assertSame('[{"id":"shared","type":0}]', $this->usergroupBusiness->parseDisplayValue('shared', $column));

		$column->setUsergroupSelectUsers(false);
		$this->assertSame('[{"id":"shared","type":1}]', $this->usergroupBusiness->parseDisplayValue('shared', $column));
	}

	public function testRejectsInvalidDisplayValues(): void {
		$column = new Column();
		$column->setUsergroupSelectUsers(true);
		foreach (['unknown', 'alice, unknown', 'staff', 'team1', 'null', '[1]', '[{"id":"alice"}]'] as $value) {
			$this->assertFalse($this->usergroupBusiness->canBeParsedDisplayValue($value, $column));
			$this->assertFalse($this->usergroupBusiness->parseDisplayValue($value, $column));
		}
	}

	public function testAcceptsExistingUsersGroupsAndTeams(): void {
		$this->expectNotToPerformAssertions();

		$this->validate([
			['id' => 'alice', 'type' => UsergroupType::USER],
			['id' => 'staff', 'type' => UsergroupType::GROUP],
			['id' => 'team1', 'type' => UsergroupType::CIRCLE],
		]);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidTypeProvider(): array {
		return [
			'unknown type' => [3],
			'negative type' => [-1],
			'type as a string' => ['0'],
			'missing type' => [null],
		];
	}

	#[DataProvider('invalidTypeProvider')]
	public function testRejectsAnEntryOfAnUnknownType(mixed $type): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Invalid usergroup type');

		$this->validate([['id' => str_repeat('x', 3000), 'type' => $type]]);
	}

	public function testRejectsAnUnknownTypeNextToValidEntries(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Invalid usergroup type');

		$this->validate([
			['id' => 'alice', 'type' => UsergroupType::USER],
			['id' => 'anything', 'type' => 3],
		]);
	}

	public function testRejectsAUserThatDoesNotExist(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('User not found');

		$this->validate([['id' => 'mallory', 'type' => UsergroupType::USER]]);
	}
}
