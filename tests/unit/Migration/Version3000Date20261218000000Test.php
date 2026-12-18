<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use PHPUnit\Framework\TestCase;

final class Version3000Date20261218000000Test extends TestCase {
	public function testLeavesUniqueSlugsAlone(): void {
		$this->assertSame([], Version3000Date20261218000000::instanceUniqueSlugs([
			['id' => 1, 'slug' => 'crm'],
			['id' => 2, 'slug' => 'application_2'],
		]));
	}

	public function testTheOldestApplicationKeepsASharedSlug(): void {
		$this->assertSame([2 => 'application_2', 5 => 'application_5'], Version3000Date20261218000000::instanceUniqueSlugs([
			['id' => 1, 'slug' => 'crm'],
			['id' => 2, 'slug' => 'crm'],
			['id' => 3, 'slug' => 'sales'],
			['id' => 5, 'slug' => 'crm'],
		]));
	}

	public function testAddsASuffixWhenTheDefaultIsTaken(): void {
		$this->assertSame([2 => 'application_2_2'], Version3000Date20261218000000::instanceUniqueSlugs([
			['id' => 1, 'slug' => 'crm'],
			['id' => 2, 'slug' => 'crm'],
			['id' => 3, 'slug' => 'application_2'],
		]));
	}
}
