<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\TemplateCalculationError;
use OCA\Tables\Errors\TemplatePermissionError;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class TemplateErrorLocalizationTest extends TestCase {
	/** @dataProvider errorProvider */
	public function testLocalization(string $reason, string $message, bool $permission): void {
		$error = $permission ? new TemplatePermissionError($reason) : new TemplateCalculationError($reason, 'Source');
		$l = $this->createMock(IL10N::class);
		$expectation = $l->expects($this->once())->method('t');
		if (in_array($reason, ['unknown_column', 'unbound_placeholder'], true)) {
			$expectation->with($message, ['Source']);
		} else {
			$expectation->with($message);
		}
		$expectation->willReturn('Localized message');
		$this->assertSame('Localized message', $error->localize($l));
		$this->assertSame($reason, $error->getMessage());
	}

	public static function errorProvider(): array {
		return [
			['malformed_template', 'Malformed template', false],
			['unknown_column', 'Unknown or ambiguous column: %s', false],
			['invalid_utf8', 'Invalid UTF-8 template', false],
			['unbound_placeholder', 'Unbound placeholder: %s', false],
			['structured_value', 'Unsupported structured value', false],
			['result_length', 'Calculated text exceeds maximum result length', false],
			['invalid_settings', 'Invalid calculated column settings', false],
			['template_length', 'Template must contain between 1 and 8192 bytes', false],
			['invalid_bindings', 'Stored template bindings are invalid; change the template explicitly.', false],
			['invalid_dependencies', 'Invalid calculated column dependencies.', true],
			['hidden_sources', 'Calculated column requires all source columns to be visible.', true],
		];
	}
}
