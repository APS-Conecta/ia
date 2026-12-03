<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use ZipArchive;

/**
 * The Acta anterior carries its Pendientes and Acuerdos (APS-Conecta/ia#60, ADR 0004): choosing an
 * Acta anterior on «Nueva acta» copies its Meeting's typed header and Destination, and offers for
 * the Tabla the items under «PENDIENTES» and the rows of «ACUERDOS Y COMPROMISOS» as people
 * corrected them in its file. Each Acta here is of a Meeting with no text, written at once without
 * the Model, and then corrected through WebDAV with the fixture acta-anterior-corregida.odt.
 */
final class ActaAnteriorTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/meetings';
	/** What the corrected fixture offers, Pendientes first, in the file's order. */
	private const OFFERED = [
		'Pendiente: Definir el horario de extensión de diciembre',
		'Pendiente: Actualizar el mural del pasillo',
		'Seguimiento del acuerdo 1: Revisar el stock de insumos de curación',
		'Seguimiento del acuerdo 2: Coordinar la campaña de influenza con los colegios del sector',
		'Seguimiento de un acuerdo: Presentar el informe de listas de espera',
	];
	private const NO_PENDIENTES = 'El acta anterior ya no tiene el título «PENDIENTES»: no se ofrece ningún pendiente.';
	private const NO_ACUERDOS = 'El acta anterior ya no tiene el título «ACUERDOS Y COMPROMISOS»: no se ofrece ningún acuerdo.';

	private static string $secretary;

	public static function setUpBeforeClass(): void {
		self::$secretary = self::person();
	}

	public function testTheHeaderIsCopiedAndTheCorrectedFilesPendientesAndAcuerdosAreOffered(): void {
		$tag = bin2hex(random_bytes(3));
		$folder = self::folder(self::$secretary, "Consejo $tag");
		[$id, $acta] = self::actaOf(self::$secretary, [
			'title' => "Consejo técnico $tag", 'folder' => $folder, 'consent' => true,
			'place' => " Sala de reuniones $tag ",
			'presides' => "Carolina Fuentes $tag — Directora",
			'attendees' => "Ana Pérez $tag — Enfermera coordinadora\n\nLuis Soto $tag",
			'excused' => "Pedro Soto $tag",
			'tabla' => "Extensión horaria $tag",
		]);
		// As first written, with no text, the Acta has nothing under either heading.
		self::assertSame([], self::carryOver(self::$secretary, $id)['items']);

		$fileId = self::upload(self::$secretary, $acta, self::corrected());
		self::assertSame(self::file(self::$secretary, $acta)['fileId'], $fileId, 'the correction is a new version of the same file');

		self::assertSame([
			'title' => "Consejo técnico $tag",
			'place' => "Sala de reuniones $tag",
			'presides' => "Carolina Fuentes $tag — Directora",
			'attendees' => "Ana Pérez $tag — Enfermera coordinadora\nLuis Soto $tag",
			'folder' => ['id' => $folder, 'name' => "Consejo $tag"],
			'items' => self::OFFERED,
			'notices' => [],
		], self::carryOver(self::$secretary, $id));
	}

	public function testAMissingHeadingOffersNothingFromItAndSaysWhy(): void {
		$folder = self::folder(self::$secretary, 'Sin títulos');
		[$id, $acta] = self::actaOf(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);

		self::upload(self::$secretary, $acta, self::corrected(['PENDIENTES']));
		$carried = self::carryOver(self::$secretary, $id);
		self::assertSame([array_slice(self::OFFERED, 2), [self::NO_PENDIENTES]], [$carried['items'], $carried['notices']]);

		self::upload(self::$secretary, $acta, self::corrected(['ACUERDOS <text:span text:style-name="T1">Y</text:span> COMPROMISOS']));
		$carried = self::carryOver(self::$secretary, $id);
		self::assertSame([array_slice(self::OFFERED, 0, 2), [self::NO_ACUERDOS]], [$carried['items'], $carried['notices']]);

		self::upload(self::$secretary, $acta, self::corrected(['PENDIENTES', 'ACUERDOS <text:span text:style-name="T1">Y</text:span> COMPROMISOS']));
		$carried = self::carryOver(self::$secretary, $id);
		self::assertSame([[], [self::NO_PENDIENTES, self::NO_ACUERDOS]], [$carried['items'], $carried['notices']]);
	}

	public function testADestinationTheSecretarioCanNoLongerOpenIsNotCopied(): void {
		$folder = self::folder(self::$secretary, 'Se va el destino');
		[$id, $acta] = self::actaOf(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);
		self::transfer(self::$secretary, 'MOVE', $acta, 'acta-movida.odt');
		self::remove(self::$secretary, 'Se va el destino');
		$carried = self::carryOver(self::$secretary, $id);
		self::assertSame(['Reunión de sector', null], [$carried['title'], $carried['folder']]);
	}

	public function testOnlyTheSecretariosOwnMeetingWithAReadableActaIsCarriedOver(): void {
		$folder = self::folder(self::$secretary, 'Rechazos');
		[$id, $acta] = self::actaOf(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);

		$someoneElse = self::ocs(self::person(), 'GET', self::API . "/$id/carry-over");
		self::assertSame([404, 'No encontramos esa reunión.'], [$someoneElse['status'], $someoneElse['data']['message']]);
		$none = self::ocs(self::$secretary, 'GET', self::API . '/999999999/carry-over');
		self::assertSame(404, $none['status']);

		self::upload(self::$secretary, $acta, 'no es un ODT');
		$unreadable = self::ocs(self::$secretary, 'GET', self::API . "/$id/carry-over");
		self::assertSame([422, 'No se pudo leer el archivo: puede estar dañado o protegido con contraseña.'], [$unreadable['status'], $unreadable['data']['message']]);

		self::remove(self::$secretary, $acta);
		$gone = self::ocs(self::$secretary, 'GET', self::API . "/$id/carry-over");
		self::assertSame([422, 'Esa reunión ya no tiene su acta: elige otra acta anterior.'], [$gone['status'], $gone['data']['message']]);

		$recording = self::startMeeting(self::$secretary, ['title' => 'En curso', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$early = self::ocs(self::$secretary, 'GET', self::API . "/$recording/carry-over");
		self::assertSame([422, 'Esa reunión ya no tiene su acta: elige otra acta anterior.'], [$early['status'], $early['data']['message']]);
		self::endMeeting(self::$secretary, $recording);
	}

	/**
	 * Starts a Meeting of $person's with $body, ends it with no Piece so that its Acta is written at
	 * once, and answers the Meeting's id and the Acta's path in their Files.
	 *
	 * @param array<string, mixed> $body
	 * @return array{0: int, 1: string}
	 */
	private static function actaOf(string $person, array $body): array {
		$id = self::startMeeting($person, $body)['data']['meeting']['id'];
		$ended = self::endMeeting($person, $id)['data']['meeting'];
		self::assertSame('ready', $ended['state']);
		return [$id, $ended['acta']['folder'] . '/' . $ended['acta']['name']];
	}

	/** @return array<string, mixed> $person's carry-over of their Meeting $id's Acta */
	private static function carryOver(string $person, int $id): array {
		$answer = self::ocs($person, 'GET', self::API . "/$id/carry-over");
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['carryOver'];
	}

	/**
	 * The corrected fixture, with each heading of $plain turned into a paragraph, as a person who
	 * restyles a heading leaves it.
	 *
	 * @param list<string> $plain each heading's XML content, as the fixture writes it
	 */
	private static function corrected(array $plain = []): string {
		$fixture = __DIR__ . '/fixtures/acta-anterior-corregida.odt';
		if ($plain === []) {
			return (string)file_get_contents($fixture);
		}
		$copy = sys_get_temp_dir() . '/ia-acta-anterior-' . bin2hex(random_bytes(3)) . '.odt';
		copy($fixture, $copy);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($copy));
		$content = (string)$zip->getFromName('content.xml');
		foreach ($plain as $heading) {
			$found = '<text:h text:style-name="Seccion" text:outline-level="1">' . $heading . '</text:h>';
			self::assertStringContainsString($found, $content, "the fixture has no heading $heading");
			$content = str_replace($found, "<text:p>$heading</text:p>", $content);
		}
		$zip->addFromString('content.xml', $content);
		$zip->close();
		$odt = (string)file_get_contents($copy);
		unlink($copy);
		return $odt;
	}
}
