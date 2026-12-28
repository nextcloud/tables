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
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowObjectXmlShaper;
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
	private const UUID = '0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f';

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
			new RowObjectXmlShaper(),
		);
	}

	private function row(int $rowId): Row2 {
		$row = new Row2();
		$row->setId($rowId);
		$row->setUuid(self::UUID);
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
	public function testObjectShapeIsReadAsXmlForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1]);
		$object = ['@self' => ['id' => 7, 'uuid' => self::UUID, 'updatedBy' => null], 'name' => 'Alice', 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([$object]);
		$shaped = ['self' => ['@attributes' => ['id' => '7', 'uuid' => self::UUID]], 'name' => 'Alice', 'age' => ['@attributes' => ['nil' => 'true']]];

		$row = $this->controller->getRow('tables', 3, 7, 'object');
		$rows = $this->controller->getRows('tables', 3, shape: 'object');

		$this->assertSame(Http::STATUS_OK, $row->getStatus());
		$this->assertSame($shaped, $row->getData());
		$this->assertSame(Http::STATUS_OK, $rows->getStatus());
		$this->assertSame([$shaped], $rows->getData()['results']);
		$this->assertSame(['results', 'total', 'limit', 'page', 'pages'], array_keys($rows->getData()));
		$this->assertSame(1, $rows->getData()['total']);
		$xml = simplexml_load_string((new V2Response($row, 'xml'))->render());
		$this->assertSame('7', (string)$xml->data->self['id']);
		$this->assertSame(self::UUID, (string)$xml->data->self['uuid']);
		$this->assertNull($xml->data->self['rowId']);
		$this->assertSame('Alice', (string)$xml->data->name);
		$this->assertSame('true', (string)$xml->data->age['nil']);
	}

	#[DataProvider('xmlResponseFormat')]
	public function testAnObjectShapeWriteIsAnsweredAsXmlForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->expects($this->once())->method('create')->willReturn($this->row(7));
		$this->rowService->expects($this->once())->method('updateSet')->willReturn($this->row(7));
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['id' => 7, 'uuid' => null], 'done' => true]);

		foreach ([
			$this->controller->createRow('tables', 3, ['done' => true], 'object'),
			$this->controller->updateRow('tables', 3, 7, ['done' => true], 'object'),
		] as $response) {
			$this->assertSame(Http::STATUS_OK, $response->getStatus());
			$this->assertSame(['self' => ['@attributes' => ['id' => '7']], 'done' => 'true'], $response->getData());
		}
	}

	public function testTheObjectShapeIsNotShapedForXmlInAJsonResponse(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$object = ['@self' => ['id' => 7, 'uuid' => self::UUID, 'updatedBy' => null], 'done' => true, 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);

		$this->assertSame($object, $this->controller->getRow('tables', 3, 7, 'object')->getData());
	}

	#[DataProvider('xmlResponseFormat')]
	public function testTheCellsShapeIsNotShapedForXml(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowObjectSerializer->expects($this->never())->method('serialize');

		$this->assertSame($this->row(7)->jsonSerialize(), $this->controller->getRow('tables', 3, 7, 'cells')->getData());
	}

	#[DataProvider('xmlResponseFormat')]
	public function testInvalidValuesAreNamedInTheXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));

		foreach ([
			$this->controller->createRow('tables', 3, ['age' => 'many', 'first name' => 'x'], 'object'),
			$this->controller->updateRow('tables', 3, 7, ['age' => 'many', 'first name' => 'x'], 'object'),
		] as $response) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$xml = simplexml_load_string((new V2Response($response, 'xml'))->render());
			$this->assertSame('The row has 2 invalid values.', (string)$xml->data->message);
			$this->assertSame('Expected a number.', (string)$xml->data->errors->age);
			$this->assertSame('first name', (string)$xml->data->errors->element['name']);
			$this->assertSame('There is no column with this technical name.', (string)$xml->data->errors->element->value);
		}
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
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, 7, 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, shape: 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['name' => 'x'], 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['name' => 'x'], 'flat')->getStatus());
	}

	public function testCreateRowInTheObjectShapeKeepsTheTechnicalNames(): void {
		$row = $this->row(7);
		$this->rowService->expects($this->once())
			->method('create')
			->with(3, null, $this->callback(fn ($input): bool => $input instanceof RowObjectInput && $input->values === ['name' => 'Alice']))
			->willReturn($row);
		$this->rowObjectSerializer->method('serialize')->with($row)->willReturn(['name' => 'Alice']);

		$response = $this->controller->createRow('tables', 3, ['name' => 'Alice'], 'object');

		$this->assertSame(['name' => 'Alice'], $response->getData());
	}

	public function testInvalidValuesComeBackPerProperty(): void {
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.']));

		$response = $this->controller->createRow('tables', 3, ['age' => 'many'], 'object');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('{"message":"The row has 1 invalid value.","errors":{"age":"Expected a number."}}', json_encode($response->getData()));
	}

	public function testInvalidValuesOfAnUpdateComeBackPerProperty(): void {
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.']));

		$response = $this->controller->updateRow('tables', 3, 7, ['age' => 'many'], 'object');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The row has 1 invalid value.', 'errors' => ['age' => 'Expected a number.']], $response->getData());
	}

	public function testAnOutdatedUpdateIsAConflict(): void {
		$this->rowService->method('updateSet')->willThrowException(new ConflictError('The row was changed after it was read.'));

		$response = $this->controller->updateRow('tables', 3, 7, ['@self' => ['updatedAt' => '2000-01-01T00:00:00Z'], 'age' => 31], 'object');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'The row was changed after it was read.'], $response->getData());
	}

	public function testUpdateRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(7, null, $this->callback(fn ($input): bool => $input instanceof RowObjectInput && $input->values === ['name' => 'Bob']), 'user1', 3)
			->willReturn($row);
		$this->rowObjectSerializer->method('serialize')->willReturn(['name' => 'Bob']);

		$this->assertSame(['name' => 'Bob'], $this->controller->updateRow('tables', 3, 7, ['name' => 'Bob'], 'object')->getData());
	}

	public function testObjectShapeRefusesAList(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['a'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['a'], 'object')->getStatus());
	}

	public function testObjectShapeRefusesANumericPropertyName(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['0' => 'x', 'name' => 'ok'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['name' => 'ok', '-1' => 'x'], 'object')->getStatus());
	}

	public function testInvalidValuesAreNamedInTheJsonResponse(): void {
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'name' => 'Too long.']));

		$response = new V2Response($this->controller->createRow('tables', 3, ['age' => 'many', 'name' => 'x'], 'object'), 'json');

		$this->assertStringContainsString('"errors":{"age":"Expected a number.","name":"Too long."}', $response->render());
	}

	/**
	 * @return array<string, array{'tables'|'views'}>
	 */
	public static function nodeCollection(): array {
		return [
			'table' => ['tables'],
			'view' => ['views'],
		];
	}

	#[DataProvider('nodeCollection')]
	public function testObjectShapeIsRefusedOnAFederatedNode(string $nodeCollection): void {
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->federationService->expects($this->never())->method('updateRow');
		$this->federationService->expects($this->never())->method('createRow');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow($nodeCollection, 3, 7, ['name' => 'Bob'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow($nodeCollection, 3, ['name' => 'Bob'], 'object')->getStatus());
	}

	#[DataProvider('nodeCollection')]
	public function testFederationIsLookedUpOncePerWrite(string $nodeCollection): void {
		$this->federationService->expects($this->exactly(2))->method('isNodeFederated')->willReturn(false);
		$this->rowService->method('create')->willReturn($this->row(7));
		$this->rowService->method('updateSet')->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->createRow($nodeCollection, 3, ['name' => 'Bob'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow($nodeCollection, 3, 7, ['name' => 'Bob'], 'object')->getStatus());
	}
}
