<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Guests\Migration;

use OCA\Guests\Service\ConversionService;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

class OwncloudGuestsMigration implements IRepairStep {

	protected $cachedUserIDs = [];

	public function __construct(
		protected LoggerInterface $logger,
		protected IConfig $config,
		protected IUserManager $userManager,
		protected ConversionService $conversionService,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Converts owncloud guests to nextcloud guests';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if (!$this->shouldRun()) {
			$this->logger->info('Skipping owncloud guests migration, no owncloud guests found');
			return;
		}

		$this->runStep($output);
	}

	protected function shouldRun(): bool {
		$this->cachedUserIDs = $this->config->getUsersForUserValue('owncloud', 'isGuest', '1');
		$count = count($this->cachedUserIDs);
		if ($count === 0) {
			return false;
		}

		$this->logger->info('Found ' . $count . ' owncloud guests to migrate');

		return true;
	}

	/**
	 * For each old guest user, we do the following:
	 * 1. Move the account to the guests backend, keeping its username and password
	 * 2. Delete the old 'isGuest' preference row
	 * 3. Set the quota to '0 B'
	 */
	protected function runStep(IOutput $output): void {
		$output->startProgress(count($this->cachedUserIDs));
		foreach ($this->cachedUserIDs as $userID) {
			if ($ocGuest = $this->userManager->get($userID)) {
				try {
					$this->conversionService->moveToGuestBackend($ocGuest);

					$this->config->deleteUserValue($userID, 'owncloud', 'isGuest');

					$ocGuest->setQuota('0 B');
				} catch (\Exception $e) {
					$output->warning('Could not convert guest ' . $userID . ': ' . $e->getMessage() . ', skipping');
				}
			} else {
				$output->warning('Failed to get user data for guest ' . $userID . ', skipping');
			}

			$output->advance();
		}
	}
}
