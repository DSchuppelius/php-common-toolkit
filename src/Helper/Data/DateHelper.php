<?php
/*
 * Created on   : Tue Apr 02 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DateHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\{CountryCode, DateTimeFormat, Month};
use CommonToolkit\Enums\Weekday;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use Throwable;

class DateHelper {
    use ErrorLog;

    /**
     * Antwort von {@see detectDateTimeFormat()} für einen lesbaren Zeitpunkt, dessen
     * Schreibweise keines der geprüften Formate wiedergibt ("2026-07-01T08:00:00Z",
     * Sekundenbruchteile, Zonenkürzel). Kein date()-Format: format('strtotime')
     * deutet jeden Buchstaben als Platzhalter.
     */
    public const FORMAT_STRTOTIME = 'strtotime';

    /** Formate, die {@see isValidDate()} ohne eigene Liste annimmt. */
    private const DATE_FORMATS = ['Y-m-d', 'Ymd', 'd.m.Y', 'd.m.y', 'd-m-Y', 'd/m/Y', 'dmY', 'd-m-y', 'd/m/y', 'dmy'];

    /**
     * Überprüft, ob ein DateTime-Objekt ohne Fehler erstellt wurde.
     *
     * @param DateTime|false $date Das zu überprüfende Datum.
     * @return bool True, wenn das Datum gültig ist, andernfalls false.
     *
     * @phpstan-assert-if-true DateTime $date
     */
    private static function isCleanDateParse(DateTime|false $date): bool {
        $errors = DateTime::getLastErrors();
        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }

    /**
     * Liest den Wert streng im Format; false bei Überlauf ("31.02.2024") und bei einem Jahr mit
     * weniger als vier Stellen, das PHP für "Y" annimmt ("01.02.24" wäre das Jahr 24). Ein Datum
     * ohne Uhrzeit beginnt um 00:00 statt zur Uhrzeit des Aufrufs.
     */
    private static function strictFromFormat(string $format, string $value): DateTimeImmutable|false {
        $date = DateTime::createFromFormat('!' . $format, $value);
        if (!self::isCleanDateParse($date) || (str_contains($format, 'Y') && !str_contains($value, $date->format('Y')))) {
            return false;
        }

        return DateTimeImmutable::createFromMutable($date);
    }

    /**
     * Erzeugt ein DateTimeImmutable aus einem KONTROLLIERTEN Format/Wert, bei dem
     * ein Parsefehler ausgeschlossen ist (z.B. selbst formatierte Datumsstrings).
     * Ohne Uhrzeit im Format gilt 00:00 statt der Uhrzeit des Aufrufs.
     * Wirft im theoretischen Fehlerfall, statt DateTimeImmutable|false zu liefern.
     *
     * @throws InvalidArgumentException
     */
    private static function immutableFromFormat(string $format, string $datetime): DateTimeImmutable {
        $result = DateTimeImmutable::createFromFormat('!' . $format, $datetime);
        if ($result === false) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Datum konnte nicht erzeugt werden: '$datetime' (Format '$format')");
        }
        return $result;
    }

    /**
     * Gibt den letzten Tag eines Monats zurück.
     *
     * @param int $year Das Jahr.
     * @param int $month Der Monat (1-12).
     * @return int Der letzte Tag des Monats oder 0 bei Fehler.
     */
    public static function getLastDay(int $year, int $month): int {
        try {
            $date = new DateTime("$year-$month-01");
            $date->modify('last day of this month');
            return (int) $date->format('d');
        } catch (Throwable $e) {
            return self::logErrorAndReturn(0, "Fehler in Datumsberechnung für $month/$year: " . $e->getMessage());
        }
    }

    /**
     * Klemmt einen überlaufenden Kalendertag in einem getrennt formatierten
     * Datums-String auf den letzten gültigen Tag des Monats.
     *
     * Beispiele: "30.02.2023" -> "28.02.2023", "31.04.2024" -> "30.04.2024",
     * "29.02.2023" -> "28.02.2023", "2023-02-30" -> "2023-02-28".
     *
     * Fängt reale Bank-/Export-Fehler ab, bei denen ein ungültiger Tag sonst
     * still auf den Folgemonat überläuft (DateTime::createFromFormat / strtotime
     * normalisieren "30.02." klammheimlich zu "02.03."). Erkannt werden deutsche
     * Reihenfolge (TT.MM.JJJJ mit Trenner '.', '-' oder '/') und ISO-Reihenfolge
     * (JJJJ-MM-TT, führende 4-stellige Zahl). Kompakte Formate ohne Trennzeichen
     * sowie unbekannte/ungültige Eingaben werden unverändert zurückgegeben.
     * Bereits gültige Daten bleiben unangetastet (idempotent).
     *
     * @param string $date Datums-String, ggf. mit angehängter Uhrzeit.
     * @return string Datums-String mit auf den Monatsletzten geklemmtem Tag.
     */
    public static function clampDayToMonth(string $date): string {
        if (!preg_match('/^(\d{1,4})([.\-\/])(\d{1,2})\2(\d{1,4})(.*)$/', trim($date), $m)) {
            return $date;
        }

        [, $first, $sep, $middle, $last, $rest] = $m;
        $month = (int) $middle;
        if ($month < 1 || $month > 12) {
            return $date;
        }

        // Führende 4-stellige Zahl => ISO-Reihenfolge (JJJJ-MM-TT), sonst TT.MM.JJJJ.
        $isoOrder = strlen($first) === 4;
        $day = (int) ($isoOrder ? $last : $first);
        $year = (int) ($isoOrder ? $first : $last);
        if ($day < 1) {
            return $date;
        }
        if ($year < 100) {
            $year = self::expandYear($year);
        }

        $lastDay = self::getLastDay($year, $month);
        if ($lastDay < 1 || $day <= $lastDay) {
            return $date; // gültiger Tag => unverändert
        }

        // Original-Feldbreite des Tages beibehalten (z.B. "30" -> "28", "3" -> "…").
        $dayField = $isoOrder ? $last : $first;
        $clamped = str_pad((string) $lastDay, strlen($dayField), '0', STR_PAD_LEFT);

        return $isoOrder
            ? $first . $sep . $middle . $sep . $clamped . $rest
            : $clamped . $sep . $middle . $sep . $last . $rest;
    }

    /**
     * Gibt den n-ten Wochentag eines Monats zurück.
     *
     * @param int $year Das Jahr.
     * @param int $month Der Monat (1-12).
     * @param Weekday $weekday Der gesuchte Wochentag.
     * @param int $n Die n-te Instanz des Wochentags (1 = erster, 2 = zweiter, ...).
     * @param bool $fromEnd Ob vom Ende des Monats gezählt werden soll.
     * @return DateTimeImmutable|null Das Datum des n-ten Wochentags oder null, wenn nicht gefunden.
     */
    public static function getNthWeekdayOfMonth(int $year, int $month, Weekday $weekday, int $n = 1, bool $fromEnd = false): ?DateTimeImmutable {
        $base = new DateTimeImmutable("$year-$month-01");

        if ($fromEnd) {
            $date = $base->modify('last day of this month');
            $count = 0;
            while ((int) $date->format('n') === $month) {
                if ((int) $date->format('w') === $weekday->value) {
                    $count++;
                    if ($count === $n) {
                        return $date;
                    }
                }
                $date = $date->modify('-1 day');
            }
        } else {
            $date = $base;
            $count = 0;
            while ((int) $date->format('n') === $month) {
                if ((int) $date->format('w') === $weekday->value) {
                    $count++;
                    if ($count === $n) {
                        return $date;
                    }
                }
                $date = $date->modify('+1 day');
            }
        }

        return self::logWarningAndReturn(null, "Kein {$n}. Wochentag ({$weekday->name}) im Monat $month/$year gefunden");
    }

    /**
     * Überprüft, ob ein Datum gültig ist.
     *
     * Neben Ziffern sind nur die üblichen Trenner erlaubt; Text um ein Datum herum
     * ("RE-2024-0115") macht den Wert ungültig.
     *
     * @param string $value Der zu überprüfende Datumswert.
     * @param DateTimeFormat|null $format Das erkannte Datumsformat (optional).
     * @param DateTimeFormat $preferredFormat Bevorzugtes Format (DE oder US).
     * @return bool True, wenn der Wert ein gültiges Datum ist, andernfalls false.
     */
    public static function isDate(string $value, ?DateTimeFormat &$format = null, DateTimeFormat $preferredFormat = DateTimeFormat::DE): bool {
        if (self::parseRfc3339($value) !== null) {
            $format = DateTimeFormat::ISO;
            return true;
        }

        $len = strlen($value);
        if ($len < 6 || $len > 19) {
            return false;
        }

        // ISO ohne oder mit Uhrzeit
        $cleaned = preg_replace('#[^0-9]#', '', $value) ?? '';
        $formatMap = [
            8 => ['Ymd', DateTimeFormat::ISO],
            12 => ['YmdHi', DateTimeFormat::ISO],
            14 => ['YmdHis', DateTimeFormat::ISO],
        ];
        if (isset($formatMap[strlen($cleaned)]) && preg_match('#^[\d.:/T -]+$#D', $value) === 1) {
            [$fmt, $fmtType] = $formatMap[strlen($cleaned)];
            if (self::isCleanDateParse(DateTime::createFromFormat($fmt, $cleaned))) {
                $format = $fmtType;
                return true;
            }
        }

        // Trennzeichen-basierte Formate
        $sepNormalized = str_replace(['.', '/'], '-', $value);
        if (preg_match('#^(\d{1,2})-(\d{1,2})-(\d{2,4})(.*)?$#', $sepNormalized, $m)) {
            $a = (int) $m[1];
            $b = (int) $m[2];
            $hasTime = str_contains($value, ':');
            // "Y" läse "26" als Jahr 0026; zweistellige Jahre brauchen "y", dreistellige sind kein Datum.
            $year = self::yearFormatChar($m[3]);
            if ($year === null) {
                $format = null;
                return false;
            }

            // Entscheide Format nach Zahlenlogik
            $isAmbiguous = $a <= 12 && $b <= 12;
            $detected = null;

            if ($a > 12) {
                $detected = 'd-m-' . $year;
                $format = DateTimeFormat::DE;
            } elseif ($b > 12) {
                $detected = 'm-d-' . $year;
                $format = DateTimeFormat::US;
            } elseif ($isAmbiguous) {
                // Fallback auf preferredFormat
                $format = $preferredFormat;
                $detected = ($preferredFormat === DateTimeFormat::US ? 'm-d-' : 'd-m-') . $year;
            }

            // Zeit prüfen
            if ($hasTime) {
                $detected .= substr_count($m[4] ?? '', ':') === 2 ? ' H:i:s' : ' H:i';
            }

            if ($detected && self::isCleanDateParse(DateTime::createFromFormat($detected, $sepNormalized))) {
                return true;
            }
        }
        $format = null;
        return false;
    }

    /**
     * Überprüft, ob ein Datum gültig ist.
     *
     * @param string $value Der zu überprüfende Datumswert.
     * @param list<string> $acceptedFormats Eine Liste akzeptierter Formate.
     * @return bool True, wenn das Datum gültig ist, andernfalls false.
     */
    public static function isValidDate(string $value, array $acceptedFormats = self::DATE_FORMATS): bool {
        return self::getValidDateFormat($value, $acceptedFormats) !== null;
    }

    /**
     * Gibt das erste gültige Datumsformat zurück, das dem gegebenen Wert entspricht. Ein
     * zweistelliges Jahr trifft nur Formate mit "y", nicht mit "Y".
     *
     * @param string $value Der zu überprüfende Datumswert.
     * @param list<string> $acceptedFormats Eine Liste akzeptierter Formate.
     * @return string|null Das erste gültige Format oder null, wenn keines gefunden wurde.
     */
    public static function getValidDateFormat(string $value, array $acceptedFormats = self::DATE_FORMATS): ?string {
        foreach ($acceptedFormats as $format) {
            if (self::strictFromFormat($format, $value) !== false) {
                return $format;
            }
        }

        return null;
    }

    /**
     * Erweitert ein Kurzdatum mit zweistelliger Jahreszahl zu einem vollständigen Datum.
     *
     * Unterstützt verschiedene Formate wie "1.1.26", "01.01.26", "01/01/26".
     * Verwendet ein dynamisches 50-Jahres-Fenster basierend auf dem aktuellen Jahr.
     * Daten mit bereits vierstelliger Jahreszahl werden normalisiert zurückgegeben.
     *
     * @param string $date Das Datum (mit zwei- oder vierstelliger Jahreszahl).
     * @return string Das Datum mit vierstelliger Jahreszahl im selben Format.
     * @throws InvalidArgumentException Wenn das Datum nicht erkannt werden kann.
     *
     * @see expandYear() Für die Jahres-Konvertierungslogik.
     */
    public static function expandShortYear(string $date): string {
        $date = trim($date);

        // Trennzeichen erkennen
        $separator = null;
        foreach (['.', '/', '-'] as $sep) {
            if (str_contains($date, $sep)) {
                $separator = $sep;
                break;
            }
        }

        // Kompaktes Format ohne Trennzeichen (6 oder 8 Ziffern)
        if ($separator === null && preg_match('/^\d{6,8}$/', $date)) {
            if (strlen($date) === 8) {
                return $date; // YYYYMMDD oder DDMMYYYY - bereits vollständig
            }
            // 6 Ziffern: DDMMYY
            if (preg_match('/^(\d{2})(\d{2})(\d{2})$/', $date, $m)) {
                $year = self::expandYear((int) $m[3]);
                return sprintf('%02d%02d%04d', (int) $m[1], (int) $m[2], $year);
            }
        }

        if ($separator === null) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Kein erkennbares Datumsformat: $date");
        }

        // Mit Trennzeichen: In Teile zerlegen
        $parts = explode($separator, $date);
        if (count($parts) !== 3) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Ungültiges Datumsformat: $date");
        }

        [$a, $b, $c] = array_map('intval', $parts);

        // Vierstellig am Ende (DE/US: TT.MM.JJJJ oder MM/DD/YYYY)
        if (strlen($parts[2]) === 4) {
            return sprintf('%02d%s%02d%s%04d', $a, $separator, $b, $separator, $c);
        }

        // Vierstellig am Anfang (ISO: JJJJ-MM-TT)
        if (strlen($parts[0]) === 4) {
            return sprintf('%04d%s%02d%s%02d', $a, $separator, $b, $separator, $c);
        }

        // Zweistellig: Expandieren
        // Jahr am Ende (DE/US Format) - häufigster Fall
        if (strlen($parts[2]) === 2) {
            $year = self::expandYear($c);
            return sprintf('%02d%s%02d%s%04d', $a, $separator, $b, $separator, $year);
        }

        // Jahr am Anfang (kurzes ISO: JJ-MM-TT) - selten, nur wenn > 31
        if (strlen($parts[0]) === 2 && $a > 31) {
            $year = self::expandYear($a);
            return sprintf('%04d%s%02d%s%02d', $year, $separator, $b, $separator, $c);
        }

        self::logErrorAndThrow(InvalidArgumentException::class, "Kein erkennbares Datumsformat: $date");
    }

    /**
     * Konvertiert eine zweistellige Jahreszahl in eine vierstellige.
     *
     * Verwendet ein dynamisches 50-Jahres-Fenster basierend auf dem aktuellen Jahr.
     * Das Ergebnis liegt immer im Bereich [aktuellesJahr - 50, aktuellesJahr + 49].
     *
     * Beispiel bei aktuellem Jahr 2026:
     * - 26 -> 2026, 75 -> 2075, 76 -> 1976, 99 -> 1999
     *
     * @param int $shortYear Die zweistellige Jahreszahl (0-99).
     * @return int Die vierstellige Jahreszahl.
     */
    public static function expandYear(int $shortYear): int {
        if ($shortYear < 0 || $shortYear > 99) {
            return $shortYear; // Bereits vierstellig oder ungültig
        }

        $currentYear = (int) date('Y');
        $currentCentury = (int) floor($currentYear / 100) * 100;
        $currentTwoDigit = $currentYear % 100;

        // Pivot = aktuelle zweistellige Jahreszahl + 50 (mod 100)
        $pivot = ($currentTwoDigit + 50) % 100;

        if ($pivot > $currentTwoDigit) {
            // Kein Überlauf: Jahre < pivot -> aktuelles Jahrhundert, >= pivot -> vorheriges
            return $shortYear < $pivot ? $currentCentury + $shortYear : ($currentCentury - 100) + $shortYear;
        } else {
            // Überlauf (z.B. 2076): Jahre >= pivot UND < 100 -> aktuelles, < pivot -> nächstes Jahrhundert
            return $shortYear >= $pivot ? $currentCentury + $shortYear : ($currentCentury + 100) + $shortYear;
        }
    }

    /**
     * Konvertiert ein Datum in das Format 'dd.mm.yyyy'. Zweistellige Jahre löst {@see expandYear()} auf.
     *
     * @param string $date Das Datum, das konvertiert werden soll.
     * @return string Das konvertierte Datum im Format 'dd.mm.yyyy'.
     * @throws InvalidArgumentException Wenn das Datum nicht im erwarteten Format vorliegt.
     */
    public static function fixDate(string $date): string {
        if (preg_match('/^([0-9]{1,2})\.([0-9]{1,2})\.([0-9]{4}|[0-9]{2})(?![0-9])/', $date, $matches)) {
            return sprintf('%02d.%02d.%04d', $matches[1], $matches[2], strlen($matches[3]) === 2 ? self::expandYear((int) $matches[3]) : (int) $matches[3]);
        }

        self::logErrorAndThrow(InvalidArgumentException::class, "Ungültiges Datumsformat: $date");
    }

    /**
     * Konvertiert einen Datumsstring in ein DateTimeImmutable-Objekt.
     *
     * Zweistellige Jahre deutet es wie {@see parseDateTime()} (00-69 -> 20xx,
     * 70-99 -> 19xx) und immer am Ende ("03.02.26", "03/02/26", "03-02-26",
     * "030226"); bis 2.26.0 ergaben sie das Jahr 0026. Ein- und dreistellige
     * Jahre sind kein Datum. Das Ergebnis steht auf 00:00 Uhr.
     *
     * @param string $dateString Der Datumsstring, der konvertiert werden soll.
     * @return DateTimeImmutable|null Das konvertierte DateTimeImmutable-Objekt oder null bei ungültigem Format.
     */
    public static function parseFlexible(string $dateString): ?DateTimeImmutable {
        if (preg_match('#^\d{1,2}([./-])\d{1,2}\1(\d{1,3})$#', $dateString, $parts) === 1) {
            $format = self::yearFormatChar($parts[2]) === null ? null : self::getValidDateFormat($dateString, ['d' . $parts[1] . 'm' . $parts[1] . 'y']);
        } elseif (preg_match('/^\d{6}$/', $dateString) === 1) {
            $format = self::getValidDateFormat($dateString, ['dmy']);
        } else {
            $format = self::getValidDateFormat($dateString);
        }
        if ($format !== null) {
            $date = self::strictFromFormat($format, $dateString);
            if ($date !== false) {
                return $date;
            }
        }

        return self::logWarningAndReturn(null, "Kein gültiges Format gefunden für: $dateString");
    }

    /**
     * Parst ein Datum mit englischem Monatsnamen (abgekürzt oder voll).
     *
     * Deckt Schreibweisen wie "30 JUN 2025", "1 June 2025", "15-Dec-2024" ab
     * (case-insensitiv). Diese textuellen Monatsformate kennt {@see parseFlexible()}
     * bewusst nicht; gedacht für Bank-/Statement-Exporte mit englischen
     * Monatskürzeln (z.B. JPMorgan). Tag-/Monatsüberläufe ("32 JUN 2025") und
     * unbekannte Monate werden als ungültig verworfen (null).
     *
     * @param string $value Datumsstring mit englischem Monatsnamen.
     * @return DateTimeImmutable|null Geparstes Datum oder null bei ungültigem Wert.
     */
    public static function parseEnglishMonthDate(string $value): ?DateTimeImmutable {
        $value = trim($value);
        foreach (['!d M Y', '!d-M-Y', '!d F Y', '!d-F-Y'] as $format) {
            $date = DateTime::createFromFormat($format, $value);
            if (self::isCleanDateParse($date)) {
                /** @var DateTime $date */
                return DateTimeImmutable::createFromMutable($date);
            }
        }

        return null;
    }

    /**
     * Gibt das aktuelle Datum und die Uhrzeit zurück.
     *
     * @return DateTimeImmutable Das aktuelle Datum und die Uhrzeit.
     */
    public static function getCurrentDateTime(): DateTimeImmutable {
        return new DateTimeImmutable;
    }

    /**
     * Gibt das aktuelle Datum und die Uhrzeit im angegebenen Format zurück.
     *
     * @param string $format Das Format, in dem das Datum und die Uhrzeit zurückgegeben werden sollen.
     * @return string Das aktuelle Datum und die Uhrzeit im angegebenen Format.
     */
    public static function nowFormatted(string $format = 'Y-m-d H:i:s'): string {
        return self::getCurrentDateTime()->format($format);
    }

    /**
     * Fügt eine bestimmte Anzahl von Tagen zu einem Datum hinzu.
     *
     * @param DateTime|DateTimeImmutable $date Das Datum, zu dem Tage hinzugefügt werden sollen.
     * @param int $days Die Anzahl der Tage, die hinzugefügt werden sollen.
     * @return DateTime|DateTimeImmutable Das neue Datum nach der Addition.
     */
    public static function addDays(DateTime|DateTimeImmutable $date, int $days): DateTime|DateTimeImmutable {
        return $date->add(new DateInterval("P{$days}D"));
    }

    /**
     * Subtrahiert eine bestimmte Anzahl von Tagen von einem Datum.
     *
     * @param DateTime|DateTimeImmutable $date Das Datum, von dem Tage subtrahiert werden sollen.
     * @param int $days Die Anzahl der Tage, die subtrahiert werden sollen.
     * @return DateTime|DateTimeImmutable Das neue Datum nach der Subtraktion.
     */
    public static function subtractDays(DateTime|DateTimeImmutable $date, int $days): DateTime|DateTimeImmutable {
        return $date->sub(new DateInterval("P{$days}D"));
    }

    /**
     * Überprüft, ob ein Datum auf ein Wochenende fällt (Samstag oder Sonntag).
     *
     * @param DateTimeInterface $date Das zu überprüfende Datum.
     * @return bool True, wenn das Datum auf ein Wochenende fällt, andernfalls false.
     */
    public static function isWeekend(DateTimeInterface $date): bool {
        return in_array((int) $date->format('w'), [0, 6], true);
    }

    /**
     * Überprüft, ob ein Jahr ein Schaltjahr ist.
     *
     * @param int $year Das Jahr, das überprüft werden soll.
     * @return bool True, wenn es ein Schaltjahr ist, andernfalls false.
     */
    public static function isLeapYear(int $year): bool {
        return (bool) date('L', (int) mktime(0, 0, 0, 1, 1, $year));
    }

    /**
     * Gibt den Wochentag für ein gegebenes Datum zurück.
     *
     * @param DateTimeInterface $date Das Datum, dessen Wochentag abgerufen werden soll.
     * @return string Der Name des Wochentags (z.B. "Montag").
     */
    public static function getDayOfWeek(DateTimeInterface $date): string {
        return $date->format('l');
    }

    /**
     * Berechnet die Differenz in Tagen zwischen zwei Datumsangaben.
     *
     * @param DateTimeInterface $start Das Startdatum.
     * @param DateTimeInterface $end Das Enddatum.
     * @return int Die Differenz in Tagen.
     */
    public static function diffInDays(DateTimeInterface $start, DateTimeInterface $end): int {
        return $start->diff($end)->days;
    }

    /**
     * Überprüft, ob ein Datum in der Zukunft liegt.
     *
     * @param DateTimeInterface $date Das zu überprüfende Datum.
     * @return bool True, wenn das Datum in der Zukunft liegt, andernfalls false.
     */
    public static function isFuture(DateTimeInterface $date): bool {
        return $date > new DateTimeImmutable;
    }

    /**
     * Überprüft, ob ein Datum in der Vergangenheit liegt.
     *
     * @param DateTimeInterface $date Das zu überprüfende Datum.
     * @return bool True, wenn das Datum in der Vergangenheit liegt, andernfalls false.
     */
    public static function isPast(DateTimeInterface $date): bool {
        return $date < new DateTimeImmutable;
    }

    /**
     * Überprüft, ob ein Datum heute ist.
     *
     * @param DateTimeInterface $date Das zu überprüfende Datum.
     * @return bool True, wenn das Datum heute ist, andernfalls false.
     */
    public static function isToday(DateTimeInterface $date): bool {
        return $date->format('Y-m-d') === (new DateTimeImmutable)->format('Y-m-d');
    }

    /**
     * Konvertiert ein Datum im deutschen Format (DD.MM.YYYY) in das ISO-Format (YYYY-MM-DD).
     *
     * @param string $value Das Datum im deutschen Format.
     * @return string|false Das Datum im ISO-Format oder false bei ungültigem Datum.
     */
    public static function germanToIso(string $value): string|false {
        if (!self::isDate($value, $detectedFormat) || $detectedFormat !== DateTimeFormat::DE) {
            return self::logErrorAndReturn(false, "Ungültiges DE-Datum: $value");
        }
        return self::formatDate($value, DateTimeFormat::ISO, DateTimeFormat::DE) ?? false;
    }

    /**
     * Konvertiert ein Datum im ISO-Format (YYYY-MM-DD) in das deutsche Format (DD.MM.YYYY).
     *
     * @param string|null $value Das Datum im ISO-Format.
     * @param bool $withTime Ob die Zeit im Ergebnis enthalten sein soll.
     * @return string|false Das Datum im deutschen Format oder false bei ungültigem Datum.
     */
    public static function isoToGerman(?string $value, bool $withTime = false): string|false {
        if ($value === null || in_array($value, ['0000-00-00', '1970-01-01', '00:00:00'], true)) {
            return false;
        } elseif (!self::isDate($value, $detectedFormat) || $detectedFormat !== DateTimeFormat::ISO) {
            return self::logErrorAndReturn(false, "Ungültiges ISO-Datum: $value");
        }

        return self::formatDate($value, DateTimeFormat::DE, DateTimeFormat::ISO, $withTime) ?? false;
    }

    /**
     * Konvertiert eine Excel-/Spreadsheet-Seriennummer in ein DateTimeImmutable.
     *
     * Reine Datumsmathematik ohne PhpSpreadsheet-Abhängigkeit: Das 1900-System
     * nutzt die Basis 1899-12-30 (gleicht den fiktiven 29.02.1900 — Lotus-1-2-3-Bug,
     * Serial 60 — für alle Daten ab dem 01.03.1900 aus). Serials < 60 liegen vor dem
     * fiktiven Schalttag und erhalten einen Tag Aufschlag (Serial 1 = 01.01.1900,
     * Serial 59 = 28.02.1900). Das 1904-System nutzt die Basis 1904-01-01.
     * Nachkommastellen werden als Tageszeit interpretiert.
     *
     * @param int|float $serial Die Excel-Seriennummer.
     * @param bool $use1904System Mac-/1904-Datumssystem statt des Standard-1900-Systems.
     * @return DateTimeImmutable|null Das Datum oder null bei ungültiger Eingabe.
     */
    public static function fromExcelSerial(int|float $serial, bool $use1904System = false): ?DateTimeImmutable {
        if ($serial < 0) {
            return self::logErrorAndReturn(null, "Ungültige Excel-Seriennummer: $serial");
        }

        $days = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);

        // 1900-System: vor dem fiktiven 29.02.1900 (Serial 60) einen Tag addieren.
        if (!$use1904System && $days < 60) {
            $days++;
        }

        $base = $use1904System ? '1904-01-01' : '1899-12-30';

        try {
            // DateInterval statt modify(): dessen Konstruktor wirft auf allen PHP-Versionen
            // bei ungültigem Format, während modify() vor PHP 8.3 stattdessen false liefert.
            // So ist die Konvertierung versionsunabhängig korrekt und der Catch greift überall.
            return (new DateTimeImmutable($base))->add(new DateInterval("P{$days}DT{$seconds}S"));
        } catch (Throwable $e) {
            return self::logErrorAndReturn(null, "Fehler bei Excel-Serial-Konvertierung ($serial): " . $e->getMessage());
        }
    }

    /**
     * Normalisiert einen rohen Spreadsheet-Zellwert (Excel/ODS) zu einem
     * deutschen Datum (TT.MM.JJJJ).
     *
     * setReadDataOnly() verwirft die Zell-Formatierung, sodass Datumsspalten als
     * DateTimeInterface, ISO-String, rohe Excel-Seriennummer oder vorformatierter
     * DE-/Slash-/Dash-String ankommen können. Erkannt werden:
     *  - DateTimeInterface                       -> d.m.Y
     *  - leerer Wert                             -> null
     *  - Excel-Serial (serialMin..serialMax)     -> {@see fromExcelSerial}
     *  - ISO (JJJJ-MM-TT, opt. Zeit)             -> TT.MM.JJJJ
     *  - TT[./-]MM[./-]JJ(JJ) (opt. Zeit)        -> TT.MM.JJJJ
     *  - sonst                                   -> null
     *
     * Zweistellige Jahre werden über das 50-Jahr-Fenster von {@see expandYear}
     * aufgelöst (für aktuelle Bankexporte praktisch immer 20JJ).
     *
     * @param mixed $value Der rohe Zellwert.
     * @param int $serialMin Untere Grenze, ab der eine Zahl als Excel-Serial gilt.
     * @param int $serialMax Obere Grenze für die Excel-Serial-Erkennung.
     * @return string|null Deutsches Datum oder null, wenn nicht als Datum erkennbar.
     */
    public static function excelCellToGerman(mixed $value, int $serialMin = 20000, int $serialMax = 80000): ?string {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d.m.Y');
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        if (is_numeric($str) && (float) $str > $serialMin && (float) $str < $serialMax) {
            return self::fromExcelSerial((float) $str)?->format('d.m.Y');
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m)) {
            return sprintf('%s.%s.%s', $m[3], $m[2], $m[1]);
        }

        if (preg_match('#^(\d{1,2})[.\-/](\d{1,2})[.\-/](\d{2,4})#', $str, $m)) {
            $jahr = strlen($m[3]) === 2 ? self::expandYear((int) $m[3]) : (int) $m[3];
            return sprintf('%02d.%02d.%04d', (int) $m[1], (int) $m[2], $jahr);
        }

        return null;
    }

    /**
     * Formatiert ein Datum in das angegebene Ziel-Format.
     *
     * @param string $value Das Datum, das formatiert werden soll.
     * @param DateTimeFormat $targetFormat Das Ziel-Format (ISO, DE, US, MYSQL_DATETIME, ISO_DATETIME).
     * @param DateTimeFormat $preferredInputFormat Bevorzugtes Eingabeformat (DE oder US).
     * @param bool $withTime Ob die Zeit im Ergebnis enthalten sein soll.
     * @return string|null Das formatierte Datum oder null, wenn ungültig.
     */
    public static function formatDate(string $value, DateTimeFormat $targetFormat, DateTimeFormat $preferredInputFormat = DateTimeFormat::DE, bool $withTime = false): ?string {
        $dateIso = self::normalizeToIso($value, $preferredInputFormat);
        if ($dateIso === null) {
            return null;
        }

        $hasTime = str_contains($dateIso, ':');

        // Sicherstellen, dass ein vollständiger Zeitanteil vorliegt
        $dateTimeString = $hasTime
            ? $dateIso
            : ($withTime ? $dateIso . ' 00:00:00' : $dateIso);

        $dt = DateTime::createFromFormat($hasTime || $withTime ? 'Y-m-d H:i:s' : 'Y-m-d', $dateTimeString);
        if (!$dt) {
            return null;
        }

        return match ($targetFormat) {
            DateTimeFormat::ISO => $dt->format($targetFormat->getPattern()),
            DateTimeFormat::DE => $dt->format($targetFormat->getPattern($withTime)),
            DateTimeFormat::DE_SHORT => $dt->format($targetFormat->getPattern($withTime)),
            DateTimeFormat::US => $dt->format($targetFormat->getPattern($withTime)),
            DateTimeFormat::MYSQL_DATETIME => $dt->format($targetFormat->getPattern()),
            DateTimeFormat::ISO_DATETIME,
            DateTimeFormat::ISO8601 => $dt->format($targetFormat->getPattern()),
        };
    }

    /**
     * RFC-3339-Zeitstempel (ISO 8601 mit `T` und Zone), z. B. aus API-Exporten.
     * Ungültige Kalenderdaten werden abgelehnt statt überzulaufen.
     */
    private static function parseRfc3339(string $value): ?DateTimeImmutable {
        $value = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})$/i', $value, $m) !== 1) {
            return null;
        }

        $date = date_create_immutable($value);
        if ($date === false || $date->format('Y-m-d') !== $m[1] || $date->format('H:i') !== $m[2]) {
            return null;
        }

        return $date;
    }

    /**
     * Normalisiert ein Datum in ISO-Format (YYYY-MM-DD) und gibt es zurück.
     *
     * Mit Uhrzeit kommt `YYYY-MM-DD HH:MM:SS`; RFC-3339-Zeitstempel mit Zone
     * (`2026-02-01T10:00:00Z`, `…+02:00`) kommen als `DATE_ATOM` zurück, die
     * Zone bleibt erhalten. Überläufe wie der 31.02. ergeben null.
     *
     * @param string $value Das Datum, das normalisiert werden soll.
     * @param DateTimeFormat $preferredFormat Bevorzugtes Format (DE oder US).
     * @return string|null Das normalisierte Datum im ISO-Format oder null, wenn ungültig.
     */
    public static function normalizeToIso(string $value, DateTimeFormat $preferredFormat = DateTimeFormat::DE): ?string {
        // RFC-3339-Zeitstempel (API-Exporte) behalten ihre Zone: ohne sie wäre
        // die Uhrzeit mehrdeutig.
        $rfc3339 = self::parseRfc3339($value);
        if ($rfc3339 !== null) {
            return $rfc3339->format(DATE_ATOM);
        }

        $detectedFormat = null;

        if (!self::isDate($value, $detectedFormat, $preferredFormat)) {
            return null;
        }

        // ISO direkt zurückgeben (ggf. mit Zeit)
        $cleaned = preg_replace('#[^0-9]#', '', $value) ?? '';
        if ($detectedFormat === DateTimeFormat::ISO && strlen($cleaned) >= 8) {
            $format = match (strlen($cleaned)) {
                14 => 'YmdHis',
                12 => 'YmdHi',
                8 => 'Ymd',
                default => null
            };

            if ($format !== null) {
                $date = DateTime::createFromFormat($format, $cleaned);
                return $date !== false
                    ? $date->format(strlen($cleaned) > 8 ? 'Y-m-d H:i:s' : 'Y-m-d')
                    : null;
            }
        }

        // DE oder US -> passenden Formatstring bestimmen
        $sepNormalized = str_replace(['.', '/'], '-', $value);
        $colonCount = substr_count($value, ':');
        $hasSeconds = $colonCount === 2;
        $hasTime = $colonCount > 0;

        // Zweistelliges Jahr ("15.06.26") über "y" lesen — "Y" ergäbe das Jahr 0026.
        $year = preg_match('#^\d{1,2}-\d{1,2}-(\d{2,4})#', $sepNormalized, $parts) === 1 ? (self::yearFormatChar($parts[1]) ?? 'Y') : 'Y';
        $time = $hasTime ? ($hasSeconds ? ' H:i:s' : ' H:i') : '';

        $formatString = match ($detectedFormat) {
            DateTimeFormat::DE => 'd-m-' . $year . $time,
            DateTimeFormat::US => 'm-d-' . $year . $time,
            default => 'Y-m-d',
        };

        $date = DateTime::createFromFormat($formatString, $sepNormalized);
        return self::isCleanDateParse($date) ? $date->format($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d') : null;
    }

    /**
     * Fügt einem Datum eine bestimmte Anzahl von Tagen, Monaten und Jahren hinzu.
     *
     * Fehlt der Tag im Zielmonat, gilt dessen letzter (31.01. + 1 Monat = 28./29.02.);
     * weitere Tage zählen von dort. Abgezogene Tage zählen vom ursprünglichen Tag, damit
     * eine Laufzeit wie nach § 188 BGB endet (Beginn 31.03. + 1 Monat - 1 Tag = 30.04.).
     *
     * @param string $date Das Datum im Format 'Y-m-d H:i:s'.
     * @param int $days Die Anzahl der Tage, die hinzugefügt werden sollen.
     * @param int $months Die Anzahl der Monate, die hinzugefügt werden sollen.
     * @param int $years Die Anzahl der Jahre, die hinzugefügt werden sollen.
     * @return string Das neue Datum im gleichen Format wie das Eingabedatum.
     */
    public static function addToDate(string $date, int $days = 0, int $months = 0, int $years = 0): string {
        $timestamp = strtotime($date);
        if ($timestamp === false) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Ungültiges Datum: $date");
        }
        $month = (int) date('m', $timestamp) + $months;
        $year = (int) date('Y', $timestamp) + $years;
        $day = (int) date('d', $timestamp);
        $lastDay = (int) date('t', (int) mktime(0, 0, 0, $month, 1, $year));
        $newDate = date('Y-m-d H:i:s', (int) mktime(
            (int) date('H', $timestamp),
            (int) date('i', $timestamp),
            (int) date('s', $timestamp),
            $month,
            $days > 0 ? min($day, $lastDay) + $days : min($day + $days, $lastDay),
            $year
        ));
        return substr($newDate, 0, strlen($date));
    }

    /**
     * Berechnet die Differenz zwischen zwei Datumsangaben und gibt sie als Array zurück.
     *
     * @param DateTimeInterface $start Das Startdatum.
     * @param DateTimeInterface $end Das Enddatum.
     * @return array<string, int> Differenzen in Jahren, Monaten, Tagen und Gesamtanzahl der Tage.
     */
    public static function diffDetailed(DateTimeInterface $start, DateTimeInterface $end): array {
        $diff = $start->diff($end);
        return [
            'years' => $diff->y,
            'months' => $diff->m,
            'days' => $diff->d,
            'total_days' => $diff->days,
            'weeks' => intdiv($diff->days, 7),
        ];
    }

    /**
     * Überprüft, ob ein Datum zwischen zwei anderen Daten liegt.
     *
     * @param DateTimeInterface $date Das zu überprüfende Datum.
     * @param DateTimeInterface $start Das Startdatum.
     * @param DateTimeInterface $end Das Enddatum.
     * @return bool True, wenn das Datum zwischen den beiden anderen liegt, andernfalls false.
     */
    public static function isBetween(DateTimeInterface $date, DateTimeInterface $start, DateTimeInterface $end): bool {
        return $date >= $start && $date <= $end;
    }

    /**
     * Gibt den Monat für ein gegebenes Datum zurück.
     *
     * @param DateTimeInterface $date Das Datum, dessen Monat abgerufen werden soll.
     * @return Month Der Monat des angegebenen Datums.
     */
    public static function getMonth(DateTimeInterface $date): Month {
        return Month::fromDate($date);
    }

    /**
     * Gibt den Wochentag für ein gegebenes Datum zurück.
     *
     * @param DateTimeInterface $date Das Datum, dessen Wochentag abgerufen werden soll.
     * @return Weekday Der Wochentag des angegebenen Datums.
     */
    public static function getWeekday(DateTimeInterface $date): Weekday {
        return Weekday::fromDate($date);
    }

    /**
     * Gibt den Namen des Monats in der angegebenen Sprache zurück.
     *
     * @param DateTimeInterface $date Das Datum, dessen Monatname abgerufen werden soll.
     * @param string $locale Die Sprache, in der der Monatname zurückgegeben werden soll (Standard: 'de').
     * @return string Der Name des Monats in der angegebenen Sprache.
     */
    public static function getLocalizedMonthName(DateTimeInterface $date, string $locale = 'de'): string {
        return self::getMonth($date)->getName($locale);
    }

    /**
     * Parst einen DateTime-String länder-spezifisch. Überläufe ("2024-02-30") und relative Zusätze
     * ("2024-01-01 +1 week") ergeben null; ein Datum ohne Uhrzeit steht auf 00:00 Uhr.
     *
     * @param string $value Der zu parsende DateTime-String
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @return DateTimeImmutable|null Das geparste Datum oder null wenn nicht erkannt
     */
    public static function parseDateTime(string $value, CountryCode $country = CountryCode::Germany): ?DateTimeImmutable {
        $format = self::detectDateTimeFormat($value, $country);
        if ($format === null) {
            return null;
        }

        if ($format === 'U') {
            $timestamp = (int) $value;
            if (strlen($value) === 13) {
                $timestamp = intval($timestamp / 1000);
            }
            return DateTimeImmutable::createFromFormat('U', (string) $timestamp) ?: null;
        }

        if ($format === self::FORMAT_STRTOTIME) {
            // Derselbe Zeitpunkt wie strtotime(), aber in der Zone des Werts: Über den
            // Unix-Zeitstempel stand er in UTC, "00:30" fiel damit auf den Vortag.
            return new DateTimeImmutable($value);
        }

        return DateTimeImmutable::createFromFormat('!' . $format, $value) ?: null;
    }

    /**
     * Liest ein vollständiges Datum (mit oder ohne Uhrzeit und Zone) in jeder Schreibweise,
     * die PHP eindeutig versteht. Was erst PHP ergänzen müsste, ergibt null: relative
     * Angaben ("now", "+1 year"), reine Uhrzeiten und Überläufe ("2024-02-31").
     *
     * @param string $value Der zu lesende Wert.
     * @param DateTimeZone|null $timezone Zeitzone, wenn der Wert keine nennt (null = Server-Standard).
     */
    public static function parseAbsolute(string $value, ?DateTimeZone $timezone = null): ?DateTimeImmutable {
        $parts = date_parse($value);
        if ($parts['error_count'] > 0 || $parts['warning_count'] > 0 || isset($parts['relative'])
            || $parts['year'] === false || $parts['month'] === false || $parts['day'] === false) {
            return null;
        }

        return new DateTimeImmutable($value, $timezone);
    }

    /**
     * Prüft, ob ein String ein gültiges Datum/Zeit ist. Überläufe ("31.02.2024") sind kein Datum,
     * auch nicht mit vorgegebenem Format.
     *
     * @param string $value Der zu prüfende String
     * @param string|null $format Spezifisches Format oder null für Auto-Detection
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @return bool True wenn gültiges Datum
     */
    public static function isDateTime(string $value, ?string $format = null, CountryCode $country = CountryCode::Germany): bool {
        if ($format) {
            return self::strictFromFormat($format, $value) !== false;
        }

        return self::detectDateTimeFormat($value, $country) !== null;
    }

    /**
     * Erkennt das DateTime-Format eines Strings.
     *
     * @param string $value Der DateTime-String
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @return string|null Das erkannte Format, {@see FORMAT_STRTOTIME} (kein date()-Format!) oder null
     */
    public static function detectDateTimeFormat(string $value, CountryCode $country = CountryCode::Germany): ?string {
        return self::detectFormatInternal($value, $country);
    }

    /**
     * Interne Methode zur Format-Erkennung.
     *
     * @param string $value Der DateTime-String
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @return string|null Das erkannte Format oder null ({@see FORMAT_STRTOTIME} für den strtotime-Fallback)
     */
    /** @var array<string, string|false> Erkannte Formate je Wert und Land (false = kein Datum) */
    private static array $detectedFormats = [];

    /** Obergrenze des Format-Caches; danach wird er geleert (kein LRU noetig) */
    private const DETECTED_FORMATS_LIMIT = 8192;

    /**
     * Gecachte Format-Erkennung: reine Funktion von Wert und Land — der
     * strtotime-Rueckfall ist durch den Vorfilter auf absolute ISO-Daten
     * beschraenkt. CSV-Spalten wiederholen dieselben Datumswerte tausendfach,
     * und jedes Datumsfeld wird zweimal erkannt (Typisierung und Originalformat).
     */
    private static function detectFormatInternal(string $value, CountryCode $country): ?string {
        $key = $country->name . "\0" . $value;
        if (isset(self::$detectedFormats[$key])) {
            return self::$detectedFormats[$key] ?: null;
        }

        $format = self::detectFormatUncached($value, $country);

        if (count(self::$detectedFormats) >= self::DETECTED_FORMATS_LIMIT) {
            self::$detectedFormats = [];
        }
        self::$detectedFormats[$key] = $format ?? false;

        return $format;
    }

    private static function detectFormatUncached(string $value, CountryCode $country): ?string {
        // Unix timestamp prüfen (10 oder 13 Stellen)
        if (ctype_digit($value) && (strlen($value) === 10 || strlen($value) === 13)) {
            $timestamp = (int) $value;
            if ($timestamp > 0 && $timestamp < 2147483647) {
                return 'U';
            }
        }

        // Vorfilter: Jedes unterstuetzte Format beginnt mit einem ein- oder zwei-
        // (d/j, m/n, y) oder vierstelligen (Y) Zahlblock, auf den ein Trennzeichen
        // folgt; die Round-Trip-Pruefung unten laesst ohnehin nur exakt so aufgebaute
        // Werte durch. Reine Ziffernfolgen sind nur als Timestamp (oben) ein Datum,
        // und kein Format erzeugt weniger als sechs Zeichen ("1.1.26"). Alles andere
        // (Texte, Referenzen, Betraege) scheidet hier aus, bevor je Format ein
        // createFromFormat() versucht wird — bei CSV-Importen der Loewenanteil
        // der Feldanalyse. Nullbytes lehnt createFromFormat() mit ValueError ab.
        $length = strlen($value);
        if ($length < 6 || !ctype_digit($value[0]) || ctype_digit($value) || str_contains($value, "\0")) {
            return null;
        }
        $firstBlock = strspn($value, '0123456789');
        if ($firstBlock === 3 || $firstBlock > 4) {
            return null;
        }

        // Alle möglichen Formate sammeln
        $formats = [
            // Standard-Formate (vorsichtig - nur eindeutige Formate)
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:s',
            'Y-m-d\TH:i:sP',
            'Y-m-d',        // ISO Format: YYYY-MM-DD
            'd.m.Y',        // Deutsch: DD.MM.YYYY (sicherer als DD-MM-YYYY)
            'd.m.Y H:i:s',  // Deutsch mit Zeit
            'd.m.Y H:i',    // Deutsch mit Zeit ohne Sekunden (Belegtexte, Exporte)
            'Y-m-d H:i',
            'd.m.y',        // Deutsch 2-stellig: DD.MM.YY
            'd.m.y H:i:s',  // Deutsch 2-stellig mit Zeit
            'd.m.y H:i',
        ];

        // Länder-spezifische Formate hinzufügen
        $countryFormats = $country->getDateTimeFormatGroup()->getFormats();
        $formats = array_merge($formats, $countryFormats);

        // Formate durchprobieren mit Round-Trip-Validierung
        $format = self::matchFormatRoundTrip($formats, $value);
        if ($format !== null) {
            return $format;
        }

        // Tag/Monat ohne Nullfuellung ("3.2.2026", "03.2.2026", "3/2/2026"): dieselben
        // Formate in allen Kombinationen aus d/j und m/n — der exakte Round-Trip bleibt
        // damit erhalten (fuer "03.2.2026" trifft "d.n.Y"), und "31.2.2026" faellt wie
        // "31.02.2026" durch. Nur versucht, wenn der Datumsteil ueberhaupt einen
        // einstelligen Block enthaelt; sonst kostet der Fall nichts.
        $datePart = strpbrk($value, ' T');
        $datePart = $datePart === false ? $value : substr($value, 0, $length - strlen($datePart));
        if (preg_match('/(?<!\d)\d(?!\d)/', $datePart) === 1) {
            $format = self::matchFormatRoundTrip(self::singleDigitVariants($formats), $value);
            if ($format !== null) {
                return $format;
            }
        }

        // Fallback: ISO-Zeitpunkte mit Zone, Sekundenbruchteilen oder AM/PM
        if (self::isAbsoluteIsoDateTime($value) && strtotime($value) !== false) {
            return self::FORMAT_STRTOTIME;
        }

        return null;
    }

    /**
     * Steht der Wert für genau den Zeitpunkt, der da steht? strtotime() nähme hinter dem Datum auch
     * relative Angaben an ("2024-01-01 +1 week") und schöbe Überläufe weiter ("2024-02-30").
     */
    private static function isAbsoluteIsoDateTime(string $value): bool {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?!.*(?<![a-z])(?:now|today|noon|midnight|ago|back|front)(?![a-z]))/is', $value, $m) !== 1) {
            return false;
        }

        $parsed = date_parse($value);

        return $parsed['error_count'] === 0
            && !isset($parsed['relative'])
            && [$parsed['year'], $parsed['month'], $parsed['day']] === [(int) $m[1], (int) $m[2], (int) $m[3]]
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && (int) $parsed['hour'] < 24
            && (int) $parsed['second'] < 60;
    }

    /**
     * Liefert das erste Format, das den Wert parst UND exakt rück-formatiert (Round-Trip).
     * Der Round-Trip verhindert z.B., dass d.m.Y für "29.12.15" matched (ergibt "29.12.0015")
     * oder "31.02.2026" per Überlauf zum 3. März wird.
     *
     * @param array<string> $formats Formate in Prioritätsreihenfolge
     */
    private static function matchFormatRoundTrip(array $formats, string $value): ?string {
        foreach ($formats as $fmt) {
            $date = DateTimeImmutable::createFromFormat($fmt, $value);
            if ($date !== false && $date->format($fmt) === $value) {
                return $fmt;
            }
        }

        return null;
    }

    /**
     * Bildet zu Formaten mit Tag (d) und/oder Monat (m) alle Varianten ohne Nullfüllung
     * (j bzw. n) — jede Kombination, damit auch gemischt gefüllte Werte ("03.2.2026")
     * ein exakt reproduzierendes Format finden. Formate ohne d/m entfallen.
     *
     * @param array<string> $formats
     * @return list<string> Varianten in der Reihenfolge der Ausgangsformate (ohne Duplikate)
     */
    private static function singleDigitVariants(array $formats): array {
        $variants = [];
        foreach ($formats as $fmt) {
            foreach (['d', 'j'] as $day) {
                foreach (['m', 'n'] as $month) {
                    $variant = strtr($fmt, ['d' => $day, 'm' => $month]);
                    if ($variant !== $fmt) {
                        $variants[$variant] = true;
                    }
                }
            }
        }

        return array_keys($variants);
    }

    /**
     * Konvertiert ein Land zu einem bevorzugten DateTimeFormat.
     * Nutzt die Verbindung zwischen CountryCode, DateTimeFormatGroup und DateTimeFormat.
     *
     * @param CountryCode $country Das Land
     * @return DateTimeFormat Das bevorzugte Format für dieses Land
     */
    public static function getPreferredFormatForCountry(CountryCode $country): DateTimeFormat {
        return DateTimeFormat::fromFormatGroup($country->getDateTimeFormatGroup());
    }

    /**
     * Parst einen DateTime-String mit automatischer Länder-spezifischer Format-Erkennung.
     * Diese Methode demonstriert die elegante Verbindung der drei Enums.
     *
     * @param string $value Der DateTime-String
     * @param CountryCode $country Das Land für Formatpräferenz
     * @return DateTimeImmutable|null Das geparste Datum
     */
    public static function parseWithCountryPreference(string $value, CountryCode $country): ?DateTimeImmutable {
        // Zuerst mit länder-spezifischen Formaten versuchen
        $parsed = self::parseDateTime($value, $country);

        if ($parsed !== null) {
            return $parsed;
        }

        // Fallback: Mit bevorzugtem Format des Landes versuchen
        $preferredFormat = self::getPreferredFormatForCountry($country);
        $pattern = $preferredFormat->getPattern();

        return self::strictFromFormat($pattern, $value) ?: null;
    }

    /**
     * Berechnet das Alter basierend auf einem Geburtsdatum.
     *
     * @param DateTimeInterface $birthDate Das Geburtsdatum.
     * @param DateTimeInterface|null $referenceDate Referenzdatum (Standard: heute).
     * @return int Das Alter in Jahren.
     */
    public static function getAge(DateTimeInterface $birthDate, ?DateTimeInterface $referenceDate = null): int {
        $referenceDate = $referenceDate ?? new DateTimeImmutable;
        $diff = $referenceDate->diff($birthDate);
        return $diff->y;
    }

    /**
     * Gibt das Quartal eines Datums zurück (1-4).
     *
     * @param DateTimeInterface $date Das Datum.
     * @return int Das Quartal (1-4).
     */
    public static function getQuarter(DateTimeInterface $date): int {
        $month = (int) $date->format('n');
        return (int) ceil($month / 3);
    }

    /**
     * Gibt den ersten Tag des Monats zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der erste Tag des Monats.
     */
    public static function startOfMonth(DateTimeInterface $date): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface($date)->modify('first day of this month')->setTime(0, 0);
    }

    /**
     * Gibt den letzten Tag des Monats zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der letzte Tag des Monats.
     */
    public static function endOfMonth(DateTimeInterface $date): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface($date)->modify('last day of this month')->setTime(23, 59, 59);
    }

    /**
     * Gibt den ersten Tag der Woche zurück (Montag).
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der erste Tag der Woche (Montag).
     */
    public static function startOfWeek(DateTimeInterface $date): DateTimeImmutable {
        $dayOfWeek = (int) $date->format('N'); // 1 = Montag, 7 = Sonntag
        $diff = $dayOfWeek - 1;

        $start = DateTimeImmutable::createFromInterface($date);
        return $start->modify("-{$diff} days")->setTime(0, 0, 0);
    }

    /**
     * Gibt den letzten Tag der Woche zurück (Sonntag).
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der letzte Tag der Woche (Sonntag).
     */
    public static function endOfWeek(DateTimeInterface $date): DateTimeImmutable {
        $dayOfWeek = (int) $date->format('N'); // 1 = Montag, 7 = Sonntag
        $diff = 7 - $dayOfWeek;

        $end = DateTimeImmutable::createFromInterface($date);
        return $end->modify("+{$diff} days")->setTime(23, 59, 59);
    }

    /**
     * Gibt den ersten Tag des Jahres zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der erste Tag des Jahres.
     */
    public static function startOfYear(DateTimeInterface $date): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface($date)->setDate((int) $date->format('Y'), 1, 1)->setTime(0, 0);
    }

    /**
     * Gibt den letzten Tag des Jahres zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der letzte Tag des Jahres.
     */
    public static function endOfYear(DateTimeInterface $date): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface($date)->setDate((int) $date->format('Y'), 12, 31)->setTime(23, 59, 59);
    }

    /**
     * Gibt den ersten Tag des Quartals zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der erste Tag des Quartals.
     */
    public static function startOfQuarter(DateTimeInterface $date): DateTimeImmutable {
        $quarter = self::getQuarter($date);
        $month = ($quarter - 1) * 3 + 1;
        return DateTimeImmutable::createFromInterface($date)->setDate((int) $date->format('Y'), $month, 1)->setTime(0, 0);
    }

    /**
     * Gibt den letzten Tag des Quartals zurück.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return DateTimeImmutable Der letzte Tag des Quartals.
     */
    public static function endOfQuarter(DateTimeInterface $date): DateTimeImmutable {
        $quarter = self::getQuarter($date);
        $month = $quarter * 3;
        $lastDay = self::getLastDay((int) $date->format('Y'), $month);
        return DateTimeImmutable::createFromInterface($date)->setDate((int) $date->format('Y'), $month, $lastDay)->setTime(23, 59, 59);
    }

    /**
     * Berechnet die Anzahl der Arbeitstage zwischen zwei Daten.
     * Wochenenden werden ausgeschlossen, Feiertage optional.
     *
     * @param DateTimeInterface $start Startdatum.
     * @param DateTimeInterface $end Enddatum.
     * @param array<array-key, DateTimeInterface|string> $holidays Array von Feiertagen (DateTimeInterface oder 'Y-m-d' Strings).
     * @return int Anzahl der Arbeitstage.
     */
    public static function getWorkingDays(DateTimeInterface $start, DateTimeInterface $end, array $holidays = []): int {
        // Sicherstellen, dass start <= end
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        // Feiertage in ein Set von 'Y-m-d' Strings konvertieren
        $holidaySet = [];
        foreach ($holidays as $holiday) {
            if ($holiday instanceof DateTimeInterface) {
                $holidaySet[$holiday->format('Y-m-d')] = true;
            } else {
                $holidaySet[$holiday] = true;
            }
        }

        $workingDays = 0;
        $current = DateTimeImmutable::createFromInterface($start);
        $endDate = DateTimeImmutable::createFromInterface($end);

        while ($current <= $endDate) {
            $dayOfWeek = (int) $current->format('N');
            $dateStr = $current->format('Y-m-d');

            // Wochenende (6 = Samstag, 7 = Sonntag) oder Feiertag überspringen
            if ($dayOfWeek < 6 && !isset($holidaySet[$dateStr])) {
                $workingDays++;
            }

            $current = $current->modify('+1 day');
        }

        return $workingDays;
    }

    /**
     * Berechnet das Osterdatum für ein gegebenes Jahr (Gregorianischer Kalender).
     * Algorithmus nach Gauss/Lichtenberg.
     *
     * @param int $year Das Jahr.
     * @return DateTimeImmutable Das Osterdatum.
     */
    public static function getEasterDate(int $year): DateTimeImmutable {
        $a = $year % 19;
        $b = (int) floor($year / 100);
        $c = $year % 100;
        $d = (int) floor($b / 4);
        $e = $b % 4;
        $f = (int) floor(($b + 8) / 25);
        $g = (int) floor(($b - $f + 1) / 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = (int) floor($c / 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = (int) floor(($a + 11 * $h + 22 * $l) / 451);
        $month = (int) floor(($h + $l - 7 * $m + 114) / 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return self::immutableFromFormat('Y-m-d', "$year-$month-$day");
    }

    /**
     * Gibt die beweglichen Feiertage für ein Jahr zurück (Deutschland).
     * Basiert auf dem Osterdatum. Fronleichnam ist nur in einem Teil der Länder
     * gesetzlicher Feiertag und fehlt deshalb in {@see getGermanHolidays()}.
     *
     * @param int $year Das Jahr.
     * @return array<string, DateTimeImmutable> Feiertage mit Namen als Schlüssel.
     */
    public static function getGermanMovableHolidays(int $year): array {
        $easter = self::getEasterDate($year);

        return [
            'Karfreitag' => $easter->modify('-2 days'),
            'Ostersonntag' => $easter,
            'Ostermontag' => $easter->modify('+1 day'),
            'Christi Himmelfahrt' => $easter->modify('+39 days'),
            'Pfingstsonntag' => $easter->modify('+49 days'),
            'Pfingstmontag' => $easter->modify('+50 days'),
            'Fronleichnam' => $easter->modify('+60 days'),
        ];
    }

    /**
     * Gibt die festen Feiertage für ein Jahr zurück (Deutschland, bundesweit).
     *
     * @param int $year Das Jahr.
     * @return array<string, DateTimeImmutable> Feiertage mit Namen als Schlüssel.
     */
    public static function getGermanFixedHolidays(int $year): array {
        return [
            'Neujahr' => self::immutableFromFormat('Y-m-d', "$year-01-01"),
            'Tag der Arbeit' => self::immutableFromFormat('Y-m-d', "$year-05-01"),
            'Tag der Deutschen Einheit' => self::immutableFromFormat('Y-m-d', "$year-10-03"),
            'Erster Weihnachtstag' => self::immutableFromFormat('Y-m-d', "$year-12-25"),
            'Zweiter Weihnachtstag' => self::immutableFromFormat('Y-m-d', "$year-12-26"),
        ];
    }

    /**
     * Gibt alle bundesweiten deutschen Feiertage für ein Jahr zurück.
     *
     * @param int $year Das Jahr.
     * @return array<string, DateTimeImmutable> Feiertage mit Namen als Schlüssel.
     */
    public static function getGermanHolidays(int $year): array {
        $holidays = array_merge(
            self::getGermanFixedHolidays($year),
            self::getGermanMovableHolidays($year)
        );
        unset($holidays['Fronleichnam']);

        return $holidays;
    }

    /**
     * Prüft ob ein Datum ein bundesweiter deutscher Feiertag ist.
     *
     * @param DateTimeInterface $date Das zu prüfende Datum.
     * @return bool True wenn es ein Feiertag ist.
     */
    public static function isGermanHoliday(DateTimeInterface $date): bool {
        $year = (int) $date->format('Y');
        $holidays = self::getGermanHolidays($year);

        $dateStr = $date->format('Y-m-d');
        foreach ($holidays as $holiday) {
            if ($holiday->format('Y-m-d') === $dateStr) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gibt die Kalenderwoche eines Datums zurück (ISO 8601).
     *
     * @param DateTimeInterface $date Das Datum.
     * @return int Die Kalenderwoche (1-53).
     */
    public static function getWeekNumber(DateTimeInterface $date): int {
        return (int) $date->format('W');
    }

    /**
     * Gibt das Jahr der Kalenderwoche zurück (ISO 8601).
     * Kann sich am Jahresanfang/Ende vom Kalenderjahr unterscheiden.
     *
     * @param DateTimeInterface $date Das Datum.
     * @return int Das Jahr der Kalenderwoche.
     */
    public static function getWeekYear(DateTimeInterface $date): int {
        return (int) $date->format('o');
    }

    /**
     * Gibt den Tag des Jahres zurück (1-366).
     *
     * @param DateTimeInterface $date Das Datum.
     * @return int Der Tag des Jahres.
     */
    public static function getDayOfYear(DateTimeInterface $date): int {
        return (int) $date->format('z') + 1;
    }

    /**
     * Berechnet die Anzahl der Tage im Jahr.
     *
     * @param int $year Das Jahr.
     * @return int Anzahl der Tage (365 oder 366).
     */
    public static function getDaysInYear(int $year): int {
        return self::isLeapYear($year) ? 366 : 365;
    }

    /**
     * Addiert Arbeitstage zu einem Datum.
     *
     * @param DateTimeInterface $date Das Startdatum.
     * @param int $workingDays Anzahl der Arbeitstage.
     * @param array<array-key, DateTimeInterface|string> $holidays Array von Feiertagen.
     * @return DateTimeImmutable Das Enddatum.
     */
    public static function addWorkingDays(DateTimeInterface $date, int $workingDays, array $holidays = []): DateTimeImmutable {
        $current = DateTimeImmutable::createFromInterface($date);
        $direction = $workingDays >= 0 ? '+1 day' : '-1 day';
        $workingDays = abs($workingDays);

        // Feiertage in ein Set konvertieren
        $holidaySet = [];
        foreach ($holidays as $holiday) {
            if ($holiday instanceof DateTimeInterface) {
                $holidaySet[$holiday->format('Y-m-d')] = true;
            } else {
                $holidaySet[$holiday] = true;
            }
        }

        $addedDays = 0;
        while ($addedDays < $workingDays) {
            $current = $current->modify($direction);
            $dayOfWeek = (int) $current->format('N');
            $dateStr = $current->format('Y-m-d');

            if ($dayOfWeek < 6 && !isset($holidaySet[$dateStr])) {
                $addedDays++;
            }
        }

        return $current;
    }

    /**
     * Prüft ob ein Datum ein Arbeitstag ist.
     *
     * @param DateTimeInterface $date Das zu prüfende Datum.
     * @param array<array-key, DateTimeInterface|string> $holidays Array von Feiertagen.
     * @return bool True wenn es ein Arbeitstag ist.
     */
    public static function isWorkingDay(DateTimeInterface $date, array $holidays = []): bool {
        // Wochenende prüfen
        if (self::isWeekend($date)) {
            return false;
        }

        // Feiertage prüfen
        $dateStr = $date->format('Y-m-d');
        foreach ($holidays as $holiday) {
            $holidayStr = $holiday instanceof DateTimeInterface
                ? $holiday->format('Y-m-d')
                : $holiday;

            if ($dateStr === $holidayStr) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gibt das Datum des nächsten Arbeitstages zurück.
     *
     * @param DateTimeInterface $date Das Startdatum.
     * @param array<array-key, DateTimeInterface|string> $holidays Array von Feiertagen.
     * @return DateTimeImmutable Der nächste Arbeitstag.
     */
    public static function getNextWorkingDay(DateTimeInterface $date, array $holidays = []): DateTimeImmutable {
        $current = DateTimeImmutable::createFromInterface($date)->modify('+1 day');

        while (!self::isWorkingDay($current, $holidays)) {
            $current = $current->modify('+1 day');
        }

        return $current;
    }

    /**
     * Gibt das Datum des vorherigen Arbeitstages zurück.
     *
     * @param DateTimeInterface $date Das Startdatum.
     * @param array<array-key, DateTimeInterface|string> $holidays Array von Feiertagen.
     * @return DateTimeImmutable Der vorherige Arbeitstag.
     */
    public static function getPreviousWorkingDay(DateTimeInterface $date, array $holidays = []): DateTimeImmutable {
        $current = DateTimeImmutable::createFromInterface($date)->modify('-1 day');

        while (!self::isWorkingDay($current, $holidays)) {
            $current = $current->modify('-1 day');
        }

        return $current;
    }

    /**
     * Berechnet die Differenz zwischen zwei Daten in verschiedenen Einheiten.
     *
     * @param DateTimeInterface $start Startdatum.
     * @param DateTimeInterface $end Enddatum.
     * @param string $unit Einheit: 'years', 'months', 'weeks', 'days', 'hours', 'minutes', 'seconds'.
     * @return int Volle Einheiten; negativ, wenn das Ende vor dem Start liegt.
     */
    public static function diffIn(DateTimeInterface $start, DateTimeInterface $end, string $unit = 'days'): int {
        $diff = $start->diff($end);
        $totalDays = (int) $diff->format('%r%a');
        $sign = $diff->invert ? -1 : 1;
        $minutes = ($totalDays * 24 * 60) + $sign * ($diff->h * 60 + $diff->i);

        return match ($unit) {
            'years' => $diff->y * $sign,
            'months' => ($diff->y * 12 + $diff->m) * $sign,
            'weeks' => intdiv($totalDays, 7),
            'days' => $totalDays,
            'hours' => $totalDays * 24 + $diff->h * $sign,
            'minutes' => $minutes,
            'seconds' => $minutes * 60 + $diff->s * $sign,
            default => $totalDays,
        };
    }

    /**
     * Zählt die Monate zwischen zwei Kalenderdaten, wenn das Ende INKLUSIV gemeint ist
     * (typisch für Abo-/Laufzeit-/Leistungszeiträume: 01.01.–31.12. = 12 Monate).
     *
     * Regel: Das inklusive Ende wird um einen Tag auf ein exklusives Ende verschoben,
     * dann wird die Differenz in Monaten gebildet und kaufmännisch gerundet
     * (round half up). Volle Monate zählen ganz; verbleibende Tage werden anteilig
     * an der Länge des Monats gemessen, in dem der Rest beginnt (Start + volle Monate).
     * Uhrzeit und Zeitzone werden ignoriert, es zählen nur die Kalenderdaten.
     *
     * Beispiele:
     *   01.01.2025–31.12.2025 -> 12    15.12.2025–14.12.2026 -> 12
     *   01.01.2025–31.01.2025 -> 1     31.01.2025–28.02.2025 -> 1
     *   01.02.2024–29.02.2024 -> 1     (Schaltjahr)
     *   01.01.2025–15.01.2025 -> 0     (15/31 = 0,48 -> abgerundet)
     *   01.01.2025–20.01.2025 -> 1     (20/31 = 0,65 -> aufgerundet)
     *
     * @param DateTimeInterface $from        Beginn (inklusiv).
     * @param DateTimeInterface $toInclusive Ende (inklusiv); darf nicht vor $from liegen.
     * @return int Anzahl der Monate (>= 0).
     * @throws InvalidArgumentException Wenn das Ende vor dem Beginn liegt.
     */
    public static function monthsBetweenInclusive(DateTimeInterface $from, DateTimeInterface $toInclusive): int {
        // Nur die Kalenderdaten zählen: in UTC neu aufbauen, damit weder Uhrzeit noch DST hineinspielen.
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($from->format('Y-m-d'), $utc);
        $end = new DateTimeImmutable($toInclusive->format('Y-m-d'), $utc);

        if ($end < $start) {
            self::logErrorAndThrow(InvalidArgumentException::class, sprintf(
                'Das Ende (%s) darf nicht vor dem Beginn (%s) liegen.',
                $end->format('Y-m-d'),
                $start->format('Y-m-d')
            ));
        }

        $diff = $start->diff($end->modify('+1 day'));
        $fullMonths = $diff->y * 12 + $diff->m;

        if ($diff->d === 0) {
            return $fullMonths;
        }

        // Länge des Monats, in dem die Resttage beginnen (Monatsanfang, damit kein Tagesüberlauf entsteht).
        $daysInMonth = (int) $start->modify('first day of this month')->modify("+{$fullMonths} months")->format('t');

        return (int) round($fullMonths + $diff->d / $daysInMonth);
    }

    /**
     * Erzeugt eine menschenlesbare Darstellung der Zeitdifferenz.
     *
     * @param DateTimeInterface $date Das Datum.
     * @param DateTimeInterface|null $reference Referenzdatum (Standard: jetzt).
     * @param string $locale Sprache ('de' oder 'en', Standard: 'de').
     * @return string Menschenlesbare Differenz (z.B. "vor 2 Stunden").
     */
    public static function humanDiff(DateTimeInterface $date, ?DateTimeInterface $reference = null, string $locale = 'de'): string {
        $reference = $reference ?? new DateTimeImmutable;
        $diff = $reference->diff($date);

        $isPast = $diff->invert === 1;
        $totalSeconds = abs($diff->days * 86400 + $diff->h * 3600 + $diff->i * 60 + $diff->s);

        $translations = [
            'de' => [
                'just_now' => 'gerade eben',
                'seconds' => ['Sekunde', 'Sekunden'],
                'minutes' => ['Minute', 'Minuten'],
                'hours' => ['Stunde', 'Stunden'],
                'days' => ['Tag', 'Tagen'],
                'weeks' => ['Woche', 'Wochen'],
                'months' => ['Monat', 'Monaten'],
                'years' => ['Jahr', 'Jahren'],
                'ago' => 'vor %s',
                'in' => 'in %s',
            ],
            'en' => [
                'just_now' => 'just now',
                'seconds' => ['second', 'seconds'],
                'minutes' => ['minute', 'minutes'],
                'hours' => ['hour', 'hours'],
                'days' => ['day', 'days'],
                'weeks' => ['week', 'weeks'],
                'months' => ['month', 'months'],
                'years' => ['year', 'years'],
                'ago' => '%s ago',
                'in' => 'in %s',
            ],
        ];

        $t = $translations[$locale] ?? $translations['de'];

        if ($totalSeconds < 60) {
            return $t['just_now'];
        }

        $value = 0;
        $unit = '';

        if ($diff->y > 0) {
            $value = $diff->y;
            $unit = $t['years'][$value === 1 ? 0 : 1];
        } elseif ($diff->m > 0) {
            $value = $diff->m;
            $unit = $t['months'][$value === 1 ? 0 : 1];
        } elseif ($diff->d >= 7) {
            $value = (int) floor($diff->d / 7);
            $unit = $t['weeks'][$value === 1 ? 0 : 1];
        } elseif ($diff->d > 0) {
            $value = $diff->d;
            $unit = $t['days'][$value === 1 ? 0 : 1];
        } elseif ($diff->h > 0) {
            $value = $diff->h;
            $unit = $t['hours'][$value === 1 ? 0 : 1];
        } elseif ($diff->i > 0) {
            $value = $diff->i;
            $unit = $t['minutes'][$value === 1 ? 0 : 1];
        }

        $formatted = "$value $unit";
        return sprintf($isPast ? $t['ago'] : $t['in'], $formatted);
    }

    /**
     * Prüft ob ein String ein deutsches Datum im Format DD.MM.YYYY ist.
     *
     * @param string $value Der zu prüfende Wert.
     * @return bool True wenn der Wert ein gültiges deutsches Datum ist.
     */
    public static function isGermanDate(string $value): bool {
        return self::isValidDate($value, ['d.m.Y']);
    }

    /**
     * Parst eine Dauer-Kurzform in Minuten: „1h", „1,5h", „30min", „90m",
     * „2std", auch kombiniert („1h 30min", „1h30"). Dezimaltrennzeichen
     * Komma oder Punkt.
     *
     * @param string $value Die zu parsende Kurzform.
     * @return int|null Gesamtminuten (gerundet) oder null, wenn keine Dauer erkennbar ist.
     */
    public static function parseDurationToMinutes(string $value): ?int {
        $value = trim(mb_strtolower($value));
        if ($value === '') {
            return null;
        }

        $minutes = 0.0;
        $found = false;

        // Zahl+Einheit-Paare: 1h / 1,5h / 2std / 30min / 90m — kombinierbar.
        // Kein \b nach der Einheit: in „1h30" folgt eine Ziffer direkt auf „h".
        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(h|std|stunden?|min|m)(?![a-zäöüß])/iu', $value, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $number = (float) str_replace(',', '.', $match[1]);
                $isHours = in_array($match[2], ['h', 'std', 'stunde', 'stunden'], true);
                $minutes += $isHours ? $number * 60 : $number;
                $found = true;
            }
        }

        // Nachgestellte Minuten ohne Einheit („1h30") — nur wenn den Ziffern
        // keine eigene Einheit folgt (sonst zählte „1h 30min" doppelt).
        if (preg_match('/(?:h|std)\s*(\d{1,2})\b(?!\s*(?:[.,]\d|h|std|min|m))/iu', $value, $match) === 1) {
            $minutes += (float) $match[1];
            $found = true;
        }

        return $found ? (int) round($minutes) : null;
    }

    /**
     * Parst eine Uhrzeit-Kurzform: „8h", „8 uhr", „8:30", „08.15", „17:05".
     * Der gesamte Wert muss die Uhrzeit sein (kein Suchen im Fließtext).
     *
     * @param string $value Die zu parsende Kurzform.
     * @return array{0: int, 1: int}|null [Stunde, Minute] oder null bei ungültiger Angabe.
     */
    public static function parseClockTimeShorthand(string $value): ?array {
        $value = trim(mb_strtolower($value));
        if (preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*(?:h|uhr)?$/u', $value, $match) !== 1) {
            return null;
        }

        $hour = (int) $match[1];
        $minute = isset($match[2]) ? (int) $match[2] : 0;
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return [$hour, $minute];
    }

    /**
     * Formatzeichen für die Jahresangabe eines Trennzeichen-Datums: vier
     * Stellen "Y", zwei Stellen "y" (00–69 -> 20xx, 70–99 -> 19xx, wie PHP).
     * Ein- und dreistellige Jahre sind kein Datum.
     */
    private static function yearFormatChar(string $yearDigits): ?string {
        return match (strlen($yearDigits)) {
            4 => 'Y',
            2 => 'y',
            default => null,
        };
    }
}
