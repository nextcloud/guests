<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Migration;

use Closure;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OC\Repair\Events\RepairWarningEvent;
use OCA\Guests\AppInfo\Application;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Copies the guests, with their password hashes, into the user directory
 *
 * The email address a guest was invited with is kept in the guests/email
 * preference, unless that preference is already set.
 */
class Version5000Date20261210120000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserDirectory $directory,
		private readonly IUserConfig $userConfig,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->connection->tableExists('guests_users')) {
			return;
		}

		$this->directory->importFrom(UserBackend::BACKEND_ID, $this->getSource(), uid: 'uid', externalId: 'uid', displayName: 'displayname', passwordHash: 'password');
		$skipped = [];
		foreach ($this->directory->getUnassigned(UserBackend::BACKEND_ID, $this->getSource(), 'uid') as $uid => $holder) {
			$skipped[$uid] = true;
			$this->reportSkipped($output, $uid, $holder);
		}
		$this->keepInvitationEmails($skipped);
	}

	private function getSource(): IQueryBuilder {
		return $this->connection->getQueryBuilder()->from('guests_users');
	}

	/**
	 * Keep the email addresses that differ from the user id, the default of the guests/email preference
	 *
	 * @param array<array-key, true> $skipped by user id
	 */
	private function keepInvitationEmails(array $skipped): void {
		$select = $this->getSource();
		$select->select('uid', 'email')
			->where($select->expr()->isNotNull('email'))
			->andWhere($select->expr()->neq($select->func()->lower('email'), 'uid_lower'));
		$result = $select->executeQuery();
		while ($row = $result->fetch()) {
			$uid = (string)$row['uid'];
			$email = (string)$row['email'];
			if ($email !== '' && !isset($skipped[$uid]) && !$this->userConfig->hasKey($uid, Application::APP_ID, 'email')) {
				$this->userConfig->setValueString($uid, Application::APP_ID, 'email', $email);
			}
		}
		$result->closeCursor();
	}

	/**
	 * @param ?IDirectoryEntry $holder the user having the user id or login name, case-insensitively
	 */
	private function reportSkipped(IOutput $output, string $uid, ?IDirectoryEntry $holder): void {
		if ($holder?->getUid() === $uid) {
			$output->info('Guest "' . $uid . '" is also an account of the ' . $holder->getBackendId() . ' user backend, which keeps the user id; the guest password is no longer used');
			return;
		}
		$reason = $holder === null
			? 'its external id is already used by another user'
			: 'it conflicts with user "' . $holder->getUid() . '" of the ' . $holder->getBackendId() . ' user backend';
		$this->warn($output, 'Guest "' . $uid . '" was not copied: ' . $reason);
	}

	private function warn(IOutput $output, string $message): void {
		$output->warning($message);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
	}
}
