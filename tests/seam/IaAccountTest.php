<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The IA account's tracer (APS-Conecta/ia#146): the repair step that installs it makes the account
 * when it is missing — disabled for login, with no quota, a member of «Todo el personal» only, and
 * in no group where that group is missing — and an account already there is left as it is, so it
 * outlives a maintenance:repair (ADR 0007). Only occ's answers are asserted.
 */
final class IaAccountTest extends SeamTestCase {
	/** The IA account, as ADR 0007 names it. */
	private const IA_ACCOUNT = 'ia-lectura';
	/** «Todo el personal» (`all-staff`), the staff group the account is a member of only (ADR 0007). */
	private const STAFF = 'all-staff';

	/** @var array<string, mixed>|null what occ user:info answered for the account right after install, null when install made none */
	private static ?array $installed = null;
	/** @var array<string, mixed>|null what occ user:info answered once the repair made it with «Todo el personal» there, null when it made none */
	private static ?array $made = null;
	/** @var array<string, mixed>|null what occ user:info answered after a second maintenance:repair, null when there is no account */
	private static ?array $repaired = null;
	/** @var array<string, mixed>|null what occ user:info answered after the account was enabled and regrouped by hand, then repaired, null when there is no account */
	private static ?array $left = null;
	/** A group besides «Todo el personal» the account was put in by hand, to see the repair regroup nothing. */
	private static string $other = '';

	public static function setUpBeforeClass(): void {
		self::$installed = self::accountInfo(self::IA_ACCOUNT);
		if (self::$installed !== null) {
			self::occ('user:delete', self::IA_ACCOUNT);
		}
		self::occ('group:add', self::STAFF);
		self::occ('maintenance:repair');
		self::$made = self::accountInfo(self::IA_ACCOUNT);
		self::occ('maintenance:repair');
		self::$repaired = self::accountInfo(self::IA_ACCOUNT);
		if (self::$made !== null) {
			self::occ('user:enable', self::IA_ACCOUNT);
			self::$other = self::group(self::IA_ACCOUNT);
			self::occ('maintenance:repair');
			self::$left = self::accountInfo(self::IA_ACCOUNT);
		}
	}

	public static function tearDownAfterClass(): void {
		// What the class changed by hand goes back, so later classes meet the install's account.
		if (self::$installed !== null) {
			self::occ('user:disable', self::IA_ACCOUNT);
		}
		self::occ('group:delete', self::STAFF);
		parent::tearDownAfterClass();
	}

	public function testInstallMakesTheAccountWhenTodoElPersonalIsMissing(): void {
		self::assertNotNull(self::$installed, 'the install made no IA account');
		self::assertFalse(self::$installed['enabled']);
		self::assertSame('none', self::$installed['quota']);
		self::assertSame([], self::$installed['groups'], 'the install put the account in a group');
	}

	public function testTheRepairMakesItWhenMissingInTodoElPersonalOnly(): void {
		self::assertNotNull(self::$made, 'the repair made no account');
		self::assertSame('IA', self::$made['display_name']);
		self::assertFalse(self::$made['enabled']);
		self::assertSame('none', self::$made['quota']);
		self::assertSame([self::STAFF], self::$made['groups']);
	}

	public function testItOutlivesAMaintenanceRepair(): void {
		self::assertNotNull(self::$repaired, 'the account did not survive maintenance:repair');
		self::assertSame(
			[self::$made['enabled'], self::$made['quota'], self::$made['groups']],
			[self::$repaired['enabled'], self::$repaired['quota'], self::$repaired['groups']],
			'maintenance:repair changed the account'
		);
	}

	public function testAnExistingAccountIsLeftAsItIs(): void {
		self::assertNotNull(self::$left, 'the repair removed the account');
		self::assertTrue(self::$left['enabled'], 'the repair re-disabled the account');
		self::assertEqualsCanonicalizing([self::STAFF, self::$other], self::$left['groups'], 'the repair regrouped the account');
	}
}
