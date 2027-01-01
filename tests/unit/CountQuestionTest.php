<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Unit;

use OCA\Ia\Search\CountQuestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules that know a Question which asks how many documents of a Document type there are (APS-Conecta/ia#325), over
 * questions as people write them. That it is then counted, and any other searched, is tests/seam/CountQuestionTest's.
 */
class CountQuestionTest extends TestCase {
	private const FARMACIA = 12;
	private const MENTAL = 15;
	private const ACTAS = 30;
	private const COMITE = 31;
	private const VIDA = 32;
	/** Two are called the same; a name can hold a year or a sign, or be a type's. */
	private const TEAMS = [self::FARMACIA => 'Farmacia', self::MENTAL => 'Salud Mental', 21 => 'Bodega', 22 => 'BODEGA', self::ACTAS => 'Actas', self::COMITE => 'Comité 2026', self::VIDA => 'Salud + Vida', 40 => '···'];
	private const THIS_YEAR = 2031;

	/** @return iterable<string, array{string, string, ?int, ?int}> the question, and the type, the team and the year it asks for */
	public static function counted(): iterable {
		$known = [
			// The ways to ask for a number.
			['¿Cuántas actas hay?', 'acta'],
			['cuantas actas', 'acta'],
			['CUÁNTOS PROTOCOLOS TENEMOS', 'protocolo'],
			['¿Qué cantidad de informes existen?', 'informe'],
			['número de actas', 'acta'],
			['¿Cuál es el número de oficios que tenemos?', 'resolucion'],
			['Número total de protocolos', 'protocolo'],
			['total de resoluciones', 'resolucion'],
			['Cuenta las actas', 'acta'],
			['cuenta todos los protocolos que hay', 'protocolo'],
			['¿Puedes contar los informes?', 'informe'],
			['Dime cuántas actas tengo', 'acta'],
			['Hola, ¿me puedes decir cuántos informes hay, por favor?', 'informe'],
			['Quiero saber cuántas guías hay. Gracias', 'instructivo'],
			['¿Cuántas son las actas?', 'acta'],
			// Every noun of a type, and its whole name.
			['¿Cuántos instructivos hay?', 'instructivo'],
			['¿Cuántos instructivos y guías hay?', 'instructivo'],
			['¿Cuántas resoluciones y oficios hay?', 'resolucion'],
			// The verbs that only say that they exist.
			['¿Cuántas actas hay guardadas en total?', 'acta'],
			['¿Cuántas actas hubo?', 'acta'],
			['¿Cuántos informes se hicieron?', 'informe'],
			// A year.
			['¿Cuántas actas hay de 2026?', 'acta', null, 2026],
			['¿Cuántas actas 2026 tenemos?', 'acta', null, 2026],
			['Actas de 2026, ¿cuántas son?', 'acta', null, 2026],
			['¿Cuántas resoluciones hay del año 2025?', 'resolucion', null, 2025],
			['¿Cuántas actas se han hecho este año?', 'acta', null, self::THIS_YEAR],
			['En 2024, ¿cuántos informes hubo?', 'informe', null, 2024],
			['¿Cuántos protocolos hay del año pasado?', 'protocolo', null, self::THIS_YEAR - 1],
			['¿cuántas actas se hicieron el año pasado?', 'acta', null, self::THIS_YEAR - 1],
			// A team.
			['¿Cuántas actas hay de Farmacia?', 'acta', self::FARMACIA],
			['¿Cuántas actas tiene la farmacia?', 'acta', self::FARMACIA],
			['¿Cuántos protocolos hay en la unidad de Salud Mental?', 'protocolo', self::MENTAL],
			['¿Cuántas actas del equipo Farmacia hay de 2026?', 'acta', self::FARMACIA, 2026],
			['¿Cuántas actas de 2026 están en la carpeta de farmacia?', 'acta', self::FARMACIA, 2026],
			["¿Cuántas actas hay del Comite\u{301} 2026?", 'acta', self::COMITE],
			['¿Cuántas actas hay del comité 2026 de 2025?', 'acta', self::COMITE, 2025],
			['¿Cuántas actas hay en Actas?', 'acta', self::ACTAS],
			['¿Cuántas actas hay de Salud + Vida?', 'acta', self::VIDA],
			['¿Cuántas actas hay de SALUD+VIDA?', 'acta', self::VIDA],
		];
		foreach ($known as $one) {
			yield $one[0] => $one + [2 => null, 3 => null];
		}
	}

	/** @return iterable<string, array{string}> */
	public static function searched(): iterable {
		$others = [
			// Another thing is counted.
			'¿Cuántas horas dura el acta?', '¿Cuántos acuerdos hay en las actas?', '¿Cuántos tienen los protocolos?', '¿Cuántas hay en las actas?', '¿Cuántas copias de actas hay?',
			'¿Cuántas circulares hay?', '¿Cuántos documentos hay?', '¿Cuántos otros hay?',
			// It is asked for something else than a number of documents.
			'¿Qué actas hay de 2026?', '¿Hay actas de 2026?', 'actas de 2026', '¿Cuál es el número de acta?', '¿Cuál es el número de las resoluciones de 2026?', 'Cuéntame las actas de 2026', '¿Cuánto hay?',
			// It says more than a type, a team and a year.
			'¿Cuántas actas hablan de los turnos?', '¿Cuántas actas faltan por firmar?', '¿Cuántas actas no hay?', '¿Cuántas actas vigentes hay?', '¿Cuántas actas hay sobre Farmacia?', '¿Cuántas actas hay fuera de Farmacia?',
			'¿Cuántas actas hay de marzo?', '¿Cuántas actas hay de marzo de 2026?', '¿Cuántas actas hay desde 2024?', '¿Cuántas actas hay antes de 2024?', '¿Cuántas actas hay de 2025 y 2026?', '¿Cuántas actas hay entre 2024 y 2026?',
			'¿Cuántas actas hay de 2025 2026?', '¿Cuántas actas hay de 26?', '¿Cuántas actas hay de 20266?', '¿Cuántas actas y protocolos hay?', '¿Cuántas actas hay de Farmacia y Salud Mental?', '¿Cuántas actas hay, y qué dicen?',
			'¿Cuántas actas hay de hoy?', '¿Y de 2025?',
			'¿Cuántas actas hay >2024?', '¿Cuántas actas hay 2024+?', '¿Cuántas actas hay ≥ 2024?', '¿Cuántas actas hay 日本?',
			// No team of theirs, or two of the same name.
			'¿Cuántas actas hay de Dirección?', '¿Cuántas actas hay de Farmacias?', '¿Cuántas actas hay de Bodega?',
			'', '¿?', str_repeat('hay ', 250) . 'actas',
		];
		foreach ($others as $question) {
			yield mb_substr($question, 0, 60) => [$question];
		}
	}

	#[DataProvider('counted')]
	public function testACountQuestionIsKnownWhole(string $question, string $type, ?int $team, ?int $year): void {
		self::assertSame(['type' => $type, 'team' => $team, 'year' => $year], CountQuestion::filters($question, self::TEAMS, self::THIS_YEAR));
	}

	#[DataProvider('searched')]
	public function testAnyOtherIsNotKnown(string $question): void {
		self::assertNull(CountQuestion::filters($question, self::TEAMS, self::THIS_YEAR));
	}

	public function testATeamIsOneOfThePersonsAlone(): void {
		self::assertNull(CountQuestion::filters('¿Cuántas actas hay de Farmacia?', [], self::THIS_YEAR));
		self::assertSame(['type' => 'acta', 'team' => null, 'year' => null], CountQuestion::filters('¿Cuántas actas hay?', [], self::THIS_YEAR));
	}
}
