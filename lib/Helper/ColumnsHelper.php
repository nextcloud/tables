<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Service\ColumnTypes\IColumnTypeBusiness;
use OCP\Server;

class ColumnsHelper {

	public array $columns = [
		Column::TYPE_TEXT,
		Column::TYPE_NUMBER,
		Column::TYPE_DATETIME,
		Column::TYPE_SELECTION,
		Column::TYPE_USERGROUP,
		Column::TYPE_RELATION,
	];

	/**
	 * @var array<string, IColumnTypeBusiness>
	 */
	private array $columnBusinesses = [];

	public function __construct(
		private readonly UserHelper $userHelper,
		private readonly CircleHelper $circleHelper,
	) {
	}

	private const USER_INDEPENDENT_PLACEHOLDERS = [
		'checked', 'unchecked',
		'stars-0', 'stars-1', 'stars-2', 'stars-3', 'stars-4', 'stars-5',
		'datetime-date-today', 'datetime-date-start-of-year', 'datetime-date-start-of-month', 'datetime-date-start-of-week',
		'datetime-time-now', 'datetime-now', 'datetime-exact-date', 'datetime-days-ahead', 'datetime-days-ago',
	];

	/**
	 * Whether resolveSearchValue() may resolve the value differently per user.
	 * Unknown placeholders count as user dependent, so new ones are evaluated per user until listed here.
	 */
	public function isUserDependentPlaceholder(string $value): bool {
		if (!str_starts_with($value, '@')
			|| str_starts_with($value, '@selection-id-')
			|| str_starts_with($value, '@relation-id-')) {
			return false;
		}
		$name = ltrim(explode(':', $value, 2)[0], '@');
		return !in_array($name, self::USER_INDEPENDENT_PLACEHOLDERS, true);
	}

	public static function areFilterValuesValid(array $groups): bool {
		foreach ($groups as $group) {
			foreach ($group as $filter) {
				$value = $filter['value'];
				$columnId = $filter['columnId'];
				if (is_array($value) && ($columnId < 0 || $filter['operator'] !== FilterOperator::CONTAINS_ITEM->value)) {
					return false;
				}

				if (!in_array($columnId, [Column::TYPE_META_CREATED_AT, Column::TYPE_META_UPDATED_AT], true)) {
					continue;
				}
				$date = (string)$value;
				if (str_starts_with($date, '@datetime-')) {
					$date = self::resolveDatePlaceholder($date);
				}
				if (date_create_immutable($date) === false) {
					return false;
				}
			}
		}
		return true;
	}

	public function resolveSearchValue(string $placeholder, string $userId, ?Column $column = null): string|array {
		if (str_starts_with($placeholder, '@selection-id-')) {
			return substr($placeholder, 14);
		}
		if (str_starts_with($placeholder, '@relation-id-')) {
			return substr($placeholder, 13);
		}

		switch (ltrim(explode(':', $placeholder, 2)[0], '@')) {
			case 'me':
				if ($column?->getType() !== Column::TYPE_USERGROUP) {
					return $userId;
				}

				$value = [UsergroupType::USER => $userId];
				if ($column?->getUsergroupSelectGroups()) {
					$value[UsergroupType::GROUP] = $this->userHelper->getGroupIdsForUser($userId);
				}

				if ($column?->getUsergroupSelectTeams()) {
					$value[UsergroupType::CIRCLE] = $this->circleHelper->getCircleIdsForUser($userId);
				}

				return $value;
			case 'my-name': return $this->userHelper->getUserDisplayName($userId);
			case 'checked': return 'true';
			case 'unchecked': return 'false';
			case 'stars-0': return '0';
			case 'stars-1': return '1';
			case 'stars-2': return '2';
			case 'stars-3': return '3';
			case 'stars-4': return '4';
			case 'stars-5': return '5';
			default: return self::resolveDatePlaceholder($placeholder);
		}
	}

	private static function resolveDatePlaceholder(string $placeholder): string {
		$placeholderParts = explode(':', $placeholder, 2);
		$additionalValue = $placeholderParts[1] ?? null;

		switch (ltrim($placeholderParts[0], '@')) {
			case 'datetime-date-today': return date('Y-m-d') ?: '';
			case 'datetime-date-start-of-year': return date('Y-01-01') ?: '';
			case 'datetime-date-start-of-month': return date('Y-m-01') ?: '';
			case 'datetime-date-start-of-week':
				$day = date('w');
				$result = date('Y-m-d', strtotime('-' . $day . ' days'));
				return  $result ?: '';
			case 'datetime-time-now': return date('H:i');
			case 'datetime-now': return date('Y-m-d H:i') ?: '';
			case 'datetime-exact-date': return $additionalValue ?? '';
			case 'datetime-days-ahead':
				$days = max(0, (int)$additionalValue);
				return date('Y-m-d', strtotime("+{$days} days")) ?: '';
			case 'datetime-days-ago':
				$days = max(0, (int)$additionalValue);
				return date('Y-m-d', strtotime("-{$days} days")) ?: '';
			default: return $placeholder;
		}
	}

	public function getColumnBusinessObject(Column $column): IColumnTypeBusiness {
		$cacheKey = implode(':', [$column->getType(), $column->getSubtype()]);
		if (isset($this->columnBusinesses[$cacheKey])) {
			return $this->columnBusinesses[$cacheKey];
		}

		$businessClassName = 'OCA\Tables\Service\ColumnTypes\\';
		$businessClassName .= ucfirst($column->getType()) . ucfirst($column->getSubtype()) . 'Business';
		/** @var IColumnTypeBusiness $columnBusiness */
		$columnBusiness = Server::get($businessClassName);

		return $this->columnBusinesses[$cacheKey] = $columnBusiness;
	}
}
