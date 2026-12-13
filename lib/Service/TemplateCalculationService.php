<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Service;

use InvalidArgumentException;
use OCA\Tables\Errors\TemplateCalculationError;

/** Pure placeholder substitution; callers supply permission-checked column values. */
class TemplateCalculationService {
	public const MAX_RESULT_BYTES = 65535;

	/** @return array<string, int> */
	public function bind(string $template, array $columns): array {
		preg_match_all('/\{([^{}]+)\}/u', $template, $matches);
		if (preg_last_error() !== PREG_NO_ERROR || strpbrk(preg_replace('/\{[^{}]+\}/u', '', $template) ?? $template, '{}') !== false) {
			throw new TemplateCalculationError('malformed_template');
		}
		$bindings = [];
		foreach ($matches[1] as $name) {
			$ids = [];
			foreach ($columns as $id => $title) {
				if ($title === $name) {
					$ids[] = $id;
				}
			}
			if (count($ids) !== 1 || !is_int($ids[0])) {
				throw new TemplateCalculationError('unknown_column', $name);
			}
			$bindings[$name] = $ids[0];
		}
		return $bindings;
	}

	/**
	 * Compile references against the current table schema. Only plain text,
	 * numbers and dates are supported initially; calculated sources are
	 * excluded so dependency cycles cannot be created.
	 *
	 * @param \OCA\Tables\Db\Column[] $columns
	 * @return array<string, int>
	 */
	public function bindColumns(string $template, array $columns, ?int $targetId = null): array {
		$titles = [];
		foreach ($columns as $column) {
			if ($column->getId() === $targetId) {
				continue;
			}
			if (!$this->isSupportedSource($column)) {
				continue;
			}
			$titles[$column->getId()] = $column->getTitle();
		}
		return $this->bind($template, $titles);
	}

	/** Only scalar source types are accepted; links and rich text are excluded. */
	public function isSupportedSource(\OCA\Tables\Db\Column $column): bool {
		if ($column->getId() === null || $column->getId() <= 0) {
			return false;
		}
		return match ($column->getType()) {
			'text' => in_array($column->getSubtype(), ['', null, 'line', 'long'], true),
			'number', 'datetime' => true,
			default => false,
		};
	}

	/**
	 * Convert the Row2 cell-list representation into the lookup used by
	 * calculate(). A row can have sparse cells.
	 *
	 * @param list<array{columnId: int, value: mixed}> $cells
	 */
	public function calculateFromCells(string $template, array $bindings, array $cells, array $columns = []): string {
		$values = array_column($cells, 'value', 'columnId');
		foreach ($columns as $column) {
			$id = $column->getId();
			// A stored cell, including an explicit empty value, overrides the default.
			if ($this->isSupportedSource($column) && !array_key_exists($id, $values)) {
				$values[$id] = $this->sourceDefault($column);
			}
		}
		return $this->calculate($template, $bindings, $values);
	}

	/** Match the table display: dynamic date defaults are input suggestions, not stored dates. */
	public function sourceDefault(\OCA\Tables\Db\Column $column): string|float|int|null {
		return match ($column->getType()) {
			'text' => $column->getTextDefault(),
			'number' => $column->getNumberDefault(),
			'datetime' => in_array($column->getDatetimeDefault(), ['now', 'today', 'none', ''], true)
				? null : $column->getDatetimeDefault(),
			default => null,
		};
	}

	/** Values must be scalar or null; structured values require explicit formatting upstream. */
	public function calculate(string $template, array $bindings, array $values): string {
		if (preg_match_all('/\{([^{}]+)\}/u', $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
			throw new TemplateCalculationError('invalid_utf8');
		}
		$length = strlen($template);
		foreach ($matches as $match) {
			$length -= strlen($match[0][0]);
		}
		$replacements = [];
		foreach ($matches as $match) {
			$name = $match[1][0];
			if (!array_key_exists($name, $bindings)) {
				throw new TemplateCalculationError('unbound_placeholder', $name);
			}
			$value = $values[$bindings[$name]] ?? null;
			if ($value !== null && !is_scalar($value)) {
				throw new TemplateCalculationError('structured_value');
			}
			$value = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
			if (strlen($value) > self::MAX_RESULT_BYTES - $length) {
				throw new TemplateCalculationError('result_length');
			}
			$length += strlen($value);
			$replacements[] = $value;
		}
		if ($length > self::MAX_RESULT_BYTES) {
			throw new TemplateCalculationError('result_length');
		}
		$result = '';
		$offset = 0;
		foreach ($matches as $index => $match) {
			[$placeholder, $position] = $match[0];
			$result .= substr($template, $offset, $position - $offset) . $replacements[$index];
			$offset = $position + strlen($placeholder);
		}
		$result .= substr($template, $offset);
		return $result;
	}
	/**
	 * Whether a projection can expose a calculated column without exposing
	 * data from a source column outside the projection. Invalid bindings
	 * fail closed. This check is also needed for filters and sorting.
	 *
	 * @param int[] $visibleColumnIds
	 */
	public function canExpose(string $template, array $bindings, array $visibleColumnIds): bool {
		$matches = [];
		if (preg_match_all('/\{([^{}]+)\}/u', $template, $matches) === false
			|| strpbrk(preg_replace('/\{[^{}]+\}/u', '', $template) ?? $template, '{}') !== false) {
			return false;
		}
		if (count($bindings) !== count(array_unique($matches[1]))) {
			return false;
		}
		foreach ($matches[1] as $name) {
			if (!isset($bindings[$name]) || !is_int($bindings[$name]) || !in_array($bindings[$name], $visibleColumnIds, true)) {
				return false;
			}
		}
		return true;
	}

	/** Validate persisted bindings against actual same-table scalar columns. */
	public function validatedSettings(\OCA\Tables\Db\Column $target, array $columns): array {
		$settings = $target->getCustomSettingsArray();
		$eligible = [];
		foreach ($columns as $source) {
			if ($source->getId() !== $target->getId()
				&& $source->getTableId() === $target->getTableId()
				&& $this->isSupportedSource($source)) {
				$eligible[] = $source->getId();
			}
		}
		if (!is_string($settings['template'] ?? null)
			|| trim($settings['template']) === ''
			|| strlen($settings['template']) > 8192
			|| !is_array($settings['bindings'] ?? null)
			|| !$this->canExpose($settings['template'], $settings['bindings'], $eligible)) {
			throw new TemplateCalculationError('invalid_settings');
		}
		return $settings;
	}

	/**
	 * Update a complete row in memory before persistence. Binding IDs are
	 * taken only from server-validated column settings.
	 *
	 * @param \OCA\Tables\Db\Column[] $columns
	 */
	public function calculateRow(\OCA\Tables\Db\Row2 $row, array $columns): void {
		foreach ($columns as $column) {
			if ($column->getType() !== 'text' || $column->getSubtype() !== 'template') {
				continue;
			}
			$settings = $this->validatedSettings($column, $columns);
			$template = $settings['template'];
			$bindings = $settings['bindings'];
			$row->insertOrUpdateCell([
				'columnId' => $column->getId(),
				'value' => $this->calculateFromCells($template, $bindings, $row->getData() ?? [], $columns),
			]);
		}
	}

	/**
	 * Compile user input on the server. Never trust client-supplied bindings.
	 * Preserve stable references when the template text has not changed.
	 *
	 * @param \OCA\Tables\Db\Column[] $columns
	 */
	public function compileSettings(array $settings, array $columns, ?int $targetId = null, array $previous = []): array {
		$template = $settings['template'] ?? null;
		if (!is_string($template) || trim($template) === '' || strlen($template) > 8192) {
			throw new TemplateCalculationError('template_length');
		}
		$eligible = [];
		foreach ($columns as $column) {
			if ($column->getId() !== $targetId
				&& $this->isSupportedSource($column)) {
				$eligible[] = $column->getId();
			}
		}
		if (($previous['template'] ?? null) === $template) {
			if (!is_array($previous['bindings'] ?? null) || !$this->canExpose($template, $previous['bindings'], $eligible)) {
				throw new TemplateCalculationError('invalid_bindings');
			}
			$settings['bindings'] = $previous['bindings'];
		} else {
			$settings['bindings'] = $this->bindColumns($template, $columns, $targetId);
		}
		return $settings;
	}

	/**
	 * Reject a view that exposes a calculated value without all its sources.
	 * Also reject calculated filters/sorts outside the visible projection.
	 *
	 * @param \OCA\Tables\Db\Column[] $columns
	 * @param int[] $visibleIds
	 * @param int[] $queryIds
	 */
	public function assertProjection(array $columns, array $visibleIds, array $queryIds = []): void {
		foreach ($columns as $column) {
			if ($column->getType() !== 'text' || $column->getSubtype() !== 'template') {
				continue;
			}
			$id = $column->getId();
			if (!in_array($id, $visibleIds, true) && !in_array($id, $queryIds, true)) {
				continue;
			}
			try {
				$settings = $this->validatedSettings($column, $columns);
			} catch (InvalidArgumentException) {
				throw new \OCA\Tables\Errors\TemplatePermissionError('invalid_dependencies');
			}
			if (!in_array($id, $visibleIds, true)
				|| !is_string($settings['template'] ?? null)
				|| !is_array($settings['bindings'] ?? null)
				|| !$this->canExpose($settings['template'], $settings['bindings'], $visibleIds)) {
				throw new \OCA\Tables\Errors\TemplatePermissionError('hidden_sources');
			}
		}
	}

	/** Collect column references used by a view query, including hidden filters. */
	public function viewQueryIds(\OCA\Tables\Db\View $view): array {
		$ids = [];
		foreach ($view->getFilterArray() ?? [] as $group) {
			foreach ($group as $rule) {
				if (isset($rule['columnId'])) {
					$ids[] = (int)$rule['columnId'];
				}
			}
		}
		foreach ($view->getSortArray() ?? [] as $rule) {
			if (isset($rule['columnId'])) {
				$ids[] = (int)$rule['columnId'];
			}
		}
		return array_values(array_unique($ids));
	}

	/** Validate the projection and query together before reading or saving a view. */
	public function assertView(\OCA\Tables\Db\View $view, array $columns): void {
		$this->assertProjection($columns, array_map(intval(...), $view->getColumnIds()), $this->viewQueryIds($view));
	}

}
