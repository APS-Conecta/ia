<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

/**
 * The Document type: one of six, the same in every centre, by these rules alone and never by the Model.
 *
 * In this order, the first that gives a type:
 * 1. The document's name: the first word in it that names a kind of document (WORDS), so «Resumen acta marzo» is an informe.
 * 2. Its first lines, when its name says nothing: the first such word that starts a line with a capital, or is in capitals
 *    anywhere, as the reader can give a page in one line.
 * 3. «Otros».
 *
 * Never counted: a word after one of BEFORE_A_MENTION, which only mentions the document («observaciones al acta», «aprueba
 * protocolo»); an «acta anterior». What copies or drafts a document («Copia de Acta…») is of its type. A «minuta» is an acta
 * only when it says that it is of a reunión: it can also be a menu. Accents, capitals, underscores and words written
 * together («ActaReunion12») don't matter.
 */
class DocumentType {
	public const OTHER = 'otro';
	/** Every type, in the order in which they show. */
	public const ALL = ['acta', 'protocolo', 'instructivo', 'informe', 'resolucion', self::OTHER];
	/** What each is called, as the page says it (src/documents.js). */
	public const NAMES = ['acta' => 'Actas', 'protocolo' => 'Protocolos', 'instructivo' => 'Instructivos y guías', 'informe' => 'Informes', 'resolucion' => 'Resoluciones y oficios', self::OTHER => 'Otros'];
	/** Characters of the text that are its first lines. */
	private const OPENING = 400;

	/** What tells an abbreviation or an adjective from another word: «Res. Ex.», «Of. N° 33», «Ordinario 12». */
	private const NUMBERED = '(?= (?:ex|exent[ao]|n|no|nro|num|\d+) )';
	/** The words that name each type, without accents: those of OTHER name documents of none of the rest, which can mention one. */
	private const WORDS = [
		'acta' => 'actas?(?! anterior)|minutas?(?: de)? reunion(?:es)?',
		'protocolo' => 'protocolos?|prot',
		'instructivo' => 'instructivos?|instruccion(?:es)?|guias?(?! de despacho)|pautas?|procedimientos?|manual(?:es)?|orientaciones|listas? de (?:cotejo|chequeo)',
		'informe' => 'informes?|resumen(?:es)?|reportes?',
		'resolucion' => 'resolucion(?:es)?(?! de (?:conflicto|problema)s?)|ord|oficios?|circular(?:es)?|memos?|memorandum|(?:res|resol|rex|of|circ|ordinario)' . self::NUMBERED,
		self::OTHER => 'ley(?:es)?|decretos?|reglamentos?|convenios?|contratos?|cartas?|correos?|citacion(?:es)?|invitacion(?:es)?|presentacion(?:es)?'
			. '|formatos?|formularios?|plantillas?|modelos?|list(?:a|ado)s?|nominas?|cotizacion(?:es)?|facturas?|guias? de despacho',
	];
	private const BEFORE_A_MENTION = '(?<! de| del| al| en| con| sin| por| para| sobre| segun| aprueba| modifica| remite| envia| adjunta| adjunto| solicita| informa)';
	/** Where a word of the first lines counts. */
	private const HEADING = '(?:(?<=\n )(?=[A-Z])|(?=[A-Z]{3}))';

	/**
	 * @param string $title the document's name without its ending
	 * @param string $opening how its text starts; nothing for an Unread file
	 * @return value-of<self::ALL>
	 */
	public static function of(#[\SensitiveParameter] string $title, #[\SensitiveParameter] string $opening = ''): string {
		// Cut between words: «Protección» cut short is «Prot».
		$lines = mb_strlen($opening) > self::OPENING ? (string)preg_replace('/\S*$/Du', '', mb_substr($opening, 0, self::OPENING)) : $opening;
		// Words written together: «ActaReunion12».
		return self::first('', (string)preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\pL)(?=\d)/u', ' ', $title))
			?? self::first(self::HEADING, $lines)
			?? self::OTHER;
	}

	/** The type of the first word of $text that names one, among those that $where tells, or null. */
	private static function first(string $where, #[\SensitiveParameter] string $text): ?string {
		$words = implode('|', array_map(static fn (string $type, string $names): string => "(?<$type>$names)", array_keys(self::WORDS), self::WORDS));
		if (preg_match('/(?i)' . self::BEFORE_A_MENTION . "(?-i) $where(?i:(?:$words)(?= ))/", self::plain($text), $found, PREG_UNMATCHED_AS_NULL) !== 1) {
			return null;
		}
		return array_key_first(array_filter(array_intersect_key($found, self::WORDS), is_string(...)));
	}

	/** $text in letters without accents and digits alone, a space around each word and each end of a line, without articles nor «copia de». */
	private static function plain(#[\SensitiveParameter] string $text): string {
		$text = (string)preg_replace(['/[^A-Za-z0-9\n]+/', '/ *\n */'], [' ', " \n "], "\n" . self::unaccented($text) . "\n");
		return (string)preg_replace(['/ (?:el|la|los|las|su|sus|un|una)(?= )/i', '/ (?:copia|borrador|version final) de(?= )/i'], '', $text);
	}

	/** $text without the accents of its letters. */
	public static function unaccented(#[\SensitiveParameter] string $text): string {
		// A name written on a Mac has its accents apart, as marks.
		return strtr((string)preg_replace('/\p{Mn}/u', '', $text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
	}
}
