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
 * Makes the slugs of applications and their nodes NOT NULL and unique,
 * after Version3000Date20261215000000 filled them in. An application's slug is
 * unique for its owner, a node's slug within its application.
 *
 * Development builds ran this step as Version2500Date20261026000001; it changes
 * the columns and adds the indexes only when they are not there yet, so it does
 * nothing there.
 */
#[ModifyColumn(table: 'tables_contexts_context', name: 'slug', type: ColumnType::STRING, description: 'set to NOT NULL')]
#[ModifyColumn(table: 'tables_contexts_rel_context_node', name: 'slug', type: ColumnType::STRING, description: 'set to NOT NULL')]
#[AddIndex(table: 'tables_contexts_context', type: IndexType::UNIQUE, description: 'owner_type + owner_id + slug (tables_ctx_owner_slug_uq)')]
#[AddIndex(table: 'tables_contexts_rel_context_node', type: IndexType::UNIQUE, description: 'context_id + slug (tables_ctx_node_slug_uq)')]
class Version3000Date20261215000001 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$uniqueIndexes = [
			'tables_contexts_context' => [['owner_type', 'owner_id', 'slug'], 'tables_ctx_owner_slug_uq'],
			'tables_contexts_rel_context_node' => [['context_id', 'slug'], 'tables_ctx_node_slug_uq'],
		];
		foreach ($uniqueIndexes as $tableName => [$columns, $indexName]) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$table = $schema->getTable($tableName);
			$slug = $table->getColumn('slug');
			if (!$slug->getNotnull()) {
				$slug->setNotnull(true);
			}
			if (!$table->hasIndex($indexName)) {
				$table->addUniqueIndex($columns, $indexName);
			}
		}

		return $schema;
	}
}
