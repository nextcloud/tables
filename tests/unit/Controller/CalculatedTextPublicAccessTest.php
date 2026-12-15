<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApiPublicColumnsController;
use OCA\Tables\Controller\PublicRowOCSController;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CalculatedTextPublicAccessTest extends TestCase {
	private function shareService(): ShareService {
		$share = new Share();
		$share->setNodeType('view');
		$share->setNodeId(42);
		$share->setPermissionRead(true);
		$share->setPermissionCreate(true);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(true);
		$service = $this->createMock(ShareService::class);
		$service->method('findByToken')->willReturn($share);
		return $service;
	}

	private function localization(): IL10N {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn ($message) => $message);
		return $l;
	}

	public function testPublicColumnEndpointDoesNotExposeDeniedMetadata(): void {
		$columns = $this->createMock(ColumnService::class);
		$columns->expects($this->once())->method('findAllByView')->with(42, '')
			->willThrowException(new PermissionError('Hidden source SecretName'));
		$columns->expects($this->never())->method('formatColumnsForPublicShare');
		$controller = new ApiPublicColumnsController($columns, $this->shareService(),
			$this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $this->localization());
		$response = $controller->indexByPublicLink('abcdefghijklmnop');
		$this->assertSame(403, $response->getStatus());
		$this->assertStringNotContainsString('SecretName', json_encode($response->getData()));
	}

	public function testPublicRowEndpointsDoNotExposeDeniedValues(): void {
		$rows = $this->createMock(RowService::class);
		foreach (['findAllByView', 'create', 'updateSet', 'delete'] as $method) {
			$rows->expects($this->once())->method($method)
				->willThrowException(new PermissionError('Hidden source SecretValue'));
		}
		$rows->expects($this->never())->method('formatRowsForPublicShare');
		$controller = new PublicRowOCSController($this->shareService(), $rows,
			$this->createMock(Row2Mapper::class), $this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class), $this->localization());
		$token = 'abcdefghijklmnop';
		foreach ([
			$controller->getRows($token, null, null),
			$controller->createRow($token, [1 => 'test']),
			$controller->updateRow($token, 7, [['columnId' => 1, 'value' => 'test']]),
			$controller->deleteRow($token, 7),
		] as $response) {
			$this->assertSame(403, $response->getStatus());
			$this->assertStringNotContainsString('SecretValue', json_encode($response->getData()));
		}
	}
}
