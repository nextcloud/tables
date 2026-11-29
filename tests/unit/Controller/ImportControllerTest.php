<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ImportController;
use OCA\Tables\Model\ImportStats;
use OCA\Tables\Service\ImportService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ImportControllerTest extends TestCase {
	private ImportController $controller;
	private ImportService&MockObject $service;
	private string $file;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->file = tempnam(sys_get_temp_dir(), 'tables-import-');
		file_put_contents($this->file, "Title\nvalue\n");

		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')
			->with('uploadfile')
			->willReturn([
				'tmp_name' => $this->file,
				'name' => 'import.csv',
				'type' => 'text/csv',
				'error' => UPLOAD_ERR_OK,
			]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->service = $this->createMock(ImportService::class);
		$this->controller = new ImportController(
			$request,
			$this->createMock(LoggerInterface::class),
			$this->service,
			'user',
			$l10n,
		);
	}

	#[\Override]
	protected function tearDown(): void {
		if (is_file($this->file)) {
			unlink($this->file);
		}
		parent::tearDown();
	}

	public static function validColumnsConfigs(): array {
		$config = [['source' => 'Title', 'target' => 'Title']];
		return [
			'empty config' => ['', []],
			'JSON array' => [json_encode($config), $config],
		];
	}

	/**
	 * @dataProvider validColumnsConfigs
	 */
	public function testUploadImportAcceptsEmptyAndValidColumnsConfig(string $columnsConfig, array $expectedConfig): void {
		$this->service->method('shouldImportAsync')
			->willReturn(false);
		$stats = new ImportStats(1, 1, 0, 1, 0, 0, 0);
		$this->service->expects($this->once())
			->method('importV2')
			->with('user', ImportService::IMPORT_TYPE_UPLOADED_FILE, $this->file, 7, null, true, $expectedConfig)
			->willReturn($stats);

		$response = $this->controller->importV2UploadInTable(7, true, $columnsConfig);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['async' => false, 'result' => $stats], $response->getData());
	}

	public static function uploadEndpoints(): array {
		return [
			'legacy table import' => [static fn (ImportController $controller) => $controller->importUploadInTable(7, true, 'not-json')],
			'table import' => [static fn (ImportController $controller) => $controller->importV2UploadInTable(7, true, 'not-json')],
			'legacy view import' => [static fn (ImportController $controller) => $controller->importUploadInView(7, true, 'not-json')],
			'view import' => [static fn (ImportController $controller) => $controller->importV2UploadInView(7, true, 'not-json')],
		];
	}

	/**
	 * @dataProvider uploadEndpoints
	 */
	public function testInvalidColumnsConfigReturnsBadRequest(\Closure $call): void {
		$this->service->expects($this->never())->method('import');
		$this->service->expects($this->never())->method('importV2');
		$this->service->expects($this->never())->method('scheduleImport');

		$response = $call($this->controller);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('columnsConfig must be a JSON array', $response->getData()['message']);
	}

	public function testColumnsConfigMustBeAJsonArray(): void {
		$response = $this->controller->importV2UploadInTable(7, true, '{}');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
