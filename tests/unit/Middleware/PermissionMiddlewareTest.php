<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Middleware;

use OCA\Tables\Controller\MenuController;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Utility\IControllerMethodReflector;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class PermissionMiddlewareTest extends TestCase {
	/**
	 * A context id in a request parameter named `context`, which a node type could be read from.
	 */
	public function testAnApplicationIdNamedContextIsCheckedAsAnApplication(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([['context', null, '1']]);
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->expects($this->once())->method('canAccessContextById')->with(1, 'alice')->willReturn(false);
		$permissionsService->expects($this->never())->method('canAccessNodeById');
		$middleware = new PermissionMiddleware($this->createMock(IControllerMethodReflector::class), $permissionsService, $request, 'alice', $this->createMock(ContextService::class));

		$this->expectException(NotFoundError::class);
		$middleware->beforeController($this->getMockBuilder(MenuController::class)->disableOriginalConstructor()->onlyMethods([])->getMock(), 'index');
	}
}
