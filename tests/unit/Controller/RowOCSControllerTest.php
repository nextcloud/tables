<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\RowOCSController;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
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

class RowOCSControllerTest extends TestCase {
	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;
	private FederationService&MockObject $federationService;
	private RowOCSController $controller;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->federationService = $this->createMock(FederationService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new RowOCSController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'user1',
			$this->rowService,
			$this->tableService,
			$this->createMock(ViewService::class),
			$this->federationService,
		);
	}

	private function row(int $rowId): Row2 {
		$row = new Row2();
		$row->setId($rowId);
		$row->setUuid('0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f');
		$row->setTableId(3);
		return $row;
	}

	public function testGetRowsReturnsAPage(): void {
		$this->rowService->expects($this->once())
			->method('findPage')
			->with(
				$this->callback(fn (RowListQuery $query): bool => $query->limit === 2 && $query->offset === 2 && $query->sort === [['field' => 'name', 'mode' => 'ASC']]),
				3,
				null,
				'user1',
			)
			->willReturn(['rows' => [$this->row(7)], 'total' => 5]);

		$response = $this->controller->getRows('tables', 3, page: '2', limit: '2', sort: 'name');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(7, $data['results'][0]['id']);
		$this->assertSame('0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f', $data['results'][0]['uuid']);
		$this->assertSame(['total' => 5, 'limit' => 2, 'page' => 2, 'pages' => 3], array_diff_key($data, ['results' => true]));
	}

	public function testGetRowsOnAViewListsWithinTheView(): void {
		$this->rowService->expects($this->once())
			->method('findPage')
			->with($this->anything(), null, 5, 'user1')
			->willReturn(['rows' => [], 'total' => 0]);

		$data = $this->controller->getRows('views', 5)->getData();

		$this->assertSame(['results' => [], 'total' => 0, 'limit' => 25, 'page' => 1, 'pages' => 1], $data);
	}

	public function testGetRowsRejectsInvalidParameters(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, limit: '0')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, page: '-1')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, filter: ['name' => ['like' => 'x']])->getStatus());
	}

	public function testGetRowsPassesResolutionErrorsOnAsBadRequest(): void {
		$this->rowService->method('findPage')->willThrowException(new BadRequestError('salary is not a column of this table or view.'));

		$response = $this->controller->getRows('tables', 3, fields: 'salary');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('salary is not a column of this table or view.', $response->getData()['message']);
	}

	public function testGetRowsRejectsAPageWhoseOffsetDoesNotFit(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, page: '99999999999999999', limit: '500')->getStatus());
	}

	public function testGetRowsIsForbiddenWithoutReadAccess(): void {
		$this->rowService->method('findPage')->willThrowException(new PermissionError('no read access to table id = 3'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->getRows('tables', 3)->getStatus());
	}

	public function testGetRowsReportsAMissingViewAsNotFound(): void {
		$this->rowService->method('findPage')->willThrowException(new NotFoundError('View not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRows('views', 5)->getStatus());
	}

	public function testGetRowsIsNotSupportedOnAFederatedView(): void {
		$this->federationService->method('isNodeFederated')->with(5, 'view')->willReturn(true);
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('views', 5)->getStatus());
	}
}
