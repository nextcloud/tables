<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ColumnTypes\SuperBusiness;
use OCA\Tables\Service\ImportService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\RichText\RichText;
use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Spreadsheet;
use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\ITempManager;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ImportServiceInlineStringTest extends TestCase {
	private const TABLE_ID = 3;

	private ColumnService&MockObject $columnService;
	private RowService&MockObject $rowService;
	private ImportService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->columnService = $this->createMock(ColumnService::class);
		$this->rowService = $this->createMock(RowService::class);

		$logger = $this->createMock(LoggerInterface::class);
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')->willReturn(new SuperBusiness($logger));
		$appDataFactory = $this->createMock(IAppDataFactory::class);
		$appDataFactory->method('get')->willReturn($this->createMock(IAppData::class));

		$this->service = new ImportService(
			$this->createMock(PermissionsService::class),
			$logger,
			'alice',
			$this->createMock(IRootFolder::class),
			$this->columnService,
			$this->rowService,
			$this->createMock(TableService::class),
			$this->createMock(ViewService::class),
			$this->createMock(IUserManager::class),
			$columnsHelper,
			$this->createMock(IJobList::class),
			$this->createMock(ITempManager::class),
			$this->createMock(IFilenameValidator::class),
			$appDataFactory,
			$this->createMock(AuditLogServiceInterface::class),
		);

		$this->setProperty('tableId', self::TABLE_ID);
		$this->setProperty('createUnknownColumns', false);
	}

	private function setProperty(string $name, mixed $value): void {
		(new \ReflectionProperty(ImportService::class, $name))->setValue($this->service, $value);
	}

	private function column(int $id, string $title): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTableId(self::TABLE_ID);
		$column->setTitle($title);
		$column->setType(Column::TYPE_TEXT);
		$column->setSubtype(Column::SUBTYPE_TEXT_LINE);
		$column->setMandatory(false);
		return $column;
	}

	private function richText(string ...$parts): RichText {
		$richText = new RichText();
		foreach ($parts as $part) {
			$richText->createTextRun($part);
		}
		return $richText;
	}

	/**
	 * Inline strings and rich text runs are both read as RichText objects by PhpSpreadsheet
	 */
	private function worksheetWithRichText(): Worksheet {
		$worksheet = (new Spreadsheet())->getActiveSheet();
		$worksheet->setCellValue('A1', $this->richText('Na', 'me'));
		$worksheet->setCellValue('B1', $this->richText('Colour'));
		$worksheet->setCellValue('A2', $this->richText('App', 'le'));
		$worksheet->setCellValue('B2', $this->richText('Red'));
		$worksheet->setCellValue('A3', $this->richText('Pear'));
		$worksheet->setCellValue('B3', $this->richText('Green'));
		return $worksheet;
	}

	private function worksheetWithPlainStrings(): Worksheet {
		$worksheet = (new Spreadsheet())->getActiveSheet();
		$worksheet->fromArray([['Name', 'Colour'], ['Apple', 'Red'], ['Pear', 'Green']]);
		return $worksheet;
	}

	/**
	 * Existing columns are matched by their plain text title
	 */
	private function expectColumnsLookedUpByTitle(): void {
		$columns = [$this->column(6, 'Name'), $this->column(7, 'Colour')];
		$this->columnService->expects($this->once())
			->method('findOrCreateColumnsByTitleForTableAsArray')
			->willReturnCallback(function ($tableId, $viewId, $titles) use ($columns) {
				$this->assertSame(['Name', 'Colour'], $titles);
				return $columns;
			});
	}

	private function loop(Worksheet $worksheet): void {
		(new \ReflectionMethod(ImportService::class, 'loop'))->invoke($this->service, $worksheet);
	}

	private function preview(Worksheet $worksheet): array {
		return (new \ReflectionMethod(ImportService::class, 'getPreviewData'))->invoke($this->service, $worksheet);
	}

	public static function worksheetProvider(): array {
		return [
			'inline strings and rich text' => [true],
			'plain strings' => [false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('worksheetProvider')]
	public function testImportMatchesColumnsAndInsertsPlainText(bool $richText): void {
		$this->expectColumnsLookedUpByTitle();

		$created = [];
		$this->rowService->expects($this->exactly(2))
			->method('create')
			->willReturnCallback(function ($tableId, $viewId, $data) use (&$created) {
				$this->assertSame(self::TABLE_ID, $tableId);
				$created[] = $data;
				return $this->createMock(Row2::class);
			});

		$this->loop($richText ? $this->worksheetWithRichText() : $this->worksheetWithPlainStrings());

		$this->assertSame([
			[['columnId' => 6, 'value' => 'Apple'], ['columnId' => 7, 'value' => 'Red']],
			[['columnId' => 6, 'value' => 'Pear'], ['columnId' => 7, 'value' => 'Green']],
		], $created);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('worksheetProvider')]
	public function testPreviewReturnsPlainText(bool $richText): void {
		$this->expectColumnsLookedUpByTitle();

		$preview = $this->preview($richText ? $this->worksheetWithRichText() : $this->worksheetWithPlainStrings());

		$this->assertSame(['Name', 'Colour'], array_map(static fn (Column $column) => $column->getTitle(), $preview['columns']));
		$this->assertSame([['Apple', 'Red'], ['Pear', 'Green']], $preview['rows']);
	}
}
