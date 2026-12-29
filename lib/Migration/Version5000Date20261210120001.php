<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Migration;

use Closure;
use NCU\User\Directory\IUserDirectory;
use OC\Repair\Events\RepairWarningEvent;
use OCA\Guests\UserBackend;
use OCP\DB\ISchemaWrapper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DropTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Drops guests_users once all of its guests are in the user directory, either as
 * guests or as users of another backend owning the same user id
 */
#[DropTable(table: 'guests_users', description: 'Guests are stored in oc_user_directory')]
class Version5000Date20261210120001 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserDirectory $directory,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('guests_users')) {
			return null;
		}

		$uncopied = $this->connection->tableExists('guests_users') ? $this->countUncopiedGuests() : 0;
		if ($uncopied > 0) {
			$message = 'The guests_users table is kept: ' . $uncopied . ' of its guests are not in the user directory';
			$output->warning($message);
			$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
			return null;
		}

		$schema->dropTable('guests_users');
		return $schema;
	}

	private function countUncopiedGuests(): int {
		$source = $this->connection->getQueryBuilder()->from('guests_users');
		$uncopied = 0;
		foreach ($this->directory->getUnassigned(UserBackend::BACKEND_ID, $source, 'uid') as $uid => $holder) {
			if ($holder?->getUid() !== $uid) {
				$uncopied++;
			}
		}
		return $uncopied;
	}
}
