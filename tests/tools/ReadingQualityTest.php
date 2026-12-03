<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Reading quality test's scripts (APS-Conecta/ia#17), through their command line: the
 * generator writes the protocols and the answer key, and the comparison scores «Documentos»'
 * Readings against that key and decides the gate.
 */
final class ReadingQualityTest extends TestCase {
	private const TOOL = __DIR__ . '/../../tools/reading-quality';
	private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/reading-quality-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->dir));
	}

	public function testARightReadingCountsWhateverTheOrderOfItsCargos(): void {
		[$code, $out] = $this->compare(
			['a.md' => ['expires' => '2028-01-31', 'cargos' => ['Enfermera/o', 'Nutricionista']]],
			[self::read('a.md', '2028-01-31', ['Nutricionista', 'Enfermera/o'])],
		);
		self::assertSame(0, $code, $out);
		self::assertStringContainsString("Both right: 1\n", $out);
		self::assertStringContainsString("Rate: 100.0 %\n", $out);
	}

	public function testAWrongDateAMissingCargoOrAnExtraCargoIsWrong(): void {
		$cargos = ['Enfermera/o', 'Nutricionista'];
		[$code, $out] = $this->compare(
			[
				'date.md' => ['expires' => '2028-01-31', 'cargos' => $cargos],
				'missing.md' => ['expires' => '2028-01-31', 'cargos' => $cargos],
				'extra.md' => ['expires' => '2028-01-31', 'cargos' => $cargos],
			],
			[
				self::read('date.md', '2028-01-30', $cargos),
				self::read('missing.md', '2028-01-31', ['Enfermera/o']),
				self::read('extra.md', '2028-01-31', [...$cargos, 'Kinesiólogo/a']),
			],
		);
		self::assertSame(1, $code, $out);
		self::assertStringContainsString("Expiry date right: 2\n", $out);
		self::assertStringContainsString("Cargos right: 1\n", $out);
		self::assertStringContainsString("Both right: 0\n", $out);
	}

	public function testAProtocolNotListedOrNotReadIsWrong(): void {
		$key = ['expires' => null, 'cargos' => []];
		[$code, $out] = $this->compare(
			['unread.md' => $key, 'failed.md' => $key, 'scan.pdf' => $key, 'gone.md' => $key, 'read.md' => $key],
			[
				['name' => 'unread.md', 'status' => 'unread', 'expires' => null, 'cargos' => []],
				['name' => 'failed.md', 'status' => 'failed', 'expires' => null, 'cargos' => []],
				['name' => 'scan.pdf', 'status' => 'scan', 'expires' => null, 'cargos' => []],
				self::read('read.md', null, []),
				self::read('not-in-the-key.md', null, []),
			],
		);
		self::assertSame(1, $code, $out);
		self::assertStringContainsString("Protocols: 5\n", $out);
		self::assertStringContainsString("Read: 1\n", $out);
		self::assertStringContainsString("Expiry date right: 1\n", $out);
		self::assertStringContainsString("Cargos right: 1\n", $out);
		self::assertStringContainsString("Rate: 20.0 %\n", $out);
	}

	public function testNoExpiryDateInTheKeyIsRightOnlyWhenTheReadingHasNone(): void {
		$key = ['expires' => null, 'cargos' => ['Enfermera/o']];
		[, $out] = $this->compare(
			['none.md' => $key, 'dated.md' => $key],
			[self::read('none.md', null, ['Enfermera/o']), self::read('dated.md', '2027-06-30', ['Enfermera/o'])],
		);
		self::assertStringContainsString("Expiry date right: 1\n", $out);
	}

	/** @return array<string, array{int, int}> right Readings of how many, and the exit code */
	public static function gateProvider(): array {
		return [
			'9 of 10 is 90 %: it passes' => [9, 10, 0],
			'18 of 20 passes' => [18, 20, 0],
			'17 of 19 is 89.5 %: it fails' => [17, 19, 1],
			'none right fails' => [0, 3, 1],
		];
	}

	#[DataProvider('gateProvider')]
	public function testTheGatePassesFromNinetyPercent(int $right, int $total, int $exit): void {
		$key = [];
		$documents = [];
		for ($i = 0; $i < $total; $i++) {
			$key["p$i.md"] = ['expires' => '2028-03-31', 'cargos' => ['Enfermera/o']];
			$documents[] = self::read("p$i.md", $i < $right ? '2028-03-31' : null, ['Enfermera/o']);
		}
		[$code, $out] = $this->compare($key, $documents);
		self::assertSame($exit, $code, $out);
		self::assertStringContainsString($exit === 0 ? "Gate: passes\n" : "Gate: fails\n", $out);
	}

	public function testItPrintsCountsOnlyNoDocumentNameNorReading(): void {
		[, $out] = $this->compare(
			['Protocolo de curaciones.md' => ['expires' => '2028-01-31', 'cargos' => ['Enfermera/o']]],
			[self::read('Protocolo de curaciones.md', '2029-12-24', ['Matrona/Matrón'])],
		);
		foreach (['curaciones', '2029-12-24', '2028-01-31', 'Matrona', 'Enfermera'] as $content) {
			self::assertStringNotContainsString($content, $out);
		}
	}

	/** @return array<string, array{string, string}> the answer key's and the listing's text, refused */
	public static function unusableProvider(): array {
		$key = json_encode(['sentinel' => 's', 'protocols' => ['a.md' => ['expires' => null, 'cargos' => []]]]);
		$listing = json_encode(['ocs' => ['data' => ['documents' => []]]]);
		return [
			'an empty listing' => [$key, ''],
			'a listing that is no OCS body' => [$key, '{"documents": []}'],
			'a listing that names a document twice' => [$key, json_encode(['ocs' => ['data' => ['documents' => [self::read('a.md', null, []), self::read('a.md', null, [])]]]])],
			'a listing whose documents show no Cargos (#51)' => [$key, json_encode(['ocs' => ['data' => ['documents' => [array_diff_key(self::read('a.md', null, []), ['cargos' => true])]]]])],
			'an empty answer key' => ['', $listing],
			'an answer key with no protocols' => [json_encode(['sentinel' => 's', 'protocols' => []]), $listing],
			'an answer key whose date is no date' => [json_encode(['sentinel' => 's', 'protocols' => ['a.md' => ['expires' => '31/01/2028', 'cargos' => []]]]), $listing],
		];
	}

	#[DataProvider('unusableProvider')]
	public function testUnusableInputIsRefused(string $key, string $listing): void {
		file_put_contents($this->dir . '/key.json', $key);
		file_put_contents($this->dir . '/documents.json', $listing);
		[$code, $out, $err] = self::script('compare.php', $this->dir . '/key.json', $this->dir . '/documents.json');
		self::assertSame(2, $code, $out . $err);
		self::assertSame('', $out);
		self::assertNotSame('', $err);
	}

	public function testTheKeyHoldsEveryGeneratedProtocolAndEverySuiteProtocol(): void {
		$cargos = self::cargoGroups();
		$key = $this->generate($cargos);
		$generated = array_map('basename', glob($this->dir . '/out/protocols/*') ?: []);
		self::assertGreaterThanOrEqual(5, count($generated));
		$suite = json_decode((string)file_get_contents(self::TOOL . '/suite-protocols.json'), true);
		self::assertEqualsCanonicalizing([...$generated, ...array_keys($suite)], array_keys($key['protocols']));
		foreach ($key['protocols'] as $protocol) {
			self::assertSame([], array_diff($protocol['cargos'], $cargos), 'the key names the suite Cargos by their names');
		}
		foreach ($suite as $name => $protocol) {
			self::assertSame($protocol['expires'], $key['protocols'][$name]['expires']);
			self::assertEqualsCanonicalizing(array_map(static fn (string $id): string => $cargos[$id], $protocol['cargos']), $key['protocols'][$name]['cargos']);
		}
	}

	public function testOneGeneratedProtocolHoldsTheSentinel(): void {
		$key = $this->generate(self::cargoGroups());
		self::assertMatchesRegularExpression('/^centinela-[0-9a-f]{12}$/', $key['sentinel']);
		$holding = array_filter(glob($this->dir . '/out/protocols/*') ?: [], static fn (string $file): bool => str_contains((string)file_get_contents($file), $key['sentinel']));
		self::assertCount(1, $holding);
	}

	public function testEachGeneratedProtocolWritesItsExpiryDateOrNone(): void {
		$key = $this->generate(self::cargoGroups());
		$undated = 0;
		foreach (glob($this->dir . '/out/protocols/*') ?: [] as $file) {
			$text = (string)file_get_contents($file);
			$expires = $key['protocols'][basename($file)]['expires'];
			if ($expires === null) {
				$undated++;
				self::assertStringNotContainsStringIgnoringCase('vence', $text);
				continue;
			}
			[$year, $month, $day] = array_map('intval', explode('-', $expires));
			$forms = [$expires, sprintf('%02d/%02d/%d', $day, $month, $year), "$day de " . self::MONTHS[$month - 1] . " de $year", "$day de " . self::MONTHS[$month - 1] . " del $year"];
			self::assertNotSame([], array_filter($forms, static fn (string $form): bool => str_contains($text, $form)), basename($file) . " writes $expires");
		}
		self::assertSame(1, $undated, 'one generated protocol has no expiry date');
	}

	public function testTheGeneratorRefusesACargoListThatLacksACargoOfTheKey(): void {
		$cargos = self::cargoGroups();
		unset($cargos['role-enfermeria']);
		file_put_contents($this->dir . '/cargos.json', json_encode($cargos));
		[$code, $out, $err] = self::script('generate.php', $this->dir . '/cargos.json', $this->dir . '/out');
		self::assertSame(2, $code, $out . $err);
		self::assertDirectoryDoesNotExist($this->dir . '/out');
		self::assertStringContainsString('role-enfermeria', $err);
		self::assertFileDoesNotExist($this->dir . '/out/answer-key.json');
	}

	public function testTheGeneratorRefusesAnEmptyCargoList(): void {
		file_put_contents($this->dir . '/cargos.json', '');
		[$code] = self::script('generate.php', $this->dir . '/cargos.json', $this->dir . '/out');
		self::assertSame(2, $code);
		self::assertDirectoryDoesNotExist($this->dir . '/out');
	}

	/**
	 * @param array<string, array{expires: ?string, cargos: list<string>}> $protocols
	 * @param list<array<string, mixed>> $documents
	 * @return array{int, string, string}
	 */
	private function compare(array $protocols, array $documents): array {
		file_put_contents($this->dir . '/key.json', json_encode(['sentinel' => 'centinela-000000000000', 'protocols' => $protocols]));
		file_put_contents($this->dir . '/documents.json', json_encode(['ocs' => ['meta' => ['status' => 'ok'], 'data' => ['documents' => $documents, 'counts' => []]]]));
		return self::script('compare.php', $this->dir . '/key.json', $this->dir . '/documents.json');
	}

	/**
	 * @param array<string, string> $cargos
	 * @return array{sentinel: string, protocols: array<string, array{expires: ?string, cargos: list<string>}>}
	 */
	private function generate(array $cargos): array {
		file_put_contents($this->dir . '/cargos.json', json_encode($cargos));
		[$code, $out, $err] = self::script('generate.php', $this->dir . '/cargos.json', $this->dir . '/out');
		self::assertSame(0, $code, $out . $err);
		return json_decode((string)file_get_contents($this->dir . '/out/answer-key.json'), true, flags: JSON_THROW_ON_ERROR);
	}

	/** @param list<string> $cargos @return array<string, mixed> a document «Documentos» lists as read */
	private static function read(string $name, ?string $expires, array $cargos): array {
		return ['fileId' => crc32($name), 'name' => $name, 'folder' => 'Protocolos', 'status' => 'read', 'expires' => $expires, 'cargos' => $cargos, 'review' => null, 'modifiedAt' => 0];
	}

	/** @return array<string, string> the Cargo groups of the suite, as gestion-aio names them: id to display name */
	private static function cargoGroups(): array {
		return [
			'role-abastecimiento-finanzas' => 'Abastecimiento y Finanzas',
			'role-administrativo-some' => 'Administrativo SOME',
			'role-auxiliar-servicio' => 'Auxiliar de Servicio',
			'role-dentista' => 'Cirujano Dentista',
			'role-educador-parvulos' => 'Educador/a de Párvulos',
			'role-enfermeria' => 'Enfermera/o',
			'role-kinesiologo' => 'Kinesiólogo/a',
			'role-matroneria' => 'Matrona/Matrón',
			'role-medico' => 'Médico General / de Familia',
			'role-nutricionista' => 'Nutricionista',
			'role-podologo' => 'Podólogo/a',
			'role-psicologo' => 'Psicólogo/a',
			'role-quimico-farmaceutico' => 'Químico Farmacéutico (Dir. Técnico Farmacia)',
			'role-tens-farmacia' => 'TENS – Farmacia / PNAC',
			'role-tens-procedimientos' => 'TENS – Procedimientos / Vacunatorio',
			'role-terapeuta-ocupacional' => 'Terapeuta Ocupacional',
			'role-trabajador-social' => 'Trabajador/a Social',
		];
	}

	/** @return array{int, string, string} the exit code, stdout and stderr of a script of the tool */
	private static function script(string $script, string ...$args): array {
		$process = proc_open([PHP_BINARY, self::TOOL . '/' . $script, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$out = (string)stream_get_contents($pipes[1]);
		$err = (string)stream_get_contents($pipes[2]);
		return [proc_close($process), $out, $err];
	}
}
