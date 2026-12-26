<?php
/*
 * Created on   : Tue Apr 01 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CurrencyHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\CurrencyCode;
use ERRORToolkit\Traits\ErrorLog;
use Locale;
use NumberFormatter;
use RuntimeException;

class CurrencyHelper {
    use ErrorLog;

    /**
     * Überprüft, ob die PHP Intl-Extension verfügbar ist
     *
     * @throws RuntimeException
     */
    private static function ensureNumberFormatterAvailable(): void {
        if (!class_exists(NumberFormatter::class)) {
            self::logErrorAndThrow(RuntimeException::class, "Die PHP Intl-Extension (intl) ist nicht aktiv. NumberFormatter nicht verfügbar.");
        }
    }

    /**
     * Formatiert einen Betrag mit Währung nach aktuellem Gebietsschema
     */
    public static function format(float $amount, CurrencyCode|string $currency = CurrencyCode::Euro, ?string $locale = null): string {
        self::ensureNumberFormatterAvailable();

        $locale ??= Locale::getDefault();
        $currencyCode = $currency instanceof CurrencyCode ? $currency->value : $currency;
        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency($amount, $currencyCode);

        if ($formatted === false) {
            self::logErrorAndThrow(RuntimeException::class, "Fehler bei der Währungsformatierung: " . $formatter->getErrorMessage());
        }

        return $formatted;
    }

    /**
     * Parst einen Betrag nach aktuellem Gebietsschema.
     *
     * Eine genannte Währung muss $currency entsprechen; ohne Angabe gilt $currency.
     *
     * @throws RuntimeException Wenn der Text kein Betrag ist oder eine andere Währung nennt.
     */
    public static function parse(string $input, CurrencyCode|string $currency = CurrencyCode::Euro, ?string $locale = null): float {
        self::ensureNumberFormatterAvailable();

        $locale ??= Locale::getDefault();
        $currencyCode = $currency instanceof CurrencyCode ? $currency->value : $currency;
        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        // ICU erwartet zwischen Zahl und Währung ein geschütztes Leerzeichen.
        $text = str_replace(' ', "\u{A0}", trim($input));
        $parsed = $formatter->parseCurrency($text, $parsedCurrency);

        if ($parsed === false) {
            // Ohne Währungsangabe gilt $currency, sofern der Text sonst nur die Zahl enthält.
            $position = 0;
            $number = (new NumberFormatter($locale, NumberFormatter::DECIMAL))->parse($text, NumberFormatter::TYPE_DOUBLE, $position);
            if (is_float($number) && $position === strlen($text)) {
                return $number;
            }
        }

        if ($parsed === false || $parsedCurrency !== $currencyCode) {
            self::logErrorAndThrow(RuntimeException::class, "Fehler beim Währungsparsing für Eingabe '$input': " . $formatter->getErrorMessage());
        }

        return $parsed;
    }

    /**
     * Rundet einen Betrag auf die angegebene Anzahl von Dezimalstellen.
     *
     * @deprecated Float-basiert und daher unpräzise für Geldbeträge. Für exakte
     *             Rundung {@see \CommonToolkit\Helper\Data\NumberHelper::roundPrecise()}
     *             oder das Value-Object {@see \CommonToolkit\ValueObjects\Money} nutzen.
     */
    public static function round(float $amount, int $precision = 2): float {
        return round($amount, $precision);
    }

    /**
     * Vergleicht zwei Beträge mit einer Toleranz.
     *
     * @deprecated Toleranzvergleich auf float ist für Geld fehleranfällig
     *             (z.B. gälten 12,34 und 12,35 bei tolerance=0.01 als gleich).
     *             Für exakte Gleichheit {@see equalsExact()} oder
     *             {@see \CommonToolkit\ValueObjects\Money::equals()} nutzen.
     */
    public static function equals(float $a, float $b, float $tolerance = 0.01): bool {
        return round(abs($a - $b), 10) <= $tolerance;
    }

    /**
     * Vergleicht zwei Beträge exakt auf einer festen Nachkommastellen-Skala.
     *
     * Präzise (bcmath-basierte) Alternative zu {@see equals()}. Akzeptiert
     * deutsche/US-Formate; beide Werte werden vor dem Vergleich kanonisiert.
     *
     * @param string|int $a     Erster Betrag (Dezimal-String oder Ganzzahl).
     * @param string|int $b     Zweiter Betrag.
     * @param int        $scale Vergleichs-Nachkommastellen (Standard: 2).
     * @return bool True, wenn beide Beträge auf $scale Stellen exakt gleich sind.
     */
    public static function equalsExact(string|int $a, string|int $b, int $scale = 2): bool {
        return bccomp(
            NumberHelper::normalizeDecimalString((string) $a),
            NumberHelper::normalizeDecimalString((string) $b),
            $scale
        ) === 0;
    }

    /**
     * Erkennt das Währungsformat eines Betrags.
     *
     * @param string $input Der zu prüfende Betrag
     * @return string|null 'US', 'DE' oder null wenn kein gültiges Format erkannt wurde
     */
    public static function detectCurrencyFormat(string $input): ?string {
        $format = null;
        self::isCurrency($input, $format);
        return $format;
    }

    /**
     * Überprüft, ob der Betrag im US- oder DE-Format vorliegt.
     *
     * Mehrdeutiges wird gelesen wie in {@see NumberHelper::normalizeDecimalString()}:
     * Ein einzelner Trenner ist das Dezimaltrennzeichen ("1,234" => DE, "1.234" => US),
     * erst ein wiederholter trennt Tausender ("1,234,567" => US).
     */
    public static function isCurrency(string $input, ?string &$format = null): bool {
        if (trim($input) === '') {
            return false;
        }
        $input = trim($input);

        if (preg_match('/\A-?[0-9]+(?:(?:,[0-9]{3})*\.[0-9]+|(?:,[0-9]{3}){2,})?\z/', $input)) {
            $format = 'US';
            return true;
        }

        if (preg_match('/\A-?[0-9]+(?:\.[0-9]{3})*(?:,[0-9]+)?\z/', $input)) {
            $format = 'DE';
            return true;
        }

        if (preg_match("/\A(-|\+)?([0-9\.]+),\d{2}\z/", $input)) {
            $format = 'DE';
            return true;
        }

        $format = null;
        return false;
    }

    /**
     * Betrag mit "," je Tausend und "." vor den Nachkommastellen; Gruppen müssen vollständig sein.
     */
    private const US_AMOUNT = '/\A-?(?:[1-9]\d{0,2}(?:,\d{3})+|\d*)(?:\.\d*)?\z/';

    /** Wie {@see self::US_AMOUNT} mit vertauschten Trennern. */
    private const DE_AMOUNT = '/\A-?(?:[1-9]\d{0,2}(?:\.\d{3})+|\d*)(?:,\d*)?\z/';

    /**
     * Wandelt einen Betrag vom US-Format ins DE-Format um.
     *
     * Der Betrag wird als US-Format gelesen ("1,234" => "1234,00", "0.125" => "0,125").
     * Was dort nicht gültig ist, im DE-Format aber schon, bleibt als solches erhalten
     * ("12,50", "1.234,56").
     */
    public static function usToDe(?string $amount): string {
        if ($amount === null || $amount === '') {
            return '';
        }

        $amount = trim(str_replace([" ", "+", "€"], '', $amount));
        $amount = trim($amount, "'");

        if (!preg_match(self::US_AMOUNT, $amount) && preg_match(self::DE_AMOUNT, $amount)) {
            $amount = str_replace('.', '', $amount);
        } else {
            $amount = str_replace([',', '.'], ['', ','], $amount);
        }

        if (!str_contains($amount, ',')) {
            $amount .= ',00';
        }

        return $amount;
    }

    /**
     * Wandelt einen Betrag vom DE-Format ins US-Format um.
     *
     * Der Betrag wird als DE-Format gelesen ("1.234" => "1234", "0,125" => "0.125").
     * Was dort nicht gültig ist, im US-Format aber schon, bleibt als solches erhalten
     * ("12.50", "1,234.56").
     */
    public static function deToUs(?string $amount): string {
        if ($amount === null || $amount === '') {
            return '';
        }

        $amount = trim(str_replace([" ", "+"], '', $amount));
        $amount = trim($amount, "'");
        $amount = preg_replace("/[A-Z ]/", '', $amount) ?? '';

        if (!preg_match(self::DE_AMOUNT, $amount) && preg_match(self::US_AMOUNT, $amount)) {
            return str_replace(',', '', $amount);
        }

        return str_replace(['.', ','], ['', '.'], $amount);
    }

    /**
     * Negiert einen Betragsstring durch Umschalten des führenden Minuszeichens.
     *
     * @param string $amount Der zu negierende Betrag.
     * @return string Der Betrag mit umgekehrtem Vorzeichen.
     */
    public static function negateAmount(string $amount): string {
        $amount = trim($amount);

        return str_starts_with($amount, '-')
            ? substr($amount, 1)
            : '-' . $amount;
    }

    /**
     * Parst einen US-Betrag, kehrt das Vorzeichen um und gibt ihn im DE-Format zurück.
     *
     * Gedacht für Zahlungsdienstleister-Exporte (Stripe, GoCardless), deren
     * Vorzeichen-Konvention der DATEV-Sicht entgegengesetzt ist. Leere Eingabe gilt
     * als "0" (Ergebnis "-0,00").
     *
     * @param string $amount US-Betrag (z.B. "1,234.56" oder "-1,234.56").
     * @return string DE-Betrag mit umgekehrtem Vorzeichen (z.B. "-1234,56").
     */
    public static function negateUsToDe(string $amount): string {
        $amount = trim($amount);
        if ($amount === '') {
            $amount = '0';
        }

        return str_starts_with($amount, '-')
            ? self::usToDe(substr($amount, 1))
            : self::usToDe('-' . $amount);
    }

    /**
     * Entfernt Währungssymbole und -codes aus einem Betrag.
     *
     * Unterstützt:
     * - Symbole: € $ £ ¥ ₣ ₹ ₽ ₩ ₴ ₪ ₦ ₡ ₿ CHF
     * - Codes: EUR, USD, GBP, JPY, CHF, etc. (3-Buchstaben ISO-Codes)
     * - Unicode-Minuszeichen (–) wird zu normalem Minus (-) konvertiert
     * - Schweizer Tausendertrennzeichen (') wird entfernt
     *
     * @param string|null $amount Der Betrag mit Währungssymbolen
     * @param bool $trim Ob Whitespace getrimmt werden soll (default: true)
     * @return string Der bereinigte Betrag
     */
    public static function stripSymbols(?string $amount, bool $trim = true): string {
        if ($amount === null || $amount === '') {
            return '';
        }

        // Währungssymbole entfernen (mit UTF-8 Support)
        $amount = preg_replace('/[€$£¥₣₹₽₩₴₪₦₡₿]/u', '', $amount) ?? $amount;

        // CHF als Text entfernen (vor dem allgemeinen 3-Buchstaben-Pattern)
        $amount = preg_replace('/\bCHF\b/iu', '', $amount) ?? $amount;

        // 3-Buchstaben ISO-Währungscodes entfernen (EUR, USD, GBP, etc.)
        $amount = preg_replace('/\b[A-Z]{3}\b/u', '', $amount) ?? $amount;

        // Unicode-Minuszeichen (– U+2013, − U+2212) zu normalem Minus (-) konvertieren
        $amount = str_replace(['–', '−'], '-', $amount);

        // Schweizer Tausendertrennzeichen (Apostroph) entfernen
        $amount = str_replace("'", '', $amount);

        return $trim ? trim($amount) : $amount;
    }

    /**
     * Prüft ob ein String ein gültiges deutsches Betragsformat ist.
     *
     * Erkennt Formate wie: -1.234,56, 1234,56, -12,34, 0,00
     *
     * @param string $value Der zu prüfende Wert.
     * @return bool True wenn der Wert ein erkennbares Währungsformat hat.
     */
    public static function isGermanAmount(string $value): bool {
        $cleaned = str_replace(' ', '', $value);
        if ($cleaned === '') {
            return false;
        }

        $format = null;
        return self::isCurrency($cleaned, $format) && $format === 'DE';
    }

    /**
     * Normalisiert einen Betrag: entfernt Währungssymbole und konvertiert ins deutsche Format.
     *
     * Kombiniert stripSymbols() mit Format-Erkennung und Konvertierung.
     *
     * @param string|null $amount Der Eingabebetrag
     * @return string Der normalisierte Betrag im deutschen Format (z.B. "1.234,56" oder "-99,00")
     */
    public static function normalizeAmount(?string $amount): string {
        if ($amount === null || $amount === '') {
            return '';
        }

        $cleaned = self::stripSymbols($amount);

        // Format erkennen und ggf. konvertieren
        $format = self::detectCurrencyFormat($cleaned);

        return match ($format) {
            'US' => self::usToDe($cleaned),
            'DE' => $cleaned,
            default => $cleaned,
        };
    }
}
