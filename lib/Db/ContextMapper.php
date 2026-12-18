<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Constants\ShareReceiverType;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Context> */
class ContextMapper extends QBMapper {
	private const DB_CHUNK_SIZE = 1_000;

	protected string $table = 'tables_contexts_context';

	public function __construct(
		IDBConnection $db,
		protected UserHelper $userHelper,
		protected GroupHelper $groupHelper,
		protected CircleHelper $circleHelper,
	) {
		parent::__construct($db, $this->table, Context::class);
	}

	protected function getFindContextBaseQuery(?string $userId): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();

		$qb->select(
			'c.*',
			'r.id as node_rel_id', 'r.node_id', 'r.node_type', 'r.permissions', 'r.slug as node_slug',
			'p.id as page_id', 'p.page_type', 'p.slug as page_slug', 'p.title as page_title', 'p.icon as page_icon', 'p.description as page_description',
			'pc.id as content_id', 'pc.order',
			'n.display_mode as display_mode_default',
			's.id as share_id', 's.receiver', 's.receiver_type'
		)
			->from($this->table, 'c');

		if ($userId !== null) {
			$this->applyOwnedOrSharedQuery($qb, $userId);
			$qb->addSelect('n2.display_mode');
			$qb->leftJoin('s', 'tables_contexts_navigation', 'n2', $qb->expr()->andX(
				$qb->expr()->eq('s.id', 'n2.share_id'),
				$qb->expr()->eq('n2.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)),
			));
		} else {
			$qb->leftJoin('c', 'tables_shares', 's', $qb->expr()->andX(
				$qb->expr()->eq('c.id', 's.node_id'),
				$qb->expr()->eq('s.node_type', $qb->createNamedParameter('context')),
			));
		}

		// only the start page; findById() and findAll() add the others with withOtherPages()
		$qb->leftJoin('c', 'tables_contexts_page', 'p', $qb->expr()->andX(
			$qb->expr()->eq('c.id', 'p.context_id'),
			$qb->expr()->eq('p.page_type', $qb->createNamedParameter(Page::TYPE_STARTPAGE)),
		));
		$qb->leftJoin('p', 'tables_contexts_page_content', 'pc', $qb->expr()->eq('p.id', 'pc.page_id'));
		$qb->leftJoin('c', 'tables_contexts_rel_context_node', 'r', $qb->expr()->eq('c.id', 'r.context_id'));
		$qb->leftJoin('s', 'tables_contexts_navigation', 'n', $qb->expr()->andX(
			$qb->expr()->eq('s.id', 'n.share_id'),
			$qb->expr()->eq('n.user_id', $qb->createNamedParameter('')),
		));

		$qb->andWhere($qb->expr()->orX(
			$qb->expr()->eq('pc.node_rel_id', 'r.id'),
			$qb->expr()->isNull('pc.node_rel_id'),
		));

		$qb->orderBy('pc.order', 'ASC');
		$qb->addOrderBy('r.id', 'ASC');

		return $qb;
	}

	protected function formatResultRows(array $rows, ?string $userId) {
		$formatted = [
			'id' => $rows[0]['id'],
			'name' => $rows[0]['name'],
			'slug' => $rows[0]['slug'],
			'icon' => $rows[0]['icon'],
			'description' => $rows[0]['description'],
			'owner_id' => $rows[0]['owner_id'],
			'owner_type' => $rows[0]['owner_type'],
		];

		$formatted['sharing'] = array_reduce($rows, function (array $carry, array $item) use ($userId) {
			if ($item['share_id'] === null) {
				// empty Context
				return $carry;
			}
			$carry[$item['share_id']] = [
				'share_id' => (int)$item['share_id'],
				'receiver' => $item['receiver'],
				'receiver_type' => $item['receiver_type'],
				'receiver_display_name' => match ($item['receiver_type']) {
					'user' => $this->userHelper->getUserDisplayName($item['receiver']),
					'group' => $this->groupHelper->getGroupDisplayName($item['receiver']),
					default => $item['receiver'],
				},
				'display_mode_default' => (int)$item['display_mode_default'],
			];
			if ($userId !== null) {
				$item['display_mode'] ??= $item['display_mode_default'];
				$carry[$item['share_id']]['display_mode'] = (int)$item['display_mode'];
			}
			return $carry;
		}, []);

		$formatted['nodes'] = array_reduce($rows, function (array $carry, array $item) {
			if ($item['node_rel_id'] === null) {
				// empty Context
				return $carry;
			}
			$carry[$item['node_rel_id']] = [
				'id' => (int)$item['node_rel_id'],
				'node_id' => (int)$item['node_id'],
				'node_type' => (int)$item['node_type'],
				'permissions' => (int)$item['permissions'],
				'slug' => $item['node_slug'],
			];
			return $carry;
		}, []);

		$formatted['pages'] = array_reduce($rows, function (array $carry, array $item) {
			if ($item['page_id'] === null) {
				// empty Context
				return $carry;
			}
			$carry[$item['page_id']] ??= ['content' => []];
			$carry[$item['page_id']]['id'] = (int)$item['page_id'];
			$carry[$item['page_id']]['page_type'] = $item['page_type'];
			$carry[$item['page_id']]['slug'] = $item['page_slug'];
			$carry[$item['page_id']]['title'] = $item['page_title'];
			$carry[$item['page_id']]['icon'] = $item['page_icon'];
			$carry[$item['page_id']]['description'] = $item['page_description'];
			if ($item['node_rel_id'] !== null && $item['content_id'] !== null) {
				$carry[$item['page_id']]['content'][$item['content_id']] = [
					'order' => (int)$item['order'],
					'node_rel_id' => (int)$item['node_rel_id']
				];
			}

			return $carry;
		}, []);

		return $this->mapRowToEntity($formatted);
	}

	/**
	 * @param bool $withAllPages false loads the start page only, for callers that read no other page
	 * @return Context[]
	 * @throws Exception
	 */
	public function findAll(?string $userId = null, bool $withAllPages = true): array {
		$qb = $this->getFindContextBaseQuery($userId);

		$result = $qb->executeQuery();
		$r = $result->fetchAllAssociative();
		if ($withAllPages) {
			$r = $this->withOtherPages($r);
		}

		$contextIds = [];
		foreach ($r as $row) {
			$contextIds[$row['id']] = 1;
		}
		$contextIds = array_keys($contextIds);
		unset($row);

		$resultEntities = [];
		foreach ($contextIds as $contextId) {
			$workArray = [];
			foreach ($r as $row) {
				if ((int)$row['id'] === $contextId) {
					$workArray[] = $row;
				}
			}
			$resultEntities[] = $this->formatResultRows($workArray, $userId);
		}

		return $resultEntities;
	}
	public function findForNavBar(string $userId): array {
		$qb = $this->getFindContextBaseQuery($userId);
		$groupIDs = $this->userHelper->getGroupIdsForUser($userId);
		$qb->andWhere($qb->expr()->orX(
			// default
			$qb->expr()->andX(
				// requires lack of user overwrite, indicated by n2.display_mode
				$qb->expr()->isNull('n2.display_mode'),
				// requires a display mode also depending on the role…
				$qb->expr()->orX(
					// not an owner: requires (RECIPIENT or) ALL
					$qb->expr()->andX(
						// groups are not considered, yet
						$qb->expr()->neq('c.owner_id', $qb->createNamedParameter($userId)),
						$qb->expr()->gt('n.display_mode', $qb->createNamedParameter(Application::NAV_ENTRY_MODE_HIDDEN, IQueryBuilder::PARAM_INT)),
					),
					$qb->expr()->andX(
						$qb->expr()->eq('s.receiver_type', $qb->createNamedParameter('group')),
						$qb->expr()->in('s.receiver', $qb->createNamedParameter($groupIDs, IQueryBuilder::PARAM_STR_ARRAY)),
						$qb->expr()->gt('n.display_mode', $qb->createNamedParameter(Application::NAV_ENTRY_MODE_HIDDEN, IQueryBuilder::PARAM_INT)),
					)
				),
			),
			// user override
			$qb->expr()->gt('n2.display_mode', $qb->createNamedParameter(Application::NAV_ENTRY_MODE_HIDDEN, IQueryBuilder::PARAM_INT)),
		));

		$result = $qb->executeQuery();
		$r = $result->fetchAllAssociative();

		$contextIds = [];
		foreach ($r as $row) {
			$contextIds[$row['id']] = 1;
		}
		$contextIds = array_keys($contextIds);
		unset($row);

		$resultEntities = [];
		foreach ($contextIds as $contextId) {
			$workArray = [];
			foreach ($r as $row) {
				if ((int)$row['id'] === $contextId) {
					$workArray[] = $row;
				}
			}
			$resultEntities[] = $this->formatResultRows($workArray, $userId);
		}

		return $resultEntities;
	}

	/**
	 * @param bool $withAllPages false loads the start page only, for callers that read no other page
	 * @throws Exception
	 * @throws NotFoundError
	 */
	public function findById(int $contextId, ?string $userId = null, bool $withAllPages = true): Context {
		$qb = $this->getFindContextBaseQuery($userId);
		$qb->andWhere($qb->expr()->eq('c.id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$r = $result->fetchAllAssociative();
		if ($withAllPages) {
			$r = $this->withOtherPages($r);
		}

		if (empty($r)) {
			throw new NotFoundError('Context does not exist');
		}

		return $this->formatResultRows($r, $userId);
	}

	/**
	 * @return Context[]
	 * @throws Exception
	 */
	public function findAllContainingNode(int $nodeType, int $nodeId, string $userId): array {
		$qb = $this->getFindContextBaseQuery($userId);

		$qb->andWhere($qb->expr()->eq('r.node_id', $qb->createNamedParameter($nodeId)))
			->andWhere($qb->expr()->eq('r.node_type', $qb->createNamedParameter($nodeType)));

		$result = $qb->executeQuery();
		$r = $result->fetchAllAssociative();

		$contextIds = [];
		foreach ($r as $row) {
			$contextIds[$row['id']] = 1;
		}
		$contextIds = array_keys($contextIds);
		unset($row);

		$resultEntities = [];
		foreach ($contextIds as $contextId) {
			$workArray = [];
			foreach ($r as $row) {
				if ($row['id'] === $contextId) {
					$workArray[] = $row;
				}
			}
			$resultEntities[] = $this->formatResultRows($workArray, $userId);
		}

		return $resultEntities;
	}

	/**
	 * The application slugs that are the base or the base with a suffix _...,
	 * the slugs a suffixed form of the base can collide with.
	 *
	 * @return array<string, true>
	 * @throws Exception
	 */
	public function findSlugsWithBase(string $base): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('slug')
			->from($this->table)
			->where($qb->expr()->orX(
				$qb->expr()->eq('slug', $qb->createNamedParameter($base)),
				$qb->expr()->like('slug', $qb->createNamedParameter($this->db->escapeLikeParameter($base . '_') . '%')),
			));

		$result = $qb->executeQuery();
		$slugs = [];
		while ($row = $result->fetchAssociative()) {
			$slugs[(string)$row['slug']] = true;
		}
		$result->closeCursor();
		return $slugs;
	}

	/**
	 * Fetch a map of id → name for the given context IDs.
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 * @throws Exception
	 */
	public function findIdToNameMap(array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')
			->from($this->table)
			->where($qb->expr()->in('id', $qb->createParameter('ids')));
		$map = [];
		foreach (array_chunk($ids, self::DB_CHUNK_SIZE) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			foreach ($result->fetchAllAssociative() as $row) {
				$map[(int)$row['id']] = (string)$row['name'];
			}
			$result->closeCursor();
		}
		return $map;
	}

	/**
	 * Locks an application until the transaction ends. Call it first in the transaction:
	 * on SQLite, a transaction that reads before it writes fails at once when another
	 * one writes meanwhile, so there it takes the write lock with a write that changes
	 * nothing, which waits for its turn instead.
	 *
	 * @return bool false when the application is gone
	 * @throws Exception
	 */
	public function lock(int $contextId): bool {
		$qb = $this->db->getQueryBuilder();
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$qb->update($this->table)
				->set('id', 'id')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));
			return $qb->executeStatement() > 0;
		}
		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * Adds a row for every page other than the start page of the contexts in the rows,
	 * holding only the context id and the page fields.
	 *
	 * @throws Exception
	 */
	private function withOtherPages(array $rows): array {
		$contextIds = array_values(array_unique(array_map(static fn (array $row): int => (int)$row['id'], $rows)));
		if ($contextIds === []) {
			return $rows;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'context_id', 'page_type', 'slug', 'title', 'icon', 'description')
			->from('tables_contexts_page')
			->where($qb->expr()->in('context_id', $qb->createParameter('contextIds')))
			->andWhere($qb->expr()->neq('page_type', $qb->createNamedParameter(Page::TYPE_STARTPAGE)))
			->orderBy('id');
		foreach (array_chunk($contextIds, self::DB_CHUNK_SIZE) as $chunk) {
			$qb->setParameter('contextIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while ($page = $result->fetchAssociative()) {
				$rows[] = [
					'id' => $page['context_id'],
					'share_id' => null,
					'node_rel_id' => null,
					'content_id' => null,
					'page_id' => $page['id'],
					'page_type' => $page['page_type'],
					'page_slug' => $page['slug'],
					'page_title' => $page['title'],
					'page_icon' => $page['icon'],
					'page_description' => $page['description'],
				];
			}
			$result->closeCursor();
		}
		return $rows;
	}

	/**
	 * Restrict the query to the contexts this user owns or has been given.
	 *
	 * Teams are resolved the same way tables and views resolve them, through
	 * CircleHelper: without this clause a context shared with a team matches nobody, so the
	 * share is written and accepted by the UI while every member is refused access.
	 */
	protected function applyOwnedOrSharedQuery(IQueryBuilder $qb, string $userId): void {
		$sharedToConditions = $qb->expr()->orX();

		// shared by user clause
		$userInitiatedShare = $qb->expr()->eq('s.sender', $qb->createNamedParameter($userId));
		$sharedToConditions->add($userInitiatedShare);

		// shared to user clause
		$userShare = $qb->expr()->andX(
			$qb->expr()->eq('s.receiver_type', $qb->createNamedParameter(ShareReceiverType::USER)),
			$qb->expr()->eq('s.receiver', $qb->createNamedParameter($userId)),
		);
		$sharedToConditions->add($userShare);

		// shared to group clause
		$groupIDs = $this->userHelper->getGroupIdsForUser($userId);
		if (!empty($groupIDs)) {
			$groupShares = $qb->expr()->andX(
				$qb->expr()->eq('s.receiver_type', $qb->createNamedParameter(ShareReceiverType::GROUP)),
				$qb->expr()->in('s.receiver', $qb->createNamedParameter($groupIDs, IQueryBuilder::PARAM_STR_ARRAY)),
			);
			$sharedToConditions->add($groupShares);
		}

		// shared to team clause
		$circleIds = $this->circleHelper->getCircleIdsForUser($userId) ?? [];
		if (!empty($circleIds)) {
			$circleShares = $qb->expr()->andX(
				$qb->expr()->eq('s.receiver_type', $qb->createNamedParameter(ShareReceiverType::CIRCLE)),
				$qb->expr()->in('s.receiver', $qb->createNamedParameter($circleIds, IQueryBuilder::PARAM_STR_ARRAY)),
			);
			$sharedToConditions->add($circleShares);
		}

		// owned contexts + apply share conditions
		$qb->leftJoin('c', 'tables_shares', 's', $qb->expr()->andX(
			$qb->expr()->eq('c.id', 's.node_id'),
			$qb->expr()->eq('s.node_type', $qb->createNamedParameter('context')),
			$sharedToConditions,
		));

		$whereExpression = $qb->expr()->orX(
			$qb->expr()->eq('owner_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)),
			$qb->expr()->isNotNull('s.receiver'),
		);
		if ($qb->getQueryPart('where') === null) {
			$qb->where($whereExpression);
		} else {
			$qb->andWhere($whereExpression);
		}
	}
}
