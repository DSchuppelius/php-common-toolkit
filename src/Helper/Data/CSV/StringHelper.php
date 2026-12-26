<?php
/*
 * Created on   : Tue Apr 01 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StringHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data\CSV;

use CommonToolkit\Contracts\Interfaces\CSV\{FieldInterface, LineInterface};
use CommonToolkit\Entities\CSV\DataLine;
use CommonToolkit\Enums\Common\CSV\QuotingStyle;
use CommonToolkit\Helper\Data\{StringHelper as BaseStringHelper, Validator};
use Generator;
use RuntimeException;
use Throwable;

/**
 * CSV-Zeichenkettenhilfen: Trennzeichen-Erkennung, logische Zeilen, Zerlegen
 * und Kodieren von Zeilen.
 *
 * Zerlegt wird eine Zeile immer von EINEM Tokenizer, {@see parseLineToFields()}
 * (rohe Felder, Round-Trip-Form). Die übrigen Einstiege dekodieren nur anders:
 * {@see parseLineToValues()} gibt jedes rohe Feld durch {@see decodeField()}
 * (RFC 4180), {@see extractFields()} liefert die Werte des Feldmodells
 * ({@see DataLine::fromString()} über denselben Tokenizer; "" bleibt "",
 * ungequoteter Leerraum getrimmt, gemischt gewrappte Zeilen abgelehnt).
 *
 * Bewusst eigene, tolerantere Zähler: {@see countOutsideEnclosure()} für die
 * Trennzeichen-Erkennung und {@see endsInsideQuotedField()} für logische
 * Zeilen (jedes gängige Trennzeichen beginnt ein Feld) - sie dürfen an
 * Zeilen nicht scheitern, die der Tokenizer ablehnt.
 */
final class StringHelper extends BaseStringHelper {
    /** Standard-Kandidaten für die Trennzeichen-Erkennung (Reihenfolge = Tie-Priorität). */
    public const DEFAULT_DELIMITERS = [';', ',', "\t", '|'];

    /**
     * Standard-Präfixe des Formel-Injektions-Guards (CWE-1236, OWASP):
     * Tabellenprogramme werten eine Zelle als Formel, wenn sie mit einem
     * dieser Zeichen beginnt. Über die Parameter von
     * {@see neutralizeFormulaInjection()} überschreibbar.
     */
    public const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Erkennt das Spaltentrennzeichen eines CSV-Inhalts (string-basiert) anhand der
     * häufigsten Vorkommen pro Zeile.
     *
     * Zentrale Implementierung für alle string-basierten Delimiter-Erkennungen
     * (vgl. dateibasiert {@see \CommonToolkit\Helper\FileSystem\FileTypes\CsvFile::detectDelimiter()}).
     *
     * @param string   $content         CSV-Inhalt (eine oder mehrere Zeilen)
     * @param string[] $candidates      Kandidaten-Trennzeichen; Array-Reihenfolge entscheidet bei Gleichstand
     * @param int      $sampleLines     Anzahl der zu prüfenden Kopfzeilen (<=0 = alle)
     * @param string   $default         Rückgabe, wenn kein Kandidat die Schwelle erreicht ('' = "kein Treffer")
     * @param bool     $requirePerLine  Verlangt mindestens ein Vorkommen pro geprüfter Zeile (statt insgesamt ≥1)
     * @return string                   Erkanntes Trennzeichen oder $default
     */
    public static function detectDelimiter(
        string $content,
        array $candidates = self::DEFAULT_DELIMITERS,
        int $sampleLines = 1,
        string $default = ';',
        bool $requirePerLine = false
    ): string {
        if ($candidates === []) {
            return $default;
        }

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        if ($sampleLines > 0) {
            $lines = array_slice($lines, 0, $sampleLines);
        }

        $counts = array_fill_keys($candidates, 0);
        foreach ($lines as $line) {
            foreach (self::delimiterCountsForLine($line, $candidates) as $delimiter => $count) {
                $counts[$delimiter] += $count;
            }
        }

        arsort($counts);
        // $candidates ist hier garantiert nicht leer (Early-Return oben) -> kein null-Key.
        $best = array_key_first($counts);

        // Schwelle: ein Vorkommen pro Zeile (requirePerLine) bzw. mindestens eines insgesamt.
        $threshold = $requirePerLine ? max(1, count($lines)) : 1;

        return $counts[$best] >= $threshold ? (string) $best : $default;
    }

    /**
     * Erkennt das Spaltentrennzeichen an der GLEICHMÄSSIGEN Spaltenzahl statt an
     * der Häufigkeit.
     *
     * {@see detectDelimiter()} zählt Vorkommen. Das kippt, sobald ein anderes
     * Kandidatenzeichen im Inhalt häufiger ist als das Trennzeichen — typisch:
     * ein Semikolon-CSV mit ungequoteten deutschen Beträgen ("1.597,50") enthält
     * mehr Kommas als Semikolons. Entscheidend ist hier, welcher Kandidat die
     * meisten Zeilen in dieselbe Spaltenzahl (> 1) zerlegt; gezählt wird über
     * {@see parseLineToValues()}, also mit Enclosures. Eine Zeile, die unter einem
     * Kandidaten kein gültiges CSV ist, stimmt nicht für ihn.
     *
     * Das Komma liegt auch dann vorn, wenn jede Zeile gleich viele Dezimalkommas
     * trägt und einzelne ein Feld mehr haben (`01.02.2026;Porto;1,50;Notiz`).
     * Stehen alle seine Kommas zwischen Ziffern, gewinnt deshalb der beste andere
     * Kandidat, der mehr als die Hälfte der Zeilen gleich zerlegt.
     *
     * Zeilen, die als Ganzes in Enclosures stehen (N26), sind hier EIN Feld und
     * ergeben $default; das innere Trennzeichen nennt {@see detectDelimiter()}.
     *
     * @param string   $content     CSV-Inhalt
     * @param string[] $candidates  Kandidaten; die Reihenfolge entscheidet bei Gleichstand
     * @param int      $sampleLines Anzahl nicht-leerer Zeilen, die geprüft werden (<=0 = alle)
     * @param string   $default     Rückgabe ohne Treffer (z. B. einspaltiger Inhalt)
     * @param string   $enclosure   Enclosure-Zeichen
     */
    public static function detectDelimiterByConsistency(
        string $content,
        array $candidates = self::DEFAULT_DELIMITERS,
        int $sampleLines = 50,
        string $default = ';',
        string $enclosure = '"'
    ): string {
        $sample = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $sample[] = $line;
            if ($sampleLines > 0 && count($sample) >= $sampleLines) {
                break;
            }
        }

        $best = $default;
        $bestScore = 0;
        $scores = [];
        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            $fieldCounts = [];
            foreach ($sample as $line) {
                try {
                    $count = count(self::parseLineToValues($line, $candidate, $enclosure));
                } catch (RuntimeException) {
                    continue;
                }
                if ($count > 1) {
                    $fieldCounts[$count] = ($fieldCounts[$count] ?? 0) + 1;
                }
            }
            $score = $fieldCounts === [] ? 0 : max($fieldCounts);
            $scores[$candidate] = $score;
            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        if ($best === ',' && preg_grep('/(?<!\d),|,(?!\d)/', $sample) === []) {
            unset($scores[$best]);
            arsort($scores);
            $other = array_key_first($scores);
            if ($other !== null && count($sample) < $scores[$other] * 2) {
                return (string) $other;
            }
        }

        return $best;
    }

    /**
     * Trennzeichen-Vorkommen EINER Zeile je Kandidat, für {@see detectDelimiter()}.
     *
     * Gezählt wird außerhalb der Enclosures ({@see countOutsideEnclosure()}).
     * Ausnahme: zeilenweise umwickelte Exporte, in denen die GANZE Zeile ein
     * gequotetes Feld ist und das eigentliche CSV darin steht
     * (`"Datum,""Empfänger"",""Betrag"""`, N26/Penta; SumUp hängt noch ein
     * `;` an, Stripe-Mischdateien 16 leere Excel-Zellen). Außerhalb steht dort
     * kein Kandidat — gezählt wird dann wie bis v2.6.1 über die GANZE Zeile samt
     * angehängter Trennzeichen, sonst kippt die Erkennung auf den Vorgabewert
     * bzw. bei Mischdateien auf das innere Trennzeichen.
     *
     * @param string[] $candidates
     * @return array<string, int>
     */
    private static function delimiterCountsForLine(string $line, array $candidates, string $enclosure = '"'): array {
        $counts = [];
        foreach ($candidates as $candidate) {
            $counts[(string) $candidate] = self::countOutsideEnclosure($line, (string) $candidate, $enclosure);
        }

        $core = rtrim($line, implode('', array_map('strval', $candidates)) . " \t");
        if (strlen($core) >= 2 && str_starts_with($core, $enclosure) && str_ends_with($core, $enclosure)) {
            $outside = 0;
            foreach ($candidates as $candidate) {
                $outside += self::countOutsideEnclosure($core, (string) $candidate, $enclosure);
            }
            if ($outside === 0) {
                foreach ($candidates as $candidate) {
                    $counts[(string) $candidate] = substr_count($line, (string) $candidate);
                }
            }
        }

        return $counts;
    }

    /**
     * Zählt ein Zeichen nur AUSSERHALB von Enclosures: Ein Komma in "1.234,56"
     * ist Feldinhalt, kein Trennzeichen. Zeilen mit ungerader Enclosure-Zahl
     * (ein literales " in einem ungequoteten Feld, z. B. 5" Zoll) werden
     * schlicht gezählt — ein Umschalten würde dort alles Folgende verschlucken.
     */
    private static function countOutsideEnclosure(string $line, string $needle, string $enclosure = '"'): int {
        if ($needle === '') {
            return 0;
        }
        if ($enclosure === '' || !str_contains($line, $enclosure) || substr_count($line, $enclosure) % 2 !== 0) {
            return substr_count($line, $needle);
        }

        $count = 0;
        foreach (explode($enclosure, $line) as $index => $part) {
            // Gerade Teile liegen außerhalb, ungerade innerhalb der Enclosures;
            // ein verdoppeltes "" ergibt einen leeren Teil und kippt nichts.
            if ($index % 2 === 0) {
                $count += substr_count($part, $needle);
            }
        }

        return $count;
    }

    /**
     * Prüft, ob ein String von Enclosure-Zeichen umschlossen ist.
     *
     * @param string $value         Der zu prüfende String
     * @param string $enclosure     Enclosure-Zeichen (z. B. '"')
     * @param int    $minRepeat     Minimale Anzahl der Enclosure-Wiederholungen (Standard: 1)
     * @return bool                 True, wenn der String von Enclosures umschlossen ist
     */
    public static function hasStringEnclosure(string $value, string $enclosure = '"', int $minRepeat = 1): bool {
        if ($value === '' || $enclosure === '' || $minRepeat < 1) {
            return false;
        }

        $encLen = strlen($enclosure);
        $valLen = strlen($value);

        // Mindestlänge: 2 * minRepeat * enclosure-Länge
        if ($valLen < 2 * $minRepeat * $encLen) {
            return false;
        }

        $expected = str_repeat($enclosure, $minRepeat);

        return str_starts_with($value, $expected) && str_ends_with($value, $expected);
    }

    /**
     * Erkennt die Anzahl der wiederholten Enclosures in einer CSV-Zeile.
     *
     * @param string      $line       Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string      $delimiter  Spaltentrennzeichen (z. B. "," oder ";")
     * @param string      $enclosure  Enclosure-Zeichen (z. B. '"')
     * @param string|null $started    Optional: Startzeichen der Zeile
     * @param string|null $closed     Optional: Endzeichen der Zeile
     * @param bool        $strict     Ob der strikte (min) oder non-strikte (max) Wert zurückgegeben werden soll
     * @return int                    Die erkannte Anzahl der wiederholten Enclosures
     */
    public static function detectCSVEnclosureRepeat(string $line, string $delimiter = ',', string $enclosure = '"', ?string $started = null, ?string $closed = null, bool $strict = true): int {
        $s = self::stripStartEnd($line, $started, $closed);
        if (empty($s)) {
            return 0;
        }

        $repeats = [];

        foreach (DataLine::fromString($s, $delimiter, $enclosure)->getFields() as $field) {
            $repeats[] = $field->getEnclosureRepeat();
        }

        if ($repeats === []) {
            return 0;
        }

        return $strict ? min($repeats) : max($repeats);
    }

    /**
     * Generiert mögliche leere Feldwerte mit wiederholten Enclosures.
     *
     * @param string      $line          Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string      $delimiter     Spaltentrennzeichen (z. B. "," oder ";")
     * @param string      $enclosure     Enclosure-Zeichen (z. B. '"')
     * @param string|null $started       Optional: Startzeichen der Zeile
     * @param string|null $closed        Optional: Endzeichen der Zeile
     * @param bool        $withDelimiter Ob die generierten Werte mit Delimiter zurückgegeben werden sollen
     * @return array<string>             Array der generierten leeren Feldwerte
     */
    private static function genEmptyValuesFromCSVString(string $line, string $delimiter = ',', string $enclosure = '"', ?string $started = null, ?string $closed = null, bool $withDelimiter = true, ?int $strictRepeat = null, ?int $nonStrictRepeat = null): array {
        $strictRepeat ??= self::detectCSVEnclosureRepeat($line, $delimiter, $enclosure, $started, $closed, true);
        $nonStrictRepeat ??= self::detectCSVEnclosureRepeat($line, $delimiter, $enclosure, $started, $closed, false);

        $repeats = array_unique(
            array_filter([$strictRepeat, $nonStrictRepeat], fn ($v) => $v > 0)
        );

        // Wenn keine Quotes gefunden -> Standard leer
        if (empty($repeats)) {
            return $withDelimiter ? [$delimiter . $delimiter] : [''];
        }

        $values = [];

        foreach ($repeats as $r) {
            $empty = str_repeat($enclosure, $r * 2);
            if ($withDelimiter) {
                $values[] = $delimiter . $empty . $delimiter;
            } else {
                $values[] = $empty;
            }
        }

        // Immer die einfache Leerfeld-Variante anhängen
        if ($withDelimiter) {
            array_unshift($values, $delimiter . $delimiter);
        } else {
            array_unshift($values, '');
        }

        $result = array_values(array_unique($values));
        usort($result, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $result;
    }

    /**
     * Normalisiert eine CSV-Zeile, indem wiederholte Enclosures reduziert werden.
     *
     * @param string $line      Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string $delimiter Spaltentrennzeichen (z. B. "," oder ";")
     * @param string $enclosure Enclosure-Zeichen (z. B. '"')
     * @return string           Normalisierte CSV-Zeile
     */
    private static function normalizeRepeatedEnclosures(string $line, string $delimiter = ',', string $enclosure = '"', ?int $maxRepeat = null, ?int $minRepeat = null): string {
        if ($line === '' || $enclosure === '') {
            return $line;
        }

        $max = $maxRepeat ?? self::detectCSVEnclosureRepeat($line, $delimiter, $enclosure, null, null, false);
        if ($max < 2) {
            return $line;
        }

        $min = $minRepeat ?? self::detectCSVEnclosureRepeat($line, $delimiter, $enclosure, null, null, true);

        $with = self::genEmptyValuesFromCSVString($line, $delimiter, $enclosure, null, null, true, $min, $max);

        // 1) Leere Felder an Feldgrenzen auf doppeltes $enclosure normalisieren
        foreach ($with as $v) {
            if ($v === $delimiter . $delimiter) {
                continue;
            }
            if (str_contains($line, $v)) {
                while (true) {
                    $newLine = str_replace($v, $delimiter . $delimiter, $line);
                    if ($newLine === $line) {
                        break;
                    }
                    $line = $newLine;
                }
            }
        }

        // Nicht-leere Felder an Feldgrenzen auf einfaches $enclosure reduzieren
        for ($r = $max; $r >= 2; $r--) {
            $qq = str_repeat($enclosure, $r);
            $line = str_replace($delimiter . $qq, $delimiter . $enclosure, $line);
            $line = str_replace($qq . $delimiter, $enclosure . $delimiter, $line);

            if (str_starts_with($line, $qq)) {
                $line = substr_replace($line, $enclosure, 0, strlen($qq));
            }
            if (str_ends_with($line, $qq)) {
                $line = substr_replace($line, $enclosure, -strlen($qq));
            }
        }

        return $line;
    }

    /**
     * Prüft, ob eine CSV-Zeile Felder mit einer bestimmten Anzahl von
     * wiederholten Enclosures enthält.
     *
     * @param string      $line       Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string      $delimiter  Spaltentrennzeichen (z. B. "," oder ";")
     * @param string      $enclosure  Enclosure-Zeichen (z. B. '"')
     * @param int         $repeat     Anzahl der zu prüfenden Wiederholungen
     * @param bool        $strict     Ob alle gequoteten Felder die exakte Anzahl haben müssen
     * @param string|null $started    Optional: Startzeichen der Zeile
     * @param string|null $closed     Optional: Endzeichen der Zeile
     * @return bool                   True, wenn Felder mit der angegebenen Anzahl von wiederholten Enclosures gefunden wurden, sonst false
     */
    public static function hasRepeatedEnclosure(string $line, string $delimiter = ',', string $enclosure = '"', int $repeat = 1, bool $strict = true, ?string $started = null, ?string $closed = null): bool {
        $s = self::stripStartEnd($line, $started, $closed);
        if ($s === '' || $enclosure === '') {
            return false;
        }

        // --- Keine Quotes erlaubt ---
        if ($repeat === 0) {
            return !str_contains($s, $enclosure)
                && substr_count($s, $delimiter) >= 1;
        }

        try {
            $CSVDataLine = DataLine::fromString($s, $delimiter, $enclosure);
        } catch (Throwable) {
            return false; // Ungültige CSV-Struktur
        }

        // --- Range aus CSVDataLine übernehmen ---
        [$minRepeat, $maxRepeat] = $CSVDataLine->getEnclosureRepeatRange(true);
        $quotedCount = $CSVDataLine->countQuotedFields();

        if ($quotedCount === 0) {
            return false; // keine gequoteten Felder vorhanden
        }

        if ($strict) {
            // alle Felder gleich gequotet
            return $minRepeat === $repeat && $maxRepeat === $repeat;
        }

        // non-strict: mind. ein Feld mit entsprechendem oder höherem Repeat
        return $maxRepeat >= $repeat;
    }

    /**
     * Prüft, ob eine CSV-Zeile komplett geparst werden kann.
     *
     * @param string      $line       Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string      $delimiter  Spaltentrennzeichen (z. B. "," oder ";")
     * @param string      $enclosure  Enclosure-Zeichen (z. B. '"')
     * @param string|null $started    Optional: Startzeichen der Zeile
     * @param string|null $closed     Optional: Endzeichen der Zeile
     * @return bool                   True, wenn die Zeile komplett geparst werden kann, sonst false
     */
    public static function canParseCompleteCSVDataLine(string $line, string $delimiter = ',', string $enclosure = '"', ?string $started = null, ?string $closed = null): bool {
        // Start/End entfernen, aber originalen Vergleich sichern
        $trimmed = self::stripStartEnd($line, $started, $closed);
        if (empty($trimmed)) {
            return false;
        }

        try {
            // Versuch, die Zeile über DataLine zu parsen
            $CSVDataLine = DataLine::fromString($trimmed, $delimiter, $enclosure);
            $rebuilt = $CSVDataLine->toString($delimiter, $enclosure);

            // Wenn gleich -> valide CSV-Struktur
            if ($trimmed === $rebuilt) {
                return true;
            }

            // Prüfe auf Excel-Exponentialformat-Manipulation (z.B. "3,21001E+13" -> "32100100000000")
            if (self::hasExcelExponentialNotation($trimmed)) {
                self::logWarning('CSV enthält Excel-Exponentialformat - Daten wurden möglicherweise durch Excel manipuliert (Zeilenlänge ' . strlen($trimmed) . ').');
                return true;
            }

            // Repeat-Info aus bereits geparseter DataLine nutzen (kein erneutes Parsen)
            [$minRepeat, $maxRepeat] = $CSVDataLine->getEnclosureRepeatRange(true);

            // Falls normalisierte Variante (z. B. durch doppelte Quotes) übereinstimmt
            $normalizedInput2 = self::normalizeRepeatedEnclosures($trimmed, $delimiter, $enclosure, $maxRepeat, $minRepeat);
            $normalizedRebuilt2 = self::normalizeRepeatedEnclosures($rebuilt, $delimiter, $enclosure);

            return $normalizedInput2 === $normalizedRebuilt2;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Prüft, ob eine Zeichenkette Excel-Exponentialnotation enthält.
     * Excel konvertiert große Zahlen automatisch in wissenschaftliche Notation (z.B. 3,21001E+13).
     * Dies führt oft zu Datenverlust bei Referenznummern, IBANs, etc.
     *
     * @param string $value Die zu prüfende Zeichenkette
     * @return bool True, wenn Exponentialnotation gefunden wurde
     */
    public static function hasExcelExponentialNotation(string $value): bool {
        // Deutsche Notation: 3,21001E+13 oder 3,21001E-13
        // Englische Notation: 3.21001E+13 oder 3.21001E-13
        return (bool) preg_match('/\d+[,\.]\d+E[+-]\d+/i', $value);
    }

    /**
     * Prüft, ob eine CSV-Zeile Felder mit Zeilenumbrüchen enthält.
     *
     * @param string $csv                 Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string $delimiter           Spaltentrennzeichen (z. B. "," oder ";")
     * @param string $enclosure           Enclosure-Zeichen (z. B. '"')
     * @param bool   $allowWithoutQuotes  Optional: erkenne Multiline auch ohne Quotes (unsicher)
     * @return bool                       True, wenn Multiline-Felder erkannt wurden, sonst false
     */
    public static function hasMultilineFields(string $csv, string $delimiter = ',', string $enclosure = '"', bool $allowWithoutQuotes = false): bool {
        if (self::endsInsideQuotedField($csv, $delimiter, $enclosure)) {
            return true;
        }

        // Optional: erkenne Multiline auch ohne Quotes (unsicher)
        return $allowWithoutQuotes && str_contains($csv, "\n");
    }

    /**
     * Endet der Text innerhalb eines gequoteten Feldes (der Datensatz geht also
     * in der nächsten physischen Zeile weiter)?
     *
     * Ein gequotetes Feld beginnt nur am FELDANFANG: nach Zeilenanfang oder
     * einem Trennzeichen, Leerraum davor erlaubt. Ein Quote direkt nach Text
     * ist Inhalt — `Monitor;27"` oder `5" Diskette`. Bis v2.6.1 zählte diese
     * Prüfung alle Quotes: Ein einzelnes Zoll-Zeichen galt als offenes Feld
     * und zog die Folgezeilen in denselben Datensatz.
     *
     * Als Feldanfang zählt JEDES gängige Trennzeichen ({@see DEFAULT_DELIMITERS}),
     * nicht nur das übergebene: Formate prüfen in der Erkennung fremde Dateien
     * mit ihrem festen Trennzeichen. Die alte Zählung war davon unabhängig, und
     * das bleibt so — `;"Text\nweiter"` ist auch mit "," ein offenes Feld.
     * Im gequoteten Feld ist "" ein escaptes Quote, ein einzelnes Quote
     * schließt; was danach folgt, zählt als ungequotet.
     *
     * @param bool $inQuotes Der Text setzt ein offenes Feld fort.
     */
    private static function endsInsideQuotedField(string $csv, string $delimiter, string $enclosure, bool $inQuotes = false): bool {
        if ($enclosure === '' || !str_contains($csv, $enclosure)) {
            return $enclosure !== '' && $inQuotes;
        }

        $encLen = strlen($enclosure);
        $delimLen = strlen($delimiter);
        $len = strlen($csv);
        $atFieldStart = !$inQuotes;
        // Zeichen, nach denen ein Feld beginnen kann.
        $fieldBreaks = "\r\n" . implode('', self::DEFAULT_DELIMITERS) . $delimiter;

        for ($i = 0; $i < $len;) {
            if ($inQuotes) {
                if (substr($csv, $i, $encLen) === $enclosure) {
                    if (substr($csv, $i + $encLen, $encLen) === $enclosure) {
                        $i += 2 * $encLen; // escaptes Quote
                        continue;
                    }
                    $inQuotes = false;
                    $i += $encLen;
                    continue;
                }
                $i++;
                $i += strcspn($csv, $enclosure, $i);
                continue;
            }

            if ($delimLen > 0 && substr($csv, $i, $delimLen) === $delimiter) {
                $atFieldStart = true;
                $i += $delimLen;
                continue;
            }
            $char = $csv[$i];
            if ($char === "\n" || $char === "\r" || in_array($char, self::DEFAULT_DELIMITERS, true)) {
                $atFieldStart = true;
                $i++;
                continue;
            }
            if ($atFieldStart && substr($csv, $i, $encLen) === $enclosure) {
                $inQuotes = true;
                $atFieldStart = false;
                $i += $encLen;
                continue;
            }
            $i++;
            if ($char !== ' ' && $char !== "\t") {
                $atFieldStart = false;
                $i += strcspn($csv, $fieldBreaks, $i);
            }
        }

        return $inQuotes;
    }

    /**
     * Teilt eine CSV-Zeichenkette in logische Zeilen auf, die
     * Felder mit Zeilenumbrüchen berücksichtigen.
     *
     * @param string $csv       Eingabe-CSV-Zeichenkette
     * @param string $delimiter Spaltentrennzeichen (z. B. "," oder ";")
     * @param string $enclosure Enclosure-Zeichen (z. B. '"')
     * @return array<string>    Array der logischen CSV-Zeilen
     */
    public static function splitCsvByLogicalLine(string $csv, string $delimiter = ',', string $enclosure = '"'): array {
        return iterator_to_array(
            self::iterateLogicalLines(preg_split('/\r\n|\r|\n/', $csv) ?: [], $delimiter, $enclosure),
            false,
        );
    }

    /**
     * Setzt PHYSISCHE Zeilen zu LOGISCHEN CSV-Zeilen zusammen — als Generator,
     * damit große Quellen zeilenweise (z. B. aus einem Datei-Stream) verarbeitet
     * werden können, ohne den Volltext zu halten.
     *
     * Hintergrund: {@see parseLineToFields()}/{@see extractFields()} werfen bei
     * einem offenen Enclosure eine RuntimeException — wer physische Zeilen
     * einzeln parst, explodiert deshalb beim ersten mehrzeiligen quoted Feld
     * (Verwendungszweck mit Zeilenumbruch). Dieser Iterator puffert offene
     * Enclosures per {@see hasMultilineFields()} und liefert erst die
     * vollständige logische Zeile — die Zusammenfüge-Logik, die Aufrufer
     * bislang selbst nachbauen mussten.
     *
     * @param iterable<string> $lines Physische Zeilen (ohne Zeilenende-Zeichen)
     * @param string $delimiter Spaltentrennzeichen (z. B. "," oder ";")
     * @param string $enclosure Enclosure-Zeichen (z. B. '"')
     * @return Generator<int, string> Logische CSV-Zeilen
     */
    public static function iterateLogicalLines(iterable $lines, string $delimiter = ',', string $enclosure = '"'): Generator {
        $buffer = '';
        $open = false;

        foreach ($lines as $line) {
            $buffer .= ($buffer !== '' ? "\n" : '') . $line;

            // Nur die neue Zeile lesen: Ein offenes Feld kann über Tausende Zeilen gehen.
            $open = self::endsInsideQuotedField($line, $delimiter, $enclosure, $open);
            if (!$open) {
                yield $buffer;
                $buffer = '';
            }
        }

        // Rest mit offenem Enclosure: unverändert ausliefern statt still zu
        // verschlucken — der Parser des Aufrufers entscheidet über den Fehler.
        if (trim($buffer) !== '') {
            yield $buffer;
        }
    }

    /**
     * Zerlegt eine CSV-Zeile in ROHE Felder.
     *
     * Die Felder bleiben, wie sie in der Zeile stehen — samt Enclosures und
     * verdoppelten Quotes ("" bleibt ""), passend zum Round-Trip-Modell von
     * {@see \CommonToolkit\Entities\CSV\DataField}. Den Inhalt nach RFC 4180
     * liefert {@see parseLineToValues()} bzw. {@see decodeField()}.
     *
     * Leerraum zwischen Trennzeichen und Enclosure ist erlaubt (`a, "b"` und
     * `"a"  ;b`): Das Feldmodell ignoriert ihn ohnehin ("Whitespace außerhalb
     * der Quotes"), nur dieser Tokenizer warf bis v2.6.1 an solchen Zeilen.
     *
     * Eine ungültige Zeile meldet die Ausnahme - ins Protokoll schreibt die
     * Funktion nichts. Sie dient auch zum Ausprobieren: Wer eine Datei gegen
     * viele Trennzeichen prüft oder physische Zeilen zu logischen fügt, fängt
     * die Ausnahme und macht weiter. Bis v2.18.2 schrieb jeder solche Versuch
     * eine Fehlerzeile (eine Formaterkennung: 293 Zeilen für eine Datei). Ob
     * die Ablehnung ein Fehler ist, weiß nur der Aufrufer; er protokolliert.
     * Die Ausnahme nennt nur Lage und Länge, nie den Inhalt der Zeile.
     *
     * @param string $line          Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string $delimiter     Das Trennzeichen.
     * @param string $enclosure     Das Einschlusszeichen.
     * @param bool   $literalQuotes Ein Enclosure mitten in einem ungequoteten Feld ist ein Zeichen
     *                              (`Gasthaus "Zur Post" GmbH`, `3" Rohr`) statt eines Fehlers. Am
     *                              Feldanfang öffnet es weiter ein gequotetes Feld.
     * @return list<string>         Der Array der Felder.
     * @throws RuntimeException     Wenn die CSV-Zeile ungültig ist.
     */
    public static function parseLineToFields(string $line, string $delimiter, string $enclosure, bool $literalQuotes = false): array {
        $error = null;
        $oddRunClosed = false;
        try {
            $fields = self::tokenizeLine($line, $delimiter, $enclosure, $literalQuotes, false, $oddRunClosed);
        } catch (RuntimeException $e) {
            $error = $e;
            $fields = [];
        }

        // `""";a"` ist nach RFC 4180 das Feld `";a`, nicht das Feld `"""` und ein Rest.
        // Geht die Zeile so nicht auf, gilt die Lesart für mehrfach gewrappte Exporte.
        if ($oddRunClosed) {
            try {
                $strict = self::tokenizeLine($line, $delimiter, $enclosure, $literalQuotes, true);
                if (self::decodeRfc4180($strict, $enclosure) !== null) {
                    return $strict;
                }
            } catch (RuntimeException) {
            }
        }

        return $error === null ? $fields : throw $error;
    }

    /**
     * Ein Durchgang von {@see parseLineToFields()}.
     *
     * @param bool $strictRuns   Eine ungerade Folge ab drei Enclosures am Feldanfang öffnet nur.
     * @param bool $oddRunClosed Meldet, ob eine solche Folge ein Feld geschlossen hat.
     * @return list<string>
     * @throws RuntimeException Wenn die CSV-Zeile ungültig ist.
     */
    private static function tokenizeLine(string $line, string $delimiter, string $enclosure, bool $literalQuotes, bool $strictRuns, bool &$oddRunClosed = false): array {
        $result = [];
        $len = strlen($line);
        $special = $delimiter . $enclosure;
        // Leerraum außerhalb der Enclosures — ohne das Trennzeichen selbst (Tab-CSV).
        $outerSpace = str_replace($delimiter, '', " \t");
        // Ab hier folgt nur noch Leerraum.
        $contentEnd = strlen(rtrim($line));

        $fieldStart = 0;
        $blankUntil = strspn($line, $outerSpace);
        $inQuotes = false;
        $openedAt = -1;
        $openingRun = 0;

        // Jede Stelle wird höchstens einmal je Prüfung gelesen: Eine Zeile kann
        // Megabyte lang sein und aus lauter Enclosures bestehen.
        for ($i = strcspn($line, $special); $i < $len; $i += 1 + strcspn($line, $special, $i + 1)) {
            $char = $line[$i];

            if ($char === $enclosure) {
                $prev = $i > 0 ? $line[$i - 1] : '';
                if (!$inQuotes && ($prev === '' || $prev === $delimiter || $blankUntil >= $i)) {
                    $inQuotes = true;
                    $openedAt = $i;
                    $openingRun = strspn($line, $enclosure, $i);
                    continue;
                }
                if ($inQuotes && self::closesField($line, $i, $openedAt, $openingRun, $delimiter, $enclosure, $outerSpace, $contentEnd)) {
                    $oddRun = $openingRun % 2 === 1 && $i === $openedAt + $openingRun - 1;
                    if (!$oddRun || !$strictRuns) {
                        $oddRunClosed = $oddRunClosed || $oddRun;
                        $inQuotes = false;
                        continue;
                    }
                }
                // Einzelnes Quote DIREKT nach einem Delimiter im gequoteten Feld,
                // das KEIN doppeltes Quote ("") einleitet -> ungültig (z. B. '"A,"B"').
                // Ein doppeltes Quote ("",  next === enclosure) ist hingegen erlaubt:
                // RFC4180-escaptes Quote bzw. doppelt-gewrappte Felder ("",""…) sowie
                // Exporte, die einfach- und doppelt-gequotete Felder mischen (PayPal).
                if ($inQuotes && $prev === $delimiter && ($line[$i + 1] ?? '') !== $enclosure) {
                    throw new RuntimeException('Ungültige CSV-Zeile – Delimiter nach Quote-Ende ohne neues Feld');
                }
                if (!$inQuotes && $prev !== $delimiter && ($openedAt >= $fieldStart || !$literalQuotes)) {
                    throw new RuntimeException("Ungültige CSV-Zeile – Unerwartetes Enclosure bei Index $i (Zeilenlänge $len)");
                }
            }

            if ($char === $delimiter && !$inQuotes) {
                $result[] = substr($line, $fieldStart, $i - $fieldStart);
                $fieldStart = $i + 1;
                $blankUntil = $fieldStart + strspn($line, $outerSpace, $fieldStart);
            }
        }

        if ($inQuotes) {
            throw new RuntimeException('Ungültige CSV-Zeile – Feld nicht geschlossen (fehlendes Enclosure am Ende)');
        }

        if ($fieldStart < $len || str_ends_with($line, $delimiter)) {
            $result[] = substr($line, $fieldStart);
        }

        return $result;
    }

    /**
     * Schließt das Enclosure bei $i das Feld? Es muss am Trennzeichen oder am
     * Zeilenende stehen, Leerraum dazwischen zählt nicht (`"a"  ;b`), und das
     * schließende sein ({@see closingRun()}): `"Er sagte ""Hallo"" , dann"`
     * ist EIN Feld.
     *
     * Ein Zeilenumbruch schließt das Feld nur, wenn danach nichts
     * Substanzielles mehr folgt: Übergeben wird EIN Datensatz, und ein Umbruch
     * mitten darin gehört zum Feldinhalt (mehrzeilige Adressfelder). Ohne diese
     * Unterscheidung endet das Feld schon am ersten inneren Umbruch — bei
     * '"""ROOM 02, 21/F,""\n12345"' gilt der Rest dann als unquotiert und die
     * Zeile als ungültig.
     */
    private static function closesField(string $line, int $i, int $openedAt, int $openingRun, string $delimiter, string $enclosure, string $outerSpace, int $contentEnd): bool {
        $next = $line[$i + 1] ?? '';
        $atEnd = $next === $delimiter || $next === '' || (($next === "\r" || $next === "\n") && $contentEnd <= $i + 1);
        if (!$atEnd) {
            $space = strspn($line, $outerSpace, $i + 1);
            if ($space === 0) {
                return false;
            }
            $after = $i + 1 + $space;
            if ($contentEnd > $after && substr_compare($line, $delimiter, $after, strlen($delimiter)) !== 0) {
                return false;
            }
        }

        return self::closingRun($line, $i, $openedAt, $openingRun, $enclosure);
    }

    /**
     * Ist das Enclosure bei $i das schließende — oder das zweite Zeichen eines
     * escapten Paares ("")?
     *
     * Öffnet das Feld nach RFC 4180 (ungerade Quote-Folge: `"a`, `"""a`),
     * schließt nur eine ungerade Folge; eine gerade ist escapter Inhalt. Bis
     * v2.24.0 schloss jedes Enclosure vor dem Trennzeichen das Feld —
     * `"Artikel ""A""; rot"` zerfiel am `;` im Text. Mehrfach gewrappte Felder
     * (gerade öffnend: `""60,00""`, `""""abc"""`) schließen wie bisher an jeder
     * Folge, ebenso ein Feld nur aus Enclosures (eine ungerade Folge ab drei nur,
     * wenn die Zeile nach RFC 4180 nicht aufgeht, siehe {@see parseLineToFields()}).
     */
    private static function closingRun(string $line, int $i, int $openedAt, int $openingRun, string $enclosure): bool {
        if ($openingRun % 2 === 0 || $i < $openedAt + $openingRun) {
            return true;
        }

        $trailing = 0;
        for ($j = $i; $line[$j] === $enclosure; $j--) {
            $trailing++;
        }

        return $trailing % 2 === 1;
    }

    /**
     * Zerlegt eine CSV-Zeile in die Feld-INHALTE nach RFC 4180: ohne
     * Enclosures, "" als ", Leerraum außerhalb der Enclosures entfernt.
     *
     * Gegenstück zu {@see parseLineToFields()} (rohe Felder) und zu
     * {@see extractFields()} (Werte des Feldmodells, typisiert und in der
     * escapten Round-Trip-Form). Gedacht für Aufrufer, die den Text einer Zelle
     * brauchen — Tabellen-Ausgabe, JSON in einer Zelle, Freitext mit Zitaten.
     * Die Toleranzen des Tokenizers gelten unverändert (doppelt gewrappte und
     * gemischt gequotete Felder); was er ablehnt, lehnt auch diese Funktion ab.
     *
     * @param bool $preferRfc4180 Ist die Zeile durchgehend nach RFC 4180 gequotet, wird das Feld
     *                            `""""` zu `"` statt leer - für Zeilen aus einem Schreiber, der sich an
     *                            RFC 4180 hält ({@see encodeLine()}, fputcsv()). Ohne Angabe gilt es wie in
     *                            doppelt gewrappten Exporten als leer.
     * @param bool $literalQuotes Wie in {@see parseLineToFields()}.
     * @return list<string>
     * @throws RuntimeException Wenn die CSV-Zeile ungültig ist.
     */
    public static function parseLineToValues(string $line, string $delimiter, string $enclosure = '"', bool $preferRfc4180 = false, bool $literalQuotes = false): array {
        $fields = self::parseLineToFields($line, $delimiter, $enclosure, $literalQuotes);
        if ($preferRfc4180 && $enclosure !== '') {
            $values = self::decodeRfc4180($fields, $enclosure);
            if ($values !== null) {
                return $values;
            }
        }

        return array_map(static fn (string $field): string => self::decodeField($field, $enclosure), $fields);
    }

    /**
     * Inhalte roher Felder streng nach RFC 4180; null, wenn ein Feld mehrfach gewrappt ist.
     *
     * @param list<string> $fields
     * @return list<string>|null
     */
    private static function decodeRfc4180(array $fields, string $enclosure): ?array {
        $encLen = strlen($enclosure);
        $values = [];
        foreach ($fields as $field) {
            $trimmed = trim($field, " \t\r\n");
            if (!str_starts_with($trimmed, $enclosure)) {
                $values[] = $field;
                continue;
            }
            $inner = substr($trimmed, $encLen, -$encLen);
            if (str_contains(str_replace($enclosure . $enclosure, '', $inner), $enclosure)) {
                return null;
            }
            $values[] = str_replace($enclosure . $enclosure, $enclosure, $inner);
        }

        return $values;
    }

    /**
     * Inhalt EINES rohen CSV-Feldes (wie {@see parseLineToFields()} es liefert).
     *
     * - Ungequotet: unverändert, samt Leerraum (er ist dort Inhalt).
     * - RFC-4180-gequotet (`"a ""b"" c"`, `"""abc"""`): äußeres Enclosure-Paar
     *   ab, jedes "" im Inneren wird zu ". Erkennbar daran, dass im Inneren
     *   nur verdoppelte Enclosures stehen.
     * - Mehrfach gewrappt (`""60,00""`, `"""Muster"" GmbH"` mit ungleichen
     *   Läufen): wie das Feldmodell — die gemeinsame Lauflänge ab, der
     *   Überschuss einer Seite ist Inhalt, verbleibende "" werden zu ".
     * - Nur Enclosures (`""`, `""""`): leer, wie im Feldmodell; `""""` ist bei
     *   doppelt gewrappten Exporten das leere Feld, nicht ein einzelnes ".
     */
    public static function decodeField(string $raw, string $enclosure = '"'): string {
        if ($enclosure === '') {
            return $raw;
        }

        $trimmed = trim($raw, " \t\r\n");
        $encLen = strlen($enclosure);
        if (strlen($trimmed) < 2 * $encLen || !str_starts_with($trimmed, $enclosure) || !str_ends_with($trimmed, $enclosure)) {
            return $raw;
        }

        $doubled = $enclosure . $enclosure;
        $stripped = str_replace($enclosure, '', $trimmed);
        if ($stripped === '') {
            return '';
        }

        $inner = substr($trimmed, $encLen, -$encLen);
        if (str_replace($doubled, '', $inner) === str_replace($enclosure, '', $inner)) {
            return str_replace($doubled, $enclosure, $inner);
        }

        $startRun = 0;
        while (substr($trimmed, $startRun * $encLen, $encLen) === $enclosure) {
            $startRun++;
        }
        $endRun = 0;
        while (substr($trimmed, -($endRun + 1) * $encLen, $encLen) === $enclosure) {
            $endRun++;
        }
        $common = min($startRun, $endRun);
        $inner = substr($trimmed, $common * $encLen, strlen($trimmed) - 2 * $common * $encLen);

        return str_replace($doubled, $enclosure, $inner);
    }

    /**
     * Ist die Zeile leer, also ohne Inhalt in irgendeinem Feld? Leerraum zählt
     * nicht als Inhalt, auch kein geschütztes Leerzeichen und kein unsichtbarer
     * Trenner (U+200B, U+FEFF), die Tabellenprogramme in leere Zellen schreiben.
     *
     * Für Leser, die leere Zeilen übergehen und jede andere Zeile auswerten
     * müssen: Eine Zeile mit Inhalt, deren Pflichtwert sich nicht lesen lässt,
     * ist keine leere Zeile und darf nicht still wegfallen.
     *
     * @param LineInterface|array<array-key, scalar|null> $row Geparste Zeile, Werte oder rohe Felder
     *                                                         ({@see parseLineToFields()}; `""` ist leer).
     */
    public static function isBlankRow(LineInterface|array $row, string $enclosure = '"'): bool {
        if ($row instanceof LineInterface) {
            $row = array_map(static fn (FieldInterface $field): string => $field->getValue(), $row->getFields());
        }
        foreach ($row as $value) {
            $value = self::decodeField((string) $value, $enclosure);
            if (trim($value) !== '' && preg_match('/^[\s\p{Z}\x{200B}\x{FEFF}]*$/u', $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extrahiert Felder aus einer CSV-ähnlichen Zeile, die mit wiederholten Enclosures
     * und einem Delimiter strukturiert ist.
     *
     * @param array<string>|string $lines         Eingabezeile (z. B. aus einer CSV-Datei)
     * @param string       $delimiter            Spaltentrennzeichen (z. B. "," oder ";")
     * @param string       $enclosure            Enclosure-Zeichen (z. B. '"')
     * @param ?string      $started              Optionales Startzeichen der Zeile
     * @param ?string      $closed               Optionales Endzeichen der Zeile
     * @param string       $multiLineReplacement Optional: Ersetzung für Zeilenumbrüche in gequoteten Feldern (Standard: " ")
     * @return array<string>                     Array der Felder
     * @throws RuntimeException                  Wenn die Struktur inkonsistent ist
     */
    public static function extractFields(array|string $lines, string $delimiter = ',', string $enclosure = '"', ?string $started = null, ?string $closed = null, string $multiLineReplacement = " "): array {
        $raw = is_array($lines) ? implode("\n", $lines) : (string) $lines;
        $s = self::stripStartEnd($raw, $started, $closed);

        if (empty(trim($s))) {
            return [];
        }

        // DataLine einmal parsen und Enclosure-Repeat-Info daraus extrahieren
        $dataLine = DataLine::fromString($s, $delimiter, $enclosure);
        [$minRepeat, $maxRepeat] = $dataLine->getEnclosureRepeatRange(true);

        // Nur normalisieren, wenn es wiederholte Enclosures gibt (>=2)
        if ($maxRepeat >= 2) {
            $s = self::normalizeRepeatedEnclosures($s, $delimiter, $enclosure, $maxRepeat, $minRepeat);
            // Nach Normalisierung neu parsen
            $dataLine = DataLine::fromString($s, $delimiter, $enclosure);
        }

        // Felder direkt aus DataLine extrahieren (kein redundantes parseCSVLine)
        $fields = array_map(fn ($f) => $f->getValue(), $dataLine->getFields());

        // Multiline-Replacement in gequoteten Feldern anwenden
        if (self::hasMultilineFields($s, $delimiter, $enclosure)) {
            $nlRe = "/\r\n|\r|\n/u";
            foreach ($dataLine->getFields() as $i => $field) {
                if ($field->isQuoted() && ($fields[$i] ?? '') !== '') {
                    $fields[$i] = preg_replace($nlRe, $multiLineReplacement, $fields[$i]) ?? $fields[$i];
                }
            }
        }

        return $fields;
    }

    /**
     * Wandelt eine Zeile (Feld-Array oder rohe CSV-Zeile) in ein Feld-Array um.
     *
     * @param array<int|string, scalar|null>|string $row Feld-Array oder rohe CSV-Zeile
     * @param string|null $delimiter Trennzeichen für String-Eingaben (null = automatisch erkennen)
     * @param string      $enclosure Enclosure-Zeichen für String-Eingaben
     * @return array<int, string>|null Feld-Array oder null, wenn die Zeile nicht parsebar ist
     */
    private static function rowToFields(array|string $row, ?string $delimiter, string $enclosure): ?array {
        if (is_array($row)) {
            return array_map(static fn ($value) => (string) ($value ?? ''), array_values($row));
        }

        try {
            $delimiter ??= self::detectDelimiter($row);
            return self::extractFields($row, $delimiter, $enclosure);
        } catch (Throwable $e) {
            self::logDebug("Zeile konnte nicht als CSV geparst werden: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Prüft eine CSV-Zeile gegen ein Struktur-/Typmuster (z. B. "ti__d").
     *
     * Jedes Zeichen des Musters beschreibt den erwarteten Typ einer Spalte
     * ({@see Validator::validateBySymbol()}, Symbole: {@see Validator::STRUCTURE_SYMBOLS}):
     * d = Datum, D = optionales Datum, b = Betrag, B = Bankleitzahl, k = Kontonummer,
     * i = IBAN, I = maskierte IBAN, c = BIC, t = Text, u = alphanumerisch (Großschreibung),
     * e = leer (Feld muss leer sein), _ = beliebig.
     *
     * Ein an ein Symbol angehängtes '?' erlaubt zusätzlich leere Werte
     * (z. B. 'b?' = Betrag oder leer); 'D' ist das Alt-Kürzel für 'd?'.
     * Die erwartete Spaltenanzahl bemisst sich an der Token-Anzahl des Musters.
     *
     * @param array<int|string, scalar|null>|string $row Zeile als Feld-Array oder rohe CSV-Zeile
     * @param string      $pattern   Das Strukturmuster (z. B. "dbkti" oder "d_b?b?")
     * @param int|null    $columns   Erwartete Spaltenanzahl (optional)
     * @param bool        $strict    Spaltenanzahl muss exakt der Token-Anzahl entsprechen (Standard: true)
     * @param string|null $delimiter Trennzeichen für String-Eingaben (null = automatisch erkennen)
     * @param string      $enclosure Enclosure-Zeichen für String-Eingaben
     */
    public static function checkStructure(array|string $row, string $pattern, ?int $columns = null, bool $strict = true, ?string $delimiter = null, string $enclosure = '"'): bool {
        if ($pattern === '') {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: leeres Strukturmuster.");
        }

        // Muster tokenisieren: Symbol + optionaler '?'-Modifikator (leerer Wert erlaubt).
        // Verirrte '?' werden zu eigenen Tokens und scheitern an der Symbol-Prüfung.
        preg_match_all('/(.)(\??)/su', $pattern, $matches, PREG_SET_ORDER);
        $tokens = array_map(static fn ($m) => [$m[1], $m[2] === '?'], $matches);

        $unknown = array_diff(array_unique(array_column($tokens, 0)), Validator::STRUCTURE_SYMBOLS);
        if ($unknown !== []) {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: unbekannte Mustersymbole '" . implode("', '", $unknown) . "' in '$pattern'.");
        }

        $fields = self::rowToFields($row, $delimiter, $enclosure);
        if ($fields === null) {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: Zeile nicht parsebar.");
        }

        $expected = count($tokens);
        if (!is_null($columns) && count($fields) !== $columns) {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: erwartet $columns Spalten, erhalten: " . count($fields));
        } elseif ($strict && count($fields) !== $expected) {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: erwartet $expected Spalten, erhalten: " . count($fields));
        } elseif (!$strict && count($fields) < $expected) {
            return self::logDebugAndReturn(false, "Strukturprüfung fehlgeschlagen: erwartet mindestens $expected Spalten, erhalten: " . count($fields));
        }

        foreach ($tokens as $index => [$symbol, $optional]) {
            $value = $fields[$index] ?? '';

            // Optionales Feld: '?'-Modifikator bzw. Alt-Kürzel 'D' erlauben leere Werte
            if (($optional || $symbol === 'D') && trim($value) === '') {
                continue;
            }

            if (!Validator::validateBySymbol($symbol, $value)) {
                return self::logDebugAndReturn(false, "Spalte $index entspricht nicht dem erwarteten Musterzeichen '$symbol' (Länge " . strlen($value) . ').');
            }
        }

        return self::logDebugAndReturn(true, "Strukturprüfung erfolgreich für Muster: '$pattern'");
    }

    /**
     * Prüft, ob die Spalten einer Zeile mit den angegebenen Mustern beginnen.
     *
     * Jedes Muster wird als Präfix-Vergleich auf die jeweilige Spalte angewendet,
     * '*' überspringt eine Spalte.
     *
     * @param array<int|string, scalar|null>|string $row Zeile als Feld-Array oder rohe CSV-Zeile
     * @param array<int, string> $patterns Die Muster für die Spalten
     * @param string      $encoding  Zeichenkodierung der Eingabe (Standard: 'UTF-8')
     * @param bool        $strict    Spaltenanzahl muss exakt der Musteranzahl entsprechen (Standard: true)
     * @param string|null $delimiter Trennzeichen für String-Eingaben (null = automatisch erkennen)
     * @param string      $enclosure Enclosure-Zeichen für String-Eingaben
     */
    public static function matchColumns(array|string $row, array $patterns, string $encoding = 'UTF-8', bool $strict = true, ?string $delimiter = null, string $enclosure = '"'): bool {
        if (empty($patterns)) {
            return self::logDebugAndReturn(false, "matchColumns erwartet mindestens ein Muster.");
        }

        $fields = self::rowToFields($row, $delimiter, $enclosure);
        if ($fields === null || $fields === []) {
            return self::logDebugAndReturn(false, "matchColumns erwartet eine nicht-leere Zeile.");
        }

        if (implode('', $fields) === '') {
            return self::logDebugAndReturn(false, "Leere Zeile erkannt, kein Vergleich notwendig.");
        } elseif ($strict && count($fields) !== count($patterns)) {
            return self::logDebugAndReturn(false, "Spaltenanzahl (" . count($fields) . ") entspricht nicht der Musteranzahl (" . count($patterns) . ").");
        } elseif (!$strict && count($fields) < count($patterns)) {
            return self::logDebugAndReturn(false, "Spaltenanzahl (" . count($fields) . ") ist kleiner als die Musteranzahl (" . count($patterns) . ").");
        }

        foreach (array_values($patterns) as $index => $pattern) {
            $pattern = (string) $pattern;
            if ($pattern === '*') {
                continue;
            }

            $cell = $fields[$index] ?? '';
            // Encoding berücksichtigen
            $cellUtf8 = mb_convert_encoding($cell, 'UTF-8', $encoding);
            if ($cellUtf8 === false) {
                $cellUtf8 = $cell;
            }
            $patternQuoted = preg_quote($pattern, '/');

            if (!preg_match("/^$patternQuoted/", $cell) && !preg_match("/^$patternQuoted/", $cellUtf8)) {
                return self::logDebugAndReturn(false, "Muster nicht gefunden: »" . $pattern . "« in Spalte[$index] (Länge " . strlen($cell) . ').');
            }
        }

        return self::logDebugAndReturn(true, "Alle Muster erfolgreich in den Spalten gefunden.");
    }

    /**
     * Entfernt das Excel-Textpräfix (führendes einfaches Anführungszeichen) von numerischen Werten.
     *
     * Excel verwendet ein führendes `'` um Zellen als Text zu kennzeichnen.
     * Beim CSV-Export können negative Zahlen als `'-902.36'` erscheinen.
     * Diese Methode entfernt solche Anführungszeichen, damit der Wert korrekt geparst werden kann.
     *
     * Beispiele:
     * - `'-902.36'` -> `-902.36`
     * - `'123`      -> `123`
     * - `'-1.234,56'` -> `-1.234,56`
     * - `hello`     -> `hello` (unverändert, kein Anführungszeichen)
     *
     * @param string $value Der zu bereinigende Wert.
     * @return string Der bereinigte Wert oder der Originalwert wenn kein Textpräfix vorhanden.
     */
    public static function stripExcelTextPrefix(string $value): string {
        if ($value === '' || $value === "'") {
            return $value;
        }

        // Führendes ' entfernen wenn Rest numerisch aussieht
        if (str_starts_with($value, "'")) {
            $stripped = substr($value, 1);
            // Trailing ' ebenfalls entfernen falls vorhanden
            if (str_ends_with($stripped, "'")) {
                $stripped = substr($stripped, 0, -1);
            }
            // Nur übernehmen wenn der Rest wie eine Zahl aussieht (mit optionalen Trennern)
            $check = str_replace(['.', ',', ' ', '-', '+'], '', $stripped);
            if ($check !== '' && ctype_digit($check)) {
                static::logInfo("Excel Textpräfix gefunden. Wurde die Datei bearbeitet?");
                return $stripped;
            }
        }

        return $value;
    }

    /**
     * Entfernt eine führende Excel-Hinweiszeile `sep=X` (z.B. "sep=;") vom CSV-Rohinhalt.
     *
     * Excel (und Exporte wie FRITZ!Box/AnyDesk) stellen dem Header eine Zeile
     * voran, die das Trennzeichen benennt – generische CSV-Leser hielten sie
     * sonst für die Kopfzeile. Regeln:
     * - `sep=` ohne Beachtung der Groß-/Kleinschreibung, X genau ein Zeichen
     *   (auch ein UTF-8-Mehrbytezeichen oder Tab), danach nur Leerzeichen/Tabs.
     * - Zeilenende `\r\n`, `\n`, `\r` oder Inhaltsende; direkt folgende
     *   Leerzeilen sowie Leerraum vor der Hinweiszeile werden mit entfernt.
     * - Ein UTF-8-BOM vor der Hinweiszeile wird mit entfernt.
     * - Ohne Hinweiszeile bleibt die Eingabe byte-gleich (inkl. BOM).
     *
     * @param string      $raw       Der CSV-Rohinhalt.
     * @param string|null $delimiter Wird auf das angegebene Trennzeichen X gesetzt, sonst null.
     * @return string Der Inhalt ohne Hinweiszeile.
     */
    public static function stripExcelSeparatorHint(string $raw, ?string &$delimiter = null): string {
        $delimiter = null;

        $char = '(?:[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}|[^\r\n])';
        $pattern = '/^(?:\xEF\xBB\xBF)?\s*sep=(' . $char . ')[ \t]*(?:\r\n|\n|\r|\z)(?:[ \t]*(?:\r\n|\n|\r))*/i';

        if (preg_match($pattern, $raw, $matches) !== 1) {
            return $raw;
        }

        $delimiter = $matches[1];
        self::logDebug("Excel-Hinweiszeile 'sep=$delimiter' entfernt.");

        return substr($raw, strlen($matches[0]));
    }

    /**
     * Encodiert einen einzelnen CSV-Feldwert (RFC 4180) für die Ausgabe.
     *
     * Gegenstück zu {@see parseField()}. Das Quoting-Verhalten steuert
     * {@see QuotingStyle}:
     * - {@see QuotingStyle::MINIMAL}: Nur quoten, wenn das Feld Trennzeichen,
     *   Enclosure oder Zeilenumbruch (\n / \r) enthält; Enclosures werden verdoppelt.
     * - {@see QuotingStyle::ALWAYS}: Jedes Feld wird immer umschlossen.
     * - {@see QuotingStyle::FPUTCSV}: Byte-kompatibel zu PHPs fputcsv(): quotet
     *   zusätzlich bei Escape-Zeichen ($escape), Tab (\t) und Leerzeichen;
     *   Enclosures werden nur verdoppelt, wenn sie NICHT unmittelbar auf das
     *   Escape-Zeichen folgen (fputcsv-Escape-Semantik). Byte-Parität gilt für
     *   Ein-Zeichen-Delimiter/-Enclosure/-Escape ($escape = '' entspricht
     *   fputcsv mit deaktiviertem Escape).
     *
     * Ist $enclosure leer, wird der Wert unverändert zurückgegeben.
     *
     * @param string            $value     Der zu encodierende Feldwert.
     * @param string            $delimiter Das Spaltentrennzeichen.
     * @param string            $enclosure Das Enclosure-Zeichen ('' = kein Quoting).
     * @param bool|QuotingStyle $quoting   Quoting-Strategie. Bool ist der rückwärtskompatible
     *                                     Alias des früheren $forceEnclosure-Parameters
     *                                     (true = ALWAYS, false = MINIMAL) und gilt als deprecated.
     * @param string            $escape    Escape-Zeichen für QuotingStyle::FPUTCSV
     *                                     (Standard '\\' wie bei fputcsv; '' = kein Escape).
     * @return string                      Das encodierte Feld.
     */
    public static function encodeField(string $value, string $delimiter = ',', string $enclosure = '"', bool|QuotingStyle $quoting = QuotingStyle::MINIMAL, string $escape = '\\', bool $guardFormulaInjection = false): string {
        if ($guardFormulaInjection) {
            $value = self::neutralizeFormulaInjection($value);
        }

        if ($enclosure === '') {
            return $value;
        }

        $style = is_bool($quoting) ? ($quoting ? QuotingStyle::ALWAYS : QuotingStyle::MINIMAL) : $quoting;

        if ($style === QuotingStyle::FPUTCSV) {
            return self::encodeFieldFputcsv($value, $delimiter, $enclosure, $escape);
        }

        $needsEnclosure = $style === QuotingStyle::ALWAYS
            || str_contains($value, $delimiter)
            || str_contains($value, $enclosure)
            || str_contains($value, "\n")
            || str_contains($value, "\r");

        if (!$needsEnclosure) {
            return $value;
        }

        return $enclosure . str_replace($enclosure, $enclosure . $enclosure, $value) . $enclosure;
    }

    /**
     * Entschärft Spreadsheet-Formel-Injection (CWE-1236): Werte, die mit
     * einem der Präfixe beginnen, werden mit einem führenden Apostroph
     * versehen, damit Excel/LibreOffice sie als Text und nicht als Formel
     * interpretieren. Opt-in über $guardFormulaInjection von
     * {@see encodeField()}/{@see encodeLine()}; für Exporte aus nicht
     * vertrauenswürdigen Daten empfohlen.
     *
     * Die Präfixliste ist überschreibbar, weil sie eine Abwägung ist und
     * keine Konstante der Welt: {@see FORMULA_PREFIXES} folgt der
     * OWASP-Empfehlung inklusive Tab/CR, aber ein Export, der Telefonnummern
     * im Format „+49 …" enthält, will `+` womöglich nicht entschärfen — sonst
     * steht in jeder Zelle ein Apostroph, den niemand erklären kann.
     *
     * @param list<string>|null $prefixes Eigene Präfixliste (null = {@see FORMULA_PREFIXES}).
     * @param bool $ignoreLeadingWhitespace Prüft das erste Zeichen nach ltrim().
     */
    public static function neutralizeFormulaInjection(string $value, ?array $prefixes = null, bool $ignoreLeadingWhitespace = false): string {
        $candidate = $ignoreLeadingWhitespace ? ltrim($value) : $value;
        if ($candidate === '') {
            return $value;
        }

        return in_array($candidate[0], $prefixes ?? self::FORMULA_PREFIXES, true)
            ? "'" . $value
            : $value;
    }

    /**
     * Encodiert ein Feld byte-kompatibel zu PHPs fputcsv().
     *
     * Nachbildung der fputcsv-Schreiblogik (php_fputcsv, ext/standard/file.c):
     * Gequotet wird, wenn das Feld Delimiter, Enclosure, Escape-Zeichen,
     * \n, \r, \t oder Leerzeichen enthält. Beim Schreiben wird ein Enclosure
     * nur verdoppelt, wenn es nicht unmittelbar auf das Escape-Zeichen folgt.
     *
     * @param string $value     Der zu encodierende Feldwert.
     * @param string $delimiter Das Spaltentrennzeichen (1 Zeichen).
     * @param string $enclosure Das Enclosure-Zeichen (1 Zeichen).
     * @param string $escape    Das Escape-Zeichen (1 Zeichen, '' = kein Escape).
     * @return string           Das encodierte Feld.
     */
    private static function encodeFieldFputcsv(string $value, string $delimiter, string $enclosure, string $escape): string {
        $needsEnclosure = str_contains($value, $delimiter)
            || str_contains($value, $enclosure)
            || ($escape !== '' && str_contains($value, $escape))
            || str_contains($value, "\n")
            || str_contains($value, "\r")
            || str_contains($value, "\t")
            || str_contains($value, ' ');

        if (!$needsEnclosure) {
            return $value;
        }

        $result = $enclosure;
        $escaped = false;
        $len = strlen($value);

        for ($i = 0; $i < $len; $i++) {
            $char = $value[$i];
            if ($escape !== '' && $char === $escape) {
                $escaped = true;
            } elseif (!$escaped && $char === $enclosure) {
                $result .= $enclosure; // Enclosure verdoppeln (RFC-4180-Escape)
            } else {
                $escaped = false;
            }
            $result .= $char;
        }

        return $result . $enclosure;
    }

    /**
     * Encodiert eine komplette CSV-Zeile aus Feldwerten (ohne Zeilenumbruch).
     *
     * Nutzt {@see encodeField()} je Feld und verbindet mit dem Trennzeichen.
     * `null`-Werte werden zu ''. Für streamende Exporte den Zeilenumbruch
     * (z. B. "\r\n") selbst anhängen.
     *
     * Terminator-Konvention: fputcsv() hängt standardmäßig "\n" an die Zeile an,
     * encodeLine() bewusst NICHT. Für Byte-Parität mit fputcsv() daher
     * encodeLine(..., QuotingStyle::FPUTCSV) . "\n" verwenden.
     *
     * @param array<int|string, scalar|null> $fields    Feldwerte in Spaltenreihenfolge.
     * @param string                         $delimiter Das Spaltentrennzeichen.
     * @param string                         $enclosure Das Enclosure-Zeichen.
     * @param bool|QuotingStyle              $quoting   Quoting-Strategie (bool = deprecated
     *                                                  Alias für $forceEnclosure, s. {@see encodeField()}).
     * @param string                         $escape    Escape-Zeichen für QuotingStyle::FPUTCSV.
     * @param bool                           $guardFormulaInjection Entschärft Spreadsheet-Formeln
     *                                                  (CWE-1236) in JEDEM Feld der Zeile. Default aus:
     *                                                  Der Guard verändert Werte, das darf nur auf
     *                                                  ausdrücklichen Wunsch geschehen — eine Kopfzeile
     *                                                  oder ein Maschinenformat will ihn nicht.
     * @param list<string>|null              $formulaPrefixes Eigene Präfixliste (null = {@see FORMULA_PREFIXES}).
     * @param bool                           $ignoreLeadingWhitespace Prüft nach ltrim(); strenger, weil
     *                                                  manche Tabellenprogramme führende Leerzeichen
     *                                                  beim Import verwerfen.
     * @return string                                   Die encodierte Zeile ohne Zeilenumbruch.
     */
    public static function encodeLine(array $fields, string $delimiter = ',', string $enclosure = '"', bool|QuotingStyle $quoting = QuotingStyle::MINIMAL, string $escape = '\\', bool $guardFormulaInjection = false, ?array $formulaPrefixes = null, bool $ignoreLeadingWhitespace = false): string {
        $parts = [];
        foreach (array_values($fields) as $value) {
            $field = $value === null ? '' : (string) $value;
            if ($guardFormulaInjection) {
                $field = self::neutralizeFormulaInjection($field, $formulaPrefixes, $ignoreLeadingWhitespace);
            }
            $parts[] = self::encodeField($field, $delimiter, $enclosure, $quoting, $escape);
        }

        return implode($delimiter, $parts);
    }
}
