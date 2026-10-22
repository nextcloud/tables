<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Runs against the database.
 */
class PageTest extends DatabaseTestCase {
	private const CONTEXT = 990301;

	private PageMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new PageMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		foreach ($this->mapper->getPageIdsForContext(self::CONTEXT) as $pageId) {
			$this->mapper->deleteByPageId($pageId);
		}
		parent::tearDown();
	}

	public function testAGridPageKeepsItsTitleIconAndDescription(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTitle('Overview');
		$page->setIcon('star');
		$page->setDescription('Open tasks by team');
		$page = $this->mapper->insert($page);

		$this->assertSame([
			'id' => $page->getId(),
			'contextId' => self::CONTEXT,
			'pageType' => 'grid',
			'title' => 'Overview',
			'icon' => 'star',
			'description' => 'Open tasks by team',
		], $this->load($page->getId())->jsonSerialize());
	}

	public function testAStartPageNeedsNoTitleIconOrDescription(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_STARTPAGE);
		$page = $this->mapper->insert($page);

		$loaded = $this->load($page->getId());
		$this->assertSame(Page::TYPE_STARTPAGE, $loaded->getPageType());
		$this->assertNull($loaded->getTitle());
		$this->assertNull($loaded->getIcon());
		$this->assertNull($loaded->getDescription());
	}

	private function load(int $pageId): Page {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('*')
			->from('tables_contexts_page')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		$this->assertIsArray($row);
		return Page::fromRow($row);
	}
}
