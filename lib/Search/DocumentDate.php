<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use DateTimeZone;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The Document date: the day a document says it is of, by these rules alone and never by the Model, or else its file's.
 *
 * What a document says of itself:
 * - a heading: «Fecha: 12-11-2026», «Fecha de aprobación: 12/11/26», «Última actualización: 1º de marzo de 2026»;
 * - a comuna of Chile: «Santiago, 12 de noviembre de 2026», «VALDIVIA, 12 NOV. 2026»;
 * - a place in an acta's words: «En Valdivia, a 3 de marzo de 2026»;
 * - a line of its own parts: «Protocolo · 14 de septiembre de 2026 · Elaborado por…».
 *
 * In this order, the first that gives a date:
 * 1. In an acta, its meeting's: the one after «Fecha de la reunión», or else the first of its opening, its title's too
 *    («Acta de la reunión del 5 de marzo de 2026»), but for the day it was written or approved.
 * 2. The newest of its opening: what it quotes is older, and so is the version it replaces.
 * 3. The newest of its end, where a letter is signed.
 * 4. The file's.
 *
 * Never taken: a day that doesn't exist or is still to come; one in no such place, as those of a law or a decree that it
 * quotes, of a term («vigente hasta el…») or of a birth; the next meeting's or an earlier acta's; a month or a year alone.
 * In doubt it is the file's: a date too old would make the right document lose. Days and months go as Chile writes them,
 * so 12-11-2026 is 12 November; two digits of a year are of this century.
 */
class DocumentDate {
	/** Characters of the opening and of the end that are read. */
	private const OPENING = 1500;
	private const END = 600;

	private const MONTHS = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];
	private const MONTH = '(?:ene|feb|mar|abr|may|jun|jul|ago|sep|set|oct|nov|dic)\pL*\.?';
	/** A date after what tells whose it is: in words, «12-nov-26», in numbers, or as the suite's reader writes a spreadsheet's. */
	private const DATE = '\s*(?i:(?:lunes|martes|mi[ée]rcoles|jueves|viernes|s[áa]bado|domingo)\s*,?\s*)?(?<!\d)((?i:'
		. '\d{1,2}(?:\s*[º°]|ro)?(?:\s+días\s+del\s+mes)?(?:\s+de)?[\s\-\/.]*' . self::MONTH . '(?:\s+del?(?:\s+año)?\s+|[\s\-\/]+)(?:19|20)\d\d'
		. '|\d{1,2}[\-\/.]' . self::MONTH . '[\-\/.]\d\d'
		. '|\d{1,2}\s*[\-\/.]\s*\d{1,2}\s*[\-\/.]\s*(?:\d{4}|\d\d)'
		. '|\d{4}-\d\d-\d\d))(?!\d)';
	/** «Fecha», but not the «de fecha» or «con fecha» of what a document quotes. */
	private const HEADING = '(?<!\b[Dd][Ee]\h|\b[Cc][Oo][Nn]\h)F(?:echa|ECHA)(?i:\s+y\s+hora)?';
	private const COLON = '\h*:?';
	private const MEETING = self::HEADING . '(?i:\s+(?:de\s+)?(?:la\s+)?(?:reuni[óo]n|sesi[óo]n))' . self::COLON . self::DATE;
	private const MADE = '(?:' . self::HEADING . '(?i:\s+(?:de\s+)?(?:la\s+)?(?:[úu]ltima\s+)?(?:elaboraci|emisi|aprobaci|actualizaci|modificaci|publicaci|creaci)[óo]n)|[ÚU](?i:ltima\s+actualizaci[óo]n))' . self::COLON . self::DATE;
	/** An acta that names itself: not the one that a letter sends or a text mentions. */
	private const ACTA = '(?<!\pL\h)A(?:cta|CTA)\b';
	private const TITLE = self::ACTA . '(?i:(?:(?!\bley\b|decreto|resoluci|fecha|aprob)[^\n.;]){0,80}?)' . self::DATE;
	private const OTHER_MEETING = '/(?:pr[óo]xima\s+(?:reuni[óo]n|sesi[óo]n)|acta\s+anterior)[^\n.;]{0,60}?' . self::DATE . '/iu';
	/** The comunas, whose names open a letter; without Nacimiento, which also names a birth. */
	private const PLACES = 'Iquique|Alto Hospicio|Pozo Almonte|Camiña|Colchane|Huara|Pica|Antofagasta|Mejillones|Sierra Gorda|Taltal|Calama|Ollagüe|San Pedro de Atacama|Tocopilla|María Elena|'
		. 'Copiapó|Caldera|Tierra Amarilla|Chañaral|Diego de Almagro|Vallenar|Alto del Carmen|Freirina|Huasco|La Serena|Coquimbo|Andacollo|La Higuera|Paiguano|Paihuano|Vicuña|Illapel|'
		. 'Canela|Los Vilos|Salamanca|Ovalle|Combarbalá|Monte Patria|Punitaqui|Río Hurtado|Valparaíso|Casablanca|Concón|Juan Fernández|Puchuncaví|Quintero|Viña del Mar|'
		. 'Hanga Roa|Isla de Pascua|Los Andes|Calle Larga|Rinconada|San Esteban|La Ligua|Cabildo|Papudo|Petorca|Zapallar|Quillota|La Calera|Hijuelas|La Cruz|Nogales|San Antonio|Algarrobo|'
		. 'Cartagena|El Quisco|El Tabo|Santo Domingo|San Felipe|Catemu|Llay Llay|Llaillay|Panquehue|Putaendo|Santa María|Quilpué|Limache|Olmué|Villa Alemana|Rancagua|Codegua|Coinco|'
		. 'Coltauco|Doñihue|Graneros|Las Cabras|Machalí|Malloa|Mostazal|Olivar|Peumo|Pichidegua|Quinta de Tilcoco|Rengo|Requínoa|San Vicente|Pichilemu|La Estrella|Litueche|'
		. 'Marchihue|Marchigüe|Navidad|Paredones|San Fernando|Chépica|Chimbarongo|Lolol|Nancagua|Palmilla|Peralillo|Placilla|Pumanque|Santa Cruz|Talca|Constitución|Curepto|Empedrado|'
		. 'Maule|Pelarco|Pencahue|Río Claro|San Clemente|San Rafael|Cauquenes|Chanco|Pelluhue|Curicó|Hualañé|Licantén|Molina|Rauco|Romeral|Sagrada Familia|Teno|Vichuquén|'
		. 'Linares|Colbún|Longaví|Parral|Retiro|San Javier|Villa Alegre|Yerbas Buenas|Concepción|Coronel|Chiguayante|Florida|Hualqui|Lota|Penco|San Pedro de la Paz|Santa Juana|'
		. 'Talcahuano|Tomé|Hualpén|Lebu|Arauco|Cañete|Contulmo|Curanilahue|Los Álamos|Tirúa|Los Ángeles|Antuco|Cabrero|Laja|Mulchén|Negrete|Quilaco|Quilleco|San Rosendo|'
		. 'Santa Bárbara|Tucapel|Yumbel|Alto Biobío|Temuco|Carahue|Cunco|Curarrehue|Freire|Galvarino|Gorbea|Lautaro|Loncoche|Melipeuco|Nueva Imperial|Padre Las Casas|Perquenco|'
		. 'Pitrufquén|Pucón|Saavedra|Teodoro Schmidt|Toltén|Vilcún|Villarrica|Cholchol|Angol|Collipulli|Curacautín|Ercilla|Lonquimay|Los Sauces|Lumaco|Purén|Renaico|Traiguén|'
		. 'Victoria|Puerto Montt|Calbuco|Cochamó|Fresia|Frutillar|Los Muermos|Llanquihue|Maullín|Puerto Varas|Castro|Ancud|Chonchi|Curaco de Vélez|Dalcahue|Puqueldón|Queilén|'
		. 'Quellón|Quemchi|Quinchao|Osorno|Puerto Octay|Purranque|Puyehue|Río Negro|San Juan de la Costa|San Pablo|Chaitén|Futaleufú|Hualaihué|Palena|Coyhaique|Coihaique|Lago Verde|Aysén|Aisén|'
		. 'Cisnes|Guaitecas|Cochrane|O\'Higgins|Tortel|Chile Chico|Río Ibáñez|Punta Arenas|Laguna Blanca|Río Verde|San Gregorio|Cabo de Hornos|Porvenir|Primavera|Timaukel|'
		. 'Natales|Torres del Paine|Santiago|Cerrillos|Cerro Navia|Conchalí|El Bosque|Estación Central|Huechuraba|Independencia|La Cisterna|La Florida|La Granja|La Pintana|'
		. 'La Reina|Las Condes|Lo Barnechea|Lo Espejo|Lo Prado|Macul|Maipú|Ñuñoa|Pedro Aguirre Cerda|Peñalolén|Providencia|Pudahuel|Quilicura|Quinta Normal|Recoleta|Renca|'
		. 'San Joaquín|San Miguel|San Ramón|Vitacura|Puente Alto|Pirque|San José de Maipo|Colina|Lampa|Til Til|Tiltil|San Bernardo|Buin|Calera de Tango|Paine|Melipilla|Alhué|Curacaví|'
		. 'María Pinto|San Pedro|Talagante|El Monte|Isla de Maipo|Padre Hurtado|Peñaflor|Valdivia|Corral|Lanco|Los Lagos|Máfil|San José de la Mariquina|Mariquina|Paillaco|Panguipulli|'
		. 'La Unión|Futrono|Lago Ranco|Río Bueno|Arica|Camarones|Putre|General Lagos|Chillán|Bulnes|Chillán Viejo|El Carmen|Pemuco|Pinto|Quillón|San Ignacio|Yungay|Quirihue|'
		. 'Cobquecura|Coelemu|Ninhue|Portezuelo|Ránquil|Treguaco|Trehuaco|San Carlos|Coihueco|Ñiquén|San Fabián|San Nicolás';

	public function __construct(
		private Settings $settings,
		private ITimeFactory $time,
	) {
	}

	/**
	 * @param string $text the document's, or its opening
	 * @param int $modified when its file was, as a Unix time
	 * @return string Y-m-d, in the centre's timezone
	 */
	public function of(#[\SensitiveParameter] string $text, int $modified): string {
		$zone = new DateTimeZone($this->settings->timezone());
		$today = $this->time->getDateTime('now', $zone)->format('Y-m-d');
		// Cut between words: half a year is another year.
		$opening = mb_strlen($text) > self::OPENING ? preg_replace('/\S*$/Du', '', mb_substr($text, 0, self::OPENING)) : $text;
		$end = mb_strlen($text) > self::END ? preg_replace('/^\S*/u', '', mb_substr($text, -self::END)) : $text;
		[$opening, $end] = preg_replace(self::OTHER_MEETING, '', [$opening, $end]);
		$own = self::own();
		$acta = preg_match('/' . self::ACTA . '/u', $opening) === 1;
		return ($acta ? self::dates(self::MEETING, $opening, $today)[0] ?? self::dates("$own|" . self::TITLE, $opening, $today)[0] ?? null : null)
			?? self::newest("$own|" . self::MADE, $opening, $today)
			?? self::newest("$own|" . self::MADE, $end, $today)
			?? $this->time->getDateTime("@$modified")->setTimezone($zone)->format('Y-m-d');
	}

	/** Where a document says its own date, whatever it is. */
	private static function own(): string {
		// A scan can lose the accents. What goes before a comuna tells «dotación VALDIVIA, 12 NOV.» from «Ana Castro, 12-03-1985».
		$places = strtr(self::PLACES, ['Á' => '[ÁA]', 'á' => '[áa]', 'é' => '[ée]', 'í' => '[íi]', 'ó' => '[óo]', 'ú' => '[úu]', ' ' => '\s+']);
		return self::HEADING . self::COLON . self::DATE
			. '|(?:^|[^\pL\s,]\s*|[\n\t]|(?<!\pL)(?!en\s|de\s)\p{Ll}+\s|\bEn\s+)(?=\p{Lu})(?i:(?:puerto\s+)?(?:' . $places . ')),(?:\s+a\b)?' . self::DATE
			. '|\bEn\s[^\n,.;:\d]{2,60},\s*a(?:\s+los?)?\b' . self::DATE
			. '|·' . self::DATE . '(?=\s*(?:·|\n|$))';
	}

	/** @return ?string the newest of what dates() gives */
	private static function newest(string $where, #[\SensitiveParameter] string $text, string $today): ?string {
		$dates = self::dates($where, $text, $today);
		return $dates === [] ? null : max($dates);
	}

	/** @return list<string> the dates in $text that $where tells, but those to come, each as Y-m-d, in its order */
	private static function dates(string $where, #[\SensitiveParameter] string $text, string $today): array {
		preg_match_all("/(?|$where)/u", $text, $found);
		return array_values(array_filter(array_map(self::read(...), $found[1] ?? []), static fn (?string $date): bool => $date !== null && $date <= $today));
	}

	/** @return ?string $said, as DATE finds it, as Y-m-d; null when there is no such day */
	private static function read(string $said): ?string {
		preg_match_all('/\d+/', $said, $found);
		$numbers = array_map(intval(...), $found[0]);
		if (preg_match('/' . implode('|', array_keys(self::MONTHS)) . '/i', $said, $month) === 1) {
			$numbers = [$numbers[0], self::MONTHS[strtolower($month[0])], $numbers[1]];
		}
		[$day, $month, $year] = $numbers[0] > 31 ? array_reverse($numbers) : $numbers;
		$year += $year < 100 ? 2000 : 0;
		return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
	}
}
