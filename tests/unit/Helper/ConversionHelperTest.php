<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use InvalidArgumentException;
use OCA\Tables\Helper\ConversionHelper;
use PHPUnit\Framework\TestCase;

final class ConversionHelperTest extends TestCase {
	public function testNormalizeRowDataInputConvertsColumnMap(): void {
		$this->assertSame(
			[
				['columnId' => 18, 'value' => 'x'],
				['columnId' => 3, 'value' => null],
			],
			ConversionHelper::normalizeRowDataInput([18 => 'x', 3 => null]),
		);
	}

	public function testNormalizeRowDataInputKeepsEntryList(): void {
		$data = [
			['columnId' => 18, 'value' => 'x'],
			['columnId' => 3, 'value' => null],
		];

		$this->assertSame($data, ConversionHelper::normalizeRowDataInput($data));
	}

	public function testNormalizeRowDataInputKeepsEmptyData(): void {
		$this->assertSame([], ConversionHelper::normalizeRowDataInput([]));
	}

	public static function invalidRowData(): array {
		return [
			'scalar list' => [['x']],
			'missing value' => [[['columnId' => 18]]],
			'missing column' => [[['value' => 'x']]],
			'zero column in list' => [[['columnId' => 0, 'value' => 'x']]],
			'zero column in map' => [[0 => 'x']],
			'negative column in map' => [[-1 => 'x']],
		];
	}

	/**
	 * @dataProvider invalidRowData
	 */
	public function testNormalizeRowDataInputRejectsInvalidData(array $data): void {
		$this->expectException(InvalidArgumentException::class);

		ConversionHelper::normalizeRowDataInput($data);
	}
}
