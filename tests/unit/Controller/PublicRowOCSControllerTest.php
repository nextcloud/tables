<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PublicRowOCSController;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PublicRowOCSControllerTest extends TestCase {
	private PublicRowOCSController $controller;
	private RowService&MockObject $rowService;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$share = new Share();
		$share->setNodeType('table');
		$share->setNodeId(7);
		$share->setPermissionUpdate(true);
		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$this->rowService = $this->createMock(RowService::class);

		$this->controller = new PublicRowOCSController(
			$shareService,
			$this->rowService,
			$this->createMock(Row2Mapper::class),
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
		);
	}

	public function testUpdateRowAcceptsColumnMap(): void {
		$normalized = [['columnId' => 18, 'value' => 'x']];
		$row = new Row2();
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(3, null, $normalized, '', 7)
			->willReturn($row);
		$this->rowService->method('formatRowsForPublicShare')
			->with([$row])
			->willReturn([['id' => 3]]);

		$response = $this->controller->updateRow('1234567890abcdef', 3, [18 => 'x']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['id' => 3], $response->getData());
	}

	public function testUpdateRowRejectsMalformedEntries(): void {
		$this->rowService->expects($this->never())->method('updateSet');

		$response = $this->controller->updateRow('1234567890abcdef', 3, [['columnId' => 18]]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
