<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\RowOCSController;
use OCA\Tables\Db\Row2;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RowOCSControllerTest extends TestCase {
	private RowOCSController $controller;
	private RowService&MockObject $rowService;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->rowService = $this->createMock(RowService::class);
		$federationService = $this->createMock(FederationService::class);
		$federationService->method('isNodeFederated')->willReturn(false);

		$this->controller = new RowOCSController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'user',
			$this->rowService,
			$this->createMock(TableService::class),
			$this->createMock(ViewService::class),
			$federationService,
		);
	}

	public function testUpdateRowAcceptsColumnMap(): void {
		$normalized = [['columnId' => 18, 'value' => 'x']];
		$row = new Row2();
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(3, null, $normalized, 'user', 7)
			->willReturn($row);

		$response = $this->controller->updateRow('tables', 7, 3, [18 => 'x']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUpdateRowKeepsEntryList(): void {
		$normalized = [['columnId' => 18, 'value' => 'x']];
		$row = new Row2();
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(3, null, $normalized, 'user', 7)
			->willReturn($row);

		$response = $this->controller->updateRow('tables', 7, 3, $normalized);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUpdateRowRejectsMalformedEntries(): void {
		$this->rowService->expects($this->never())->method('updateSet');

		$response = $this->controller->updateRow('tables', 7, 3, [['columnId' => 18]]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
