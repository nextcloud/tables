<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use InvalidArgumentException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Context;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\ContextNodeInputSet;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesContext from ResponseDefinitions
 * @psalm-import-type TablesTable from ResponseDefinitions
 * @psalm-import-type TablesMenuSchemeItem from ResponseDefinitions
 * @psalm-import-type TablesSchemePage from ResponseDefinitions
 */

class ContextController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ContextService $contextService,
		private readonly TableService $tableService,
		private readonly IDBConnection $db,
		private readonly ColumnService $columnService,
		private readonly ViewService $viewService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Get all contexts available to the requesting person
	 *
	 * Return an empty array if no contexts were found
	 *
	 * @return DataResponse<Http::STATUS_OK, list<TablesContext>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: reporting in available contexts
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		try {
			$contexts = $this->contextService->findAll($this->userId);
			return new DataResponse($this->contextsToArray($contexts));
		} catch (InternalError|Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get information about the requests context
	 *
	 * @param int $contextId ID of the context
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: returning the full context information
	 * 404: context not found or not available anymore
	 *
	 */
	#[NoAdminRequired]
	public function show(int $contextId): DataResponse {
		try {
			$context = $this->contextService->findById($contextId, $this->userId);
			return new DataResponse($context->jsonSerialize());
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError|Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Create a new context and return it
	 *
	 * @param string $name Name of the context
	 * @param string $iconName Material design icon name of the context
	 * @param string $description Descriptive text of the context
	 * @psalm-param list<array{id: int, type: int, permissions?: int}> $nodes optional nodes to be connected to this context. Each table or view must be listed only once. Permissions are a bitmask of read (1), create (2), update (4), delete (8) and manage (16) that includes read.
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: returning the full context information
	 * 400: invalid parameters were supplied
	 * 403: lacking permissions on a resource
	 */
	#[NoAdminRequired]
	public function create(string $name, string $iconName, string $description = '', array $nodes = []): DataResponse {
		try {
			if (!IconHelper::isValid($iconName)) {
				return new DataResponse(['message' => 'Invalid icon name'], Http::STATUS_BAD_REQUEST);
			}
			try {
				$nodeInputs = ContextNodeInputSet::createFromInputArray($nodes);
			} catch (InvalidArgumentException $e) {
				return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
			return new DataResponse($this->contextService->create(
				$name,
				$iconName,
				$description,
				$nodeInputs->jsonSerialize(),
				$this->userId,
				0,
			)->jsonSerialize());
		} catch (Exception $e) {
			return $this->handleError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InvalidArgumentException $e) {
			return $this->handleError(new InternalError($e->getMessage(), $e->getCode(), $e));
		}
	}

	/**
	 * [api v2] Update an existing context and return it
	 *
	 * @param int $contextId ID of the context
	 * @param ?string $name provide this parameter to set a new name
	 * @param ?string $iconName provide this parameter to set a new icon
	 * @param ?string $description provide this parameter to set a new description
	 * @param ?list<array{id: int, type: int, permissions?: int, order?: int}> $nodes provide this parameter to set a new list of nodes. Each table or view must be listed only once. When permissions are omitted, a node that is added gets read permissions and a node that is already in the context keeps its permissions. Permissions are a bitmask of read (1), create (2), update (4), delete (8) and manage (16) that includes read.
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: returning the full context information
	 * 400: bad request
	 * 403: No permissions
	 * 404: Not found
	 *
	 * @CanManageContext
	 */
	#[NoAdminRequired]
	public function update(int $contextId, ?string $name, ?string $iconName, ?string $description, ?array $nodes): DataResponse {
		try {
			if ($iconName !== null && !IconHelper::isValid($iconName)) {
				return new DataResponse(['message' => 'Invalid icon name'], Http::STATUS_BAD_REQUEST);
			}
			try {
				$nodeInputs = $nodes !== null ? ContextNodeInputSet::createFromInputArray($nodes) : null;
			} catch (InvalidArgumentException $e) {
				return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
			return new DataResponse($this->contextService->update(
				$contextId,
				$this->userId,
				$name,
				$iconName,
				$description,
				$nodeInputs?->jsonSerialize(),
			)->jsonSerialize());
		} catch (Exception|MultipleObjectsReturnedException $e) {
			return $this->handleError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage(), $e->getCode(), $e));
		}
	}

	/**
	 * [api v2] Delete an existing context and return it
	 *
	 * @param int $contextId ID of the context
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: returning the full context information
	 * 403: No permissions
	 * 404: Not found
	 *
	 * @CanManageContext
	 */
	#[NoAdminRequired]
	public function destroy(int $contextId): DataResponse {
		try {
			return new DataResponse($this->contextService->delete($contextId, $this->userId)->jsonSerialize());
		} catch (Exception $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}

	/**
	 * [api v2] Transfer the ownership of a context and return it
	 *
	 * @param int $contextId ID of the context
	 * @param string $newOwnerId ID of the new owner
	 * @param int $newOwnerType any Application::OWNER_TYPE_* constant
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: Ownership transferred
	 * 400: Invalid request
	 * 403: No permissions
	 * 404: Not found
	 *
	 * @CanManageContext
	 *
	 * @psalm-param int<0, max> $contextId
	 * @psalm-param int<0, 0> $newOwnerType
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_OWNER, typeParam: 'context', idParam: 'contextId')]
	public function transfer(int $contextId, string $newOwnerId, int $newOwnerType = 0): DataResponse {
		try {
			return new DataResponse($this->contextService->transfer($contextId, $newOwnerId, $newOwnerType)->jsonSerialize());
		} catch (Exception|MultipleObjectsReturnedException $e) {
			return $this->handleError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage(), $e->getCode(), $e));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
	}

	/**
	 * [api v2] Update the order on a page of a context
	 *
	 * @param int $contextId ID of the context
	 * @param int $pageId ID of the page
	 * @param array{id: int, order: int} $content content items with it and order values
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesContext, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * @CanManageContext
	 *
	 * 200: content updated successfully
	 * 400: Invalid request
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	public function updateContentOrder(int $contextId, int $pageId, array $content): DataResponse {
		try {
			$context = $this->contextService->findById($contextId, $this->userId);
		} catch (Exception|InternalError $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
		if (!isset($context->getPages()[$pageId])) {
			return $this->handleBadRequestError(new BadRequestError('Page not found in given Context'));
		}

		return new DataResponse($this->contextService->updateContentOrder($pageId, $content));
	}

	/**
	 * [api v2] Export the scheme of a context
	 *
	 * @param int $contextId ID of the context
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * @CanManageContext
	 *
	 * 200: returning the scheme of the context
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, typeParam: 'context', idParam: 'contextId')]
	public function exportScheme(int $contextId): DataResponse {
		try {
			$contextScheme = $this->contextService->getScheme($contextId, $this->userId);
			return new DataResponse($contextScheme->jsonSerialize());
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception|\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Preview the changes that would be applied to a context scheme
	 *
	 * When the scheme carries a `menu` with items, the changes hold `menu` with the current
	 * menu under `from`, the items an import would save under `to` and the items it would
	 * skip, with the reason, under `skipped`. `withCurrentNodes` holds `to` and `skipped`
	 * for an import that keeps the current tables and views of the context.
	 *
	 * @param int $contextId ID of the context
	 * @psalm-param TablesContext $updateScheme New scheme of the context
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * @CanManageContext
	 *
	 * 200: returning the changes that would be applied to the context scheme
	 * 400: Bad request
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, typeParam: 'context', idParam: 'contextId')]
	public function previewSchemeChanges(int $contextId, array $updateScheme): DataResponse {
		try {
			$changes = $this->contextService->compareSchemeChanges($contextId, $updateScheme, $this->userId);
			return new DataResponse($changes);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (Exception|InternalError|\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Import the scheme of a context
	 *
	 * @param int $contextId ID of the context
	 * @param string $name Title of the context
	 * @param string $iconName Identifier of the context icon
	 * @param string $description Description of the context
	 * @param list<array{node_type: int, node_uuid: string, permissions: int}> $nodes Ordered meta data of the related nodes
	 * @psalm-param array{addTables: list<TablesTable>, modifyTables: list<TablesTable>} $tables Tables to be added or modified
	 * @param list<TablesMenuSchemeItem>|null $menu Menu of the scheme, replacing the menu of the context: pages by slug, where a page of `pages` goes before a page of the context with that slug, or a page the import adds by `#<position>` among `pages`, tables and views by uuid, the group of an item by its position in the list; items that cannot be used here are skipped. Left out, the menu stays as it is
	 * @param list<TablesSchemePage>|null $pages Pages of the scheme: the start page updates the start page, a grid page the page with its slug or it is added, and its widgets replace the widgets of that page; a widget names its table or view by `targetType` and `targetUuid` in its `source`, and is kept without one when that table or view is not a resource of the application. At most 50 pages are imported; pages and widgets that cannot be used here are skipped. Left out, the pages stay as they are
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: context updated successfully, with the menu items the import skipped, and the reason, under `menuSkipped`
	 * 400: Bad request, or a menu that keeps items but none that opens the start page
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, typeParam: 'context', idParam: 'contextId')]
	public function importScheme(int $contextId, string $name, string $iconName, string $description, array $nodes, array $tables, ?array $menu = null, ?array $pages = null): DataResponse {
		if ($pages !== null && !ContextService::areSchemePages($pages)) {
			return $this->handleBadRequestError(new BadRequestError('The pages of a scheme must be objects.'));
		}
		try {
			$this->db->beginTransaction();
			['context' => $context, 'menuSkipped' => $menuSkipped] = $this->contextService->importScheme($contextId, $name, $iconName, $description, $nodes, $tables, $this->userId, $menu, $pages);
			$this->db->commit();
			return new DataResponse($context->jsonSerialize() + ['menuSkipped' => $menuSkipped]);
		} catch (BadRequestError $e) {
			$this->db->rollBack();
			return $this->handleBadRequestError($e);
		} catch (\InvalidArgumentException $e) {
			$this->db->rollBack();
			return $this->handleBadRequestError(new BadRequestError($e->getMessage(), $e->getCode(), $e));
		} catch (Exception|MultipleObjectsReturnedException|InternalError $e) {
			$this->db->rollBack();
			return $this->handleError($e);
		} catch (PermissionError $e) {
			$this->db->rollBack();
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			$this->db->rollBack();
			return $this->handleNotFoundError($e);
		} catch (DoesNotExistException $e) {
			$this->db->rollBack();
			return $this->handleNotFoundError(new NotFoundError($e->getMessage(), $e->getCode(), $e));
		}
	}

	/**
	 * @param Context[] $contexts
	 * @return array
	 */
	protected function contextsToArray(array $contexts): array {
		$result = [];
		foreach ($contexts as $context) {
			$result[] = $context->jsonSerialize();
		}
		return $result;
	}
}
