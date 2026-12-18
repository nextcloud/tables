<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

final class ContextSchemeOpenApiTest extends TestCase {
	public function testTheMenuOfASchemeImportDescribesTheFieldsOfItsEntries(): void {
		$spec = json_decode(file_get_contents(__DIR__ . '/../../../openapi.json'), true, 512, JSON_THROW_ON_ERROR);
		$operation = $spec['paths']['/ocs/v2.php/apps/tables/api/2/contexts/{contextId}/scheme/import']['post'];
		$menu = $operation['requestBody']['content']['application/json']['schema']['properties']['menu'];
		$this->assertSame(['$ref' => '#/components/schemas/MenuSchemeItem'], $menu['items']);

		$item = $spec['components']['schemas']['MenuSchemeItem'];
		$this->assertArrayNotHasKey('required', $item);
		$this->assertSame(['type' => 'integer', 'format' => 'int64', 'nullable' => true], $item['properties']['parent']);
		$this->assertSame(['type' => 'string', 'nullable' => true], $item['properties']['title']);
		$this->assertSame(['type' => 'string'], $item['properties']['displayTitle']);
		$this->assertSame('#/components/schemas/MenuSchemeTarget', $item['properties']['target']['allOf'][0]['$ref']);

		$targets = array_map(static fn (array $target): array => $target['required'], $spec['components']['schemas']['MenuSchemeTarget']['anyOf']);
		$this->assertSame([['page'], ['table'], ['view'], ['url']], $targets);
	}
}
