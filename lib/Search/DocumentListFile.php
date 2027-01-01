<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\ResponseDefinitions;
use OCP\ITempManager;
use ZipArchive;

/**
 * Documents of the Document list (CONTEXT.md) as an Excel file, a row for each under a heading, written with PHP's zip and
 * XML alone. Every text is an inline string, so a name that starts like a formula or a number stays the name it is.
 *
 * @psalm-import-type IaListedDocument from ResponseDefinitions
 */
class DocumentListFile {
	public const NAME = 'Documentos.xlsx';
	public const MEDIA_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	private const HEADINGS = ['Nombre', 'Tipo', 'Equipo', 'Carpeta', 'Fecha'];
	/** The day 0 of a sheet's dates, 30 December 1899, in days before 1970. */
	private const DAY_ZERO = 25569;
	private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
	private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006';
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const LINKS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
	/** Every part of the package but the sheet. */
	private const PARTS = [
		'[Content_Types].xml' => '<Types xmlns="' . self::PACKAGE . '/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="' . self::TYPE . '.sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="' . self::TYPE . '.styles+xml"/>'
			. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="' . self::TYPE . '.worksheet+xml"/></Types>',
		'_rels/.rels' => '<Relationships xmlns="' . self::PACKAGE . '/relationships">'
			. '<Relationship Id="rId1" Type="' . self::LINKS . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
		'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::LINKS . '"><sheets><sheet name="Documentos" sheetId="1" r:id="rId1"/></sheets></workbook>',
		'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . self::PACKAGE . '/relationships">'
			. '<Relationship Id="rId1" Type="' . self::LINKS . '/worksheet" Target="worksheets/sheet1.xml"/>'
			. '<Relationship Id="rId2" Type="' . self::LINKS . '/styles" Target="styles.xml"/></Relationships>',
		// The looks of a cell, by their place: a text, a heading, a date.
		'xl/styles.xml' => '<styleSheet xmlns="' . self::MAIN . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd-mm-yyyy"/></numFmts>'
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
			. '<fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border/></borders>'
			. '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
			. '<cellXfs count="3"><xf/><xf fontId="1" applyFont="1"/><xf numFmtId="164" applyNumberFormat="1"/></cellXfs></styleSheet>',
	];
	private const WIDTHS = '<cols><col min="1" max="1" width="60" customWidth="1"/><col min="2" max="3" width="25" customWidth="1"/>'
		. '<col min="4" max="4" width="45" customWidth="1"/><col min="5" max="5" width="12" customWidth="1"/></cols>';

	public function __construct(
		private ITempManager $temp,
	) {
	}

	/** @param list<IaListedDocument> $documents */
	public function content(array $documents): string {
		$rows = '<row>' . self::texts(self::HEADINGS, 1) . '</row>';
		foreach ($documents as $document) {
			$day = intdiv((int)strtotime($document['date'] . ' UTC'), 86400) + self::DAY_ZERO;
			$rows .= '<row>' . self::texts([$document['name'], DocumentType::NAMES[$document['type']], $document['team']['name'], str_replace('/', ' / ', substr($document['folder'], 1))])
				. "<c s=\"2\"><v>$day</v></c></row>";
		}
		$path = $this->temp->getTemporaryFile('.xlsx');
		try {
			$zip = new ZipArchive();
			$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
			foreach (self::PARTS + ['xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '">' . self::WIDTHS . "<sheetData>$rows</sheetData></worksheet>"] as $part => $xml) {
				$zip->addFromString($part, self::XML . $xml);
			}
			$zip->close();
			return (string)file_get_contents($path);
		} finally {
			unlink($path);
		}
	}

	/**
	 * A cell for each of $texts, with the look $look.
	 *
	 * @param list<string> $texts
	 */
	private static function texts(array $texts, int $look = 0): string {
		// A sheet reads «_x0041_» as the code of an «A»: the first «_» is written as its own code, «_x005F_».
		$texts = preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $texts);
		// A character that XML can't hold, with which no program would open the file, becomes U+FFFD, and then goes.
		return implode('', array_map(static fn (string $text): string => "<c s=\"$look\" t=\"inlineStr\"><is><t xml:space=\"preserve\">"
			. str_replace("\u{FFFD}", '', htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8')) . '</t></is></c>', $texts));
	}
}
