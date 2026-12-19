<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Makes the slug of an application unique on the instance, so a slug names one
 * application for everyone who can open it.
 *
 * A database that made the slug unique per owner can hold the same slug for
 * applications of different owners. The oldest of them keeps the slug, the
 * others get application_<id>, before the index per owner is replaced by one on
 * the slug alone.
 *
 * Changes slugs, drops and adds the index only when needed, so running it again
 * changes nothing.
 */
#[DataCleansing(table: 'tables_contexts_context', description: 'an application whose slug an older application has gets "application_<id>"')]
#[DropIndex(table: 'tables_contexts_context', type: IndexType::UNIQUE, description: 'owner_type + owner_id + slug (tables_ctx_owner_slug_uq), when present')]
#[AddIndex(table: 'tables_contexts_context', type: IndexType::UNIQUE, description: 'slug (tables_ctx_slug_uq)')]
class Version3000Date20261218000000 extends SimpleMigrationStep {
	private const CONTEXT_TABLE = 'tables_contexts_context';
	private const OWNER_INDEX = 'tables_ctx_owner_slug_uq';
	private const SLUG_INDEX = 'tables_ctx_slug_uq';

	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::CONTEXT_TABLE) || $schema->getTable(self::CONTEXT_TABLE)->hasIndex(self::SLUG_INDEX)) {
			return;
		}

		$select = $this->connection->getQueryBuilder();
		$select->select('id', 'slug')
			->from(self::CONTEXT_TABLE)
			->orderBy('id');
		$result = $select->executeQuery();
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();

		$update = $this->connection->getQueryBuilder();
		$update->update(self::CONTEXT_TABLE)
			->set('slug', $update->createParameter('slug'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		$slugs = self::instanceUniqueSlugs($rows);
		foreach ($slugs as $contextId => $slug) {
			$update->setParameter('slug', $slug);
			$update->setParameter('id', $contextId, IQueryBuilder::PARAM_INT);
			$update->executeStatement();
		}
		if ($slugs !== []) {
			$output->info('Version3000Date20261218000000: gave ' . count($slugs) . ' applications a new slug, because an older application has theirs.');
		}
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::CONTEXT_TABLE)) {
			return $schema;
		}

		$table = $schema->getTable(self::CONTEXT_TABLE);
		if ($table->hasIndex(self::OWNER_INDEX)) {
			$table->dropIndex(self::OWNER_INDEX);
		}
		if (!$table->hasIndex(self::SLUG_INDEX)) {
			$table->addUniqueIndex(['slug'], self::SLUG_INDEX);
		}

		return $schema;
	}

	/**
	 * The new slugs for applications whose slug an application with a lower id
	 * has: application_<id>, with a suffix _2, _3, ... when that is taken too.
	 *
	 * @param list<array{id: int|string, slug: string}> $rows ordered by id
	 * @return array<int, string> the new slug by application id
	 */
	public static function instanceUniqueSlugs(array $rows): array {
		$taken = [];
		foreach ($rows as $row) {
			$taken[$row['slug']] = true;
		}

		$seen = [];
		$slugs = [];
		foreach ($rows as $row) {
			if (!isset($seen[$row['slug']])) {
				$seen[$row['slug']] = true;
				continue;
			}
			$base = 'application_' . (int)$row['id'];
			$slug = $base;
			for ($suffix = 2; isset($taken[$slug]); $suffix++) {
				$slug = $base . '_' . $suffix;
			}
			$taken[$slug] = true;
			$slugs[(int)$row['id']] = $slug;
		}
		return $slugs;
	}
}
