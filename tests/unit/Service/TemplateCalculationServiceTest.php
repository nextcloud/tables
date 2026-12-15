<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Tables\Service\TemplateCalculationService;
use PHPUnit\Framework\TestCase;

class TemplateCalculationServiceTest extends TestCase {
	public function testUnknownReferenceHasStableReasonAndLocalizedMessage(): void {
		try {
			(new TemplateCalculationService())->bind('{Missing}', [1 => 'Name']);
			$this->fail('Expected an invalid reference error');
		} catch (\OCA\Tables\Errors\TemplateCalculationError $e) {
			$this->assertSame('unknown_column', $e->reason);
			$this->assertSame('Missing', $e->reference);
			$l = $this->createMock(\OCP\IL10N::class);
			$l->expects($this->once())->method('t')
				->with('Unknown or ambiguous column: %s', ['Missing'])
				->willReturn('Unbekannte oder mehrdeutige Spalte: Missing');
			$this->assertSame('Unbekannte oder mehrdeutige Spalte: Missing', $e->localize($l));
			$this->assertSame('unknown_column', $e->getMessage());
		}
	}

	public function testCalculation(): void {
		$service = new TemplateCalculationService();
		$template = '{Vorname} {Name} - ({Abteilung})';
		$bindings = $service->bind($template, [12 => 'Vorname', 13 => 'Name', 14 => 'Abteilung']);
		$this->assertSame('Anna Müller - (IT)', $service->calculate($template, $bindings, [12 => 'Anna', 13 => 'Müller', 14 => 'IT']));
		$this->assertSame('Anna Schmidt - (IT)', $service->calculate($template, $bindings, [12 => 'Anna', 13 => 'Schmidt', 14 => 'IT']));
	}

	public function testLiteralAndEmptyValues(): void {
		$service = new TemplateCalculationService();
		$this->assertSame('{Other}/0//false', $service->calculate('{A}/{B}/{C}/{D}', ['A' => 1, 'B' => 2, 'C' => 3, 'D' => 4], [1 => '{Other}', 2 => 0, 4 => false]));
	}

	public function testUnknownColumn(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->bind('{Unknown}', [1 => 'Name']);
	}

	public function testAmbiguousColumn(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->bind('{Name}', [1 => 'Name', 2 => 'Name']);
	}
	public function testSparseCellsAndRepeatedReferences(): void {
		$service = new TemplateCalculationService();
		$this->assertSame('Anna /  / Anna', $service->calculateFromCells(
			'{First} / {Last} / {First}',
			['First' => 12, 'Last' => 13],
			[['columnId' => 12, 'value' => 'Anna']],
		));
	}

	public function testMalformedTemplate(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->bind('{First', [12 => 'First']);
	}

	public function testStructuredValueRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->calculate('{First}', ['First' => 12], [12 => ['Anna']]);
	}

	public function testProjectionRequiresEverySourceColumn(): void {
		$service = new TemplateCalculationService();
		$template = '{First} {Last}';
		$bindings = ['First' => 12, 'Last' => 13];

		$this->assertTrue($service->canExpose($template, $bindings, [12, 13, 14]));
		$this->assertFalse($service->canExpose($template, $bindings, [12, 14]));
		$this->assertFalse($service->canExpose($template, ['First' => 12], [12, 13, 14]));
		$this->assertFalse($service->canExpose('{First', $bindings, [12, 13]));
		$this->assertFalse($service->canExpose($template, ['First' => 12, 'Last' => '13'], [12, 13]));
	}

	public function testRowCalculationReplacesExistingResult(): void {
		$column = new \OCA\Tables\Db\Column();
		$column->setId(14);
		$column->setType('text');
		$column->setSubtype('template');
		$column->setCustomSettings(json_encode([
			'template' => '{First} {Last}',
			'bindings' => ['First' => 12, 'Last' => 13],
		], JSON_THROW_ON_ERROR));

		$row = new \OCA\Tables\Db\Row2();
		$row->addCell(12, 'Anna');
		$row->addCell(13, 'Müller');
		$row->addCell(14, 'Old result');
		$row->markAsLoaded();

		(new TemplateCalculationService())->calculateRow($row, array_merge([$column], array_map(static function ($id) {
			$source = new \OCA\Tables\Db\Column();
			$source->setId($id);
			$source->setType('text');
			$source->setSubtype('line');
			return $source;
		}, array_values($column->getCustomSettingsArray()['bindings']))));

		$this->assertSame([['columnId' => 14, 'value' => 'Anna Müller']], $row->getChangedCells());
	}

	/** @dataProvider numericTextProvider */
	public function testNumericLookingTextChangesArePersistable(string $before, string $after): void {
		$row = new \OCA\Tables\Db\Row2();
		$row->addCell(12, $before);
		$row->addCell(14, $before);
		$row->markAsLoaded();
		$column = new \OCA\Tables\Db\Column();
		$column->setId(14);
		$column->setType('text');
		$column->setSubtype('template');
		$column->setCustomSettings(json_encode(['template' => '{Code}', 'bindings' => ['Code' => 12]], JSON_THROW_ON_ERROR));
		$row->insertOrUpdateCell(['columnId' => 12, 'value' => $after]);
		(new TemplateCalculationService())->calculateRow($row, array_merge([$column], array_map(static function ($id) {
			$source = new \OCA\Tables\Db\Column();
			$source->setId($id);
			$source->setType('text');
			$source->setSubtype('line');
			return $source;
		}, array_values($column->getCustomSettingsArray()['bindings']))));
		$this->assertSame([$after, $after], array_column($row->getChangedCells(), 'value'));
	}

	public static function numericTextProvider(): array {
		return [['01', '1'], ['00123', '123'], ['1.00', '1.0'], ['0', '00']];
	}
	/** @dataProvider invalidBindingProvider */
	public function testStoredBindingsRejectInvalidSources(array $bindings, int $sourceTable, string $subtype): void {
		$source = new \OCA\Tables\Db\Column();
		$source->setId(12);
		$source->setTableId($sourceTable);
		$source->setType('text');
		$source->setSubtype($subtype);
		$target = new \OCA\Tables\Db\Column();
		$target->setId(14);
		$target->setTableId(1);
		$target->setType('text');
		$target->setSubtype('template');
		$target->setCustomSettings(json_encode(['template' => '{Code}', 'bindings' => $bindings], JSON_THROW_ON_ERROR));
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->validatedSettings($target, [$source, $target]);
	}

	public static function invalidBindingProvider(): array {
		return [
			'missing' => [['Code' => 99], 1, 'line'],
			'foreign table' => [['Code' => 12], 2, 'line'],
			'self' => [['Code' => 14], 1, 'line'],
			'computed' => [['Code' => 12], 1, 'template'],
			'rich text' => [['Code' => 12], 1, 'rich'],
			'extra' => [['Code' => 12, 'Unused' => 12], 1, 'line'],
			'string ID' => [['Code' => '12'], 1, 'line'],
		];
	}

	public function testResultByteLimit(): void {
		$service = new TemplateCalculationService();
		$value = str_repeat('ä', 32767);
		$this->assertSame($value . '!', $service->calculate('{A}!', ['A' => 1], [1 => $value]));
		$this->expectException(InvalidArgumentException::class);
		$service->calculate('{A}!!', ['A' => 1], [1 => $value]);
	}

	public function testRepeatedPlaceholderCannotAmplifyBeyondLimit(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TemplateCalculationService())->calculate('{A}{A}', ['A' => 1], [1 => str_repeat('x', 32768)]);
	}
	public function testSparseCellsUseDefaultsButStoredValuesWin(): void {
		$source = new \OCA\Tables\Db\Column();
		$source->setId(12);
		$source->setType('text');
		$source->setSubtype('line');
		$source->setTextDefault('Nord');
		$number = new \OCA\Tables\Db\Column();
		$number->setId(13);
		$number->setType('number');
		$number->setNumberDefault(0);
		$service = new TemplateCalculationService();
		$bindings = ['Firma' => 12, 'Nummer' => 13];
		$this->assertSame('Nord/0', $service->calculateFromCells('{Firma}/{Nummer}', $bindings, [], [$source, $number]));
		$this->assertSame('/7', $service->calculateFromCells('{Firma}/{Nummer}', $bindings, [
			['columnId' => 12, 'value' => ''], ['columnId' => 13, 'value' => 7],
		], [$source, $number]));
		$source->setTextDefault('Süd');
		$this->assertSame('Süd/0', $service->calculateFromCells('{Firma}/{Nummer}', $bindings, [], [$source, $number]));
		$this->assertSame('Individuell/0', $service->calculateFromCells('{Firma}/{Nummer}', $bindings, [
			['columnId' => 12, 'value' => 'Individuell'],
		], [$source, $number]));
	}

	public function testDynamicDateDefaultsAreNotLiteralResults(): void {
		$source = new \OCA\Tables\Db\Column();
		$source->setId(12);
		$source->setType('datetime');
		$service = new TemplateCalculationService();
		foreach (['now', 'today', 'none', ''] as $default) {
			$source->setDatetimeDefault($default);
			$this->assertSame('[]', $service->calculateFromCells('[{Date}]', ['Date' => 12], [], [$source]));
		}
	}

}
