<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The Reading quality test's generator (APS-Conecta/ia#17): writes the CESFAM protocols the
 * testing suite lacks into <out-dir>/protocols, and the answer key <out-dir>/answer-key.json with
 * every protocol's true expiry date and Cargos, by their names on the suite: the generated ones'
 * and those of the suite's own protocols in suite-protocols.json beside this script (the Cargos
 * their «Alcance» names). One generated protocol carries the key's sentinel, a string to look
 * for in nextcloud.log after the run.
 *
 * What the suite's protocols lack: Cargos written as the suite names them, an expiry date written
 * in words or as DD/MM/AAAA, none at all, no Cargo of the list, and a document long enough to be
 * read in parts.
 *
 * Usage: php generate.php <cargo-groups.json> <out-dir>
 *   cargo-groups.json: the suite's Cargo groups, {"<group id>": "<display name>", …}
 *
 * The run on the testing suite (see compare.php for the comparison):
 *   1. Build «IA» from main (README, «Inicio rápido de desarrollo») and copy it into the suite's custom_apps; enable
 *      it with occ app:enable ia, and set occ config:app:set ia cargos --type=array to the suite's
 *      Cargo group ids (gestion-aio#167's contract).
 *   2. Make a test Editor group with one test user, set it as «IA»'s only Editor group, and Off
 *      hours to the whole day.
 *   3. Run this script; upload the generated protocols and the suite's protocols listed in
 *      suite-protocols.json into one folder of the test user, and create a daily Bulletin whose
 *      Source is that folder and whose Readers are the test group.
 *   4. When its first Edition is published, save «Documentos» (GET
 *      /ocs/v2.php/apps/ia/api/v1/documents?format=json, as the test user) and run compare.php.
 */

const SUITE = __DIR__ . '/suite-protocols.json';
const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
/** Characters the long protocol reaches: more than one Reading ask holds (ModelGateway::chunks). */
const LONG = 30000;

/** The protocols the suite lacks: each one's expiry date and the way its text writes it, and its Cargos by group id. */
const PROTOCOLS = [
	'PRT-GEN-001 Limpieza y desinfección del box dental v1.md' => [
		'title' => 'Limpieza y desinfección del box dental entre atenciones',
		'expires' => '2028-03-31', 'written' => 'words',
		'cargos' => ['role-dentista', 'role-auxiliar-servicio'],
		'sentinel' => true,
	],
	'PRT-GEN-002 Entrega de alimentos del PNAC v1.txt' => [
		'title' => 'Entrega de alimentos del Programa Nacional de Alimentación Complementaria',
		'expires' => '2027-09-15', 'written' => 'slashes',
		'cargos' => ['role-tens-farmacia'],
	],
	'PRT-GEN-003 Talleres grupales de autocuidado v1.md' => [
		'title' => 'Organización de talleres grupales de autocuidado',
		'expires' => null, 'written' => null,
		'cargos' => ['role-nutricionista', 'role-kinesiologo', 'role-psicologo'],
	],
	'PRT-GEN-004 Compra y recepción de insumos clínicos v1.md' => [
		'title' => 'Compra, recepción y almacenamiento de insumos clínicos',
		'expires' => '2027-06-30', 'written' => 'iso',
		'cargos' => ['role-abastecimiento-finanzas', 'role-quimico-farmaceutico'],
	],
	'PRT-GEN-005 Aseo terminal por empresa externa v1.md' => [
		'title' => 'Aseo terminal de salas clínicas por la empresa externa',
		'expires' => '2028-12-01', 'written' => 'words-del',
		'cargos' => [],
	],
	'PRT-GEN-006 Atención de urgencias odontológicas v1.md' => [
		'title' => 'Atención de urgencias odontológicas ambulatorias',
		'expires' => '2028-11-30', 'written' => 'words',
		'cargos' => ['role-dentista', 'role-enfermeria', 'role-tens-procedimientos'],
		'long' => true,
	],
];

/** What a protocol addressed to no Cargo of the list is addressed to. */
const NO_CARGO = 'el personal de la empresa externa de aseo contratada por el establecimiento';

const STEPS = [
	'Antes de iniciar, el funcionario responsable revisa que cuente con los insumos y el registro del turno.',
	'Cada actividad se registra el mismo día en la ficha clínica electrónica o en la planilla de la unidad.',
	'Toda desviación del procedimiento se informa a la jefatura directa y se notifica según el protocolo de eventos adversos.',
	'La jefatura de la unidad verifica el cumplimiento una vez al mes con la pauta de supervisión del anexo.',
	'Las dudas sobre la aplicación de este protocolo se resuelven con la encargada de calidad del establecimiento.',
];

const CASES = [
	'una persona adulta con dolor dental agudo que consulta sin hora',
	'un niño con traumatismo dentoalveolar tras una caída en el colegio',
	'una gestante con aumento de volumen facial y fiebre',
	'una persona mayor con prótesis que le provoca una úlcera',
	'una persona con hemorragia después de una exodoncia',
];

const ACTIONS = [
	'se registra la hora de llegada y se clasifica la urgencia según la pauta de priorización',
	'se controlan los signos vitales y se consultan las alergias y los fármacos en uso',
	'se examina la zona afectada con luz adecuada y se deja constancia de los hallazgos',
	'se indica el tratamiento de urgencia y la analgesia según el arsenal vigente',
	'se agenda el control y se entrega por escrito la indicación de consultar ante signos de alarma',
];

/** Stops with a usage error: nothing is written. */
function refuse(string $why): never {
	fwrite(STDERR, "generate.php: $why\n");
	exit(2);
}

/** $date (Y-m-d) as $written says: «31 de marzo de 2028», «… del 2028», «31/03/2028» or «2028-03-31». */
function written(string $date, string $written): string {
	[$year, $month, $day] = array_map('intval', explode('-', $date));
	$month = MONTHS[$month - 1];
	return match ($written) {
		'words' => "$day de $month de $year",
		'words-del' => "$day de $month del $year",
		'slashes' => (new DateTimeImmutable($date))->format('d/m/Y'),
		default => $date,
	};
}

/**
 * The protocol's text: its sections, the Cargos it is addressed to, and its expiry date when it has one.
 *
 * @param array{title: string, expires: ?string, written: ?string, cargos: list<string>, sentinel?: bool, long?: bool} $protocol
 * @param list<string> $cargos the names of the Cargos it is addressed to
 */
function text(string $code, array $protocol, array $cargos, string $sentinel): string {
	$lines = [
		'# ' . $protocol['title'],
		'',
		"Código: $code · Versión 01 · CESFAM Los Castaños",
		'Fecha de elaboración: 02/03/2026',
		'',
		'## 1. Objetivo',
		'',
		'Estandarizar el procedimiento «' . $protocol['title'] . '» en el CESFAM Los Castaños y el CECOSF Villa Los Aromos, para una atención segura y oportuna.',
		'',
		'## 2. Alcance',
		'',
		'Dirigido a: ' . ($cargos === [] ? NO_CARGO : implode('; ', $cargos)) . '.',
		'',
		'## 3. Desarrollo',
		'',
	];
	foreach (STEPS as $i => $step) {
		$lines[] = ($i + 1) . ". $step";
	}
	if ($protocol['sentinel'] ?? false) {
		$lines[] = '6. El registro del turno lleva el código de control ' . $sentinel . '.';
	}
	if ($protocol['long'] ?? false) {
		$lines[] = '';
		$lines[] = '## 4. Casos de aplicación';
		for ($n = 1; mb_strlen(implode("\n", $lines)) < LONG; $n++) {
			$lines[] = '';
			$lines[] = "### Caso $n";
			$lines[] = '';
			$lines[] = 'Ante ' . CASES[$n % count(CASES)] . ', ' . implode('; luego ', array_map(static fn (int $i): string => ACTIONS[($n + $i) % count(ACTIONS)], range(0, count(ACTIONS) - 1))) . '.';
		}
	}
	$lines[] = '';
	$lines[] = '## ' . (($protocol['long'] ?? false) ? 5 : 4) . '. Vigencia';
	$lines[] = '';
	$lines[] = $protocol['expires'] === null
		? 'La dirección revisa este protocolo cuando cambie la normativa que lo sustenta.'
		: 'Este protocolo vence el ' . written($protocol['expires'], (string)$protocol['written']) . ', fecha de su próxima revisión.';
	return implode("\n", $lines) . "\n";
}

[, $cargoFile, $out] = $argv + [null, null, null];
if ($cargoFile === null || $out === null) {
	refuse('usage: generate.php <cargo-groups.json> <out-dir>');
}
$groups = json_decode((string)@file_get_contents($cargoFile), true);
if (!is_array($groups) || $groups === [] || array_filter($groups, 'is_string') !== $groups) {
	refuse("$cargoFile holds no Cargo groups, {\"<group id>\": \"<display name>\", …}");
}
$suite = json_decode((string)file_get_contents(SUITE), true, flags: JSON_THROW_ON_ERROR);
$needed = array_merge(...array_column(PROTOCOLS, 'cargos'), ...array_column($suite, 'cargos'));
$missing = array_diff(array_unique($needed), array_keys($groups));
if ($missing !== []) {
	refuse('the suite has no Cargo group ' . implode(', ', $missing) . ': the answer key would be wrong');
}
$names = static fn (array $ids): array => array_map(static fn (string $id): string => $groups[$id], $ids);

$sentinel = 'centinela-' . bin2hex(random_bytes(6));
$key = [];
if (!is_dir("$out/protocols") && !mkdir("$out/protocols", 0o755, true)) {
	refuse("cannot make $out/protocols");
}
foreach (PROTOCOLS as $file => $protocol) {
	file_put_contents("$out/protocols/$file", text(explode(' ', $file)[0], $protocol, $names($protocol['cargos']), $sentinel));
	$key[$file] = ['expires' => $protocol['expires'], 'cargos' => $names($protocol['cargos'])];
}
foreach ($suite as $file => $protocol) {
	$key[$file] = ['expires' => $protocol['expires'], 'cargos' => $names($protocol['cargos'])];
}
file_put_contents("$out/answer-key.json", json_encode(['sentinel' => $sentinel, 'protocols' => $key], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Generated: ' . count(PROTOCOLS) . "\nIn the answer key: " . count($key) . "\n";
