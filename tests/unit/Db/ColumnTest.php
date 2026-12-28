<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ColumnTest extends TestCase {
	public static function objectShapeNameProvider(): array {
		return [
			'a technical name' => ['due_date', 'due_date'],
			'no technical name' => [null, 'column_7'],
			'an empty technical name' => ['', 'column_7'],
		];
	}

	#[DataProvider('objectShapeNameProvider')]
	public function testObjectShapeName(?string $technicalName, string $expected): void {
		$column = new Column();
		$column->setId(7);
		$column->setTechnicalName($technicalName);

		$this->assertSame($expected, $column->objectShapeName());
	}
}
