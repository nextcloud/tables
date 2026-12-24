<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextNodeRelation;
use PHPUnit\Framework\TestCase;

final class ContextSlugTest extends TestCase {
	public function testOnlyTheAutomaticFormIsADefaultApplicationSlug(): void {
		foreach (['application_7' => true, 'application_123456' => true, 'application' => false, 'application_' => false, 'application_7a' => false, 'application_7_2' => false, 'my_application_7' => false, 'table_7' => false] as $slug => $isDefault) {
			$this->assertSame($isDefault, Context::isDefaultSlug($slug), $slug);
		}
	}

	public function testOnlyTheAutomaticFormsAreDefaultNodeSlugs(): void {
		foreach (['table_7' => true, 'view_7' => true, 'table_123456' => true, 'table' => false, 'view_' => false, 'table_7a' => false, 'table_7_2' => false, 'my_view_7' => false, 'application_7' => false, 'page_7' => false] as $slug => $isDefault) {
			$this->assertSame($isDefault, ContextNodeRelation::isDefaultSlug($slug), $slug);
		}
	}
}
