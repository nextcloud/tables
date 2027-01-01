<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\AppInfo;

use Exception;
use OC\OCM\OCMSignatoryManager;
use OCA\Analytics\Datasource\DatasourceEvent;
use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\Events\RemovingCircleMemberEvent;
use OCA\Tables\Capabilities;
use OCA\Tables\Config\ConfigLexicon;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\TableDeletedEvent;
use OCA\Tables\Event\TableOwnershipTransferredEvent;
use OCA\Tables\Event\ViewDeletedEvent;
use OCA\Tables\Federation\FederationProvider;
use OCA\Tables\Listener\AddMissingIndicesListener;
use OCA\Tables\Listener\AnalyticsDatasourceListener;
use OCA\Tables\Listener\LoadAdditionalEntriesListener;
use OCA\Tables\Listener\LoadAdditionalListener;
use OCA\Tables\Listener\ReceiverCleanupListener;
use OCA\Tables\Listener\ResourceTypeRegisterListener;
use OCA\Tables\Listener\TablesReferenceListener;
use OCA\Tables\Listener\TeamOwnershipListener;
use OCA\Tables\Listener\UserDeletedListener;
use OCA\Tables\Listener\WhenRowDeletedAuditLogListener;
use OCA\Tables\Listener\WhenTableDeletedAuditLogListener;
use OCA\Tables\Listener\WhenTableTransferredAuditLogListener;
use OCA\Tables\Listener\WhenViewDeletedAuditLogListener;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Middleware\ShareControlMiddleware;
use OCA\Tables\Notification\Notifier;
use OCA\Tables\Reference\ContentReferenceProvider;
use OCA\Tables\Reference\ReferenceProvider;
use OCA\Tables\Search\SearchTablesProvider;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\Support\DefaultAuditLogService;
use OCA\Tables\ShareReview\ShareReviewListener;
use OCA\Tables\UserMigration\TablesMigrator;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\Collaboration\Resources\LoadAdditionalScriptsEvent;
use OCP\DB\Events\AddMissingIndicesEvent;
use OCP\Federation\ICloudFederationProvider;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use OCP\OCM\Events\LocalOCMDiscoveryEvent;
use OCP\Security\Signature\ISignatoryManager;
use OCP\Server;
use OCP\Share\ShareReview\RegisterShareReviewSourceEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Container\ContainerInterface;

class Application extends App implements IBootstrap {
	public const APP_ID = 'tables';

	public const NODE_TYPE_TABLE = 0;
	public const NODE_TYPE_VIEW = 1;

	public const OWNER_TYPE_USER = 0;

	public const NAV_ENTRY_MODE_HIDDEN = 0;
	public const NAV_ENTRY_MODE_RECIPIENTS = 1;
	public const NAV_ENTRY_MODE_ALL = 2;

	public const PERMISSION_READ = 1;
	public const PERMISSION_CREATE = 2;
	public const PERMISSION_UPDATE = 4;
	public const PERMISSION_DELETE = 8;
	public const PERMISSION_MANAGE = 16;
	public const PERMISSION_OWNER = 32;
	public const PERMISSION_ALL = 31;

	/**
	 * Maximum number of items in a single IN predicate.
	 *
	 * Mirrors IQueryBuilder::MAX_IN_PARAMETERS; use that instead once Nextcloud 35 is the minimum supported version.
	 */
	public const MAX_IN_PARAMETERS = 1000;

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	/**
	 * @throws Exception
	 */
	public function register(IRegistrationContext $context): void {
		if ((@include_once __DIR__ . '/../../vendor/autoload.php') === false) {
			throw new Exception('Cannot include autoload. Did you run install dependencies using composer?');
		}

		$context->registerService(AuditLogServiceInterface::class, fn (ContainerInterface $c) => $c->get(DefaultAuditLogService::class));
		$context->registerService(ISignatoryManager::class, fn (ContainerInterface $c) => $c->get(OCMSignatoryManager::class));

		$context->registerEventListener(BeforeUserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(DatasourceEvent::class, AnalyticsDatasourceListener::class);
		$context->registerEventListener(RegisterShareReviewSourceEvent::class, ShareReviewListener::class);
		$context->registerEventListener(RenderReferenceEvent::class, TablesReferenceListener::class);
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, LoadAdditionalEntriesListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalListener::class);
		$context->registerEventListener(TableDeletedEvent::class, WhenTableDeletedAuditLogListener::class);
		$context->registerEventListener(ViewDeletedEvent::class, WhenViewDeletedAuditLogListener::class);
		$context->registerEventListener(RowDeletedEvent::class, WhenRowDeletedAuditLogListener::class);
		$context->registerEventListener(TableOwnershipTransferredEvent::class, WhenTableTransferredAuditLogListener::class);
		$context->registerEventListener(AddMissingIndicesEvent::class, AddMissingIndicesListener::class);
		$context->registerEventListener(UserDeletedEvent::class, ReceiverCleanupListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, ReceiverCleanupListener::class);
		$context->registerEventListener(CircleDestroyedEvent::class, ReceiverCleanupListener::class);
		$context->registerEventListener(CircleDestroyedEvent::class, TeamOwnershipListener::class);
		$context->registerEventListener(RemovingCircleMemberEvent::class, TeamOwnershipListener::class);
		$context->registerEventListener(UserRemovedEvent::class, TeamOwnershipListener::class);
		$context->registerEventListener(BeforeGroupDeletedEvent::class, TeamOwnershipListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, TeamOwnershipListener::class, -1);
		$context->registerEventListener(LocalOCMDiscoveryEvent::class, ResourceTypeRegisterListener::class);

		$context->registerSearchProvider(SearchTablesProvider::class);

		$context->registerNotifierService(Notifier::class);

		$context->registerReferenceProvider(ReferenceProvider::class);
		$context->registerReferenceProvider(ContentReferenceProvider::class);

		$context->registerCapability(Capabilities::class);

		$context->registerMiddleware(PermissionMiddleware::class);
		$context->registerMiddleware(ShareControlMiddleware::class);

		$context->registerUserMigrator(TablesMigrator::class);

		$context->registerConfigLexicon(ConfigLexicon::class);
	}

	public function boot(IBootContext $context): void {
		$context->injectFn($this->registerCloudFederationProviderManager(...));
	}

	public function registerCloudFederationProviderManager(ICloudFederationProviderManager $manager): void {
		$manager->addCloudFederationProvider(
			FederationProvider::PROVIDER_ID,
			'Tables Federation',
			static fn (): ICloudFederationProvider => Server::get(FederationProvider::class),
		);
	}
}
