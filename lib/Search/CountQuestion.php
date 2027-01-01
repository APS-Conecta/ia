<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

/**
 * Whether a Question asks how many documents of a Document type there are, and of which team and year, by these rules alone
 * and never by the Model (spec ia#309).
 *
 * It is known whole or not at all: every word of it is in one of these phrases, in any order, whatever its capitals and
 * accents. Punctuation is ignored; a mathematical sign and a letter or digit of another script are not (plain): «>2024» and
 * «2024+» ask for more than 2024. One way to ask for a number (ASK) and one type (TYPES), each once; at most one team and one
 * year; and any that add nothing (COURTESY, EXIST). A count that left out a word would be a false answer, and a search is not.
 */
class CountQuestion {
	/** «El número de las actas» can be the one that each has. */
	private const ASK = 'cuant[oa]s|(?:que |cual es )?(?:el |la )?(?:(?:numero|cantidad)(?: total)?(?! de l[oa]s )|total)|(?:puedes |podrias )?(?:cuenta|contar)(?= (?:tod[oa]s )?l[oa]s )';
	/** The nouns of each type's name on the page, and no others: «circulares» are only a part of theirs. */
	private const TYPES = ['acta' => 'actas', 'protocolo' => 'protocolos', 'instructivo' => 'instructivos|guias', 'informe' => 'informes', 'resolucion' => 'resoluciones|oficios'];
	private const COURTESY = 'hola|buen[oa]s (?:dias|tardes|noches)|por favor|gracias|dime|(?:me )?(?:puedes|podrias) decir(?:me)?|(?:quiero|quisiera|necesito|me gustaria) saber';
	/** What only says that they exist. «Tienen» would ask for what they hold. */
	private const EXIST = '(?:que )?(?:hay|tenemos|tengo|tiene|existen|hubo|son|estan|se hicieron|se han hecho|hicimos|hemos hecho)|hech[oa]s|guardad[oa]s|registrad[oa]s|archivad[oa]s|en total';
	private const OF = '(?:(?:de|del|en) )?(?:(?:el|la|los|las) )?';

	/**
	 * @param array<int, string> $teams what each team of its person is called, by the id of its folder
	 * @return ?array{type: key-of<self::TYPES>, team: ?int, year: ?int} what its documents must be, null for any; or null when it is no such Question
	 */
	public static function filters(#[\SensitiveParameter] string $question, array $teams, int $thisYear): ?array {
		$names = array_filter(array_map(self::plain(...), $teams), static fn (string $name): bool => $name !== '');
		// The longest first: «Comité 2026» is not «Comité» in 2026.
		$longest = $names;
		usort($longest, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
		$once = [
			'ask' => self::ASK,
			'type' => '(?:de )?(?:tod[oa]s )?(?:l[oa]s )?(?:' . implode('|', array_map(static fn (string $type, string $nouns): string => "(?<$type>(?:$nouns)(?: y (?:l[oa]s )?(?:$nouns))?)", array_keys(self::TYPES), self::TYPES)) . ')',
			'year' => self::OF . '(?:ano )?(?<number>(?:19|20)\d\d)|(?:de |en )?(?<this>este ano)|' . self::OF . '(?<last>ano pasado)',
		] + ($longest === [] ? [] : ['team' => self::OF . '(?:(?:equipo|unidad|carpeta) ' . self::OF . ')?(?<name>' . implode('|', array_map(preg_quote(...), $longest)) . ')']);
		// Each of these only while it has not been said.
		$phrases = implode('|', array_map(static fn (string $one, string $phrase): string => "(?(<$one>)(?!)|(?<$one>$phrase))", array_keys($once), $once));
		if (preg_match('/^(?:(?:' . self::COURTESY . '|' . self::EXIST . "|$phrases) )+$/D", self::plain($question) . ' ', $said, PREG_UNMATCHED_AS_NULL) !== 1 || $said['ask'] === null || $said['type'] === null) {
			return null;
		}
		$team = isset($said['name']) ? array_keys($names, $said['name'], true) : [null];
		return count($team) > 1 ? null : [
			'type' => array_key_first(array_filter(array_intersect_key($said, self::TYPES), is_string(...))),
			'team' => $team[0],
			'year' => match (true) {
				$said['number'] !== null => (int)$said['number'],
				$said['this'] !== null => $thisYear,
				$said['last'] !== null => $thisYear - 1,
				default => null,
			},
		];
	}

	/**
	 * $text in small letters without accents, a space between words. Every letter and digit stays, of any script, and so does
	 * every mathematical sign, as a word of its own; all else, such as punctuation and emoji, is ignored.
	 */
	private static function plain(#[\SensitiveParameter] string $text): string {
		return trim((string)preg_replace(['/\p{Sm}/u', '/[^\p{L}\p{N}\p{Sm}]+/u'], [' $0 ', ' '], mb_strtolower(DocumentType::unaccented($text))));
	}
}
