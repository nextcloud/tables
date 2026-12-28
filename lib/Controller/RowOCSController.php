<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\ConversionHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowShape;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesRow from ResponseDefinitions
 * @psalm-import-type TablesRowPage from ResponseDefinitions
 * @psalm-import-type TablesRowObject from ResponseDefinitions
 * @psalm-import-type TablesRowObjectPage from ResponseDefinitions
 */
class RowOCSController extends AOCSController {

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		protected RowService $rowService,
		private readonly TableService $tableService,
		private readonly ViewService $viewService,
		private readonly FederationService $federationService,
		private readonly RowObjectSerializer $rowObjectSerializer,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Create a new row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to create a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param string|array<string, mixed> $data An array containing the column identifiers and their values
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_CREATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function createRow(string $nodeCollection, int $nodeId, mixed $data): DataResponse {
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		if (!is_array($data)) {
			return $this->handleBadRequestError(new BadRequestError('Cannot create row: data input is invalid.'));
		}

		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $viewId = null;
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			$tableId = $nodeId;
		} elseif ($iNodeType === Application::NODE_TYPE_VIEW) {
			$viewId = $nodeId;
		}

		$newRowData = new RowDataInput();
		foreach ($data as $key => $value) {
			$newRowData->add((int)$key, $value);
		}

		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->createRow($table, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->createRow($view, $data) + ['uuid' => null]);
			}
			return new DataResponse($this->rowService->create($tableId, $viewId, $newRowData)->jsonSerialize());
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List the rows of a table or a view
	 *
	 * Filters, search and sort apply to the columns the table or view shows and to the meta
	 * fields, which every row carries; on a view they narrow its own filter, never widen it.
	 * Filter values and the search term are compared as given, placeholders such as @me only
	 * work in the view's own filter.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to list the rows of a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param string|null $page The page to return, an integer of at least 1, defaults to 1
	 * @param string|null $offset The number of rows to skip, an alternative to page
	 * @param string|null $limit The number of rows per page, an integer of at least 1, defaults to 25, a limit above 500 is lowered to 500
	 * @param string|null $sort Comma separated technical names, column ids or meta fields (id, createdBy, createdAt, updatedBy, updatedAt), a minus sorts descending, at most 10 fields, each once. Defaults to the sort of the table or view
	 * @param string|null $search Text to look for in the text cells, the title and URL of links and the selection labels
	 * @param string|null $fields Comma separated technical names or column ids of the columns to return, the metadata of a row is always returned
	 * @param array<string, string|array<string, string>>|null $filter Filters as filter[field]=value or filter[field][operator]=value, all of which must match. A deep object in the query string (for example filter[age][is-greater-than]=30&filter[name]=jane), shown as a string because the API description cannot express nested query parameters. field is a technical name, a column id or a meta field; operator is one of the view filter operators that fit the field's type (without one: is-equal, or contains-item on multi-value columns; long and rich text need an operator such as contains); a value is compared as given and written as the column stores it: a decimal number; the title or the URL for links, which match when either does; a row id for relations and id; YYYY-MM-DD HH:MM, or ISO 8601 without an offset such as YYYY-MM-DDTHH:MM:SS, for date and time columns, YYYY-MM-DD for date columns, HH:MM for time columns; YYYY-MM-DD with an optional HH:MM or HH:MM:SS, after a space or a T, for createdAt and updatedAt (fractions of a second are accepted and dropped), in UTC unless the time ends in Z or an offset such as +02:00 (written %2B02:00 in the query string, where + means a space), an exact moment, so compare those with is-greater-than and is-lower-than rather than is-equal; an option id for selections; true or false for checkboxes; a user, group or team id for usergroup columns, where a filter without an operator matches a cell that holds that id, is-equal a cell that holds only that id, whether as a user, a group or a team, is-not-equal every other row, and does-not-contain a cell without an id that contains the value (an empty cell counts as the column default)
	 * @param 'cells'|'object'|null $shape The shape of the returned rows, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name. A row without a value reads as the column default, as the filters count it, and without a default as null, or as an empty list for multiple selections and usergroup columns (a date or time default such as today is applied when a row is created and is no value). Datetimes as ISO 8601 without an offset (YYYY-MM-DDTHH:MM:SS), the wall-clock time as stored, which a datetime filter accepts as it is; links as {title, url, providerId}, a plain URL stored by older versions as a link to that URL; relations as the row id of the target row (null when it no longer exists): a relation column always holds one row and reads as one row id, relations to several rows will be a column type of their own, so an existing column never changes its shape; checkboxes as true or false; selections as the id of their option, multiple selections as a list of option ids and usergroup columns as a list of users, groups and teams; and the metadata in @self, with its times in UTC; only available as JSON
	 * @return DataResponse<Http::STATUS_OK, TablesRowPage|TablesRowObjectPage, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Rows returned
	 * 400: Invalid query parameters, or the table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function getRows(
		string $nodeCollection,
		int $nodeId,
		?string $page = null,
		?string $offset = null,
		?string $limit = null,
		?string $sort = null,
		?string $search = null,
		?string $fields = null,
		mixed $filter = null,
		?string $shape = null,
	): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Listing rows is not supported for federated tables and views yet.');
			}
			try {
				$query = RowListQuery::createFromRequest($page, $offset, $limit, $sort, $search, $fields, $filter);
				$rowShape = $this->rowShapeFromRequest($shape);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}

			$found = $this->rowService->findPage($query, $tableId, $viewId, $this->userId);
			return new DataResponse([
				'results' => $rowShape === RowShape::Object
					? $this->rowObjectSerializer->serializeAll(array_values($found['rows']))
					: array_values(array_map(static fn ($row) => $row->jsonSerialize(), $found['rows'])),
				'total' => $found['total'],
				'limit' => $query->limit,
				'page' => $query->getPage(),
				'pages' => max(1, (int)ceil($found['total'] / $query->limit)),
			]);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to get a row from a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row
	 * @param 'cells'|'object'|null $shape The shape of the returned row, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name. A row without a value reads as the column default, as the filters count it, and without a default as null, or as an empty list for multiple selections and usergroup columns (a date or time default such as today is applied when a row is created and is no value). Datetimes as ISO 8601 without an offset (YYYY-MM-DDTHH:MM:SS), the wall-clock time as stored, which a datetime filter accepts as it is; links as {title, url, providerId}, a plain URL stored by older versions as a link to that URL; relations as the row id of the target row (null when it no longer exists): a relation column always holds one row and reads as one row id, relations to several rows will be a column type of their own, so an existing column never changes its shape; checkboxes as true or false; selections as the id of their option, multiple selections as a list of option ids and usergroup columns as a list of users, groups and teams; and the metadata in @self, with its times in UTC; only available as JSON
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: An unknown shape or the object shape for a response that is not JSON, or the table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function getRow(string $nodeCollection, int $nodeId, int $rowId, ?string $shape = null): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			try {
				$rowShape = $this->rowShapeFromRequest($shape);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Getting a single row is not supported for federated tables and views.');
			}
			return new DataResponse($this->shapeRow($this->rowService->findInNode($rowId, $tableId, $viewId, $this->userId), $rowShape));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Update a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to update a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row to update
	 * @param string|array<string, mixed> $data An array containing the column identifiers and their values
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row updated
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function updateRow(string $nodeCollection, int $nodeId, int $rowId, mixed $data): DataResponse {
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		if (!is_array($data)) {
			return $this->handleBadRequestError(new BadRequestError('Cannot update row: data input is invalid.'));
		}
		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $viewId = null;
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			$tableId = $nodeId;
		} elseif ($iNodeType === Application::NODE_TYPE_VIEW) {
			$viewId = $nodeId;
		}
		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->updateRow($table, $rowId, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->updateRow($view, $rowId, $data) + ['uuid' => null]);
			}
			return new DataResponse($this->rowService->updateSet($rowId, $viewId, $data, $this->userId, $tableId)->jsonSerialize());
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Delete a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to delete a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row to delete
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row deleted
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_DELETE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function deleteRow(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $viewId = null;
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			$tableId = $nodeId;
		} elseif ($iNodeType === Application::NODE_TYPE_VIEW) {
			$viewId = $nodeId;
		}
		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->deleteRow($table, $rowId) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->deleteRow($view, $rowId) + ['uuid' => null]);
			}
			return new DataResponse($this->rowService->delete($rowId, $viewId, $this->userId, $tableId)->jsonSerialize());
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * The shape a request asks for. The object shape is refused for an XML response, which
	 * OCS gives unless the format parameter or else the Accept header asks for JSON.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function rowShapeFromRequest(?string $shape): RowShape {
		$rowShape = RowShape::fromRequest($shape);
		if ($rowShape === RowShape::Object && $this->request->getFormat() !== 'json') {
			throw new \InvalidArgumentException('The object shape is only available as JSON.');
		}
		return $rowShape;
	}

	/**
	 * @return TablesRow|TablesRowObject
	 * @throws InternalError
	 */
	private function shapeRow(Row2 $row, RowShape $rowShape): array {
		return $rowShape === RowShape::Object ? $this->rowObjectSerializer->serialize($row) : $row->jsonSerialize();
	}

	/**
	 * @param 'tables'|'views' $nodeCollection
	 * @return array{0: ?int, 1: ?int} the table id and the view id, one of them is null
	 */
	private function splitNode(string $nodeCollection, int $nodeId): array {
		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			return [$nodeId, null];
		}
		if ($iNodeType === Application::NODE_TYPE_VIEW) {
			return [null, $nodeId];
		}
		return [null, null];
	}

	private function isFederated(?int $tableId, ?int $viewId): bool {
		if ($tableId !== null) {
			return $this->federationService->isNodeFederated($tableId, 'table');
		}
		return $viewId !== null && $this->federationService->isNodeFederated($viewId, 'view');
	}
}
