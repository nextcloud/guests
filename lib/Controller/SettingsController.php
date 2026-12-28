<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2017 ownCloud GmbH
 * SPDX-License-Identifier: AGPL-3.0-only AND (AGPL-3.0-or-later OR AGPL-3.0-only)
 */

namespace OCA\Guests\Controller;

use OCA\Guests\AppInfo\Application;
use OCA\Guests\AppWhitelist;
use OCA\Guests\AuditLog\Operation;
use OCA\Guests\Config;
use OCA\Guests\ConfigLexicon;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Util;

/**
 * Class SettingsController is used to handle configuration changes on the
 * settings page
 *
 * @package OCA\Guests\Controller
 */
class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly Config $config,
		private readonly IAppConfig $appConfig,
		private readonly AppWhitelist $appWhitelist,
		private readonly IEventDispatcher $eventDispatcher,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * AJAX handler for getting the config
	 *
	 * @return DataResponse with the current config
	 */
	public function getConfig(): DataResponse {
		$useWhitelist = $this->config->useWhitelist();
		$allowExternalStorage = $this->config->allowExternalStorage();
		$hideUsers = $this->config->hideOtherUsers();
		$whitelist = $this->config->getAppWhitelist();

		return new DataResponse([
			'useWhitelist' => $useWhitelist,
			'whitelist' => $whitelist,
			'allowExternalStorage' => $allowExternalStorage,
			'useHashedEmailAsUserID' => $this->config->useHashedEmailAsUserID(),
			'hideUsers' => $hideUsers,
			'whiteListableApps' => $this->appWhitelist->getWhitelistAbleApps(),
			'sharingRestrictedToGroup' => $this->config->isSharingRestrictedToGroup(),
			'createRestrictedToGroup' => $this->config->getCreateRestrictedToGroup(),
			'guestQuota' => $this->config->hasGuestQuotaOverride() ? $this->config->getGuestQuota() : 'default',
			'guestQuotaDefault' => $this->config->getGuestQuotaDefault(),
		]);
	}

	/**
	 * @param list<string> $whitelist
	 */
	public function setConfig(bool $useWhitelist, array $whitelist, bool $allowExternalStorage, bool $useHashedEmailAsUserID, bool $hideUsers, array $createRestrictedToGroup, string $guestQuota = 'default'): DataResponse {
		$newWhitelist = [];
		foreach ($whitelist as $app) {
			$newWhitelist[] = trim((string)$app);
		}

		$this->config->setUseWhitelist($useWhitelist);
		$this->config->setAppWhitelist($newWhitelist);
		$this->config->setAllowExternalStorage($allowExternalStorage);
		$this->config->setUseHashedEmailAsUserID($useHashedEmailAsUserID);
		$this->config->setHideOtherUsers($hideUsers);
		$this->config->setCreateRestrictedToGroup($createRestrictedToGroup);
		$isValidQuota = $this->isValidQuota($guestQuota);
		if ($isValidQuota) {
			$this->config->setGuestQuota($guestQuota);
		}

		$this->eventDispatcher->dispatchTyped(Operation::SettingsUpdated->event(
			'Guest settings were updated: app whitelist enabled %s, whitelisted apps %s, external storage allowed %s, other users hidden %s, guest creation restricted to groups %s, guest quota %s, hashed email as user ID %s',
			[
				'useWhitelist' => (int)$useWhitelist,
				'whitelist' => implode(',', $newWhitelist),
				'allowExternalStorage' => (int)$allowExternalStorage,
				'hideUsers' => (int)$hideUsers,
				'createRestrictedToGroup' => implode(',', $createRestrictedToGroup),
				'guestQuota' => $isValidQuota ? $guestQuota : '',
				'useHashedEmailAsUserID' => (int)$useHashedEmailAsUserID,
			],
		));

		return new DataResponse();
	}

	/**
	 * A quota value is acceptable if it is the "default" sentinel, "none"
	 * (unlimited) or a human-readable size such as "500 MB".
	 */
	private function isValidQuota(string $quota): bool {
		if ($quota === 'default' || $quota === 'none') {
			return true;
		}
		// Require an explicit unit so the stored value is unambiguous (e.g. "500 MB").
		return preg_match('/^\d+(\.\d+)?\s*[KMGTP]?B$/i', trim($quota)) === 1
			&& Util::computerFileSize($quota) !== false;
	}

	/**
	 * AJAX handler for getting the whitelisted apps
	 * We do not set the whitelist to null when it is unused. This is by design.
	 * It allows remembering the whitelist throughout changes.
	 *
	 * @return DataResponse with the current whitelist config
	 */
	public function getWhitelist(): DataResponse {
		$useWhitelist = $this->config->useWhitelist();
		$whitelist = $this->config->getAppWhitelist();

		return new DataResponse([
			'useWhitelist' => $useWhitelist,
			'whitelist' => $whitelist,
		]);
	}

	/**
	 * AJAX handler for resetting the whitelisted apps
	 *
	 * @return DataResponse with the reset whitelist
	 */
	public function resetWhitelist(): DataResponse {
		$this->appConfig->deleteAppValue(ConfigLexicon::WHITE_LIST);
		$this->eventDispatcher->dispatchTyped(Operation::AppWhitelistReset->event('The guest app whitelist was reset to the default'));
		return new DataResponse([
			'whitelist' => $this->config->getAppWhitelist(),
		]);
	}
}
