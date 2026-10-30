<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OCA\Tables\Migration\Version2400Date20261030010000;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;

/**
 * The parent columns of widgets, against the database.
 */
class Version2400Date20261030010000Test extends DatabaseTestCase {
	public function testTheWidgetTableHasNullableParentColumnsAndASecondRunChangesNothing(): void {
		$schema = new SchemaWrapper($this->connection);
		$table = $schema->getTable('tables_contexts_widget');

		$this->assertFalse($table->getColumn('parent_id')->getNotnull());
		$this->assertFalse($table->getColumn('parent_tab')->getNotnull());
		$this->assertNull((new Version2400Date20261030010000())->changeSchema(new NullOutput(), fn () => $schema, []));
	}
}
