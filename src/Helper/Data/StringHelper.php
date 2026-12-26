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

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\{CaseType, CountryCode, SearchMode};
use CommonToolkit\Helper\Data\HTML\HTMLSanitizer;
use CommonToolkit\Helper\Shell\ShellChardet;
use DateTimeImmutable;
use ERRORToolkit\Traits\ErrorLog;
use Throwable;

class StringHelper {
    use ErrorLog;

    public const REGEX_ALLOWED_EXTRAS = ' .,:;!?()"„“«»‚‘’“”€$£¥+=*%&@#<>|^~{}—–…·\-\[\]\/\'' . "\t\\\\";

    // BOM (Byte Order Mark) Konstanten
    public const BOM_UTF8 = "\xEF\xBB\xBF";
    public const BOM_UTF16_BE = "\xFE\xFF";
    public const BOM_UTF16_LE = "\xFF\xFE";
    public const BOM_UTF32_BE = "\x00\x00\xFE\xFF";
    public const BOM_UTF32_LE = "\xFF\xFE\x00\x00";

    /** Standard-Wahrheitswerte für {@see parseBool()} (kleingeschrieben, getrimmt). */
    public const PARSE_BOOL_TRUTHY = ['1', 'true', 'yes', 'y', 'on', 'ja', 'j', 'wahr', 'x', 'oui', 'si', 'sì', 'sí', 'vero', 'verdadero', 'active', 'aktiv'];

    /** Standard-Falschwerte für {@see parseBool()} (kleingeschrieben, getrimmt). */
    public const PARSE_BOOL_FALSY = ['0', 'false', 'no', 'n', 'off', 'nein', 'falsch', 'non', 'falso', 'inactive', 'inaktiv'];

    /**
     * Prüft ob ein String null oder leer ist.
     *
     * @param string|null $value Der zu prüfende Wert.
     * @return bool True wenn null oder leerer String.
     *
     * @phpstan-assert-if-false non-empty-string $value
     */
    public static function isNullOrEmpty(?string $value): bool {
        return $value === null || $value === '';
    }

    /**
     * Getrimmter Text oder null, wenn nichts übrig bleibt — für Formular-,
     * Import- und Konfigurationswerte, bei denen "leer" "nicht angegeben" heißt.
     *
     * Beispiele: "  Text " -> "Text", "   " -> null, null -> null, 5 -> "5",
     * [] -> null.
     *
     * @param mixed $value Skalar, Stringable oder null; alles andere ergibt null.
     * @return non-empty-string|null
     */
    public static function trimToNull(mixed $value): ?string {
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Konvertiert einen UTF-8-String in ISO-8859-1.
     *
     * @param string $string Der zu konvertierende String.
     * @return string Der konvertierte String.
     */
    public static function utf8ToIso8859_1(string $string): string {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $string);
        if ($converted !== false) {
            return $converted;
        }

        // Fallback: manuelle Konvertierung
        $result = '';
        $len = strlen($string);
        for ($i = 0; $i < $len; $i++) {
            $char = $string[$i];
            $ord = ord($char);

            if ($ord < 0x80) {
                $result .= $char;
            } elseif (($ord & 0xE0) === 0xC0 && $i + 1 < $len) {
                $next = ord($string[++$i]);
                $code = (($ord & 0x1F) << 6) | ($next & 0x3F);
                $result .= $code < 256 ? chr($code) : '?';
            } elseif (($ord & 0xF0) === 0xE0) {
                $i += 2;
                $result .= '?';
            } elseif (($ord & 0xF8) === 0xF0) {
                $i += 3;
                $result .= '?';
            } else {
                $result .= '?';
            }
        }
        return $result;
    }

    /**
     * Konvertiert einen String von einer Kodierung in eine andere.
     *
     * @param string|null $text Der zu konvertierende Text.
     * @param string $from Die Quellkodierung (Standard: 'UTF-8').
     * @param string $to Die Zielkodierung (Standard: '437').
     * @param bool $translit Optional: Transliterierung aktivieren (Standard: false).
     * @return string Der konvertierte Text.
     */
    public static function convertEncoding(?string $text, string $from = 'UTF-8', string $to = '437', bool $translit = false): string {
        if ($text === null || trim($text) === '') {
            return '';
        }
        if ($from === '') {
            return $text;
        }

        if (stripos($from, 'UTF-8') === 0) {
            $from = 'UTF-8';
        }
        $from = self::iconvEncodingName($from);
        $to = self::iconvEncodingName($to);

        $converted = @iconv($from, $to, $text);

        if ($converted === false && $translit) {
            $converted = @iconv($from, "$to//TRANSLIT", $text);
        }

        if ($converted === false) {
            $converted = @iconv($from, "$to//TRANSLIT//IGNORE", $text);
        }

        if ($converted === false) {
            return self::logDebugAndReturn($text, "Konvertierung von '$text' von '$from' nach '$to' fehlgeschlagen.");
        }

        return $converted;
    }

    /**
     * Normalisiert Encoding-Namen für konsistente Verwendung mit iconv.
     *
     * Behandelt verschiedene Schreibweisen für DOS-Zeichensätze:
     * - CP437, IBM437, 437 -> CP437
     * - CP850, IBM850, 850 -> CP850
     * - CP1252, Windows-1252 -> Windows-1252
     * - MACROMAN, x-mac-roman, MACINTOSH, MAC -> MacRoman
     *
     * @param string $encoding Der Encoding-Name
     * @return string Der normalisierte Encoding-Name
     */
    public static function normalizeEncodingName(string $encoding): string {
        $encoding = strtoupper(trim($encoding));

        return match ($encoding) {
            // DOS-Zeichensätze (US)
            'CP437', 'IBM437', '437', 'DOS', 'OEM-US', 'OEM437' => 'CP437',
            // DOS-Zeichensätze (Multilingual Latin I)
            'CP850', 'IBM850', '850', 'DOS-LATIN1' => 'CP850',
            // DOS-Zeichensätze (Latin 2)
            'CP852', 'IBM852', '852' => 'CP852',
            // Windows-Zeichensätze
            'CP1252', 'WINDOWS-1252', 'WIN-1252' => 'Windows-1252',
            'CP1250', 'WINDOWS-1250', 'WIN-1250' => 'Windows-1250',
            // Mac OS Roman (chardet meldet "MacRoman"; iconv kennt nur MACINTOSH/MAC, {@see iconvEncodingName()})
            'MACROMAN', 'MAC-ROMAN', 'X-MAC-ROMAN', 'MACINTOSH', 'MAC', 'CSMACINTOSH' => 'MacRoman',
            // ISO-Zeichensätze
            'LATIN1', 'LATIN-1', 'ISO-8859-1', 'ISO8859-1' => 'ISO-8859-1',
            'LATIN9', 'LATIN-9', 'ISO-8859-15', 'ISO8859-15' => 'ISO-8859-15',
            // UTF-8 Varianten
            'UTF8', 'UTF-8' => 'UTF-8',
            // Sonst unverändert zurückgeben
            default => $encoding,
        };
    }

    /**
     * Der Name eines Encodings fuer iconv: MacRoman heisst dort MACINTOSH
     * (mbstring kennt es gar nicht), ein Zusatz wie "//TRANSLIT" bleibt.
     * Bisher wurde "MACROMAN" (chardet "MacRoman", normalisiert) nicht
     * gewandelt, die Rohbytes blieben ungueltiges UTF-8 (ckonverter 23.10.2026).
     */
    private static function iconvEncodingName(string $encoding): string {
        $suffix = '';
        $position = strpos($encoding, '//');
        if ($position !== false) {
            $suffix = substr($encoding, $position);
            $encoding = substr($encoding, 0, $position);
        }

        return (self::normalizeEncodingName($encoding) === 'MacRoman' ? 'MACINTOSH' : $encoding) . $suffix;
    }

    /**
     * Prüft, ob ein Encoding von mb_convert_encoding unterstützt wird.
     *
     * @param string $encoding Der Encoding-Name
     * @return bool True wenn mb_* das Encoding unterstützt
     */
    public static function isMbEncodingSupported(string $encoding): bool {
        $encoding = strtoupper(trim($encoding));
        // DOS-Codepages werden von mb_* nicht unterstützt
        $unsupported = ['CP437', 'IBM437', '437', 'CP850', 'IBM850', '850', 'CP852', 'IBM852', '852', 'CP865', 'IBM865', '865'];
        if (in_array($encoding, $unsupported, true)) {
            return false;
        }

        // Nur Encodings zulassen, die mbstring tatsächlich kennt (inkl. Aliase) —
        // mb_convert_encoding() wirft seit PHP 8 sonst einen ValueError
        // (z. B. bei chardet-Fehlerkennungen wie "JOHAB").
        static $known = null;
        if ($known === null) {
            $known = [];
            // Pseudo-Encodings melden bei mb_encoding_aliases() Deprecations (PHP 8.3+)
            $pseudo = ['BASE64', 'QUOTED-PRINTABLE', 'UUENCODE', 'HTML-ENTITIES'];
            foreach (mb_list_encodings() as $enc) {
                $known[] = strtoupper($enc);
                if (in_array(strtoupper($enc), $pseudo, true)) {
                    continue;
                }
                foreach (mb_encoding_aliases($enc) as $alias) {
                    $known[] = strtoupper($alias);
                }
            }
        }

        return in_array($encoding, $known, true);
    }

    /** Ein gueltiges UTF-8-Zeichen aus zwei bis vier Bytes (ohne ASCII) */
    private const UTF8_MULTIBYTE_CHAR = '[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    /** Ab dieser Laenge wertet die Heuristik nur Fenster um die Legacy-Bytes */
    private const LEGACY_SAMPLE_THRESHOLD = 262144;

    /** Hoechstzahl der Fenster und Kontext je Seite eines Legacy-Bytes */
    private const LEGACY_SAMPLE_WINDOWS = 4000;
    private const LEGACY_SAMPLE_CONTEXT = 24;

    /**
     * Die Buchstaben des tuerkischen Alphabets jenseits von ASCII in
     * ISO-8859-9/Windows-1254 (Regex-Zeichenklasse): Â Ç Î Ğ Ö Û Ü İ Ş â ç î ğ
     * ö û ü ı ş ({@see isTurkishEvidence()}).
     */
    private const TURKISH_LETTER_BYTES = '\xC2\xC7\xCE\xD0\xD6\xDB\xDC\xDD\xDE\xE2\xE7\xEE\xF0\xF6\xFB\xFC\xFD\xFE';

    /** Ein Buchstabe in einer Latin-Lesart: ASCII oder 0xC0-0xFF ohne Mal- und Geteiltzeichen */
    private const LATIN1_LETTER = '[A-Za-z\xC0-\xD6\xD8-\xF6\xF8-\xFF]';

    /**
     * Bytes, ohne die {@see refineLatinEncoding()} an Windows-1252/ISO-8859-1
     * nichts aendern kann: 0xA4 (Euro-Regel) und 0xFD (Tuerkisch).
     */
    public const LATIN_REFINE_BYTES = "\xA4\xFD";

    /** Latin-Varianten mit Grundform ISO-8859-1 bzw. Windows-1252 ({@see latinVariantBase()}) */
    private const LATIN_VARIANTS_ISO = [2, 3, 4, 9, 10, 13, 14, 16];
    private const LATIN_VARIANTS_WINDOWS = [1250, 1254, 1257, 1258];

    /**
     * Deutsche Umlaute als Bytes (Regex-Zeichenklasse): Ä, Ö, Ü, ß, ä, ö, ü in
     * Latin-1 und die Umlaute der DOS-Codepage 850 aus 0x80-0x9F (ü 0x81,
     * ä 0x84, Ä 0x8E, ö 0x94, Ö 0x99, Ü 0x9A) - dort tragen ISO-8859-x
     * Steuerzeichen, Windows-125x Satzzeichen oder nichts.
     */
    private const GERMAN_LETTER_BYTES = '\xC4\xD6\xDC\xDF\xE4\xF6\xFC\x81\x84\x8E\x94\x99\x9A';

    /**
     * UTF-8-Zeichen, die neben einem ASCII-Buchstaben UTF-8-Teile eines
     * gemischten Texts belegen ({@see isUtf8WithLegacyBytes()}): ein
     * Latin-Buchstabe U+00C0-U+017F (ohne Mal- und Geteiltzeichen, Leitbyte
     * 0xC3-0xC5), ein C1-Steuerzeichen (0xC2 0x80-0x9F) oder ein
     * typografisches Zeichen der Windows-1252-Lesart (U+2013-U+203A, U+2122).
     * Die letzten beiden und "Z"/"s" mit Hacek traegt doppelt kodierter
     * DOS-Text (CP850 als Windows-1252 gelesen und UTF-8 geschrieben:
     * "ANNUIT" + U+017D + "T", "F" + U+0081 + "r", "Gesch" + U+201E + "ft").
     * In den Legacy-Kodierungen sind diese Bytefolgen kein Wortteil: Latin-1
     * "A" mit Tilde, Trema, Ring oder Zirkumflex + Satzzeichen, "a" mit
     * Zirkumflex + Euro + Satzzeichen, DOS Rahmenzeichen + Buchstabe.
     */
    private const UTF8_CHAR_EVIDENCE = '\xC3[\x80-\x96\x98-\xB6\xB8-\xBF]|[\xC4\xC5][\x80-\xBF]|\xC2[\x80-\x9F]|\xE2\x80[\x93-\xBA]|\xE2\x84\xA2';

    /** Ein Belegzeichen ({@see UTF8_CHAR_EVIDENCE}) neben einem ASCII-Buchstaben; reicht ueber hoechstens vier Bytes */
    private const UTF8_CHAR_IN_WORD = '/[A-Za-z](?:' . self::UTF8_CHAR_EVIDENCE . ')|(?:' . self::UTF8_CHAR_EVIDENCE . ')[A-Za-z]/';

    /**
     * CJK-Mehrbyte-Kodierungen (Namen gross, ohne Trennzeichen), die chardet
     * auch fuer deutsche DOS-/Latin-Texte meldet ({@see refineMultibyteEncoding()}).
     */
    private const CJK_MULTIBYTE_ENCODINGS = [
        'SHIFTJIS', 'SJIS', 'CP932', 'MS932', 'WINDOWS31J', 'EUCJP', 'EUCKR', 'CP949', 'UHC', 'JOHAB',
        'GB2312', 'GBK', 'CP936', 'GB18030', 'EUCCN', 'BIG5', 'CP950', 'EUCTW', 'BIG5HKSCS',
    ];

    /** Ein Legacy-Rest ({@see isSparseLegacyRest()}) ist hoechstens jedes hundertste Byte */
    private const SPARSE_LEGACY_REST_RATIO = 100;

    /** mbstring-Namen der CJK-Kodierungen, die mbstring unter dem chardet-Namen nicht findet */
    private const CJK_MB_NAMES = ['SHIFTJIS' => 'SJIS', 'BIG5' => 'BIG-5', 'GB2312' => 'EUC-CN', 'GBK' => 'CP936'];

    /**
     * Typografische Latin-1-Zeichen (Guillemets 0xAB/0xBB, Grad 0xB0,
     * Paragraf 0xA7, Akut 0xB4): ausserhalb eines Worts und ohne Legacy-Byte
     * daneben stehen sie fuer Latin-1/Windows-1252 - in CP852/CP850 waeren es
     * Buchstaben im Wort oder Rahmen-/Schattierungszeichen in Folge.
     */
    private const LATIN1_TYPOGRAPHIC_BYTES = [0xA7, 0xAB, 0xB0, 0xB4, 0xBB];

    /** Leitbytes der Zeichen beider Mojibake-Klassen in UTF-8 ({@see repairMojibake()}) */
    private const MOJIBAKE_LEAD_BYTES = "\xC2\xC3\xC5\xE2";

    /**
     * @var array{latinBytes: array<string, string>, utf8Sequence: string, dos: array<string, array{0: string, 1: string}>, dosClass: string}|null
     *      Tabellen der Mojibake-Reparatur ({@see mojibakeTables()})
     */
    private static ?array $mojibakeTables = null;

    /** @var array<string, string> Unterscheidende Bytes je Latin-Variante ({@see latinVariantBytes()}) */
    private static array $latinVariantBytes = [];

    /**
     * Stichprobe fuer die Legacy-Heuristik: kurze Texte ganz, lange nur die
     * Fenster um die ersten Legacy-Bytes. Die Heuristik braucht den
     * Buchstabenkontext, nicht die ganze Datei; ohne Grenze kostete eine
     * grosse Kundendatei (100 MB) allein fuer die Erkennung Minuten.
     */
    private static function legacyByteSample(string $text): string {
        if (strlen($text) <= self::LEGACY_SAMPLE_THRESHOLD) {
            return $text;
        }

        $windows = [];
        $offset = 0;
        $length = strlen($text);
        while (count($windows) < self::LEGACY_SAMPLE_WINDOWS
            && preg_match('/[\x80-\xFF]/', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $position = (int) $match[0][1];
            $start = max($offset, $position - self::LEGACY_SAMPLE_CONTEXT);
            $end = min($length, $position + self::LEGACY_SAMPLE_CONTEXT + 1);
            $windows[] = substr($text, $start, $end - $start);
            $offset = $end;
        }

        return implode("\n", $windows);
    }

    /**
     * Legacy-Encoding der ungueltigen Bytes eines (gemischten) UTF-8-Texts.
     *
     * Die Encoding-Erkennung prueft nur den Dateianfang; ist er reines ASCII,
     * galten spaetere Legacy-Bytes fest als Windows-1252. Eine CP850-Datei
     * (DATEV-ASCII aus DOS-Programmen, v1-Bankumsaetze) wurde so zu
     * "Gesch" + 0x84 als Windows-1252-Anfuehrungszeichen + "ft" statt "Geschaeft". Gueltige UTF-8-Zeichen werden vor der
     * Heuristik durch einen Buchstaben ersetzt, damit ihre Bytes nicht als
     * Legacy-Zeichen zaehlen und der Buchstabenkontext erhalten bleibt.
     *
     * @param string $text Text mit ungueltigen UTF-8-Bytes
     * @param string $fallback Encoding, wenn die Bytes nicht unterscheidbar sind
     */
    public static function legacyEncodingOfInvalidBytes(string $text, string $fallback = 'Windows-1252'): string {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $fallback;
        }

        $stripped = preg_replace('/(?:' . self::UTF8_MULTIBYTE_CHAR . ')++/', 'a', $text);
        $detected = $stripped !== null ? self::detectLegacyEncoding(self::legacyByteSample($stripped)) : null;

        return ($detected === null || $detected === 'UTF-8') ? $fallback : $detected;
    }

    /**
     * Repariert ungueltige UTF-8-Bytefolgen in einem sonst als UTF-8/ASCII
     * gelesenen Text: jedes Byte, das keine gueltige UTF-8-Folge bildet, wird
     * als Zeichen des Legacy-Encodings (Standard Windows-1252) gelesen.
     * Gueltige UTF-8-Zeichen bleiben unveraendert, auch in gemischten Dateien.
     *
     * Hintergrund: die Encoding-Erkennung prueft nur den Dateianfang. Eine
     * Latin-1-Datei, deren erstes Sonderzeichen hinter dieser Stichprobe steht,
     * galt als ASCII; das rohe Byte (z. B. 0xDC fuer "Ue") wurde spaeter beim
     * Umkodieren zu "?" (agree21-Export: "G?NTER" statt "GUENTER").
     *
     * @param string $text Der zu pruefende Text
     * @param string|null $legacyEncoding Encoding fuer die ungueltigen Bytes; null =
     *        aus den ungueltigen Bytes selbst bestimmen ({@see legacyEncodingOfInvalidBytes()})
     * @return string Gueltiges UTF-8
     */
    public static function repairInvalidUtf8(string $text, ?string $legacyEncoding = 'Windows-1252'): string {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $legacyEncoding ??= self::legacyEncodingOfInvalidBytes($text);
        $valid = '(?:[\x00-\x7F]|' . self::UTF8_MULTIBYTE_CHAR . ')';

        // Possessiv (++): der gierige Lauf ueber eine lange gueltige Strecke
        // legte je Zeichen einen Ruecksetzpunkt an und brach ab ~16 KB mit
        // "JIT stack limit exhausted" ab - dann ersetzte mb_scrub() jedes
        // Legacy-Byte durch "?" ("Abrechnungsgeb?hr" in einem MT940 mit dem
        // Umlaut hinter der Encoding-Stichprobe, ckonverter 22.10.2026).
        $repaired = preg_replace_callback(
            '/(' . $valid . '++)|([\x80-\xFF])/s',
            static fn (array $m): string => isset($m[2]) ? self::convertToUtf8($m[2], $legacyEncoding) : $m[1],
            $text
        );

        return ($repaired !== null && mb_check_encoding($repaired, 'UTF-8')) ? $repaired : mb_scrub($text, 'UTF-8');
    }

    /**
     * Repariert doppelt kodierten Text ("Mojibake") je physischer Zeile,
     * konservativ. Zwei Fehlerklassen, je Zeile hoechstens eine:
     *
     *  1. UTF-8 als Windows-1252/ISO-8859-1 gelesen und als UTF-8 geschrieben
     *     ("Ã¼" fuer "ue", "ÃŸ" fuer "ss", "â‚¬" fuer Euro; SumUp
     *     Transaktionsbericht 2025, ckonverter C3). Kandidat ist nur eine
     *     vollstaendige Folge aus Start- und Folgezeichen der Lesart (die
     *     Zeichen der Bytes C2-F4 bzw. 80-BF), deren Rueckwandlung genau ein
     *     gueltiges UTF-8-Zeichen ergibt. Eine Zeile wird nur repariert, wenn
     *     eine Folge zu einem Buchstaben oder Waehrungszeichen wird; "JOÃO" ist
     *     keine Folge und bleibt.
     *  2. DOS-Text (CP850, CP437) als Windows-1252/ISO-8859-1 gelesen und als
     *     UTF-8 geschrieben ({@see repairDosAsLatinLine()}; v1-Ausgabe
     *     brbgruppe, ckonverter P2): "Gesch" + U+201E + "ft", "F" + U+0081 +
     *     "r", "ANNUIT" + U+017D + "T", "EINZEL" + U+0161 + "BERWEISUNG" - nur
     *     die deutschen Umlaute und das Eszett, nur im Wort und nur in einer
     *     Zeile mit sicherem Beleg.
     *
     * Zeilenenden und Zeilenzahl bleiben; ohne Treffer kommt der Text
     * unveraendert (dieselbe Zeichenkette) zurueck, ungueltiges UTF-8 ebenso.
     * Die Tabellen werden aus den Zeichentabellen abgeleitet, nicht getippt.
     */
    public static function repairMojibake(string $text): string {
        // Jedes Zeichen beider Klassen beginnt in UTF-8 mit C2, C3, C5 oder E2
        if ($text === '' || strpbrk($text, self::MOJIBAKE_LEAD_BYTES) === false) {
            return $text;
        }

        $tables = self::mojibakeTables();
        $repaired = preg_replace_callback(
            '/^[^\n]*?(?:' . $tables['utf8Sequence'] . '|' . $tables['dosClass'] . ')[^\n]*$/mu',
            static fn (array $m): string => self::repairMojibakeLine($m[0]),
            $text,
        );

        return $repaired ?? $text;
    }

    /** Repariert eine einzelne Zeile (ohne Zeilenumbruch), siehe {@see repairMojibake()}. */
    public static function repairMojibakeLine(string $line): string {
        if ($line === '' || strpbrk($line, self::MOJIBAKE_LEAD_BYTES) === false || !mb_check_encoding($line, 'UTF-8')) {
            return $line;
        }

        $repaired = self::repairUtf8AsLatinLine($line);

        return $repaired !== $line ? $repaired : self::repairDosAsLatinLine($line);
    }

    /** Klasse 1 von {@see repairMojibake()}: UTF-8 als Windows-1252/ISO-8859-1 gelesen. */
    private static function repairUtf8AsLatinLine(string $line): string {
        $tables = self::mojibakeTables();
        $typical = false;
        $repaired = preg_replace_callback(
            '/' . $tables['utf8Sequence'] . '/u',
            static function (array $m) use (&$typical, $tables): string {
                $bytes = '';
                foreach (mb_str_split($m[0], 1, 'UTF-8') as $char) {
                    if (!isset($tables['latinBytes'][$char])) {
                        return $m[0];
                    }
                    $bytes .= $tables['latinBytes'][$char];
                }
                if (!mb_check_encoding($bytes, 'UTF-8') || mb_strlen($bytes, 'UTF-8') !== 1) {
                    return $m[0];
                }
                if (preg_match('/^[\p{L}\p{Sc}]$/u', $bytes) === 1) {
                    $typical = true;
                }

                return $bytes;
            },
            $line,
        );

        return ($repaired !== null && $typical) ? $repaired : $line;
    }

    /**
     * Klasse 2 von {@see repairMojibake()}: DOS-Text (CP850/CP437) als
     * Windows-1252/ISO-8859-1 gelesen. Was ein Zeichen der Lesart sein darf,
     * bestimmt das Windows-1252-Zeichen seines Bytes:
     *  - unbelegt (0x81 "ue", U+0081): nie Text, repariert am Buchstaben;
     *  - Satzzeichen (0x84 "ae" U+201E, 0x94 "oe" U+201D, 0x99 "Oe" U+2122):
     *    repariert nur zwischen zwei Buchstaben - ein echtes
     *    Anfuehrungszeichen steht vor oder hinter einem Wort ("„S“",
     *    "“Payouts overview”"), nie darin; "Oe" am Wortanfang bleibt;
     *  - Buchstabe (0x8E "Ae" Z mit Hacek, 0x9A "Ue" s mit Hacek, 0xE1 "ss" a
     *    mit Akut): repariert nur, wo der Umlaut ins Wort passt (Gross-Umlaut
     *    nicht hinter einem Kleinbuchstaben, Eszett hinter einem Buchstaben).
     * Die ISO-8859-1-Lesart derselben Bytes (C1-Steuerzeichen U+0084, U+008E,
     * U+0094, U+0099, U+009A) folgt derselben Regel. Repariert wird eine Zeile
     * nur mit sicherem Beleg: ein Steuerzeichen oder Satzzeichen, das repariert
     * wird, oder ein Kleinbuchstabe der Lesart vor einem Grossbuchstaben in
     * einem Grossbuchstabenwort ("EINZEL" + U+0161 + "BERWEISUNG", "STRA" +
     * U+00E1 + "E"). Die Buchstaben der Lesart sind sonst echte Buchstaben
     * anderer Sprachen ("Jácomo", "Košice") und werden nur in einer belegten
     * Zeile repariert. Nachbarn zaehlen in der reparierten Lesart ("Gr" +
     * U+0081 + U+00E1 + "e").
     */
    private static function repairDosAsLatinLine(string $line): string {
        $tables = self::mojibakeTables();
        if (preg_match('/' . $tables['dosClass'] . '/u', $line) !== 1) {
            return $line;
        }

        $chars = mb_str_split($line, 1, 'UTF-8');
        $view = array_map(static fn (string $char): string => $tables['dos'][$char][0] ?? $char, $chars);
        $isLetter = static fn (?string $char): bool => $char !== null && preg_match('/^\p{L}$/u', $char) === 1;
        $isUpper = static fn (?string $char): bool => $char !== null && preg_match('/^\p{Lu}$/u', $char) === 1;
        $isLower = static fn (?string $char): bool => $char !== null && preg_match('/^\p{Ll}$/u', $char) === 1;

        $proven = false;
        $repairs = [];
        foreach ($chars as $i => $char) {
            if (!isset($tables['dos'][$char])) {
                continue;
            }
            [$german, $kind] = $tables['dos'][$char];
            $before = $view[$i - 1] ?? null;
            $after = $view[$i + 1] ?? null;
            $fits = match ($kind) {
                'control' => $isLetter($before) || $isLetter($after),
                'punctuation' => $isLetter($before) && $isLetter($after),
                // Gross-Umlaut am Wortanfang oder im Grossbuchstabenwort, Eszett hinter einem Buchstaben
                default => $isUpper($german) ? !$isLower($before) && ($isLetter($before) || $isLetter($after)) : $isLetter($before),
            };
            if (!$fits) {
                continue;
            }
            $repairs[$i] = $german;
            if ($kind !== 'letter' || preg_match('/^\p{Cc}$/u', $char) === 1
                || ($isLower($char) && $isUpper($after) && ($isUpper($before) || !$isLetter($before)))) {
                $proven = true;
            }
        }
        if (!$proven) {
            return $line;
        }
        foreach ($repairs as $i => $german) {
            $chars[$i] = $german;
        }

        return implode('', $chars);
    }

    /**
     * Tabellen der Mojibake-Reparatur ({@see repairMojibake()}), aus den
     * Zeichentabellen abgeleitet: Zeichen -> Byte der Windows-1252-/
     * ISO-8859-1-Lesart (0x80-0xFF), die Regex der Kandidatenfolgen der
     * Klasse 1, und fuer Klasse 2 Zeichen der Lesart -> [deutscher Buchstabe,
     * Art] samt Regex-Zeichenklasse.
     *
     * @return array{latinBytes: array<string, string>, utf8Sequence: string, dos: array<string, array{0: string, 1: string}>, dosClass: string}
     */
    private static function mojibakeTables(): array {
        if (self::$mojibakeTables !== null) {
            return self::$mojibakeTables;
        }

        $latinBytes = [];
        $readings = static fn (string $byte): array => array_values(array_unique([
            (string) mb_convert_encoding($byte, 'UTF-8', 'Windows-1252'),
            (string) mb_convert_encoding($byte, 'UTF-8', 'ISO-8859-1'),
        ]));
        $charsOf = static function (int $from, int $to) use (&$latinBytes, $readings): string {
            $class = '';
            for ($b = $from; $b <= $to; $b++) {
                foreach ($readings(chr($b)) as $char) {
                    $latinBytes[$char] ??= chr($b);
                    $class .= sprintf('\x{%04X}', mb_ord($char, 'UTF-8'));
                }
            }

            return '[' . $class . ']';
        };
        $cont = $charsOf(0x80, 0xBF);
        $lead2 = $charsOf(0xC2, 0xDF);
        $lead3 = $charsOf(0xE0, 0xEF);
        $lead4 = $charsOf(0xF0, 0xF4);

        $dos = [];
        $dosClass = '';
        foreach (['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü', 'ß'] as $german) {
            $byte = (string) iconv('UTF-8', 'CP850', $german);
            // Die Art bestimmt das Windows-1252-Zeichen des Bytes, auch fuer die ISO-8859-1-Lesart
            $windows = (string) mb_convert_encoding($byte, 'UTF-8', 'Windows-1252');
            $kind = match (true) {
                preg_match('/^\p{Cc}$/u', $windows) === 1 => 'control',
                preg_match('/^\p{L}$/u', $windows) === 1 => 'letter',
                default => 'punctuation',
            };
            foreach ($readings($byte) as $char) {
                $dos[$char] = [$german, $kind];
                $dosClass .= sprintf('\x{%04X}', mb_ord($char, 'UTF-8'));
            }
        }

        return self::$mojibakeTables = [
            'latinBytes' => $latinBytes,
            'utf8Sequence' => "{$lead2}{$cont}|{$lead3}{$cont}{2}|{$lead4}{$cont}{3}",
            'dos' => $dos,
            'dosClass' => '[' . $dosClass . ']',
        ];
    }

    /**
     * Konvertiert Text von einem Encoding nach UTF-8.
     * Verwendet iconv für Encodings die mb_* nicht unterstützt.
     *
     * @param string $text Der zu konvertierende Text
     * @param string $fromEncoding Das Quell-Encoding
     * @return string Der konvertierte Text in UTF-8
     */
    public static function convertToUtf8(string $text, string $fromEncoding): string {
        if ($text === '') {
            return '';
        }

        $fromEncoding = self::normalizeEncodingName($fromEncoding);

        if ($fromEncoding === 'UTF-8' || $fromEncoding === 'ASCII') {
            return $text;
        }

        // Für Encodings die mb_* nicht unterstützt, iconv verwenden
        if (!self::isMbEncodingSupported($fromEncoding)) {
            $iconvEncoding = self::iconvEncodingName($fromEncoding);
            $result = @iconv($iconvEncoding, 'UTF-8//TRANSLIT//IGNORE', $text);
            if ($result !== false) {
                return $result;
            }
            // Fallback ohne TRANSLIT
            $result = @iconv($iconvEncoding, 'UTF-8//IGNORE', $text);
            if ($result !== false) {
                return $result;
            }
            self::logWarning("iconv-Konvertierung von $fromEncoding nach UTF-8 fehlgeschlagen");
            return $text;
        }

        // mb_convert_encoding für unterstützte Encodings
        $result = @mb_convert_encoding($text, 'UTF-8', $fromEncoding);
        return $result !== false ? $result : $text;
    }

    /**
     * Name der Zeichenkodierung zu einer Windows-Codepage-Nummer, in der
     * Schreibweise, die {@see convertToUtf8()} versteht.
     *
     * Codepage-Nummern stehen in MAPI-Eigenschaften (Outlook-.msg:
     * PR_MESSAGE_CODEPAGE, PR_INTERNET_CPID), in RTF (`\ansicpg1252`) und in
     * DBF-Köpfen. Abgedeckt sind Unicode (65001, 1200, 1201), die
     * Windows-Codepages 874 und 1250–1258, ISO-8859 (28591–28599, 28603,
     * 28605), DOS (437, 850, 852, 866), KOI8, Mac Roman und die
     * ostasiatischen Codepages (932, 936, 949, 950, EUC, ISO-2022-JP, GB18030).
     *
     * @param int $codepage Die Codepage-Nummer (z. B. 1252).
     * @return string|null Der Kodierungsname (z. B. "Windows-1252") oder null bei unbekannter Nummer.
     */
    public static function encodingForCodepage(int $codepage): ?string {
        return match (true) {
            $codepage === 65001 => 'UTF-8',
            $codepage === 1200 => 'UTF-16LE',
            $codepage === 1201 => 'UTF-16BE',
            $codepage === 20127 => 'ASCII',
            $codepage >= 1250 && $codepage <= 1258 => 'Windows-' . $codepage,
            $codepage >= 28591 && $codepage <= 28599 => 'ISO-8859-' . ($codepage - 28590),
            $codepage === 28603 => 'ISO-8859-13',
            $codepage === 28605 => 'ISO-8859-15',
            in_array($codepage, [437, 850, 852, 866, 874, 932, 936, 949, 950], true) => 'CP' . $codepage,
            $codepage === 20866 => 'KOI8-R',
            $codepage === 21866 => 'KOI8-U',
            $codepage === 10000 => 'MacRoman',
            in_array($codepage, [50220, 50221, 50222], true) => 'ISO-2022-JP',
            $codepage === 51932 || $codepage === 20932 => 'EUC-JP',
            $codepage === 51936 => 'EUC-CN',
            $codepage === 51949 => 'EUC-KR',
            $codepage === 54936 => 'GB18030',
            default => null,
        };
    }

    /**
     * Erweiterte Heuristik zur Erkennung von Legacy-Encodings.
     *
     * Diese Methode analysiert Byte-Muster, um zwischen verschiedenen
     * problematischen Encodings zu unterscheiden:
     *
     * - CP850/CP437 (DOS): Deutsche Umlaute an anderen Positionen als Windows
     * - Windows-1252: Typografische Zeichen im 0x80-0x9F Bereich
     * - MacRoman: Komplett andere Byte-Zuordnungen (chardet erkennt dies oft fälschlich)
     * - ISO-8859-15: Wie ISO-8859-1, aber mit €-Zeichen an Position 0xA4
     *
     * @param string $data Die zu analysierenden Rohdaten (nicht UTF-8!)
     * @param string|null $chardetHint Optional: Was chardet/uchardet erkannt hat (für Korrektur)
     * @return string|null Das erkannte Encoding oder null wenn nicht unterscheidbar
     */
    public static function detectLegacyEncoding(string $data, ?string $chardetHint = null): ?string {
        $detected = self::scoreLegacyEncoding($data, $chardetHint);

        return $detected === null ? null : self::refineLatinEncoding($data, $detected);
    }

    /**
     * Windows-1252 oder ISO-8859-1 als ISO-8859-15, wenn der Text das
     * Euro-Zeichen an 0xA4 traegt (an einem Betrag: "2,00" + 0xA4, 0xA4 + "12")
     * und kein Byte aus 0x80-0x9F (dort hat Windows-1252 seine eigenen Zeichen,
     * das Euro-Zeichen an 0x80; in ISO-8859-x sind es Steuerzeichen).
     *
     * Die drei Latin-Kodierungen sind auf den Buchstaben (0xC0-0xFF) gleich;
     * unterscheiden koennen sie nur 0x80-0x9F und die acht Stellen von
     * ISO-8859-15. Die Punkte der Heuristik fuer Buchstaben zaehlten nur
     * Windows-1252 und ISO-8859-1 - sobald ein Umlaut im Text stand, gewann
     * Windows-1252, und das Euro-Zeichen einer ISO-8859-15-Datei wurde U+00A4
     * (MT940-Ziele, ckonverter 23.10.2026: "2,00" + 0xA4 + "Anzahl").
     * Gueltige UTF-8-Zeichen eines gemischten Texts zaehlen nicht mit.
     *
     * Vorher gilt die Regel fuer Latin-Varianten ({@see latinVariantBase()}):
     * eine Variante, deren unterscheidende Bytes ({@see latinVariantBytes()})
     * im Text fehlen, die aber deutsche Umlaute traegt, ist ihre Grundform
     * (ISO-8859-1 bzw. Windows-1252) - chardet las eine deutsche Latin-1-CSV
     * als ISO-8859-9 (Tuerkisch), die Euro-Regel griff dann nicht, und eine
     * DOS-Datei als Windows-1254 (ckonverter 23.10.2026). Umgekehrt wird
     * Windows-1252/ISO-8859-1 Tuerkisch, wenn der Text tuerkisch ist
     * ({@see isTurkishEvidence()}) - chardet meldet echten tuerkischen Text als
     * ISO-8859-1.
     *
     * @param string $text Rohdaten (ganz oder Stichprobe)
     * @param string $encoding bisher erkanntes Encoding
     * @return string ISO-8859-15, die Grundform einer Latin-Variante, Windows-1254/ISO-8859-9 oder das uebergebene Encoding
     */
    public static function refineLatinEncoding(string $text, string $encoding): string {
        if (self::latinVariantBase($encoding) === null
            && (!in_array(self::normalizeEncodingName($encoding), ['Windows-1252', 'ISO-8859-1'], true) || strpbrk($text, self::LATIN_REFINE_BYTES) === false)) {
            return $encoding;
        }

        return self::refineLatinEncodingFromEvidence($encoding, self::latinEncodingEvidence($text));
    }

    /**
     * Die Merkmale, an denen {@see refineLatinEncoding()} entscheidet, fuer ein
     * Textstueck: ein 0xA4 ueberhaupt, ein 0xA4 an einem Betrag ("2,00" + 0xA4,
     * 0xA4 + "12", ein Leerzeichen erlaubt), ein Byte aus 0x80-0x9F, die
     * vorkommenden Bytes aus 0x80-0xFF und ein deutscher Umlaut neben einem
     * Buchstaben (Latin-1 0xC4, 0xD6, 0xDC, 0xDF, 0xE4, 0xF6, 0xFC oder
     * DOS 0x81, 0x84, 0x8E, 0x94, 0x99, 0x9A) -
     * gueltige UTF-8-Zeichen eines gemischten Texts zaehlen nicht; sie belegen
     * nur, ob ein UTF-8-kodierter Buchstabe in einem Wort steht ("utf8",
     * {@see isUtf8WithLegacyBytes()}). Dazu ein 0xFD zwischen zwei Buchstaben
     * ("turkish": tuerkisch ein punktloses i mitten im Wort, {@see isTurkishEvidence()}).
     * Die Merkmale
     * der Zeilen einer Datei werden zusammengefuehrt
     * ({@see mergeLatinEncodingEvidence()}, zeilenweises Lesen, File::readLinesAsUtf8):
     * kein Muster reicht ueber ein Zeilenende, die Entscheidung ist dieselbe wie
     * fuer den ganzen Text.
     *
     * @return array{a4: bool, euroAtAmount: bool, c1: bool, bytes: string, german: bool, utf8: bool, turkish: bool}
     */
    public static function latinEncodingEvidence(string $text): array {
        if (preg_match('/[\x80-\xFF]/', $text) !== 1) {
            return ['a4' => false, 'euroAtAmount' => false, 'c1' => false, 'bytes' => '', 'german' => false, 'utf8' => false, 'turkish' => false];
        }
        $legacy = preg_replace('/(?:' . self::UTF8_MULTIBYTE_CHAR . ')++/', 'a', $text) ?? $text;
        $letters = self::GERMAN_LETTER_BYTES;

        return [
            'a4' => str_contains($legacy, "\xA4"),
            'euroAtAmount' => preg_match('/\d ?\xA4|\xA4 ?\d/', $legacy) === 1,
            'c1' => preg_match('/[\x80-\x9F]/', $legacy) === 1,
            'bytes' => self::highBytesOf($legacy),
            'german' => preg_match('/[A-Za-z][' . $letters . ']|[' . $letters . '][A-Za-z]/', $legacy) === 1,
            'utf8' => self::containsUtf8CharInWord($text),
            'turkish' => preg_match('/' . self::LATIN1_LETTER . '\xFD' . self::LATIN1_LETTER . '/', $legacy) === 1,
        ];
    }

    /**
     * Fuehrt die Merkmale zweier Textstuecke zusammen ({@see latinEncodingEvidence()}):
     * die Wahrheitswerte verodert, die Bytes vereinigt.
     *
     * @param array{a4: bool, euroAtAmount: bool, c1: bool, bytes?: string, german?: bool, utf8?: bool, turkish?: bool} $first
     * @param array{a4: bool, euroAtAmount: bool, c1: bool, bytes?: string, german?: bool, utf8?: bool, turkish?: bool} $second
     * @return array{a4: bool, euroAtAmount: bool, c1: bool, bytes: string, german: bool, utf8: bool, turkish: bool}
     */
    public static function mergeLatinEncodingEvidence(array $first, array $second): array {
        return [
            'a4' => $first['a4'] || $second['a4'],
            'euroAtAmount' => $first['euroAtAmount'] || $second['euroAtAmount'],
            'c1' => $first['c1'] || $second['c1'],
            'bytes' => self::highBytesOf(($first['bytes'] ?? '') . ($second['bytes'] ?? '')),
            'german' => ($first['german'] ?? false) || ($second['german'] ?? false),
            'utf8' => ($first['utf8'] ?? false) || ($second['utf8'] ?? false),
            'turkish' => ($first['turkish'] ?? false) || ($second['turkish'] ?? false),
        ];
    }

    /**
     * UTF-8 mit Legacy-Bytes: ein Text mit ungueltigen UTF-8-Bytes, der
     * UTF-8-kodierte Zeichen in Woertern traegt ({@see containsUtf8CharInWord()};
     * v1-Ausgaben: Kopf oder Textspalte UTF-8, der Rest CP850 oder Latin-1).
     * Er gehoert auf den
     * Reparaturweg ({@see repairInvalidUtf8()} mit
     * {@see legacyEncodingOfInvalidBytes()}), nicht unter eine Kodierung fuer
     * den ganzen Text: die bisher gewaehlte Einzelkodierung zerlegte jeden
     * UTF-8-Buchstaben ("Ue" als C3 9C in CP850 Rahmen + Pfund, in CP852 "A"
     * mit Breve + "s" mit Akut; ckonverter 23.10.2026).
     */
    public static function isUtf8WithLegacyBytes(string $text): bool {
        return !mb_check_encoding($text, 'UTF-8') && self::containsUtf8CharInWord($text);
    }

    /**
     * Traegt der Text neben einem ASCII-Buchstaben ein UTF-8-Zeichen, das keine
     * Legacy-Lesart so traegt ({@see UTF8_CHAR_EVIDENCE}: Latin-Buchstabe
     * U+00C0-U+017F, C1-Steuerzeichen, typografisches Zeichen der
     * Windows-1252-Lesart)? Der Beleg fuer UTF-8-Teile eines gemischten Texts
     * ({@see isUtf8WithLegacyBytes()}); ein Muster reicht ueber hoechstens
     * vier Bytes. Bis ckonverter P2 (23.10.2026) nur Latin-1-Buchstaben:
     * doppelt kodierter DOS-Text in einer CP850-Datei ("ANNUIT" + U+017D + "T"
     * neben "Gesch" + 0x84 + "ftvorgang") blieb CP850, jedes UTF-8-Zeichen
     * wurde zwei Rahmenzeichen.
     */
    public static function containsUtf8CharInWord(string $text): bool {
        return preg_match(self::UTF8_CHAR_IN_WORD, $text) === 1;
    }

    /**
     * @deprecated {@see containsUtf8CharInWord()} - derselbe Beleg, seit
     *             ckonverter P2 auch fuer Latin Extended-A, C1-Steuerzeichen und
     *             typografische Zeichen
     */
    public static function containsUtf8LatinLetterInWord(string $text): bool {
        return self::containsUtf8CharInWord($text);
    }

    /**
     * {@see refineLatinEncoding()} aus gesammelten Merkmalen
     * ({@see latinEncodingEvidence()}): eine Latin-Variante ohne ihre
     * unterscheidenden Bytes, aber mit deutschen Umlauten wird ihre Grundform;
     * Windows-1252/ISO-8859-1 werden Windows-1254/ISO-8859-9, wenn der Text
     * tuerkisch ist ({@see isTurkishEvidence()}), sonst ISO-8859-15, wenn ein
     * 0xA4 an einem Betrag steht und kein Byte aus 0x80-0x9F vorkommt.
     *
     * @param array{a4: bool, euroAtAmount: bool, c1: bool, bytes?: string, german?: bool, utf8?: bool, turkish?: bool} $evidence
     */
    public static function refineLatinEncodingFromEvidence(string $encoding, array $evidence): string {
        $base = self::latinVariantBase($encoding);
        $variantBytes = self::latinVariantBytes($encoding);
        if ($base !== null && $variantBytes !== null && $variantBytes !== '' && ($evidence['german'] ?? false)
            && strpbrk($evidence['bytes'] ?? '', $variantBytes) === false) {
            $encoding = $base;
        }

        $normalized = self::normalizeEncodingName($encoding);
        if (in_array($normalized, ['Windows-1252', 'ISO-8859-1'], true) && self::isTurkishEvidence($evidence)) {
            return $normalized === 'Windows-1252' ? 'Windows-1254' : 'ISO-8859-9';
        }

        if (!in_array($normalized, ['Windows-1252', 'ISO-8859-1'], true) || !$evidence['a4'] || $evidence['c1']) {
            return $encoding;
        }

        return $evidence['euroAtAmount'] ? 'ISO-8859-15' : $encoding;
    }

    /**
     * Ist ein als Windows-1252/ISO-8859-1 gemeldeter Text tuerkisch (ISO-8859-9,
     * Windows-1254)? chardet meldet echten tuerkischen Text als ISO-8859-1
     * ("Ýstanbul ödeme baþarýlý" statt "İstanbul ödeme başarılı", ckonverter
     * P2). Die sechs Stellen, an denen sich die Kodierungen unterscheiden (0xD0,
     * 0xDD, 0xDE, 0xF0, 0xFD, 0xFE), sind in Latin-1 die islaendischen
     * Buchstaben Eth, Y mit Akut und Thorn. Tuerkisch nur, wenn beides gilt:
     *  - ein 0xFD steht zwischen zwei Buchstaben ("turkish" in
     *    {@see latinEncodingEvidence()}): das punktlose i ist der haeufigste
     *    tuerkische Sonderbuchstabe und steht fast immer im Wort;
     *  - der Text traegt keinen Buchstaben ausserhalb des tuerkischen Alphabets
     *    (Latin-1 0xC0-0xFF ohne Ç Ö Ü Â Î Û, die sechs Stellen, Mal- und
     *    Geteiltzeichen; dazu die Windows-1252-Buchstaben 0x8A, 0x8C, 0x8E, 0x9A,
     *    0x9C, 0x9E, 0x9F). Das schliesst Deutsch mit ä/Ä/ß aus (ö und ü sind
     *    auch tuerkisch) - und Islaendisch: dort fehlen Akut-Vokale (á é í ó ú)
     *    und æ in keinem Text, im Tuerkischen gibt es sie nicht.
     *
     * @param array{a4: bool, euroAtAmount: bool, c1: bool, bytes?: string, german?: bool, utf8?: bool, turkish?: bool} $evidence
     */
    public static function isTurkishEvidence(array $evidence): bool {
        if (!($evidence['turkish'] ?? false)) {
            return false;
        }

        return preg_replace('/[\x80-\x89\x8B\x8D\x8F-\x99\x9B\x9D\xA0-\xBF\xD7\xF7' . self::TURKISH_LETTER_BYTES . ']/', '', $evidence['bytes'] ?? '') === '';
    }

    /**
     * Grundform einer Latin-Variante, die chardet fuer deutsche Texte meldet:
     * ISO-8859-2, -3, -4, -9, -10, -13, -14, -16 -> ISO-8859-1, Windows-1250,
     * -1254, -1257, -1258 -> Windows-1252; sonst null. Die deutschen Umlaute und
     * das Eszett stehen in allen an derselben Stelle wie in Latin-1.
     * ISO-8859-15 gehoert nicht dazu (dafuer gilt die Euro-Regel).
     */
    public static function latinVariantBase(string $encoding): ?string {
        $variant = self::latinVariantName($encoding);
        if ($variant === null) {
            return null;
        }

        return str_starts_with($variant, 'ISO-') ? 'ISO-8859-1' : 'Windows-1252';
    }

    /**
     * Die Bytes, in denen sich eine Latin-Variante von ihrer Grundform
     * ({@see latinVariantBase()}) unterscheidet, aus den Zeichentabellen
     * hergeleitet: die Stellen, an denen die Variante ein anderes Zeichen traegt -
     * ISO-8859-9: 0xD0, 0xDD, 0xDE, 0xF0, 0xFD, 0xFE. Stellen ohne Zeichen in der
     * Variante (Steuerzeichen, unbelegt) sprechen nicht fuer sie und zaehlen nicht.
     *
     * @return string|null die Bytes; null, wenn das Encoding keine Latin-Variante ist
     */
    public static function latinVariantBytes(string $encoding): ?string {
        $variant = self::latinVariantName($encoding);
        if ($variant === null) {
            return null;
        }
        if (!isset(self::$latinVariantBytes[$variant])) {
            $base = (string) self::latinVariantBase($variant);
            $bytes = '';
            for ($byte = 0x80; $byte <= 0xFF; $byte++) {
                $inVariant = self::convertToUtf8(chr($byte), $variant);
                $inBase = self::convertToUtf8(chr($byte), $base);
                if ($inVariant !== $inBase && !self::isUnassignedLegacyChar($inVariant)) {
                    $bytes .= chr($byte);
                }
            }
            self::$latinVariantBytes[$variant] = $bytes;
        }

        return self::$latinVariantBytes[$variant];
    }

    /** Einheitlicher Name einer Latin-Variante ("ISO-8859-9", "Windows-1254") oder null */
    private static function latinVariantName(string $encoding): ?string {
        if (preg_match('/^(?:ISO[-_ ]?8859[-_ ]?(\d{1,2})|(?:WINDOWS|WIN|CP)[-_ ]?(\d{4}))$/', strtoupper(trim($encoding)), $match) !== 1) {
            return null;
        }
        if ($match[1] !== '') {
            return in_array((int) $match[1], self::LATIN_VARIANTS_ISO, true) ? 'ISO-8859-' . (int) $match[1] : null;
        }

        return in_array((int) $match[2], self::LATIN_VARIANTS_WINDOWS, true) ? 'Windows-' . (int) $match[2] : null;
    }

    /**
     * Ist das Encoding eine CJK-Mehrbyte-Kodierung (Shift_JIS, CP932, EUC-JP,
     * EUC-KR, CP949, Johab, GB2312, GBK, GB18030, Big5, EUC-TW)?
     */
    public static function isCjkMultibyteEncoding(string $encoding): bool {
        return in_array(self::compactEncodingName($encoding), self::CJK_MULTIBYTE_ENCODINGS, true);
    }

    /**
     * Eine CJK-Mehrbyte-Kodierung, die chardet fuer einen deutschen Text
     * meldet, als die Latin-/DOS-Kodierung der Legacy-Heuristik.
     *
     * chardet meldete fuer deutsche DOS-Dateien (CP850) Shift_JIS, CP949 und
     * Johab (ckonverter 23.10.2026): dort ist ein DOS-Umlaut (0x81 "ue", 0x84
     * "ae", 0x94 "oe") ein Leitbyte, das den folgenden ASCII-Buchstaben als
     * Folgebyte schluckt - aus "Buecher" wurde "B" + Kanji + "her". Echter
     * CJK-Text besteht aus Laeufen von CJK-Zeichen; im Fehldekodat steht fast
     * jedes Zeichen einzeln an einem ASCII-Buchstaben. Ist das bei mehr als der
     * Haelfte der Nicht-ASCII-Laeufe so (oder liest die Kodierung den Text gar
     * nicht) und steht ein deutscher Umlaut neben einem Buchstaben
     * ({@see latinEncodingEvidence()}) oder ist der Text ein Legacy-Rest
     * ({@see isSparseLegacyRest()}: wenige einzelne Hochbytes in ASCII, SumUp
     * 0141 "BankA" + 0xAC + "berweisung" als Johab), entscheidet die
     * Legacy-Heuristik ({@see legacyEncodingOfInvalidBytes()}, danach die
     * Euro-Regel) - ohne Beleg wie bei jedem Latin-Rest Windows-1252, mit
     * DOS-Beleg CP850. Umlaut und Rest allein belegen nichts: Shift_JIS traegt
     * dieselben Bytes als Leitbytes (das Komma ist 0x81 0x41, Katakana hat
     * ASCII-Folgebytes); entscheidend ist das Dekodat.
     *
     * @param string $text Rohdaten (ganz oder Stichprobe)
     * @param string $encoding von chardet gemeldetes Encoding
     * @param array{a4: bool, euroAtAmount: bool, c1: bool, bytes?: string, german?: bool, utf8?: bool, turkish?: bool}|null $evidence
     *        Merkmale der ganzen Datei, wenn $text nur eine Stichprobe ist
     * @return string die Latin-/DOS-Kodierung oder das uebergebene Encoding
     */
    public static function refineMultibyteEncoding(string $text, string $encoding, ?array $evidence = null): string {
        if ($text === '' || !self::isCjkMultibyteEncoding($encoding)) {
            return $encoding;
        }
        $evidence ??= self::latinEncodingEvidence($text);
        if (!(($evidence['german'] ?? false) || self::isSparseLegacyRest($text)) || self::isPlausibleCjkReading($text, $encoding)) {
            return $encoding;
        }

        return self::refineLatinEncodingFromEvidence(self::legacyEncodingOfInvalidBytes($text), $evidence);
    }

    /**
     * Ein Legacy-Rest in einem ASCII-Text: jedes Byte aus 0x80-0xFF steht
     * allein (kein Hochbyte daneben), und zusammen sind sie hoechstens ein
     * Prozent des Texts. So sieht ein deutscher Text mit vereinzeltem Quellmuell
     * aus (v1 schrieb "BankA" + 0xAC + "berweisung", je Zeile einmal); echter
     * CJK-Text traegt Laeufe von Hochbytes (Hiragana, die meisten Kanji, Hangul,
     * Hanzi haben hohe Folgebytes) - und wo die Folgebytes ASCII sind (Katakana
     * in Shift_JIS), entscheidet das Dekodat ({@see isPlausibleCjkReading()}).
     */
    private static function isSparseLegacyRest(string $text): bool {
        $high = preg_match_all('/[\x80-\xFF]/', $text);

        return $high > 0 && $high * self::SPARSE_LEGACY_REST_RATIO <= strlen($text) && preg_match('/[\x80-\xFF]{2}/', $text) !== 1;
    }

    /**
     * Liest sich der Text in der CJK-Kodierung als CJK-Text? Hoechstens die
     * Haelfte seiner Nicht-ASCII-Laeufe darf ein einzelnes Zeichen an einem
     * ASCII-Buchstaben sein ({@see refineMultibyteEncoding()}).
     */
    private static function isPlausibleCjkReading(string $text, string $encoding): bool {
        $decoded = self::decodeCjk(self::legacyByteSample($text), $encoding);
        if ($decoded === null || preg_match_all('/[^\x00-\x7F]+/u', $decoded, $runs, PREG_OFFSET_CAPTURE) === false) {
            return false;
        }
        $total = count($runs[0]);
        $isolated = 0;
        foreach ($runs[0] as [$run, $offset]) {
            if (mb_strlen($run, 'UTF-8') !== 1) {
                continue;
            }
            $neighbours = ($offset > 0 ? $decoded[$offset - 1] : '') . ($decoded[$offset + strlen($run)] ?? '');
            if (preg_match('/[A-Za-z]/', $neighbours) === 1) {
                $isolated++;
            }
        }

        return $total > 0 && $isolated * 2 <= $total;
    }

    /** Text aus einer CJK-Kodierung als UTF-8 (ungueltige Folgen ersetzt) oder null, wenn die Kodierung ihn nicht liest */
    private static function decodeCjk(string $text, string $encoding): ?string {
        $mbName = self::CJK_MB_NAMES[self::compactEncodingName($encoding)] ?? $encoding;
        $decoded = self::isMbEncodingSupported($mbName)
            ? @mb_convert_encoding($text, 'UTF-8', $mbName)
            : @iconv($encoding, 'UTF-8//IGNORE', $text);

        return is_string($decoded) && mb_check_encoding($decoded, 'UTF-8') ? $decoded : null;
    }

    /** Encoding-Name gross und ohne Trennzeichen ("Shift_JIS" -> "SHIFTJIS") */
    private static function compactEncodingName(string $encoding): string {
        return (string) preg_replace('/[-_ ]/', '', strtoupper(trim($encoding)));
    }

    /**
     * Steht an der Stelle ein typografisches Latin-1-Zeichen
     * ({@see LATIN1_TYPOGRAPHIC_BYTES}) ausserhalb eines Worts, ohne
     * Legacy-Byte daneben (Grad zwischen Ziffern, Guillemet am Wortende,
     * Paragraf vor einer Zahl)? Zwischen zwei Buchstaben waere es ein Buchstabe
     * (CP852 "z" mit Akut, MacRoman "ss"), in einer Folge von Legacy-Bytes ein
     * Rahmen- oder Schattierungszeichen.
     */
    private static function isLatin1TypographicAt(string $data, int $position): bool {
        if (!in_array(ord($data[$position]), self::LATIN1_TYPOGRAPHIC_BYTES, true)) {
            return false;
        }
        $before = $position > 0 ? $data[$position - 1] : ' ';
        $after = $data[$position + 1] ?? ' ';
        if (ord($before) >= 0x80 || ord($after) >= 0x80) {
            return false;
        }

        return preg_match('/^[A-Za-z]{2}$/', $before . $after) !== 1;
    }

    /** Ein Zeichen ohne Belegung: unbelegt (leer, "?") oder ein C1-Steuerzeichen */
    private static function isUnassignedLegacyChar(string $char): bool {
        return $char === '' || $char === '?' || preg_match('/^[\x{80}-\x{9F}]$/u', $char) === 1;
    }

    /** Die verschiedenen Bytes aus 0x80-0xFF eines Texts, aufsteigend */
    private static function highBytesOf(string $text): string {
        return (string) preg_replace('/[\x00-\x7F]+/', '', count_chars($text, 3));
    }

    /**
     * Punktwertung der Legacy-Heuristik ({@see detectLegacyEncoding()}).
     */
    private static function scoreLegacyEncoding(string $data, ?string $chardetHint): ?string {
        if ($data === '') {
            return null;
        }

        // Wenn der Text gültiges UTF-8 ist, brauchen wir keine Unterscheidung
        if (mb_check_encoding($data, 'UTF-8') && preg_match('//u', $data)) {
            // Prüfe ob es wirklich Nicht-ASCII enthält
            if (!preg_match('/[\x80-\xFF]/', $data)) {
                return null; // Reines ASCII
            }
            // Gültiges UTF-8 mit High-Bytes -> UTF-8
            return 'UTF-8';
        }

        $len = strlen($data);
        /** @var array<string, int> $scores */
        $scores = [
            'CP850' => 0,
            'CP437' => 0,
            'CP852' => 0,
            'Windows-1252' => 0,
            'MacRoman' => 0,
            'ISO-8859-1' => 0,
            'ISO-8859-15' => 0,
        ];

        // Byte-Mappings für verschiedene Encodings
        // =========================================

        // CP850-spezifische Bytes (anders als CP437)
        // CP850 hat mehr europäische Buchstaben, CP437 mehr Grafikzeichen
        // In CP850: á=0xA0, í=0xA1, ó=0xA2, ú=0xA3, ñ=0xA4, Ñ=0xA5
        // In CP437: á=0xA0, í=0xA1, ó=0xA2, ú=0xA3, ñ=0xA4, Ñ=0xA5 (gleich!)
        // Unterschied: CP437 0xB0-0xDF sind Box-Drawing, CP850 hat dort Buchstaben
        $cp437BoxDrawing = [
            0xB0,
            0xB1,
            0xB2,
            0xB3,
            0xB4,
            0xB5,
            0xB6,
            0xB7,
            0xB8,
            0xB9,
            0xBA,
            0xBB,
            0xBC,
            0xBD,
            0xBE,
            0xBF,
            0xC0,
            0xC1,
            0xC2,
            0xC3,
            0xC4,
            0xC5,
            0xC6,
            0xC7,
            0xC8,
            0xC9,
            0xCA,
            0xCB,
            0xCC,
            0xCD,
            0xCE,
            0xCF,
            0xD0,
            0xD1,
            0xD2,
            0xD3,
            0xD4,
            0xD5,
            0xD6,
            0xD7,
            0xD8,
            0xD9,
            0xDA,
            0xDB,
            0xDC,
            0xDD,
            0xDE,
            0xDF,
        ];

        // CP852 (Mitteleuropa): andere Umlaut-Positionen
        // ä=0x84 (gleich!), ö=0x94 (gleich!), ü=0x81 (gleich!)
        // Aber: ą=0xA5, ć=0x86, ę=0xA9, ł=0x88, ń=0xE4, ó=0xA2, ś=0x9C, ź=0xAB, ż=0xAF
        // ACHTUNG: 0xE4 ist NICHT in dieser Liste, weil es in ISO-8859-1 = ä ist!
        // 0xE4 muss kontextabhängig unterschieden werden (ä im Deutschen vs ń im Polnischen)
        $cp852Specific = [0x86, 0x88, 0x9C, 0xA5, 0xA9, 0xAB, 0xAF];

        // Konflikt-Bytes: in ISO-8859-1 sind das normale Buchstaben, in CP852 polnische
        // 0xE4 = ä (ISO-8859-1) vs ń (CP852)
        // Diese brauchen Kontextanalyse für deutsche vs polnische Texte
        $conflictBytes = [0xE4];

        // Belegte CP852-Buchstaben, einmal vorab: CP852-eigene Bytes im
        // Buchstabenkontext, die kein typografisches Latin-1-Zeichen ausserhalb
        // eines Worts sind. Bisher kippte jedes dieser Bytes irgendwo im Text -
        // auch ein Guillemet hinter "Amazon" - jedes 0xE4 im Wort zu CP852
        // ("Europ" + "n" mit Akut + "ischen", Revolut-MT940, ckonverter
        // 23.10.2026), und die Suche lief je 0xE4 erneut ueber den ganzen Text.
        $hasCp852Letter = false;
        $cp852Class = '/[' . implode('', array_map(static fn (int $byte): string => sprintf('\\x%02X', $byte), $cp852Specific)) . ']/';
        if (preg_match_all($cp852Class, $data, $cp852Matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($cp852Matches[0] as [, $position]) {
                $around = ($position > 0 ? $data[$position - 1] : '') . ($data[$position + 1] ?? '');
                if (preg_match('/[A-Za-z]/', $around) === 1 && !self::isLatin1TypographicAt($data, $position)) {
                    $hasCp852Letter = true;

                    break;
                }
            }
        }

        // Windows-1252 typografische Zeichen (0x80-0x9F)
        // €=0x80, ‚=0x82, ƒ=0x83, „=0x84, …=0x85, †=0x86, ‡=0x87, ˆ=0x88, ‰=0x89,
        // Š=0x8A, ‹=0x8B, Œ=0x8C, Ž=0x8E, '=0x91, '=0x92, "=0x93, "=0x94,
        // •=0x95, –=0x96, —=0x97, ˜=0x98, ™=0x99, š=0x9A, ›=0x9B, œ=0x9C, ž=0x9E, Ÿ=0x9F
        $win1252Typographic = [
            0x80,
            0x82,
            0x83,
            0x85,
            0x86,
            0x87,
            0x88,
            0x89,
            0x8A,
            0x8B,
            0x8C,
            0x91,
            0x92,
            0x93,
            0x95,
            0x96,
            0x97,
            0x98,
            0x9B,
            0x9C,
            0x9E,
            0x9F,
        ];

        // Analyse der Bytes
        for ($i = 0; $i < $len; $i++) {
            $byte = ord($data[$i]);

            // Nur erweiterten Bereich analysieren
            if ($byte < 0x80) {
                continue;
            }

            $before = $i > 0 ? ord($data[$i - 1]) : 0;
            $after = $i < $len - 1 ? ord($data[$i + 1]) : 0;

            // Prüfe verschiedene Kontexte
            $beforeIsLetter = ($before >= 0x41 && $before <= 0x5A) || ($before >= 0x61 && $before <= 0x7A);
            $afterIsLetter = ($after >= 0x41 && $after <= 0x5A) || ($after >= 0x61 && $after <= 0x7A);
            $beforeIsDigit = ($before >= 0x30 && $before <= 0x39);
            $afterIsDigit = ($after >= 0x30 && $after <= 0x39);

            $isLetterContext = $beforeIsLetter || $afterIsLetter;
            $isDigitContext = $beforeIsDigit || $afterIsDigit;

            // ===== Typografische Latin-1-Zeichen ausserhalb eines Worts =====
            // Grad (0xB0) zwischen Ziffern, Guillemet (0xAB/0xBB) am Wort,
            // Paragraf (0xA7) vor einer Zahl: Latin-1/Windows-1252. Bisher
            // zaehlte 0xAB als CP852-Buchstabe und 0xB0 als einzelnes
            // CP850-Rahmenzeichen ("0" + Schattierung + "02").
            if (self::isLatin1TypographicAt($data, $i)) {
                $scores['ISO-8859-1'] += 2;
                $scores['Windows-1252'] += 2;

                continue;
            }

            // ===== DOS Codepages (CP850/CP437) =====
            // Eindeutige DOS-Umlaute (in Windows-1252 undefiniert oder typografisch)
            if (in_array($byte, [0x81, 0x8E, 0x9A, 0xE1], true)) {
                // 0x81=ü, 0x8E=Ä, 0x9A=Ü, 0xE1=ß
                // In Windows-1252: 0x81=undef, 0x8E=Ž, 0x9A=š, 0xE1=á
                if ($isLetterContext) {
                    $scores['CP850'] += 3;
                    $scores['CP437'] += 3;
                }
            }

            // Mehrdeutige Bytes: ä=0x84, ö=0x94, Ö=0x99
            // Windows-1252: „=0x84, "=0x94, ™=0x99
            if (in_array($byte, [0x84, 0x94, 0x99], true)) {
                if ($isLetterContext) {
                    $scores['CP850'] += 2;
                    $scores['CP437'] += 2;
                } else {
                    $scores['Windows-1252'] += 2;
                }
            }

            // Deutsche Grossbuchstaben-Umlaute und ß in Latin-1 (Ä=0xC4,
            // Ö=0xD6, Ü=0xDC, ß=0xDF) im Wort: in CP850/CP437 waeren das
            // Rahmenzeichen bzw. "Í" mitten im Wort. Sie zaehlten bisher als
            // "einzelnes Box-Drawing-Zeichen" fuer CP850 - bei gleichem Stand
            // gewann CP850 nach der Reihenfolge, aus "Überweisung" wurde
            // "▄berweisung", aus "GÜNTER" "GNTER" (ISO-8859-15-MT940,
            // ckonverter 22.10.2026).
            if ($isLetterContext && in_array($byte, [0xC4, 0xD6, 0xDC, 0xDF], true)) {
                $scores['ISO-8859-1'] += 3;
                $scores['Windows-1252'] += 3;
                $scores['ISO-8859-15'] += 3;

                continue;
            }

            // Box-Drawing Zeichen (CP437-typisch, selten in Texten)
            if (in_array($byte, $cp437BoxDrawing, true)) {
                // Wenn es wie Text aussieht (viele Box-Drawing hintereinander = Tabelle)
                // ist es eher CP437, sonst eher CP850
                $consecutiveBox = 0;
                for ($j = max(0, $i - 2); $j < min($len, $i + 3); $j++) {
                    if (in_array(ord($data[$j]), $cp437BoxDrawing, true)) {
                        $consecutiveBox++;
                    }
                }
                if ($consecutiveBox >= 3) {
                    $scores['CP437'] += 2;
                } else {
                    // Einzelnes Box-Drawing Zeichen -> eher CP850 (dort sind es Buchstaben)
                    $scores['CP850'] += 1;
                }
            }

            // ===== CP852 (Mitteleuropa) =====
            // Nur im Buchstabenkontext: ein CP850-Pfund (0x9C) am Betrag ist
            // kein polnisches "s" mit Akut
            if (in_array($byte, $cp852Specific, true) && $isLetterContext) {
                $scores['CP852'] += 2;
            }

            // ===== Konflikt-Bytes: 0xE4 = ä (ISO-8859-1) vs ń (CP852) =====
            // In deutschen Texten ist 0xE4 fast immer ä (Latin-1)
            // In polnischen Texten wäre es ń (CP852)
            // Heuristik: Im Buchstabenkontext mit deutschen Mustern -> Latin-1
            if (in_array($byte, $conflictBytes, true)) {
                if ($isLetterContext) {
                    // Belegte CP852-Buchstaben im Text ($hasCp852Letter, vorab)?
                    if ($hasCp852Letter) {
                        // Andere polnische Zeichen vorhanden -> wahrscheinlich CP852
                        $scores['CP852'] += 2;
                    } else {
                        // Keine anderen polnischen Zeichen -> wahrscheinlich ä (Latin-1)
                        $scores['ISO-8859-1'] += 3;
                        $scores['Windows-1252'] += 3;
                    }
                }
            }

            // ===== Windows-1252 typografische Zeichen =====
            if (in_array($byte, $win1252Typographic, true)) {
                // Diese sind in DOS-Codepages Umlaute/Buchstaben
                if (!$isLetterContext) {
                    $scores['Windows-1252'] += 3;
                }
            }

            // ===== MacRoman =====
            // 0x80=Ä (in Win-1252: €), 0x85=Ö (in Win-1252: …)
            // 0x86=Ü (in Win-1252: †), 0x8A=ä, 0x9A=ö, 0x9F=ü
            if ($byte === 0x80) {
                // 0x80 = Ä in MacRoman, € in Windows-1252
                // Buchstabenkontext (z.B. "Äpfel") -> MacRoman
                // Zahlenkontext (z.B. "€100") -> Windows-1252
                if ($isLetterContext && !$isDigitContext) {
                    $scores['MacRoman'] += 3;
                } elseif ($isDigitContext && !$isLetterContext) {
                    $scores['Windows-1252'] += 3;
                }
            }
            if (in_array($byte, [0x85, 0x86], true) && $isLetterContext) {
                // 0x85=Ö, 0x86=Ü in MacRoman
                // In Windows-1252: …, †
                $scores['MacRoman'] += 2;
            }
            if (in_array($byte, [0x8A, 0x9A, 0x9F], true)) {
                // MacRoman: ä, ö, ü
                // In CP850: è, Ù, ÿ
                // Im Buchstabenkontext mit deutschen Wörtern -> MacRoman
                if ($isLetterContext) {
                    $scores['MacRoman'] += 2;
                }
            }
            if ($byte === 0xA7 && $isLetterContext) {
                // 0xA7 = ß in MacRoman, § in Latin-1/Windows-1252
                $scores['MacRoman'] += 2;
            }

            // ===== ISO-8859-1 vs ISO-8859-15 =====
            // 0xA4: ¤ vs € - wenn es nach Währung aussieht -> ISO-8859-15
            if ($byte === 0xA4) {
                // Prüfe ob es im Kontext von Zahlen steht (Preis)
                $numContext = ($before >= 0x30 && $before <= 0x39) || ($after >= 0x30 && $after <= 0x39);
                if ($numContext) {
                    $scores['ISO-8859-15'] += 3;
                } else {
                    $scores['ISO-8859-1'] += 1;
                }
            }
            if (in_array($byte, [0xA6, 0xA8, 0xB4, 0xB8], true)) {
                // Š, š, Ž, ž in ISO-8859-15 (tschechisch/slowakisch)
                // ¦, ¨, ´, ¸ in ISO-8859-1 (seltenere Zeichen)
                if ($isLetterContext) {
                    $scores['ISO-8859-15'] += 2;
                } else {
                    $scores['ISO-8859-1'] += 1;
                }
            }

            // ===== Allgemeine Latin-1/Windows-1252 Zeichen (0xC0-0xFF) =====
            if ($byte >= 0xC0 && !in_array($byte, [0xE1], true)) {
                // Diese sind in ISO-8859-1/Windows-1252 akzentuierte Buchstaben
                // In CP850 sind einige davon Grafikzeichen
                $scores['ISO-8859-1'] += 1;
                $scores['Windows-1252'] += 1;
            }
        }

        // Wenn chardet MacRoman erkannt hat, aber wir DOS-Muster sehen
        if ($chardetHint !== null) {
            $hint = strtoupper($chardetHint);
            if (str_contains($hint, 'MAC') && ($scores['CP850'] > $scores['MacRoman'] || $scores['CP437'] > $scores['MacRoman'])) {
                // chardet hat sich wahrscheinlich geirrt
                self::logDebug("Chardet erkannte $chardetHint, aber DOS-Muster überwiegen");
            }
        }

        // Ermittle das Encoding mit dem höchsten Score
        arsort($scores);
        $topEncodings = array_slice($scores, 0, 2, true);
        $topKeys = array_keys($topEncodings);
        $topValues = array_values($topEncodings);

        // Kein klarer Gewinner?
        if ($topValues[0] === 0) {
            return null;
        }

        // Klarer Gewinner (mindestens doppelt so viele Punkte)?
        if ($topValues[0] > $topValues[1] * 2) {
            return $topKeys[0];
        }

        // CP850 und CP437 gleichauf? -> CP850 bevorzugen (häufiger für deutsche Texte)
        if (in_array('CP850', $topKeys, true) && in_array('CP437', $topKeys, true)) {
            return 'CP850';
        }

        // ISO-8859-1 und ISO-8859-15 gleichauf? -> ISO-8859-15 bevorzugen (hat €)
        if (in_array('ISO-8859-1', $topKeys, true) && in_array('ISO-8859-15', $topKeys, true)) {
            return 'ISO-8859-15';
        }

        // ISO-8859-1 und Windows-1252 gleichauf? -> Windows-1252 bevorzugen (Superset)
        if (in_array('ISO-8859-1', $topKeys, true) && in_array('Windows-1252', $topKeys, true)) {
            return 'Windows-1252';
        }

        // Ansonsten den Gewinner zurückgeben
        return $topKeys[0];
    }

    /**
     * Heuristik zur Unterscheidung von CP850/CP437 vs Windows-1252 für deutsche Texte.
     *
     * @deprecated Verwende detectLegacyEncoding() für umfassendere Erkennung
     * @param string $data Die zu analysierenden Rohdaten (nicht UTF-8!)
     * @return string|null 'CP850', 'Windows-1252', oder null wenn nicht unterscheidbar
     */
    public static function detectDosVsWindowsEncoding(string $data): ?string {
        $result = self::detectLegacyEncoding($data);

        // Nur relevante Ergebnisse zurückgeben
        if ($result === null) {
            return null;
        }

        return match ($result) {
            'CP850', 'CP437' => 'CP850',
            'Windows-1252', 'ISO-8859-1', 'ISO-8859-15' => 'Windows-1252',
            'MacRoman' => 'Windows-1252', // MacRoman als Windows-1252 behandeln für Kompatibilität
            default => null,
        };
    }

    /**
     * Gibt das BOM (Byte Order Mark) für ein bestimmtes Encoding zurück.
     *
     * @param string $encoding Das Encoding
     * @return string|null Das BOM als Byte-String oder null wenn kein BOM für dieses Encoding existiert
     */
    public static function getBomForEncoding(string $encoding): ?string {
        $encoding = strtoupper($encoding);

        return match ($encoding) {
            'UTF-8' => self::BOM_UTF8,
            'UTF-16BE', 'UTF-16-BE' => self::BOM_UTF16_BE,
            'UTF-16LE', 'UTF-16-LE' => self::BOM_UTF16_LE,
            'UTF-16' => self::BOM_UTF16_LE,    // Little-Endian als Default
            'UTF-32BE', 'UTF-32-BE' => self::BOM_UTF32_BE,
            'UTF-32LE', 'UTF-32-LE' => self::BOM_UTF32_LE,
            'UTF-32' => self::BOM_UTF32_LE,    // Little-Endian als Default
            default => null,
        };
    }

    /**
     * Prüft ob ein String mit einem BOM (Byte Order Mark) beginnt und gibt das erkannte Encoding zurück.
     *
     * @param string $content Der zu prüfende String
     * @return string|null Das erkannte Encoding oder null wenn kein BOM gefunden wurde
     */
    public static function detectBomEncoding(string $content): ?string {
        if (str_starts_with($content, self::BOM_UTF8)) {
            return 'UTF-8';
        }
        if (str_starts_with($content, self::BOM_UTF32_LE)) {
            return 'UTF-32LE';
        }
        if (str_starts_with($content, self::BOM_UTF32_BE)) {
            return 'UTF-32BE';
        }
        if (str_starts_with($content, self::BOM_UTF16_LE)) {
            return 'UTF-16LE';
        }
        if (str_starts_with($content, self::BOM_UTF16_BE)) {
            return 'UTF-16BE';
        }
        return null;
    }

    /**
     * Entfernt ein BOM (Byte Order Mark) vom Anfang eines Strings.
     *
     * @param string $content Der zu bereinigende String
     * @return string Der String ohne BOM
     */
    public static function stripBom(string $content): string {
        // UTF-32 zuerst prüfen (4 Bytes)
        if (str_starts_with($content, self::BOM_UTF32_LE) || str_starts_with($content, self::BOM_UTF32_BE)) {
            return substr($content, 4);
        }
        // UTF-8 (3 Bytes)
        if (str_starts_with($content, self::BOM_UTF8)) {
            return substr($content, 3);
        }
        // UTF-16 (2 Bytes)
        if (str_starts_with($content, self::BOM_UTF16_LE) || str_starts_with($content, self::BOM_UTF16_BE)) {
            return substr($content, 2);
        }
        return $content;
    }

    /**
     * Stellt einem String ein BOM (Byte Order Mark) voran (Gegenstück zu {@see stripBom()}).
     *
     * Idempotent: Beginnt der Inhalt bereits mit dem BOM des angegebenen Encodings,
     * wird er unverändert zurückgegeben (kein doppeltes BOM). Für Encodings ohne
     * BOM (z.B. ISO-8859-1 oder unbekannte Angaben, vgl. {@see getBomForEncoding()})
     * wird der Inhalt ebenfalls unverändert zurückgegeben.
     *
     * @param string $content  Der Inhalt, dem das BOM vorangestellt werden soll
     * @param string $encoding Das Ziel-Encoding (Standard: UTF-8)
     * @return string          Der Inhalt mit genau einem führenden BOM (sofern das Encoding eines besitzt)
     */
    public static function prependBom(string $content, string $encoding = 'UTF-8'): string {
        $bom = self::getBomForEncoding($encoding);
        if ($bom === null || str_starts_with($content, $bom)) {
            return $content;
        }

        return $bom . $content;
    }

    /**
     * Entfernt nicht druckbare Zeichen aus einem String.
     *
     * @param string|null $input Der zu bereinigende String (null wird als leerer String behandelt).
     * @return string Der bereinigte String ohne nicht druckbare Zeichen.
     */
    public static function sanitizePrintable(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        return preg_replace('/[[:^print:]]/', ' ', $input) ?? '';
    }

    /**
     * Entfernt in XML 1.0 unzulässige Zeichen aus einem String.
     *
     * Erlaubt bleiben Tab (0x09), LF (0x0A) und CR (0x0D); alle übrigen
     * C0-Steuerzeichen (0x00–0x08, 0x0B, 0x0C, 0x0E–0x1F) werden entfernt, ebenso
     * U+FFFE, U+FFFF und als UTF-8 geschriebene einzelne Surrogate.
     * Druckbare Zeichen, Umlaute und sonstiges Unicode bleiben unangetastet –
     * im Gegensatz zu {@see sanitizePrintable()}, das auch diese verwirft.
     *
     * Die Prüfung ist byteweise (kein /u-Modifier): Da C0-Steuerbytes in gültigem
     * UTF-8 nie als Folgebytes auftreten (und 0xED/0xEF dort nur am Zeichenanfang
     * stehen), ist das für UTF-8 wie für Latin-1 sicher
     * und kann bei ungültigem UTF-8 nicht den ganzen String verwerfen.
     *
     * Nötig, weil solche Zeichen (z.B. aus fehlerhaften PDF-/CSV-Extraktionen)
     * sonst ungültiges camt-/pain-XML erzeugen.
     *
     * @param string|null $input Der zu bereinigende String (null -> leerer String).
     * @return string Der von XML-invaliden Steuerzeichen bereinigte String.
     */
    public static function stripInvalidXmlChars(?string $input): string {
        if ($input === null || $input === '') {
            return '';
        }
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]|\xED[\xA0-\xBF][\x80-\xBF]/', '', $input) ?? '';
    }

    /**
     * Bildet einen Freitext auf den SEPA-Zeichensatz (EPC217-08) ab.
     *
     * Basiszeichensatz laut DFÜ-Abkommen Anlage 3 / EPC „Latin Character Set":
     * 0–9, A–Z, a–z, Leerzeichen und die Sonderzeichen ' : ? , - ( + . ) /.
     *
     * Vorgehen: (1) Umlaute/ß + Diakritika nach ASCII falten (via {@see toAscii()},
     * Ä->AE … ß->ss). (2) Die „zu unterstützenden" Zusatzzeichen gemäß der EPC-Best-
     * Practice-Umsetzung konvertieren: & -> +, * -> ., $ -> ., % -> . (3) Alle danach
     * noch unzulässigen Zeichen (z.B. < > " @ #) durch ein Leerzeichen ersetzen,
     * Mehrfach-Leerzeichen kollabieren, Ränder trimmen.
     *
     * Für SEPA-Zahlungsinitiierung (pain) an Name/Verwendungszweck anzuwenden, damit
     * die erzeugten Nachrichten den geforderten Zeichenvorrat einhalten. Für
     * camt-Reporting NICHT nötig (dort gilt der volle Latin-1-Satz).
     *
     * @param string|null $input Der Eingabestring (null -> leerer String).
     * @return string Der auf den SEPA-Zeichensatz reduzierte String.
     */
    public static function toSepaRestrictedCharset(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        $ascii = self::toAscii($input);
        $ascii = strtr($ascii, ['&' => '+', '*' => '.', '$' => '.', '%' => '.']);
        $restricted = preg_replace("/[^A-Za-z0-9\\/\\-?:().,'+ ]/", ' ', $ascii) ?? '';
        return trim((string) preg_replace('/\s{2,}/', ' ', $restricted));
    }

    /**
     * Entfernt nicht-ASCII-Zeichen aus einem String.
     *
     * @param string|null $input Der zu bereinigende String (null wird als leerer String behandelt).
     * @return string Der bereinigte String ohne nicht-ASCII-Zeichen.
     */
    public static function removeNonAscii(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        return preg_replace('/[\x80-\xFF]/', '', $input) ?? '';
    }

    /**
     * Transliteriert einen String nach ASCII.
     *
     * Deutsche Umlaute werden zuerst ausgeschrieben (ä->ae, ö->oe, ü->ue, ß->ss,
     * Ä->Ae, Ö->Oe, Ü->Ue). Reiner ASCII-Text bleibt unverändert (bis auf Trim).
     * Sonst wird jedes Nicht-ASCII-Zeichen einzeln gefaltet (siehe
     * {@see foldCharToAscii()}): Zeichen ohne Buchstabenwert (Rahmenlinien,
     * Blöcke, Dingbats, Emoji, Nullbreite) fallen weg, Buchstaben anderer Schriften
     * und Sprachen werden romanisiert (ı->i, İ->I, ş->s, ł->l, é->e), was sich nicht
     * nach ASCII abbilden lässt, wird weggelassen - nie ein '?'. Ungültige
     * UTF-8-Bytes werden entfernt. Anschließend getrimmt. Das Ergebnis hängt nicht
     * von der Prozess-Locale ab.
     *
     * @param string|null $value Der Eingabestring (null wird als leerer String behandelt).
     * @return string Der ASCII-transliterierte, getrimmte String.
     */
    public static function toAscii(?string $value): string {
        if (self::isNullOrEmpty($value)) {
            return '';
        }

        $value = str_replace(
            ['ä', 'ö', 'ü', 'ß', 'Ä', 'Ö', 'Ü'],
            ['ae', 'oe', 'ue', 'ss', 'Ae', 'Oe', 'Ue'],
            $value
        );

        if (preg_match('/[^\x00-\x7F]/', $value) !== 1) {
            return trim($value);
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            $scrubbed = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            $value = is_string($scrubbed) && mb_check_encoding($scrubbed, 'UTF-8')
                ? $scrubbed
                : (preg_replace('/[\x80-\xFF]/', '', $value) ?? '');
        }

        $ascii = preg_replace_callback(
            '/[^\x00-\x7F]/u',
            static fn (array $m): string => self::foldCharToAscii($m[0]),
            $value
        );
        if ($ascii === null) {
            $ascii = preg_replace('/[\x80-\xFF]/', '', $value) ?? '';
        }

        return trim($ascii);
    }

    /**
     * Faltet ein einzelnes Nicht-ASCII-Zeichen nach ASCII.
     *
     * Die EINE Faltung fuer alle Aufrufer: {@see toAscii()}, die DATEV-Textfelder
     * in php-financial-formats und die Ziel-Encoding-Anpassung in ckonverter-core
     * nutzen sie, damit dasselbe Zeichen ueberall gleich romanisiert wird.
     * Umlaute schreiben die Aufrufer vorher aus (ae/oe/ue/ss); hier ankommende
     * Umlaute fallen auf ihren Grundbuchstaben (iconv) zurueck.
     *
     * Reihenfolge: (1) Zeichen ohne Buchstabenwert (Rahmen, Blöcke, Formen,
     * Dingbats, Emoji samt Variantenwähler, Nullbreiten) fallen weg. (2) iconv
     * //TRANSLIT unter fest gesetzter UTF-8-Locale: hält die bisherigen Ausgaben
     * byte-gleich (€->EUR, „->,,, —->--, ×->x, ½->1/2, ™->(TM)); ein '?' von iconv
     * gilt als Fehlschlag. (3) ICU-Romanisierung "Any-Latin; NFD; [:Nonspacing Mark:]
     * Remove; NFC; Latin-ASCII" (falls ext-intl vorhanden) für alles, was iconv nicht
     * kennt oder das locale-abhängig war (ı, İ, ş, ł, é unter LC_CTYPE 'C'; Ж).
     * (4) Was danach noch kein ASCII ist, fällt weg. Ergebnis je Zeichen gecacht.
     */
    public static function foldCharToAscii(string $char): string {
        static $cache = [];
        static $transliterator = false;

        if (isset($cache[$char])) {
            return $cache[$char];
        }

        if (preg_match('/^[\x{200B}-\x{200D}\x{2060}\x{2500}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{1F000}-\x{1FAFF}]$/u', $char) === 1) {
            return $cache[$char] = '';
        }

        $isAscii = static fn (mixed $s): bool => is_string($s) && $s !== '' && preg_match('/[^\x20-\x7E]/', $s) !== 1;

        $previousLocale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8', 'en_US.utf8');
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $char);
        if (is_string($previousLocale)) {
            setlocale(LC_CTYPE, $previousLocale);
        }

        if (!$isAscii($folded) || str_contains((string) $folded, '?')) {
            if ($transliterator === false) {
                $transliterator = class_exists(\Transliterator::class)
                    ? (\Transliterator::create('Any-Latin; NFD; [:Nonspacing Mark:] Remove; NFC; Latin-ASCII'))
                    : null;
            }
            $folded = $transliterator instanceof \Transliterator ? $transliterator->transliterate($char) : false;
            if (!$isAscii($folded)) {
                $folded = '';
            }
        }

        if (count($cache) >= 4096) {
            $cache = [];
        }

        return $cache[$char] = (string) $folded;
    }

    /**
     * Kürzt einen Text auf eine maximale Länge und fügt optional ein Suffix hinzu.
     *
     * Für einfaches Kürzen ohne Suffix: truncate($text, $length, '')
     * Ist neben dem Suffix kein Platz für Text, entfällt es: truncate('abcdef', 3) => 'abc'.
     *
     * @param string|null $text Der zu kürzende Text (null wird als leerer String behandelt).
     * @param int $maxLength Die maximale Länge des Textes (inkl. Suffix).
     * @param string $suffix Das Suffix, das hinzugefügt wird (Standard: '...'). Leerer String für kein Suffix.
     * @return string Der gekürzte Text mit Suffix, oder der Original-Text wenn kürzer.
     */
    public static function truncate(?string $text, int $maxLength, string $suffix = '...', bool $trim = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        if ($trim) {
            $text = trim($text);
        }

        $maxLength = max(0, $maxLength);
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        $textLength = $maxLength - mb_strlen($suffix);

        return $textLength > 0 ? mb_substr($text, 0, $textLength) . $suffix : mb_substr($text, 0, $maxLength);
    }

    /**
     * Überprüft, ob ein String ASCII-Zeichen enthält.
     *
     * @param string $input Der zu überprüfende String.
     * @return bool True, wenn der String nur ASCII-Zeichen enthält, sonst false.
     */
    public static function isAscii(string $input): bool {
        return mb_check_encoding($input, 'ASCII');
    }

    /**
     * Konvertiert HTML-Entities in einen Text (UTF-8).
     *
     * @param string $input Der zu konvertierende Text.
     * @return string Der konvertierte Text ohne HTML-Entities.
     */
    public static function htmlEntitiesToText(string $input): string {
        return html_entity_decode($input, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Konvertiert einen Text in HTML-Entities (UTF-8).
     *
     * @param string $input Der zu konvertierende Text.
     * @return string Der konvertierte Text mit HTML-Entities.
     */
    public static function textToHtmlEntities(string $input): string {
        return htmlentities($input, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Normalisiert Whitespace in einem String. Zeilenumbrüche und mehrere Leerzeichen werden durch ein einzelnes Leerzeichen ersetzt.
     *
     * Der String wird zusätzlich getrimmt. Im Gegensatz zu collapseWhitespace()
     * wird hier auch am Anfang und Ende normalisiert.
     *
     * @param string|null $input Der zu normalisierende String (null wird als leerer String behandelt).
     * @param bool $unicode Unicode-Leerraum (z.B. NBSP U+00A0, U+202F, U+3000) mit einbeziehen (Standard: false).
     * @return string Der normalisierte und getrimmte String.
     * @see collapseWhitespace() Für Kollabieren ohne Trimmen.
     * @see normalizeInlineWhitespace() Für Kollabieren unter Erhalt von Zeilenumbrüchen.
     */
    public static function normalizeWhitespace(?string $input, bool $unicode = false): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        if ($unicode) {
            return trim(self::collapseWhitespace($input, true));
        }
        return preg_replace('/\s+/', ' ', trim($input)) ?? '';
    }

    /**
     * Normalisiert Whitespace in einem String. Mehrere Leerzeichen oder Tabs werden durch ein einzelnes Leerzeichen ersetzt. Zeilenumbrüche bleiben erhalten.
     *
     * @param string|null $input Der zu normalisierende String (null wird als leerer String behandelt).
     * @return string Der normalisierte String.
     */
    public static function normalizeInlineWhitespace(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        return preg_replace('/[ \t]{2,}/u', ' ', $input) ?? '';
    }

    /**
     * Normalisiert einen Spalten-/Header-Namen für tolerante Vergleiche.
     *
     * Reihenfolge: BOM entfernen, U+FEFF (ZWNBSP) im Text verwerfen, jede Whitespace-Folge
     * (inkl. geschütztem Leerzeichen U+00A0) auf ein Leerzeichen kollabieren, trimmen,
     * Kleinbuchstaben (UTF-8). " Beginn ", "BEGINN" und "Beginn" ergeben so denselben Schlüssel.
     *
     * @param string|null $name Der Spaltenname (null wird als leerer String behandelt).
     * @return string Der normalisierte Schlüssel.
     * @see \CommonToolkit\Entities\CSV\HeaderLine::getColumnIndex() Nutzer der Normalisierung (CSV)
     * @see \CommonToolkit\Entities\XLSX\Sheet::getColumnIndex() Nutzer der Normalisierung (XLSX)
     */
    public static function normalizeColumnName(?string $name): string {
        if (self::isNullOrEmpty($name)) {
            return '';
        }

        $name = str_replace("\u{FEFF}", '', self::stripBom($name));
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $name);
        if ($collapsed === null) {
            // Kein gültiges UTF-8 -> byteweise kollabieren statt leer zurückzugeben
            $collapsed = preg_replace('/\s+/', ' ', $name) ?? $name;
        }

        return self::toLower(trim($collapsed));
    }

    /**
     * Konvertiert einen String in Kleinbuchstaben (UTF-8).
     *
     * @param string|null $input Der zu konvertierende String (null wird als leerer String behandelt).
     * @return string Der konvertierte String in Kleinbuchstaben.
     */
    public static function toLower(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        return mb_strtolower($input, 'UTF-8');
    }

    /**
     * Konvertiert einen String in Großbuchstaben (UTF-8).
     *
     * @param string|null $input Der zu konvertierende String (null wird als leerer String behandelt).
     * @return string Der konvertierte String in Großbuchstaben.
     */
    public static function toUpper(?string $input): string {
        if (self::isNullOrEmpty($input)) {
            return '';
        }
        return mb_strtoupper($input, 'UTF-8');
    }

    /**
     * Ermittelt die Zeichenkodierung eines Strings.
     *
     * @param string $text Der zu überprüfende Text.
     * @return string|false Die erkannte Kodierung oder false, wenn keine erkannt wurde.
     */
    public static function detectEncoding(string $text): string|false {
        if (trim($text) === '') {
            return self::logDebugAndReturn(false, "detectEncoding: leerer String übergeben");
        }

        // UTF-8 mit Legacy-Bytes (gemischter Text): der Reparaturweg, keine Einzelkodierung
        if (self::isUtf8WithLegacyBytes($text)) {
            return self::logDebugAndReturn('UTF-8', "detectEncoding: UTF-8 mit Legacy-Bytes");
        }

        // Versuch über ShellChardet (sofern chardet installiert)
        try {
            $encoding = ShellChardet::detect($text);
            if ($encoding !== false) {
                // Latin-Variante ohne ihre Bytes (ISO-8859-9 fuer deutsches Latin-1), Euro-Regel;
                // CJK-Kodierung ohne CJK-Dichte (deutscher DOS-Text als Shift_JIS/CP949)
                $encoding = self::refineMultibyteEncoding($text, self::refineLatinEncoding($text, $encoding));

                return self::logDebugAndReturn($encoding, "ShellChardet erkannte: $encoding");
            }
            self::logWarning("ShellChardet konnte keine Kodierung erkennen.");
        } catch (Throwable $e) {
            self::logWarning("ShellChardet-Ausnahme: " . $e->getMessage());
        }

        // Fallback auf mb_detect_encoding
        $fallback = mb_detect_encoding($text, ['UTF-8', 'ISO-8859-1', 'Windows-1252', 'ASCII'], true);
        if ($fallback !== false) {
            return self::logDebugAndReturn($fallback, "Fallback mit mb_detect_encoding erkannte: $fallback");
        }

        return self::logErrorAndReturn(false, "detectEncoding: Keine Kodierung erkannt");
    }

    /**
     * Überprüft, ob ein String ein bestimmtes Schlüsselwort enthält.
     *
     * WORD_START und WORD setzen Unicode-Wortgrenzen wie {@see replaceWords()}
     * (Buchstaben und Ziffern zählen zum Wort, Bindestrich und Satzzeichen nicht);
     * Leerraum im Begriff passt auf beliebigen Leerraum, auch einen Zeilenumbruch.
     *
     * @param string $haystack Der zu durchsuchende String.
     * @param array<string>|string $keywords Ein Array oder ein einzelner String mit den Schlüsselwörtern.
     * @param SearchMode $mode Der Suchmodus (EXACT, CONTAINS, STARTS_WITH, ENDS_WITH, REGEX, WORD_START, WORD).
     * @param bool $caseSensitive Optional: Groß-/Kleinschreibung beachten (Standard: false).
     * @return bool True, wenn eines der Schlüsselwörter gefunden wurde, sonst false.
     */
    public static function containsKeyword(string $haystack, array|string $keywords, SearchMode $mode = SearchMode::CONTAINS, bool $caseSensitive = false): bool {
        if (!is_array($keywords)) {
            $keywords = [$keywords];
        }

        foreach ($keywords as $keyword) {
            if ($keyword === '') {
                continue;
            }

            $h = $caseSensitive ? $haystack : mb_strtolower($haystack);
            $k = $caseSensitive ? $keyword : mb_strtolower($keyword);

            $found = match ($mode) {
                SearchMode::EXACT => trim($h) === trim($k),
                SearchMode::CONTAINS => str_contains($h, $k),
                SearchMode::STARTS_WITH => str_starts_with($h, $k),
                SearchMode::ENDS_WITH => str_ends_with($h, $k),
                SearchMode::REGEX => @preg_match($k, $haystack) === 1,
                SearchMode::WORD_START, SearchMode::WORD => self::containsWord($haystack, $keyword, $mode === SearchMode::WORD, $caseSensitive),
            };

            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Welche der Begriffe trifft der Text? Begriffe werden getrimmt, kürzere
     * als `$minLength` Zeichen und Dubletten entfallen; die Reihenfolge bleibt
     * die der Eingabe. Wirft nie: Ein ungültiges Muster (REGEX) oder ungültiges
     * UTF-8 ergibt keinen Treffer, Nicht-Text-Werte werden übergangen.
     *
     * @param array<mixed> $keywords Suchbegriffe.
     * @param int $minLength Mindestlänge eines Begriffs in Zeichen (mb_strlen).
     * @return list<string> Die getroffenen Begriffe in getrimmter Form.
     */
    public static function matchingKeywords(string $haystack, array $keywords, SearchMode $mode = SearchMode::CONTAINS, bool $caseSensitive = false, int $minLength = 0): array {
        $found = [];
        $seen = [];
        foreach ($keywords as $keyword) {
            if (!is_string($keyword)) {
                continue;
            }
            $keyword = trim($keyword);
            if ($keyword === '' || isset($seen[$keyword]) || mb_strlen($keyword) < $minLength) {
                continue;
            }
            $seen[$keyword] = true;
            if (self::containsKeyword($haystack, $keyword, $mode, $caseSensitive)) {
                $found[] = $keyword;
            }
        }

        return $found;
    }

    /** Begriff ab einer Wortgrenze, mit `$whole` auch bis zu einer. */
    private static function containsWord(string $haystack, string $keyword, bool $whole, bool $caseSensitive): bool {
        $parts = preg_split('/\s+/u', trim($keyword), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false || $parts === []) {
            return false;
        }
        $body = implode('\s+', array_map(static fn (string $part): string => preg_quote($part, '/'), $parts));
        $pattern = '/(?<![\p{L}\p{N}])' . $body . ($whole ? '(?![\p{L}\p{N}])' : '') . '/u' . ($caseSensitive ? '' : 'i');

        return @preg_match($pattern, $haystack) === 1;
    }

    /**
     * Entfernt unerwünschte Zeichenketten aus einem String und trimmt den Rest auf die angegebenen Trim-Zeichen.
     *
     * @param string $input Der zu bereinigende String.
     * @param array<string> $unwanted Array der zu entfernenden Zeichenketten.
     * @param string $trimChars Zeichen, die am Anfang und Ende getrimmt werden.
     * @return string Der bereinigte String.
     */
    public static function cleanFromList(string $input, array $unwanted, string $trimChars = " ;,"): string {
        foreach ($unwanted as $needle) {
            $input = str_replace($needle, '', $input);
        }

        return trim($input, $trimChars);
    }

    /**
     * Ersetzt ganze Wörter oder Phrasen anhand einer Ersetzungs-Map (falsch => richtig).
     *
     * Wortgrenzen werden über Unicode-Lookarounds bestimmt ((?<![\p{L}\p{N}]) … (?![\p{L}\p{N}])),
     * da PCRE-\b ASCII-basiert arbeitet und an Umlauten falsche Grenzen setzt. Satzzeichen und
     * Bindestriche gelten als Wortgrenze, Teilwörter werden nie ersetzt. Mehrwort-Schlüssel
     * matchen flexibel über beliebigen Whitespace; längere Schlüssel gewinnen gegen kürzere
     * (Phrase vor Teilwort). strtr()/str_replace() sind hierfür bewusst ungeeignet: keine
     * Wortgrenzen, kein Case-Erhalt.
     *
     * @param string $text Der Ausgangstext.
     * @param array<string, string> $map Ersetzungen (Schlüssel = zu ersetzendes Wort bzw. Phrase).
     * @param bool $caseSensitive Optional: Groß-/Kleinschreibung beim Matching beachten (Standard: false).
     * @param bool $preserveCase Optional: Case-Muster des Treffers auf die Ersetzung übertragen; nur bei case-insensitivem Matching wirksam (Standard: true).
     * @return string Der Text mit ersetzten Wörtern.
     * @see matchCase() Für die Case-Übertragung.
     */
    public static function replaceWords(string $text, array $map, bool $caseSensitive = false, bool $preserveCase = true): string {
        if ($text === '' || $map === []) {
            return $text;
        }

        $lookup = [];
        $keys = [];
        foreach ($map as $wrong => $correct) {
            $wrong = self::normalizeWhitespace((string) $wrong);
            if ($wrong === '') {
                continue;
            }
            $lookup[$caseSensitive ? $wrong : self::toLower($wrong)] = $correct;
            $keys[] = $wrong;
        }
        if ($keys === []) {
            return $text;
        }

        usort($keys, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $flags = $caseSensitive ? 'u' : 'iu';
        // Chunking schützt sehr große Maps vor PCRE-Pattern-Limits.
        foreach (array_chunk($keys, 500) as $chunk) {
            $alternatives = array_map(
                fn (string $key): string => str_replace(' ', '\s+', preg_quote($key, '/')),
                $chunk
            );
            $pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', $alternatives) . ')(?![\p{L}\p{N}])/' . $flags;

            $text = preg_replace_callback($pattern, function (array $match) use ($lookup, $caseSensitive, $preserveCase): string {
                $found = self::normalizeWhitespace($match[0]);
                $replacement = $lookup[$caseSensitive ? $found : self::toLower($found)] ?? null;
                if ($replacement === null) {
                    return $match[0];
                }

                return (!$caseSensitive && $preserveCase) ? self::matchCase($match[0], $replacement) : $replacement;
            }, $text) ?? $text;
        }

        return $text;
    }

    /**
     * Überträgt das Case-Muster eines Quellworts auf einen Ersetzungstext (Autokorrektur-Semantik).
     *
     * Die Schreibweise der Ersetzung gilt als kuratiert und wird nie abgesenkt — sie wird nur
     * eskaliert: Quelle komplett groß (ab 2 Zeichen) => Ersetzung groß; Quelle in Title-Case =>
     * Ersetzung in Title-Case, aber nur wenn die Ersetzung komplett klein ist (Schreibweisen wie
     * "E-Mail" bleiben erhalten). Kleingeschriebene oder gemischte Quellen lassen die Ersetzung
     * unverändert.
     *
     * @param string $source Das Quellwort, dessen Case-Muster übernommen wird.
     * @param string $replacement Der zu formende Ersetzungstext.
     * @return string Die dem Quellmuster angepasste Ersetzung.
     */
    public static function matchCase(string $source, string $replacement): string {
        if ($source === '' || $replacement === '' || $source === self::toLower($source)) {
            return $replacement;
        }

        if (mb_strlen($source) > 1 && $source === self::toUpper($source)) {
            return self::toUpper($replacement);
        }
        if ($source === self::titleCase(self::toLower($source)) && $replacement === self::toLower($replacement)) {
            return self::titleCase($replacement);
        }

        return $replacement;
    }

    /**
     * Zerlegt einen Text in gleichmäßige Blöcke, z. B. für SEPA-Verwendungszwecke.
     *
     * @param string|null $text        Der zu zerlegende Text.
     * @param int         $blockLength Maximale Länge pro Block (Standard: 27).
     * @param int         $maxBlocks   Maximale Anzahl Blöcke (Standard: 14).
     * @param string      $padChar     Zeichen zum Auffüllen, wenn kürzer (Standard: Leerzeichen).
     * @param bool        $normalize   Optional: mehrfache Leerzeichen zusammenfassen.
     * @return string[]   Ein Array mit genau `$maxBlocks` Einträgen.
     */
    public static function splitFixedWidth(?string $text, int $blockLength = 27, int $maxBlocks = 14, string $padChar = ' ', bool $normalize = true): array {
        if ($text === null || trim($text) === '') {
            return array_fill(0, $maxBlocks, '');
        }

        if ($normalize) {
            $text = self::normalizeWhitespace($text);
        }

        $blocks = [];
        while (mb_strlen($text) > 0 && count($blocks) < $maxBlocks) {
            $chunk = self::pad($text, $blockLength, $padChar, STR_PAD_RIGHT);
            $chunk = mb_substr($chunk, 0, $blockLength);
            $blocks[] = $chunk;
            $text = mb_substr($text, $blockLength);
        }

        return array_pad($blocks, $maxBlocks, '');
    }

    /**
     * Überprüft, ob ein String einem bestimmten Zeichensatz (Klein-/Groß-/Camel-/Title-Case) entspricht, wobei bestimmte zusätzliche Zeichen erlaubt sind.
     *
     * @param string $text Der zu überprüfende Text.
     * @param CaseType $case Der zu überprüfende Zeichensatz (LOWER, UPPER, CAMEL, TITLE, LOOSE_CAMEL).
     * @return bool True, wenn der Text dem angegebenen Zeichensatz entspricht, sonst false.
     */
    public static function isCaseWithExtras(string $text, CaseType $case): bool {
        $lower = 'a-zäöüß';
        $upper = 'A-ZÄÖÜẞ';

        $lines = preg_split('/\r\n|\r|\n/u', $text);
        if ($lines === false) {
            return false;
        }

        $lines = array_filter($lines, fn ($line) => trim($line) !== '');

        foreach ($lines as $line) {
            $result = match ($case) {
                CaseType::LOWER => preg_match("/^[$lower" . self::REGEX_ALLOWED_EXTRAS . "]+$/u", $line) === 1,
                CaseType::UPPER => preg_match("/^[$upper" . self::REGEX_ALLOWED_EXTRAS . "]+$/u", $line) === 1,
                CaseType::CAMEL => self::isCamelCaseWithExtras($line),
                CaseType::TITLE => self::isTitleCase($line),
                CaseType::LOOSE_CAMEL => self::isLooseCamelCase($line),
            };

            if (!$result) {
                return false;
            }
        }

        return true;
    }

    /**
     * Löscht eine optionale Start- und/oder Endzeichenkette aus einer Zeile.
     */
    public static function stripStartEnd(string $line, ?string $start = null, ?string $end = null): string {
        $result = trim($line);

        if (!empty($result)) {
            if (!empty($start) && str_starts_with($result, $start)) {
                $result = substr($result, strlen($start));
            }
            if (!empty($end) && str_ends_with($result, $end)) {
                $result = substr($result, 0, -strlen($end));
            }
            $result = trim($result);
        }
        return $result;
    }

    private static function isCamelCaseWithExtras(string $text): bool {
        return preg_match("/^[a-zäöüß]+(?:[A-ZÄÖÜẞ][a-zäöüß]+)+(?:[" . self::REGEX_ALLOWED_EXTRAS . "]*)$/u", $text) === 1;
    }

    private static function isLooseCamelCase(string $text): bool {
        return preg_match("/^[a-zA-ZäöüÄÖÜß]+(?:[A-ZÄÖÜẞ][a-zäöüß]+)*(?:[" . self::REGEX_ALLOWED_EXTRAS . "]*)$/u", $text) === 1;
    }

    private static function isTitleCase(string $text): bool {
        $words = preg_split('/\s+/', trim($text));
        if (!$words) {
            return false;
        }

        foreach ($words as $word) {
            if (!preg_match("/^[A-ZÄÖÜ][a-zäöüß]*(?:[" . self::REGEX_ALLOWED_EXTRAS . "])?$/u", $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ermittelt den typisierten Wert eines Strings.
     * Priorität: Unix-Timestamp -> Integer -> Float -> Boolean -> DateTime -> String
     *
     * Eine Rufnummer mit Landesvorwahl ("+4930123456") bleibt String.
     *
     * @param string $value Der zu typisierende String
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @param bool $detectTimestamps Zehnstellige Zahlen als Unix-Timestamp lesen; bei Spalten mit Konto-,
     *                               Kunden- oder Belegnummern abschalten
     * @return mixed Der typisierte Wert
     */
    public static function parseToTypedValue(string $value, CountryCode $country = CountryCode::Germany, bool $detectTimestamps = true): mixed {
        if ($value === '') {
            return $value;
        }

        $trimmed = trim($value);

        // Excel-Textpräfix entfernen: '-902.36' -> -902.36
        $trimmed = CSV\StringHelper::stripExcelTextPrefix($trimmed);

        // Spezialfall: Unix Timestamps (10 Stellen) als DateTime erkennen
        if ($detectTimestamps && ctype_digit($trimmed) && strlen($trimmed) === 10) {
            $timestamp = (int) $trimmed;
            if ($timestamp > 946684800 && $timestamp < 2147483647) { // 2000-2038
                $dateTime = DateTimeImmutable::createFromFormat('U', $trimmed);
                if ($dateTime !== false) {
                    return $dateTime;
                }
            }
        }

        // Als Zahl verlöre eine Rufnummer das "+" der Landesvorwahl.
        if (preg_match('/^\+\d{7,15}$/D', $trimmed) === 1) {
            return $trimmed;
        }

        // Deutsche/europäische Zahlenformatierung: Punkt als Tausendertrennzeichen erkennen
        // Beispiele: 2.000 -> 2000, 1.234.567 -> 1234567, -2.000,50 -> -2000.50
        // Nicht betroffen: -902.36 (nur 2 Ziffern nach Punkt), 2.5 (nur 1 Ziffer)
        if ($country === CountryCode::Germany && preg_match('/^[+-]?\d{1,3}(\.\d{3})+(,\d+)?$/', $trimmed)) {
            $normalized = NumberHelper::normalizeDecimal($trimmed, $country);
            // Ohne Dezimalkomma im Original -> int, sonst float
            if (!str_contains($trimmed, ',')) {
                return (int) $normalized;
            }
            return $normalized;
        }

        // Integer prüfen (aber nicht bei mehrstelligen Zahlen mit führenden Nullen)
        if (filter_var($trimmed, FILTER_VALIDATE_INT) !== false) {
            // Führende Nullen bei mehrstelligen Zahlen beibehalten
            if (strlen($trimmed) > 1 && str_starts_with($trimmed, '0')) {
                return $trimmed; // Als String beibehalten
            }
            return (int) $trimmed;
        }

        // Float prüfen (deutsche Komma normalisieren)
        $normalized = str_replace(',', '.', $trimmed);
        if (filter_var($normalized, FILTER_VALIDATE_FLOAT) !== false) {
            // Führende Nullen bei ganzen Zahlen beibehalten (aber nicht bei Dezimalzahlen)
            if (strlen($trimmed) > 1 && str_starts_with($trimmed, '0') && !str_contains($trimmed, '.') && !str_contains($trimmed, ',')) {
                return $trimmed; // Als String beibehalten
            }
            return (float) $normalized;
        }

        // Boolean prüfen
        $lower = strtolower($trimmed);
        if (in_array($lower, ['true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['false', 'no', 'off'], true)) {
            return false;
        }

        // DateTime prüfen
        $dateTime = DateHelper::parseDateTime($trimmed, $country);
        if ($dateTime !== null) {
            return $dateTime;
        }

        // Fallback: String
        return $value;
    }

    /**
     * Versucht einen String als DateTime zu parsen.
     *
     * Delegiert an DateHelper::parseDateTime() für konsistente Datums-Verarbeitung.
     *
     * @param string $value Der zu parsende String
     * @param CountryCode $country Das Land für länder-spezifische Formatinterpretation
     * @return DateTimeImmutable|null Das DateTime-Objekt oder null
     * @see DateHelper::parseDateTime() Für die vollständige Implementierung.
     */
    public static function parseDateTime(string $value, CountryCode $country = CountryCode::Germany): ?DateTimeImmutable {
        return DateHelper::parseDateTime($value, $country);
    }

    /**
     * Prüft, ob ein String eine gültige Ganzzahl ist.
     */
    public static function isInt(string $value): bool {
        return filter_var(trim($value), FILTER_VALIDATE_INT) !== false;
    }

    /**
     * Prüft, ob ein String eine gültige Fließkommazahl ist.
     */
    public static function isFloat(string $value): bool {
        $normalized = str_replace(',', '.', trim($value));
        return filter_var($normalized, FILTER_VALIDATE_FLOAT) !== false;
    }

    /**
     * Prüft, ob ein String ein gültiger Boolean ist.
     */
    public static function isBool(string $value): bool {
        $lower = strtolower(trim($value));
        return in_array($lower, ['true', 'false', 'yes', 'no', 'on', 'off'], true);
    }

    /**
     * Wandelt einen (Import-/Formular-/CSV-)Wert tolerant in einen Boolean um.
     *
     * - bool wird durchgereicht; int/float 1 -> true, 0 -> false, andere Zahlen -> $default.
     * - Strings werden getrimmt und per mb_strtolower verglichen: Standardlisten
     *   {@see PARSE_BOOL_TRUTHY} / {@see PARSE_BOOL_FALSY} (DE/EN/FR/IT/ES).
     * - null, Leerstring und unbekannte Werte (auch andere Typen) -> $default.
     *
     * Eigene Listen ersetzen die jeweilige Standardliste vollständig (Einträge
     * werden ebenfalls getrimmt/kleingeschrieben).
     *
     * @param mixed $value Der zu interpretierende Wert.
     * @param bool|null $default Rückgabe für leere/unbekannte Werte (Standard: null).
     * @param list<string>|null $truthy Eigene Wahr-Werte (null = Standardliste).
     * @param list<string>|null $falsy Eigene Falsch-Werte (null = Standardliste).
     * @return bool|null Der Boolean oder $default.
     */
    public static function parseBool(mixed $value, ?bool $default = null, ?array $truthy = null, ?array $falsy = null): ?bool {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return match (true) {
                $value == 1 => true,
                $value == 0 => false,
                default => $default,
            };
        }

        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return $default;
        }

        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return $default;
        }

        $normalize = static fn (string $entry): string => mb_strtolower(trim($entry));
        if (in_array($normalized, $truthy === null ? self::PARSE_BOOL_TRUTHY : array_map($normalize, $truthy), true)) {
            return true;
        }
        if (in_array($normalized, $falsy === null ? self::PARSE_BOOL_FALSY : array_map($normalize, $falsy), true)) {
            return false;
        }

        return $default;
    }

    /**
     * Prüft, ob ein String ein gültiges Datum/Zeit ist.
     */
    public static function isDateTime(string $value, ?string $format = null): bool {
        return DateHelper::isDateTime($value, $format);
    }

    /**
     * Erzeugt einen URL-freundlichen Slug aus einem String.
     *
     * @param string $text Der zu konvertierende Text.
     * @param string $separator Trennzeichen (Standard: '-').
     * @param bool $lowercase In Kleinbuchstaben konvertieren (Standard: true).
     * @return string Der erzeugte Slug.
     */
    public static function slugify(string $text, string $separator = '-', bool $lowercase = true): string {
        // Transliteration: Umlaute und Sonderzeichen ersetzen
        $replacements = [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
            'Ä' => 'Ae',
            'Ö' => 'Oe',
            'Ü' => 'Ue',
            'à' => 'a',
            'á' => 'a',
            'â' => 'a',
            'ã' => 'a',
            'å' => 'a',
            'è' => 'e',
            'é' => 'e',
            'ê' => 'e',
            'ë' => 'e',
            'ì' => 'i',
            'í' => 'i',
            'î' => 'i',
            'ï' => 'i',
            'ò' => 'o',
            'ó' => 'o',
            'ô' => 'o',
            'õ' => 'o',
            'ø' => 'o',
            'ù' => 'u',
            'ú' => 'u',
            'û' => 'u',
            'ý' => 'y',
            'ÿ' => 'y',
            'ñ' => 'n',
            'ç' => 'c',
            'À' => 'A',
            'Á' => 'A',
            'Â' => 'A',
            'Ã' => 'A',
            'Å' => 'A',
            'È' => 'E',
            'É' => 'E',
            'Ê' => 'E',
            'Ë' => 'E',
            'Ì' => 'I',
            'Í' => 'I',
            'Î' => 'I',
            'Ï' => 'I',
            'Ò' => 'O',
            'Ó' => 'O',
            'Ô' => 'O',
            'Õ' => 'O',
            'Ø' => 'O',
            'Ù' => 'U',
            'Ú' => 'U',
            'Û' => 'U',
            'Ý' => 'Y',
            'Ñ' => 'N',
            'Ç' => 'C',
            '&' => 'und',
            '@' => 'at',
        ];

        $text = strtr($text, $replacements);

        // Nicht-alphanumerische Zeichen durch Separator ersetzen
        $text = preg_replace('/[^a-zA-Z0-9]+/', $separator, $text) ?? '';

        // Mehrfache Separatoren entfernen
        $text = preg_replace('/' . preg_quote($separator, '/') . '+/', $separator, $text) ?? '';

        // Separator am Anfang und Ende entfernen
        $text = trim($text, $separator);

        return $lowercase ? strtolower($text) : $text;
    }

    /**
     * Konvertiert CamelCase zu snake_case.
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @return string Der konvertierte Text.
     */
    public static function camelToSnake(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $result = preg_replace('/([a-z])([A-Z])/', '$1_$2', $text) ?? $text;
        return strtolower($result);
    }

    /**
     * Konvertiert snake_case zu camelCase.
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @param bool $pascalCase PascalCase statt camelCase (Standard: false).
     * @return string Der konvertierte Text.
     */
    public static function snakeToCamel(?string $text, bool $pascalCase = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $result = str_replace('_', '', ucwords($text, '_'));
        return $pascalCase ? $result : lcfirst($result);
    }

    /**
     * Konvertiert kebab-case zu camelCase.
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @param bool $pascalCase PascalCase statt camelCase (Standard: false).
     * @return string Der konvertierte Text.
     */
    public static function kebabToCamel(?string $text, bool $pascalCase = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $result = str_replace('-', '', ucwords($text, '-'));
        return $pascalCase ? $result : lcfirst($result);
    }

    /**
     * Konvertiert camelCase zu kebab-case.
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @return string Der konvertierte Text.
     */
    public static function camelToKebab(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $result = preg_replace('/([a-z])([A-Z])/', '$1-$2', $text) ?? $text;
        return strtolower($result);
    }

    /**
     * Maskiert Teile eines Strings (z.B. für Kreditkartennummern, E-Mails).
     *
     * @param string|null $text Der zu maskierende Text (null wird als leerer String behandelt).
     * @param int $visibleStart Anzahl sichtbarer Zeichen am Anfang (Standard: 0).
     * @param int $visibleEnd Anzahl sichtbarer Zeichen am Ende (Standard: 4).
     * @param string $maskChar Das Maskierungszeichen (Standard: '*').
     * @return string Der maskierte Text.
     */
    public static function mask(?string $text, int $visibleStart = 0, int $visibleEnd = 4, string $maskChar = '*'): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $length = mb_strlen($text);

        if ($length <= $visibleStart + $visibleEnd) {
            return $text;
        }

        $start = mb_substr($text, 0, $visibleStart);
        $end = $visibleEnd > 0 ? mb_substr($text, -$visibleEnd) : '';
        $maskLength = $length - $visibleStart - $visibleEnd;

        return $start . str_repeat($maskChar, $maskLength) . $end;
    }

    /**
     * Teilt einen Text in ein Array von gleichmäßigen Blöcken auf.
     *
     * @param string|null $text Der zu teilende Text (null wird als leerer String behandelt).
     * @param int $count Die maximale Anzahl der Blöcke (Standard: 14).
     * @param int $length Die maximale Länge pro Block (Standard: 27).
     * @param bool $trimEmpty Leere Blöcke am Ende entfernen (Standard: true).
     * @return string[] Ein Array mit den Textblöcken.
     *
     * @see splitFixedWidth() Für SEPA-konforme Blöcke mit Padding auf feste Länge.
     */
    public static function splitTextToArray(?string $text, int $count = 14, int $length = 27, bool $trimEmpty = true): array {
        if ($text === null || trim($text) === '') {
            return $trimEmpty ? [] : array_fill(0, $count, '');
        }

        if ($count < 1) {
            return [];
        }

        $text = trim($text);
        if ($length < 1) {
            // Ohne Blocklänge gibt es keine Blöcke; negativ zählt sie wie in mb_substr() vom Ende.
            $parts = [];
            for ($i = 0; $i < $count; $i++) {
                $part = mb_substr($text, $i * $length, $length);
                if ($trimEmpty && $part === '') {
                    break;
                }
                $parts[] = $part;
            }

            return $parts;
        }

        // Ein Durchgang statt mb_substr() je Block: das zählt jedes Mal vom Textanfang.
        if ($count <= intdiv(PHP_INT_MAX, $length)) {
            $text = mb_substr($text, 0, $count * $length);
        }
        $parts = mb_str_split($text, $length);

        return $trimEmpty ? $parts : array_pad($parts, $count, '');
    }

    /**
     * Maskiert eine E-Mail-Adresse (z.B. j***@example.com).
     *
     * @param string|null $email Die zu maskierende E-Mail (null wird als leerer String behandelt).
     * @param string $maskChar Das Maskierungszeichen (Standard: '*').
     * @return string Die maskierte E-Mail.
     */
    public static function maskEmail(?string $email, string $maskChar = '*'): string {
        if (self::isNullOrEmpty($email)) {
            return '';
        }
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return self::mask($email, 1, 1, $maskChar);
        }

        $local = $parts[0];
        $domain = $parts[1];

        $maskedLocal = mb_strlen($local) > 2
            ? mb_substr($local, 0, 1) . str_repeat($maskChar, mb_strlen($local) - 1)
            : $local;

        return $maskedLocal . '@' . $domain;
    }

    /**
     * Zählt die Wörter in einem String.
     *
     * Verwendet einfache Leerzeichen-basierte Worttrennung.
     *
     * @param string $text Der zu zählende Text.
     * @param string $locale Reserviert für zukünftige locale-basierte Worttrennung (derzeit unbenutzt).
     * @return int Anzahl der Wörter.
     */
    public static function wordCount(string $text, string $locale = 'de_DE'): int {
        // Whitespace normalisieren
        $text = preg_replace('/\s+/', ' ', trim($text));

        if ($text === '') {
            return 0;
        }

        // Einfache Wortanzahl basierend auf Leerzeichen
        return count(preg_split('/\s+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * Prüft, ob ein String mit einem bestimmten Teilstring beginnt.
     *
     * @param string $haystack Der zu prüfende String.
     * @param string $needle Der gesuchte Anfang.
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: true).
     * @return bool True wenn der String mit needle beginnt.
     */
    public static function startsWith(string $haystack, string $needle, bool $caseSensitive = true): bool {
        if (!$caseSensitive) {
            return str_starts_with(mb_strtolower($haystack), mb_strtolower($needle));
        }
        return str_starts_with($haystack, $needle);
    }

    /**
     * Prüft, ob ein String mit einem bestimmten Teilstring endet.
     *
     * @param string $haystack Der zu prüfende String.
     * @param string $needle Das gesuchte Ende.
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: true).
     * @return bool True wenn der String mit needle endet.
     */
    public static function endsWith(string $haystack, string $needle, bool $caseSensitive = true): bool {
        if (!$caseSensitive) {
            return str_ends_with(mb_strtolower($haystack), mb_strtolower($needle));
        }
        return str_ends_with($haystack, $needle);
    }

    /**
     * Extrahiert einen Textauszug mit Kontext um ein Keyword.
     *
     * @param string $text Der vollständige Text.
     * @param string $keyword Das zu findende Keyword.
     * @param int $contextLength Anzahl Zeichen Kontext vor/nach dem Keyword (Standard: 50).
     * @param string $ellipsis Auslassungszeichen (Standard: '...').
     * @return string|null Der Auszug oder null wenn nicht gefunden.
     */
    public static function excerpt(string $text, string $keyword, int $contextLength = 50, string $ellipsis = '...'): ?string {
        $pos = mb_stripos($text, $keyword);
        if ($pos === false) {
            return null;
        }

        $start = max(0, $pos - $contextLength);
        $length = mb_strlen($keyword) + ($contextLength * 2);

        $excerpt = mb_substr($text, $start, $length);

        // Whitespace normalisieren
        $excerpt = preg_replace('/\s+/', ' ', $excerpt) ?? $excerpt;

        // Ellipsis hinzufügen
        $prefix = $start > 0 ? $ellipsis : '';
        $suffix = ($start + $length) < mb_strlen($text) ? $ellipsis : '';

        return $prefix . trim($excerpt) . $suffix;
    }

    /**
     * Wandelt den ersten Buchstaben jedes Wortes in Großbuchstaben um (Title Case).
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @return string Der konvertierte Text.
     */
    public static function titleCase(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        return mb_convert_case($text, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Entfernt mehrfache aufeinanderfolgende Leerzeichen.
     *
     * Im Gegensatz zu normalizeWhitespace() wird der String NICHT getrimmt.
     * Alle Whitespace-Typen (Leerzeichen, Tabs, Zeilenumbrüche) werden zu einem Leerzeichen.
     *
     * @param string|null $text Der zu bereinigende Text (null wird als leerer String behandelt).
     * @param bool $unicode Unicode-Leerraum (z.B. NBSP U+00A0, U+202F, U+3000) mit einbeziehen
     *                      (Standard: false). Bei ungültigem UTF-8 greift die ASCII-Variante.
     * @return string Der bereinigte Text mit einfachen Leerzeichen.
     * @see normalizeWhitespace() Für Kollabieren mit Trimmen.
     * @see normalizeInlineWhitespace() Für Kollabieren unter Erhalt von Zeilenumbrüchen.
     */
    public static function collapseWhitespace(?string $text, bool $unicode = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        if ($unicode) {
            $collapsed = preg_replace('/\s+/u', ' ', $text);
            if ($collapsed !== null) {
                return $collapsed;
            }
        }
        return preg_replace('/\s+/', ' ', $text) ?? '';
    }

    /**
     * Entfernt jeglichen Leerraum (Leerzeichen, Tabs, Zeilenumbrüche) — für
     * Kennungen, Nummern und PLZ, die gegeneinander verglichen werden.
     *
     * @param string|null $text Der zu bereinigende Text (null wird als leerer String behandelt).
     * @param bool $unicode Unicode-Leerraum (z.B. NBSP U+00A0, U+202F, U+3000) mit entfernen
     *                      (Standard: false). Bei ungültigem UTF-8 greift die ASCII-Variante.
     * @return string Der Text ohne Leerraum.
     * @see collapseWhitespace() Für Kollabieren auf ein Leerzeichen.
     */
    public static function removeWhitespace(?string $text, bool $unicode = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        if ($unicode) {
            $removed = preg_replace('/\s+/u', '', $text);
            if ($removed !== null) {
                return $removed;
            }
        }
        return preg_replace('/\s+/', '', $text) ?? '';
    }

    /**
     * Kehrt einen UTF-8 String um.
     *
     * @param string|null $text Der umzukehrende Text (null wird als leerer String behandelt).
     * @return string Der umgekehrte Text.
     */
    public static function reverse(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        $chars = mb_str_split($text);
        return implode('', array_reverse($chars));
    }

    /**
     * Prüft ob ein String nur Buchstaben enthält.
     *
     * @param string $text Der zu prüfende Text.
     * @return bool True wenn nur Buchstaben enthalten sind.
     */
    public static function isAlpha(string $text): bool {
        return preg_match('/^[\p{L}]+$/u', $text) === 1;
    }

    /**
     * Prüft ob ein String nur Buchstaben und Zahlen enthält.
     *
     * @param string $text Der zu prüfende Text.
     * @return bool True wenn nur alphanumerische Zeichen enthalten sind.
     */
    public static function isAlphanumeric(string $text): bool {
        return preg_match('/^[\p{L}\p{N}]+$/u', $text) === 1;
    }

    /**
     * Prüft ob ein String nur Ziffern enthält.
     *
     * @param string $text Der zu prüfende Text.
     * @return bool True wenn nur Ziffern enthalten sind.
     */
    public static function isNumeric(string $text): bool {
        return ctype_digit($text);
    }

    /**
     * Zählt das Vorkommen eines Teilstrings.
     *
     * @param string $haystack Der zu durchsuchende String.
     * @param string $needle Der zu zählende Teilstring.
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: true).
     * @return int Anzahl der Vorkommen.
     */
    public static function countOccurrences(string $haystack, string $needle, bool $caseSensitive = true): int {
        if (!$caseSensitive) {
            return mb_substr_count(mb_strtolower($haystack), mb_strtolower($needle));
        }
        return mb_substr_count($haystack, $needle);
    }

    /**
     * Füllt einen String auf eine bestimmte Länge auf (multibyte-safe).
     *
     * @param string $text Der zu füllende Text.
     * @param int $length Die Ziellänge.
     * @param string $padString Das Füllzeichen (Standard: ' ').
     * @param int $padType STR_PAD_RIGHT, STR_PAD_LEFT oder STR_PAD_BOTH.
     * @return string Der aufgefüllte Text.
     */
    public static function pad(string $text, int $length, string $padString = ' ', int $padType = STR_PAD_RIGHT): string {
        $textLength = mb_strlen($text);
        $padLength = mb_strlen($padString);

        if ($textLength >= $length || $padLength === 0) {
            return $text;
        }

        $diff = $length - $textLength;

        switch ($padType) {
            case STR_PAD_LEFT:
                $padding = mb_substr(str_repeat($padString, (int) ceil($diff / $padLength)), 0, $diff);
                return $padding . $text;

            case STR_PAD_BOTH:
                $leftPad = (int) floor($diff / 2);
                $rightPad = $diff - $leftPad;
                $leftPadding = mb_substr(str_repeat($padString, (int) ceil($leftPad / $padLength)), 0, $leftPad);
                $rightPadding = mb_substr(str_repeat($padString, (int) ceil($rightPad / $padLength)), 0, $rightPad);
                return $leftPadding . $text . $rightPadding;

            case STR_PAD_RIGHT:
            default:
                $padding = mb_substr(str_repeat($padString, (int) ceil($diff / $padLength)), 0, $diff);
                return $text . $padding;
        }
    }

    /**
     * Kürzt einen String auf eine maximale Länge (multibyte-safe).
     *
     * @param string|null $text Der zu kürzende Text.
     * @param int $maxLength Die maximale Länge.
     * @return string Der gekürzte Text ohne Suffix.
     * @deprecated Verwende stattdessen truncate($text, $maxLength, '') - gleiche Funktionalität.
     */
    public static function limit(?string $text, int $maxLength): string {
        return self::truncate($text, $maxLength, '');
    }

    /**
     * Entfernt alle Ziffern aus einem String.
     *
     * @param string|null $text Der zu bereinigende Text (null wird als leerer String behandelt).
     * @return string Der Text ohne Ziffern.
     */
    public static function removeDigits(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        return preg_replace('/\d/', '', $text) ?? '';
    }

    /**
     * Extrahiert alle Ziffern aus einem String.
     *
     * @param string|null $text Der zu durchsuchende Text (null wird als leerer String behandelt).
     * @return string Nur die Ziffern.
     */
    public static function extractDigits(?string $text): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        return preg_replace('/[^\d]/', '', $text) ?? '';
    }

    /**
     * Zerlegt Text an Leerraum (auch Unicode-Leerzeichen wie NBSP) in Wörter;
     * leere Teile entfallen.
     *
     * @return list<string>
     */
    public static function words(?string $text): array {
        if ($text === null || $text === '') {
            return [];
        }

        return preg_split('/[\s\p{Z}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Zerlegt Text in Zeilen — „\r\n“, „\r“ und „\n“ gelten gleich, ohne
     * Zeilenende-Reste in den Zeilen.
     *
     * @param bool $skipEmpty true = leere und nur aus Leerraum bestehende Zeilen entfallen
     * @return list<string>
     */
    public static function lines(?string $text, bool $skipEmpty = false): array {
        if ($text === null || $text === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        return $skipEmpty ? array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== '')) : $lines;
    }

    /**
     * Wandelt Zeilenumbrüche in ein einheitliches Format um.
     *
     * @param string|null $text Der zu konvertierende Text (null wird als leerer String behandelt).
     * @param string $lineEnding Das gewünschte Zeilenende (Standard: PHP_EOL).
     * @return string Der konvertierte Text.
     */
    public static function normalizeLineEndings(?string $text, string $lineEnding = PHP_EOL): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        // Erst alle auf \n normalisieren, dann zum Ziel konvertieren
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return str_replace("\n", $lineEnding, $text);
    }

    /**
     * Bricht einen Text auf eine maximale Zeilenlänge um.
     *
     * Im Gegensatz zu wordwrap() ist diese Methode multibyte-safe.
     *
     * @param string|null $text Der umzubrechende Text (null wird als leerer String behandelt).
     * @param int $width Maximale Zeilenlänge (Standard: 75).
     * @param string $break Zeilenumbruch-Zeichen (Standard: "\n").
     * @param bool $cut Ob Wörter länger als $width geschnitten werden (Standard: false).
     * @return string Der umgebrochene Text.
     */
    public static function wrap(?string $text, int $width = 75, string $break = "\n", bool $cut = false): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        if ($width <= 0) {
            return $text;
        }

        $lines = [];
        $words = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $currentLine = '';

        foreach ($words as $word) {
            // Leerzeichen-Token
            if (trim($word) === '') {
                if ($currentLine !== '' && mb_strlen($currentLine) + mb_strlen($word) <= $width) {
                    $currentLine .= $word;
                } elseif ($currentLine !== '') {
                    // Der Leerraum trennt trotzdem: Ohne Umbruch klebte das nächste Wort am vorigen.
                    $lines[] = rtrim($currentLine);
                    $currentLine = '';
                }
                continue;
            }

            $wordLength = mb_strlen($word);
            $lineLength = mb_strlen($currentLine);

            // Wort passt in aktuelle Zeile
            if ($lineLength + $wordLength <= $width) {
                $currentLine .= $word;
                continue;
            }

            // Aktuelle Zeile abschließen wenn nicht leer
            if ($currentLine !== '') {
                $lines[] = rtrim($currentLine);
                $currentLine = '';
            }

            // Wort ist zu lang für eine Zeile
            if ($cut && $wordLength > $width) {
                while (mb_strlen($word) > $width) {
                    $lines[] = mb_substr($word, 0, $width);
                    $word = mb_substr($word, $width);
                }
                $currentLine = $word;
            } else {
                $currentLine = $word;
            }
        }

        if ($currentLine !== '') {
            $lines[] = rtrim($currentLine);
        }

        return implode($break, $lines);
    }

    /**
     * Extrahiert den Text zwischen zwei Markern.
     *
     * @param string $text Der zu durchsuchende Text.
     * @param string $start Der Startmarker.
     * @param string $end Der Endmarker.
     * @param bool $includeMarkers Ob die Marker im Ergebnis enthalten sein sollen (Standard: false).
     * @return string|null Der gefundene Text oder null wenn nicht gefunden.
     */
    public static function between(string $text, string $start, string $end, bool $includeMarkers = false): ?string {
        $startPos = mb_strpos($text, $start);
        if ($startPos === false) {
            return null;
        }

        $startPos += $includeMarkers ? 0 : mb_strlen($start);
        $endPos = mb_strpos($text, $end, $startPos + ($includeMarkers ? mb_strlen($start) : 0));

        if ($endPos === false) {
            return null;
        }

        $length = $endPos - $startPos + ($includeMarkers ? mb_strlen($end) : 0);
        return mb_substr($text, $startPos, $length);
    }

    /**
     * Prüft, ob der String mindestens eines der angegebenen Schlüsselwörter enthält.
     *
     * @param string $haystack Der zu durchsuchende String.
     * @param array<string> $needles Array der zu suchenden Teilstrings.
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: true).
     * @return bool True wenn mindestens ein Schlüsselwort gefunden wurde.
     */
    public static function containsAny(string $haystack, array $needles, bool $caseSensitive = true): bool {
        $h = $caseSensitive ? $haystack : mb_strtolower($haystack);

        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }
            $n = $caseSensitive ? $needle : mb_strtolower($needle);
            if (str_contains($h, $n)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prüft, ob der String alle angegebenen Schlüsselwörter enthält.
     *
     * @param string $haystack Der zu durchsuchende String.
     * @param array<string> $needles Array der zu suchenden Teilstrings.
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: true).
     * @return bool True wenn alle Schlüsselwörter gefunden wurden.
     */
    public static function containsAll(string $haystack, array $needles, bool $caseSensitive = true): bool {
        if (empty($needles)) {
            return true;
        }

        $h = $caseSensitive ? $haystack : mb_strtolower($haystack);

        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }
            $n = $caseSensitive ? $needle : mb_strtolower($needle);
            if (!str_contains($h, $n)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Entfernt HTML-Tags aus einem String und normalisiert Whitespace.
     *
     * @param string|null $html Der zu bereinigende HTML-String (null wird als leerer String behandelt).
     * @param string|null $allowedTags Erlaubte Tags im strip_tags Format (Standard: null = keine).
     * @return string Der bereinigte Text.
     */
    public static function stripHtml(?string $html, ?string $allowedTags = null): string {
        if (self::isNullOrEmpty($html)) {
            return '';
        }
        $text = strip_tags($html, $allowedTags);
        return self::normalizeWhitespace($text);
    }

    /**
     * Wandelt HTML in lesbaren Text mit Zeilenstruktur: `<br>`/`<hr>`, Absatz-,
     * Überschriften-, Tabellenzeilen- und Listenenden werden Zeilenumbrüche,
     * Listenpunkte beginnen mit „- “, Zellen trennt ein Leerzeichen. `<script>`,
     * `<style>`, `<head>` und Kommentare entfallen samt Inhalt, Entities werden
     * dekodiert, geschützte Leerzeichen zu normalen. Zeilenumbrüche des
     * HTML-Quelltexts zählen wie im Browser als Leerraum; Zeilen sind getrimmt,
     * mehr als eine Leerzeile wird zu einer.
     *
     * Für E-Mail-Inhalte, OneNote-Seiten und andere HTML-Fragmente, die als
     * Text gespeichert oder angezeigt werden. Im Gegensatz zu stripHtml() bleibt
     * die Zeilenstruktur erhalten. Reiner Text ohne Tags verliert seine
     * Zeilenumbrüche (HTML-Semantik) — nur HTML übergeben.
     *
     * Mit $linkTargets steht hinter einem Link sein Ziel in Klammern („Seite
     * (https://…)“); ohne Linktext steht nur das Ziel, gleicht der Text dem
     * Ziel oder dem href, steht er nur einmal da. Ausgegeben werden nur Ziele
     * mit `http`, `https` oder `mailto` ({@see HTMLSanitizer::allowsHref()}),
     * `mailto:` ohne Schema und percent-dekodiert. Mit
     * $blankLineBetweenParagraphs folgt auf einen Absatz (`</p>`) eine
     * Leerzeile; im Listenpunkt trennt er nur Zeilen.
     *
     * Die Laufzeit wächst linear mit der Eingabe, auch bei nicht geschlossenen
     * `<style>`/`<script>`-Blöcken, Kommentaren oder Tags ohne `>` (bis 2.17.0
     * quadratisch: 1 MB ungeschlossener `<style>`-Tags brauchte über eine Minute).
     *
     * @param string|null $html Das HTML (null wird als leerer String behandelt).
     * @param bool $linkTargets Linkziele in Klammern hinter den Linktext setzen.
     * @param bool $blankLineBetweenParagraphs Absätze durch eine Leerzeile trennen.
     * @return string Der Text mit Zeilenumbrüchen.
     * @see stripHtml() Für einzeiligen Text ohne Zeilenstruktur.
     */
    public static function htmlToText(?string $html, bool $linkTargets = false, bool $blankLineBetweenParagraphs = false): string {
        if (self::isNullOrEmpty($html)) {
            return '';
        }
        $html = self::removeHtmlBlocks($html, ['script', 'style', 'head', 'title', 'template']);
        $html = self::removeHtmlComments($html);
        if ($linkTargets) {
            $html = self::appendHtmlLinkTargets($html);
        }
        $html = preg_replace('/[\r\n\t\f]+/', ' ', $html) ?? $html;
        if ($blankLineBetweenParagraphs) {
            $html = self::replaceHtmlParagraphEnds($html);
        }
        $html = self::replaceHtmlOpeningTags($html, ['li'], "\n- ");
        $html = self::replaceHtmlOpeningTags($html, ['br', 'hr'], "\n");
        $html = preg_replace('#</(p|div|h[1-6]|tr|table|ul|ol|blockquote|pre|section|article|header|footer|address|dd|dt|figure|figcaption|caption|form|fieldset|legend)\s*>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</t[dh]\s*>#i', ' ', $html) ?? $html;

        // Erst Tags entfernen, dann Entities: ein dekodiertes `&lt;b&gt;` bleibt Text.
        $text = self::htmlEntitiesToText(strip_tags($html));
        $lines = array_map(
            static fn (string $line): string => trim(preg_replace('/[^\S\n]+/u', ' ', $line) ?? $line),
            explode("\n", $text),
        );

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    /**
     * Entfernt Blöcke `<name …>…</name>` samt Inhalt (Name ohne Groß-/Kleinschreibung,
     * Endtag mit optionalem Leerraum vor `>`); ein Block ohne Endtag bleibt stehen.
     * Gleiches Ergebnis wie `#<(name|…)\b[^>]*>.*?</\1\s*>#is`, aber linear: die
     * Suchen nach `>` und nach dem Endtag laufen nur vorwärts und merken sich ihr
     * Ergebnis, ein offener Block löst keinen erneuten Lauf bis zum Ende aus.
     *
     * @param list<string> $names Tag-Namen in Kleinschreibung.
     */
    private static function removeHtmlBlocks(string $html, array $names): string {
        $lower = strtolower($html);
        $length = strlen($html);
        $nextGt = self::forwardFinder($lower, '>');
        /** @var array<string, array{from: int, start: int|false, end: int}> $closeCache */
        $closeCache = [];

        $out = '';
        $copyFrom = 0;
        $position = 0;
        while (($lt = strpos($lower, '<', $position)) !== false) {
            $position = $lt + 1;
            $name = self::htmlTagNameAt($lower, $lt + 1, $names);
            if ($name === null) {
                continue;
            }
            $openEnd = $nextGt($lt + 1 + strlen($name));
            if ($openEnd === false) {
                break; // kein `>` mehr: kein weiterer Block kann beginnen
            }

            $from = $openEnd + 1;
            $cached = $closeCache[$name] ?? null;
            if ($cached === null || $from < $cached['from'] || ($cached['start'] !== false && $cached['start'] < $from)) {
                $cached = ['from' => $from, 'start' => false, 'end' => -1];
                $search = $from;
                while (($candidate = strpos($lower, '</' . $name, $search)) !== false) {
                    $after = $candidate + 2 + strlen($name);
                    $gt = $after + strspn($lower, " \t\n\v\f\r", $after);
                    if ($gt < $length && $lower[$gt] === '>') {
                        $cached = ['from' => $from, 'start' => $candidate, 'end' => $gt];
                        break;
                    }
                    $search = $candidate + 1;
                }
                $closeCache[$name] = $cached;
            }
            if ($cached['start'] === false) {
                continue; // offener Block bleibt stehen, wie beim regulären Ausdruck
            }

            $out .= substr($html, $copyFrom, $lt - $copyFrom);
            $copyFrom = $position = $cached['end'] + 1;
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Setzt hinter den Inhalt jedes Links mit erlaubtem Ziel „ (Ziel)“ bzw.
     * bei leerem Linktext das Ziel. Der Link endet am nächsten `</a>` oder am
     * nächsten `<a` (wie im Browser, Links schachteln nicht); die Tags selbst
     * entfernt später strip_tags(). Linear: Tags und Linkinhalte werden je
     * einmal gelesen, ein Tag ohne Ende beendet die Suche.
     */
    private static function appendHtmlLinkTargets(string $html): string {
        $lower = strtolower($html);
        $length = strlen($html);
        $nextOpen = self::htmlTagFinder($lower, '<a');
        $nextClose = self::htmlTagFinder($lower, '</a');

        $out = '';
        $copyFrom = 0;
        $position = 0;
        while (($start = $nextOpen($position)) !== false) {
            if (($lower[$start + 2] ?? '') === '>') {
                $position = $start + 3; // <a> ohne Attribute
                continue;
            }
            $tag = self::parseHtmlTagAttributes($html, $start + 2, ['href']);
            if ($tag === null) {
                break; // Tag ohne Ende: dahinter beginnt kein Link mehr
            }
            $contentStart = $position = $tag[0] + 1;
            if (!isset($tag[1]['href'])) {
                continue;
            }
            // Wie der URL-Parser des Browsers: Rand-Leerraum weg, Tabs und Umbrüche im Ziel ebenso.
            $href = str_replace(["\t", "\n", "\r"], '', trim(self::htmlEntitiesToText($tag[1]['href']), "\x00..\x20"));
            if (!HTMLSanitizer::allowsHref($href, ['http', 'https', 'mailto'])) {
                continue;
            }
            $contentEnd = $length;
            foreach ([$nextClose($contentStart), $nextOpen($contentStart)] as $end) {
                if ($end !== false && $end < $contentEnd) {
                    $contentEnd = $end;
                }
            }
            $position = $contentEnd;
            $target = strncasecmp($href, 'mailto:', 7) === 0
                ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', rawurldecode(substr($href, 7))) ?? '')
                : $href;

            $label = strip_tags(substr($html, $contentStart, $contentEnd - $contentStart));
            $label = trim(preg_replace('/\s+/', ' ', str_replace("\u{00A0}", ' ', self::htmlEntitiesToText($label))) ?? '');
            $suffix = match (true) {
                $label === '' => $target,
                $label === $target || $label === $href => '',
                default => ' (' . $target . ')',
            };

            $out .= substr($html, $copyFrom, $contentEnd - $copyFrom) . htmlspecialchars($suffix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $copyFrom = $contentEnd;
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Liest die Attribute eines Tags ab $offset (hinter dem Namen) bis zum
     * schließenden `>`; ein `>` in einem Wert in Anführungszeichen beendet den
     * Tag nicht. Namen klein, das erste Vorkommen gilt, Werte roh.
     *
     * @param list<string> $names Gesuchte Attribute (klein); andere werden nur überlesen.
     * @return array{0: int, 1: array<string, string>}|null Position des `>` und Attribute; null ohne Tag-Ende.
     */
    private static function parseHtmlTagAttributes(string $html, int $offset, array $names): ?array {
        $length = strlen($html);
        $attributes = [];
        $i = $offset;
        while (true) {
            $i += strspn($html, " \t\n\r\f/", $i);
            if ($i >= $length) {
                return null;
            }
            if ($html[$i] === '>') {
                return [$i, $attributes];
            }
            // Ein `=` am Namensanfang gehört zum Namen (HTML5).
            $nameLength = strcspn($html, " \t\n\r\f/>=", $i + 1) + 1;
            $name = strtolower(substr($html, $i, $nameLength));
            $i += $nameLength;
            $i += strspn($html, " \t\n\r\f", $i);
            $value = '';
            if ($i < $length && $html[$i] === '=') {
                $i++;
                $i += strspn($html, " \t\n\r\f", $i);
                if ($i >= $length) {
                    return null;
                }
                $quote = $html[$i];
                if ($quote === '"' || $quote === "'") {
                    $close = strpos($html, $quote, $i + 1);
                    if ($close === false) {
                        return null;
                    }
                    $value = substr($html, $i + 1, $close - $i - 1);
                    $i = $close + 1;
                } else {
                    $valueLength = strcspn($html, " \t\n\r\f>", $i);
                    $value = substr($html, $i, $valueLength);
                    $i += $valueLength;
                }
            }
            if (in_array($name, $names, true)) {
                $attributes[$name] ??= $value;
            }
        }
    }

    /**
     * Ersetzt `</p>` durch eine Leerzeile; im Listenpunkt durch einen
     * Zeilenumbruch, am Ende des Punkts (vor `li`, `ul`, `ol`) durch nichts,
     * sonst stünde zwischen den Punkten eine Leerzeile. Linear.
     */
    private static function replaceHtmlParagraphEnds(string $html): string {
        $lower = strtolower($html);
        $length = strlen($lower);
        $nextGt = self::forwardFinder($lower, '>');
        /** @var list<bool> $lists je offene Liste: ob ein Punkt offen ist */
        $lists = [];
        $openItems = 0;

        $out = '';
        $copyFrom = 0;
        $position = 0;
        while (($lt = strpos($lower, '<', $position)) !== false) {
            $position = $lt + 1;
            $closing = ($lower[$lt + 1] ?? '') === '/';
            $first = $lower[$lt + ($closing ? 2 : 1)] ?? '';
            if ($first !== 'p' && $first !== 'l' && $first !== 'u' && $first !== 'o') {
                continue;
            }
            $name = self::htmlTagNameAt($lower, $lt + ($closing ? 2 : 1), ['p', 'li', 'ul', 'ol']);
            if ($name === null) {
                continue;
            }
            if ($name === 'p') {
                if (!$closing) {
                    continue;
                }
                $gt = $nextGt($lt + 3);
                if ($gt === false) {
                    break;
                }
                $replacement = "\n\n";
                if ($openItems > 0) {
                    $next = $gt + 1 + strspn($lower, " \t\n\r\f", $gt + 1);
                    $endsItem = $next >= $length
                        || ($lower[$next] === '<' && self::htmlTagNameAt($lower, $next + (($lower[$next + 1] ?? '') === '/' ? 2 : 1), ['li', 'ul', 'ol']) !== null);
                    $replacement = $endsItem ? '' : "\n";
                }
                $out .= substr($html, $copyFrom, $lt - $copyFrom) . $replacement;
                $copyFrom = $position = $gt + 1;
                continue;
            }

            $top = array_key_last($lists);
            if ($name === 'li') {
                if ($closing) {
                    if ($top !== null && $lists[$top]) {
                        $lists[$top] = false;
                        $openItems--;
                    }
                    continue;
                }
                if ($top === null) {
                    $lists[] = false; // Punkt ohne Liste
                    $top = 0;
                }
                if (!$lists[$top]) {
                    $lists[$top] = true;
                    $openItems++;
                }
            } elseif ($closing) {
                if ($top !== null && array_pop($lists)) {
                    $openItems--;
                }
            } else {
                $lists[] = false;
            }
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Wie {@see forwardFinder()}, aber nur Fundstellen, auf die kein ASCII-
     * Wortzeichen folgt (`<a`, nicht `<abbr`).
     *
     * @return \Closure(int): (int|false)
     */
    private static function htmlTagFinder(string $lower, string $prefix): \Closure {
        $from = -1;
        $found = false;

        return static function (int $offset) use ($lower, $prefix, &$from, &$found): int|false {
            if ($from === -1 || $offset < $from || ($found !== false && $found < $offset)) {
                $from = $offset;
                $found = false;
                $search = $offset;
                while (($candidate = strpos($lower, $prefix, min($search, strlen($lower)))) !== false) {
                    $after = $candidate + strlen($prefix);
                    if ($after >= strlen($lower) || !self::isAsciiWordByte($lower[$after])) {
                        $found = $candidate;
                        break;
                    }
                    $search = $candidate + 1;
                }
            }

            return $found;
        };
    }

    /** Entfernt `<!-- … -->`; ein offener Kommentar bleibt stehen (wie `#<!--.*?-->#s`), linear. */
    private static function removeHtmlComments(string $html): string {
        $out = '';
        $copyFrom = 0;
        $position = 0;
        while (($start = strpos($html, '<!--', $position)) !== false) {
            $end = strpos($html, '-->', $start + 4);
            if ($end === false) {
                break; // kein `-->` mehr: kein späterer Kommentar kann enden
            }
            $out .= substr($html, $copyFrom, $start - $copyFrom);
            $copyFrom = $position = $end + 3;
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Ersetzt öffnende Tags `<name …>` (bis zum ersten `>`) durch $replacement —
     * wie `#<(name|…)\b[^>]*>#i`, aber linear.
     *
     * @param list<string> $names Tag-Namen in Kleinschreibung.
     */
    private static function replaceHtmlOpeningTags(string $html, array $names, string $replacement): string {
        $lower = strtolower($html);
        $nextGt = self::forwardFinder($lower, '>');

        $out = '';
        $copyFrom = 0;
        $position = 0;
        while (($lt = strpos($lower, '<', $position)) !== false) {
            $position = $lt + 1;
            $name = self::htmlTagNameAt($lower, $lt + 1, $names);
            if ($name === null) {
                continue;
            }
            $gt = $nextGt($lt + 1 + strlen($name));
            if ($gt === false) {
                break;
            }
            $out .= substr($html, $copyFrom, $lt - $copyFrom) . $replacement;
            $copyFrom = $position = $gt + 1;
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Welcher der Namen steht ab $offset, gefolgt von einer Wortgrenze (`\b`)?
     *
     * @param list<string> $names
     */
    private static function htmlTagNameAt(string $lower, int $offset, array $names): ?string {
        foreach ($names as $name) {
            $end = $offset + strlen($name);
            if (substr_compare($lower, $name, $offset, strlen($name)) === 0 && ($end >= strlen($lower) || !self::isAsciiWordByte($lower[$end]))) {
                return $name;
            }
        }

        return null;
    }

    /** Wortzeichen wie `\b` in PCRE ohne /u: nur ASCII, unabhängig von der Locale. */
    private static function isAsciiWordByte(string $byte): bool {
        $code = ord($byte);

        return ($code >= 0x30 && $code <= 0x39) || ($code >= 0x41 && $code <= 0x5A) || ($code >= 0x61 && $code <= 0x7A) || $code === 0x5F;
    }

    /**
     * Nächste Fundstelle von $needle ab einer Position, für nicht fallende
     * Positionen: ein Ergebnis gilt für alle Positionen bis zur Fundstelle
     * weiter, darum durchläuft jede Region den Text höchstens einmal.
     *
     * @return \Closure(int): (int|false)
     */
    private static function forwardFinder(string $haystack, string $needle): \Closure {
        $from = -1;
        $found = false;

        return static function (int $offset) use ($haystack, $needle, &$from, &$found): int|false {
            if ($from === -1 || $offset < $from || ($found !== false && $found < $offset)) {
                $from = $offset;
                $found = $offset >= strlen($haystack) ? false : strpos($haystack, $needle, $offset);
            }

            return $found;
        };
    }

    /**
     * Wiederholt einen String n-mal.
     *
     * @param string|null $text Der zu wiederholende Text (null wird als leerer String behandelt).
     * @param int $times Anzahl der Wiederholungen.
     * @param string $separator Trennzeichen zwischen den Wiederholungen (Standard: '').
     * @return string Der wiederholte Text.
     */
    public static function repeat(?string $text, int $times, string $separator = ''): string {
        if (self::isNullOrEmpty($text)) {
            return '';
        }
        if ($times <= 0) {
            return '';
        }
        if ($separator === '') {
            return str_repeat($text, $times);
        }
        return implode($separator, array_fill(0, $times, $text));
    }

    /**
     * Datenschutz-freundliche Initialen, z. B. "Max Schuppelius" => "M.S.".
     * Wird in anonymisierten Print-Layouts genutzt.
     *
     * @param string|null $name Der vollständige Name (null wird als leerer String behandelt).
     * @param int $maxParts Maximale Anzahl der Namensbestandteile, die berücksichtigt werden (Standard: 3). Bei mehr Bestandteilen werden nur die ersten maxParts verwendet.
     * @return string Die generierten Initialen oder '—' wenn der Name leer oder null ist.
     */
    public static function printableInitials(?string $name, int $maxParts = 3): string {
        if ($name === null || trim($name) === '') {
            return '—';
        }

        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $parts = array_slice($parts, 0, $maxParts);
        $initials = array_map(
            static fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)) . '.',
            $parts,
        );

        return implode('', $initials);
    }

    /**
     * Ähnlichkeit zweier Strings als Quote von 0.0 bis 1.0 (similar_text-Prozent).
     *
     * null oder leer auf einer Seite => 0.0; identische Strings => exakt 1.0.
     * Byte-basiert wie similar_text() — für Matching-Heuristiken (Dubletten,
     * Vorschlags-Scoring), nicht für linguistische Vergleiche.
     *
     * @param string|null $a Erster String.
     * @param string|null $b Zweiter String.
     * @return float Ähnlichkeit im Bereich 0.0–1.0.
     */
    public static function similarity(?string $a, ?string $b): float {
        if (self::isNullOrEmpty($a) || self::isNullOrEmpty($b)) {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        similar_text($a, $b, $percent);

        return $percent / 100.0;
    }

    /**
     * Prüft, ob ein String eine UUID nach RFC 9562 (vormals RFC 4122) ist.
     *
     * Akzeptiert werden die Versionen 1 bis 8 in der Variante `10xx` — so verlangt
     * es unter anderem xAPI für Statement-IDs und Registrierungen. Nil- und
     * Max-UUID zählen nicht, Umgebungszeichen ebenso wenig.
     */
    public static function isUuid(string $value): bool {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value) === 1;
    }
}
