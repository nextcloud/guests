<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit;

use OC\AppConfig;
use OCA\Guests\AppConfigOverwrite;
use OCA\Guests\AppWhitelist;
use OCA\Guests\Config;
use OCA\Guests\GuestManager;
use OCA\Guests\RestrictionManager;
use OCA\Guests\UserBackend;
use OCP\Files\Config\IMountProviderCollection;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * @group DB
 */
class RestrictionManagerTest extends TestCase {
	private const ONLY_GROUP_MEMBERS = 'shareapi_only_share_with_group_members';
	private const EXCLUDE_LIST = 'shareapi_only_share_with_group_members_exclude_group_list';

	private AppWhitelist&MockObject $whitelist;

	private IRequest&MockObject $request;

	private IUserSession&MockObject $userSession;

	private GuestManager&MockObject $guestManager;

	private Config&MockObject $config;

	private RestrictionManager $restrictionManager;

	private AppConfig $originalAppConfig;

	protected function setUp(): void {
		parent::setUp();

		$this->originalAppConfig = Server::get(AppConfig::class);
		$this->whitelist = $this->createMock(AppWhitelist::class);
		$this->request = $this->createMock(IRequest::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->guestManager = $this->createMock(GuestManager::class);
		$this->config = $this->createMock(Config::class);

		$this->restrictionManager = new RestrictionManager(
			$this->whitelist,
			$this->request,
			$this->userSession,
			$this->guestManager,
			$this->createMock(IMountProviderCollection::class),
			$this->config,
			$this->createMock(UserBackend::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	protected function tearDown(): void {
		\OC::$server->registerService(AppConfig::class, fn (): AppConfig => $this->originalAppConfig);
		$appConfig = Server::get(AppConfigOverwrite::class);
		$appConfig->setOverwrite([]);
		$appConfig->deleteKey('core', self::EXCLUDE_LIST);

		parent::tearDown();
	}

	/**
	 * Regression test for https://github.com/nextcloud/guests/issues/1588:
	 * when the UserLoggedInEvent is dispatched from the user_saml ACS handler
	 * the user is not yet bound to the session, so falling back to
	 * IUserSession::getUser() yields null. verifyAccess() must not forward that
	 * null to AppWhitelist::verifyAccess() (which is typed as non-nullable).
	 */
	public function testVerifyAccessIsSkippedWhenNoUser(): void {
		$this->userSession->method('getUser')
			->willReturn(null);

		$this->whitelist->expects($this->never())
			->method('verifyAccess');

		$this->restrictionManager->verifyAccess();
	}

	public function testVerifyAccessUsesSessionUserWhenNoArgumentGiven(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')
			->willReturn($user);

		$this->whitelist->expects($this->once())
			->method('verifyAccess')
			->with($user, $this->request);

		$this->restrictionManager->verifyAccess();
	}

	public function testVerifyAccessPrefersExplicitUserOverSession(): void {
		// The listener passes the user from the event; the session getUser()
		// must not even be consulted in that case.
		$eventUser = $this->createMock(IUser::class);
		$this->userSession->expects($this->never())
			->method('getUser');

		$this->whitelist->expects($this->once())
			->method('verifyAccess')
			->with($eventUser, $this->request);

		$this->restrictionManager->verifyAccess($eventUser);
	}

	/**
	 * With token or basic auth the user is not in the session yet when the
	 * app boots, so the restrictions have to follow the user from the event.
	 */
	public function testLateRestrictionsApplyToExplicitGuest(): void {
		$guest = $this->createMock(IUser::class);
		$this->guestManager->method('isGuest')
			->willReturnCallback(static fn (?IUser $user): bool => $user === $guest);
		$this->config->method('hideOtherUsers')
			->willReturn(true);

		$this->restrictionManager->lateSetupRestrictions($guest);

		$this->assertSame('yes', Server::get(IConfig::class)->getAppValue('core', self::ONLY_GROUP_MEMBERS, 'no'));
	}

	public function testGuestGroupIsNoSharedGroupWhenHidingUsers(): void {
		Server::get(AppConfigOverwrite::class)->setValueString('core', self::EXCLUDE_LIST, '["excluded"]');
		$this->guestManager->method('isGuest')
			->willReturn(true);
		$this->config->method('hideOtherUsers')
			->willReturn(true);

		// Runs on boot and again on login
		$this->restrictionManager->lateSetupRestrictions();
		$this->restrictionManager->lateSetupRestrictions();

		$this->assertSame('["excluded","guest_app"]', Server::get(IConfig::class)->getAppValue('core', self::EXCLUDE_LIST));
	}

	#[DataProvider('dataUnrestricted')]
	public function testLateRestrictionsAreSkipped(bool $isGuest, bool $hideOtherUsers): void {
		$this->guestManager->method('isGuest')
			->willReturn($isGuest);
		$this->config->method('hideOtherUsers')
			->willReturn($hideOtherUsers);

		$this->restrictionManager->lateSetupRestrictions();

		$config = Server::get(IConfig::class);
		$this->assertSame('no', $config->getAppValue('core', self::ONLY_GROUP_MEMBERS, 'no'));
		$this->assertSame('', $config->getAppValue('core', self::EXCLUDE_LIST));
	}

	public static function dataUnrestricted(): array {
		return [
			'guest, accounts not hidden' => [true, false],
			'regular account' => [false, true],
		];
	}
}
