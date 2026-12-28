<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Activity;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Activity\TablesProvider;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\PermissionsService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TablesProviderTest extends TestCase {
	private const TABLE_ID = 1;
	private const RECIPIENT = 'recipient';

	private PermissionsService&MockObject $permissionsService;
	private ActivityManager&MockObject $activityManager;
	private TablesProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->activityManager->method('getActivitySubject')->willReturn('{user} has updated table {table}');

		$this->provider = new TablesProvider(
			$this->createMock(IURLGenerator::class),
			$this->activityManager,
			$this->createMock(IUserManager::class),
			$this->createMock(LoggerInterface::class),
			$this->permissionsService,
		);
	}

	public function testPermissionIsCheckedForRecipient(): void {
		$this->permissionsService->expects($this->once())
			->method('canAccessNodeById')
			->with(Application::NODE_TYPE_TABLE, self::TABLE_ID, self::RECIPIENT)
			->willReturn(true);

		$this->provider->parse('en', $this->tableEvent(self::RECIPIENT));
	}

	public function testOwnActivityIsDeterminedByRecipient(): void {
		$this->permissionsService->method('canAccessNodeById')->willReturn(true);
		$this->activityManager->expects($this->once())
			->method('getActivitySubject')
			->with('en', ActivityManager::SUBJECT_TABLE_UPDATE, [], true);

		$this->provider->parse('en', $this->tableEvent(self::RECIPIENT, self::RECIPIENT));
	}

	public function testEmptyRecipientIsDenied(): void {
		$this->permissionsService->expects($this->never())->method('canAccessNodeById');

		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->tableEvent(''));
	}

	private function tableEvent(string $recipient, string $author = 'author'): IEvent&MockObject {
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('tables');
		$event->method('getSubject')->willReturn(ActivityManager::SUBJECT_TABLE_UPDATE);
		$event->method('getSubjectParameters')->willReturn([]);
		$event->method('getObjectType')->willReturn(ActivityManager::TABLES_OBJECT_TABLE);
		$event->method('getObjectId')->willReturn(self::TABLE_ID);
		$event->method('getObjectName')->willReturn('Table');
		$event->method('getAuthor')->willReturn($author);
		$event->method('getAffectedUser')->willReturn($recipient);
		$event->method('setIcon')->willReturnSelf();
		$event->method('setLink')->willReturnSelf();
		$event->method('setSubject')->willReturnSelf();
		$event->method('setParsedSubject')->willReturnSelf();
		$event->method('setRichSubject')->willReturnSelf();
		return $event;
	}
}
