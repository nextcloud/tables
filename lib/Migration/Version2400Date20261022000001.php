<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCA\Tables\Db\Page;
use OCA\Tables\Helper\TechnicalNameHelper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds a technical name to pages and gives every page one that is unique within its
 * application, deciding duplicates by page id: start pages get `dashboard`, other pages
 * a name made from their title, else `page_<id>`.
 * {@see Version2400Date20261022000002} then requires it.
 */
class Version2400Date20261022000001 extends SimpleMigrationStep {
	private const TABLE = 'tables_contexts_page';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('technical_name')) {
			return null;
		}
		$table->addColumn('technical_name', Types::STRING, ['notnull' => false, 'length' => TechnicalNameHelper::MAX_LENGTH]);
		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'context_id', 'page_type', 'title', 'technical_name')
			->from(self::TABLE)
			->orderBy('context_id')
			->addOrderBy('id');
		$result = $select->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$names = self::backfillNames($rows);
		if ($names === []) {
			return;
		}

		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE)
			->set('technical_name', $update->createParameter('technicalName'))
			->where($update->expr()->eq('id', $update->createParameter('pageId')));

		$this->db->beginTransaction();
		try {
			foreach ($names as $pageId => $technicalName) {
				$update->setParameter('technicalName', $technicalName);
				$update->setParameter('pageId', $pageId, IQueryBuilder::PARAM_INT);
				$update->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * The new technical name of every page row that needs one, by page id. Within an
	 * application the lower page id keeps a contested name.
	 *
	 * @param list<array<string, mixed>> $rows page rows
	 * @return array<int, string>
	 */
	public static function backfillNames(array $rows): array {
		usort($rows, static fn (array $a, array $b): int => [(int)$a['context_id'], (int)$a['id']] <=> [(int)$b['context_id'], (int)$b['id']]);

		$pagesByContext = [];
		foreach ($rows as $row) {
			$pageId = (int)$row['id'];
			$title = is_string($row['title'] ?? null) ? $row['title'] : '';
			$isStartPage = $row['page_type'] === Page::TYPE_STARTPAGE;
			$fallback = $isStartPage || preg_match('/[a-z0-9]/i', $title) === 1
				? TechnicalNameHelper::pageFallback($isStartPage, $title)
				: 'page_' . $pageId;
			$pagesByContext[(int)$row['context_id']][$pageId] = [
				'name' => is_string($row['technical_name'] ?? null) ? $row['technical_name'] : null,
				'fallback' => $fallback,
			];
		}

		$changes = [];
		foreach ($pagesByContext as $pages) {
			foreach (TechnicalNameHelper::assign($pages) as $pageId => $technicalName) {
				if ($pages[$pageId]['name'] !== $technicalName) {
					$changes[$pageId] = $technicalName;
				}
			}
		}
		return $changes;
	}
}
