<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowObjectInput;

/**
 * Turns a row in the object shape into cells keyed by column id, in the input format the
 * column types already parse, reversing RowObjectSerializer. It reports every property it
 * cannot convert instead of dropping it. Whether a value is the one a cell is read as,
 * which is then not written again, is told by findValuesAsRead(), so that a value read from a cell
 * that this class would refuse, such as a datetime with seconds, can be written back.
 */
class RowObjectInputConverter {
	private const ISO_DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/';
	/** the subtype multi-selections are stored with, which Column::SUBTYPE_SELECTION_MULTI does not match */
	private const SUBTYPE_SELECTION_MULTI = 'multi';
	private const SUBTYPE_NUMBER_STARS = 'stars';
	private const SUBTYPE_NUMBER_PROGRESS = 'progress';
	/** the highest value of the number subtypes that take a whole number in a fixed range */
	private const SUBTYPE_NUMBER_MAXIMUM = [self::SUBTYPE_NUMBER_STARS => 5, self::SUBTYPE_NUMBER_PROGRESS => 100];
	private const LINK_PROVIDER_URL = 'url';

	public function __construct(
		private readonly InstanceTimezone $instanceTimezone,
		private readonly RowObjectSerializer $serializer,
	) {
	}

	/**
	 * @param Column[] $columns the columns of the table or view that is written to
	 * @return array{cells: RowDataInput, errors: array<string, string>}
	 */
	public function toCells(RowObjectInput $input, array $columns): array {
		$columnsByName = [];
		foreach ($columns as $column) {
			$columnsByName[self::nameOf($column)] = $column;
		}

		$cells = new RowDataInput();
		$errors = [];
		foreach ($input->values as $name => $value) {
			$name = (string)$name;
			if ($name === RowObjectInput::SELF_KEY) {
				continue;
			}
			$column = $columnsByName[$name] ?? null;
			if ($column === null) {
				$errors[$name] = 'There is no column with this technical name.';
				continue;
			}
			$converted = $this->convert($column, $value);
			if ($converted['error'] !== null) {
				$errors[$name] = $converted['error'];
				continue;
			}
			$cells->add($column->getId(), $converted['value']);
		}
		return ['cells' => $cells, 'errors' => $errors];
	}

	/**
	 * The names of the given properties whose value is the one their cell is read as, also
	 * when it is spelled differently: a datetime with another offset for the same instant, a
	 * number as a string, a checkbox as a boolean, a link without the parts the reader fills
	 * in, a usergroup without display names, or a relation by its row id as an integer. A value spelled
	 * differently counts only when this class accepts it; the value exactly as it was read
	 * always counts, also when this class would refuse it, such as a datetime with seconds.
	 *
	 * @param array<array-key, mixed> $values the given values by property name
	 * @param array<string, Column> $columnsByName
	 * @param array<int, mixed> $storedValues the stored value per column id
	 * @return array<string, true>
	 * @throws InternalError
	 */
	public function findValuesAsRead(array $values, array $columnsByName, array $storedValues): array {
		$relationRowIds = [];
		foreach (array_keys($values) as $name) {
			$column = $columnsByName[(string)$name] ?? null;
			$stored = $column === null ? null : ($storedValues[$column->getId()] ?? null);
			if ($column?->getType() === Column::TYPE_RELATION && is_numeric($stored)) {
				$relationRowIds[] = (int)$stored;
			}
		}
		$relationTargets = $this->serializer->findRelationTargets($relationRowIds);

		$valuesAsRead = [];
		foreach ($values as $name => $given) {
			$column = $columnsByName[(string)$name] ?? null;
			if ($column !== null && $this->isReadAs($column, $given, $storedValues[$column->getId()] ?? null, $relationTargets)) {
				$valuesAsRead[(string)$name] = true;
			}
		}
		return $valuesAsRead;
	}

	/**
	 * @param array<int, true> $relationTargets
	 * @throws InternalError
	 */
	private function isReadAs(Column $column, mixed $given, mixed $stored, array $relationTargets): bool {
		$read = $this->serializer->readValue($column, $stored, $relationTargets);
		if ($given === $read) {
			return true;
		}
		if (!$this->matchesRead($column, $given, $stored, $read)) {
			return false;
		}
		return $this->convert($column, $given)['error'] === null;
	}

	private function matchesRead(Column $column, mixed $given, mixed $stored, mixed $read): bool {
		if ($column->getType() === Column::TYPE_RELATION && $read !== null && !self::isEmptyValue($given)) {
			// only an int is the row id here; a string may be a label, which the relation type
			// looks up before an id, so it is never taken as unchanged and is resolved on write
			return is_int($given) && $given === (int)$stored;
		}
		return $this->comparable($column, $given) === $this->comparable($column, $read);
	}

	/**
	 * Whether a value stands for an empty cell.
	 */
	public static function isEmptyValue(mixed $value): bool {
		return $value === null || $value === '' || $value === [];
	}

	/**
	 * A value of the object shape in a form in which two spellings of the same value are
	 * identical.
	 */
	private function comparable(Column $column, mixed $value): mixed {
		if (self::isEmptyValue($value)) {
			return null;
		}
		if ($this->isPlainDatetime($column) && is_string($value) && preg_match(self::ISO_DATETIME_PATTERN, $value) === 1) {
			try {
				return (new DateTimeImmutable($value, $this->instanceTimezone->get()))->format('U.u');
			} catch (\Exception) {
				return $value;
			}
		}
		if ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK
			&& is_array($value) && isset($value['url']) && is_string($value['url'])) {
			return [
				'title' => self::comparableScalars($value['title'] ?? $value['url']),
				'url' => $value['url'],
				'providerId' => self::comparableScalars($value['providerId'] ?? 'url'),
			];
		}
		if ($column->getType() === Column::TYPE_NUMBER && is_numeric($value)) {
			return (float)$value;
		}
		if ($column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK && is_bool($value)) {
			return $value ? 'true' : 'false';
		}
		if ($column->getType() === Column::TYPE_USERGROUP && is_array($value)) {
			return array_map(
				static fn (mixed $entry): mixed => is_array($entry) ? [self::comparableScalars($entry['id'] ?? null), self::comparableScalars($entry['type'] ?? null)] : self::comparableScalars($entry),
				$value,
			);
		}
		return self::comparableScalars($value);
	}

	/**
	 * Numbers and strings as strings, also inside arrays, since a cell can be read as either.
	 */
	private static function comparableScalars(mixed $value): mixed {
		if (is_int($value) || is_float($value)) {
			return (string)$value;
		}
		if (is_array($value)) {
			return array_map(self::comparableScalars(...), $value);
		}
		return $value;
	}

	private function isPlainDatetime(Column $column): bool {
		return $column->getType() === Column::TYPE_DATETIME
			&& !in_array($column->getSubtype(), [Column::SUBTYPE_DATETIME_DATE, Column::SUBTYPE_DATETIME_TIME], true);
	}

	/**
	 * The name a column has in the object shape: its technical name, or `column_{id}`
	 * for a column that has none.
	 */
	public static function nameOf(Column $column): string {
		$technicalName = $column->getTechnicalName();
		return $technicalName !== null && $technicalName !== '' ? $technicalName : 'column_' . $column->getId();
	}

	/**
	 * @return array{value: array|string|int|float|null, error: ?string}
	 */
	private function convert(Column $column, mixed $value): array {
		if ($value === null) {
			return ['value' => null, 'error' => null];
		}
		return match (true) {
			$this->isPlainDatetime($column) => $this->datetime($value),
			$column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK => $this->link($column, $value),
			$column->getType() === Column::TYPE_NUMBER => $this->number($column, $value),
			$column->getType() === Column::TYPE_RELATION => $this->relation($value),
			$column->getType() === Column::TYPE_USERGROUP => $this->usergroups($value),
			$column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK => $this->check($value),
			$column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === self::SUBTYPE_SELECTION_MULTI => $this->selectionList($value),
			$column->getType() === Column::TYPE_TEXT => $this->text($value),
			default => $this->scalar($value),
		};
	}

	/**
	 * An ISO 8601 datetime, read in the instance timezone when it carries no offset, stored
	 * as the naive minute in the instance timezone. Seconds other than 00 are refused, since
	 * they cannot be stored.
	 *
	 * @return array{value: ?string, error: ?string}
	 */
	private function datetime(mixed $value): array {
		if ($value === '') {
			return ['value' => null, 'error' => null];
		}
		if (!is_string($value) || preg_match(self::ISO_DATETIME_PATTERN, $value) !== 1) {
			return ['value' => null, 'error' => 'Expected an ISO 8601 datetime, such as 2026-10-16T14:30:00+02:00.'];
		}
		try {
			$dateTime = new DateTimeImmutable($value, $this->instanceTimezone->get());
		} catch (\Exception) {
			return ['value' => null, 'error' => 'Expected an ISO 8601 datetime, such as 2026-10-16T14:30:00+02:00.'];
		}
		// a day or time that does not exist, such as February 30, is rolled over with a warning
		$parseErrors = DateTimeImmutable::getLastErrors();
		if ($parseErrors !== false && $parseErrors['warning_count'] > 0) {
			return ['value' => null, 'error' => 'Expected an ISO 8601 datetime, such as 2026-10-16T14:30:00+02:00.'];
		}
		// a wall time in the gap of a daylight saving change does not exist and is moved by PHP;
		// with an offset PHP keeps the given wall time, so this only refuses times without one
		if ($dateTime->format('Y-m-d H:i') !== str_replace('T', ' ', substr($value, 0, 16))) {
			return ['value' => null, 'error' => 'This time does not exist in the timezone of the instance, give it with an offset.'];
		}
		if ($dateTime->format('s.u') !== '00.000000') {
			return ['value' => null, 'error' => 'Expected a datetime to the minute, with 00 seconds, such as 2026-10-16T14:30:00+02:00.'];
		}
		$stored = $dateTime->setTimezone($this->instanceTimezone->get())->format('Y-m-d H:i');
		// the hour that is repeated when daylight saving time ends is stored once, as one of its occurrences
		$readBack = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $stored, $this->instanceTimezone->get());
		if ($readBack !== false && $readBack->getTimestamp() !== $dateTime->getTimestamp()) {
			return ['value' => null, 'error' => sprintf('This time occurs twice in the timezone of the instance and can only be stored as %s.', $readBack->format(DateTimeInterface::ATOM))];
		}
		return ['value' => $stored, 'error' => null];
	}

	/**
	 * A link as {title, url, providerId}, or a URL as a string, which is a link of the
	 * provider "url". A link without a title, or with an empty one, has the URL as its title. The provider has to be one the column
	 * allows; a column that allows none takes links of the provider "url". Such a link is
	 * stored without a provider, which is read as "url", since the column type refuses a
	 * provider that is not in the list of the column.
	 *
	 * @return array{value: ?string, error: ?string}
	 */
	private function link(Column $column, mixed $value): array {
		if (is_string($value)) {
			if (!self::isUrl($value)) {
				return ['value' => null, 'error' => 'Expected a link as {"title": ..., "url": ...} or an http or https URL.'];
			}
			$value = ['url' => $value];
		}
		if (!is_array($value) || !isset($value['url']) || !is_string($value['url'])
			|| (isset($value['title']) && !is_string($value['title']))
			|| (isset($value['providerId']) && !is_string($value['providerId']))) {
			return ['value' => null, 'error' => 'Expected a link as {"title": ..., "url": ...} or an http or https URL.'];
		}
		$providerId = $value['providerId'] ?? self::LINK_PROVIDER_URL;
		$allowedProviders = array_values(array_filter(explode(',', $column->getTextAllowedPattern() ?? ''), static fn (string $provider): bool => $provider !== ''));
		if ($allowedProviders === [] ? $providerId !== self::LINK_PROVIDER_URL : !in_array($providerId, $allowedProviders, true)) {
			return ['value' => null, 'error' => sprintf('This column does not accept links of the provider "%s".', $providerId)];
		}
		$link = [
			'title' => ($value['title'] ?? '') !== '' ? $value['title'] : $value['url'],
			'value' => $value['url'],
		];
		if ($allowedProviders !== []) {
			$link['providerId'] = $providerId;
		}
		return ['value' => (string)json_encode($link), 'error' => null];
	}

	/**
	 * Whether the whole string is an http or https URL with a host.
	 */
	private static function isUrl(string $value): bool {
		if (preg_match('/^https?:\/\/\S+$/i', $value) !== 1) {
			return false;
		}
		$host = parse_url($value, PHP_URL_HOST);
		return is_string($host) && $host !== '';
	}

	/**
	 * A number, or a numeric string, which is passed on as a number. It may have at most as
	 * many decimals as the column has, none when the column sets none. Stars and progress
	 * take a whole number from 0 to 5 and from 0 to 100.
	 *
	 * @return array{value: int|float|null, error: ?string}
	 */
	private function number(Column $column, mixed $value): array {
		if ($value === '') {
			return ['value' => null, 'error' => null];
		}
		if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
			return ['value' => null, 'error' => 'Expected a number.'];
		}
		$number = is_string($value) ? (float)$value : $value;
		$maximum = self::SUBTYPE_NUMBER_MAXIMUM[$column->getSubtype()] ?? null;
		if ($maximum !== null) {
			if (round($number) != $number || $number < 0 || $number > $maximum) {
				return ['value' => null, 'error' => sprintf('Expected a whole number from 0 to %d.', $maximum)];
			}
			return ['value' => $number, 'error' => null];
		}
		$decimals = max(0, (int)$column->getNumberDecimals());
		if (round($number, $decimals) != $number) {
			return ['value' => null, 'error' => $decimals === 0
				? 'Expected a whole number, this column has no decimals.'
				: sprintf('Expected a number with at most %d decimals.', $decimals)];
		}
		return ['value' => $number, 'error' => null];
	}

	/**
	 * A relation by the row id or the label of the target row, which the relation column
	 * resolves itself, as it does for the cells shape: labels are checked before row ids and
	 * the first row with a matching label wins; an integer never matches a label, so it is
	 * always a row id, while a numeric string is tried as a label first. A uuid is not looked
	 * up: it is a string like any other, so a value that names no row gets the error of the
	 * relation column. An empty string clears the relation, as null does.
	 *
	 * @return array{value: int|string|null, error: ?string}
	 */
	private function relation(mixed $value): array {
		if ($value === '') {
			return ['value' => null, 'error' => null];
		}
		if (!is_int($value) && !is_string($value)) {
			return ['value' => null, 'error' => 'Expected the row id or label of a row.'];
		}
		return ['value' => $value, 'error' => null];
	}

	/**
	 * A list of {id, type}, with the displayName the object shape returns left out.
	 *
	 * @return array{value: ?array, error: ?string}
	 */
	private function usergroups(mixed $value): array {
		if (!is_array($value) || !array_is_list($value)) {
			return ['value' => null, 'error' => 'Expected a list of {"id": ..., "type": ...}.'];
		}
		$entries = [];
		foreach ($value as $entry) {
			if (!is_array($entry) || !isset($entry['id'], $entry['type']) || !is_string($entry['id']) || !is_int($entry['type'])) {
				return ['value' => null, 'error' => 'Expected a list of {"id": ..., "type": ...}.'];
			}
			$entries[] = ['id' => $entry['id'], 'type' => $entry['type']];
		}
		return ['value' => $entries, 'error' => null];
	}

	/**
	 * A checkbox as true or false, or as the strings "true" and "false" it is stored as.
	 *
	 * @return array{value: ?string, error: ?string}
	 */
	private function check(mixed $value): array {
		if (is_bool($value)) {
			return ['value' => $value ? 'true' : 'false', 'error' => null];
		}
		if ($value === 'true' || $value === 'false') {
			return ['value' => $value, 'error' => null];
		}
		return ['value' => null, 'error' => 'Expected true or false.'];
	}

	/**
	 * A multi-selection as the list of its option ids, as it is read.
	 *
	 * @return array{value: list<int>|null, error: ?string}
	 */
	private function selectionList(mixed $value): array {
		if (!is_array($value) || !array_is_list($value)) {
			return ['value' => null, 'error' => 'Expected a list of option ids.'];
		}
		$optionIds = [];
		foreach ($value as $optionId) {
			if (!is_int($optionId)) {
				return ['value' => null, 'error' => 'Expected a list of option ids.'];
			}
			$optionIds[] = $optionId;
		}
		return ['value' => $optionIds, 'error' => null];
	}

	/**
	 * A text, which is stored as given; a number is refused, since a text column reads it
	 * as a string and its length limit applies to strings.
	 *
	 * @return array{value: ?string, error: ?string}
	 */
	private function text(mixed $value): array {
		if (is_string($value)) {
			return ['value' => $value, 'error' => null];
		}
		return ['value' => null, 'error' => 'Expected a text.'];
	}

	/**
	 * @return array{value: string|int|float|null, error: ?string}
	 */
	private function scalar(mixed $value): array {
		if (is_string($value) || is_int($value) || is_float($value)) {
			return ['value' => $value, 'error' => null];
		}
		return ['value' => null, 'error' => 'Unexpected value type for this column.'];
	}
}
