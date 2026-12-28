<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OC\AppFramework\OCS\V2Response;
use OCA\Tables\Controller\RowOCSController;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowOCSControllerTest extends TestCase {
	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;
	private FederationService&MockObject $federationService;
	private RowObjectSerializer&MockObject $rowObjectSerializer;
	private RowOCSController $controller;
	private ?string $responseFormat = 'json';

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->rowObjectSerializer = $this->createMock(RowObjectSerializer::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$request = $this->createMock(IRequest::class);
		$request->method('getFormat')->willReturnCallback(fn (): ?string => $this->responseFormat);
		$this->controller = new RowOCSController(
			$request,
			$this->createMock(LoggerInterface::class),
			$l10n,
			'user1',
			$this->rowService,
			$this->tableService,
			$this->createMock(ViewService::class),
			$this->federationService,
			$this->rowObjectSerializer,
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

	public function testGetRowFindsTheRowWithinTheTable(): void {
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, 3, null, 'user1')
			->willReturn($this->row(7));

		$response = $this->controller->getRow('tables', 3, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(7, $response->getData()['id']);
	}

	public function testGetRowFindsTheRowWithinTheView(): void {
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, null, 5, 'user1')
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->getRow('views', 5, 7)->getStatus());
	}

	public function testGetRowReturnsNotFoundForARowOutsideTheNode(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRow('tables', 3, 7)->getStatus());
	}

	public function testGetRowIsNotSupportedOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, 7)->getStatus());
	}

	public function testGetRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->method('findInNode')->willReturn($row);
		$this->rowObjectSerializer->expects($this->once())
			->method('serialize')
			->with($row)
			->willReturn(['@self' => ['id' => 7], 'name' => 'Alice']);

		$response = $this->controller->getRow('tables', 3, 7, 'object');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Alice', $response->getData()['name']);
	}

	public function testGetRowsInTheObjectShape(): void {
		$rows = [$this->row(7), $this->row(8)];
		$this->rowService->method('findPage')->willReturn(['rows' => $rows, 'total' => 2]);
		$this->rowObjectSerializer->expects($this->once())
			->method('serializeAll')
			->with($rows)
			->willReturn([['name' => 'Alice'], ['name' => 'Bob']]);

		$data = $this->controller->getRows('tables', 3, shape: 'object')->getData();

		$this->assertSame([['name' => 'Alice'], ['name' => 'Bob']], $data['results']);
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public static function xmlResponseFormat(): array {
		return [
			'format parameter or Accept header' => ['xml'],
			'neither, which OCS answers in XML' => [null],
			'a format OCS does not know' => ['yaml'],
		];
	}

	#[DataProvider('xmlResponseFormat')]
	public function testObjectShapeIsRefusedForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1]);
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['id' => 7], 'name' => 'Alice']);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => 7], 'name' => 'Alice']]);

		foreach ([$this->controller->getRow('tables', 3, 7, 'object'), $this->controller->getRows('tables', 3, shape: 'object')] as $response) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame(['message' => 'The object shape is only available as JSON.'], $response->getData());
			$this->assertStringContainsString('<message>The object shape is only available as JSON.</message>', (new V2Response($response, 'xml'))->render());
		}
		$this->assertSame(Http::STATUS_OK, $this->controller->getRow('tables', 3, 7, 'cells')->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller->getRows('tables', 3, shape: 'cells')->getStatus());
	}

	public function testCellsShapeIsTheDefault(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1]);
		$this->rowObjectSerializer->expects($this->never())->method('serialize');
		$this->rowObjectSerializer->expects($this->never())->method('serializeAll');

		$this->assertSame(7, $this->controller->getRow('tables', 3, 7)->getData()['id']);
		$this->assertSame(7, $this->controller->getRow('tables', 3, 7, 'cells')->getData()['id']);

		$this->assertSame(7, $this->controller->getRows('tables', 3)->getData()['results'][0]['id']);
		$this->assertSame(7, $this->controller->getRows('tables', 3, shape: 'cells')->getData()['results'][0]['id']);
	}

	public function testUnknownShapeIsABadRequest(): void {
		$this->rowService->expects($this->never())->method('findInNode');
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, 7, 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, shape: 'flat')->getStatus());
	}
}
