<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Command;

use OCA\Ia\Refused;
use OCA\Ia\Search\Indexer;
use OCA\Ia\Unavailable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ ia:index [<file>]`: reads one file, or every one, into the index «Buscar en documentos» searches. It names files
 * by their id alone.
 */
class Index extends Command {
	public function __construct(
		private Indexer $indexer,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('ia:index')
			->setDescription('Lee los documentos de la suite para «Buscar en documentos»: uno, o todos')
			->addArgument('file', InputArgument::OPTIONAL, 'Id del archivo; sin él, se leen todos');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$file = $input->getArgument('file');
		try {
			if ($file !== null) {
				$passages = $this->indexer->index((int)$file);
				$output->writeln($passages === null ? 'El archivo no entra en el índice.' : "Pasajes en el índice: $passages.");
				return self::SUCCESS;
			}
			['files' => $files, 'unread' => $unread] = $this->indexer->all();
		} catch (Refused $e) {
			$output->writeln("<error>No se pudo leer: {$e->getMessage()}.</error>");
			return self::FAILURE;
		} catch (Unavailable $e) {
			$output->writeln("<error>{$e->getMessage()}</error>");
			return self::FAILURE;
		}
		$output->writeln("Archivos en el índice: $files.");
		foreach ($unread as $id => $reason) {
			$output->writeln("No se pudo leer el archivo $id: $reason.");
		}
		return self::SUCCESS;
	}
}
