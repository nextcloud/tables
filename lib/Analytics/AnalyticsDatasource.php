<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Analytics;

use OCA\Analytics\Datasource\IDatasource;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IL10N;

class AnalyticsDatasource implements IDatasource {

	public function __construct(
		private readonly IL10N $l10n,
		private readonly TableService $tableService,
		private readonly ViewService $viewService,
		private readonly ColumnService $columnService,
		private readonly RowService $rowService,
		private readonly RelationService $relationService,
		protected ?string $userId,
	) {
	}

	/**
	 * @return string Display Name of the datasource
	 */
	public function getName(): string {
		return $this->l10n->t('Nextcloud Tables');
	}

	/**
	 * @return int 2 digit unique datasource id
	 */
	public function getId(): int {
		return 55;
	}

	/**
	 * available options of the data source
	 *
	 * return needs to be an array and can consist of many fields.
	 * every field needs to provide the following format
	 *  id          *mandatory*     = name of the option for the readData
	 *  name        *mandatory*     = displayed name of the input field in the UI
	 *  type        *optional*      = 'tf' to create a dropdown. Values need to be provided in the placeholder separated with "/".
	 *  placeholder *mandatory*     = help text for the input field in the UI
	 *                                for type=tf:
	 *                                  e.g. "true/false"
	 *                                  if value/text pairs are required for the dropdown/option, the values need to be separated with "-" in addition.
	 *                                  e.g. "eq-equal/gt-greater"
	 *                                  to avoid translation of the technical strings, separate them
	 *                                  'true-' - $this->l10n->t('Yes').'/false-'.$this->l10n->t('No')
	 *
	 *  example:
	 *  {['id' => 'datatype', 'name' => 'Type of Data', 'type' => 'tf', 'placeholder' => 'adaptation/absolute']}
	 *
	 * @return array
	 * @throws DoesNotExistException
	 * @throws InternalError
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function getTemplate(): array {
		$tableString = '';
		$template = [];
		$tables = [];

		// get all tables for the user
		if ($this->userId) {
			$tables = $this->tableService->findAll($this->userId);
		}

		// get all tables and subsequent views
		foreach ($tables as $table) {
			$tableString = $tableString . $table->getId() . '-' . $table->getTitle() . '/';
			// get all views per table
			try {
				$views = $this->viewService->findAll($this->tableService->find($table->getId()), $this->userId);
				foreach ($views as $view) {
					// concatenate the option-string. The format is tableId:viewId-title
					$tableString = $tableString . $table->getId() . ':' . $view->getId() . '-' . $view->getTitle() . '/';
				}
			} catch (PermissionError) {
				// this is a shared table without shared views;
				continue;
			}
		}

		// get shared views without table authorization
		$views = $this->viewService->findSharedViewsWithMe($this->userId);
		foreach ($views as $view) {
			$tableString = $tableString . $view->getTableId() . ':' . $view->getId() . '-' . $view->getTitle() . '/';
		}
		// add the tables to a dropdown in the data source settings
		$template[] = [
			'id' => 'tableId',
			'name' => $this->l10n->t('Select table'),
			'type' => 'tf',
			'placeholder' => $tableString
		];
		$template[] = [
			'id' => 'includeMetadata',
			'name' => $this->l10n->t('Include metadata'),
			'placeholder' => 'false-' . $this->l10n->t('No') . '/true-' . $this->l10n->t('Yes'),
			'type' => 'tf'
		];
		$template[] = [
			'id' => 'columns',
			'name' => $this->l10n->t('Select columns'),
			'placeholder' => $this->l10n->t('e.g. 1,2,4 or leave empty'),
			'type' => 'columnPicker'
		];
		$template[] = [
			'id' => 'timestamp',
			'name' => $this->l10n->t('Timestamp of data load'),
			'placeholder' => 'false-' . $this->l10n->t('No') . '/true-' . $this->l10n->t('Yes'),
			'type' => 'tf'
		];
		return $template;
	}

	/**
	 * Read the Data
	 *
	 * return needs to be an array
	 *  [
	 *      'header' => $header,  //array('column header 1', 'column header 2','column header 3')
	 *      'dimensions' => array_slice($header, 0, count($header) - 1),
	 *      'data' => $data,
	 *      'error' => 0,         // INT 0 = no error
	 *  ]
	 *
	 * @param array $option
	 * @return array available options of the data source
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws NotFoundError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function readData($option): array {
		// get the ids which come in the format tableId:viewId
		$ids = explode(':', (string)$option['tableId']);
		$this->userId = $option['user_id'];
		$includeMetadata = ($option['includeMetadata'] ?? 'false') === 'true';

		if (count($ids) === 1) {
			// it's a table
			$data = $this->getData((int)$ids[0], $includeMetadata);
		} elseif (count($ids) === 2) {
			// it's a view
			$data = $this->getData((int)$ids[1], $includeMetadata, 'view');
		}

		// extract the header from the first row
		$header = $data[0];
		// continue with the data without header
		$rows = array_slice($data, 1);

		// get the selected columns from the data source options
		$selectedColumns = [];
		if (isset($option['columns']) && strlen($option['columns']) > 0) {
			$selectedColumns = str_getcsv($option['columns'], ',', '"', '\\');
		}

		$data = [];
		if (count($selectedColumns) !== 0) {
			// if dedicated columns are selected, the others are removed
			$header = $this->minimizeRow($selectedColumns, $header);
			foreach ($rows as $row) {
				$data[] = $this->minimizeRow($selectedColumns, $row);
			}
		} else {
			foreach ($rows as $row) {
				$data[] = $row;
			}
		}
		unset($rows);

		return [
			'header' => $header,
			'dimensions' => array_slice($header, 0, count($header) - 1),
			'data' => $data, //'rawdata' => $data,
			'error' => 0,
		];
	}

	/**
	 * Get the data from the table backend
	 * this was taken over from the former API
	 *
	 * @param int $nodeId
	 * @param bool $includeMetadata
	 * @param string|null $nodeType
	 * @return array
	 * @throws DoesNotExistException
	 * @throws InternalError
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function getData(int $nodeId, bool $includeMetadata, ?string $nodeType = null): array {
		$metadata = $includeMetadata ? [
			Column::TYPE_META_ID => $this->l10n->t('ID'),
			Column::TYPE_META_CREATED_BY => $this->l10n->t('Creator'),
			Column::TYPE_META_UPDATED_BY => $this->l10n->t('Last editor'),
			Column::TYPE_META_CREATED_AT => $this->l10n->t('Created at'),
			Column::TYPE_META_UPDATED_AT => $this->l10n->t('Last edited at'),
		] : [];

		if ($nodeType === 'view') {
			$columns = $this->columnService->findAllByView($nodeId, $this->userId);
			if ($includeMetadata) {
				$view = $this->viewService->find($nodeId, true, $this->userId);
				$metadata = array_intersect_key($metadata, array_flip($view->getColumnIds()));
			}
			$rows = $this->rowService->findAllByView($nodeId, $this->userId);
		} else {
			// if no nodeType is provided, the old table selection is used to not break anything
			$columns = $this->columnService->findAllByTable($nodeId, $this->userId);
			$rows = $this->rowService->findAllByTable($nodeId, $this->userId);
		}

		$data = [];

		// first line contains the titles
		$header = [];
		foreach ($columns as $column) {
			$header[] = $column->getTitle();
		}
		$header = array_merge($header, $metadata);
		$header[] = $this->l10n->t('Count');
		$data[] = $header;

		// now add the rows
		$metadataIds = array_keys($metadata);
		foreach ($rows as $row) {
			$rowData = $row->getData();
			$line = [];
			foreach ($columns as $column) {
				$value = '';
				foreach ($rowData as $datum) {
					if ($datum['columnId'] === $column->getId()) {
						$value = $this->formatValue($column, $datum['value']);
					}
				}
				// Tables does not deliver any values for "blank" default columns.
				if ($value === '') {
					$value = $this->formatDefaultValue($column);
				}
				$line[] = $value;
			}
			foreach ($metadataIds as $id) {
				$line[] = match ($id) {
					Column::TYPE_META_ID => $row->getId(),
					Column::TYPE_META_CREATED_BY => $row->getCreatedBy(),
					Column::TYPE_META_UPDATED_BY => $row->getLastEditBy(),
					Column::TYPE_META_CREATED_AT => $row->getCreatedAt(),
					Column::TYPE_META_UPDATED_AT => $row->getLastEditAt(),
				} ?? '';
			}
			$line[] = 1; // constant 1 for the count column
			$data[] = $line;
		}
		return $data;
	}

	private function formatValue(Column $column, mixed $value): mixed {
		return match ($column->getType()) {
			Column::TYPE_SELECTION => $this->formatSelectionValue($column, $value),
			Column::TYPE_RELATION => $this->formatRelationValue($column, $value),
			Column::TYPE_TEXT => $this->formatTextValue($column, $value),
			Column::TYPE_USERGROUP => $this->formatUsergroupValue($value),
			default => $value,
		};
	}

	private function formatDefaultValue(Column $column): mixed {
		return match ($column->getType()) {
			Column::TYPE_NUMBER => $column->getNumberDefault() ?? '',
			Column::TYPE_SELECTION => $this->formatSelectionValue($column, $this->parseDefaultValue($column->getSelectionDefault())),
			Column::TYPE_TEXT => $this->formatTextValue($column, $column->getTextDefault() ?? ''),
			Column::TYPE_DATETIME => $this->formatDatetimeDefaultValue($column),
			Column::TYPE_USERGROUP => $this->formatUsergroupValue($this->parseDefaultValue($column->getUsergroupDefault())),
			default => '',
		};
	}

	private function formatSelectionValue(Column $column, mixed $value): mixed {
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			return $this->formatBooleanValue($value);
		}

		if ($this->isMultiSelection($column)) {
			return implode(', ', $this->getSelectionLabels($column, $this->normalizeArrayValue($value)));
		}
		if ($value === null || $value === '') {
			return '';
		}

		foreach ($column->getSelectionOptionsCollection() as $option) {
			if ($option->key() === (int)$value) {
				return $option->label();
			}
		}

		return '';
	}

	private function isMultiSelection(Column $column): bool {
		return in_array($column->getSubtype(), [Column::SUBTYPE_SELECTION_MULTI, 'multi'], true);
	}

	/**
	 * @param list<mixed> $values
	 * @return list<string>
	 */
	private function getSelectionLabels(Column $column, array $values): array {
		$labels = [];
		foreach ($values as $value) {
			foreach ($column->getSelectionOptionsCollection() as $option) {
				if ($option->key() === (int)$value) {
					$labels[] = $option->label();
					break;
				}
			}
		}
		return $labels;
	}

	private function formatBooleanValue(mixed $value): string {
		if ($value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'TRUE') {
			return 'true';
		}
		if ($value === false || $value === 0 || $value === '0' || $value === 'false' || $value === 'FALSE') {
			return 'false';
		}
		return '';
	}

	private function formatTextValue(Column $column, ?string $value): string {
		if ($value === null || $value === '') {
			return '';
		}

		$value = (string)$value;
		if ($column->getSubtype() === 'link') {
			return $this->formatLinkValue($value);
		}

		return trim(strip_tags($value));
	}

	private function formatLinkValue(string $value): string {
		$data = json_decode($value, true);
		if (is_array($data)) {
			$title = $data['title'] ?? '';
			$link = $data['resourceUrl'] ?? $data['value'] ?? '';
			if ($title !== '' && $link !== '') {
				return $title . ' (' . $link . ')';
			}
			return $link ?: $title;
		}

		return $value;
	}

	private function formatDatetimeDefaultValue(Column $column): string {
		return match ($column->getDatetimeDefault()) {
			'today' => date('Y-m-d'),
			'now' => $column->getSubtype() === Column::SUBTYPE_DATETIME_TIME ? date('H:i') : date('Y-m-d H:i'),
			default => '',
		};
	}

	private function formatUsergroupValue(mixed $value): string {
		$items = $this->normalizeArrayValue($value);
		$labels = [];

		foreach ($items as $item) {
			if (is_array($item)) {
				$labels[] = (string)($item['displayName'] ?? $item['id'] ?? '');
			} else {
				$labels[] = (string)$item;
			}
		}

		return implode(', ', array_filter($labels, static fn (string $label): bool => $label !== ''));
	}

	private function formatRelationValue(Column $column, mixed $value): string {
		if ($value === null || $value === '') {
			return '';
		}

		$relationData = $this->relationService->getRelationData($column);
		$valueId = (int)$value;

		return $relationData[$valueId]['label'] ?? (string)$value;
	}

	private function parseDefaultValue(?string $value): mixed {
		if ($value === null || $value === '') {
			return '';
		}

		$decoded = json_decode($value, true);
		return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
	}

	/**
	 * @return list<mixed>
	 */
	private function normalizeArrayValue(mixed $value): array {
		if ($value === null || $value === '') {
			return [];
		}
		if (is_array($value)) {
			return array_is_list($value) ? $value : [$value];
		}
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			if (json_last_error() === JSON_ERROR_NONE) {
				return $this->normalizeArrayValue($decoded);
			}
		}
		return [$value];
	}

	/**
	 * filter only the selected columns in the given sequence
	 *
	 * @param array $selectedColumns
	 * @param array $row
	 * @return array
	 */
	private function minimizeRow(array $selectedColumns, array $row): array {
		$rowMinimized = [];
		foreach ($selectedColumns as $selectedColumn) {
			if ((int)$selectedColumn) {
				$rowMinimized[] = $row[$selectedColumn - 1];
			} else {
				$rowMinimized[] = $selectedColumn;
			}
		}
		return $rowMinimized;
	}
}
