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
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\ITempManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ImportServiceRichTextTest extends TestCase {
	private function richText(string $text): RichText {
		$richText = new RichText();
		$richText->createText($text);
		return $richText;
	}

	public function testLoopImportsRichTextStringsAsPlainStrings(): void {
		$column = new Column();
		$column->setId(6);
		$column->setTitle('Title');
		$column->setType(Column::TYPE_TEXT);
		$column->setSubtype(Column::SUBTYPE_TEXT_LINE);
		$column->setMandatory(false);

		$columnService = $this->createMock(ColumnService::class);
		$columnService->expects($this->once())
			->method('findOrCreateColumnsByTitleForTableAsArray')
			->willReturnCallback(function ($tableId, $viewId, $titles, $dataTypes, $userId, $createUnknownColumns, &$countCreatedColumns, &$countMatchingColumns) use ($column) {
				$this->assertSame(3, $tableId);
				$this->assertSame(['Title'], $titles);
				$countMatchingColumns = 1;
				return [$column];
			});

		$rowService = $this->createMock(RowService::class);
		$rowService->expects($this->once())
			->method('create')
			->with(3, null, [['columnId' => 6, 'value' => 'row 0']], 'alice')
			->willReturn($this->createMock(Row2::class));

		$logger = $this->createMock(LoggerInterface::class);
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')
			->willReturn(new SuperBusiness($logger));

		$appDataFactory = $this->createMock(IAppDataFactory::class);
		$appDataFactory->method('get')->willReturn($this->createMock(IAppData::class));

		$service = new ImportService(
			$this->createMock(PermissionsService::class),
			$logger,
			'alice',
			$this->createMock(IRootFolder::class),
			$columnService,
			$rowService,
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

		$reflection = new \ReflectionClass(ImportService::class);
		$tableIdProperty = $reflection->getProperty('tableId');
		$tableIdProperty->setValue($service, 3);
		$createUnknownColumnsProperty = $reflection->getProperty('createUnknownColumns');
		$createUnknownColumnsProperty->setValue($service, false);

		$spreadsheet = new Spreadsheet();
		$worksheet = $spreadsheet->getActiveSheet();
		$worksheet->setCellValue('A1', $this->richText('Title'));
		$worksheet->setCellValue('A2', $this->richText('row 0'));

		$loop = $reflection->getMethod('loop');
		$loop->invoke($service, $worksheet);
	}
}
