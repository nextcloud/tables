<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\TechnicalNameHelper;
use OCP\DB\Exception;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class TechnicalNameHelperTest extends TestCase {
	public static function textProvider(): array {
		return [
			'plain' => ['Sales', 'sales'],
			'spaces and punctuation' => ['Open  cases (2026)!', 'open_cases_2026'],
			'trimmed' => ['  --Team overview--  ', 'team_overview'],
			'non-ascii' => ['Café über', 'caf_ber'],
			'leading digit' => ['2026 plan', 'page_2026_plan'],
			'only punctuation' => ['!!!', 'page'],
			'empty' => ['', 'page'],
			'already valid' => ['open_cases_2', 'open_cases_2'],
		];
	}

	/**
	 * @dataProvider textProvider
	 */
	public function testFromText(string $text, string $expected): void {
		$this->assertSame($expected, TechnicalNameHelper::fromText($text));
	}

	public function testFromTextUsesThePrefix(): void {
		$this->assertSame('item', TechnicalNameHelper::fromText('', 'item'));
		$this->assertSame('item_1st', TechnicalNameHelper::fromText('1st', 'item'));
	}

	public function testFromTextIsCutToTheMaximumLength(): void {
		$name = TechnicalNameHelper::fromText(str_repeat('a', 199) . ' b c');

		$this->assertSame(str_repeat('a', 199), $name);
		$this->assertTrue(TechnicalNameHelper::isValid($name));
	}

	public function testUniqueAddsTheLowestFreeSuffix(): void {
		$this->assertSame('sales', TechnicalNameHelper::unique('sales', []));
		$this->assertSame('sales_2', TechnicalNameHelper::unique('sales', ['sales' => true]));
		$this->assertSame('sales_3', TechnicalNameHelper::unique('sales', ['sales' => true, 'sales_2' => true]));
	}

	public function testUniqueStaysWithinTheMaximumLength(): void {
		$base = str_repeat('a', 200);

		$name = TechnicalNameHelper::unique($base, [$base => true]);

		$this->assertSame(str_repeat('a', 198) . '_2', $name);
	}

	public function testAssignKeepsFreeNamesAndMakesTheRestUnique(): void {
		$names = TechnicalNameHelper::assign([
			'a' => ['name' => null, 'fallback' => 'dashboard'],
			'b' => ['name' => 'dashboard', 'fallback' => 'overview'],
			'c' => ['name' => 'sales', 'fallback' => 'sales'],
			'd' => ['name' => 'sales', 'fallback' => 'sales'],
			'e' => ['name' => 'Not Valid', 'fallback' => 'x'],
			'f' => ['name' => '', 'fallback' => 'archive'],
		], ['archive' => true]);

		$this->assertSame([
			'a' => 'dashboard_2',
			'b' => 'dashboard',
			'c' => 'sales',
			'd' => 'sales_2',
			'e' => 'not_valid',
			'f' => 'archive_2',
		], $names);
	}

	public function testPageFallback(): void {
		$this->assertSame('dashboard', TechnicalNameHelper::pageFallback(true, 'Anything'));
		$this->assertSame('team_overview', TechnicalNameHelper::pageFallback(false, 'Team overview'));
		$this->assertSame('page', TechnicalNameHelper::pageFallback(false, null));
	}

	public function testIsValid(): void {
		$this->assertTrue(TechnicalNameHelper::isValid('open_cases_2'));
		$this->assertTrue(TechnicalNameHelper::isValid(str_repeat('a', 200)));
		foreach (['', 'Sales', '2026', '_sales', 'open-cases', 'café', str_repeat('a', 201)] as $name) {
			$this->assertFalse(TechnicalNameHelper::isValid($name), $name);
		}
	}

	public function testSaveUnderFreeNameSavesTheFirstFreeName(): void {
		$saved = [];

		$name = TechnicalNameHelper::saveUnderFreeName($this->db(), 'sales', static fn (): array => ['sales' => true], static function (string $name) use (&$saved): void {
			$saved[] = $name;
		});

		$this->assertSame('sales_2', $name);
		$this->assertSame(['sales_2'], $saved);
	}

	public function testSaveUnderFreeNameTriesTheNextNameWhenAConcurrentSaveTookIt(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(3))->method('beginTransaction');
		$db->expects($this->exactly(2))->method('rollBack');
		$db->expects($this->once())->method('commit');
		$tried = [];

		$name = TechnicalNameHelper::saveUnderFreeName($db, 'sales', static fn (): array => [], static function (string $name) use (&$tried): void {
			$tried[] = $name;
			if ($name !== 'sales_3') {
				throw self::dbException(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
			}
		});

		$this->assertSame('sales_3', $name);
		$this->assertSame(['sales', 'sales_2', 'sales_3'], $tried);
	}

	public function testSaveUnderFreeNameGivesUpAfterTheLastAttempt(): void {
		$attempts = 0;

		try {
			TechnicalNameHelper::saveUnderFreeName($this->db(), 'sales', static fn (): array => [], static function () use (&$attempts): void {
				$attempts++;
				throw self::dbException(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
			});
			$this->fail('Expected a BadRequestError');
		} catch (BadRequestError $e) {
			$this->assertSame(TechnicalNameHelper::SAVE_ATTEMPTS, $attempts);
		}
	}

	public function testSaveUnderFreeNamePassesOtherErrorsOn(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('rollBack');
		$error = self::dbException(Exception::REASON_CONNECTION_LOST);

		$this->expectExceptionObject($error);
		TechnicalNameHelper::saveUnderFreeName($db, 'sales', static fn (): array => [], static function () use ($error): void {
			throw $error;
		});
	}

	/**
	 * A database error with the given reason, as the database layer throws it.
	 */
	public static function dbException(int $reason): Exception {
		return new class($reason) extends Exception {
			public function __construct(
				private readonly int $reason,
			) {
				parent::__construct('database error');
			}

			public function getReason(): ?int {
				return $this->reason;
			}
		};
	}

	private function db(): IDBConnection {
		return $this->createMock(IDBConnection::class);
	}
}
