<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Model\SelectionOption;
use OCA\Tables\Model\SelectionOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SelectionMultiBusinessTest extends TestCase {

	private SelectionMultiBusiness $selectionMultiBusiness;
	private Column $column;

	#[\Override]
	public function setUp(): void {
		$this->selectionMultiBusiness = new SelectionMultiBusiness($this->createMock(LoggerInterface::class));

		$selectionOptions = new SelectionOptions([
			new SelectionOption(1, 'Tag 1'),
			new SelectionOption(2, 'Tag 2'),
			new SelectionOption(5, 'Tag 5'),
		], null);

		$this->column = $this->createMock(Column::class);
		$this->column->method('getSelectionOptionsCollection')
			->willReturn($selectionOptions);
	}

	public function testParseValueAcceptsCommaSeparatedLabels(): void {
		$this->assertSame('[2,5]', $this->selectionMultiBusiness->parseValue('Tag 2, Tag 5', $this->column));
	}

	public function testCanBeParsedAcceptsCommaSeparatedLabels(): void {
		$this->assertTrue($this->selectionMultiBusiness->canBeParsed('Tag 2, Tag 5', $this->column));
	}

	public function testCanBeParsedDisplayValueAcceptsCommaSeparatedLabels(): void {
		$this->assertTrue($this->selectionMultiBusiness->canBeParsedDisplayValue('Tag 2, Tag 5', $this->column));
	}

	public function testCanBeParsedRejectsUnknownLabels(): void {
		$this->assertFalse($this->selectionMultiBusiness->canBeParsed('Tag 2, Unknown tag', $this->column));
	}

	public function testCanBeParsedAcceptsOptionIds(): void {
		$this->assertTrue($this->selectionMultiBusiness->canBeParsed([2, 5], $this->column));
	}

	public function testCanBeParsedRejectsUnknownOptionIds(): void {
		$this->assertFalse($this->selectionMultiBusiness->canBeParsed([2, 4], $this->column));
	}
}
