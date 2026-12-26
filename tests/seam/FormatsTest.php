<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every v1 format (APS-Conecta/ia#4), read on the instance: a PDF with text, a DOCX and an ODT each
 * give a report that says where each finding is; a scan, a protected or a
 * damaged file is turned down plainly and asks the Model nothing; a PDF's own page count decides
 * whether it waits for Off hours.
 */
final class FormatsTest extends SeamTestCase {
	private const WAIT = 900;

	/** @return iterable<string, array{0: string, 1: string, 2?: string, 3?: string}> each format's fixture, how its findings say where they are, the Review's instructions, and a kind the report must hold */
	public static function formats(): iterable {
		yield 'PDF' => ['protocolo.pdf', '/^Página [12]$/'];
		yield 'DOCX' => ['protocolo.docx', '/^Sección «.+»$/'];
		yield 'ODT' => ['protocolo.odt', '/^Sección «.+»$/'];
		// The Model splits a finding over two lines now and then, and often when asked to (APS-Conecta/ia#190).
		yield 'findings on two lines' => ['protocolo.pdf', '/^Página [12]$/', 'Separa el PROBLEMA y el ARREGLO de cada hallazgo con un salto de línea.'];
		// The Model writes a Falta short of its essential fields unless the prompt gives its whole line (APS-Conecta/ia#243).
		yield 'a Falta' => ['protocolo.pdf', '/^Página [12]$/', 'Di al menos una Falta: algo que el documento debería tener y no tiene.', 'missing'];
	}

	#[DataProvider('formats')]
	public function testAFormatGivesAReportThatSaysWhereEachFindingIs(string $name, string $where, string $instructions = '', string $kind = ''): void {
		$owner = self::person();
		$created = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, $name, self::fixture($name)), 'instructions' => $instructions]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::assertSame('now', $created['data']['start']);
		$review = self::waitFor($owner, $created['data']['review']['id'], ['done', 'failed'], self::WAIT);
		self::assertSame('done', $review['state'], 'the Review failed: ' . ($review['error'] ?? ''));
		$kinds = array_count_values(array_column($review['findings'], 'kind'));
		$counts = 'the report holds of each kind: ' . json_encode($kinds);
		$quoted = array_filter($review['findings'], static fn (array $finding): bool => $finding['quote'] !== null);
		self::assertNotEmpty($quoted, "a protocol with a contradiction got no quoted finding; $counts");
		foreach ($quoted as $finding) {
			self::assertMatchesRegularExpression($where, $finding['where'], $counts);
		}
		if ($kind !== '') {
			self::assertArrayHasKey($kind, $kinds, $counts);
		}
	}

	/** @return iterable<string, array{0: string, 1: list<string>}> how an answer without the END line ends, and the findings its report keeps */
	public static function unended(): iterable {
		yield 'whole' => ['Agregar un responsable.', ['Primera falta.', 'Segunda falta.']];
		yield 'whole, in brackets' => ['Agregar un responsable (jefatura, etc.)', ['Primera falta.', 'Segunda falta.']];
		yield 'cut' => ['Agregar un respon', ['Primera falta.']];
	}

	/** The Model leaves out the END line now and then (APS-Conecta/ia#284): the answer is given here, not by it. */
	#[DataProvider('unended')]
	public function testAnAnswerWithoutItsEndLineLosesItsLastFindingOnlyWhenItWasCut(string $end, array $kept): void {
		self::settle();
		self::offHoursLater();
		$owner = self::person();
		$name = 'protocolo-12-paginas.pdf';
		$created = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, $name, self::fixture($name))]);
		self::assertSame('offHours', $created['data']['start']);
		self::offHoursNow();
		// The worker, on the real clock, leaves the task of a tick 5 minutes ahead waiting.
		self::tickIn(5);
		$held = self::tasks();
		self::assertSame(['STATUS_SCHEDULED'], array_column($held, 'status'), 'the tick asks the Review\'s one step');
		$answer = json_encode(['output' => "TIPO: Falta | DONDE: Inicio | PROBLEMA: Primera falta. | ARREGLO: Agregar un plazo.\nTIPO: Falta | DONDE: Final | PROBLEMA: Segunda falta. | ARREGLO: $end"]);
		self::sql("UPDATE *PREFIX*taskprocessing_tasks SET status = 3, output = '$answer' WHERE id = " . (int)$held[0]['id']);
		// The engine takes the answer; then a health probe a tick sent ends here, not 5 minutes on.
		self::work(self::tickIn(5));
		self::offHoursLater();
		$review = self::ocs($owner, 'GET', '/apps/ia/api/v1/reviews/' . $created['data']['review']['id'])['data']['review'];
		self::assertSame('done', $review['state'], (string)$review['error']);
		self::assertSame($kept, array_column($review['findings'], 'text'));
	}

	/** @return iterable<string, array{0: string, 1: string}> */
	public static function unreadable(): iterable {
		yield 'scan' => ['escaneado.pdf', 'escaneado'];
		yield 'password PDF' => ['protegido.pdf', 'protegido con contraseña'];
		yield 'password ODT' => ['protegido.odt', 'protegido con contraseña'];
		yield 'damaged' => ['danado.pdf', 'dañado'];
	}

	#[DataProvider('unreadable')]
	public function testAFileIaCannotReadIsTurnedDownPlainlyAndAsksTheModelNothing(string $name, string $says): void {
		$owner = self::person();
		$answer = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, $name, self::fixture($name))]);
		self::assertSame(422, $answer['status']);
		self::assertStringContainsString($says, $answer['data']['message']);
		self::assertSame([], self::ocs($owner, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews']);
		self::assertSame([], self::tasks());
	}

	/** @return iterable<string, array{0: string, 1: string}> twelve short pages, by each format's own count, and a DOCX's page header counted */
	public static function twelvePages(): iterable {
		yield 'PDF' => ['protocolo-12-paginas.pdf', self::fixture('protocolo-12-paginas.pdf')];
		yield 'DOCX' => ['protocolo-12-paginas.docx', self::fixture('protocolo-12-paginas.docx')];
		yield 'ODT' => ['protocolo-12-paginas.odt', self::fixture('protocolo-12-paginas.odt')];
		// A one-line body under a page header of twelve pages' characters, 3000 a page (APS-Conecta/ia#71).
		yield 'DOCX page header' => ['encabezado-largo.docx', self::docx(str_repeat('a', 12 * 3000), 'Protocolo de prueba.')];
	}

	#[DataProvider('twelvePages')]
	public function testAFileOverTenPagesWaitsForOffHoursAndFailsPlainlyIfItBreaksMeanwhile(string $name, string $content): void {
		self::offHoursLater();
		$owner = self::person();
		$created = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, $name, $content)]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::assertSame('offHours', $created['data']['start'], 'twelve short pages are still twelve pages');

		self::upload($owner, $name, self::fixture('danado.pdf'));
		self::offHoursNow();
		self::tick();
		self::offHoursLater();
		$review = self::ocs($owner, 'GET', '/apps/ia/api/v1/reviews/' . $created['data']['review']['id'])['data']['review'];
		self::assertSame('failed', $review['state'], 'a Run whose file broke while it waited fails at its turn');
		self::assertStringContainsString('dañado', (string)$review['error']);
		self::assertSame([], self::tasks());
	}

	private static function fixture(string $name): string {
		return (string)file_get_contents(__DIR__ . '/fixtures/' . $name);
	}
}
