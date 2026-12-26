<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Refused;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The suite's reader (gestion-aio ADR 0008), which turns a file into passages, scans included, and keeps nothing.
 */
class DocumentReader {
	/** The endings of the files the reader knows. */
	private const FORMATS = ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'pptx', 'odp', 'txt', 'md', 'eml', 'zip', 'png', 'jpg', 'jpeg', 'tif', 'tiff'];
	/** Those of the files whose text can be in images. */
	private const IMAGES = ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff'];
	private const ONLY_IMAGES = 'solo imágenes sin texto';
	/** Seconds a file may take: a little over the hour after which the reader gives it up. */
	private const TIMEOUT = 3700;
	/** Why the reader can't read a file, by the reason it gives. */
	private const REASONS = [
		'password' => 'pide contraseña',
		'damaged' => 'archivo dañado',
		'too_large' => 'demasiado grande',
		'unsupported' => 'formato que no se lee',
		'no_text' => 'sin texto',
		'timeout' => 'tardó demasiado en leerse',
	];

	public function __construct(
		private IClientService $clients,
		private Settings $settings,
		private LoggerInterface $logger,
	) {
	}

	/** Whether the reader knows the format of a file named $name. */
	public static function reads(string $name): bool {
		return in_array(self::ending($name), self::FORMATS, true);
	}

	/**
	 * @param ?int $scanned the most pages with no text layer that $file may have, null for any number
	 * @return ?list<array{text: string, place: string, scanned: bool}> $file's passages, in its order; scanned: some page of the file was read with OCR; null when it has more such pages than asked for
	 * @throws Refused with the reason, in a few words, when the file can't be read
	 * @throws Unavailable when the reader doesn't answer
	 */
	public function passages(File $file, ?int $scanned = null): ?array {
		$copy = self::copy($file);
		try {
			// The file's ending alone: Nextcloud's diagnostics can log an address, and a name tells about its document.
			$answer = $this->clients->newClient()->request('POST', $this->settings->readerUrl() . 'v1/passages?name=documento.' . self::ending($file->getName()) . ($scanned === null ? '' : "&ocr_pages=$scanned"), [
				'body' => $copy,
				'timeout' => self::TIMEOUT,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => true],
			]);
			$status = $answer->getStatusCode();
			$said = json_decode((string)$answer->getBody(), true);
		} catch (Throwable $e) {
			$status = $e::class;
		}
		if (isset($said['reason'])) {
			$images = $said['reason'] === 'no_text' && in_array(self::ending($file->getName()), self::IMAGES, true);
			throw new Refused($images ? self::ONLY_IMAGES : self::REASONS[$said['reason']] ?? $said['reason']);
		}
		if (isset($said['needs_ocr'])) {
			return null;
		}
		if (!isset($said['passages'])) {
			$this->logger->warning('The reader did not read the file {file}: {status}', ['file' => $file->getId(), 'status' => $status]);
			throw new Unavailable('El lector de documentos de la suite no responde. Prueba de nuevo más tarde.');
		}
		return array_map(static fn (array $passage): array => $passage + ['scanned' => $said['scanned']], $said['passages']);
	}

	/**
	 * The content of $file apart from it: while a file is open nobody can change or move it, and a scan takes minutes.
	 *
	 * @return resource
	 */
	private static function copy(File $file) {
		try {
			$content = $file->fopen('r');
		} catch (Throwable) {
			$content = false;
		}
		if ($content === false) {
			throw new Refused('no se pudo abrir');
		}
		$copy = fopen('php://temp', 'r+');
		stream_copy_to_stream($content, $copy);
		fclose($content);
		rewind($copy);
		return $copy;
	}

	private static function ending(string $name): string {
		return strtolower(pathinfo($name, PATHINFO_EXTENSION));
	}
}
