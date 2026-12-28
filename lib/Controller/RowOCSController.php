<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Helper\ConversionHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Model\RowShape;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowObjectXmlShaper;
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
 * @psalm-import-type TablesRowValidationError from ResponseDefinitions
 * @psalm-import-type TablesRowInputValue from ResponseDefinitions
 * @psalm-import-type TablesRowSelfInput from ResponseDefinitions
 * @psalm-import-type TablesRowCellInput from ResponseDefinitions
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
		private readonly RowObjectXmlShaper $rowObjectXmlShaper,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Create a new row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to create a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param string|array<string, TablesRowInputValue|TablesRowSelfInput|null> $data The values of the row: keyed by column id, or with shape "object" keyed by technical name, as the object shape reads a row: a relation as the row id or the label of its target, where labels are checked before row ids and the first row with a matching label wins, so an integer is always a row id and a numeric string is tried as a label first, and an empty string clears it; a datetime as ISO 8601 to the minute, in the instance timezone when it has no offset (as it is read, or as YYYY-MM-DD HH:MM) and converted to it when it has one; a text as a string; a number with at most the decimals of its column (none when it sets none), stars as a whole number from 0 to 5 and progress from 0 to 100; a link as {title, url, providerId}, with the URL as title when it has none or an empty one, or as an http or https URL, with a provider the column allows (a column that allows none takes the provider "url"); an @self block is ignored
	 * @param 'cells'|'object'|null $shape The shape of the data and of the returned row, defaults to "cells". With "object", send the data as a JSON body or as a JSON string in the data field of form data: other form fields carry only strings, which the object shape refuses for the option ids of a multiple selection and for usergroup types, and tries as a label first for a relation. In an XML response a row in the object shape has an element per column, see the shape of getRow
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: Invalid request parameters or an unknown shape (nothing is written then), or with shape "object" the values that cannot be stored, per technical name; in XML errors has an element per technical name, by the rules of the object shape
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_CREATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function createRow(string $nodeCollection, int $nodeId, mixed $data, ?string $shape = null): DataResponse {
		try {
			$rowShape = RowShape::fromRequest($shape);
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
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

		if ($rowShape === RowShape::Object) {
			try {
				$newRowData = new RowObjectInput($data);
			} catch (\InvalidArgumentException $e) {
				return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
			}
		} else {
			$newRowData = new RowDataInput();
			foreach ($data as $key => $value) {
				$newRowData->add((int)$key, $value);
			}
		}

		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->createRow($table, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->createRow($view, $data) + ['uuid' => null]);
			}
			$response = new DataResponse($this->shapeRow($this->rowService->create($tableId, $viewId, $newRowData), $rowShape));
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
		} catch (RowValidationError $e) {
			return $this->rowValidationError($e);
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
	 * @param 'cells'|'object'|null $shape The shape of the returned rows, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name. A row without a value reads as the column default, as the filters count it, and without a default as null, or as an empty list for multiple selections and usergroup columns (a date or time default such as today is applied when a row is created and is no value). Datetimes as ISO 8601 without an offset (YYYY-MM-DDTHH:MM:SS), the wall-clock time as stored, which a datetime filter accepts as it is; links as {title, url, providerId}, a plain URL stored by older versions as a link to that URL; relations as the row id of the target row (null when it no longer exists): a relation column always holds one row and reads as one row id, relations to several rows will be a column type of their own, so an existing column never changes its shape; checkboxes as true or false; selections as the id of their option, multiple selections as a list of option ids and usergroup columns as a list of users, groups and teams; and the metadata in @self, with its times in UTC. In XML a row is an element holding <self/>, with the metadata as attributes and an attribute without a value left out, and an element per column named by its technical name; a name that is not an ASCII XML name (a letter or _, then letters, digits, _, . or -), or is element or self, becomes <element name="...">, which holds the value in <value> unless it is a list or an object, so there a scalar and an object with only a value property look the same (no column type gives such an object). null is an empty element with nil="true", unprefixed because xsi:nil would need a namespace declaration; an empty string or list is an empty element without it. Booleans are true and false, a list has an <element> per item and an object a child element per property, by the same rules. Text and names in XML hold only characters XML 1.0 allows: a control character such as a vertical tab (U+000B), or invalid UTF-8, reads as U+FFFD there, so writing such a value back stores U+FFFD; the stored value is not changed by reading it, and JSON returns it as it is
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
				$rowShape = RowShape::fromRequest($shape);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}

			$found = $this->rowService->findPage($query, $tableId, $viewId, $this->userId);
			$response = new DataResponse([
				'results' => $rowShape === RowShape::Object
					? $this->rowObjectSerializer->serializeAll(array_values($found['rows']))
					: array_values(array_map(static fn ($row) => $row->jsonSerialize(), $found['rows'])),
				'total' => $found['total'],
				'limit' => $query->limit,
				'page' => $query->getPage(),
				'pages' => max(1, (int)ceil($found['total'] / $query->limit)),
			]);
			return $rowShape === RowShape::Object
				? $this->inResponseFormat($response, fn (array $page): array => ['results' => $this->rowObjectXmlShaper->shapeRows($page['results'])] + $page)
				: $response;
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
	 * @param 'cells'|'object'|null $shape The shape of the returned row, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name. A row without a value reads as the column default, as the filters count it, and without a default as null, or as an empty list for multiple selections and usergroup columns (a date or time default such as today is applied when a row is created and is no value). Datetimes as ISO 8601 without an offset (YYYY-MM-DDTHH:MM:SS), the wall-clock time as stored, which a datetime filter accepts as it is; links as {title, url, providerId}, a plain URL stored by older versions as a link to that URL; relations as the row id of the target row (null when it no longer exists): a relation column always holds one row and reads as one row id, relations to several rows will be a column type of their own, so an existing column never changes its shape; checkboxes as true or false; selections as the id of their option, multiple selections as a list of option ids and usergroup columns as a list of users, groups and teams; and the metadata in @self, with its times in UTC. In XML a row is an element holding <self/>, with the metadata as attributes and an attribute without a value left out, and an element per column named by its technical name; a name that is not an ASCII XML name (a letter or _, then letters, digits, _, . or -), or is element or self, becomes <element name="...">, which holds the value in <value> unless it is a list or an object, so there a scalar and an object with only a value property look the same (no column type gives such an object). null is an empty element with nil="true", unprefixed because xsi:nil would need a namespace declaration; an empty string or list is an empty element without it. Booleans are true and false, a list has an <element> per item and an object a child element per property, by the same rules. Text and names in XML hold only characters XML 1.0 allows: a control character such as a vertical tab (U+000B), or invalid UTF-8, reads as U+FFFD there, so writing such a value back stores U+FFFD; the stored value is not changed by reading it, and JSON returns it as it is
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: An unknown shape, or the table or view is federated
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
				$rowShape = RowShape::fromRequest($shape);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Getting a single row is not supported for federated tables and views.');
			}
			$response = new DataResponse($this->shapeRow($this->rowService->findInNode($rowId, $tableId, $viewId, $this->userId), $rowShape));
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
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
	 * @param string|list<TablesRowCellInput>|array<string, TablesRowInputValue|TablesRowSelfInput|null> $data The values to change: a list of objects with a columnId and a value, or with shape "object" an object keyed by technical name, as the object shape reads a row: a relation as the row id or the label of its target, where labels are checked before row ids and the first row with a matching label wins, so an integer is always a row id and a numeric string is tried as a label first, and an empty string clears it; a datetime as ISO 8601 to the minute, in the instance timezone when it has no offset (as it is read, or as YYYY-MM-DD HH:MM) and converted to it when it has one; a text as a string; a number with at most the decimals of its column (none when it sets none), stars as a whole number from 0 to 5 and progress from 0 to 100; a link as {title, url, providerId}, with the URL as title when it has none or an empty one, or as an http or https URL, with a provider the column allows (a column that allows none takes the provider "url"). A value that is the one its cell is read as is left as it is, so a row can be written back as it was read; to keep a change made by someone else since the row was read, either send only the properties that change, or send the @self block as it was read: when its updatedAt is not the time the row was last changed, nothing is written and the response is 409. The id and uuid in @self are ignored
	 * @param 'cells'|'object'|null $shape The shape of the data and of the returned row, defaults to "cells". With "object", send the data as a JSON body or as a JSON string in the data field of form data: other form fields carry only strings, which the object shape refuses for the option ids of a multiple selection and for usergroup types, and tries as a label first for a relation. In an XML response a row in the object shape has an element per column, see the shape of getRow
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row updated
	 * 400: Invalid request parameters or an unknown shape (nothing is written then), or with shape "object" the values that cannot be stored, per technical name; in XML errors has an element per technical name, by the rules of the object shape
	 * 403: No permissions
	 * 404: Not found
	 * 409: With shape "object", the row was changed after the updatedAt given in @self
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function updateRow(string $nodeCollection, int $nodeId, int $rowId, mixed $data, ?string $shape = null): DataResponse {
		try {
			$rowShape = RowShape::fromRequest($shape);
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		if (!is_array($data)) {
			return $this->handleBadRequestError(new BadRequestError('Cannot update row: data input is invalid.'));
		}
		try {
			$values = $rowShape === RowShape::Object ? new RowObjectInput($data) : $data;
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->updateRow($table, $rowId, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->updateRow($view, $rowId, $data) + ['uuid' => null]);
			}
			$response = new DataResponse($this->shapeRow($this->rowService->updateSet($rowId, $viewId, $values, $this->userId, $tableId), $rowShape));
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
		} catch (ConflictError $e) {
			return $this->handleConflictError($e);
		} catch (RowValidationError $e) {
			return $this->rowValidationError($e);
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
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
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
	 * OCS answers in XML unless the format parameter or else the Accept header asks for JSON.
	 */
	private function isXmlResponse(): bool {
		return $this->request->getFormat() !== 'json';
	}

	/**
	 * @return TablesRow|TablesRowObject
	 * @throws InternalError
	 */
	private function shapeRow(Row2 $row, RowShape $rowShape): array {
		if ($rowShape === RowShape::Cells) {
			return $row->jsonSerialize();
		}
		return $this->rowObjectSerializer->serialize($row);
	}

	/**
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, TablesRowValidationError, array{}>
	 */
	private function rowValidationError(RowValidationError $e): DataResponse {
		return $this->inResponseFormat($this->handleRowValidationError($e), $this->rowObjectXmlShaper->shapeValidationError(...));
	}

	/**
	 * The response in the format OCS renders: for XML, its data, which is in the object
	 * shape, is replaced by the form RowObjectXmlShaper gives it. The declared data type of
	 * the response describes the JSON form, so it does not describe the data then.
	 *
	 * @template TResponse of DataResponse
	 * @param TResponse $response
	 * @param \Closure(mixed): array<array-key, mixed> $shapeForXml
	 * @return TResponse
	 */
	private function inResponseFormat(DataResponse $response, \Closure $shapeForXml): DataResponse {
		if ($this->isXmlResponse()) {
			$response->setData($shapeForXml($response->getData()));
		}
		return $response;
	}

	/**
	 * @throws BadRequestError when a federated table or view is written in the object shape
	 */
	private function refuseObjectShapeOnFederation(RowShape $rowShape): void {
		if ($rowShape === RowShape::Object) {
			throw new BadRequestError('The object shape is not supported for federated tables and views.');
		}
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
