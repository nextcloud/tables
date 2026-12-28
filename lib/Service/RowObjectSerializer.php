<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowCellUsergroupMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\ResponseDefinitions;
use OCP\DB\Exception;
use Psr\Log\LoggerInterface;

/**
 * Turns rows into the object shape of api/2: one property per column the row is read
 * with, keyed by its technical name, and the metadata in `@self`. A row without a value
 * for a column reads as the column default, as the filters count it, and without a
 * default as null, or an empty list for a multiple selection or a usergroup column. A row
 * that was read can be written back unchanged: a value that is the one its cell is read as
 * is neither validated nor written again, also when it could no longer be stored as it is,
 * such as a cell that refers to a user, group or selection option that no longer exists, a
 * datetime stored in an unknown format or with seconds, a value outside the column's
 * current limits or a relation outside its target view. A changed value is converted and
 * validated, and refused for a column that is read-only in the view. A relation to a row
 * that no longer exists reads as null, so writing it back clears a writable relation and
 * leaves a read-only or mandatory one as it is.
 *
 * @psalm-import-type TablesRowObject from ResponseDefinitions
 * @psalm-import-type TablesRowSelf from ResponseDefinitions
 */
class RowObjectSerializer {
	private const STORED_DATETIME_FORMATS = ['Y-m-d H:i:s', 'Y-m-d H:i'];
	/** a datetime as the object shape writes it: ISO 8601 without an offset */
	private const PLAIN_DATETIME_FORMATS = ['Y-m-d\\TH:i:s', 'Y-m-d\\TH:i'];

	/** @var list<string> the stored datetimes of the current call that have an unknown format */
	private array $unknownDatetimes = [];

	public function __construct(
		private readonly RowSleeveMapper $rowSleeveMapper,
		private readonly RowCellUsergroupMapper $usergroupMapper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return TablesRowObject
	 * @throws InternalError
	 */
	public function serialize(Row2 $row): array {
		return $this->serializeAll([$row])[0];
	}

	/**
	 * @param Row2[] $rows
	 * @return list<TablesRowObject>
	 * @throws InternalError
	 */
	public function serializeAll(array $rows): array {
		$this->takeUnknownDatetimes();
		$relationTargets = $this->loadRelationTargets($rows);

		$objects = [];
		foreach ($rows as $row) {
			$dataByAlias = $row->getDataByAlias();
			$values = [];
			foreach ($row->getColumnsByAlias() as $alias => $column) {
				$values[$alias] = $this->value($column, $dataByAlias[$alias]['value'] ?? null, $relationTargets);
			}
			// the union keeps @self when a column has the same key
			$objects[] = ['@self' => $this->self($row)] + $values;
		}

		$unknownDatetimes = $this->takeUnknownDatetimes();
		if ($unknownDatetimes !== []) {
			$this->logger->warning('Stored datetimes have an unknown format', [
				'count' => count($unknownDatetimes),
				'example' => $unknownDatetimes[0],
			]);
		}
		return $objects;
	}

	/**
	 * The value one stored cell is read as, in the object shape.
	 *
	 * @param array<int, true> $relationTargets from findRelationTargets(), for a relation cell
	 */
	public function readValue(Column $column, mixed $stored, array $relationTargets): mixed {
		$value = $this->value($column, $stored, $relationTargets);
		$this->takeUnknownDatetimes();
		return $value;
	}

	/**
	 * @return list<string> the stored datetimes with an unknown format collected since the last call
	 */
	private function takeUnknownDatetimes(): array {
		$unknownDatetimes = $this->unknownDatetimes;
		$this->unknownDatetimes = [];
		return $unknownDatetimes;
	}

	/**
	 * The metadata: the row id as id, the uuid of the row (null while it has none), and the
	 * times in UTC as they are stored, so that they can be used as they are, offset included,
	 * in the createdAt and updatedAt filters of the listing; in a query string the + of the
	 * offset is written as %2B.
	 *
	 * @return TablesRowSelf
	 */
	private function self(Row2 $row): array {
		return [
			'id' => (int)$row->getId(),
			'uuid' => $row->getUuid(),
			'tableId' => (int)$row->getTableId(),
			'createdBy' => $row->getCreatedBy(),
			'createdAt' => $this->utcDatetime($row->getCreatedAt()),
			'updatedBy' => $row->getLastEditBy(),
			'updatedAt' => $this->utcDatetime($row->getLastEditAt()),
		];
	}

	/**
	 * @param array<int, true> $relationTargets the existing target row ids, as keys
	 */
	private function value(Column $column, mixed $value, array $relationTargets): mixed {
		if ($this->isCheckbox($column)) {
			return $this->check($value === null || $value === '' ? $column->getSelectionDefault() : $value);
		}
		$value ??= $this->defaultValue($column);
		if ($this->isList($column) && ($value === null || $value === '' || $value === [])) {
			return [];
		}
		if ($value === null || $value === '') {
			return null;
		}
		return match (true) {
			self::isDatetimeColumn($column) => $this->plainDatetime((string)$value) ?? $value,
			$column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK => $this->link($value),
			$column->getType() === Column::TYPE_RELATION => $this->relation((int)$value, $relationTargets),
			$column->getType() === Column::TYPE_SELECTION && ($column->getSubtype() ?? '') === '' => $this->selection($value),
			default => $value,
		};
	}

	/**
	 * The column default as a stored value, or null for a column without one. A datetime
	 * default (today, now) is applied when a row is created, so a row without a value
	 * has none; a relation has no default.
	 */
	private function defaultValue(Column $column): mixed {
		return match ($column->getType()) {
			Column::TYPE_TEXT => $column->getTextDefault(),
			Column::TYPE_NUMBER => $this->numberDefault($column),
			Column::TYPE_SELECTION => $this->selectionDefault($column),
			Column::TYPE_USERGROUP => array_map(
				fn (array $entry): array => $this->usergroupMapper->formatRowData($column, ['value' => (string)($entry['id'] ?? ''), 'value_type' => (int)($entry['type'] ?? 0)]),
				array_values(array_filter($column->getUsergroupDefaultArray(), is_array(...))),
			),
			default => null,
		};
	}

	/**
	 * The number default with the decimals of the column, as a stored number reads.
	 */
	private function numberDefault(Column $column): int|float|null {
		$default = $column->getNumberDefault();
		if ($default === null) {
			return null;
		}
		$decimals = $column->getNumberDecimals() ?? 0;
		return $decimals === 0 ? (int)$default : round($default, $decimals);
	}

	/**
	 * A single selection default is an option id, as a number or JSON text, a multiple
	 * selection default a JSON list of option ids; a column without a default stores an
	 * empty text or the text null.
	 */
	private function selectionDefault(Column $column): mixed {
		$default = $column->getSelectionDefault();
		if ($default === null || $default === '' || $default === 'null') {
			return null;
		}
		$decoded = json_decode($default, true);
		if ($column->getSubtype() !== Column::SUBTYPE_MULTI) {
			return $decoded ?? $default;
		}
		$optionIds = $decoded;
		return is_array($optionIds) ? array_values(array_map(intval(...), array_filter($optionIds, is_numeric(...)))) : null;
	}

	/**
	 * A multiple selection or a usergroup column, which holds a list of values.
	 */
	private function isList(Column $column): bool {
		return $column->getType() === Column::TYPE_USERGROUP
			|| ($column->getType() === Column::TYPE_SELECTION && in_array($column->getSubtype(), [Column::SUBTYPE_MULTI, Column::SUBTYPE_SELECTION_MULTI], true));
	}

	private function isCheckbox(Column $column): bool {
		return $column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK;
	}

	/**
	 * A checkbox as a boolean: checked for true and for the stored text "true", as the
	 * table view of the app reads it; any other stored value is unchecked.
	 */
	private function check(mixed $value): bool {
		return $value === true || $value === 'true';
	}

	/**
	 * A single selection as the id of its option; null for a stored value that is not an
	 * option id.
	 */
	private function selection(mixed $value): ?int {
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
			return (int)$value;
		}
		return null;
	}

	/**
	 * The row id of the target row; null when the target row no longer exists.
	 *
	 * @param array<int, true> $relationTargets
	 */
	private function relation(int $targetRowId, array $relationTargets): ?int {
		return isset($relationTargets[$targetRowId]) ? $targetRowId : null;
	}

	/**
	 * A datetime column without a subtype, which holds a date and a time.
	 */
	public static function isDatetimeColumn(Column $column): bool {
		return $column->getType() === Column::TYPE_DATETIME
			&& !in_array($column->getSubtype(), [Column::SUBTYPE_DATETIME_DATE, Column::SUBTYPE_DATETIME_TIME], true);
	}

	/**
	 * Whether the value is a date and time as the object shape writes the cells of a
	 * datetime column: ISO 8601 without an offset, as YYYY-MM-DDTHH:MM:SS or YYYY-MM-DDTHH:MM.
	 */
	public static function isPlainDatetime(string $value): bool {
		foreach (self::PLAIN_DATETIME_FORMATS as $format) {
			$dateTime = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
			if ($dateTime !== false && $dateTime->format($format) === $value) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A stored datetime as ISO 8601 without an offset: a datetime cell holds a wall-clock
	 * time without a zone, which every user sees as the same time.
	 */
	private function plainDatetime(string $stored): ?string {
		$dateTime = $this->parseStoredDatetime($stored, new DateTimeZone('UTC'));
		return $dateTime?->format(self::PLAIN_DATETIME_FORMATS[0]);
	}

	/**
	 * A stored time of the metadata, which is in UTC, as ISO 8601 with its offset.
	 */
	private function utcDatetime(?string $stored): ?string {
		if ($stored === null || $stored === '') {
			return null;
		}
		return $this->parseStoredDatetime($stored, new DateTimeZone('UTC'))?->format(DateTimeInterface::ATOM);
	}

	private function parseStoredDatetime(string $stored, DateTimeZone $timezone): ?DateTimeImmutable {
		foreach (self::STORED_DATETIME_FORMATS as $format) {
			$dateTime = DateTimeImmutable::createFromFormat('!' . $format, $stored, $timezone);
			if ($dateTime !== false) {
				return $dateTime;
			}
		}
		$this->unknownDatetimes[] = $stored;
		return null;
	}

	/**
	 * The stored link as {title, url, providerId}. A value that is not JSON is a plain URL,
	 * as older versions stored links, and reads as a link to that URL.
	 */
	private function link(mixed $value): ?array {
		if (!is_string($value)) {
			return null;
		}
		$link = json_decode($value, true);
		if (!is_array($link)) {
			return ['title' => $value, 'url' => $value, 'providerId' => 'url'];
		}
		if (!isset($link['value'])) {
			return null;
		}
		return [
			'title' => (string)($link['title'] ?? $link['value']),
			'url' => (string)$link['value'],
			'providerId' => (string)($link['providerId'] ?? 'url'),
		];
	}

	/**
	 * @param Row2[] $rows
	 * @return array<int, true> the existing target row ids, as keys
	 * @throws InternalError
	 */
	private function loadRelationTargets(array $rows): array {
		$targetRowIds = [];
		foreach ($rows as $row) {
			$dataByAlias = $row->getDataByAlias();
			foreach ($row->getColumnsByAlias() as $alias => $column) {
				$value = $dataByAlias[$alias]['value'] ?? null;
				if ($column->getType() === Column::TYPE_RELATION && is_numeric($value)) {
					$targetRowIds[] = (int)$value;
				}
			}
		}
		return $this->findRelationTargets($targetRowIds);
	}

	/**
	 * @param int[] $targetRowIds
	 * @return array<int, true> the target row ids that exist, as keys
	 * @throws InternalError
	 */
	public function findRelationTargets(array $targetRowIds): array {
		if ($targetRowIds === []) {
			return [];
		}
		try {
			return $this->rowSleeveMapper->findExistingIds($targetRowIds);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}
}
