<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Helper\TechnicalNameHelper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Runs against the database.
 */
class PageTest extends DatabaseTestCase {
	private const CONTEXT = 990301;
	private const OTHER_CONTEXT = 990302;

	private PageMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new PageMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		foreach ([self::CONTEXT, self::OTHER_CONTEXT] as $contextId) {
			foreach ($this->mapper->getPageIdsForContext($contextId) as $pageId) {
				$this->mapper->deleteByPageId($pageId);
			}
		}
		parent::tearDown();
	}

	public function testAGridPageKeepsItsTitleIconAndDescription(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTechnicalName('overview');
		$page->setTitle('Overview');
		$page->setIcon('star');
		$page->setDescription('Open tasks by team');
		$page = $this->mapper->insert($page);

		$this->assertSame([
			'id' => $page->getId(),
			'contextId' => self::CONTEXT,
			'pageType' => 'grid',
			'technicalName' => 'overview',
			'title' => 'Overview',
			'icon' => 'star',
			'description' => 'Open tasks by team',
		], $this->load($page->getId())->jsonSerialize());
	}

	public function testAStartPageNeedsNoTitleIconOrDescription(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_STARTPAGE);
		$page->setTechnicalName('dashboard');
		$page = $this->mapper->insert($page);

		$loaded = $this->load($page->getId());
		$this->assertSame(Page::TYPE_STARTPAGE, $loaded->getPageType());
		$this->assertNull($loaded->getTitle());
		$this->assertNull($loaded->getIcon());
		$this->assertNull($loaded->getDescription());
	}

	public function testAPageWithoutAGivenNameIsNamedByItsId(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTitle('Overview');
		$page = $this->mapper->insertWithDefaultName($page);

		$this->assertSame('page_' . $page->getId(), $page->getTechnicalName());
		$this->assertSame('page_' . $page->getId(), $this->load($page->getId())->getTechnicalName());
	}

	public function testATechnicalNameIsUniqueWithinAnApplication(): void {
		$this->insertNamed(self::CONTEXT, 'sales');
		$this->insertNamed(self::OTHER_CONTEXT, 'sales');

		try {
			$this->insertNamed(self::CONTEXT, 'sales');
			$this->fail('The unique index accepted a second page named sales');
		} catch (Exception $e) {
			$this->assertTrue(TechnicalNameHelper::isUniqueViolation($e));
		}
		$this->assertSame(['sales' => true], $this->mapper->findTechnicalNames(self::CONTEXT));
	}

	public function testAGeneratedNameTakenByAConcurrentSaveMovesToTheNextSuffix(): void {
		$this->insertNamed(self::CONTEXT, 'sales');
		$staleReads = 0;

		$name = TechnicalNameHelper::saveUnderFreeName(
			$this->connectionAdapter,
			'sales',
			function () use (&$staleReads): array {
				// The first read misses the page saved above, as if it was saved in between.
				return $staleReads++ === 0 ? [] : $this->mapper->findTechnicalNames(self::CONTEXT);
			},
			fn (string $technicalName) => $this->insertNamed(self::CONTEXT, $technicalName),
		);

		$this->assertSame('sales_2', $name);
		$this->assertSame(['sales' => true, 'sales_2' => true], $this->mapper->findTechnicalNames(self::CONTEXT));
	}

	private function insertNamed(int $contextId, string $technicalName): Page {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTechnicalName($technicalName);
		return $this->mapper->insert($page);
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
