<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PageController;
use OCA\Tables\Service\NodeService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\INavigationManager;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class PageControllerTest extends TestCase {
	public function testIndexLoadsLinkPreviews(): void {
		$events = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event::class;
			});

		$controller = new PageController(
			$this->createMock(IRequest::class),
			$eventDispatcher,
			$this->createMock(INavigationManager::class),
			$this->createMock(IInitialState::class),
			$this->createMock(ShareService::class),
			$this->createMock(NodeService::class),
		);
		$controller->index();

		$this->assertContains(RenderReferenceEvent::class, $events);
	}
}
