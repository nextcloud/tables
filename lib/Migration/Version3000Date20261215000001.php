<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Makes the slugs of applications and their nodes NOT NULL after
 * Version3000Date20261215000000 filled them in, makes an application's slug
 * unique on the instance and a node's slug unique within its application.
 *
 * Changes the columns and adds the index only when they are not there yet,
 * so running it again changes nothing.
 */
#[ModifyColumn(table: 'tables_contexts_context', name: 'slug', type: ColumnType::STRING, description: 'set to NOT NULL')]
#[ModifyColumn(table: 'tables_contexts_rel_context_node', name: 'slug', type: ColumnType::STRING, description: 'set to NOT NULL')]
#[AddIndex(table: 'tables_contexts_context', type: IndexType::UNIQUE, description: 'slug (tables_ctx_slug_uq)')]
#[AddIndex(table: 'tables_contexts_rel_context_node', type: IndexType::UNIQUE, description: 'context_id + slug (tables_ctx_node_slug_uq)')]
class Version3000Date20261215000001 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		foreach (['tables_contexts_context', 'tables_contexts_rel_context_node'] as $tableName) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$slug = $schema->getTable($tableName)->getColumn('slug');
			if (!$slug->getNotnull()) {
				$slug->setNotnull(true);
			}
		}

		if ($schema->hasTable('tables_contexts_context')) {
			$table = $schema->getTable('tables_contexts_context');
			if (!$table->hasIndex('tables_ctx_slug_uq')) {
				$table->addUniqueIndex(['slug'], 'tables_ctx_slug_uq');
			}
		}

		if ($schema->hasTable('tables_contexts_rel_context_node')) {
			$table = $schema->getTable('tables_contexts_rel_context_node');
			if (!$table->hasIndex('tables_ctx_node_slug_uq')) {
				$table->addUniqueIndex(['context_id', 'slug'], 'tables_ctx_node_slug_uq');
			}
		}

		return $schema;
	}
}
