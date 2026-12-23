<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use JsonSerializable;
use OCA\Tables\Model\Public\Row;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\ResponseDefinitions;

/**
 * @psalm-import-type TablesRow from ResponseDefinitions
 */
class Row2 implements JsonSerializable {
	private ?int $id = null;
	private ?string $uuid = null;
	private ?int $tableId = null;
	private ?string $createdBy = null;
	private ?string $createdAt = null;
	private ?string $lastEditBy = null;
	private ?string $lastEditAt = null;
	private ?array $data = [];
	/** @var array<string, array{columnId: int, value: mixed}> */
	private array $dataByAlias = [];
	/** @var array<string, Column> the columns the alias payload covers, by alias; not serialized */
	private array $columnsByAlias = [];
	private array $changedColumnIds = []; // collect column ids that have changed after $loaded = true

	private bool $loaded = false; // set to true if model is loaded, after that changed column ids will be collected

	public function getId(): ?int {
		return $this->id;
	}
	public function setId(int $id): void {
		$this->id = $id;
	}

	public function getUuid(): ?string {
		return $this->uuid;
	}

	public function setUuid(?string $uuid): void {
		$this->uuid = $uuid;
	}

	public function getTableId(): ?int {
		return $this->tableId;
	}
	public function setTableId(int $tableId): void {
		$this->tableId = $tableId;
	}

	public function getCreatedBy(): ?string {
		return $this->createdBy;
	}
	public function setCreatedBy(string $userId): void {
		$this->createdBy = $userId;
	}

	public function getCreatedAt(): ?string {
		return $this->createdAt;
	}
	public function setCreatedAt(string $time): void {
		$this->createdAt = $time;
	}

	public function getLastEditBy(): ?string {
		return $this->lastEditBy;
	}
	public function setLastEditBy(string $userId): void {
		$this->lastEditBy = $userId;
	}

	public function getLastEditAt(): ?string {
		return $this->lastEditAt;
	}
	public function setLastEditAt(string $time): void {
		$this->lastEditAt = $time;
	}

	public function getData(): ?array {
		return $this->data;
	}

	/**
	 * @return array<string, array{columnId: int, value: mixed}>
	 */
	public function getDataByAlias(): array {
		return $this->dataByAlias;
	}

	/**
	 * @param array<string, array{columnId: int, value: mixed}> $dataByAlias
	 */
	public function setDataByAlias(array $dataByAlias): void {
		$this->dataByAlias = $dataByAlias;
	}

	/**
	 * The columns the alias payload covers, by alias, including the columns that have no
	 * stored cell in this row.
	 *
	 * @return array<string, Column>
	 */
	public function getColumnsByAlias(): array {
		return $this->columnsByAlias;
	}

	/**
	 * @param array<string, Column> $columnsByAlias
	 */
	public function setColumnsByAlias(array $columnsByAlias): void {
		$this->columnsByAlias = $columnsByAlias;
	}

	/**
	 * @param RowDataInput|list<array{columnId: int, value: mixed}> $data
	 * @return void
	 */
	public function setData(array|RowDataInput $data): void {
		if (is_array($data)) {
			foreach ($data as $cell) {
				if (!is_array($cell) || !isset($cell['columnId']) || !isset($cell['value'])) {
					continue; // Skip invalid entries
				}
				$this->insertOrUpdateCell($cell);
			}
		} else {
			foreach ($data as $cell) {
				$this->insertOrUpdateCell($cell);
			}
		}
	}

	/**
	 * @param int $columnId
	 * @param int|float|string $value
	 * @return void
	 */
	public function addCell(int $columnId, $value) {
		$this->data[] = ['columnId' => $columnId, 'value' => $value];
		$this->addChangedColumnId($columnId);
	}

	/**
	 * @param array{columnId: int, value: mixed} $entry
	 * @return string
	 */
	public function insertOrUpdateCell(array $entry): string {
		$columnId = $entry['columnId'];
		$value = $entry['value'];
		foreach ($this->data as &$cell) {
			if ($cell['columnId'] === $columnId) {
				if ($cell['value'] != $value) { // yes, no type safety here
					$cell['value'] = $value;
					$this->addChangedColumnId($columnId);
				}
				return 'updated';
			}
		}
		$this->data[] = ['columnId' => $columnId, 'value' => $value];
		$this->addChangedColumnId($columnId);
		return 'inserted';
	}

	/**
	 * @param int[] $columns
	 */
	public function filterDataByColumns(array $columns): array {
		$this->data = array_values(array_filter($this->data, fn ($entry) => in_array($entry['columnId'], $columns)));
		return $this->data;
	}

	/**
	 * @param int[] $columns
	 * @return array
	 */
	public function filterDataByAliasByColumns(array $columns): array {
		$this->dataByAlias = array_filter(
			$this->dataByAlias,
			static fn (array $cell): bool => in_array($cell['columnId'], $columns, true),
		);
		$this->columnsByAlias = array_filter(
			$this->columnsByAlias,
			static fn (Column $column): bool => in_array($column->getId(), $columns, true),
		);
		return $this->dataByAlias;
	}

	/**
	 * @psalm-return TablesRow
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'uuid' => $this->uuid,
			'tableId' => $this->tableId,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'lastEditBy' => $this->lastEditBy,
			'lastEditAt' => $this->lastEditAt,
			'data' => $this->data,
			'dataByAlias' => $this->dataByAlias,
		];
	}

	public function toPublicRow(?array $previousValues = null): Row {
		return new Row(
			tableId: $this->tableId,
			rowId: $this->id,
			previousValues: $previousValues,
			values: $this->data,
			dataByAlias: $this->dataByAlias,
		);
	}

	/**
	 * Can only be changed by private methods
	 * @param int $columnId
	 * @return void
	 */
	private function addChangedColumnId(int $columnId): void {
		if ($this->loaded && !in_array($columnId, $this->changedColumnIds)) {
			$this->changedColumnIds[] = $columnId;
		}
	}

	/**
	 * @return list<array{columnId: int, value: mixed}>
	 */
	public function getChangedCells(): array {
		$out = [];
		foreach ($this->data as $cell) {
			if (in_array($cell['columnId'], $this->changedColumnIds)) {
				$out[] = $cell;
			}
		}
		return $out;
	}

	/**
	 * Set loaded status to true
	 * starting now changes will be tracked
	 *
	 * @return void
	 */
	public function markAsLoaded(): void {
		$this->loaded = true;
	}

}
