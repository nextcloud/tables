<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Db\ContextNavigationMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\ShareCreate;
use OCA\Tables\Service\ValueObject\ShareToken;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShareServiceTest extends TestCase {
	private $permissionsService;
	private $logger;
	private $mapper;
	private $tableMapper;
	private $viewMapper;
	private $userHelper;
	private $groupHelper;
	private $circleHelper;
	private $contextNavigationMapper;
	private $dbc;
	private $secureRandom;
	private $userManager;
	private $hasher;
	private $shareManager;
	protected $shareService;
	private Share $publicShare;
	private FederationService $federationService;
	private AuditLogServiceInterface&MockObject $auditLogService;

	protected function setUp(): void {
		parent::setUp();
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mapper = $this->createMock(ShareMapper::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->userHelper = $this->createMock(UserHelper::class);
		$this->groupHelper = $this->createMock(GroupHelper::class);
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->contextNavigationMapper = $this->createMock(ContextNavigationMapper::class);
		$this->dbc = $this->createMock(IDBConnection::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->hasher = $this->createMock(IHasher::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);

		$this->shareService = new ShareService(
			$this->permissionsService,
			$this->logger,
			'admin',
			$this->mapper,
			$this->tableMapper,
			$this->viewMapper,
			$this->userHelper,
			$this->groupHelper,
			$this->circleHelper,
			$this->contextNavigationMapper,
			$this->dbc,
			$this->secureRandom,
			$this->userManager,
			$this->hasher,
			$this->shareManager,
			$this->federationService,
			$this->auditLogService,
		);

		$this->publicShare = new Share();
		$this->publicShare->setSender('userA');
	}

	public function testCreateContextShareSetsAllPermissionsFalse(): void {
		$this->mapper->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->create(
			new ShareCreate(
				1,
				'context',
				'user1',
				'user',
				true, true, true, true, true,
				0
			)
		);

		$this->assertFalse($share->getPermissionRead());
		$this->assertFalse($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	private function createTableShare(): Share {
		$share = new Share();
		$share->setId(12);
		$share->setNodeType('table');
		$share->setNodeId(5);
		$share->setReceiverType('user');
		$share->setReceiver('bob');
		$share->setToken('secret-token');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(false);
		$share->setPermissionUpdate(false);
		$share->setPermissionDelete(false);
		$share->setPermissionManage(false);
		return $share;
	}

	private function expectShareAuditLog(Operation $operation, string $message, array $permissions): void {
		$this->auditLogService->expects($this->once())
			->method('log')
			->with($operation, $message, [
				'shareId' => 12,
				'nodeType' => 'table',
				'nodeId' => 5,
				'receiverType' => 'user',
				'receiver' => 'bob',
				'permissions' => $permissions,
			]);
	}

	public function testCreateContextShareLogsCriticalAction(): void {
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) {
			$share->setId(3);
			return $share;
		});
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ShareCreated, 'Share %s of %s %s was created for %s "%s"', [
				'shareId' => 3,
				'nodeType' => 'context',
				'nodeId' => 1,
				'receiverType' => 'user',
				'receiver' => 'user1',
				'permissions' => ['read' => false, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false],
			]);

		$this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, true, true, true, true, 0));
	}

	public function testUpdatePermissionLogsNewPermissions(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->mapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::SharePermissionsUpdated,
			'Permissions of share %s of %s %s for %s "%s" were changed',
			['read' => true, 'create' => true, 'update' => true, 'delete' => false, 'manage' => false],
		);

		$this->shareService->updatePermission(12, ['create' => true, 'update' => true]);
	}

	public function testDeleteLogsCriticalAction(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::ShareDeleted,
			'Share %s of %s %s for %s "%s" was deleted',
			['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false],
		);

		$this->shareService->delete(12);
	}

	public function testDeleteWithoutPermissionDoesNotLog(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->permissionsService->method('canManageElementById')->willReturn(false);
		$this->mapper->expects($this->never())->method('delete');
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(PermissionError::class);

		$this->shareService->delete(12);
	}

	public function testDeleteForShareReviewLogsCriticalAction(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::ShareDeleted,
			'Share %s of %s %s for %s "%s" was deleted through the share review',
			['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false],
		);

		$this->shareService->deleteForShareReview(12);
	}

	private function createTeamShare(): Share {
		$share = $this->createTableShare();
		$share->setReceiverType('circle');
		$share->setReceiver('team');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(true);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(true);
		return $share;
	}

	private function createTeamTable(string $teamId): Table {
		$table = new Table();
		$table->setId(5);
		$table->setTeamId($teamId);
		return $table;
	}

	public function testTeamShareOfATeamTableCannotBeDeleted(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTeamShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->with(5)->willReturn($this->createTeamTable('team'));
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(PermissionError::class);
		$this->shareService->delete(12);
	}

	public function testOtherTeamShareOfATeamTableCanBeDeleted(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTeamShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->with(5)->willReturn($this->createTeamTable('other-team'));
		$this->mapper->expects($this->once())->method('delete');

		$this->shareService->delete(12);
	}

	/**
	 * @dataProvider reducedTeamPermissionProvider
	 */
	public function testTeamShareOfATeamTableCannotBeReduced(string $permission): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTeamShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->with(5)->willReturn($this->createTeamTable('team'));
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->shareService->updatePermission(12, [$permission => false]);
	}

	public static function reducedTeamPermissionProvider(): array {
		return [['read'], ['create'], ['update'], ['delete']];
	}

	public function testTeamShareOfATeamTableCanBeExtended(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTeamShare());
		$this->mapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->with(5)->willReturn($this->createTeamTable('team'));

		$share = $this->shareService->updatePermission(12, ['manage' => true]);

		$this->assertTrue($share->getPermissionManage());
	}

	public function testUpdatePermissionThrowsOnContextShare(): void {
		$share = new Share();
		$share->setNodeType('context');
		$share->setNodeId(9);
		$this->mapper->method('find')->willReturn($share);

		$this->expectException(PermissionError::class);
		$this->shareService->updatePermission(1, ['manage' => true]);
	}

	public function testIsPublicShareAccessibleReturnsTrueWhenSenderCanShare(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);
		$this->shareManager->method('sharingDisabledForUser')->with('userA')->willReturn(false);

		$this->assertTrue($this->shareService->isPublicShareAccessible($this->publicShare));
	}

	public function testIsPublicShareAccessibleReturnsFalseWhenSenderUserDisabled(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(false);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);

		$this->assertFalse($this->shareService->isPublicShareAccessible($this->publicShare));
	}

	public function testAssertPublicShareAccessibleThrowsWhenSenderCannotShare(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(false);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);

		$this->expectException(PermissionError::class);
		$this->shareService->assertPublicShareAccessible($this->publicShare);
	}

	public function testCreateLinkShareThrowsWhenPublicLinksDisabled(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(false);
		$this->shareManager->method('shareApiAllowLinks')->willReturn(false);

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('Public link sharing is disabled by your administrator.');

		$table = new Table();
		$table->setId(1);
		$this->shareService->createLinkShare($table);
	}

	public function testCreateThrowsWhenPublicLinksDisabledForGenericLinkShare(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(false);
		$this->shareManager->method('shareApiAllowLinks')->willReturn(false);

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('Public link sharing is disabled by your administrator.');

		$this->shareService->create(
			new ShareCreate(
				1,
				'table',
				'',
				'link',
				true,
				false,
				false,
				true,
				false,
				0,
				null,
				new ShareToken('tokenBypass2026x'),
			)
		);
	}

	public function testCreateRemoteShareDeletesShareWhenSendFails(): void {
		$this->secureRandom->method('generate')->willReturn('remoteShareToken');
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) {
			$share->setId(7);
			return $share;
		});
		$this->federationService->method('sendShare')
			->willThrowException(new InternalError('Could not send federated share to remote instance'));

		$this->mapper->expects($this->once())
			->method('delete')
			->with($this->callback(fn (Share $share) => $share->getId() === 7));
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(InternalError::class);

		$this->shareService->create(new ShareCreate(1, 'table', 'user@remote.invalid', 'remote', true, false, false, false, false, 0));
	}

	public function testDeleteForShareReviewCallsSideEffects(): void {
		$share = new Share();
		$share->setId(42);
		$share->setNodeType('table');
		$this->mapper->expects($this->once())
			->method('find')
			->with(42)
			->willReturn($share);
		$this->mapper->expects($this->once())
			->method('delete')
			->with($share);
		$this->contextNavigationMapper->expects($this->never())->method('deleteByShareId');

		$this->shareService->deleteForShareReview(42);
	}

	public function testDeleteForShareReviewCleansUpContextNavigation(): void {
		$share = new Share();
		$share->setId(7);
		$share->setNodeType('context');
		$this->mapper->expects($this->once())
			->method('find')
			->with(7)
			->willReturn($share);
		$this->mapper->expects($this->once())
			->method('delete')
			->with($share);
		$this->contextNavigationMapper->expects($this->once())
			->method('deleteByShareId')
			->with(7);

		$this->shareService->deleteForShareReview(7);
	}

	public function testDeleteForShareReviewPropagatesDoesNotExist(): void {
		$this->mapper->expects($this->once())
			->method('find')
			->with(99)
			->willThrowException(new DoesNotExistException(''));

		$this->expectException(DoesNotExistException::class);
		$this->shareService->deleteForShareReview(99);
	}

	public function testDeleteForShareReviewPropagatesDbException(): void {
		$share = new Share();
		$share->setId(5);
		$share->setNodeType('table');
		$this->mapper->method('find')->willReturn($share);
		$this->mapper->method('delete')->willThrowException($this->createMock(Exception::class));

		$this->expectException(Exception::class);
		$this->shareService->deleteForShareReview(5);
	}
}
