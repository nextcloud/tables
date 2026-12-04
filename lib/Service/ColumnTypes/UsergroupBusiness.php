<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\CircleHelper;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class UsergroupBusiness extends SuperBusiness {

	public function __construct(
		protected LoggerInterface $logger,
		protected CircleHelper $circleHelper,
		protected IUserManager $userManager,
		protected IGroupManager $groupManager,
	) {
		parent::__construct($logger);
	}

	/**
	 * @param mixed $value
	 * @param Column $column
	 * @param string $userId
	 * @param int $tableId
	 * @param int|null $rowId
	 *
	 * @throws BadRequestError
	 */
	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		if ($value === null) {
			return;
		}

		if (is_string($value)) {
			$value = json_decode($value, true);
		}

		if (!is_array($value)) {
			throw new BadRequestError('Invalid value for usergroup column');
		}

		foreach ($value as $userGroupEntry) {
			if (!isset($userGroupEntry['id']) || !is_string($userGroupEntry['id'])) {
				throw new BadRequestError('Invalid value for usergroup id');
			}
			if (!isset($userGroupEntry['type']) || !in_array($userGroupEntry['type'], UsergroupType::ALL, true)) {
				throw new BadRequestError('Invalid usergroup type');
			}
			if ($userGroupEntry['type'] === UsergroupType::USER) {
				if (!$this->userManager->get($userGroupEntry['id'])) {
					throw new BadRequestError('User not found');
				}
			}
			if ($userGroupEntry['type'] === UsergroupType::GROUP) {
				if (!$this->groupManager->get($userGroupEntry['id'])) {
					throw new BadRequestError('Group not found');
				}
			}
			if ($userGroupEntry['type'] === UsergroupType::CIRCLE) {
				if (!$this->circleHelper->circleExists($userGroupEntry['id'], $userId)) {
					throw new BadRequestError('Circle not found');
				}
			}
		}
	}

	/**
	 * Parse frontend value (array) and transform for using it in the database (array)
	 * Uses json encode just because wrapping methods currently all assume that
	 *
	 * Used when inserting from API to the database
	 *
	 * Why not use Mapper::parseValueIncoming
	 *
	 * @param mixed $value (array|string|null)
	 * @param Column $column
	 *
	 * @return false|string
	 */
	public function parseValue($value, Column $column): string|false {
		if ($value === null) {
			return json_encode([]);
		}

		return json_encode($value);
	}

	/**
	 * Exported usergroup cells contain comma-separated IDs without their type.
	 * Resolve those IDs back to typed entries while keeping the structured JSON
	 * format accepted.
	 *
	 * @param mixed $value
	 * @param Column $column
	 * @return false|string
	 */
	public function parseDisplayValue($value, Column $column): string|false {
		if (!is_string($value)) {
			return $this->parseValue($value, $column);
		}

		$decodedValue = json_decode($value, true);
		if (is_array($decodedValue)) {
			return json_encode($decodedValue);
		}

		$entries = [];
		foreach (array_map('trim', explode(',', $value)) as $id) {
			if ($id === '') {
				continue;
			}

			$type = $this->resolveDisplayValueType($id, $column);
			if ($type === null) {
				return false;
			}
			$entries[] = ['id' => $id, 'type' => $type];
		}

		return json_encode($entries);
	}

	public function canBeParsedDisplayValue($value, Column $column): bool {
		if (!is_string($value)) {
			return $this->canBeParsed($value, $column);
		}

		$decodedValue = json_decode($value, true);
		if (is_array($decodedValue)) {
			return $this->canBeParsed($decodedValue, $column);
		}

		return $this->parseDisplayValue($value, $column) !== false;
	}

	private function resolveDisplayValueType(string $id, Column $column): ?int {
		if ($column->getUsergroupSelectUsers() && $this->userManager->get($id)) {
			return UsergroupType::USER;
		}
		if ($column->getUsergroupSelectGroups() && $this->groupManager->get($id)) {
			return UsergroupType::GROUP;
		}
		if ($column->getUsergroupSelectTeams()) {
			return UsergroupType::CIRCLE;
		}

		return null;
	}

	/**
	 * @param mixed $value parsable is json encoded array{id: string, type: int}
	 * @param Column $column
	 * @return bool
	 */
	public function canBeParsed($value, Column $column): bool {
		if ($value === null) {
			return true;
		}

		if (is_string($value)) {
			$value = json_decode($value, true);
		}

		foreach ($value as $v) {
			if ((array_key_exists('id', $v) && !is_string($v['id'])) && (array_key_exists('type', $v) && !is_int($v['type']))) {
				return false;
			}
		}

		return true;
	}
}
