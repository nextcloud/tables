<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends RowCellMapperSuper<RowCellRelation, int|null, int|null> */
class RowCellRelationMapper extends RowCellMapperSuper {
	protected string $table = 'tables_row_cells_relation';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, RowCellRelation::class);
	}

	/**
	 * @inheritDoc
	 */
	public function hasMultipleValues(): bool {
		return false;
	}

	/**
	 * @inheritDoc
	 */
	public function getDbParamType() {
		return IQueryBuilder::PARAM_INT;
	}

	/**
	 * Removes the relation cells that point at the row.
	 *
	 * @throws Exception
	 */
	public function deleteAllPointingToRow(int $rowId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('value', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Removes the relation cells that point at a row of the table. Runs before the table's
	 * rows are deleted.
	 *
	 * @throws Exception
	 */
	public function deleteAllPointingToTable(int $tableId): void {
		$qb = $this->db->getQueryBuilder();
		$rowsOfTable = $this->db->getQueryBuilder();
		$rowsOfTable->select('id')
			->from('tables_row_sleeves')
			->where($rowsOfTable->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$qb->delete($this->tableName)
			->where($qb->expr()->in('value', $qb->createFunction($rowsOfTable->getSQL())));
		$qb->executeStatement();
	}
}
