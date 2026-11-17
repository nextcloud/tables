<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Helper\UserHelper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\Cache\CappedMemoryCache;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Table> */
class TableMapper extends QBMapper {
	private const DB_CHUNK_SIZE = 1_000;

	protected string $table = 'tables_tables';
	protected CappedMemoryCache $cache;
	public function __construct(
		IDBConnection $db,
		private readonly UserHelper $userHelper,
	) {
		parent::__construct($db, $this->table, Table::class);
		$this->cache = new CappedMemoryCache();
	}

	/**
	 * @param int $id
	 *
	 * @return Table
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function find(int $id): Table {
		$cacheKey = (string)$id;
		if (!isset($this->cache[$cacheKey])) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->table)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
			$entity = $this->findEntity($qb);
			$this->cache[$cacheKey] = $entity;
		}
		return $this->cache[$cacheKey];
	}

	/**
	 * @param string $uuid
	 * @return Table
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function findByUuid(string $uuid): Table {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid, IQueryBuilder::PARAM_STR)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function findForUpdate(int $id): Table {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
			$qb->forUpdate();
		}
		$table = $this->findEntity($qb);
		$this->cache[(string)$id] = $table;
		return $table;
	}

	/**
	 * @return Table[]
	 * @throws Exception
	 */
	public function findAllByTeamId(string $teamId, ?string $ownerUserId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_STR)));
		if ($ownerUserId !== null) {
			$qb->andWhere($qb->expr()->eq('ownership', $qb->createNamedParameter($ownerUserId, IQueryBuilder::PARAM_STR)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * @return string[]
	 * @throws Exception
	 */
	public function findTeamIdsByOwner(string $ownerUserId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('team_id')
			->from($this->table)
			->where($qb->expr()->eq('ownership', $qb->createNamedParameter($ownerUserId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->isNotNull('team_id'));
		$result = $qb->executeQuery();
		$teamIds = $result->fetchFirstColumn();
		$result->closeCursor();
		return $teamIds;
	}

	/**
	 * @param string[] $userIds
	 * @return string[]
	 * @throws Exception
	 */
	public function findTeamTableOwners(array $userIds): array {
		if ($userIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('ownership')
			->from($this->table)
			->where($qb->expr()->in('ownership', $qb->createParameter('owners')))
			->andWhere($qb->expr()->isNotNull('team_id'));

		$owners = [];
		foreach (array_chunk(array_unique($userIds), Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('owners', $chunk, IQueryBuilder::PARAM_STR_ARRAY);
			$result = $qb->executeQuery();
			$owners[] = $result->fetchFirstColumn();
			$result->closeCursor();
		}
		return array_merge(...$owners);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, Table> indexed by table id
	 */
	public function findMany(array $ids): array {
		$missing = [];
		$result = [];
		foreach ($ids as $id) {
			$cacheKey = (string)$id;
			if (isset($this->cache[$cacheKey])) {
				$result[$id] = $this->cache[$cacheKey];
			} else {
				$missing[$id] = true;
			}
		}

		if (!$missing) {
			return $result;
		}

		$missing = array_keys($missing);
		foreach (array_chunk($missing, 1000) as $missingChunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->table)
				->where($qb->expr()->in('id', $qb->createNamedParameter($missingChunk, IQueryBuilder::PARAM_INT_ARRAY)));

			foreach ($this->findEntities($qb) as $entity) {
				$id = $entity->getId();
				$this->cache[(string)$id] = $entity;
				$result[$id] = $entity;
			}
		}
		return $result;
	}

	/**
	 * @param string|null $userId
	 * @return Table[]
	 * @throws Exception
	 */
	public function findAll(?string $userId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table);
		if ($userId !== null && $userId !== '') {
			$qb->where($qb->expr()->eq('ownership', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		}
		$entities = $this->findEntities($qb);
		foreach ($entities as $entity) {
			$this->cache[(string)$entity->getId()] = $entity;
		}
		return $entities;
	}

	/**
	 * @throws Exception
	 */
	public function findByExternalIdAndToken(int $externalId, string $shareToken): ?Table {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('external_id', $qb->createNamedParameter($externalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_token', $qb->createNamedParameter($shareToken, IQueryBuilder::PARAM_STR)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function isFederated(int $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('external_id'))
			->andWhere($qb->expr()->isNotNull('share_token'));
		$result = $qb->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();
		return $exists;
	}

	/**
	 * @throws Exception
	 */
	public function search(?string $term = null, ?string $userId = null, ?int $limit = null, ?int $offset = null): array {
		$qb = $this->db->getQueryBuilder();
		$shareQueryTablesSharedViaUser = $this->db->getQueryBuilder();
		$shareQueryTablesSharedViaGroup = $this->db->getQueryBuilder();
		$userGroups = $userId ? $this->userHelper->getGroupIdsForUser($userId) : [];

		// get table ids, that are shared with the given user
		// only makes sense if a user is given, otherwise will always get all shares doubled
		if ($userId) {
			$shareQueryTablesSharedViaUser->selectDistinct('node_id')
				->from('tables_shares')
				->andWhere($qb->expr()->eq('node_type', $qb->createNamedParameter('table', IQueryBuilder::PARAM_STR)))
				->andWhere($qb->expr()->eq('receiver_type', $qb->createNamedParameter('user', IQueryBuilder::PARAM_STR)))
				->andWhere($qb->expr()->eq('receiver', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));

			if ($userGroups) {
				$shareQueryTablesSharedViaGroup->selectDistinct('node_id')
					->from('tables_shares')
					->andWhere($qb->expr()->eq('node_type', $qb->createNamedParameter('table', IQueryBuilder::PARAM_STR)))
					->andWhere($qb->expr()->eq('receiver_type', $qb->createNamedParameter('group', IQueryBuilder::PARAM_STR)))
					->andWhere($qb->expr()->in('receiver', $qb->createNamedParameter($userGroups, IQueryBuilder::PARAM_STR_ARRAY)));
			}
		}

		$qb->select('*')
			->from($this->table);

		if ($userId) {
			$qb->andWhere($qb->expr()->eq('ownership', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
			$qb->orWhere($shareQueryTablesSharedViaUser->expr()->in('id', $qb->createFunction($shareQueryTablesSharedViaUser->getSQL()), IQueryBuilder::PARAM_INT_ARRAY));
			if ($userGroups) {
				$qb->orWhere($shareQueryTablesSharedViaGroup->expr()->in('id', $qb->createFunction($shareQueryTablesSharedViaGroup->getSQL()), IQueryBuilder::PARAM_INT_ARRAY));
			}
		}

		if ($term) {
			$qb->andWhere($qb->expr()->iLike(
				'title',
				$qb->createNamedParameter(
					'%' . $this->db->escapeLikeParameter($term) . '%',
					IQueryBuilder::PARAM_STR)
			));
		}

		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}
		if ($offset !== null) {
			$qb->setFirstResult($offset);
		}

		return $this->findEntities($qb);
	}

	public function delete(Entity $entity): Table {
		unset($this->cache[(string)$entity->getId()]);
		return parent::delete($entity);
	}

	public function insert(Entity $entity): Table {
		$entity = parent::insert($entity);
		$this->cache[(string)$entity->getId()] = $entity;
		return $entity;
	}

	public function getDbConnection() {
		return $this->db;
	}

	/**
	 * Fetch a map of id → title for the given table IDs.
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 * @throws Exception
	 */
	public function findIdToTitleMap(array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'title')
			->from($this->table)
			->where($qb->expr()->in('id', $qb->createParameter('ids')));
		$map = [];
		foreach (array_chunk($ids, self::DB_CHUNK_SIZE) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			foreach ($result->fetchAllAssociative() as $row) {
				$map[(int)$row['id']] = (string)$row['title'];
			}
			$result->closeCursor();
		}
		return $map;
	}
}
