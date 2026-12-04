<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use InvalidArgumentException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\View;

class ConversionHelper {

	/**
	 * @throws InvalidArgumentException
	 */
	public static function constNodeType2String(int $nodeType): string {
		return match ($nodeType) {
			Application::NODE_TYPE_TABLE => 'table',
			Application::NODE_TYPE_VIEW => 'view',
			default => throw new InvalidArgumentException('Invalid node type'),
		};
	}

	/**
	 * @throws InvalidArgumentException
	 */
	public static function stringNodeType2Const(string $nodeType): int {
		return match ($nodeType) {
			'table', 'tables' => Application::NODE_TYPE_TABLE,
			'view', 'views' => Application::NODE_TYPE_VIEW,
			default => throw new InvalidArgumentException('Invalid node type'),
		};
	}

	public static function object2String(Table|View $node): string {
		if ($node instanceof Table) {
			return 'table';
		}
		return 'view';
	}

	/**
	 * Normalize row data accepted by the API to the list representation used internally.
	 *
	 * @return list<array{columnId: int, value: mixed}>
	 * @throws InvalidArgumentException
	 */
	public static function normalizeRowDataInput(array $data): array {
		if ($data === []) {
			return [];
		}

		$isEntryList = array_is_list($data) && is_array($data[0]) && array_key_exists('columnId', $data[0]);
		if ($isEntryList) {
			$normalized = [];
			foreach ($data as $entry) {
				if (!is_array($entry) || !array_key_exists('columnId', $entry) || !array_key_exists('value', $entry) || (int)$entry['columnId'] <= 0) {
					throw new InvalidArgumentException('Row data entries must contain a positive columnId and a value');
				}
				$normalized[] = ['columnId' => (int)$entry['columnId'], 'value' => $entry['value']];
			}
			return $normalized;
		}

		$normalized = [];
		foreach ($data as $columnId => $value) {
			if (!is_int($columnId) || $columnId <= 0) {
				throw new InvalidArgumentException('Row data must be a columnId-value map or a list of columnId/value entries');
			}
			$normalized[] = ['columnId' => $columnId, 'value' => $value];
		}
		return $normalized;
	}
}
