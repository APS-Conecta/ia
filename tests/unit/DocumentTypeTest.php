<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Unit;

use OCA\Ia\Search\DocumentType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules that find a Document type (APS-Conecta/ia#321), over made-up names and openings as Chilean centres write them.
 * That the index and the list get that type is UpkeepTest's and DocumentListTest's.
 */
class DocumentTypeTest extends TestCase {
	/** @return array<string, array{string, string}> the type, and the name without its ending */
	public static function names(): array {
		return self::named([
			'acta' => ['ACTA_reunion 12-11', 'Acta consejo técnico, marzo 2026', 'acta12', '2026-03-18 Acta SOME', 'ActaReunionSector', 'Actas 2026', 'Copia de Acta comité de calidad',
				'Borrador acta CODELO', 'Acta entrega protocolo de caídas', 'Minuta reunión de jefaturas', 'MINUTA DE REUNIÓN'],
			'protocolo' => ['Prot. curaciones v3 FINAL', 'PROTOCOLO_CAIDAS', 'Protocolo cadena de frío', '03 Protocolo resolución de conflictos', 'Actualización protocolo IAAS', 'Protocolo llenado de actas'],
			'instructivo' => ['Pauta de cotejo', 'Pauta de consejería para bajar la sal', 'Instructivo apertura de ventanillas', 'Guía clínica HTA', 'GUIA ERA niños', 'Procedimiento de pedidos a bodega 2026',
				'Manual de inducción', 'Lista de chequeo carro de paro', 'Guía del protocolo de caídas', "Gui\u{0301}a rápida REM"],
			'informe' => ['Informe quiebre de losartán, julio 2026', 'Resumen inasistencias 2026', 'Resumen acta marzo', 'REPORTE_mensual', 'Informe sobre la resolución 45'],
			'resolucion' => ['Ord. 123', 'ORD N° 45 dotación', 'Ordinario Nº 12', 'Res. Ex. N° 45', 'Res 1180 comité de calidad', 'REX 45', 'Resolución 1.180, comité de calidad', 'Oficio 214, turnos de verano', 'Of. 33',
				'Memo turnos', 'Circular N° 7', 'Respuesta a oficio 12', 'Resol. 45', 'Resol. Ex. 12', 'Circ. 4', 'Of. Circ. 3'],
			'otro' => ['Minuta', 'doc001', 'IMG_20261112', 'Reunión 3 de diciembre', 'Ley 20.584, derechos y deberes', 'Decreto 41 de 2012, fichas clínicas', 'Guía de despacho 8812', 'Taller resolución de conflictos',
				// What only mentions a document of another type, or is made for one.
				'Observaciones al acta', 'Libro de actas', 'Carta acta marzo', 'Formato acta reunión', 'Presentación protocolo caídas', 'Listado de protocolos', 'Capacitación en el protocolo de caídas',
				// A word that holds another.
				'Pacto de convivencia', 'Consentimiento informado', 'Reunión ordinaria', 'Orden de compra 33', 'Resultados encuesta'],
		]);
	}

	/** @return array<string, array{string, string}> the type, and how the text of a «doc001» opens */
	public static function openings(): array {
		return self::named([
			'acta' => ["CENTRO DE SALUD FAMILIAR LOS AROMOS\nDirección\n\nACTA DE REUNIÓN N° 5\nFecha: 12-11-2026", 'Acta de reunión · 17 de junio de 2026 · Levanta acta: la Directora', 'CESFAM LOS AROMOS ACTA DE REUNIÓN N° 5 Asisten: ocho personas'],
			'protocolo' => ["Los Aromos\nProtocolo de curaciones\nCódigo: PR-017", "PROTOCOLO: MANEJO DE ACTAS\nSe levanta acta de cada reunión."],
			'instructivo' => ["Guía para el uso del ecógrafo\n1. Encender.", 'PAUTA DE COTEJO CARRO DE PARO'],
			'informe' => ["INFORME DE GESTIÓN\nPrimer semestre", "Resumen de metas sanitarias\nNoviembre"],
			'resolucion' => ["ORD.: Nº 123\nANT.: Acta de 3 de enero de 2026.\nMAT.: Remite Protocolo de caídas.", 'APRUEBA PROTOCOLO DE CAÍDAS. RESOLUCIÓN EXENTA N° 45. VISTOS: la ley', "OFICIO CIRCULAR N° 2\nPuerto Montt"],
			'otro' => ['', "Estimada directora:\nJunto con saludar, adjunto acta de la reunión y el protocolo.", "Notas del taller\nSe leyó el\nacta y quedó aprobada.", "Tabla\nActa anterior\nVarios",
				"LEY NÚM. 20.584\nRESOLUCIÓN EXENTA que la aplica", 'La Unidad revisa el Protocolo de caídas cada año.', str_repeat('Texto del taller. ', 30) . "\nACTA DE REUNIÓN"],
		]);
	}

	#[DataProvider('names')]
	public function testTheNameGivesTheType(string $type, string $name): void {
		self::assertSame($type, DocumentType::of($name));
	}

	#[DataProvider('openings')]
	public function testTheFirstLinesGiveItWhenTheNameSaysNothing(string $type, string $opening): void {
		self::assertSame($type, DocumentType::of('doc001', $opening));
	}

	public function testAWordCutWhereTheFirstLinesEndDoesNotCount(): void {
		// The first lines are 400 characters. Cut at them: «Prot|ección», «Pro|tocolo».
		self::assertSame('otro', DocumentType::of('doc001', str_repeat('x', 395) . "\nProtección de datos\n"));
		self::assertSame('otro', DocumentType::of('doc001', str_repeat('x', 396) . "\nProtocolo\n"));
		self::assertSame('protocolo', DocumentType::of('doc001', str_repeat('x', 389) . "\nProtocolo\n"));
	}

	public function testTheNameGoesBeforeTheFirstLines(): void {
		self::assertSame('informe', DocumentType::of('Resumen marzo', "ACTA DE REUNIÓN N° 5\nFecha: 12-11-2026"));
		self::assertSame('otro', DocumentType::of('Carta de una vecina', 'ACTA DE REUNIÓN'));
	}

	/**
	 * @param array<string, list<string>> $byType
	 * @return array<string, array{string, string}>
	 */
	private static function named(array $byType): array {
		$cases = [];
		foreach ($byType as $type => $said) {
			foreach ($said as $one) {
				$cases["$type: " . mb_substr(str_replace("\n", ' / ', $one), 0, 50)] = [$type, $one];
			}
		}
		return $cases;
	}
}
