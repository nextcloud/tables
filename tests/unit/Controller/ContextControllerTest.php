<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\ContextController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ContextControllerTest extends TestCase {
	private ContextService&MockObject $contextService;
	private IDBConnection&MockObject $db;
	private ContextController $controller;

	protected function setUp(): void {
		$this->contextService = $this->createMock(ContextService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->controller = new ContextController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'alice',
			$this->contextService,
			$this->createMock(TableService::class),
			$this->db,
			$this->createMock(ColumnService::class),
			$this->createMock(ViewService::class),
		);
	}

	public function testCreateIsRateLimited(): void {
		$attributes = (new \ReflectionMethod(ContextController::class, 'create'))->getAttributes(UserRateLimit::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['limit' => 20, 'period' => 60], $attributes[0]->getArguments());
	}

	public function testCreateRefusesANodeSlugThatIsNoString(): void {
		$this->contextService->expects($this->never())->method('create');

		$response = $this->controller->create('CRM', 'equalizer', '', [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'slug' => 42],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testUpdateRefusesANodeSlugThatIsNoString(): void {
		$this->contextService->expects($this->never())->method('update');

		$response = $this->controller->update(7, null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'order' => 10, 'slug' => ['customers']],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testCreateRefusesAMalformedNodeSlugBeforeTheService(): void {
		$this->contextService->expects($this->never())->method('create');

		$response = $this->controller->create('CRM', 'equalizer', '', [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'slug' => 'Bad-Slug'],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Slug must start with a lowercase letter and contain only lowercase letters, numbers, and underscores.'], $response->getData());
	}

	public function testUpdateRefusesAMalformedNodeSlugBeforeTheService(): void {
		$this->contextService->expects($this->never())->method('update');

		$response = $this->controller->update(7, null, null, null, [
			['id' => 5, 'type' => Application::NODE_TYPE_TABLE, 'permissions' => Application::PERMISSION_READ, 'slug' => str_repeat('a', 201)],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testUpdatePassesTheSlugOn(): void {
		$this->contextService->expects($this->once())->method('update')
			->with(7, 'alice', null, null, null, null, 'crm3')
			->willThrowException(new BadRequestError('The slug of an application cannot be changed.'));

		$response = $this->controller->update(7, null, null, null, null, 'crm3');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The slug of an application cannot be changed.'], $response->getData());
	}

	public function testImportSchemeRollsBackAndAnswersABadRequest(): void {
		$this->contextService->method('importScheme')->willThrowException(new BadRequestError('The slug customers is already used in this application.'));
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$response = $this->controller->importScheme(7, 'CRM', 'equalizer', '', [], ['addTables' => [], 'modifyTables' => []]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The slug customers is already used in this application.'], $response->getData());
	}
}
