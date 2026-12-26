<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PostalCodeHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\CountryCode;
use ERRORToolkit\Traits\ErrorLog;

/**
 * Helper-Klasse für die Validierung von Postleitzahlen.
 *
 * Unterstützt Validierung für verschiedene Länder mit länderspezifischen Formaten.
 */
class PostalCodeHelper {
    use ErrorLog;

    /**
     * Länderspezifische Postleitzahlformate.
     * Format: Ländercode => [Länge(n), Regex-Pattern, Beschreibung]
     *
     * @var array<string, array{length: int|array<int>, pattern: string, format: string}>
     */
    private const POSTAL_CODE_FORMATS = [
        // DACH-Länder
        'DE' => ['length' => 5,            'pattern' => '/^[0-9]{5}$/D',                                  'format' => '5 Ziffern'],
        'AT' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],
        'CH' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],

        // Westeuropa
        'FR' => ['length' => 5,            'pattern' => '/^[0-9]{5}$/D',                                  'format' => '5 Ziffern'],
        'BE' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],
        'NL' => ['length' => [6, 7],       'pattern' => '/^[0-9]{4}\s?[A-Z]{2}$/D',                       'format' => '1234 AB'],
        'LU' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],

        // Nordeuropa
        'DK' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],
        'SE' => ['length' => [5, 6],       'pattern' => '/^[0-9]{3}\s?[0-9]{2}$/D',                       'format' => '123 45'],
        'NO' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],
        'FI' => ['length' => 5,            'pattern' => '/^[0-9]{5}$/D',                                  'format' => '5 Ziffern'],

        // Südeuropa
        'IT' => ['length' => 5,            'pattern' => '/^[0-9]{5}$/D',                                  'format' => '5 Ziffern'],
        'ES' => ['length' => 5,            'pattern' => '/^[0-9]{5}$/D',                                  'format' => '5 Ziffern'],
        'PT' => ['length' => [4, 7, 8],    'pattern' => '/^[0-9]{4}(-[0-9]{3})?$/D',                      'format' => '1234 oder 1234-567'],

        // Osteuropa
        'PL' => ['length' => [5, 6],       'pattern' => '/^[0-9]{2}-?[0-9]{3}$/D',                        'format' => '12-345'],
        'CZ' => ['length' => [5, 6],       'pattern' => '/^[0-9]{3}\s?[0-9]{2}$/D',                       'format' => '123 45'],
        'HU' => ['length' => 4,            'pattern' => '/^[0-9]{4}$/D',                                  'format' => '4 Ziffern'],

        // Großbritannien & Irland
        'GB' => ['length' => [5, 6, 7, 8], 'pattern' => '/^[A-Z]{1,2}[0-9][0-9A-Z]?\s?[0-9][A-Z]{2}$/iD', 'format' => 'AA9A 9AA'],
        'IE' => ['length' => [7, 8],       'pattern' => '/^[A-Z][0-9]{2}\s?[A-Z0-9]{4}$/iD',              'format' => 'A65 F4E2'],

        // Andere
        'US' => ['length' => [5, 10],      'pattern' => '/^[0-9]{5}(-[0-9]{4})?$/D',                      'format' => '12345 oder 12345-6789'],
        'CA' => ['length' => [6, 7],       'pattern' => '/^[A-Z][0-9][A-Z]\s?[0-9][A-Z][0-9]$/iD',        'format' => 'A1A 1A1'],
    ];

    /**
     * Deutsche Bundesländer nach PLZ-Bereichen, ohne Überlappung.
     *
     * Quelle: Gemeindeverzeichnis GV-ISys des Statistischen Bundesamts, Gebietsstand
     * 30.09.2026 (PLZ des Verwaltungssitzes, dl-de/by-2-0). Wo keine Gemeinde des
     * Verzeichnisses liegt und die Nachbarn verschiedenen Ländern angehören, bleibt
     * eine Lücke.
     *
     * @var array<string, array<int, array{int, int}>>
     */
    private const GERMAN_PLZ_REGIONS = [
        'HH' => [[20000, 21149], [22000, 22769], [27499, 27499]], // Hamburg
        'SH' => [[21450, 21521], [21523, 21613], [22770, 23922], [24000, 25999], [27498, 27498]], // Schleswig-Holstein
        'NI' => [ // Niedersachsen
            [19273, 19273], [21217, 21449], [21522, 21522], [21614, 21999], [26000, 27497], [27581, 27999], [28780, 29409], [29417, 31999],
            [34346, 34355], [37000, 37199], [37412, 37649], [37691, 37691], [37697, 38485], [38490, 38729], [48455, 48465], [48480, 48480],
            [48488, 48488], [48499, 48531], [49000, 49476], [49550, 49999],
        ],
        'HB' => [[27568, 27580], [28000, 28779]], // Bremen
        'NW' => [ // Nordrhein-Westfalen
            [32000, 33999], [34414, 34439], [37671, 37688], [37696, 37696], [40000, 48454], [48466, 48479], [48481, 48487], [48489, 48498],
            [48532, 48999], [49477, 49549], [50000, 51597], [51599, 53423], [53580, 53618], [53620, 53999], [57000, 57517], [58000, 59999],
        ],
        'HE' => [ // Hessen
            [34000, 34345], [34356, 34413], [34440, 36399], [37213, 37299], [55240, 55256], [60000, 63700], [64000, 64753], [64755, 65557],
            [65583, 65622], [65627, 65628], [65630, 65999], [68500, 68525], [68623, 68649], [69239, 69239], [69434, 69434], [69483, 69488],
            [69509, 69509], [69517, 69999],
        ],
        'RP' => [ // Rheinland-Pfalz
            [51598, 51598], [53424, 53579], [53619, 53619], [54000, 55239], [55257, 56999], [57518, 57999], [65558, 65582], [65623, 65626],
            [65629, 65629], [66482, 66537], [66840, 67999], [76726, 76999],
        ],
        'BW' => [ // Baden-Württemberg
            [64754, 64754], [68000, 68499], [68526, 68622], [68650, 69238], [69240, 69429], [69436, 69469], [69493, 69502], [69514, 69514],
            [70000, 76725], [77000, 79999], [88000, 88130], [88146, 88148], [88180, 89209], [89448, 89999], [97877, 97877], [97896, 97900],
            [97922, 97999],
        ],
        'BY' => [ // Bayern
            [63701, 63999], [80000, 87999], [88131, 88145], [88149, 88179], [89210, 89447], [90000, 96514], [97000, 97859], [97892, 97892],
            [97901, 97909],
        ],
        'SL' => [[66000, 66459], [66538, 66839]], // Saarland
        'BE' => [[10000, 12528], [12530, 14199]], // Berlin
        'BB' => [ // Brandenburg
            [1937, 1999], [3000, 3999], [4890, 4999], [12529, 12529], [14400, 16999], [17259, 17299], [17326, 17326], [17337, 17337],
            [19307, 19369],
        ],
        'MV' => [[17000, 17258], [17300, 17325], [17327, 17336], [17338, 19272], [19274, 19306], [19370, 19999], [23923, 23999]], // Mecklenburg-Vorpommern
        'SN' => [[1000, 1936], [2000, 2999], [4000, 4599], [4640, 4889], [7908, 7921], [7951, 7954], [7981, 7986], [8000, 9999]], // Sachsen
        'ST' => [[6000, 6555], [6578, 6999], [29410, 29416], [38486, 38489], [38800, 39999]], // Sachsen-Anhalt
        'TH' => [ // Thüringen
            [4600, 4639], [6556, 6577], [7000, 7907], [7922, 7950], [7955, 7980], [7987, 7999], [36404, 36999], [37308, 37359],
            [96515, 96999], [98000, 99999],
        ],
    ];

    /**
     * Prüft, ob eine Postleitzahl für ein bestimmtes Land gültig ist.
     *
     * @param string|null $postalCode Die zu prüfende Postleitzahl.
     * @param string $country Der Ländercode (ISO 3166-1 alpha-2).
     * @return bool True, wenn die Postleitzahl gültig ist.
     */
    public static function isValid(?string $postalCode, string $country = 'DE'): bool {
        if ($postalCode === null || $postalCode === '') {
            return false;
        }

        $country = strtoupper($country);

        if (!isset(self::POSTAL_CODE_FORMATS[$country])) {
            self::logWarning("Keine Postleitzahl-Validierung für Land: {$country}");
            // Fallback: Mindestens 3 alphanumerische Zeichen
            return preg_match('/^[A-Z0-9]{3,10}$/iD', $postalCode) === 1;
        }

        $format = self::POSTAL_CODE_FORMATS[$country];

        return preg_match($format['pattern'], $postalCode) === 1;
    }

    /**
     * Prüft, ob eine deutsche Postleitzahl gültig ist.
     *
     * @param string|null $postalCode Die zu prüfende Postleitzahl.
     * @return bool True, wenn die Postleitzahl gültig ist.
     */
    public static function isGermanPostalCode(?string $postalCode): bool {
        return self::isValid($postalCode, 'DE');
    }

    /**
     * Normalisiert eine Postleitzahl (entfernt Leerzeichen, konvertiert zu Großbuchstaben).
     *
     * @param string $postalCode Die zu normalisierende Postleitzahl.
     * @param string $country Der Ländercode.
     * @return string Die normalisierte Postleitzahl.
     */
    public static function normalize(string $postalCode, string $country = 'DE'): string {
        $postalCode = trim($postalCode);
        $country = strtoupper($country);

        // Länderspezifische Normalisierung
        return match ($country) {
            'NL', 'GB', 'IE', 'CA' => strtoupper($postalCode), // Buchstaben in Großbuchstaben
            'PL' => preg_replace('/[^0-9]/', '', $postalCode) !== null
                ? substr_replace(preg_replace('/[^0-9]/', '', $postalCode), '-', 2, 0)
                : $postalCode, // 12-345 Format
            default => $postalCode,
        };
    }

    /**
     * Formatiert eine Postleitzahl im länderspezifischen Format.
     *
     * @param string $postalCode Die zu formatierende Postleitzahl.
     * @param string $country Der Ländercode.
     * @return string Die formatierte Postleitzahl.
     */
    public static function format(string $postalCode, string $country = 'DE'): string {
        $country = strtoupper($country);

        // Entferne alle Leerzeichen für die Neuformatierung
        $clean = preg_replace('/\s+/', '', $postalCode) ?? '';

        return match ($country) {
            'NL' => strlen($clean) === 6
                ? strtoupper(substr($clean, 0, 4) . ' ' . substr($clean, 4))
                : strtoupper($postalCode),
            'SE' => strlen($clean) === 5
                ? substr($clean, 0, 3) . ' ' . substr($clean, 3)
                : $postalCode,
            'CZ' => strlen($clean) === 5
                ? substr($clean, 0, 3) . ' ' . substr($clean, 3)
                : $postalCode,
            'PL' => strlen($clean) === 5
                ? substr($clean, 0, 2) . '-' . substr($clean, 2)
                : $postalCode,
            'GB' => self::formatUKPostalCode($postalCode),
            default => $postalCode,
        };
    }

    /**
     * Ermittelt das Bundesland anhand einer deutschen Postleitzahl.
     *
     * Näherung: PLZ-Gebiete folgen den Landesgrenzen nicht überall. Reicht eine
     * PLZ in zwei Länder (z. B. 22145 Hamburg/Schleswig-Holstein), nennt die Methode
     * nur eines; für Rechtsfolgen je Land zählt der amtliche Gemeindeschlüssel.
     *
     * @param string $postalCode Die deutsche Postleitzahl.
     * @return string|null Das Bundesland-Kürzel oder null bei ungültiger oder nicht zugeordneter PLZ.
     */
    public static function getGermanState(string $postalCode): ?string {
        if (!self::isGermanPostalCode($postalCode)) {
            return null;
        }

        $plz = (int) $postalCode;

        foreach (self::GERMAN_PLZ_REGIONS as $state => $ranges) {
            foreach ($ranges as $range) {
                if ($plz >= $range[0] && $plz <= $range[1]) {
                    return $state;
                }
            }
        }

        return null;
    }

    /**
     * Gibt alle unterstützten Länder zurück.
     *
     * @return array<string> Liste der unterstützten Ländercodes.
     */
    public static function getSupportedCountries(): array {
        return array_keys(self::POSTAL_CODE_FORMATS);
    }

    /**
     * Gibt das erwartete Format für ein Land zurück.
     *
     * @param string $country Der Ländercode.
     * @return string|null Die Formatbeschreibung oder null.
     */
    public static function getExpectedFormat(string $country): ?string {
        $country = strtoupper($country);

        if (!isset(self::POSTAL_CODE_FORMATS[$country])) {
            return null;
        }

        return self::POSTAL_CODE_FORMATS[$country]['format'];
    }

    /**
     * Prüft, ob eine Postleitzahl zu einem bestimmten Land passt.
     *
     * @param string $postalCode Die Postleitzahl.
     * @param CountryCode $country Das Land.
     * @return bool True, wenn die PLZ zum Land passt.
     */
    public static function matchesCountry(string $postalCode, CountryCode $country): bool {
        return self::isValid($postalCode, $country->value);
    }

    // ========================================
    // Private Methoden
    // ========================================

    /**
     * Formatiert eine UK-Postleitzahl.
     *
     * @param string $postalCode Die Postleitzahl.
     * @return string Die formatierte Postleitzahl.
     */
    private static function formatUKPostalCode(string $postalCode): string {
        $postalCode = strtoupper(preg_replace('/\s+/', '', $postalCode) ?? '');
        $length = strlen($postalCode);

        if ($length < 5 || $length > 7) {
            return $postalCode;
        }

        // Die letzten 3 Zeichen sind immer der Inward Code
        $outward = substr($postalCode, 0, -3);
        $inward = substr($postalCode, -3);

        return $outward . ' ' . $inward;
    }
}
