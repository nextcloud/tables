<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Middleware;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Utility\IControllerMethodReflector;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PermissionMiddlewareTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private PermissionMiddleware $middleware;
	private Controller $controller;
	/** @var array<string, mixed> */
	private array $params = [];

	protected function setUp(): void {
		parent::setUp();
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $this->params[$key] ?? $default);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->middleware = new PermissionMiddleware($this->createMock(IControllerMethodReflector::class), $this->permissionsService, $request, 'alice', $this->createMock(ContextService::class));
		$this->controller = new class('tables', $request) extends Controller {
			#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
			public function changeApplication(): void {
			}
		};
	}

	public static function typesFromTheRequest(): array {
		return [
			'none' => [null],
			'a table' => ['table'],
			'a table by number' => [(string)Application::NODE_TYPE_TABLE],
			'zero' => ['0'],
		];
	}

	/**
	 * @dataProvider typesFromTheRequest
	 */
	public function testAFixedTypeChecksTheApplicationWhateverTheRequestSays(?string $context): void {
		$this->params = ['contextId' => '42', 'context' => $context];
		$this->permissionsService->method('canAccessContextById')->with(42, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->once())->method('canManageContextById')->with(42, 'alice')->willReturn(false);
		$this->permissionsService->expects($this->never())->method('canAccessNodeById');
		$this->permissionsService->expects($this->never())->method('canManageNodeById');

		$this->expectException(PermissionError::class);
		$this->middleware->beforeController($this->controller, 'changeApplication');
	}

	public function testAManagerOfTheApplicationPasses(): void {
		$this->params = ['contextId' => '42', 'context' => 'table'];
		$this->permissionsService->method('canAccessContextById')->willReturn(true);
		$this->permissionsService->method('canManageContextById')->with(42, 'alice')->willReturn(true);

		$this->middleware->beforeController($this->controller, 'changeApplication');
		$this->addToAssertionCount(1);
	}
}
