<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Command;

use OCA\Ia\Access\Access;
use OCA\Ia\Bulletin\Bulletins;
use OCA\Ia\Db\BulletinMapper;
use OCA\Ia\Migration\IaAccount;
use OCA\Ia\Refused;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ ia:bulletin:preset <editor-group> <source>...`: makes the preset Bulletin (CONTEXT.md) when there is none, and
 * its group an Editor group. The suite runs it on install and on every upgrade, so it makes all of it or nothing.
 */
class BulletinPreset extends Command {
	use TTransactional;

	private const NAME = 'Resumen del establecimiento';
	/** For Monday: written in the Off hours that end on it, from Sunday night (Schedule). */
	private const SCHEDULE = ['kind' => 'weekly', 'day' => 1];

	public function __construct(
		private Bulletins $bulletins,
		private BulletinMapper $mapper,
		private Access $access,
		private Settings $settings,
		private IUserManager $users,
		private IDBConnection $db,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('ia:bulletin:preset')
			->setDescription('Crea el boletín semanal «' . self::NAME . '» para todo el personal, si no existe')
			->addArgument('editor-group', InputArgument::REQUIRED, 'Id del grupo que lo edita; queda como grupo editor')
			->addArgument('source', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Carpetas que lee, con la ruta en que las ve la cuenta «IA»');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$preset = $this->mapper->byId($this->settings->preset());
		if ($preset !== null) {
			$output->writeln("El boletín «{$preset->getName()}» ya existe: no se cambió nada.");
			return self::SUCCESS;
		}
		try {
			$sources = $this->sources($input->getArgument('source'));
			$this->atomic(function () use ($input, $sources): void {
				$group = $input->getArgument('editor-group');
				$this->settings->setPreset($this->bulletins->add(IaAccount::ACCOUNT, $group, [
					'name' => self::NAME,
					'sources' => $sources,
					'readers' => [IaAccount::STAFF],
					'schedule' => self::SCHEDULE,
					'readsAsIa' => true,
				])->getId());
				$this->settings->addEditorGroup($group);
			}, $this->db);
		} catch (Refused $refused) {
			$output->writeln("<error>{$refused->getMessage()}</error>");
			return self::FAILURE;
		}
		$output->writeln('Se creó el boletín «' . self::NAME . '».');
		return self::SUCCESS;
	}

	/**
	 * @param list<string> $paths folders in the IA account's Files
	 * @return list<array{type: string, id: string}>
	 * @throws Refused naming the first one that isn't there, or the account when it is missing
	 */
	private function sources(array $paths): array {
		if (!$this->users->userExists(IaAccount::ACCOUNT)) {
			throw new Refused('Falta la cuenta «' . IaAccount::ACCOUNT . '»: créala con «occ maintenance:repair».');
		}
		return array_map(function (string $path): array {
			$folder = $this->access->mounted(IaAccount::ACCOUNT, $path) ?? throw new Refused("La cuenta «IA» no encuentra la carpeta «{$path}».");
			return ['type' => 'folder', 'id' => (string)$folder->getId()];
		}, $paths);
	}
}
