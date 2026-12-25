<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Ia\Db\Meeting;
use OCA\Ia\Reading\Readings;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCP\Defaults;
use OCP\Files\IFilenameValidator;
use OCP\ITempManager;
use OCP\IUserManager;
use ZipArchive;

/**
 * An Acta (CONTEXT.md) as an ODT, in the classic acta format (spec ia#53, Writing the Acta), written
 * with PHP's zip and XML alone: the letterhead with the establishment's name and logo from
 * Nextcloud's theming, «ACTA DE REUNIÓN — <TÍTULO>», Fecha and Horario in the suite's time zone, the
 * Lugar, Preside and the Secretario de actas, the row naming the Meeting's Destination (Programa, Sector, Unidad, Equipo or Instancia), then the sections under the exact headings the
 * carry-over of an Acta anterior reads, the closing line and the line that says how it was
 * drafted. No number, no signatures. What the Secretario typed is copied word for word, and an
 * empty field leaves its line out.
 *
 * @psalm-type IaActaContent = array{tabla: list<array<string, string>>, acuerdos: list<array<string, string>>, pendientes: list<array<string, string>>, observaciones: list<array<string, string>>, proxima: list<array<string, string>>}
 * @psalm-import-type IaLetterhead from ResponseDefinitions
 */
class ActaFile {
	/** The heading the Acuerdos table sits under, which the Carry-over of an Acta anterior reads. */
	public const ACUERDOS = 'ACUERDOS Y COMPROMISOS';
	/** The heading the Pendientes sit under, which the Carry-over of an Acta anterior reads. */
	public const PENDIENTES = 'PENDIENTES';
	/** The logo's height on the letterhead, in centimetres. */
	private const LOGO_HEIGHT = 1.5;
	private const NS = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" '
		. 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" '
		. 'xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" '
		. 'xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0" office:version="1.3"';
	private const STYLES = '<office:automatic-styles>'
		. '<style:style style:name="Membrete" style:family="paragraph"><style:paragraph-properties fo:margin-bottom="0.4cm"/><style:text-properties fo:font-size="10pt"/></style:style>'
		. '<style:style style:name="Titulo" style:family="paragraph"><style:paragraph-properties fo:text-align="center" fo:margin-bottom="0.4cm"/><style:text-properties fo:font-size="14pt" fo:font-weight="bold"/></style:style>'
		. '<style:style style:name="Seccion" style:family="paragraph"><style:paragraph-properties fo:margin-top="0.4cm" fo:margin-bottom="0.2cm"/><style:text-properties fo:font-size="12pt" fo:font-weight="bold"/></style:style>'
		. '<style:style style:name="Tema" style:family="paragraph"><style:text-properties fo:font-weight="bold"/></style:style>'
		. '<style:style style:name="Celda" style:family="table-cell"><style:table-cell-properties fo:border="0.5pt solid #000000" fo:padding="0.1cm"/></style:style>'
		. '</office:automatic-styles>';

	public function __construct(
		private Defaults $defaults,
		private IFilenameValidator $filenames,
		private IUserManager $users,
		private Settings $settings,
		private ITempManager $temp,
	) {
	}

	/**
	 * The Letterhead as an Acta takes it from theming now, for «Configuración»'s preview: the
	 * establishment's name and the address of the raster logo content() embeds.
	 *
	 * @return IaLetterhead
	 */
	public function letterhead(): array {
		return ['name' => $this->defaults->getName(), 'logo' => $this->defaults->getLogo(false)];
	}

	/** «Acta <Título> <AAAA-MM-DD>», the Meeting's start date in the suite's time zone, as a file name allows it. */
	public function name(Meeting $meeting): string {
		return $this->filenames->sanitizeFilename('Acta ' . $meeting->getTitle() . ' ' . $this->local($meeting->getStartedAt())->format('Y-m-d'), '-');
	}

	/**
	 * The ODT of the Meeting's Acta, with $acta's sections as the Model gave them: each topic of the
	 * Tabla with its Desarrollo, each Acuerdo with its responsible person and deadline. A Tabla the
	 * Secretario typed is the Tabla instead, each of its items followed by the Desarrollo of the
	 * Model's topic in the same place. $team is the row that names the Meeting's Destination, left
	 * out when there is none (Destinations::team).
	 *
	 * @param IaActaContent $acta
	 */
	public function content(Meeting $meeting, array $acta, ?string $team): string {
		$start = $this->local($meeting->getStartedAt());
		$end = $this->local((int)$meeting->getEndedAt());
		$secretary = (string)$this->users->getDisplayName($meeting->getSecretary());
		$logo = $this->defaults->getLogoImage();
		$topics = self::lines($meeting->getTabla()) ?: array_map(static fn (array $topic): string => $topic['TEMA'], $acta['tabla']);
		$attendees = array_map(static fn (string $line): array => explode(' — ', $line, 2) + [1 => ''], self::lines($meeting->getAttendees()));
		$acuerdos = array_map(static fn (int $i, array $acuerdo): array => [(string)($i + 1), $acuerdo['ACUERDO'], self::said($acuerdo, 'RESPONSABLE'), self::said($acuerdo, 'PLAZO')], array_keys($acta['acuerdos']), $acta['acuerdos']);
		$body = '<text:p text:style-name="Membrete">' . ($logo === null ? '' : self::logo($logo['content'])) . self::xml($this->defaults->getName()) . '</text:p>'
			. self::paragraph('ACTA DE REUNIÓN — ' . mb_strtoupper($meeting->getTitle()), 'Titulo')
			. self::paragraph('Fecha: ' . $start->format('j') . ' de ' . Readings::MONTHS[(int)$start->format('n') - 1] . ' de ' . $start->format('Y'))
			. self::paragraph('Horario: ' . $start->format('H:i') . ' a ' . $end->format('H:i') . ' h.')
			. self::typed('Lugar', (string)$meeting->getPlace())
			. self::typed('Preside', (string)$meeting->getPresides())
			. self::paragraph("Secretario/a de actas: $secretary")
			. ($team === null ? '' : self::paragraph($team))
			. self::heading('ASISTENTES')
			. ($attendees === [] ? '' : self::table('Asistentes', [['Nombre', 'Cargo'], ...$attendees]))
			. self::typed('Se excusan', implode('; ', self::lines($meeting->getExcused())))
			. self::heading('TABLA')
			. implode('', array_map(static fn (int $i, string $topic): string => self::paragraph(($i + 1) . ". $topic"), array_keys($topics), $topics))
			. self::heading('DESARROLLO')
			. implode('', array_map(static fn (int $i, string $topic): string => self::paragraph(($i + 1) . ". $topic", 'Tema') . self::paragraph(self::said($acta['tabla'][$i] ?? [], 'DESARROLLO')), array_keys($topics), $topics))
			. self::heading(self::ACUERDOS)
			. self::table('Acuerdos', [['N°', 'Acuerdo', 'Responsable', 'Plazo'], ...$acuerdos])
			. self::heading(self::PENDIENTES)
			. implode('', array_map(static fn (array $item): string => self::paragraph($item['PENDIENTE']), $acta['pendientes']))
			. self::heading('OBSERVACIONES Y ALERTAS')
			. implode('', array_map(static fn (array $item): string => self::paragraph($item['OBSERVACION']), $acta['observaciones']))
			. self::heading('PRÓXIMA REUNIÓN')
			. implode('', array_map(static fn (array $item): string => self::paragraph($item['PROXIMA REUNION']), $acta['proxima']))
			. self::paragraph('Se levanta la sesión a las ' . $end->format('H:i') . ' h.')
			. self::paragraph("Borrador redactado con IA a partir de la grabación; revisado por $secretary.");
		return $this->zip('<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . self::NS . '>' . self::STYLES
			. "<office:body><office:text>$body</office:text></office:body></office:document-content>", $logo);
	}

	/**
	 * The lines of a field the Secretario de actas typed, trimmed, without the blank ones.
	 *
	 * @return list<string>
	 */
	public static function lines(?string $text): array {
		return array_values(array_filter(array_map('trim', explode("\n", (string)$text)), static fn (string $line): bool => $line !== ''));
	}

	/** $time in the suite's time zone. */
	private function local(int $time): DateTimeImmutable {
		return (new DateTimeImmutable("@$time"))->setTimezone(new DateTimeZone($this->settings->timezone()));
	}

	/**
	 * The ODT package: its mimetype first and stored, the manifest, content.xml and the logo.
	 *
	 * @param array{content: string, mimeType: string}|null $logo
	 */
	private function zip(string $content, ?array $logo): string {
		$path = $this->temp->getTemporaryFile('.odt');
		try {
			$zip = new ZipArchive();
			$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
			$zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
			$zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
			$zip->addFromString('META-INF/manifest.xml', '<?xml version="1.0" encoding="UTF-8"?>'
				. '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'
				. '<manifest:file-entry manifest:full-path="/" manifest:version="1.3" manifest:media-type="application/vnd.oasis.opendocument.text"/>'
				. '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
				. ($logo === null ? '' : '<manifest:file-entry manifest:full-path="Pictures/logo" manifest:media-type="' . self::xml($logo['mimeType']) . '"/>')
				. '</manifest:manifest>');
			$zip->addFromString('content.xml', $content);
			if ($logo !== null) {
				$zip->addFromString('Pictures/logo', $logo['content']);
			}
			$zip->close();
			return (string)file_get_contents($path);
		} finally {
			unlink($path);
		}
	}

	/** The logo, inline on the letterhead at LOGO_HEIGHT, as wide as its proportions make it. */
	private static function logo(string $image): string {
		[$width, $height] = @getimagesizefromstring($image) ?: [1, 1];
		$wide = round(self::LOGO_HEIGHT * $width / max(1, $height), 2);
		return '<draw:frame draw:name="Logo" text:anchor-type="as-char" svg:width="' . $wide . 'cm" svg:height="' . self::LOGO_HEIGHT . 'cm">'
			. '<draw:image xlink:href="Pictures/logo" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame> ';
	}

	/**
	 * A table named $name of $rows, its first row the column names, a paragraph per cell.
	 *
	 * @param non-empty-list<list<string>> $rows
	 */
	private static function table(string $name, array $rows): string {
		return '<table:table table:name="' . $name . '"><table:table-column table:number-columns-repeated="' . count($rows[0]) . '"/>'
			. implode('', array_map(static fn (array $row): string => '<table:table-row>'
				. implode('', array_map(static fn (string $cell): string => '<table:table-cell table:style-name="Celda" office:value-type="string">' . self::paragraph($cell) . '</table:table-cell>', $row))
				. '</table:table-row>', $rows))
			. '</table:table>';
	}

	/** «$label: $text», a field the Secretario de actas typed; nothing when they left it empty. */
	private static function typed(string $label, string $text): string {
		return $text === '' ? '' : self::paragraph("$label: $text");
	}

	/**
	 * The field $key of a line of the Model's answer, or nothing when it left it out or wrote «-».
	 *
	 * @param array<string, string> $line
	 */
	private static function said(array $line, string $key): string {
		$value = trim($line[$key] ?? '');
		return $value === '-' ? '' : $value;
	}

	private static function heading(string $text): string {
		return '<text:h text:style-name="Seccion" text:outline-level="1">' . self::xml($text) . '</text:h>';
	}

	private static function paragraph(string $text, ?string $style = null): string {
		return '<text:p' . ($style === null ? '' : " text:style-name=\"$style\"") . '>' . self::xml($text) . '</text:p>';
	}

	/** $text as XML character data, without the characters XML can't hold. */
	private static function xml(string $text): string {
		return htmlspecialchars((string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}
}
