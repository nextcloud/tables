<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Gives a table or view of an application that has no permissions read
 * permissions. Create and update refuse such a node, but older rows and imports
 * can hold one.
 */
class FixApplicationNodesWithoutPermissions implements IRepairStep {

	public function __construct(
		private readonly IDBConnection $dbc,
	) {
	}

	public function getName(): string {
		return 'Give tables and views of applications without permissions read permissions';
	}

	public function run(IOutput $output): void {
		$qb = $this->dbc->getQueryBuilder();
		$fixed = $qb->update('tables_contexts_rel_context_node')
			->set('permissions', $qb->createNamedParameter(Application::PERMISSION_READ, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('permissions', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$output->info(sprintf('%d application nodes without permissions now have read permissions.', $fixed));
	}
}
