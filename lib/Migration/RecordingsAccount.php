<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Migration;

use OCA\Ia\Escriba\Recordings;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Security\ISecureRandom;

/**
 * Creates the Recordings account (ADR 0005) when «IA» is installed or upgraded and it is missing:
 * disabled, so nobody logs in as it, with a password nobody knows and no quota, so a long Meeting
 * never runs out of room. An account already there is left as it is, with its Recordings.
 */
class RecordingsAccount implements IRepairStep {
	public function __construct(
		private IUserManager $users,
		private ISecureRandom $random,
	) {
	}

	public function getName(): string {
		return 'Create the Recordings account of «Escriba Virtual»';
	}

	public function run(IOutput $output): void {
		if ($this->users->userExists(Recordings::ACCOUNT)) {
			return;
		}
		// Nextcloud's database backend creates accounts, so this answers the account, never false.
		/** @var \OCP\IUser $account */
		$account = $this->users->createUser(Recordings::ACCOUNT, $this->random->generate(64));
		$account->setDisplayName('Grabaciones de «Escriba Virtual»');
		$account->setQuota('none');
		$account->setEnabled(false);
	}
}
