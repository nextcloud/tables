<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use Closure;
use OCA\Tables\Errors\BadRequestError;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Makes technical names: lower case letters, digits and underscores, starting with a
 * letter, unique within their scope. A unique index on the scope and the name is what
 * guarantees uniqueness; the methods here choose a name that is free.
 */
class TechnicalNameHelper {
	public const PATTERN = '/^[a-z][a-z0-9_]*$/';
	public const MAX_LENGTH = 200;
	public const START_PAGE_NAME = 'dashboard';
	public const SAVE_ATTEMPTS = 10;

	public static function isValid(string $technicalName, int $maxLength = self::MAX_LENGTH): bool {
		return strlen($technicalName) <= $maxLength
			&& preg_match(self::PATTERN, $technicalName) === 1;
	}

	/**
	 * A technical name made from free text. Every run of characters outside `[a-z0-9]`
	 * becomes one underscore; a name that does not start with a letter gets the prefix,
	 * and an empty one is the prefix itself.
	 */
	public static function fromText(string $text, string $prefix = 'page', int $maxLength = self::MAX_LENGTH): string {
		$name = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($text)) ?? '', '_');
		if ($name === '') {
			return $prefix;
		}
		if (!ctype_alpha($name[0])) {
			$name = $prefix . '_' . $name;
		}
		return rtrim(substr($name, 0, $maxLength), '_');
	}

	/**
	 * The base name, or the base with the lowest free suffix `_2`, `_3`, ...
	 *
	 * @param array<string, true> $taken
	 */
	public static function unique(string $base, array $taken, int $maxLength = self::MAX_LENGTH): string {
		$technicalName = $base;
		for ($suffix = 2; isset($taken[$technicalName]); $suffix++) {
			$ending = '_' . $suffix;
			$technicalName = rtrim(substr($base, 0, $maxLength - strlen($ending)), '_') . $ending;
		}
		return $technicalName;
	}

	/**
	 * Names a set of items within one scope. Items whose given name is valid and free
	 * keep it, in the order given; every other item gets a unique name made from its
	 * given name, else from its fallback.
	 *
	 * @param array<array-key, array{name: ?string, fallback: string}> $items
	 * @param array<string, true> $taken names already used in the scope
	 * @return array<array-key, string> the name of every item, by its key
	 */
	public static function assign(array $items, array $taken = []): array {
		$names = [];
		foreach ($items as $key => $item) {
			$given = $item['name'];
			if ($given !== null && self::isValid($given) && !isset($taken[$given])) {
				$names[$key] = $given;
				$taken[$given] = true;
			}
		}
		foreach ($items as $key => $item) {
			if (isset($names[$key])) {
				continue;
			}
			$given = $item['name'];
			$base = $given !== null && $given !== '' ? self::fromText($given) : $item['fallback'];
			$names[$key] = self::unique($base, $taken);
			$taken[$names[$key]] = true;
		}
		$ordered = [];
		foreach (array_keys($items) as $key) {
			$ordered[$key] = $names[$key];
		}
		return $ordered;
	}

	/**
	 * The name a page gets when none is given: `dashboard` for a start page, else one
	 * made from its title.
	 */
	public static function pageFallback(bool $isStartPage, ?string $title): string {
		return $isStartPage ? self::START_PAGE_NAME : self::fromText($title ?? '');
	}

	/**
	 * Saves an item under the first free name made from the base. When another request
	 * takes that name between reading the taken names and saving, the unique index
	 * rejects the save and the next free name is tried. Every attempt runs in its own
	 * savepoint, so a rejected one leaves an enclosing transaction usable.
	 *
	 * @param Closure(): array<string, true> $takenNames reads the names used in the scope
	 * @param Closure(string): void $save saves the item under the given name
	 * @return string the name the item was saved under
	 * @throws BadRequestError when no attempt found a free name
	 * @throws Exception
	 */
	public static function saveUnderFreeName(IDBConnection $db, string $base, Closure $takenNames, Closure $save): string {
		$rejected = [];
		for ($attempt = 0; $attempt < self::SAVE_ATTEMPTS; $attempt++) {
			$technicalName = self::unique($base, $takenNames() + $rejected);
			$db->beginTransaction();
			try {
				$save($technicalName);
				$db->commit();
				return $technicalName;
			} catch (\Throwable $e) {
				$db->rollBack();
				if (!$e instanceof Exception || !self::isUniqueViolation($e)) {
					throw $e;
				}
				$rejected[$technicalName] = true;
			}
		}
		throw new BadRequestError('No free technical name was found for "' . $base . '". Give a technical name or try again.');
	}

	public static function isUniqueViolation(Exception $e): bool {
		return $e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
	}
}
