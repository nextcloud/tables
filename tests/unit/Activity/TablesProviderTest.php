<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Activity;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Activity\TablesProvider;
use OCA\Tables\Service\PermissionsService;
use OCP\Activity\IEvent;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TablesProviderTest extends TestCase {
	public function testLongRowUpdateSubjectDoesNotReplaceTheStoredIdentifier(): void {
		$longSubject = str_repeat('{user} updated {col-1} on {row} in {table}. ', 8);

		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('tables');
		$event->method('getSubject')->willReturn(ActivityManager::SUBJECT_ROW_UPDATE);
		$event->method('getSubjectParameters')->willReturn([
			'table' => ['id' => 1, 'title' => 'Table'],
			'objectType' => ActivityManager::TABLES_OBJECT_ROW,
			'row' => ['id' => 42],
			'changeCols' => [['id' => 1, 'name' => 'Status']],
			'isViewContext' => false,
		]);
		$event->method('getAuthor')->willReturn('author');
		$event->method('getObjectType')->willReturn(ActivityManager::TABLES_OBJECT_ROW);
		$event->method('getObjectId')->willReturn(42);
		foreach (['setIcon', 'setAuthor', 'setLink'] as $setter) {
			$event->method($setter)->willReturnSelf();
		}
		$event->expects($this->never())->method('setSubject');
		$event->method('setParsedSubject')->willReturnSelf();
		$event->expects($this->once())
			->method('setRichSubject')
			->with($longSubject, $this->arrayHasKey('col-1'))
			->willReturnSelf();

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturnArgument(0);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.test/tables');

		$activityManager = $this->createMock(ActivityManager::class);
		$activityManager->method('getActivitySubject')->willReturn($longSubject);
		$activityManager->method('getActivityMessage')->willReturn(null);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canAccessNodeById')->willReturn(true);

		$provider = new TablesProvider(
			'author',
			$urlGenerator,
			$activityManager,
			$this->createMock(IUserManager::class),
			$this->createMock(LoggerInterface::class),
			$permissionsService,
		);

		$this->assertSame($event, $provider->parse('en', $event));
	}
}
