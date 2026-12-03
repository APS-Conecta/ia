<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Listen, «Rehacer acta» and «Finalizar» (APS-Conecta/ia#63): on a ready Acta its Secretario de
 * actas hears any Piece, has the Model write the Acta again from the kept Transcript into a new
 * file beside the old one, which stays as corrected, and finalizes it: the Meeting's folder in
 * the Recordings account's home goes, audio and text, and the Meeting is Finalizada. An Acta
 * redone that fails leaves the Meeting ready with its last Acta, to be finalized. The
 * retention job finalizes every Meeting whose Acta has been ready for a day. Only what doesn't
 * depend on the Model's wording is asserted.
 */
final class ReadyActaTest extends SeamTestCase {
	/** Seconds the Acta of a short Transcript may take: one ask on a CPU runner. */
	private const WAIT = 900;
	/** How long a Recording and its Transcript are kept once the Acta is ready (Meetings::KEEP): a day. */
	private const KEEP = 24 * 60 * 60;
	private const FOLDER = 'Consejo técnico';

	private static string $secretary;
	private static string $someone;
	private static string $audio;
	/** A run-unique mark in the Transcript of this class's Meeting. */
	private static string $tag;
	private static int $meeting;
	/** @var array<string, mixed> the Meeting once its first Acta is ready */
	private static array $ready;
	/** The team folder whose Secretario can only read it while their Acta is written again. */
	private static ?int $teamFolder = null;

	public static function setUpBeforeClass(): void {
		self::$secretary = self::person();
		self::$someone = self::person();
		self::$audio = (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav');
	}

	public static function tearDownAfterClass(): void {
		if (self::$teamFolder !== null) {
			self::occ('groupfolders:delete', '--force', (string)self::$teamFolder);
		}
		parent::tearDownAfterClass();
	}

	public function testAReadyActaSaysWhereItsFileIsAndUntilWhenItsRecordingIsKept(): void {
		$folder = self::folder(self::$secretary, self::FOLDER);
		self::$meeting = self::startMeeting(self::$secretary, ['title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::putPiece(self::$secretary, self::$meeting, 0, 0, 7_080, self::$audio);
		self::assertSame('done', self::transcribed(self::$secretary, self::$meeting, 0)['state']);
		// The Piece 0 says a short Meeting, with a mark only its Transcript holds.
		self::$tag = bin2hex(random_bytes(4));
		self::transcriptOnDisk(self::$meeting, 'Se acuerda revisar la lista de espera cardiovascular, código ' . self::$tag . ". Responsable: la enfermera coordinadora, para el viernes.\n");
		self::endMeeting(self::$secretary, self::$meeting);

		[self::$ready] = self::written(self::$secretary, self::$meeting, self::WAIT);

		self::assertSame('ready', self::$ready['state'], 'the Acta was not saved after ' . self::WAIT . ' s');
		self::assertSame(self::FOLDER . '/Actas', self::$ready['acta']['folder']);
		self::assertSame(self::$ready['readyAt'] + self::KEEP, self::$ready['keptUntil']);
		self::assertSame([null, null], [self::$ready['finalizedAt'], self::$ready['finalizedBy']]);
		self::assertSame(self::$ready['keptUntil'], array_column(self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings'], 'keptUntil', 'id')[self::$meeting]);
	}

	/** @depends testAReadyActaSaysWhereItsFileIsAndUntilWhenItsRecordingIsKept */
	public function testEachPieceOfTheMeetingPlaysForItsSecretarioAlone(): void {
		[$status, $body, $type] = self::pieceAudio(self::$secretary, self::$meeting, 0);
		self::assertSame([200, 'audio/wav'], [$status, $type]);
		self::assertSame(md5(self::$audio), md5($body), 'the Piece plays as it was uploaded');

		self::assertSame(404, self::pieceAudio(self::$someone, self::$meeting, 0)[0], 'another person hears the Piece');
		self::assertSame(404, self::pieceAudio(self::$secretary, self::$meeting, 1)[0], 'a Piece never uploaded plays');
	}

	/** @depends testEachPieceOfTheMeetingPlaysForItsSecretarioAlone */
	public function testRehacerActaWritesANewFileFromTheKeptTranscriptAndTheOldOneStaysAsCorrected(): void {
		$old = self::$ready['acta'];
		$corrected = 'Corregida en Euro-Office ' . bin2hex(random_bytes(4));
		self::upload(self::$secretary, "{$old['folder']}/{$old['name']}", $corrected);
		self::assertSame(404, self::redo(self::$someone, self::$meeting)['status'], 'another person redoes the Acta');
		$asked = time();

		$redone = self::redo(self::$secretary, self::$meeting);

		self::assertSame(200, $redone['status'], json_encode($redone['data']));
		self::assertSame('writing', $redone['data']['meeting']['state']);
		self::assertSame(422, self::redo(self::$secretary, self::$meeting)['status'], 'an Acta being written is redone');
		[$ready, $inputs] = self::written(self::$secretary, self::$meeting, self::WAIT);
		self::assertSame('ready', $ready['state'], 'the Acta was not saved again after ' . self::WAIT . ' s');
		self::assertNotSame([], array_filter($inputs, static fn (string $input): bool => str_contains($input, self::$tag)), 'the Model was not asked the kept Transcript');
		self::assertSame(preg_replace('/\.odt$/', ' (2).odt', $old['name']), $ready['acta']['name']);
		self::assertSame($old['folder'], $ready['acta']['folder']);
		self::assertNotSame($old['fileId'], $ready['acta']['fileId']);
		self::assertGreaterThanOrEqual($asked, $ready['readyAt']);
		self::assertSame($ready['readyAt'] + self::KEEP, $ready['keptUntil']);
		self::assertSame($old['fileId'], self::file(self::$secretary, "{$old['folder']}/{$old['name']}")['fileId']);
		self::assertSame($corrected, file_get_contents(self::home(self::$secretary) . "/{$old['folder']}/{$old['name']}"), 'the old Acta was touched');
		self::assertSame(['done'], array_column(self::meeting(self::$secretary, self::$meeting)['pieces'], 'state'), 'the Transcript was not kept');
		self::$ready = $ready;
	}

	public function testARedoneActaThatFailsLeavesTheMeetingReadyWithItsLastActaToFinalize(): void {
		// Another Secretario, so that this class's own records one Meeting at a time.
		$secretary = self::person();
		$admin = self::admin();
		// A team folder the Secretario can create files in until they ask «Rehacer acta», and only read after.
		$team = self::group($secretary);
		$name = 'Sector ' . bin2hex(random_bytes(3));
		self::$teamFolder = (int)self::occ('groupfolders:create', $name);
		self::occ('groupfolders:group', (string)self::$teamFolder, $team, 'read', 'write', 'delete');
		$id = self::startMeeting($secretary, ['title' => 'Reunión de sector', 'folder' => self::file($secretary, $name)['fileId'], 'consent' => true])['data']['meeting']['id'];
		self::putPiece($secretary, $id, 0, 0, 7_080, self::$audio);
		self::assertSame('done', self::transcribed($secretary, $id, 0)['state']);
		// A Transcript with no text: the first Acta is saved without the Model.
		self::transcriptOnDisk($id, '');
		$ready = self::endMeeting($secretary, $id)['data']['meeting'];
		self::assertSame('ready', $ready['state']);
		self::transcriptOnDisk($id, "Se acuerda revisar la lista de espera cardiovascular. Responsable: la enfermera coordinadora, para el viernes.\n");
		$before = self::failedActas($admin);

		self::assertSame(200, self::redo($secretary, $id)['status']);
		self::occ('groupfolders:group', (string)self::$teamFolder, $team, 'read');
		$until = time() + self::WAIT;
		while (($failed = array_diff_key(self::failedActas($admin), $before)) === [] && time() < $until) {
			self::tick();
			sleep(2);
		}

		self::assertCount(1, $failed, 'the redone Acta did not fail after ' . self::WAIT . ' s');
		$meeting = self::meeting($secretary, $id);
		self::assertSame(['ready', $ready['acta'], $ready['keptUntil']], [$meeting['state'], $meeting['acta'], $meeting['keptUntil']]);
		$finalized = self::finalize($secretary, $id);
		self::assertSame(200, $finalized['status'], json_encode($finalized['data']));
		self::assertRecordingGone($id);
	}

	public function testRehacerActaAndFinalizarWaitForAReadyActa(): void {
		// Another Secretario, so that this class's own records one Meeting at a time.
		$secretary = self::person();
		$recording = self::startMeeting($secretary, ['title' => 'Reunión de sector', 'folder' => self::folder($secretary, 'Sector'), 'consent' => true])['data']['meeting']['id'];
		foreach (['redo' => self::redo($secretary, $recording), 'finalize' => self::finalize($secretary, $recording)] as $route => $answer) {
			self::assertSame(422, $answer['status'], "$route: " . json_encode($answer['data']));
			self::assertNotSame('', trim($answer['data']['message']), $route);
		}
		self::assertSame('recording', self::meeting($secretary, $recording)['state']);
	}

	/** @depends testRehacerActaWritesANewFileFromTheKeptTranscriptAndTheOldOneStaysAsCorrected */
	public function testFinalizarDeletesTheRecordingAndTranscriptAndLeavesTheActas(): void {
		self::assertDirectoryExists(self::recordings() . '/' . self::$meeting);
		self::assertSame(404, self::finalize(self::$someone, self::$meeting)['status'], 'another person finalizes the Acta');
		$asked = time();

		$finalized = self::finalize(self::$secretary, self::$meeting);

		self::assertSame(200, $finalized['status'], json_encode($finalized['data']));
		$meeting = self::meeting(self::$secretary, self::$meeting);
		self::assertSame(['finalizada', 'secretary', null, []], [$meeting['state'], $meeting['finalizedBy'], $meeting['keptUntil'], $meeting['pieces']]);
		self::assertGreaterThanOrEqual($asked, $meeting['finalizedAt']);
		self::assertLessThanOrEqual(time(), $meeting['finalizedAt']);
		self::assertRecordingGone(self::$meeting);
		self::assertSame(404, self::pieceAudio(self::$secretary, self::$meeting, 0)[0], 'a Piece of a Finalizada Meeting plays');
		self::assertSame(422, self::redo(self::$secretary, self::$meeting)['status'], 'a Finalizada Acta is redone');
		self::assertSame(422, self::finalize(self::$secretary, self::$meeting)['status'], 'a Finalizada Acta is finalized again');
		// Both Actas stay in their folder, the Meeting showing the last one.
		self::assertSame(self::$ready['acta'], $meeting['acta']);
		self::assertSame(self::$ready['acta']['fileId'], self::file(self::$secretary, self::$ready['acta']['folder'] . '/' . self::$ready['acta']['name'])['fileId']);
		self::assertSame(['finalizada'], array_values(array_column(array_filter(self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings'], static fn (array $item): bool => $item['id'] === self::$meeting), 'state')));
	}

	/** @depends testFinalizarDeletesTheRecordingAndTranscriptAndLeavesTheActas */
	public function testTheRetentionJobFinalizesEveryMeetingReadyForADayAndNoOtherOne(): void {
		$folder = self::folder(self::$secretary, 'Retención');
		$ready = [];
		foreach (['Reunión de sector', 'Comité de calidad'] as $title) {
			$id = self::startMeeting(self::$secretary, ['title' => $title, 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
			// A Piece that is no audio fails, so the Meeting has a Recording and its Acta needs no Model.
			self::putPiece(self::$secretary, $id, 0, 0, 1_000, 'RIFF' . pack('V', 4 + 110) . 'WAVE' . str_repeat('no es audio', 10));
			self::assertSame('failed', self::transcribed(self::$secretary, $id, 0)['state']);
			self::assertSame('ready', self::endMeeting(self::$secretary, $id)['data']['meeting']['state']);
			$ready[$id] = self::meeting(self::$secretary, $id)['readyAt'];
			// Longer than the job's own start, so that the second Meeting is still short of a day when the first one is past it.
			sleep(10);
		}
		[$first, $second] = array_keys($ready);
		$recording = self::startMeeting(self::$someone, ['title' => 'Reunión de equipo', 'folder' => self::folder(self::$someone, 'Equipo'), 'consent' => true])['data']['meeting']['id'];

		// A minute short of a day for the first Meeting: the job's own start takes about a second.
		self::retentionAt($ready[$first] + self::KEEP - 60);
		self::assertSame('ready', self::meeting(self::$secretary, $first)['state'], 'a Meeting ready for less than a day was finalized');
		self::assertDirectoryExists(self::recordings() . "/$first");

		self::retentionAt($ready[$first] + self::KEEP);
		$finalized = self::meeting(self::$secretary, $first);
		self::assertSame(['finalizada', 'retention'], [$finalized['state'], $finalized['finalizedBy']]);
		self::assertGreaterThanOrEqual($ready[$first] + self::KEEP, $finalized['finalizedAt']);
		self::assertRecordingGone($first);
		self::assertSame('ready', self::meeting(self::$secretary, $second)['state'], 'a Meeting ready later was finalized with the first');
		self::assertDirectoryExists(self::recordings() . "/$second");

		self::retentionAt($ready[$second] + 2 * self::KEEP);
		self::assertSame(['finalizada', 'retention'], [self::meeting(self::$secretary, $second)['state'], self::meeting(self::$secretary, $second)['finalizedBy']]);
		self::assertSame('recording', self::meeting(self::$someone, $recording)['state'], 'the job finalized a Meeting that has no Acta');
		self::assertSame('secretary', self::meeting(self::$secretary, self::$meeting)['finalizedBy'], 'the job finalized a Finalizada Meeting again');
	}

	public function testAFileThePersonDeletesStillGoesToTheirTrashBin(): void {
		self::upload(self::$someone, 'Borrador.txt', "Un borrador\n");
		self::remove(self::$someone, 'Borrador.txt');
		self::assertCount(1, self::trashed(dirname(self::home(self::$someone)), 'Borrador.txt'));
	}

	/** The Meeting's folder is gone from the Recordings account's home, and its trash bin holds nothing of it. */
	private static function assertRecordingGone(int $meeting): void {
		self::assertDirectoryDoesNotExist(self::recordings() . "/$meeting");
		self::assertSame([], self::trashed(dirname(self::recordings()), (string)$meeting), 'the Recording went to the trash bin');
	}

	/** @return list<string> what the trash bin of the account whose data folder is $account holds of $name */
	private static function trashed(string $account, string $name): array {
		return glob("$account/files_trashbin/files/$name.d*") ?: [];
	}
}
