<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2017 ownCloud GmbH
 * SPDX-License-Identifier: AGPL-3.0-only AND (AGPL-3.0-or-later OR AGPL-3.0-only)
 */

namespace OCA\Guests;

use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Template;
use Psr\Log\LoggerInterface;

/**
 * Only allow whitelisted apps to be accessed by guests
 *
 * @package OCA\Guests
 */
class AppWhitelist {
	private readonly string $baseUrl;

	private readonly int $baseUrlLength;

	/**
	 * Apps a guest may always reach, no matter what the administrator
	 * configured.
	 *
	 * The twofactor_* entries are a safety net. Provider apps are also picked
	 * up at runtime by isTwoFactorProviderApp(), but that only sees providers
	 * declared in info.xml, and only while info.xml is readable, so the ones
	 * that were listed here before stay listed.
	 */
	public const WHITELIST_ALWAYS = 'core,theming,settings,avatar,files,heartbeat,dav,guests,impersonate,accessibility,terms_of_service,dashboard,weather_status,user_status,apporder,twofactor_totp,twofactor_webauthn,twofactor_backupcodes,twofactor_nextcloud_notification,twofactor_gateway';

	public const DEFAULT_WHITELIST = 'files_trashbin,files_versions,files_sharing,files_texteditor,text,activity,firstrunwizard,photos,notifications,dashboard,user_status,weather_status';

	public function __construct(
		IURLGenerator $urlGenerator,
		private readonly Config $config,
		private readonly GuestManager $guestManager,
		private readonly IL10N $l10n,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
	) {
		$this->baseUrl = $urlGenerator->getBaseUrl();
		$this->baseUrlLength = strlen($this->baseUrl);
	}

	public function isAppWhitelisted(string $appId): bool {
		$whitelist = $this->config->getAppWhitelist();
		$alwaysEnabled = explode(',', self::WHITELIST_ALWAYS);

		if (in_array($appId, array_merge($whitelist, $alwaysEnabled), true)) {
			return true;
		}

		return $this->isTwoFactorProviderApp($appId);
	}

	private function isTwoFactorProviderApp(string $appId): bool {
		if (!in_array($appId, $this->appManager->getEnabledApps(), true)) {
			return false;
		}

		return !empty($this->appManager->getAppInfo($appId)['two-factor-providers']);
	}

	public function isWhitelistEnabled(): bool {
		return $this->config->useWhitelist();
	}

	public function isUrlAllowed(IUser $user, string|false $url): bool {
		if ($this->guestManager->isGuest($user) && $this->isWhitelistEnabled()) {
			$path = $this->normalizePath($url);
			$app = $this->getRequestedApp($path);

			if ($this->isAppWhitelisted($app)) {
				return true;
			}

			// The provisioning API handles personal preferences on behalf of other apps.
			if ($app === 'provisioning_api'
				&& preg_match('#^/(?:ocsapp/)?apps/provisioning_api/api/v1/config/users/([a-z0-9_-]+)(?:/[^/]+)?$#D', $path, $matches)
				&& $this->isAppWhitelisted($matches[1])) {
				return true;
			}

			if ($url === '/apps/files_external/api/v1/mounts') {
				// fake successful response
				echo '[]';
				exit;
			}

			$this->logger->notice('Blocking access to non-whitelisted app (' . $app . ') for guest', ['app' => 'guests']);
			return false;
		}

		return true;
	}

	public function verifyAccess(IUser $user, IRequest $request): void {
		$url = $request->getPathInfo();

		if (!$this->isUrlAllowed($user, $url)) {
			$app = $this->getRequestedApp($this->normalizePath($url));
			header('HTTP/1.0 403 Forbidden');
			Template::printErrorPage($this->l10n->t(
				'Access to this resource (%s) is forbidden for guests.',
				[$app]
			));
			exit;
		}
	}

	private function normalizePath(string|false $url): string {
		if ($url === false) {
			return '';
		}

		if (substr($url, 0, $this->baseUrlLength) === $this->baseUrl) {
			$url = substr($url, $this->baseUrlLength);
		}

		if (str_starts_with($url, '/index.php/')) {
			$url = substr($url, 10);
		}

		return $url;
	}

	/**
	 * Core has \OC::$REQUESTEDAPP but it isn't set until the routes are matched
	 * taken from \OC\Route\Router::match()
	 */
	private function getRequestedApp(string $url): string {
		if ($url === '') {
			return '';
		}

		if (str_starts_with($url, '/apps/')) {
			// empty string / 'apps' / $app / rest of the route
			[, , $app,] = explode('/', $url, 4);
			return $this->appManager->cleanAppId($app);
		}

		if (str_starts_with($url, '/ocsapp/apps/')) {
			// empty string / 'ocsapp' / 'apps' / $app / rest of the route
			[, , , $app,] = explode('/', $url, 5);
			return $this->appManager->cleanAppId($app);
		}

		if ($url === '/cron.php') {
			return 'core';
		}

		if (str_starts_with($url, '/core/')) {
			return 'core';
		}

		if (str_starts_with($url, '/js/')) {
			return 'core';
		}

		if (str_starts_with($url, '/css/')) {
			return 'core';
		}

		if (str_starts_with($url, '/login')) {
			return 'core';
		}

		if (str_starts_with($url, '/logout')) {
			return 'core';
		}

		if (str_starts_with($url, '/f/')) {
			return 'files';
		}

		if (str_starts_with($url, '/webdav/')) {
			return 'dav';
		}

		if (str_starts_with($url, '/dav/')) {
			return 'dav';
		}

		if (str_starts_with($url, '/call/')) {
			return 'spreed';
		}

		if (str_starts_with($url, '/settings/')) {
			return 'settings';
		}

		if (str_starts_with($url, '/avatar/')) {
			return 'avatar';
		}

		if (str_starts_with($url, '/heartbeat')) {
			return 'heartbeat';
		}

		return 'core';
	}

	/**
	 * @return list<string>
	 */
	public function getWhitelistAbleApps(): array {
		return array_values(array_diff(
			$this->appManager->getInstalledApps(),
			explode(',', self::WHITELIST_ALWAYS)
		));
	}
}
