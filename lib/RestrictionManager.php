<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests;

use OC\AppConfig;
use OC\NavigationManager;
use OCA\Files_External\Config\ExternalMountPoint;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Mount\IMountPoint;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use OCP\Settings\IManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class RestrictionManager {
	public function __construct(
		private readonly AppWhitelist $whitelist,
		private readonly IRequest $request,
		private readonly IUserSession $userSession,
		private readonly GuestManager $guestManager,
		private readonly IMountProviderCollection $mountProviderCollection,
		private readonly Config $config,
		private readonly UserBackend $userBackend,
		private readonly LoggerInterface $logger,
	) {
	}

	public function verifyAccess(?IUser $user = null): void {
		$user ??= $this->userSession->getUser();

		if ($user === null) {
			// Nothing to verify without a user. The session is not always
			// populated when this runs (e.g. the user_saml ACS handler
			// dispatches UserLoggedInEvent before binding the user to the
			// session), so callers should pass the user explicitly; guard
			// here to avoid forwarding null to the non-nullable whitelist.
			return;
		}

		$this->whitelist->verifyAccess($user, $this->request);
	}

	public function setupRestrictions(?IUser $user = null): void {
		$user ??= $this->userSession->getUser();

		if ($user === null) {
			// No user logged in, no restrictions needed
			$this->logger->warning('No user session found, skipping guest restrictions setup.');
			return;
		}

		if ($this->guestManager->isGuest($user)) {
			if (!$this->config->allowExternalStorage()) {
				$this->mountProviderCollection->registerMountFilter(fn (IMountPoint $mountPoint, IUser $user): bool => !($mountPoint instanceof ExternalMountPoint && $this->guestManager->isGuest($user)));
			}
			/** @var \OC\Server */
			$server = Server::get(ContainerInterface::class);

			/** @var NavigationManager $navManager */
			$navManager = $server->get(INavigationManager::class);

			$server->registerService(INavigationManager::class, fn (): FilteredNavigationManager => new FilteredNavigationManager($user, $navManager, $this->whitelist));

			$settingsManager = $server->get(IManager::class);
			$server->registerService(IManager::class, fn (): FilteredSettingsManager => new FilteredSettingsManager($settingsManager, $this->whitelist));
		}
	}

	public function lateSetupRestrictions(): void {
		if ($this->guestManager->isGuest($this->userSession->getUser()) && $this->config->hideOtherUsers()) {
			/** @var \OC\Server */
			$server = Server::get(ContainerInterface::class);
			$server->get(\OCP\Contacts\IManager::class)->clear();
			$this->userBackend->setAllowListing(false);
			/** @var AppConfigOverwrite $appConfig */
			$appConfig = $server->get(AppConfigOverwrite::class);
			// All guests are members of the guest group, so it must not count as a shared group
			$excludedGroups = json_decode($appConfig->getValueString('core', 'shareapi_only_share_with_group_members_exclude_group_list'), true) ?: [];
			$excludedGroups[] = GroupBackend::GROUP_NAME;
			$appConfig->setOverwrite([
				'core' => [
					'shareapi_only_share_with_group_members' => 'yes',
					'shareapi_only_share_with_group_members_exclude_group_list' => json_encode(array_values(array_unique($excludedGroups)), JSON_THROW_ON_ERROR),
				]
			]);
			$server->registerService(AppConfig::class, fn () => $appConfig);
		}
	}
}
