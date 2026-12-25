<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Migration;

use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Security\ISecureRandom;

/**
 * Creates the IA account (ADR 0007) when «IA» is installed or upgraded and it is missing: disabled, so nobody
 * logs in as it, with a password nobody knows and no quota, a member of «Todo el personal» only — so the
 * Bulletin that reads as it opens only what every staff member can. An account already there is left as it is.
 */
class IaAccount implements IRepairStep {
	/** The IA account's uid, the one source of it (ADR 0007): `Bulletins::actor` reads it too. */
	public const ACCOUNT = 'ia-lectura';
	/** «Todo el personal»: the preset Bulletin's Readers too. */
	public const STAFF = 'all-staff';

	public function __construct(
		private IUserManager $users,
		private IGroupManager $groups,
		private ISecureRandom $random,
	) {
	}

	public function getName(): string {
		return 'Create the IA account of the Bulletins';
	}

	public function run(IOutput $output): void {
		if ($this->users->userExists(self::ACCOUNT)) {
			return;
		}
		/** @var \OCP\IUser $account */
		$account = $this->users->createUser(self::ACCOUNT, $this->random->generate(64));
		$account->setDisplayName('IA');
		$account->setQuota('none');
		$account->setEnabled(false);
		// A Nextcloud without the suite has no «Todo el personal»: the account is made, in no group.
		$this->groups->get(self::STAFF)?->addUser($account);
	}
}
