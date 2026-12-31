<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Unit;

use DateTime;
use DateTimeZone;
use OCA\Ia\Search\DocumentDate;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules that find a Document date (APS-Conecta/ia#217), over made-up openings and ends as Chilean documents write
 * them. That the index, the page and the Model get that date is SearchTest's and AnswersTest's.
 */
class DocumentDateTest extends TestCase {
	/** 1 January 2027, 01:30 in UTC: still 31 December 2026 in Chile. */
	private const NOW = 1798767000;
	/** The file's date in every case: 1 July 2026, 02:00 in UTC, which is 30 June in Chile. */
	private const MODIFIED = 1782871200;
	private const FILE = '2026-06-30';

	private function of(string $text, int $now = self::NOW): string {
		$settings = $this->createStub(Settings::class);
		$settings->method('timezone')->willReturn('America/Santiago');
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (string $said, ?DateTimeZone $zone = null): DateTime => (new DateTime($said === 'now' ? "@$now" : $said))->setTimezone($zone ?? new DateTimeZone('UTC')));
		return (new DocumentDate($settings, $time))->of($text, self::MODIFIED);
	}

	/** @return array<string, array{string, string}> the date, and the text */
	public static function openings(): array {
		return [
			// What a document says of itself.
			'acta with a heading' => ['2026-11-12', "ACTA Nº 7 COMITÉ DE CALIDAD\nFecha: 12-11-2026\nLugar: Sala de reuniones\nAsisten: ocho personas"],
			'acta in its own words' => ['2026-03-03', 'En Valdivia, a 3 de marzo de 2026, siendo las 15:00 horas, se reúne el Consejo de Desarrollo Local.'],
			'acta in days of the month' => ['2026-03-03', 'Acta de constitución. En la ciudad de Los Lagos, a los 3 días del mes de marzo del año 2026, se reúnen las socias.'],
			'acta with its date in the title' => ['2026-03-05', "Acta de la reunión de jefaturas del jueves 5 de marzo de 2026\nPreside la directora."],
			'acta with a subtitle of parts' => ['2026-06-17', "Acta consejo técnico\n\nActa de reunión · 17 de junio de 2026 · Levanta acta: la Directora"],
			'acta written after its meeting' => ['2026-03-03', "ACTA DE REUNIÓN\nFecha de elaboración: 10-03-2026\nFecha de la reunión: 03-03-2026"],
			'acta written after its meeting, whose heading is short' => ['2026-03-03', "Acta Nº 5\nFecha de aprobación: 10/03/2026\nFecha: martes 3 de marzo de 2026"],
			'acta written after its meeting, whose heading has no «de»' => ['2026-03-03', "ACTA\nFecha de elaboración: 10-03-2026\nFecha reunión: 03-03-2026"],
			'acta written after its session, whose heading has no «de»' => ['2026-03-03', "ACTA\nFecha de elaboración: 10-03-2026\nFecha sesión: 03-03-2026"],
			'acta that names a later day' => ['2026-03-03', "Acta Nº 5\nFecha: 03-03-2026\nCompromiso de la jefatura\tFecha: 20-03-2026"],
			'ordinario' => ['2026-11-12', "ORD.: Nº 123\nANT.: Ord. Nº 45, de 3 de enero de 2026, del Servicio de Salud.\nMAT.: Informa dotación.\nVALDIVIA, 12 de noviembre de 2026\nDE: DIRECTORA CESFAM\nA: DIRECTOR DEL SERVICIO"],
			'ordinario in one line, as the reader gives a PDF' => ['2026-11-12', 'ORD.: Nº 123 ANT.: Ord. Nº 45, de 3 de enero de 2026. MAT.: Informa dotación VALDIVIA, 12 NOV. 2026 DE: DIRECTORA'],
			'ordinario that sends an acta' => ['2026-11-12', "ORD.: Nº 124\nMAT.: Remite Acta de 3 de enero de 2026.\nValdivia, 12 de noviembre de 2026"],
			'resolución exenta' => ['2026-03-01', "RESOLUCIÓN EXENTA Nº 512\nPUERTO MONTT, 1º de marzo de 2026\nVISTOS: la Ley Nº 21.180, de 11 de noviembre de 2019; el Decreto Nº 140, de fecha 21 de abril de 2005"],
			'resolución exenta with a stamp' => ['2026-11-02', "RESOLUCIÓN EXENTA Nº 513\nCONCEPCION, 02 NOV 2026"],
			'protocolo with the version it replaces' => ['2026-09-14', "PROTOCOLO DE CURACIONES\nCódigo: PR-017\nFecha de elaboración: 10-01-2021\nFecha de actualización: 14/09/2026\nVigente hasta: 14/09/2029"],
			'protocolo with a last update' => ['2026-09-14', "Protocolo de curaciones\nFecha de creación\t10.01.2021\nÚltima actualización: 14.09.26"],
			'protocolo with a subtitle of parts' => ['2026-09-28', 'No usar en atención real. Plan de evacuación Protocolo · 28 de septiembre de 2026 · Elaborado por: la Directora'],
			'decreto' => ['2026-04-01', "DECRETO ALCALDICIO Nº 1.234\nLos Ángeles, 1 de abril de 2026.-\nVISTOS: el Decreto Supremo Nº 2.296, de 23 de diciembre de 1995"],
			'carta signed at its end' => ['2026-10-05', "Estimada directora:\nPido hora para mi madre.\nSe despide,\nUna vecina\nSantiago, 5 de octubre de 2026"],
			'a port, and a capital «En»' => ['2026-04-02', "Certificado\nEn Puerto Natales, 2 de abril de 2026, se deja constancia."],
			'correo' => ['2026-03-05', "Asunto: Turnos\nFecha: 05-03-2026 08:15\nDe: SOME"],
			'a heading after another cell, in one line' => ['2026-11-12', 'Pauta de box Lugar: Sede Fecha: 12-11-2026 Hora: 15:00'],
			'spreadsheet' => ['2026-03-05', "Planilla de turnos\nFecha\t2026-03-05 00:00:00"],
			'the month cut short' => ['2026-09-07', "Informe\nFecha: 7-sept-26"],
			'two digits of a year' => ['2026-11-12', "Minuta\nFecha: 12/11/26"],
			'today' => ['2026-12-31', "Minuta\nFecha: 31-12-2026"],
			// What is not the document's, or not sure.
			'no date' => [self::FILE, "Pauta de turnos\nEl equipo cambia de turno a las ocho."],
			'a day to come' => [self::FILE, "Invitación\nFecha: 01-01-2027"],
			'the laws it quotes' => [self::FILE, "Instructivo de archivo\nSegún la Ley Nº 21.180, de 11 de noviembre de 2019, y el Decreto Nº 41, de fecha 15 de diciembre de 2012.\nCON FECHA 3 de enero de 2020 se dictó otro."],
			'a term' => [self::FILE, "Convenio\nVigente hasta el 31 de diciembre de 2025.\nFecha de vencimiento: 31-12-2025\nVigencia: 31-12-2025"],
			'a birth' => [self::FILE, "Informe social\nFecha de nacimiento: 12-03-1985\nNacimiento, 12 de marzo de 1985\nAna Castro, 12-03-1985\nF. nac.: 12-03-1985"],
			'a birth of two digits' => [self::FILE, "Informe\nFecha: 12-03-85"],
			'a year alone, and a month' => [self::FILE, "Plan de salud 2025\nFecha: 2025\nValdivia, noviembre de 2025"],
			'a day that does not exist, as the United States writes them' => [self::FILE, "Informe\nFecha: 11-13-2025"],
			'a place that is no comuna' => [self::FILE, "Normas citadas\nMinisterio de Salud, 11 de noviembre de 2019\nDictada en Santiago, 11 de noviembre de 2019"],
			'the next meeting' => [self::FILE, "Acta sin fecha\nPróxima reunión: Valdivia, 3 de diciembre de 2026"],
			'an earlier acta' => [self::FILE, "ACTA\nSe lee el acta anterior, Fecha: 5 de febrero de 2026"],
			'an acta on what a decree says' => [self::FILE, 'Acta de entrega según Decreto Nº 5 de 3 de enero de 2019'],
			'the day an acta was approved' => [self::FILE, 'Acta Nº 4, aprobada el 10 de marzo de 2026'],
			'an hour after the day' => [self::FILE, "Citación\nFecha: 12 de noviembre, 15:00 horas"],
		];
	}

	#[DataProvider('openings')]
	public function testTheDateIsWhatTheDocumentSaysOfItselfOrTheFiles(string $date, string $text): void {
		self::assertSame($date, $this->of($text));
	}

	public function testAComunaIsReadInEachOfItsSpellings(): void {
		foreach (['Mariquina', 'San José de la Mariquina', 'Tiltil', 'Til Til', 'Llaillay', 'Llay Llay', 'Paihuano', 'Paiguano', 'Trehuaco', 'Treguaco', 'Aisén', 'Aysén', 'Coihaique', 'Coyhaique', 'Ránquil', 'Ranquil', 'Marchigüe', 'Marchihue', 'Isla de Pascua', 'Hanga Roa'] as $comuna) {
			self::assertSame('2025-11-12', $this->of("Informe\n$comuna, 12 de noviembre de 2025"), $comuna);
		}
	}

	/** Far from its opening and its end a date is of what it tells. */
	public function testOnlyTheOpeningAndTheEndAreRead(): void {
		$words = static fn (int $characters): string => str_repeat('a ', intdiv($characters, 2));
		$fecha = 'Fecha: 12-11-2025';
		self::assertSame('2025-11-12', $this->of($words(1500 - 18) . "$fecha " . $words(2000)), 'whole in the opening');
		self::assertSame(self::FILE, $this->of($words(1500 - 14) . "$fecha " . $words(2000)), 'cut by its end: 2025 is not 20');
		self::assertSame('2025-11-12', $this->of($words(3000) . " $fecha " . $words(600 - 20)), 'whole in the end');
		self::assertSame(self::FILE, $this->of($words(3000) . " $fecha " . $words(600)), 'before it');
	}

	/** The opening goes before the end: an annex signed later is another document. */
	public function testTheOpeningGoesBeforeTheEnd(): void {
		self::assertSame('2025-11-12', $this->of("Fecha: 12-11-2025\n" . str_repeat('Se acuerda. ', 200) . "\nFecha: 14-11-2025"));
	}

	public function testTheDayIsTheCentresNotTheServers(): void {
		self::assertSame(self::FILE, $this->of('Fecha: 01-01-2027'), '1 January in UTC, not in Chile yet');
		self::assertSame('2027-01-01', $this->of('Fecha: 01-01-2027', self::NOW + 2 * 3600), 'two hours later');
	}
}
