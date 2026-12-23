<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AddressHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

/**
 * Postanschriften in freiem Text (Briefkopf, Rechnung, Lieferschein): eine
 * Absenderzeile („Name · Straße 1 · 12345 Ort“) oder ein Block aus Name,
 * Straße und PLZ/Ort untereinander.
 *
 * Erkannt werden Postleitzahlen aus vier oder fünf Ziffern, dazu „12-345“
 * (Polen), „123 45“ (Schweden, Tschechien) und „1234 AB“ (Niederlande).
 * Britische, irische und kanadische Postcodes nicht.
 */
class AddressHelper {
    /**
     * PLZ und Ort; der Ort beginnt groß und endet vor zwei Leerzeichen, einem
     * Trenner oder dem Zeilenende.
     */
    private const POSTAL = '/(?<![\p{L}\d\/.\-])(?:(?<cc>FIN|CH|CZ|DE|AT|FL|FR|IT|NL|BE|LU|DK|SE|NO|FI|PL|HU|PT|ES|D|A|F|I|B|L|S|N|H|P|E)-\h?)?(?<zip>\d{4,5}|\d{2}-\d{3}|\d{3}\h\d{2})\h+(?<city>\p{Lu}[\p{L}.\-]*(?:\h[\p{L}.\-()\/]+){0,3}?)(?=\h{2,}|\h*[·•|,;]|\h*$)/u';

    /** Länderkennung vor der PLZ („D-34117“, „A-1010“, „CH-8000“). */
    private const COUNTRY_PREFIXES = [
        'D' => 'DE', 'DE' => 'DE', 'A' => 'AT', 'AT' => 'AT', 'CH' => 'CH', 'FL' => 'LI', 'F' => 'FR', 'FR' => 'FR',
        'I' => 'IT', 'IT' => 'IT', 'NL' => 'NL', 'B' => 'BE', 'BE' => 'BE', 'L' => 'LU', 'LU' => 'LU', 'DK' => 'DK',
        'S' => 'SE', 'SE' => 'SE', 'N' => 'NO', 'NO' => 'NO', 'FIN' => 'FI', 'FI' => 'FI', 'PL' => 'PL', 'CZ' => 'CZ',
        'H' => 'HU', 'HU' => 'HU', 'P' => 'PT', 'PT' => 'PT', 'E' => 'ES', 'ES' => 'ES',
    ];

    /** Ländername als eigene Zeile unter dem Ort oder als Abschnitt hinter ihm. */
    private const COUNTRY_NAMES = [
        'DE' => '/^(?:Deutschland|Germany|Allemagne)$/iu',
        'AT' => '/^(?:Österreich|Oesterreich|Austria|Autriche)$/iu',
        'CH' => '/^(?:Schweiz|Switzerland|Suisse|Svizzera)$/iu',
        'LI' => '/^Liechtenstein$/iu',
        'FR' => '/^(?:Frankreich|France)$/iu',
        'IT' => '/^(?:Italien|Italia|Italy)$/iu',
        'NL' => '/^(?:Niederlande|Nederland|Netherlands|The\s+Netherlands)$/iu',
        'BE' => '/^(?:Belgien|Belgique|België|Belgium)$/iu',
        'LU' => '/^(?:Luxemburg|Luxembourg)$/iu',
        'DK' => '/^(?:Dänemark|Daenemark|Danmark|Denmark)$/iu',
        'SE' => '/^(?:Schweden|Sverige|Sweden)$/iu',
        'NO' => '/^(?:Norwegen|Norge|Norway)$/iu',
        'FI' => '/^(?:Finnland|Suomi|Finland)$/iu',
        'PL' => '/^(?:Polen|Polska|Poland)$/iu',
        'CZ' => '/^(?:Tschechien|Česko|Czechia|Czech\s+Republic)$/iu',
        'HU' => '/^(?:Ungarn|Magyarország|Hungary)$/iu',
        'PT' => '/^Portugal$/iu',
        'ES' => '/^(?:Spanien|España|Spain)$/iu',
    ];

    /** Straßenwort am Wortende oder Hausnummer am Ende des Abschnitts. */
    private const STREET = '/(?:stra(?:ß|ss)e|str\.|weg|platz|allee|gasse|ring|damm|ufer|chaussee|markt|straat|laan|gracht)(?![\p{L}])|(?<![\p{L}])(?:Postfach|Postbus|Case\s+postale|P\.?\s?O\.?\s?Box)(?![\p{L}])|\d+\s*[a-zA-Z]?(?:\s*[-\/]\s*\d+\s*[a-zA-Z]?)?$/iu';

    /** Zeilen über der Anschrift, die kein Name sind (Anrede prüft {@see PersonNameHelper}). */
    private const NOT_A_NAME = '/^(?:Firma|z\.?\s?Hd\.?.*|Attn\.?.*|c\/o.*|An|To|(?:Rechnungs|Liefer)(?:empfänger|anschrift|adresse)|Empfänger|Absender|(?:Bill|Ship|Invoice|Sold)\s+to)\s*:?$/iu';

    /**
     * Anschriften im Text, ohne Dubletten (gleiche PLZ, gleicher Ort, gleicher
     * Name), in Reihenfolge des Textes.
     *
     * Die PLZ wird für das Land geprüft ({@see PostalCodeHelper::isValid()}), das
     * die Kennung davor („A-1010“), ein Abschnitt dahinter („· Österreich“) oder
     * die Zeile darunter („Niederlande“) nennt; ohne Angabe als deutsche PLZ,
     * `country` ist dann null. Vierstellige PLZ brauchen deshalb immer einen
     * Hinweis aufs Ausland. In den Niederlanden fehlen die zwei Buchstaben im
     * Text oft (Zeilenumbruch, OCR); vier Ziffern genügen dort.
     *
     * Steht vor der PLZ auf derselben Zeile mehr als ein Abschnitt, ist es eine
     * Absenderzeile (`inline`): Name ist der erste Abschnitt, Straße der letzte
     * mit Straßenwort oder Hausnummer. Sonst kommen Name und Straße aus den
     * Zeilen darüber (erste Spalte, höchstens vier Zeilen); Anrede-, Firma- und
     * „z. Hd.“-Zeilen sind kein Name.
     *
     * @param string|array<string> $lines Text oder schon zerlegte Zeilen.
     * @param array<string> $notACity Wörter, die hinter einer Zahl stehen, aber kein Ort sind („Stück“, „Euro“, „Positionen“) — als ganzes erstes Wort des Orts, ohne Groß-/Kleinschreibung.
     * @return list<array{name: ?string, street: ?string, zip: string, city: string, country: ?string, inline: bool}>
     */
    public static function extractBlocks(string|array $lines, array $notACity = []): array {
        $text = is_array($lines) ? implode("\n", $lines) : $lines;
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $lines = StringHelper::lines(str_replace("\u{00A0}", ' ', $text));
        $notACityPattern = self::wordListPattern($notACity);

        $blocks = [];
        foreach ($lines as $index => $line) {
            if (preg_match_all(self::POSTAL, $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            foreach ($matches as $match) {
                $zip = (string) $match['zip'][0];
                $city = trim((string) $match['city'][0]);
                if ($notACityPattern !== null && preg_match($notACityPattern, $city) === 1) {
                    continue;
                }

                $country = self::COUNTRY_PREFIXES[strtoupper((string) $match['cc'][0])] ?? null;
                $after = substr($line, (int) $match[0][1] + strlen((string) $match[0][0]));
                $country = self::countryOf(self::firstSegment($after)) ?? self::countryOf(self::nextLine($lines, $index)) ?? $country;
                if ($country === 'NL' && preg_match('/^([A-Z]{2})\h+(\p{Lu}.*)$/u', $city, $letters) === 1 && preg_match('/^\d{4}$/', $zip) === 1) {
                    $zip .= ' ' . $letters[1];
                    $city = $letters[2];
                }
                if (!PostalCodeHelper::isValid($zip, $country ?? 'DE') && !($country === 'NL' && preg_match('/^\d{4}$/', $zip) === 1)) {
                    continue;
                }

                $before = self::trimSeparators(substr($line, 0, (int) $match[0][1]));
                $segments = $before === '' ? [] : array_values(array_filter(
                    array_map('trim', preg_split('/\s*[·•|]\s*|\s*,\s*|\s+[-–]\s+|\s{3,}/u', $before) ?: []),
                    static fn (string $segment): bool => $segment !== '',
                ));
                if (count($segments) >= 2) {
                    $street = null;
                    foreach (array_reverse($segments) as $segment) {
                        if (preg_match(self::STREET, $segment) === 1) {
                            $street = $segment;

                            break;
                        }
                    }
                    $name = $segments[0] !== $street ? $segments[0] : null;
                    $blocks[] = ['name' => $name, 'street' => $street, 'zip' => $zip, 'city' => $city, 'country' => $country, 'inline' => true];

                    continue;
                }

                [$name, $street] = self::blockAbove($lines, $index);
                if ($street === null && count($segments) === 1 && preg_match(self::STREET, $segments[0]) === 1) {
                    $street = $segments[0];
                }
                $blocks[] = ['name' => $name, 'street' => $street, 'zip' => $zip, 'city' => $city, 'country' => $country, 'inline' => false];
            }
        }

        $unique = [];
        foreach ($blocks as $block) {
            $unique[$block['zip'] . '|' . CompanyNameHelper::normalize($block['city']) . '|' . CompanyNameHelper::normalize((string) $block['name'])] ??= $block;
        }

        return array_values($unique);
    }

    /**
     * Name und Straße über einer PLZ-Zeile (erste Spalte, höchstens vier Zeilen).
     *
     * @param list<string> $lines
     * @return array{0: ?string, 1: ?string}
     */
    private static function blockAbove(array $lines, int $index): array {
        $name = null;
        $street = null;
        for ($i = $index - 1, $seen = 0; $i >= 0 && $seen < 4; $i--) {
            $cell = self::firstCell($lines[$i]);
            if ($cell === '') {
                if ($seen > 0) {
                    break;
                }

                continue;
            }
            $seen++;
            if ($street === null && preg_match(self::STREET, $cell) === 1) {
                $street = $cell;

                continue;
            }
            if (preg_match('/\p{L}/u', $cell) !== 1 || preg_match(self::NOT_A_NAME, $cell) === 1 || self::isSalutationOnly($cell)) {
                continue;
            }
            $name = $cell;

            break;
        }

        return [$name, $street];
    }

    /** Nur Anrede und Titel („Herrn“, „Frau Dr.“, „Mr.“)? */
    private static function isSalutationOnly(string $cell): bool {
        $parts = PersonNameHelper::splitSalutation($cell);
        $consumed = ($parts['salutation'] !== null ? 1 : 0) + ($parts['title'] !== null ? count(explode(' ', $parts['title'])) : 0);

        return $consumed > 0 && $consumed === count(StringHelper::words($cell));
    }

    /** @param list<string> $lines */
    private static function nextLine(array $lines, int $index): string {
        for ($i = $index + 1, $count = count($lines); $i < $count; $i++) {
            $cell = self::firstCell($lines[$i]);
            if ($cell !== '') {
                return $cell;
            }
        }

        return '';
    }

    /** Erste Spalte einer Zeile; Spalten trennen drei oder mehr Leerzeichen. */
    private static function firstCell(string $line): string {
        return trim((string) (preg_split('/\s{3,}/u', trim($line))[0] ?? ''));
    }

    /** Erster Abschnitt hinter dem Ort („ · Österreich · Tel …“ ergibt „Österreich“). */
    private static function firstSegment(string $rest): string {
        $rest = self::trimSeparators($rest);

        return trim((string) (preg_split('/\s*[·•|,;]\s*|\s{2,}/u', $rest)[0] ?? ''));
    }

    private static function countryOf(string $cell): ?string {
        if ($cell === '') {
            return null;
        }
        foreach (self::COUNTRY_NAMES as $code => $pattern) {
            if (preg_match($pattern, $cell) === 1) {
                return $code;
            }
        }

        return null;
    }

    private static function trimSeparators(string $value): string {
        return preg_replace('/^[\s·•|,;\-–]+|[\s·•|,;\-–]+$/u', '', $value) ?? trim($value);
    }

    /** @param array<string> $words */
    private static function wordListPattern(array $words): ?string {
        $quoted = [];
        foreach ($words as $word) {
            $word = trim($word);
            if ($word !== '') {
                $quoted[] = preg_quote($word, '/');
            }
        }

        return $quoted === [] ? null : '/^(?:' . implode('|', $quoted) . ')(?![\p{L}])/iu';
    }
}
