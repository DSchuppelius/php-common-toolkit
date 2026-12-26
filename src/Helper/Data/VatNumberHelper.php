<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : VatNumberHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\CountryCode;
use ERRORToolkit\Traits\ErrorLog;

/**
 * Helper-Klasse für die Validierung von Umsatzsteuer-Identifikationsnummern (USt-ID / VAT-ID).
 *
 * Unterstützt Validierung für alle EU-Mitgliedsstaaten sowie einige Drittländer.
 * Implementiert sowohl Format- als auch Prüfsummenvalidierung, wo verfügbar.
 */
class VatNumberHelper {
    use ErrorLog;

    /**
     * Länderspezifische Regex-Muster für USt-ID-Formate.
     * Format: Ländercode => [Länge(n), Regex-Pattern]
     *
     * @var array<string, array{lengths: int[], pattern: string}>
     */
    private const VAT_PATTERNS = [
        // EU-Mitgliedsstaaten
        'AT' => ['lengths' => [9],                          'pattern' => '/^ATU[0-9]{8}$/'],                                    // Österreich
        'BE' => ['lengths' => [10],                         'pattern' => '/^BE[01][0-9]{9}$/'],                                 // Belgien
        'BG' => ['lengths' => [9, 10],                      'pattern' => '/^BG[0-9]{9,10}$/'],                                  // Bulgarien
        'CY' => ['lengths' => [9],                          'pattern' => '/^CY[0-9]{8}[A-Z]$/'],                                // Zypern
        'CZ' => ['lengths' => [8, 9, 10],                   'pattern' => '/^CZ[0-9]{8,10}$/'],                                  // Tschechien
        'DE' => ['lengths' => [9],                          'pattern' => '/^DE[0-9]{9}$/'],                                     // Deutschland
        'DK' => ['lengths' => [8],                          'pattern' => '/^DK[0-9]{8}$/'],                                     // Dänemark
        'EE' => ['lengths' => [9],                          'pattern' => '/^EE[0-9]{9}$/'],                                     // Estland
        'EL' => ['lengths' => [9],                          'pattern' => '/^EL[0-9]{9}$/'],                                     // Griechenland
        'ES' => ['lengths' => [9],                          'pattern' => '/^ES[A-Z0-9][0-9]{7}[A-Z0-9]$/'],                     // Spanien
        'FI' => ['lengths' => [8],                          'pattern' => '/^FI[0-9]{8}$/'],                                     // Finnland
        'FR' => ['lengths' => [11],                         'pattern' => '/^FR[A-Z0-9]{2}[0-9]{9}$/'],                          // Frankreich
        'HR' => ['lengths' => [11],                         'pattern' => '/^HR[0-9]{11}$/'],                                    // Kroatien
        'HU' => ['lengths' => [8],                          'pattern' => '/^HU[0-9]{8}$/'],                                     // Ungarn
        'IE' => ['lengths' => [8, 9],                       'pattern' => '/^IE([0-9]{7}[A-Z]{1,2}|[0-9][A-Z][0-9]{5}[A-Z])$/'], // Irland
        'IT' => ['lengths' => [11],                         'pattern' => '/^IT[0-9]{11}$/'],                                    // Italien
        'LT' => ['lengths' => [9, 12],                      'pattern' => '/^LT([0-9]{9}|[0-9]{12})$/'],                         // Litauen
        'LU' => ['lengths' => [8],                          'pattern' => '/^LU[0-9]{8}$/'],                                     // Luxemburg
        'LV' => ['lengths' => [11],                         'pattern' => '/^LV[0-9]{11}$/'],                                    // Lettland
        'MT' => ['lengths' => [8],                          'pattern' => '/^MT[0-9]{8}$/'],                                     // Malta
        'NL' => ['lengths' => [12],                         'pattern' => '/^NL[0-9]{9}B[0-9]{2}$/'],                            // Niederlande
        'PL' => ['lengths' => [10],                         'pattern' => '/^PL[0-9]{10}$/'],                                    // Polen
        'PT' => ['lengths' => [9],                          'pattern' => '/^PT[0-9]{9}$/'],                                     // Portugal
        'RO' => ['lengths' => [2, 3, 4, 5, 6, 7, 8, 9, 10], 'pattern' => '/^RO[1-9][0-9]{1,9}$/'],                              // Rumänien (CUI ohne führende Null)
        'SE' => ['lengths' => [12],                         'pattern' => '/^SE[0-9]{12}$/'],                                    // Schweden
        'SI' => ['lengths' => [8],                          'pattern' => '/^SI[0-9]{8}$/'],                                     // Slowenien
        'SK' => ['lengths' => [10],                         'pattern' => '/^SK[0-9]{10}$/'],                                    // Slowakei

        // Nordirland (spezielle Regelung nach Brexit)
        'XI' => ['lengths' => [9, 12],                      'pattern' => '/^XI([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})$/'],   // Nordirland

        // Drittländer mit häufiger Verwendung
        'CHE' => ['lengths' => [9],                          'pattern' => '/^CHE[0-9]{9}(MWST|TVA|IVA)$/'],                      // Schweiz
        'GB' => ['lengths' => [9, 12],                      'pattern' => '/^GB([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})$/'],   // UK (historisch)
        'NO' => ['lengths' => [9],                          'pattern' => '/^NO[0-9]{9}MVA$/'],                                  // Norwegen
    ];

    /**
     * Fundstellen für {@see extractVatIds()}: ab jeder Wortgrenze vor zwei
     * Großbuchstaben die Kennung und bis zu acht Gruppen aus Ziffern und
     * Großbuchstaben. Ein Bindestrich trennt nur hinter der reinen Buchstabenkennung.
     */
    private const VAT_WINDOW = '/(?<![\p{L}\p{N}])(?=((?:[A-Z]{2,3}[\h.\-]{1,3}|[A-Z]{2})[A-Z0-9]+(?:[\h.]{1,3}[A-Z0-9]+){0,7}))/u';

    /** Grobe Form einer Kennung ohne Muster: Länderkennung, optional ein Buchstabe, eine Ziffer, 6 bis 14 Zeichen. */
    private const VAT_UNKNOWN_SHAPE = '/^([A-Z]{2})(?=[A-Z0-9]{6,14}$)[A-Z]?[0-9][A-Z0-9]*$/';

    /**
     * Prüft, ob eine USt-ID ein gültiges Format hat.
     *
     * @param string|null $vatId Die zu prüfende USt-ID.
     * @return bool True, wenn das Format gültig ist.
     */
    public static function isVatId(?string $vatId): bool {
        if ($vatId === null || $vatId === '') {
            return false;
        }

        $vatId = self::normalize($vatId);
        $countryCode = self::extractCountryCode($vatId);

        if ($countryCode === null || !isset(self::VAT_PATTERNS[$countryCode])) {
            return false;
        }

        return preg_match(self::VAT_PATTERNS[$countryCode]['pattern'], $vatId) === 1;
    }

    /**
     * Validiert eine USt-ID mit optionaler Prüfsummenvalidierung.
     *
     * Wo der Rechenweg fehlt, prüft auch die strenge Variante nur das Format: eine gültige Nummer
     * abzulehnen kostet den Kunden das Reverse-Charge-Verfahren. Das gilt für Bulgarien, Zypern,
     * Tschechien, Estland, Griechenland, Kroatien, Irland, Litauen, Lettland, Malta, Schweden, die
     * Slowakei, Nordirland, die Schweiz, Großbritannien, Norwegen und französische Nummern mit einem
     * Buchstaben im Schlüssel. Ob eine Nummer vergeben ist, weiß nur die Abfrage bei VIES.
     *
     * @param string|null $vatId Die zu validierende USt-ID.
     * @param bool $strict Bei true wird auch die Prüfsumme validiert (falls verfügbar).
     * @return bool True, wenn die USt-ID gültig ist.
     */
    public static function validateVatId(?string $vatId, bool $strict = false): bool {
        if ($vatId === null || !self::isVatId($vatId)) {
            return false;
        }

        if (!$strict) {
            return true;
        }

        $vatId = self::normalize($vatId);
        $countryCode = self::extractCountryCode($vatId);

        return match ($countryCode) {
            'DE' => self::validateDEVatId($vatId),
            'AT' => self::validateATVatId($vatId),
            'BE' => self::validateBEVatId($vatId),
            'NL' => self::validateNLVatId($vatId),
            'IT' => self::validateITVatId($vatId),
            'FR' => self::validateFRVatId($vatId),
            'ES' => self::validateESVatId($vatId),
            'PL' => self::validatePLVatId($vatId),
            'PT' => self::validatePTVatId($vatId),
            'FI' => self::validateFIVatId($vatId),
            'DK' => self::validateDKVatId($vatId),
            'LU' => self::validateLUVatId($vatId),
            'HU' => self::validateHUVatId($vatId),
            'SI' => self::validateSIVatId($vatId),
            'RO' => self::validateROVatId($vatId),
            default => true, // Keine Prüfsummenvalidierung verfügbar
        };
    }

    /**
     * Normalisiert eine USt-ID (entfernt Leerzeichen, Punkte, Bindestriche, konvertiert zu Großbuchstaben).
     *
     * @param string $vatId Die zu normalisierende USt-ID.
     * @return string Die normalisierte USt-ID.
     */
    public static function normalize(string $vatId): string {
        // Entferne Leerzeichen, Punkte und Bindestriche
        $vatId = preg_replace('/[\s.\-]/', '', $vatId) ?? '';
        // Konvertiere zu Großbuchstaben
        return strtoupper($vatId);
    }

    /**
     * Extrahiert den Ländercode aus einer USt-ID.
     *
     * @param string $vatId Die USt-ID.
     * @return string|null Der Ländercode oder null bei ungültigem Format.
     */
    public static function extractCountryCode(string $vatId): ?string {
        if (strlen($vatId) < 2) {
            return null;
        }

        // Schweiz hat 3-Buchstaben-Präfix
        if (str_starts_with($vatId, 'CHE')) {
            return 'CHE';
        }

        $code = substr($vatId, 0, 2);

        // Prüfe ob gültiger Ländercode
        if (!preg_match('/^[A-Z]{2}$/', $code)) {
            return null;
        }

        return $code;
    }

    /**
     * Extrahiert die Nummer ohne Ländercode.
     *
     * @param string $vatId Die USt-ID.
     * @return string Die Nummer ohne Ländercode.
     */
    public static function extractNumber(string $vatId): string {
        $vatId = self::normalize($vatId);
        $countryCode = self::extractCountryCode($vatId);

        if ($countryCode === null) {
            return $vatId;
        }

        return substr($vatId, strlen($countryCode));
    }

    /**
     * Formatiert eine USt-ID mit Leerzeichen für bessere Lesbarkeit.
     *
     * @param string $vatId Die zu formatierende USt-ID.
     * @return string Die formatierte USt-ID.
     */
    public static function format(string $vatId): string {
        $vatId = self::normalize($vatId);
        $countryCode = self::extractCountryCode($vatId);

        if ($countryCode === null) {
            return $vatId;
        }

        $number = self::extractNumber($vatId);

        return match ($countryCode) {
            'DE' => $countryCode . ' ' . substr($number, 0, 3) . ' ' . substr($number, 3, 3) . ' ' . substr($number, 6),
            'AT' => $countryCode . ' ' . substr($number, 0, 1) . ' ' . substr($number, 1, 4) . ' ' . substr($number, 5),
            default => $countryCode . ' ' . $number,
        };
    }

    /**
     * Gibt das erwartete Ländercode-Muster für einen CountryCode zurück.
     *
     * @param CountryCode $country Das Land.
     * @return string|null Der USt-ID-Ländercode oder null wenn nicht unterstützt.
     */
    public static function getVatPrefix(CountryCode $country): ?string {
        return match ($country) {
            CountryCode::Austria => 'AT',
            CountryCode::Belgium => 'BE',
            CountryCode::Bulgaria => 'BG',
            CountryCode::Croatia => 'HR',
            CountryCode::Cyprus => 'CY',
            CountryCode::Czechia => 'CZ',
            CountryCode::Denmark => 'DK',
            CountryCode::Estonia => 'EE',
            CountryCode::Finland => 'FI',
            CountryCode::France => 'FR',
            CountryCode::Germany => 'DE',
            CountryCode::Greece => 'EL', // Griechenland verwendet EL statt GR
            CountryCode::Hungary => 'HU',
            CountryCode::Ireland => 'IE',
            CountryCode::Italy => 'IT',
            CountryCode::Latvia => 'LV',
            CountryCode::Lithuania => 'LT',
            CountryCode::Luxembourg => 'LU',
            CountryCode::Malta => 'MT',
            CountryCode::Netherlands => 'NL',
            CountryCode::Poland => 'PL',
            CountryCode::Portugal => 'PT',
            CountryCode::Romania => 'RO',
            CountryCode::Slovakia => 'SK',
            CountryCode::Slovenia => 'SI',
            CountryCode::Spain => 'ES',
            CountryCode::Sweden => 'SE',
            CountryCode::Switzerland => 'CHE',
            CountryCode::UnitedKingdomOfGreatBritainAndNorthernIreland => 'GB',
            CountryCode::Norway => 'NO',
            default => null,
        };
    }

    /**
     * Land zu einem USt-ID-Präfix — die Umkehrung von {@see getVatPrefix()}.
     * Präfixe, die kein ISO-3166-Alpha-2 sind (EL, CHE, XI), werden aufgelöst.
     *
     * @param string $prefix Der Präfix (z.B. "EL", "CHE", "DE").
     * @return CountryCode|null Das Land oder null, wenn der Präfix keine USt-ID kennzeichnet.
     */
    public static function getCountryForVatPrefix(string $prefix): ?CountryCode {
        $prefix = strtoupper(trim($prefix));
        if (!isset(self::VAT_PATTERNS[$prefix])) {
            return null;
        }

        return match ($prefix) {
            'EL' => CountryCode::Greece,
            'CHE' => CountryCode::Switzerland,
            'XI' => CountryCode::NorthernIreland,
            'GB' => CountryCode::UnitedKingdomOfGreatBritainAndNorthernIreland,
            default => CountryCode::tryFrom($prefix),
        };
    }

    /**
     * Gibt alle unterstützten Ländercodes zurück.
     *
     * @return array<string> Liste der unterstützten Ländercodes.
     */
    public static function getSupportedCountries(): array {
        return array_keys(self::VAT_PATTERNS);
    }

    /**
     * USt-IdNr. in freiem Text (PDF-, OCR- oder Mailtext), normalisiert, ohne
     * Dubletten, in Reihenfolge des Auftretens.
     *
     * Gesucht wird ab jeder Wortgrenze vor zwei Großbuchstaben, also auch
     * überlappend: Ein Wort davor („RECHNUNG DE…“, „MWST CHE-…“) verschluckt die
     * Nummer nicht. Gruppen dürfen durch Leerzeichen oder Punkte getrennt sein,
     * ein Bindestrich nur hinter der Länderkennung („CHE-123.456.789 MWST“,
     * „DE-123456789“); geht es mit Bindestrich oder Schrägstrich weiter
     * („DE-2026-08150“, „…/01“), ist es eine Beleg- oder Aktennummer. Je Fundstelle
     * zählt die längste Gruppenfolge mit gültigem Format. Eine angehängte Ziffer
     * oder ein Großbuchstabe ohne Trenner macht sie ungültig, ein angehängter
     * Kleinbuchstabe nicht (zusammengeklebter PDF-Text). Die Länderkennung muss
     * groß geschrieben sein.
     *
     * @param bool $strict Zusätzlich die Prüfziffer prüfen ({@see validateVatId()}).
     * @param bool $unknownCountries Auch Kennungen von Ländern ohne Muster im Toolkit
     *                               nach grober Form (Kennung, optional ein Buchstabe, Ziffer,
     *                               6 bis 14 Zeichen) — für schon eingegrenzte Bereiche wie das
     *                               Feld hinter der Beschriftung, nicht für ganze Texte. Dazu zählt
     *                               auch die Schweizer UID ohne MWST/TVA/IVA. Diese Treffer stehen
     *                               hinter den geprüften und ohne Prüfziffer.
     * @return list<string>
     */
    public static function extractVatIds(?string $text, bool $strict = false, bool $unknownCountries = false): array {
        return self::scanVatIds($text, $strict, $unknownCountries, null);
    }

    /**
     * Erste USt-IdNr. im Text wie bei {@see extractVatIds()}; eine geprüfte
     * Kennung geht einer mit unbekanntem Land vor, auch wenn sie später steht.
     */
    public static function extractVatId(?string $text, bool $strict = false, bool $unknownCountries = false): ?string {
        return self::scanVatIds($text, $strict, $unknownCountries, 1)[0] ?? null;
    }

    /** @return list<string> */
    private static function scanVatIds(?string $text, bool $strict, bool $unknownCountries, ?int $limit): array {
        if ($text === null || $text === '') {
            return [];
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        if (preg_match_all(self::VAT_WINDOW, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $known = [];
        $unknown = [];
        foreach ($matches[1] as [$window, $offset]) {
            $after = mb_strcut($text, $offset + strlen($window), 4, 'UTF-8');
            // Geht es mit Bindestrich oder Schrägstrich weiter, ist es eine Beleg- oder Aktennummer.
            if (preg_match('/^[\-\/][A-Z0-9]/', $after) === 1) {
                continue;
            }
            $tokens = preg_split('/[\h.\-]+/u', $window, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            // Ein Großbuchstabe vor Kleinbuchstaben ist der Anfang des nächsten Wortes („…788Amtsgericht“).
            $trimmed = $tokens;
            if (preg_match('/^\p{Ll}/u', $after) === 1 && preg_match('/[A-Z]$/', (string) end($tokens)) === 1) {
                $last = substr((string) array_pop($trimmed), 0, -1);
                if ($last !== '') {
                    $trimmed[] = $last;
                }
            }
            $isKnown = static fn (string $vatId): bool => self::isVatId($vatId);
            $candidate = self::longestPrefix($tokens, $isKnown) ?? ($trimmed !== $tokens ? self::longestPrefix($trimmed, $isKnown) : null);
            if ($candidate !== null) {
                if (!$strict || self::validateVatId($candidate, true)) {
                    $known[$candidate] = true;
                    if ($limit !== null && count($known) >= $limit) {
                        break;
                    }
                }

                continue;
            }
            if ($unknownCountries) {
                $candidate = self::longestPrefix($trimmed, static fn (string $vatId): bool => preg_match(self::VAT_UNKNOWN_SHAPE, $vatId, $shape) === 1 && !isset(self::VAT_PATTERNS[$shape[1]]));
                if ($candidate !== null) {
                    $unknown[$candidate] = true;
                }
            }
        }

        return array_map('strval', array_keys($known + $unknown));
    }

    /**
     * Längste Folge der ersten Gruppen, die `$accepts` annimmt.
     *
     * @param list<string> $tokens
     * @param callable(string): bool $accepts
     */
    private static function longestPrefix(array $tokens, callable $accepts): ?string {
        for ($n = count($tokens); $n >= 1; $n--) {
            $candidate = implode('', array_slice($tokens, 0, $n));
            if ($accepts($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    // ========================================
    // Private Validierungsmethoden
    // ========================================

    /**
     * Validiert deutsche USt-ID mit Prüfziffer (Modulo 11).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateDEVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "DE"

        if (strlen($number) !== 9) {
            return false;
        }

        // Die erste Ziffer darf nicht 0 sein
        if ($number[0] === '0') {
            return false;
        }

        // Modulo 11 Prüfsummenberechnung
        $product = 10;

        for ($i = 0; $i < 8; $i++) {
            $sum = ((int) $number[$i] + $product) % 10;
            if ($sum === 0) {
                $sum = 10;
            }
            $product = (2 * $sum) % 11;
        }

        $checkDigit = 11 - $product;
        if ($checkDigit === 10) {
            $checkDigit = 0;
        }

        return (int) $number[8] === $checkDigit;
    }

    /**
     * Validiert österreichische USt-ID (ATU + 8 Ziffern mit Prüfziffer).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateATVatId(string $vatId): bool {
        $number = substr($vatId, 3); // Entferne "ATU"

        if (strlen($number) !== 8) {
            return false;
        }

        $weights = [1, 2, 1, 2, 1, 2, 1];
        $sum = 0;

        for ($i = 0; $i < 7; $i++) {
            $digit = (int) $number[$i] * $weights[$i];
            $sum += ($digit > 9) ? $digit - 9 : $digit;
        }

        $checkDigit = (10 - (($sum + 4) % 10)) % 10;

        return (int) $number[7] === $checkDigit;
    }

    /**
     * Validiert belgische USt-ID (Modulo 97).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateBEVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "BE"

        if (strlen($number) !== 10) {
            return false;
        }

        $base = (int) substr($number, 0, 8);
        $checkDigits = (int) substr($number, 8, 2);

        return $checkDigits === (97 - ($base % 97));
    }

    /**
     * Validiert niederländische USt-ID. Seit 2020 gelten zwei Rechenwege: Modulo 11 und, für die
     * btw-id der Einzelunternehmen, Modulo 97 (BMF Österreich, UID-Konstruktionsregeln, Stand 11/2020).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateNLVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "NL"

        if (strlen($number) !== 12) {
            return false;
        }

        // Format: 9 Ziffern + B + 2 Ziffern, die nie 00 sind
        if ($number[9] !== 'B' || str_ends_with($number, '00')) {
            return false;
        }

        // Modulo 11 für die ersten 8 Ziffern
        $weights = [9, 8, 7, 6, 5, 4, 3, 2];
        $sum = 0;

        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        // Ein Rest von 10 passt zu keiner Ziffer
        if ((int) $number[8] === $sum % 11) {
            return true;
        }

        // Modulo 97 über die ganze Nummer samt Länderkennung
        return CheckDigitHelper::isValidMod97($vatId);
    }

    /**
     * Validiert italienische USt-ID (Luhn-Algorithmus).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateITVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "IT"

        if (strlen($number) !== 11) {
            return false;
        }

        // Erste 7 Ziffern: Unternehmensidentifikation
        // Ziffern 8-10: Provinzcode oder 888 für Ausländer
        // Letzte Ziffer: Prüfziffer

        $sumOdd = 0;
        $sumEven = 0;

        for ($i = 0; $i < 10; $i++) {
            $digit = (int) $number[$i];
            if ($i % 2 === 0) {
                $sumOdd += $digit;
            } else {
                $doubled = $digit * 2;
                $sumEven += ($doubled > 9) ? $doubled - 9 : $doubled;
            }
        }

        $checkDigit = (10 - (($sumOdd + $sumEven) % 10)) % 10;

        return (int) $number[10] === $checkDigit;
    }

    /**
     * Validiert französische USt-ID (Modulo 97).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateFRVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "FR"

        if (strlen($number) !== 11) {
            return false;
        }

        $key = substr($number, 0, 2);
        $siren = substr($number, 2);

        // Wenn der Key nur Zahlen enthält
        if (ctype_digit($key)) {
            $computed = ((int) $siren * 100 + 12) % 97;
            return (int) $key === $computed;
        }

        // Für Schlüssel mit Buchstaben gibt Frankreich keinen Rechenweg frei (BMF Österreich,
        // UID-Konstruktionsregeln, Stand 11/2020); das Format steht schon fest.
        return true;
    }

    /**
     * Validiert spanische USt-ID (NIF). Aufbau nach Orden EHA/451/2008, Prüfzeichen nach der
     * Beschreibung der Agencia Tributaria vom Mai 2008: Körperschaften des öffentlichen Rechts (P, Q, S),
     * Religionsgemeinschaften (R) und ausländische Rechtsträger (N, W) tragen einen Buchstaben, die
     * natürlichen Personen alle denselben Rechenweg (Modulo 23).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateESVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "ES"

        if (strlen($number) !== 9) {
            return false;
        }

        $firstChar = $number[0];
        $lastChar = $number[8];

        // Juristische Personen (CIF)
        if (preg_match('/[ABCDEFGHJNPQRSUVW]/', $firstChar)) {
            $digits = substr($number, 1, 7);
            $sumOdd = 0;
            $sumEven = 0;

            for ($i = 0; $i < 7; $i++) {
                $digit = (int) $digits[$i];
                if ($i % 2 === 0) {
                    $doubled = $digit * 2;
                    $sumOdd += (int) ($doubled / 10) + ($doubled % 10);
                } else {
                    $sumEven += $digit;
                }
            }

            $control = (10 - (($sumOdd + $sumEven) % 10)) % 10;
            $controlLetter = 'JABCDEFGHI'[$control];

            if (preg_match('/[PQRSW]/', $firstChar)) {
                return $lastChar === $controlLetter;
            } elseif (preg_match('/[ABEH]/', $firstChar)) {
                return $lastChar === (string) $control;
            } else {
                return $lastChar === (string) $control || $lastChar === $controlLetter;
            }
        }

        // Natürliche Personen: DNI (acht Ziffern), NIE (X, Y, Z stehen für 0, 1, 2) oder K, L, M davor
        if (preg_match('/^[0-9XYZKLM]$/', $firstChar) === 1) {
            $base = (int) (strtr($firstChar, ['X' => '0', 'Y' => '1', 'Z' => '2', 'K' => '', 'L' => '', 'M' => '']) . substr($number, 1, 7));

            return $lastChar === 'TRWAGMYFPDXBNJZSQVHLCKE'[$base % 23];
        }

        return true;
    }

    /**
     * Validiert polnische USt-ID (NIP).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validatePLVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "PL"

        if (strlen($number) !== 10) {
            return false;
        }

        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        $checkDigit = $sum % 11;
        if ($checkDigit === 10) {
            return false; // Ungültige Prüfziffer
        }

        return (int) $number[9] === $checkDigit;
    }

    /**
     * Validiert portugiesische USt-ID (NIF).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validatePTVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "PT"

        if (strlen($number) !== 9) {
            return false;
        }

        $weights = [9, 8, 7, 6, 5, 4, 3, 2];
        $sum = 0;

        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        $checkDigit = 11 - ($sum % 11);
        if ($checkDigit >= 10) {
            $checkDigit = 0;
        }

        return (int) $number[8] === $checkDigit;
    }

    /**
     * Validiert finnische USt-ID (Y-tunnus).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateFIVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "FI"

        if (strlen($number) !== 8) {
            return false;
        }

        $weights = [7, 9, 10, 5, 8, 4, 2];
        $sum = 0;

        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        $checkDigit = 11 - ($sum % 11);
        if ($checkDigit === 11) {
            $checkDigit = 0;
        } elseif ($checkDigit === 10) {
            return false;
        }

        return (int) $number[7] === $checkDigit;
    }

    /**
     * Validiert dänische USt-ID (CVR-nummer).
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateDKVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "DK"

        if (strlen($number) !== 8) {
            return false;
        }

        $weights = [2, 7, 6, 5, 4, 3, 2, 1];
        $sum = 0;

        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        return $sum % 11 === 0;
    }

    /**
     * Validiert luxemburgische USt-ID.
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateLUVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "LU"

        if (strlen($number) !== 8) {
            return false;
        }

        $base = (int) substr($number, 0, 6);
        $checkDigits = (int) substr($number, 6, 2);

        return $checkDigits === ($base % 89);
    }

    /**
     * Validiert ungarische USt-ID.
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateHUVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "HU"

        if (strlen($number) !== 8) {
            return false;
        }

        $weights = [9, 7, 3, 1, 9, 7, 3];
        $sum = 0;

        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        return (int) $number[7] === $checkDigit;
    }

    /**
     * Rumänien: CUI/CIF mit 2 bis 10 Ziffern, die letzte ist die Prüfziffer.
     * Rumpf links mit Nullen auf 9 Stellen auffüllen, mit 7,5,3,2,1,7,5,3,2
     * gewichten, Summe * 10 mod 11; Rest 10 ergibt 0. Die Länge allein lässt
     * schon "RO12" zu (2 Ziffern sind ein gültiges Format) — erst die Prüfziffer
     * trennt (RO19 ja, RO12 nein).
     */
    private static function validateROVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "RO"
        $length = strlen($number);
        if ($length < 2 || $length > 10 || !ctype_digit($number)) {
            return false;
        }

        $body = str_pad(substr($number, 0, -1), 9, '0', STR_PAD_LEFT);
        $weights = [7, 5, 3, 2, 1, 7, 5, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $body[$i] * $weights[$i];
        }

        return (int) $number[$length - 1] === ($sum * 10 % 11) % 10;
    }

    /**
     * Validiert slowenische USt-ID.
     *
     * @param string $vatId Die normalisierte USt-ID.
     * @return bool True wenn gültig.
     */
    private static function validateSIVatId(string $vatId): bool {
        $number = substr($vatId, 2); // Entferne "SI"

        if (strlen($number) !== 8) {
            return false;
        }

        $weights = [8, 7, 6, 5, 4, 3, 2];
        $sum = 0;

        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $number[$i] * $weights[$i];
        }

        $checkDigit = 11 - ($sum % 11);
        if ($checkDigit === 10) {
            $checkDigit = 0;
        } elseif ($checkDigit === 11) {
            return false;
        }

        return (int) $number[7] === $checkDigit;
    }
}
