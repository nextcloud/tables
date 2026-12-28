<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/** @template-extends QBMapper<RowSleeve> */
class RowSleeveMapper extends QBMapper {
	protected string $table = 'tables_row_sleeves';

	public function __construct(
		IDBConnection $db,
		protected LoggerInterface $logger,
	) {
		parent::__construct($db, $this->table, RowSleeve::class);
	}

	/**
	 * @param RowSleeve $entity
	 * @return RowSleeve
	 */
	public function insert(Entity $entity): Entity {
		$entity->assignUuid();
		return parent::insert($entity);
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function find(int $id): RowSleeve {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findByUuid(string $uuid): RowSleeve {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->table)
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)));
		return $this->findEntity($qb);
	}

	/**
	 * Keeps an archived UUID unless another row already has it, in which case
	 * the imported row gets a new one.
	 *
	 * @throws Exception
	 */
	public function insertImported(RowSleeve $sleeve, ?string $archivedUuid): RowSleeve {
		// Look the UUID up rather than running into the unique index, because the
		// import runs inside a transaction that a constraint violation would cancel.
		if ($archivedUuid !== null) {
			try {
				$this->findByUuid($archivedUuid);
			} catch (DoesNotExistException) {
				$sleeve->setUuid($archivedUuid);
			}
		}
		return $this->insert($sleeve);
	}

	/**
	 * @param int[] $ids
	 * @return RowSleeve[]
	 * @throws Exception
	 */
	public function findMultiple(array $ids): array {
		$sleeveAlias = 'sleeves';
		$qb = $this->db->getQueryBuilder();
		$qb->select(
			$sleeveAlias . '.id',
			$sleeveAlias . '.uuid',
			$sleeveAlias . '.table_id',
			$sleeveAlias . '.created_by',
			$sleeveAlias . '.created_at',
			$sleeveAlias . '.last_edit_by',
			$sleeveAlias . '.last_edit_at',
		)
			->from($this->table, $sleeveAlias)
			->where($qb->expr()->in($sleeveAlias . '.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function findNext(int $offsetId = -1): RowSleeve {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->gt('id', $qb->createNamedParameter($offsetId)))
			->setMaxResults(1)
			->orderBy('id', 'ASC');

		return $this->findEntity($qb);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, true> the ids of the rows that exist, as keys
	 * @throws Exception
	 */
	public function findExistingIds(array $ids): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->in('id', $qb->createParameter('chunk')));

		$existing = [];
		foreach (array_chunk(array_values(array_unique($ids)), Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('chunk', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while (($id = $result->fetchOne()) !== false) {
				$existing[(int)$id] = true;
			}
			$result->closeCursor();
		}
		return $existing;
	}

	/**
	 * @param int $sleeveId
	 * @throws Exception
	 */
	public function deleteById(int $sleeveId) {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($sleeveId, IQueryBuilder::PARAM_INT))
			);
		$qb->executeStatement();
	}

	/**
	 * @param int $tableId
	 * @return int Effected rows
	 * @throws Exception
	 */
	public function deleteAllForTable(int $tableId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where(
				$qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT))
			);
		return $qb->executeStatement();
	}

	/**
	 * @param int $tableId
	 * @return int
	 */
	public function countRows(int $tableId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'counter'));
		$qb->from($this->table, 't1');
		$qb->where(
			$qb->expr()->eq('table_id', $qb->createNamedParameter($tableId))
		);

		try {
			$result = $this->findOneQuery($qb);
			return (int)$result['counter'];
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->warning('Exception occurred: ' . $e->getMessage() . ' Will return 0.');
			return 0;
		}
	}

	/**
	 * @param int[] $tableIds
	 * @return array<int, int>
	 */
	public function countRowsByTableIds(array $tableIds): array {
		if (empty($tableIds)) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('table_id')
			->selectAlias($qb->func()->count('*'), 'counter')
			->from($this->table)
			->where($qb->expr()->in('table_id', $qb->createParameter('tableIds')))
			->groupBy('table_id');

		$counts = [];
		foreach (array_chunk($tableIds, Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('tableIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			try {
				$result = $qb->executeQuery();
				while ($row = $result->fetchAssociative()) {
					$counts[(int)$row['table_id']] = (int)$row['counter'];
				}
				$result->closeCursor();
			} catch (Exception $e) {
				$this->logger->warning('Exception occurred: ' . $e->getMessage() . ' Will skip chunk.');
			}
		}
		return $counts;
	}

	/**
	 * @param int[] $tableIds
	 *
	 * @return RowSleeve[]
	 */
	public function findAllByTableIds(array $tableIds): array {
		if (empty($tableIds)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->in('table_id', $qb->createNamedParameter($tableIds, IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}
}
