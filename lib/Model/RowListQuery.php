<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use InvalidArgumentException;
use OCA\Tables\Constants\FilterOperator;

/**
 * The query parameters of a rows listing, validated but not yet resolved against the
 * columns of a table or view. Fields are still the names the client used.
 */
final class RowListQuery {
	public const DEFAULT_LIMIT = 25;
	public const MAX_LIMIT = 500;
	// every sort field joins a cell table, and MySQL and MariaDB join at most 61 tables
	public const MAX_SORT_FIELDS = 10;

	/**
	 * @param list<array{field: string, mode: 'ASC'|'DESC'}> $sort
	 * @param list<string>|null $fields
	 * @param list<array{field: string, operator: ?FilterOperator, value: string}> $filters
	 */
	public function __construct(
		public readonly int $limit,
		public readonly int $offset,
		public readonly array $sort,
		public readonly ?string $search,
		public readonly ?array $fields,
		public readonly array $filters,
	) {
	}

	/**
	 * The page the offset falls in, so an offset that is not a multiple of the limit
	 * reports the page its first row is on.
	 */
	public function getPage(): int {
		return intdiv($this->offset, $this->limit) + 1;
	}

	/**
	 * @throws InvalidArgumentException
	 */
	public static function createFromRequest(
		?string $page,
		?string $offset,
		?string $limit,
		?string $sort,
		?string $search,
		?string $fields,
		mixed $filter,
	): self {
		if ($page !== null && $offset !== null) {
			throw new InvalidArgumentException('Use either page or offset, not both.');
		}
		$parsedLimit = $limit === null ? self::DEFAULT_LIMIT : min(self::parseInteger('limit', $limit, 1, true), self::MAX_LIMIT);
		$parsedOffset = $offset === null ? 0 : self::parseInteger('offset', $offset, 0);
		if ($page !== null) {
			$parsedPage = self::parseInteger('page', $page, 1);
			if ($parsedPage - 1 > intdiv(PHP_INT_MAX, $parsedLimit)) {
				throw new InvalidArgumentException('page is too large.');
			}
			$parsedOffset = ($parsedPage - 1) * $parsedLimit;
		}

		$trimmedSearch = $search === null ? '' : trim($search);

		return new self(
			$parsedLimit,
			$parsedOffset,
			$sort === null ? [] : self::parseSort($sort),
			$trimmedSearch === '' ? null : $trimmedSearch,
			$fields === null ? null : self::parseList('fields', $fields),
			$filter === null ? [] : self::parseFilters($filter),
		);
	}

	/**
	 * @throws InvalidArgumentException
	 */
	/**
	 * A whole number of digits, leading zeros allowed. A number beyond the integer range is
	 * PHP_INT_MAX when it may be lowered afterwards, as the limit is, and a 400 otherwise.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function parseInteger(string $name, string $value, int $minimum, bool $mayBeLowered = false): int {
		if (preg_match('/^\d+\z/', $value) !== 1) {
			throw new InvalidArgumentException(sprintf('%s must be an integer of at least %d.', $name, $minimum));
		}
		$parsed = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT);
		if ($parsed === false) {
			if ($mayBeLowered) {
				return PHP_INT_MAX;
			}
			throw new InvalidArgumentException(sprintf('%s is too large.', $name));
		}
		if ($parsed < $minimum) {
			throw new InvalidArgumentException(sprintf('%s must be an integer of at least %d.', $name, $minimum));
		}
		return $parsed;
	}

	/**
	 * @return list<array{field: string, mode: 'ASC'|'DESC'}>
	 * @throws InvalidArgumentException
	 */
	private static function parseSort(string $sort): array {
		$sortFields = self::parseList('sort', $sort);
		if (count($sortFields) > self::MAX_SORT_FIELDS) {
			throw new InvalidArgumentException(sprintf('sort can hold at most %d fields.', self::MAX_SORT_FIELDS));
		}
		$sortRules = [];
		foreach ($sortFields as $sortField) {
			$isDescending = str_starts_with($sortField, '-');
			$field = $isDescending ? substr($sortField, 1) : $sortField;
			if ($field === '') {
				throw new InvalidArgumentException('sort contains a minus without a field.');
			}
			$sortRules[] = ['field' => $field, 'mode' => $isDescending ? 'DESC' : 'ASC'];
		}
		return $sortRules;
	}

	/**
	 * @return list<string>
	 * @throws InvalidArgumentException
	 */
	private static function parseList(string $name, string $value): array {
		$items = array_map(trim(...), explode(',', $value));
		if (in_array('', $items, true)) {
			throw new InvalidArgumentException(sprintf('%s contains an empty entry.', $name));
		}
		return $items;
	}

	/**
	 * Accepts filter[field]=value and filter[field][operator]=value.
	 *
	 * @return list<array{field: string, operator: ?FilterOperator, value: string}>
	 * @throws InvalidArgumentException
	 */
	private static function parseFilters(mixed $filter): array {
		if (!is_array($filter)) {
			throw new InvalidArgumentException('filter must be given as filter[field] or filter[field][operator].');
		}
		$filters = [];
		foreach ($filter as $field => $condition) {
			$field = (string)$field;
			if (is_string($condition)) {
				$filters[] = ['field' => $field, 'operator' => null, 'value' => $condition];
				continue;
			}
			if (!is_array($condition) || $condition === []) {
				throw new InvalidArgumentException(sprintf('The filter on %s has no value.', $field));
			}
			foreach ($condition as $operatorName => $value) {
				$operator = FilterOperator::tryFrom((string)$operatorName);
				if ($operator === null) {
					throw new InvalidArgumentException(sprintf('%s is not a filter operator.', $operatorName));
				}
				if (!is_string($value)) {
					throw new InvalidArgumentException(sprintf('The filter on %s has an invalid value.', $field));
				}
				$filters[] = ['field' => $field, 'operator' => $operator, 'value' => $value];
			}
		}
		return $filters;
	}
}
