<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : File.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\FileSystem;

use CommonToolkit\Contracts\Abstracts\ConfiguredHelperAbstract;
use CommonToolkit\Contracts\Interfaces\FileSystemInterface;
use CommonToolkit\Enums\{HashAlgorithm, SearchMode};
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\{Platform, Shell};
use CommonToolkit\Traits\RealPathTrait;
use ERRORToolkit\Exceptions\FileSystem\{FileExistsException, FileNotFoundException, FileNotWrittenException, FolderNotFoundException};
use ERRORToolkit\Exceptions\FileSystemException;
use Exception;
use Generator;
use InvalidArgumentException;

class File extends ConfiguredHelperAbstract implements FileSystemInterface {
    use RealPathTrait;

    protected const CONFIG_FILE = __DIR__ . '/../../../config/common_executables.json';

    /** @var array<int, string> Windows-reservierte Gerätenamen, die nicht als Dateinamen verwendet werden können */
    public const WINDOWS_RESERVED_NAMES = ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'];

    /**
     * @var array<int, string> finfo-Ergebnisse ohne Aussagekraft - hier greift die Magic-Bytes-Erkennung.
     */
    private const INCONCLUSIVE_MIME_TYPES = ['application/x-empty', 'application/octet-stream'];

    /** Zuschlag je MB auf die Zeitgrenze von chardet/uchardet, die die ganze Datei lesen. */
    private const CHARDET_SECONDS_PER_MEGABYTE = 30.0;

    /**
     * Zeilenweises Lesen (readLinesAsUtf8): bis zu dieser Groesse wird fuer die
     * Zeichensatz-Entscheidung die ganze Datei gelesen wie in readAsUtf8 (dieselbe
     * Stichprobe der Legacy-Heuristik), darueber zeilenweise.
     */
    private const LEGACY_SCAN_WHOLE_FILE = 262144;

    /** Hoechstgroesse der gesammelten Legacy-Zeilen fuer die Heuristik (Speicher). */
    private const LEGACY_SCAN_SAMPLE = 1048576;

    /**
     * @var array<string, string> Magic-Bytes-Signatur (Präfix) => MIME-Typ, längste Signatur zuerst.
     */
    private const MAGIC_BYTES = [
        "\x89PNG\r\n\x1a\n" => 'image/png',
        "GIF87a" => 'image/gif',
        "GIF89a" => 'image/gif',
        "%PDF-" => 'application/pdf',
        "PK\x03\x04" => 'application/zip',
        "PK\x05\x06" => 'application/zip',
        "PK\x07\x08" => 'application/zip',
        "\xFF\xD8\xFF" => 'image/jpeg',
        "II*\x00" => 'image/tiff',
        "MM\x00*" => 'image/tiff',
        "\x1F\x8B" => 'application/gzip',
        "%!PS" => 'application/postscript',
    ];

    /** Höchstzahl gemerkter chardet-Ergebnisse, damit der Cache in langlebigen Prozessen nicht wächst. */
    private const CHARDET_CACHE_SIZE = 256;

    /**
     * @var array<string, string|false> Cache für chardet-Ergebnisse (Prüfsumme des Inhalts -> Encoding).
     *                                  Der Pfad taugt nicht als Schlüssel: Was dort liegt, wechselt.
     */
    private static array $chardetCache = [];

    /**
     * Gibt den realen Dateipfad zurück oder false, wenn die Datei nicht gefunden wurde.
     *
     * @param string $file Der Dateipfad.
     * @return string|false Der reale Dateipfad oder false, wenn nicht gefunden.
     */
    private static function getRealExistingFile(string $file): string|false {
        try {
            $file = self::resolveFile($file);
        } catch (FileNotFoundException) {
            return false;
        }
        return $file;
    }

    /**
     * Führt einen Shell-Befehl aus, um beispielsweise den MIME-Typ oder die Zeichencodierung zu erkennen.
     *
     * @param string $commandName Der Name des Befehls (z.B. 'mimetype', 'chardet').
     * @param string $file Der Pfad zur Datei.
     * @return string|false Der erkannte Typ oder false bei Fehler.
     */
    private static function detectViaShell(string $commandName, string $file): string|false {
        $command = self::getConfiguredCommand($commandName, ['[INPUT]' => [$file]]);
        if (empty($command)) {
            return self::logErrorAndReturn(false, "Kein Befehl für $commandName gefunden.");
        }

        // MIME-Proben lesen nur den Dateikopf; chardet liest die ganze Datei
        $timeout = in_array($commandName, ['chardet', 'uchardet'], true)
            ? Shell::scaledTimeout((self::exists($file) ? self::size($file) : 0) / 1048576, self::CHARDET_SECONDS_PER_MEGABYTE)
            : Shell::TIMEOUT_PROBE;
        $output = [];
        if (!Shell::executeShellCommand($command, $output, timeout: $timeout) || empty($output)) {
            return self::logErrorAndReturn(false, "Fehler beim $commandName-Aufruf für $file");
        }

        $result = trim(implode("\n", $output));
        return self::logDebugAndReturn($result, "$commandName für $file erkannt: $result");
    }

    /**
     * Bestimmt den MIME-Typ einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @return string|false Der erkannte MIME-Typ oder false bei Fehler.
     */
    public static function mimeType(string $file): string|false {
        $file = self::getRealExistingFile($file);
        if ($file === false) {
            return false;
        }

        static $finfo = null;

        if (class_exists('finfo')) {
            self::logDebug("Nutze finfo für MIME-Typ: $file");
            $finfo ??= new \finfo(FILEINFO_MIME_TYPE);
            $result = $finfo->file($file);
            if ($result !== false) {
                return $result;
            }
        }

        if (Platform::isLinux()) {
            self::logWarning("Fallback via Shell für MIME-Typ: $file");
            return self::detectViaShell('mimetype', $file);
        }

        return self::logErrorAndReturn(false, "MIME-Typ konnte nicht bestimmt werden: $file");
    }

    /**
     * Bestimmt den MIME-Typ anhand des Inhalts (ohne Datei im Dateisystem).
     *
     * Byte-basiertes Gegenstück zu {@see mimeType()} für Inhalte, die nur im
     * Speicher vorliegen (Uploads, HTTP-Antworten, Archiv-Einträge, entpackte
     * Anhänge). Erkennung primär über finfo::buffer(); liefert finfo kein
     * belastbares Ergebnis (Extension fehlt oder meldet application/x-empty bzw.
     * application/octet-stream), greift die Magic-Bytes-Erkennung
     * {@see mimeTypeFromMagicBytes()}; meldet finfo text/plain, gewinnt jeder
     * bestimmte Typ, den dieselbe Erkennung findet: XML ohne Prolog, JSON, HTML und
     * Binärsignaturen. Die libmagic von PHP 8.6 meldet etwa ein PNG-Signatur-Stück
     * als text/plain (8.5: application/octet-stream).
     *
     * @param string $bytes Der Inhalt als Rohbytes; die ersten Bytes genügen für Binärformate.
     * @return string|false Der erkannte MIME-Typ oder false bei leerem Inhalt.
     */
    public static function mimeTypeFromContent(string $bytes): string|false {
        if ($bytes === '') {
            return self::logErrorAndReturn(false, "MIME-Typ konnte nicht bestimmt werden: leerer Inhalt.");
        }

        if (class_exists('finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $result = $finfo->buffer($bytes);
            if ($result === 'text/plain') {
                // finfo kennt XML nur am Prolog (UBL/CII ohne Prolog wäre sonst Text),
                // und eine eindeutige Binärsignatur ist stärker als finfos "Text".
                $refined = self::mimeTypeFromMagicBytes($bytes);
                if ($refined !== false && $refined !== 'text/plain' && !in_array($refined, self::INCONCLUSIVE_MIME_TYPES, true)) {
                    return self::logDebugAndReturn($refined, "MIME-Typ via Inhaltsheuristik verfeinert: text/plain -> $refined");
                }
            }
            if ($result !== false && $result !== '' && !in_array($result, self::INCONCLUSIVE_MIME_TYPES, true)) {
                return self::logDebugAndReturn($result, "MIME-Typ via finfo-Buffer erkannt: $result");
            }
        }

        return self::mimeTypeFromMagicBytes($bytes);
    }

    /**
     * Erkennt den MIME-Typ ausschließlich über Magic Bytes und Inhaltsheuristik.
     *
     * Deterministischer Fallback ohne ext-fileinfo: Signaturen der häufigsten
     * Binärformate, danach XML/HTML/JSON und zuletzt die Text-/Binär-Unterscheidung.
     * Nur die ersten Bytes werden ausgewertet - Ausnahme: die JSON-Erkennung
     * benötigt den vollständigen Inhalt, ein Teilpuffer wird als text/plain gemeldet.
     *
     * @param string $bytes Der Inhalt als Rohbytes.
     * @return string|false Der erkannte MIME-Typ, "application/octet-stream" bei
     *                      unbekanntem Binärinhalt oder false bei leerem Inhalt.
     */
    public static function mimeTypeFromMagicBytes(string $bytes): string|false {
        if ($bytes === '') {
            return self::logErrorAndReturn(false, "MIME-Typ konnte nicht bestimmt werden: leerer Inhalt.");
        }

        foreach (self::MAGIC_BYTES as $signature => $mimeType) {
            if (str_starts_with($bytes, $signature)) {
                return self::logDebugAndReturn($mimeType, "MIME-Typ via Magic Bytes erkannt: $mimeType");
            }
        }

        // RIFF-Container: der konkrete Typ steht erst ab Byte 8.
        if (str_starts_with($bytes, 'RIFF') && strlen($bytes) >= 12) {
            $riffType = substr($bytes, 8, 4);
            $riffMime = match ($riffType) {
                'WEBP' => 'image/webp',
                'WAVE' => 'audio/wav',
                'AVI ' => 'video/x-msvideo',
                default => null,
            };
            if ($riffMime !== null) {
                return self::logDebugAndReturn($riffMime, "MIME-Typ via RIFF-Container erkannt: $riffMime");
            }
        }

        // BMP: "BM" allein ist zu unspezifisch (Text!), daher zusaetzlich die
        // reservierten Felder (Offset 6-9, immer 0) und die Mindestgröße prüfen.
        if (str_starts_with($bytes, 'BM') && strlen($bytes) >= 14 && substr($bytes, 6, 4) === "\x00\x00\x00\x00") {
            return self::logDebugAndReturn('image/bmp', "MIME-Typ via Magic Bytes erkannt: image/bmp");
        }

        $bom = StringHelper::detectBomEncoding($bytes);
        $content = StringHelper::stripBom($bytes);
        $trimmed = ltrim($content, " \t\r\n");

        if ($trimmed !== '') {
            if (str_starts_with($trimmed, '<?xml')) {
                return self::logDebugAndReturn('text/xml', "MIME-Typ via Inhaltsheuristik erkannt: text/xml");
            }

            $head = strtolower(substr($trimmed, 0, 14));
            if (str_starts_with($head, '<!doctype html') || str_starts_with($head, '<html')) {
                return self::logDebugAndReturn('text/html', "MIME-Typ via Inhaltsheuristik erkannt: text/html");
            }

            if (preg_match('/^<[a-zA-Z_][\w.:-]*[\s\/>]/', $trimmed) === 1) {
                return self::logDebugAndReturn('text/xml', "MIME-Typ via Inhaltsheuristik erkannt: text/xml");
            }

            if (($trimmed[0] === '{' || $trimmed[0] === '[') && self::isJson($trimmed)) {
                return self::logDebugAndReturn('application/json', "MIME-Typ via Inhaltsheuristik erkannt: application/json");
            }
        }

        // UTF-16/UTF-32-BOM: Text, der als Bytefolge Nullbytes enthaelt.
        if ($bom !== null) {
            return self::logDebugAndReturn('text/plain', "MIME-Typ via BOM erkannt: text/plain ($bom)");
        }

        if (self::looksLikeText($content)) {
            return self::logDebugAndReturn('text/plain', "MIME-Typ via Inhaltsheuristik erkannt: text/plain");
        }

        return self::logDebugAndReturn('application/octet-stream', "MIME-Typ nicht bestimmbar, Fallback: application/octet-stream");
    }

    /**
     * Bestimmt die MIME-Encoding anhand des Inhalts (ohne Datei im Dateisystem).
     *
     * Byte-basiertes Gegenstück zu {@see mimeEncoding()}. Ohne ext-fileinfo wird
     * über BOM und mb_check_encoding() entschieden; die Rückgabewerte folgen
     * der finfo-Schreibweise (Kleinbuchstaben, z.B. "us-ascii", "utf-8", "binary").
     *
     * @param string $bytes Der Inhalt als Rohbytes.
     * @return string|false Die erkannte MIME-Encoding oder false bei leerem Inhalt.
     */
    public static function mimeEncodingFromContent(string $bytes): string|false {
        if ($bytes === '') {
            return self::logErrorAndReturn(false, "MIME-Encoding konnte nicht bestimmt werden: leerer Inhalt.");
        }

        if (class_exists('finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_ENCODING);
            $result = $finfo->buffer($bytes);
            if ($result !== false && $result !== '') {
                return self::logDebugAndReturn($result, "MIME-Encoding via finfo-Buffer erkannt: $result");
            }
        }

        $bom = StringHelper::detectBomEncoding($bytes);
        if ($bom !== null) {
            return self::logDebugAndReturn(strtolower($bom), "MIME-Encoding via BOM erkannt: $bom");
        }

        if (mb_check_encoding($bytes, 'ASCII')) {
            return 'us-ascii';
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return 'utf-8';
        }

        return 'binary';
    }

    /**
     * Prüft, ob der Inhalt vollständiges, gültiges JSON ist.
     */
    private static function isJson(string $content): bool {
        json_decode($content);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Heuristik für Textinhalte: gültiges UTF-8 ohne Steuerzeichen
     * (Tabulator, Zeilenumbruch, Wagenrücklauf, Seitenvorschub ausgenommen).
     */
    private static function looksLikeText(string $content): bool {
        if (!mb_check_encoding($content, 'UTF-8')) {
            return false;
        }

        return preg_match('/[\x00-\x08\x0B\x0E-\x1F]/', $content) !== 1;
    }

    /**
     * Bestimmt die MIME-Encoding einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @return string|false Die erkannte MIME-Encoding oder false bei Fehler.
     */
    public static function mimeEncoding(string $file): string|false {
        $file = self::getRealExistingFile($file);
        if ($file === false) {
            return false;
        }

        if (class_exists('finfo')) {
            self::logDebug("Nutze finfo für MIME-Encoding: $file");
            $finfo = new \finfo(FILEINFO_MIME_ENCODING);
            $result = $finfo->file($file);
            if ($result !== false) {
                return $result;
            }
        }

        if (Platform::isLinux()) {
            self::logWarning("Fallback via Shell für MIME-Encoding: $file");
            return self::detectViaShell('mime-encoding', $file);
        }

        return self::logErrorAndReturn(false, "MIME-Encoding konnte nicht bestimmt werden: $file");
    }

    /**
     * Bestimmt die Zeichencodierung einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @return string|false Die erkannte Zeichencodierung oder false bei Fehler.
     */
    public static function chardet(string $file): string|false {
        $file = self::getRealExistingFile($file);
        if ($file === false) {
            return false;
        }

        $content = self::readPartial($file);

        // Prüfe zuerst auf UTF-8 BOM oder gültiges UTF-8
        if ($content !== false) {
            $bomEncoding = StringHelper::detectBomEncoding($content);
            if ($bomEncoding !== null) {
                self::logDebug("Zeichencodierung via BOM erkannt: $bomEncoding für $file");
                self::adjustLocaleBasedOnEncoding($bomEncoding);
                return $bomEncoding;
            }

            // Prüfe ob es gültiges UTF-8 ist
            if (mb_check_encoding($content, 'UTF-8') && preg_match('//u', $content)) {
                // Prüfe ob es auch als ASCII interpretiert werden kann
                if (mb_check_encoding($content, 'ASCII')) {
                    self::logDebug("Zeichencodierung erkannt: ASCII für $file");
                    return 'ASCII';
                }
                self::logDebug("Zeichencodierung erkannt: UTF-8 für $file");
                return 'UTF-8';
            }
        }

        // Ab hier wird die ganze Datei gelesen und ein Programm gestartet; readAsUtf8 und
        // seine Aufrufer fragen je Datei mehrfach.
        $checksum = @hash_file('xxh128', $file);
        if ($checksum === false) {
            return self::detectLegacyFileEncoding($file, $content);
        }
        if (array_key_exists($checksum, self::$chardetCache)) {
            return self::logDebugAndReturn(self::$chardetCache[$checksum], "Chardet Cache-Hit für $file");
        }
        $detected = self::detectLegacyFileEncoding($file, $content);
        if (count(self::$chardetCache) >= self::CHARDET_CACHE_SIZE) {
            array_shift(self::$chardetCache);
        }

        return self::$chardetCache[$checksum] = $detected;
    }

    /**
     * Zeichencodierung einer Datei, deren Anfang weder BOM noch gültiges UTF-8 ist.
     *
     * @param string|false $content Der Dateianfang aus {@see readPartial()}.
     */
    private static function detectLegacyFileEncoding(string $file, string|false $content): string|false {
        // Gemischte Datei: UTF-8-kodierte Zeichen in Woertern neben Legacy-Bytes
        // (v1-Ausgaben: Kopf oder Textspalte UTF-8, der Rest CP850/Latin-1; auch
        // doppelt kodierter DOS-Text neben CP850, StringHelper::containsUtf8CharInWord).
        // Sie ist UTF-8 mit Legacy-Bytes, readAsUtf8 und readLinesAsUtf8 reparieren
        // die ungueltigen Bytes - vor chardet und jeder Ganzdatei-Heuristik. Bisher
        // wandelte die Einzelkodierung von chardet (MacRoman -> CP852, Windows-1254
        // -> CP850, CP949) die UTF-8-Teile mit ("Ue" -> "A" mit Breve + "s" mit Akut,
        // ckonverter 23.10.2026).
        if ($content !== false && self::containsUtf8CharInWord($file)) {
            self::logDebug("Zeichencodierung erkannt: UTF-8 mit Legacy-Bytes für $file");
            self::adjustLocaleBasedOnEncoding('UTF-8');
            return 'UTF-8';
        }

        // Legacy-Bytes und Merkmale der ganzen Datei (kleine Dateien ganz, grosse
        // zeilenweise) fuer die Regeln hinter chardet, hoechstens einmal gelesen
        $legacyScan = null;
        $scanFile = static function () use ($file, &$legacyScan): array {
            return $legacyScan ??= self::scanLegacyBytes($file, true);
        };

        // Für nicht-UTF-8 Inhalte: Versuche Shell-basierte Erkennung (erkennt DOS-Codepages besser)
        self::logDebug("Versuche Shell-basierte Erkennung (chardet/uchardet) für $file");
        $detected = self::detectViaShell('chardet', $file) ?: self::detectViaShell('uchardet', $file);

        if ($detected !== false) {
            $detected = trim($detected);
            // Normalisiere Encoding-Namen für konsistente Verwendung
            $detected = StringHelper::normalizeEncodingName($detected);
            // Spezielle Fallbacks
            if ($detected === "None" || $detected === "NONE") {
                $detected = "UTF-8";
            }

            // chardet meldet fuer deutsche Texte oft eine Latin-Variante (ISO-8859-9
            // fuer Latin-1, Windows-1254 fuer DOS-Text): fehlen der Datei die Bytes,
            // in denen sich die Variante unterscheidet, und traegt sie deutsche
            // Umlaute, gilt die Grundform ISO-8859-1 bzw. Windows-1252 - vor der
            // Heuristik, die nur die Latin-Familie prueft. Bisher blieb die Variante:
            // die Euro-Regel griff nicht, CP850-Umlaute wurden Satzzeichen
            // (ckonverter 23.10.2026).
            if (StringHelper::latinVariantBase($detected) !== null) {
                $refined = StringHelper::refineLatinEncodingFromEvidence($detected, $scanFile()[1]);
                self::logDebugIf($refined !== $detected, "Latin-Variante: $refined statt $detected erkannt für $file");
                $detected = $refined;
            }

            // Erweiterte Heuristik: Wenn chardet ein problematisches Encoding erkannt hat
            // prüfe mit unserer Heuristik auf DOS-Codepages, MacRoman, etc.
            if ($content !== false && in_array($detected, ['Windows-1252', 'ISO-8859-15', 'ISO-8859-1', 'MacRoman', 'MACROMAN'], true)) {
                $legacyEncoding = StringHelper::detectLegacyEncoding($content, $detected);
                // Entscheidet die Stichprobe nicht (kein wertbares Legacy-Byte in den
                // ersten 4 KB), entscheiden die Legacy-Bytes der ganzen Datei - bisher
                // blieb chardets MacRoman stehen, obwohl die CP850-Umlaute dahinter
                // standen (ckonverter 23.10.2026)
                $legacyEncoding ??= StringHelper::legacyEncodingOfInvalidBytes($scanFile()[0], $detected);
                if ($legacyEncoding !== $detected) {
                    self::logDebug("Heuristik: $legacyEncoding statt $detected erkannt für $file");
                    $detected = $legacyEncoding;
                }
            }

            // chardet meldet fuer deutsche DOS-Dateien CJK-Mehrbyte-Kodierungen
            // (Shift_JIS, CP949, Johab): ohne CJK-Dichte entscheidet die
            // Legacy-Heuristik ueber die ganze Datei (ckonverter 23.10.2026)
            if (StringHelper::isCjkMultibyteEncoding($detected)) {
                [$sample, $evidence] = $scanFile();
                $refined = StringHelper::refineMultibyteEncoding($sample, $detected, $evidence);
                self::logDebugIf($refined !== $detected, "CJK-Fehlerkennung: $refined statt $detected erkannt für $file");
                $detected = $refined;
            }

            self::adjustLocaleBasedOnEncoding($detected);
            self::logDebug("Shell-basierte Zeichencodierung erkannt: $detected für $file");
            return $detected;
        }

        // Letzter Fallback: Heuristik und mb_detect_encoding
        if ($content !== false) {
            // Versuche die erweiterte Heuristik für Legacy-Encodings
            $legacyEncoding = StringHelper::detectLegacyEncoding($content);
            if ($legacyEncoding !== null) {
                self::logDebug("Heuristik-basierte Zeichencodierung erkannt: $legacyEncoding für $file");
                self::adjustLocaleBasedOnEncoding($legacyEncoding);
                return $legacyEncoding;
            }

            $encodings = ['ISO-8859-1', 'ISO-8859-15', 'Windows-1252'];
            $detected = mb_detect_encoding($content, $encodings, true);
            if ($detected !== false) {
                self::logDebug("Zeichencodierung via PHP-Fallback erkannt: $detected für $file");
                self::adjustLocaleBasedOnEncoding($detected);
                return $detected;
            }
        }

        return false;
    }

    /**
     * Leert den chardet-Cache. Nach Dateiänderungen nicht nötig: Er hängt am Inhalt, nicht am Pfad.
     */
    public static function clearChardetCache(): void {
        self::$chardetCache = [];
    }

    /**
     * Passt die Locale-Einstellung basierend auf der Zeichencodierung an.
     *
     * @param string $encoding Die erkannte Zeichencodierung.
     */
    private static function adjustLocaleBasedOnEncoding(string $encoding): void {
        if (str_contains($encoding, "UTF") || str_contains($encoding, "utf")) {
            setlocale(LC_CTYPE, "de_DE.UTF-8");
        } else {
            setlocale(LC_CTYPE, 'de_DE@euro', 'de_DE');
        }
    }

    /**
     * Prüft, ob ein Pfad durch die open_basedir-Einschränkung blockiert wird.
     * Delegiert an Folder::isBlockedByOpenBasedir().
     *
     * @param string $path Der zu prüfende Pfad.
     * @return bool True, wenn der Pfad durch open_basedir blockiert wird, andernfalls false.
     */
    public static function isBlockedByOpenBasedir(string $path): bool {
        return Folder::isBlockedByOpenBasedir($path);
    }

    /**
     * Überprüft, ob die Datei existiert.
     *
     * @param string $file Der Pfad zur Datei.
     * @return bool True, wenn die Datei existiert, andernfalls false.
     */
    public static function exists(string $file): bool {
        if (self::isDeviceName($file)) {
            return self::logDebugAndReturn(false, "Windows-reservierter Gerätename ignoriert: $file");
        }

        // open_basedir-Prüfung (Logging erfolgt bereits in Folder::isBlockedByOpenBasedir)
        if (Folder::isBlockedByOpenBasedir($file)) {
            return false;
        }

        $result = file_exists($file);
        self::logDebugUnless($result, "Existenzprüfung der Datei: $file -> false");
        return $result;
    }

    /**
     * Prüft, ob der Pfad eine reguläre Datei ist — anders als {@see exists()},
     * das auch für Verzeichnisse true liefert. Symlinks auf Dateien zählen mit.
     * Pfade außerhalb von open_basedir ergeben false statt einer PHP-Warnung.
     *
     * @param string $file Der Pfad zur Datei.
     * @return bool True, wenn eine reguläre Datei vorliegt.
     */
    public static function isFile(string $file): bool {
        if (self::isDeviceName($file) || Folder::isBlockedByOpenBasedir($file)) {
            return false;
        }

        return is_file($file);
    }

    /**
     * Prüft, ob der Pfad ein symbolischer Link ist (unabhängig davon, ob sein
     * Ziel existiert).
     *
     * @param string $path Der zu prüfende Pfad.
     * @return bool True, wenn ein symbolischer Link vorliegt.
     */
    public static function isLink(string $path): bool {
        if (self::isDeviceName($path) || Folder::isBlockedByOpenBasedir($path)) {
            return false;
        }

        return is_link($path);
    }

    /**
     * Liest den Inhalt der angegebenen Datei.
     *
     * Ein Pfad, der mit http:// oder https:// beginnt, wird abgerufen, auch von internen
     * Adressen; das gilt ebenso für {@see tryRead()}, {@see openStream()}, {@see readChunks()}
     * und {@see copyStream()}. Kommt der Pfad aus fremden Daten, vorher mit {@see isFile()}
     * oder {@see Folder::resolveWithin()} prüfen: Beide lassen nur vorhandene Dateien durch
     * und rufen nichts ab.
     *
     * @param string $file Der Pfad zur Datei oder eine URL (http/https).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für URLs, z.B. ['timeout' => 2]; ohne Angabe
     *                                               gelten 30 Sekunden und höchstens 5 Weiterleitungen.
     * @return string Der Inhalt der Datei oder URL.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     * @throws Exception Wenn ein Fehler beim Lesen auftritt.
     */
    public static function read(string $file, ?array $httpOptions = null): string {
        // URL-Unterstützung: http:// und https:// Protokolle
        if (self::isHttpUrl($file)) {
            $content = @file_get_contents($file, false, self::createHttpStreamContext($httpOptions));
            if ($content === false) {
                self::logErrorAndThrow(Exception::class, "Fehler beim Abrufen der URL: $file");
            }
            return self::logDebugAndReturn($content, "URL erfolgreich abgerufen: $file");
        }

        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht gefunden: $file");
        }
        $content = file_get_contents($file);
        if ($content === false) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Lesen der Datei: $file");
        }
        return self::logDebugAndReturn($content, "Datei erfolgreich gelesen: $file");
    }

    /**
     * Inhalt einer Datei, die ein anderer Prozess jederzeit wegnehmen darf
     * (Warteschlange, Zustandsdatei, /proc): null statt Ausnahme und ohne
     * Protokolleintrag. Für alle anderen Dateien gilt {@see read()}. Wie alle
     * try-Methoden prüft auch diese keine Windows-Gerätenamen.
     *
     * Ebenso für eine URL, die nicht antworten muss: Kein Eintrag nennt die Adresse,
     * die persönliche Angaben tragen kann (z.B. eine IP-Abfrage).
     *
     * @param string $file Der Pfad zur Datei oder eine URL (http/https).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für URLs, wie bei {@see read()}.
     * @return string|null Der Inhalt oder null, wenn die Datei fehlt oder nicht lesbar ist.
     */
    public static function tryRead(string $file, ?array $httpOptions = null): ?string {
        if (self::isHttpUrl($file)) {
            $content = @file_get_contents($file, false, self::createHttpStreamContext($httpOptions));

            return $content === false ? null : $content;
        }

        // Ein Verzeichnis lieferte sonst einen leeren Text statt eines Fehlschlags.
        $content = self::isImpossiblePath($file) || @is_dir($file) ? false : @file_get_contents($file);

        return $content === false ? null : $content;
    }

    private static function isHttpUrl(string $file): bool {
        return preg_match('#^https?://#i', $file) === 1 && !str_contains($file, "\0");
    }

    /**
     * Pfade, die es nicht geben kann (leer oder mit NUL-Byte): PHP wirft dafür einen
     * ValueError, den `@` nicht unterdrückt. Die try-Methoden behandeln sie wie eine
     * fehlende Datei.
     */
    private static function isImpossiblePath(string $path): bool {
        return $path === '' || str_contains($path, "\0");
    }

    /**
     * Liest den Inhalt der angegebenen Datei und konvertiert ihn zu UTF-8.
     *
     * @param string $file Der Pfad zur Datei.
     * @param string|null $sourceEncoding Explizites Quell-Encoding (z.B. 'CP850', 'CP437').
     *                               Wenn null, wird das Encoding automatisch erkannt.
     *                               Für DOS-Dateien sollte das Encoding explizit angegeben werden,
     *                               da automatische Erkennung von CP437/CP850 unzuverlässig ist.
     * @return string Der Inhalt der Datei in UTF-8.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     * @throws Exception Wenn ein Fehler beim Lesen auftritt.
     */
    public static function readAsUtf8(string $file, ?string $sourceEncoding = null): string {
        $content = self::read($file);

        // Wenn Encoding explizit angegeben, direkt konvertieren
        if ($sourceEncoding !== null) {
            $encoding = StringHelper::normalizeEncodingName($sourceEncoding);
            if ($encoding === 'UTF-8' || $encoding === 'ASCII') {
                return $content;
            }
            $converted = StringHelper::convertToUtf8($content, $encoding);
            return self::logInfoAndReturn($converted, "Datei von $encoding zu UTF-8 konvertiert: $file");
        }

        // BOM-Erkennung via StringHelper
        $bomEncoding = StringHelper::detectBomEncoding($content);
        if ($bomEncoding !== null) {
            self::logDebug("$bomEncoding BOM erkannt: $file");
            $content = StringHelper::stripBom($content);

            // Falls bereits UTF-8, direkt zurückgeben
            if ($bomEncoding === 'UTF-8') {
                return $content;
            }

            // Von BOM-erkanntem Encoding zu UTF-8 konvertieren
            $converted = StringHelper::convertToUtf8($content, $bomEncoding);
            return self::logInfoAndReturn($converted, "Datei von $bomEncoding zu UTF-8 konvertiert: $file");
        }

        // Encoding erkennen (kein BOM vorhanden)
        $encoding = self::chardet($file);

        if ($encoding === false || $encoding === 'UTF-8' || $encoding === 'ASCII') {
            // chardet prueft nur den Dateianfang (readPartial): steht das erste
            // Legacy-Sonderzeichen dahinter, galt die Datei als ASCII/UTF-8 und
            // das rohe Byte blieb ungueltiges UTF-8 (spaeter ein "?")
            if (!mb_check_encoding($content, 'UTF-8')) {
                // Euro-Zeichen an 0xA4 irgendwo in der Datei: ISO-8859-15 (die
                // Heuristik sieht bei langen Texten nur Fenster)
                $legacy = StringHelper::refineLatinEncoding($content, StringHelper::legacyEncodingOfInvalidBytes($content));

                return self::logInfoAndReturn(StringHelper::repairInvalidUtf8($content, $legacy), "Ungueltiges UTF-8 hinter der Encoding-Stichprobe repariert ($legacy): $file");
            }
            return self::logDebugAndReturn($content, "Keine Konvertierung nötig für $file (Encoding: " . ($encoding ?: 'unbekannt') . ")");
        }

        // chardet und seine Heuristik sehen nur den Dateianfang (readPartial):
        // ein Euro-Zeichen an 0xA4 dahinter macht aus Windows-1252/ISO-8859-1
        // ISO-8859-15 (MT940-Ziele schreiben ISO-8859-15; sonst wurde es U+00A4)
        $encoding = StringHelper::refineLatinEncoding($content, $encoding);

        // Zu UTF-8 konvertieren - verwendet iconv für DOS-Codepages
        $converted = StringHelper::convertToUtf8($content, $encoding);

        return self::logInfoAndReturn($converted, "Datei von $encoding zu UTF-8 konvertiert: $file");
    }

    /**
     * Liest einen Teil einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @param int $length Maximale Anzahl Bytes (Standard: 4096).
     * @param int $offset Startposition in Bytes (Standard: 0).
     * @return string|false Der gelesene Inhalt oder false bei Fehler.
     */
    public static function readPartial(string $file, int $length = 4096, int $offset = 0): string|false {
        $file = self::getRealExistingFile($file);
        if ($file === false) {
            return false;
        }

        $content = file_get_contents($file, false, null, $offset, max(0, $length));
        if ($content === false) {
            return self::logErrorAndReturn(false, "Fehler beim partiellen Lesen der Datei: $file");
        }
        return self::logDebugAndReturn($content, "Datei partiell gelesen ($length Bytes ab $offset): $file");
    }

    /**
     * Erkennt das BOM-Encoding einer Datei anhand der ersten Bytes.
     *
     * @param string $file Der Pfad zur Datei.
     * @return string|null Das erkannte BOM-Encoding ('UTF-8', 'UTF-16LE', 'UTF-16BE', 'UTF-32LE', 'UTF-32BE') oder null.
     */
    public static function detectBomEncoding(string $file): ?string {
        $content = self::readPartial($file, 4);
        if ($content === false) {
            return null;
        }
        return StringHelper::detectBomEncoding($content);
    }

    /**
     * Öffnet eine Datei oder URL als Stream (Resource) zum Lesen.
     * Der Aufrufer ist verantwortlich für das Schließen des Streams mit fclose().
     * Unterstützt lokale Dateien sowie HTTP/HTTPS URLs.
     *
     * @param string $file Der Pfad zur Datei oder URL.
     * @param string $mode Der Öffnungsmodus (Standard: 'r' für Lesen).
     *                     Für URLs nur Lesemodi ('r', 'rb') unterstützt.
     *                     Unterstützte Modi für Dateien: 'r', 'rb', 'r+', 'r+b', 'w', 'wb', 'w+', 'w+b', 'a', 'ab', 'a+', 'a+b', 'x', 'xb', 'x+', 'x+b', 'c', 'cb', 'c+', 'c+b'.
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für URL-Streams (z.B. ['header' => 'Accept: application/json']).
     * @return resource|false Der Datei-/URL-Stream oder false bei Fehler.
     */
    public static function openStream(string $file, string $mode = 'r', ?array $httpOptions = null): mixed {
        // URL-Unterstützung: http:// und https:// Protokolle
        if (preg_match('#^https?://#i', $file)) {
            // Für URLs nur Lesemodi erlaubt
            if (!in_array($mode, ['r', 'rb'], true)) {
                return self::logErrorAndReturn(false, "Für URLs nur Lesemodi (r, rb) unterstützt: $file");
            }

            $context = self::createHttpStreamContext($httpOptions);
            $handle = @fopen($file, $mode, false, $context);
            if ($handle === false) {
                return self::logErrorAndReturn(false, "Fehler beim Öffnen der URL als Stream: $file");
            }
            return self::logDebugAndReturn($handle, "URL-Stream geöffnet: $file");
        }

        // Für Schreibmodi keine Existenzprüfung erforderlich
        $isWriteMode = str_contains($mode, 'w') || str_contains($mode, 'a') || str_contains($mode, 'x') || str_contains($mode, 'c');

        if (!$isWriteMode) {
            $originalFile = $file;
            $file = self::getRealExistingFile($file);
            if ($file === false) {
                return self::logErrorAndReturn(false, "Datei nicht gefunden für Stream: $originalFile");
            }
        } else {
            $file = self::getRealPath($file);
        }

        $handle = @fopen($file, $mode);
        if ($handle === false) {
            return self::logErrorAndReturn(false, "Fehler beim Öffnen des Streams für $file (Modus: $mode)");
        }

        return self::logDebugAndReturn($handle, "Stream geöffnet für $file (Modus: $mode)");
    }

    /**
     * Erstellt einen HTTP-Stream-Context mit optionalen Einstellungen.
     *
     * @param array<string, mixed>|null $options Optionale HTTP-Einstellungen.
     * @return resource Der erstellte Stream-Context.
     */
    private static function createHttpStreamContext(?array $options = null): mixed {
        $httpDefaults = [
            'method' => 'GET',
            'timeout' => 30,
            'follow_location' => true,
            'max_redirects' => 5,
            'ignore_errors' => false,
            'user_agent' => 'PHP CommonToolkit/1.0',
        ];

        $httpOptions = array_merge($httpDefaults, $options ?? []);

        return stream_context_create([
            'http' => $httpOptions,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
    }

    /**
     * Liest Daten blockweise aus einer Datei oder URL als Generator.
     * Speichereffizient für sehr große Dateien oder Downloads (z.B. Binärdateien, Logs).
     * Unterstützt lokale Dateien sowie HTTP/HTTPS URLs.
     *
     * Ohne $strict endet der Generator bei einem Lesefehler mitten im Stream
     * stillschweigend — der Aufrufer kann einen abgebrochenen von einem
     * vollständigen Stream nicht unterscheiden (bei Backup-Uploads wäre das
     * stiller Datenverlust). Mit $strict = true wirft ein fehlgeschlagenes
     * fread() stattdessen eine FileSystemException.
     *
     * @param string $file Der Pfad zur Datei oder URL.
     * @param int $chunkSize Größe der Blöcke in Bytes (Standard: 8192).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für URL-Streams.
     * @param bool $strict Lesefehler werfen statt still abzubrechen (Standard: false, rückwärtskompatibel).
     * @return Generator<string> Generator, der Datenblöcke liefert.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden oder lesbar ist.
     * @throws FileSystemException Im strict-Modus bei einem Lesefehler mitten im Stream.
     */
    public static function readChunks(string $file, int $chunkSize = 8192, ?array $httpOptions = null, bool $strict = false): Generator {
        $isUrl = preg_match('#^https?://#i', $file);

        if ($isUrl) {
            $handle = self::openStream($file, 'rb', $httpOptions);
            if ($handle === false) {
                self::logErrorAndThrow(FileNotFoundException::class, "URL nicht erreichbar: $file");
            }
        } else {
            $file = self::getRealPath($file);
            if (!self::isReadable($file)) {
                self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
            }

            $handle = fopen($file, 'rb');
            if ($handle === false) {
                self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Öffnen der Datei für readChunks: $file");
            }
        }

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, max(1, $chunkSize));
                if ($chunk === false) {
                    if ($strict) {
                        self::logErrorAndThrow(FileSystemException::class, "Lesefehler mitten im Stream: $file");
                    }
                    break;
                }
                if ($chunk !== '') {
                    yield $chunk;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Lädt eine Datei von einer URL herunter und speichert sie lokal.
     * Speichereffizient durch blockweises Lesen und Schreiben.
     *
     * @param string $url Die URL der herunterzuladenden Datei.
     * @param string $destination Der lokale Zielpfad.
     * @param int $chunkSize Größe der Blöcke in Bytes (Standard: 8192).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für den Download.
     * @param callable|null $progressCallback Optionaler Callback für Fortschrittsanzeige: function(int $bytesDownloaded, ?int $totalBytes): void
     * @return int|false Anzahl heruntergeladener Bytes oder false bei Fehler.
     */
    public static function download(string $url, string $destination, int $chunkSize = 8192, ?array $httpOptions = null, ?callable $progressCallback = null): int|false {
        if (!preg_match('#^https?://#i', $url)) {
            return self::logErrorAndReturn(false, "Ungültige URL für Download: $url");
        }

        $sourceHandle = self::openStream($url, 'rb', $httpOptions);
        if ($sourceHandle === false) {
            return false;
        }

        // Versuche die Gesamtgröße aus den HTTP-Headern zu ermitteln
        $totalBytes = null;
        $meta = stream_get_meta_data($sourceHandle);
        if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
            foreach ($meta['wrapper_data'] as $header) {
                if (preg_match('/^Content-Length:\s*(\d+)/i', $header, $matches)) {
                    $totalBytes = (int) $matches[1];
                    break;
                }
            }
        }

        // Atomar: Zuerst in eine temporäre Datei im selben Verzeichnis schreiben und
        // erst bei vollständigem Erfolg per rename() an das Ziel verschieben. Dadurch
        // bleibt eine bereits vorhandene Zieldatei bei jedem Fehler unangetastet.
        $tempDestination = $destination . '.download-' . bin2hex(random_bytes(6)) . '.tmp';

        $destHandle = self::openStream($tempDestination, 'wb');
        if ($destHandle === false) {
            fclose($sourceHandle);
            return self::logErrorAndReturn(false, "Fehler beim Öffnen des Ziel-Streams: $tempDestination");
        }

        $bytesDownloaded = 0;
        $success = false;
        try {
            while (!feof($sourceHandle)) {
                $chunk = fread($sourceHandle, max(1, $chunkSize));
                if ($chunk === false) {
                    return self::logErrorAndReturn(false, "Fehler beim Lesen von $url");
                }
                if ($chunk !== '') {
                    if (fwrite($destHandle, $chunk) === false) {
                        return self::logErrorAndReturn(false, "Fehler beim Schreiben nach $tempDestination");
                    }
                    $bytesDownloaded += strlen($chunk);

                    if ($progressCallback !== null) {
                        $progressCallback($bytesDownloaded, $totalBytes);
                    }
                }
            }
            $success = true;
        } finally {
            fclose($sourceHandle);
            fclose($destHandle);

            if (!$success) {
                // Bei jedem Fehler/Abbruch (auch einer Ausnahme aus dem Fortschritts-
                // Callback): Temp-Datei aufräumen, bestehende Zieldatei bleibt erhalten.
                @unlink($tempDestination);
            }
        }

        // Atomares Verschieben auf demselben Filesystem; ersetzt eine evtl. vorhandene
        // Zieldatei. Bewusst nach dem finally-Block: ein return im finally ist ab
        // PHP 8.6 deprecated und verschluckt Ausnahmen.
        if (!@rename($tempDestination, $destination)) {
            @unlink($tempDestination);
            // Zieldatei bleibt unverändert.
            return self::logErrorAndReturn(false, "Fehler beim Verschieben der temporären Download-Datei nach $destination");
        }

        return self::logInfoAndReturn($bytesDownloaded, "Download abgeschlossen: $url -> $destination ($bytesDownloaded Bytes)");
    }

    /**
     * Lädt Daten von einer URL herunter und gibt sie als Generator zurück.
     * Nützlich für Streaming-Verarbeitung ohne lokale Speicherung.
     *
     * @param string $url Die URL der herunterzuladenden Daten.
     * @param int $chunkSize Größe der Blöcke in Bytes (Standard: 8192).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für den Download.
     * @return Generator<string> Generator, der Datenblöcke liefert.
     * @throws FileNotFoundException Wenn die URL nicht erreichbar ist.
     */
    public static function downloadStream(string $url, int $chunkSize = 8192, ?array $httpOptions = null): Generator {
        if (!preg_match('#^https?://#i', $url)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Ungültige URL für downloadStream: $url");
        }

        yield from self::readChunks($url, $chunkSize, $httpOptions);
    }

    /**
     * Kopiert eine Datei oder URL streambasiert zu einem Ziel.
     * Speichereffizient für große Dateien, da blockweise kopiert wird.
     * Unterstützt lokale Dateien sowie HTTP/HTTPS URLs als Quelle.
     *
     * @param string $source Quellpfad oder URL.
     * @param string $destination Zielpfad (nur lokale Dateien).
     * @param int $chunkSize Größe der Blöcke in Bytes (Standard: 8192).
     * @param array<string, mixed>|null $httpOptions HTTP-Optionen für URL-Quellen.
     * @return bool True bei Erfolg, false bei Fehler.
     */
    public static function copyStream(string $source, string $destination, int $chunkSize = 8192, ?array $httpOptions = null): bool {
        $isUrl = preg_match('#^https?://#i', $source);

        if ($isUrl) {
            $result = self::download($source, $destination, $chunkSize, $httpOptions);
            return $result !== false;
        }

        $sourceHandle = self::openStream($source, 'rb');
        if ($sourceHandle === false) {
            return false;
        }

        $destHandle = self::openStream($destination, 'wb');
        if ($destHandle === false) {
            fclose($sourceHandle);
            return self::logErrorAndReturn(false, "Fehler beim Öffnen des Ziel-Streams: $destination");
        }

        try {
            while (!feof($sourceHandle)) {
                $chunk = fread($sourceHandle, max(1, $chunkSize));
                if ($chunk === false) {
                    return self::logErrorAndReturn(false, "Fehler beim Lesen von $source");
                }
                if ($chunk !== '' && fwrite($destHandle, $chunk) === false) {
                    return self::logErrorAndReturn(false, "Fehler beim Schreiben nach $destination");
                }
            }
            return self::logDebugAndReturn(true, "Datei streambasiert kopiert: $source -> $destination");
        } finally {
            fclose($sourceHandle);
            fclose($destHandle);
        }
    }

    /**
     * Schreibt Daten streambasiert aus einem Generator oder Iterator in eine Datei.
     *
     * @param string $file Zielpfad.
     * @param iterable<string> $data Iterator/Generator mit Datenblöcken.
     * @param string $mode Schreibmodus (Standard: 'wb' für binäres Überschreiben).
     * @return int|false Anzahl geschriebener Bytes oder false bei Fehler.
     */
    public static function writeStream(string $file, iterable $data, string $mode = 'wb'): int|false {
        $handle = self::openStream($file, $mode);
        if ($handle === false) {
            return false;
        }

        $totalBytes = 0;
        try {
            foreach ($data as $chunk) {
                $written = fwrite($handle, $chunk);
                if ($written === false) {
                    return self::logErrorAndReturn(false, "Fehler beim Schreiben nach $file");
                }
                $totalBytes += $written;
            }
            return self::logDebugAndReturn($totalBytes, "Stream geschrieben: $file ($totalBytes Bytes)");
        } finally {
            fclose($handle);
        }
    }

    /**
     * Liefert die Zeilen einer Textdatei als Generator zurück.
     *
     * @param string $file        Pfad zur Datei.
     * @param bool $skipEmpty     Leere Zeilen überspringen (Standard: false).
     * @param int|null $maxLines  Begrenzung auf Anzahl Zeilen (Standard: null = alle).
     * @param int $startLine      Startzeile (Standard: 1).
     * @return Generator<string>
     * @throws FileNotFoundException
     */
    public static function readLines(string $file, bool $skipEmpty = false, ?int $maxLines = null, int $startLine = 1, bool $trimLines = false): Generator {
        $file = self::getRealPath($file);
        if (!self::isReadable($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Öffnen der Datei für readLines: $file");
        }

        $count = 0;
        $currentLine = 0;

        while (($line = fgets($handle)) !== false) {
            $currentLine++;
            if ($currentLine < $startLine) {
                continue;
            } elseif ($skipEmpty && empty(trim($line))) {
                continue;
            }

            if ($trimLines) {
                $line = trim($line);
            }

            yield rtrim($line, "\r\n");

            $count++;
            if ($maxLines !== null && $count >= $maxLines) {
                break;
            }
        }

        fclose($handle);
    }

    /**
     * Liest die Zeilen einer Textdatei als Array zurück.
     *
     * @param string $file        Pfad zur Datei.
     * @param bool $skipEmpty     Leere Zeilen überspringen (Standard: false).
     * @param int|null $maxLines  Begrenzung auf Anzahl Zeilen (Standard: null = alle).
     * @param int $startLine      Startzeile (Standard: 1).
     * @return string[] Array mit den Zeilen der Datei.
     * @throws FileNotFoundException
     */
    public static function readLinesAsArray(string $file, bool $skipEmpty = false, ?int $maxLines = null, int $startLine = 1): array {
        return iterator_to_array(self::readLines($file, $skipEmpty, $maxLines, $startLine), false);
    }

    /**
     * Liefert die Zeilen einer Textdatei als Generator zurück, konvertiert zu UTF-8.
     * Speichereffizient: Liest zeilenweise und konvertiert jede Zeile einzeln.
     *
     * @param string $file           Pfad zur Datei.
     * @param bool $skipEmpty        Leere Zeilen überspringen (Standard: false).
     * @param int|null $maxLines     Begrenzung auf Anzahl Zeilen (Standard: null = alle).
     * @param int $startLine         Startzeile (Standard: 1).
     * @param string|null $sourceEncoding Explizites Quell-Encoding (z.B. 'CP850', 'CP437').
     *                               Wenn null, wird das Encoding automatisch erkannt.
     *                               Für DOS-Dateien sollte das Encoding explizit angegeben werden,
     *                               da automatische Erkennung von CP437/CP850 unzuverlässig ist.
     * @return Generator<string>
     * @throws FileNotFoundException
     */
    public static function readLinesAsUtf8(string $file, bool $skipEmpty = false, ?int $maxLines = null, int $startLine = 1, ?string $sourceEncoding = null, bool $trimLines = false): Generator {
        $file = self::getRealPath($file);
        if (!self::isReadable($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
        }

        // Encoding bestimmen: explizit angegeben oder automatisch erkennen
        if ($sourceEncoding !== null) {
            $encoding = StringHelper::normalizeEncodingName($sourceEncoding);
            self::logDebug("readLinesAsUtf8: Verwende explizit angegebenes Encoding: $encoding für $file");
        } else {
            $encoding = self::chardet($file);
            // chardet sieht nur die Stichprobe (readPartial): das Euro-Zeichen an
            // 0xA4 dahinter entscheidet ueber die ganze Datei zwischen
            // Windows-1252/ISO-8859-1 und ISO-8859-15 - wie in readAsUtf8
            if ($encoding !== false) {
                $encoding = self::refineLatinEncodingOfFile($file, $encoding);
            }
        }
        $needsConversion = $encoding !== false && $encoding !== 'UTF-8' && $encoding !== 'ASCII';

        self::logDebugIf($needsConversion, "readLinesAsUtf8: Konvertierung von $encoding zu UTF-8 für $file");

        // BOM-Handling für erste Zeile
        $isFirstLine = true;

        $handle = fopen($file, 'rb');
        if ($handle === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Öffnen der Datei für readLinesAsUtf8: $file");
        }

        // Mehrbyte-Kodierungen (UTF-16/32) VOR dem Zeilenlesen konvertieren: fgets
        // trennt sonst am einzelnen \n-Byte mitten in einem Zeichen und verschiebt
        // die Ausrichtung aller Folgezeilen. Der Iconv-Stream-Filter liefert fgets
        // fertiges UTF-8 (das BOM wird zu U+FEFF und unten wie ein UTF-8-BOM entfernt).
        if ($needsConversion && self::isWideEncoding($encoding)) {
            $filter = @stream_filter_append($handle, 'convert.iconv.' . $encoding . '/UTF-8', STREAM_FILTER_READ);
            if ($filter !== false) {
                self::logDebug("readLinesAsUtf8: Stream-Filter convert.iconv.$encoding/UTF-8 für $file");
                $needsConversion = false;
            } else {
                self::logWarning("readLinesAsUtf8: Stream-Filter für $encoding nicht verfügbar, zeilenweise Konvertierung für $file");
            }
        }

        $count = 0;
        $currentLine = 0;
        /** Legacy-Encoding fuer ungueltige Bytes, sobald eine Zeile es zeigt */
        $repairEncoding = null;

        while (($line = fgets($handle)) !== false) {
            // BOM bei erster Zeile entfernen
            if ($isFirstLine) {
                $isFirstLine = false;
                $bomEncoding = StringHelper::detectBomEncoding($line);
                if ($bomEncoding !== null) {
                    $line = StringHelper::stripBom($line);
                    // BOM-Encoding hat Priorität
                    if ($bomEncoding !== 'UTF-8') {
                        $encoding = $bomEncoding;
                        $needsConversion = true;
                    } elseif ($bomEncoding === 'UTF-8') {
                        $needsConversion = false;
                    }
                }
            }

            $currentLine++;
            if ($currentLine < $startLine) {
                continue;
            }

            $line = rtrim($line, "\r\n");

            if ($skipEmpty && trim($line) === '') {
                continue;
            }

            // Konvertierung nur wenn nötig - verwendet iconv für DOS-Codepages
            if ($needsConversion) {
                $line = StringHelper::convertToUtf8($line, $encoding);
            } elseif (!mb_check_encoding($line, 'UTF-8')) {
                // Legacy-Byte hinter der Encoding-Stichprobe: das Encoding gilt fuer
                // die ganze Datei und wird wie in readAsUtf8 aus ALLEN Legacy-Bytes
                // bestimmt, einmal bei der ersten solchen Zeile. Bisher entschied die
                // erste Zeile allein: "Se" + 0xA4 + "or" (CP850) machte die Datei zu
                // ISO-8859-1, "Caf" + 0x82 blieb offen und wurde Windows-1252.
                $repairEncoding ??= self::legacyEncodingOfFile($file);
                $line = StringHelper::repairInvalidUtf8($line, $repairEncoding);
            }
            if ($trimLines) {
                $line = trim($line);
            }

            yield $line;

            $count++;
            if ($maxLines !== null && $count >= $maxLines) {
                break;
            }
        }

        fclose($handle);
    }

    /**
     * {@see StringHelper::refineLatinEncoding()} ueber die ganze Datei, ohne sie
     * ganz zu laden: eine Latin-Variante ohne ihre unterscheidenden Bytes, aber
     * mit deutschen Umlauten wird ihre Grundform; Windows-1252/ISO-8859-1 werden
     * ISO-8859-15, wenn irgendwo ein Euro-Zeichen (0xA4) an einem Betrag steht
     * und kein Byte aus 0x80-0x9F, und Windows-1254/ISO-8859-9, wenn die Datei
     * tuerkisch ist ({@see StringHelper::isTurkishEvidence()}). Ohne 0xA4 und
     * 0xFD in der Datei bleibt es bei Windows-1252/ISO-8859-1 (ein schneller
     * Durchlauf in Bloecken).
     */
    private static function refineLatinEncodingOfFile(string $file, string $encoding): string {
        if (StringHelper::latinVariantBase($encoding) === null
            && (!in_array(StringHelper::normalizeEncodingName($encoding), ['Windows-1252', 'ISO-8859-1'], true) || !self::containsAnyByte($file, StringHelper::LATIN_REFINE_BYTES))) {
            return $encoding;
        }

        return StringHelper::refineLatinEncodingFromEvidence($encoding, self::scanLegacyBytes($file, false)[1]);
    }

    /**
     * Legacy-Encoding der ungueltigen UTF-8-Bytes einer Datei wie in readAsUtf8
     * ({@see StringHelper::legacyEncodingOfInvalidBytes()} samt Euro-Regel) -
     * aus allen Zeilen mit Bytes jenseits von ASCII, nicht aus einer.
     */
    private static function legacyEncodingOfFile(string $file): string {
        [$sample, $evidence] = self::scanLegacyBytes($file, true);

        return StringHelper::refineLatinEncodingFromEvidence(StringHelper::legacyEncodingOfInvalidBytes($sample), $evidence);
    }

    /**
     * Zeilen einer Datei mit Legacy-Bytes (ungueltiges UTF-8; hoechstens
     * LEGACY_SCAN_SAMPLE Bytes) und die Merkmale der Latin-Regeln aller Zeilen
     * ({@see StringHelper::latinEncodingEvidence()}; "utf8" auch aus den
     * gueltigen UTF-8-Zeilen). Kleine Dateien liest es ganz - dieselbe
     * Grundlage wie readAsUtf8.
     *
     * @return array{0: string, 1: array{a4: bool, euroAtAmount: bool, c1: bool, bytes: string, german: bool, utf8: bool, turkish: bool}}
     */
    private static function scanLegacyBytes(string $file, bool $collectSample): array {
        $size = @filesize($file);
        if ($size !== false && $size <= self::LEGACY_SCAN_WHOLE_FILE) {
            $content = (string) @file_get_contents($file);

            return [$collectSample ? $content : '', StringHelper::latinEncodingEvidence($content)];
        }

        $evidence = StringHelper::latinEncodingEvidence('');
        $sample = '';
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [$sample, $evidence];
        }
        while (($line = fgets($handle)) !== false) {
            // Reines ASCII und gueltiges UTF-8 tragen keine Legacy-Bytes (die
            // Heuristik ersetzt UTF-8-Zeichen ohnehin vorab); gueltige UTF-8-Zeilen
            // belegen aber UTF-8-Teile einer gemischten Datei
            if (preg_match('/[\x80-\xFF]/', $line) !== 1) {
                continue;
            }
            if (mb_check_encoding($line, 'UTF-8')) {
                $evidence['utf8'] = $evidence['utf8'] || StringHelper::containsUtf8CharInWord($line);

                continue;
            }
            $evidence = StringHelper::mergeLatinEncodingEvidence($evidence, StringHelper::latinEncodingEvidence($line));
            if ($collectSample && strlen($sample) < self::LEGACY_SCAN_SAMPLE) {
                $sample .= $line;
            }
        }
        fclose($handle);

        return [$sample, $evidence];
    }

    /**
     * Traegt die Datei ein UTF-8-kodiertes Zeichen in einem Wort
     * ({@see StringHelper::containsUtf8CharInWord()})? In Bloecken gelesen;
     * drei Bytes Ueberlappung, das Muster reicht ueber vier.
     */
    private static function containsUtf8CharInWord(string $file): bool {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $tail = '';
            while (!feof($handle)) {
                $chunk = fread($handle, 1048576);
                if ($chunk === false) {
                    return false;
                }
                if (StringHelper::containsUtf8CharInWord($tail . $chunk)) {
                    return true;
                }
                $tail = substr($chunk, -3);
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /** Kommt eines der Bytes in der Datei vor? In Bloecken gelesen, ohne die Datei zu laden. */
    private static function containsAnyByte(string $file, string $bytes): bool {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1048576);
                if ($chunk === false) {
                    return false;
                }
                if (strpbrk($chunk, $bytes) !== false) {
                    return true;
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Kodierungen mit mehr als einem Byte je Zeichen, die sich nicht zeilenweise
     * nach fgets() konvertieren lassen (UTF-16/32, UCS-2/4).
     */
    private static function isWideEncoding(string $encoding): bool {
        return preg_match('/^(UTF-16|UTF-32|UCS-2|UCS-4)/i', $encoding) === 1;
    }

    /**
     * Liest die Zeilen einer Textdatei als Array zurück, konvertiert zu UTF-8.
     *
     * @param string $file           Pfad zur Datei.
     * @param bool $skipEmpty        Leere Zeilen überspringen (Standard: false).
     * @param int|null $maxLines     Begrenzung auf Anzahl Zeilen (Standard: null = alle).
     * @param int $startLine         Startzeile (Standard: 1).
     * @param string|null $sourceEncoding Explizites Quell-Encoding (z.B. 'CP850', 'CP437').
     *                               Wenn null, wird das Encoding automatisch erkannt.
     * @return string[] Array mit den Zeilen der Datei in UTF-8.
     * @throws FileNotFoundException
     */
    public static function readLinesAsArrayUtf8(string $file, bool $skipEmpty = false, ?int $maxLines = null, int $startLine = 1, ?string $sourceEncoding = null): array {
        return iterator_to_array(self::readLinesAsUtf8($file, $skipEmpty, $maxLines, $startLine, $sourceEncoding), false);
    }

    /**
     * Liest die letzten N Zeilen einer Datei (wie Unix 'tail').
     * Nutzt einen effizienten Algorithmus, der vom Ende der Datei rückwärts liest.
     *
     * @param string $file      Pfad zur Datei.
     * @param int $lines        Anzahl der Zeilen vom Ende (Standard: 10).
     * @param bool $skipEmpty   Leere Zeilen überspringen (Standard: false).
     * @return string[] Array mit den letzten Zeilen der Datei.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden oder lesbar ist.
     * @throws InvalidArgumentException Wenn $lines <= 0.
     */
    public static function tail(string $file, int $lines = 10, bool $skipEmpty = false): array {
        if ($lines <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Anzahl der Zeilen muss größer als 0 sein.");
        }

        $file = self::getRealPath($file);
        if (!self::isReadable($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
        }

        $fileSize = self::size($file);
        if ($fileSize === 0) {
            return self::logDebugAndReturn([], "Datei ist leer: $file");
        }

        $handle = fopen($file, 'rb');
        if ($handle === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Öffnen der Datei für tail: $file");
        }

        $result = [];
        $buffer = '';
        $chunkSize = 4096;
        $position = $fileSize;

        // Vom Ende der Datei rückwärts lesen
        while ($position > 0 && count($result) < $lines) {
            $readSize = min($chunkSize, $position);
            $position -= $readSize;

            fseek($handle, $position);
            $chunk = fread($handle, $readSize);

            if ($chunk === false) {
                break;
            }

            $buffer = $chunk . $buffer;

            // Zeilen extrahieren
            $bufferLines = explode("\n", $buffer);

            // Die erste Zeile könnte unvollständig sein, behalten für nächste Iteration
            $buffer = array_shift($bufferLines);

            // Zeilen in umgekehrter Reihenfolge durchgehen
            for ($i = count($bufferLines) - 1; $i >= 0; $i--) {
                $line = rtrim($bufferLines[$i], "\r");

                if ($skipEmpty && trim($line) === '') {
                    continue;
                }

                array_unshift($result, $line);

                if (count($result) >= $lines) {
                    break 2;
                }
            }
        }

        // Restlichen Buffer verarbeiten (erste Zeile der Datei)
        if (count($result) < $lines && $buffer !== '') {
            $line = rtrim($buffer, "\r");
            if (!$skipEmpty || trim($line) !== '') {
                array_unshift($result, $line);
            }
        }

        fclose($handle);

        // Auf gewünschte Anzahl begrenzen
        if (count($result) > $lines) {
            $result = array_slice($result, -$lines);
        }

        return self::logDebugAndReturn($result, "Tail: " . count($result) . " Zeilen gelesen aus $file");
    }

    /**
     * Liest die letzten N Zeilen einer Datei und konvertiert zu UTF-8.
     *
     * @param string $file      Pfad zur Datei.
     * @param int $lines        Anzahl der Zeilen vom Ende (Standard: 10).
     * @param bool $skipEmpty   Leere Zeilen überspringen (Standard: false).
     * @return string[] Array mit den letzten Zeilen der Datei in UTF-8.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden oder lesbar ist.
     * @throws InvalidArgumentException Wenn $lines <= 0.
     */
    public static function tailAsUtf8(string $file, int $lines = 10, bool $skipEmpty = false): array {
        $result = self::tail($file, $lines, $skipEmpty);

        // Encoding der Datei bestimmen
        $encoding = self::chardet($file);
        if ($encoding === false || $encoding === 'UTF-8' || $encoding === 'ASCII') {
            // Legacy-Bytes hinter der Stichprobe oder in einer gemischten Datei: der
            // Reparaturweg wie in readAsUtf8, entschieden an den Legacy-Bytes der
            // gelesenen Zeilen (die Datei kann ein grosses Log sein)
            $invalid = array_filter($result, static fn (string $line): bool => !mb_check_encoding($line, 'UTF-8'));
            if ($invalid === []) {
                return $result;
            }
            $legacy = StringHelper::legacyEncodingOfInvalidBytes(implode("\n", $invalid));

            return array_map(static fn (string $line): string => StringHelper::repairInvalidUtf8($line, $legacy), $result);
        }

        // Zeilen zu UTF-8 konvertieren - iconv fuer Kodierungen, die mbstring nicht
        // kennt (mb_convert_encoding warf fuer MacRoman einen ValueError)
        return array_map(static fn (string $line): string => StringHelper::convertToUtf8($line, $encoding), $result);
    }

    /**
     * Schreibt Daten in die angegebene Datei.
     *
     * Mit `$permissions` hat die Datei die Rechte, bevor ein Byte Inhalt darin
     * steht — ein nachträgliches chmod ließe z. B. einen Schlüssel kurz mit den
     * umask-Rechten (oft 0644) lesbar. `$atomic` schreibt in eine Temp-Datei im
     * Zielordner und benennt sie um: Leser sehen nie eine halb geschriebene Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @param string $data Die zu schreibenden Daten.
     * @param int|null $permissions Dateirechte (z. B. 0600); null = umask bzw. bestehende Rechte.
     * @param bool $lock Exklusive Sperre beim Schreiben (LOCK_EX).
     * @param bool $atomic Über Temp-Datei und rename schreiben.
     * @throws FileNotWrittenException Wenn die Datei nicht geschrieben werden kann.
     */
    public static function write(string $file, string $data, ?int $permissions = null, bool $lock = false, bool $atomic = false): void {
        self::validateNotReservedName($file);

        $file = self::getRealPath($file);
        if ($atomic) {
            self::writeAtomic($file, $data, $permissions);
        } else {
            if ($permissions !== null) {
                self::prepareWithPermissions($file, $permissions);
            }
            if (@file_put_contents($file, $data, $lock ? LOCK_EX : 0) === false) {
                self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Schreiben in die Datei: $file");
            }
        }
        self::forgetCaches($file);
        self::logDebug("Daten erfolgreich in Datei geschrieben: $file");
    }

    /**
     * Vergisst, was dieser Prozess über die Datei zu wissen glaubt - für
     * Schreibwege, die nicht über {@see write()} gehen.
     *
     * @internal
     */
    public static function forgetCaches(string $file): void {
        // Ältere PHP-Versionen (belegt: 8.2) leeren den Stat-Cache bei chmod
        // nicht — Folgeabfragen im selben Prozess sähen sonst die alten Rechte.
        clearstatcache(true, $file);
    }

    /**
     * Legt die Datei leer mit den Rechten an bzw. setzt sie vorab, damit der
     * Inhalt nie mit weiteren Rechten auf der Platte liegt.
     *
     * @throws FileNotWrittenException
     */
    private static function prepareWithPermissions(string $file, int $permissions): void {
        if (!is_file($file)) {
            $handle = self::openForOwner($file);
            if ($handle === false) {
                self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Anlegen der Datei: $file");
            }
            fclose($handle);
        }
        // `@`: Warnungen (z. B. chmod als Nicht-Eigentümer) würden in Frameworks zur
        // ErrorException, bevor die dokumentierte FileNotWrittenException greift.
        if (!@chmod($file, $permissions)) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Setzen von Rechten (0" . decoct($permissions) . ") für Datei: $file");
        }
    }

    /**
     * Legt eine Datei neu an, die von Anfang an nur dem Eigentümer offensteht. Ein chmod
     * danach käme zu spät: Wer sie dazwischen öffnet, liest den späteren Inhalt mit.
     * Unter Thread-PHP (ZTS) bleibt nur das chmod: Die umask gilt für alle Threads, zwei
     * gleichzeitige Wechsel ließen sie dauerhaft verstellt zurück.
     *
     * @return resource|false false, wenn es den Pfad schon gibt oder er nicht anlegbar ist.
     */
    private static function openForOwner(string $file): mixed {
        $umask = ZEND_THREAD_SAFE ? null : umask(0077);
        try {
            // 'x' legt exklusiv an: kein Überschreiben einer untergeschobenen Datei.
            return @fopen($file, 'x');
        } finally {
            if ($umask !== null) {
                umask($umask);
            }
        }
    }

    /**
     * @throws FileNotWrittenException
     */
    private static function writeAtomic(string $file, string $data, ?int $permissions): void {
        $temp = @tempnam(dirname($file), '.' . basename($file) . '.');
        if ($temp === false) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Temp-Datei für atomares Schreiben nicht anlegbar: $file");
        }

        try {
            // tempnam legt 0600 an; ohne Vorgabe erbt die Datei die bisherigen bzw. umask-Rechte.
            $mode = $permissions ?? (is_file($file) ? (fileperms($file) & 0777) : (0666 & ~umask()));
            if (!@chmod($temp, $mode)
                || @file_put_contents($temp, $data) === false
                || !@rename($temp, $file)) {
                self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim atomaren Schreiben in die Datei: $file");
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Legt eine neue, exklusiv erzeugte Temp-Datei an und liefert ihren Pfad.
     *
     * Anders als `tempnam()` sind Endung (manche Werkzeuge prüfen sie) und
     * Rechte (Standard 0600) wählbar; die Datei entsteht nie mit weiteren Rechten.
     * Aufräumen ist Sache des Aufrufers — {@see withTemp()} erledigt das selbst.
     *
     * @param string $content Anfangsinhalt.
     * @param string $prefix Namenspräfix.
     * @param string|null $extension Dateiendung ohne Punkt.
     * @param int $permissions Dateirechte (Standard: 0600).
     * @param string|null $directory Zielordner (Standard: sys_get_temp_dir()).
     * @return string Pfad der angelegten Datei.
     * @throws FileNotWrittenException Wenn die Datei nicht angelegt werden kann.
     */
    public static function createTemp(string $content = '', string $prefix = 'tmp', ?string $extension = null, int $permissions = 0600, ?string $directory = null): string {
        $directory = rtrim($directory ?? sys_get_temp_dir(), '/\\');
        $suffix = $extension !== null && $extension !== '' ? '.' . ltrim($extension, '.') : '';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = $directory . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8)) . $suffix;
            $handle = self::openForOwner($path);
            if ($handle === false) {
                continue;
            }

            $written = @chmod($path, $permissions) && @fwrite($handle, $content) === strlen($content);
            fclose($handle);
            if (!$written) {
                @unlink($path);
                self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Schreiben der Temp-Datei: $path");
            }

            return self::logDebugAndReturn($path, "Temp-Datei angelegt: $path");
        }

        self::logErrorAndThrow(FileNotWrittenException::class, "Temp-Datei in $directory nicht anlegbar");
    }

    /**
     * Legt eine Temp-Datei an, übergibt ihren Pfad an `$callback` und löscht sie
     * danach — auch wenn der Callback wirft.
     *
     * @template T
     * @param string $content Inhalt der Temp-Datei.
     * @param callable(string): T $callback Erhält den Pfad.
     * @param string $prefix Namenspräfix.
     * @param string|null $extension Dateiendung ohne Punkt.
     * @param string|null $directory Zielordner (Standard: sys_get_temp_dir()).
     * @return T Rückgabe des Callbacks.
     * @throws FileNotWrittenException Wenn die Datei nicht angelegt werden kann.
     */
    public static function withTemp(string $content, callable $callback, string $prefix = 'tmp', ?string $extension = null, ?string $directory = null): mixed {
        $path = self::createTemp($content, $prefix, $extension, 0600, $directory);
        try {
            return $callback($path);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Löscht die angegebene Datei. Ein symbolischer Link wird selbst entfernt,
     * sein Ziel bleibt unangetastet (wie {@see Folder::delete()}).
     *
     * @param string $file Der Pfad zur Datei.
     * @throws Exception Wenn die Datei nicht gelöscht werden kann.
     */
    public static function delete(string $file): void {
        // `@`: is_link warnt auf Pfaden außerhalb von open_basedir; die Prüfung übernimmt exists().
        if (@is_link($file)) {
            if (!unlink($file)) {
                self::logErrorAndThrow(Exception::class, "Fehler beim Entfernen des Links: $file");
            }
            self::logDebug("Link entfernt: $file");
            return;
        }

        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logNotice("Datei nicht gefunden, wird nicht gelöscht: $file");
            return;
        }
        if (!unlink($file)) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Löschen der Datei: $file");
        }
        self::logDebug("Datei gelöscht: $file");
    }

    /**
     * Löscht eine Datei, um die sich mehrere Prozesse bewerben: true nur für den,
     * der sie wirklich entfernt hat. Eine fehlende Datei ist kein Fehler und
     * hinterlässt keinen Protokolleintrag. Links werden selbst entfernt.
     *
     * @param string $file Der Pfad zur Datei.
     * @return bool True, wenn dieser Aufruf die Datei gelöscht hat.
     */
    public static function tryDelete(string $file): bool {
        return !self::isImpossiblePath($file) && @unlink($file);
    }

    /**
     * Gibt die Größe der Datei in Bytes zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @return int Die Größe der Datei in Bytes.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     */
    public static function size(string $file): int {
        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei existiert nicht: $file");
        }
        $size = filesize($file);
        if ($size === false) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Dateigröße konnte nicht ermittelt werden: $file");
        }
        return $size;
    }

    /**
     * Größe einer Datei, die ein anderer Prozess jederzeit wegnehmen darf: null
     * statt Ausnahme und ohne Protokolleintrag (siehe {@see tryRead()}).
     *
     * @param string $file Der Pfad zur Datei.
     * @return int|null Die Größe in Bytes oder null, wenn dort keine Datei liegt.
     */
    public static function trySize(string $file): ?int {
        $size = !self::isImpossiblePath($file) && @is_file($file) ? @filesize($file) : false;

        return $size === false ? null : $size;
    }

    /**
     * Überprüft, ob die Datei lesbar ist.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $logging Ob Protokollierung aktiviert ist (Standard: true).
     * @return bool True, wenn die Datei lesbar ist, andernfalls false.
     */
    public static function isReadable(string $file, bool $logging = true): bool {
        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logWarningIf($logging, "Datei existiert nicht: $file");
            return false;
        }
        if (!is_readable($file)) {
            self::logInfoIf($logging, "Datei ist nicht lesbar: $file");
            return false;
        }
        return true;
    }

    /**
     * Überprüft, ob die Datei beschreibbar ist.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $logging Ob Protokollierung aktiviert ist (Standard: true).
     * @return bool True, wenn die Datei beschreibbar ist, andernfalls false.
     */
    public static function isWritable(string $file, bool $logging = true): bool {
        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logWarningIf($logging, "Datei existiert nicht: $file");
            return false;
        }
        if (!is_writable($file)) {
            self::logInfoIf($logging, "Datei ist nicht beschreibbar: $file");
            return false;
        }
        return true;
    }

    /**
     * Überprüft, ob die Datei bereit ist, gelesen zu werden.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $logging Ob Protokollierung aktiviert ist (Standard: true).
     * @return bool True, wenn die Datei bereit ist, andernfalls false.
     */
    public static function isReady(string $file, bool $logging = true): bool {
        $file = self::getRealPath($file);
        if (!self::exists($file)) {
            self::logWarningIf($logging, "Datei existiert nicht: $file");
            return false;
        }
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return self::logDebugAndReturn(false, "Datei ist noch nicht bereit zum Lesen: $file");
        }
        fclose($handle);
        return true;
    }

    /**
     * Wartet, bis die Datei bereit ist.
     *
     * @param string $file Der Pfad zur Datei.
     * @param int $timeout Die maximale Wartezeit in Sekunden (Standard: 30).
     * @return bool True, wenn die Datei bereit ist, andernfalls false.
     */
    public static function wait4Ready(string $file, int $timeout = 30): bool {
        $file = self::getRealPath($file);
        $start = time();
        while (!self::isReady($file, false)) {
            if (!self::exists($file)) {
                return self::logWarningAndReturn(false, "Datei existiert nicht mehr während Wartezeit: $file");
            }
            if (time() - $start >= $timeout) {
                return self::logErrorAndReturn(false, "Timeout beim Warten auf Datei: $file");
            }
            sleep(1);
        }
        return self::logDebugAndReturn(true, "Datei ist bereit: $file");
    }

    /**
     * Kopiert eine Datei in einen anderen Ordner.
     *
     * @param string $sourceFile Der Pfad zur Quelldatei.
     * @param string $destinationFile Der Zielpfad.
     * @param bool $overwrite Ob die Zieldatei überschrieben werden soll (Standard: true).
     * @throws FileNotFoundException Wenn die Quelldatei nicht gefunden wird.
     * @throws FileNotWrittenException Wenn die Datei nicht kopiert werden kann.
     */
    public static function copy(string $sourceFile, string $destinationFile, bool $overwrite = true): void {
        $sourceFile = self::getRealPath($sourceFile);
        $destinationFile = self::getRealPath($destinationFile);

        self::validateNotReservedName($destinationFile);

        if (!self::exists($sourceFile)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Quelldatei existiert nicht: $sourceFile");
        }

        if (self::exists($destinationFile) && !$overwrite) {
            self::logWarning("Zieldatei existiert und wird nicht überschrieben: $destinationFile");
            return;
        }

        if (!@copy($sourceFile, $destinationFile)) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Kopieren von $sourceFile nach $destinationFile");
        }

        self::logInfo("Datei erfolgreich kopiert: $sourceFile -> $destinationFile");
    }

    /**
     * Verschiebt eine Datei in einen anderen Ordner.
     *
     * @param string $sourceFile Der Pfad zur Quelldatei.
     * @param string $destinationFolder Der Zielordner.
     * @param string|null $destinationFileName Der Name der Zieldatei (optional).
     * @param bool $overwrite Ob die Zieldatei überschrieben werden soll (Standard: true).
     * @throws FileNotFoundException Wenn die Quelldatei nicht gefunden wird.
     * @throws FolderNotFoundException Wenn das Zielverzeichnis nicht gefunden wird.
     * @throws FileNotWrittenException Wenn die Datei nicht verschoben werden kann.
     */
    public static function move(string $sourceFile, string $destinationFolder, ?string $destinationFileName = null, bool $overwrite = true): void {
        $sourceFile = self::getRealPath($sourceFile);
        $destinationFolder = Folder::getRealPath($destinationFolder);
        $destinationFile = $destinationFolder . DIRECTORY_SEPARATOR . ($destinationFileName ?? basename($sourceFile));

        self::validateNotReservedName($destinationFolder);
        self::validateNotReservedName($destinationFile);

        if (!self::exists($sourceFile)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Quelldatei existiert nicht: $sourceFile");
        }

        if (!Folder::exists($destinationFolder)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Zielverzeichnis existiert nicht: $destinationFolder");
        }

        if (self::exists($destinationFile) && !$overwrite) {
            self::logWarning("Zieldatei existiert bereits und wird nicht überschrieben: $destinationFile");
            return;
        } elseif (self::exists($destinationFile) && $overwrite) {
            self::logWarning("Zieldatei existiert bereits und wird versucht zu überschreiben: $destinationFile");
        }

        if (!@rename($sourceFile, $destinationFile)) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Verschieben von $sourceFile nach $destinationFile");
        }

        self::logDebug("Datei verschoben: $sourceFile -> $destinationFile");
    }

    /**
     * Benennt eine Datei um.
     *
     * @param string $oldName Der alte Name der Datei.
     * @param string $newName Der neue Name der Datei.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     * @throws FileExistsException Wenn die Zieldatei bereits existiert.
     * @throws FileNotWrittenException Wenn die Datei nicht umbenannt werden kann.
     */
    public static function rename(string $oldName, string $newName): void {
        $oldName = self::getRealPath($oldName);
        $newName = self::getRealPath($newName);

        self::validateNotReservedName($newName);

        if (!self::exists($oldName)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei zum Umbenennen nicht gefunden: $oldName");
        }

        if (self::exists($newName)) {
            self::logErrorAndThrow(FileExistsException::class, "Zieldatei existiert bereits: $newName");
        }

        if ($newName === basename($newName)) {
            $newName = dirname($oldName) . DIRECTORY_SEPARATOR . $newName;
        }

        if (!rename($oldName, $newName)) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Umbenennen von $oldName nach $newName");
        }

        self::logDebug("Datei umbenannt von $oldName zu $newName");
    }

    /**
     * Benennt eine Datei um, um die sich mehrere Prozesse bewerben: true nur für
     * den, der sie bekommen hat. Der Wechsel ist innerhalb eines Dateisystems
     * unteilbar, ein vorhandenes Ziel wird wie bei rename(2) ersetzt. Ein
     * verlorener Wettlauf ist kein Fehler und hinterlässt keinen Protokolleintrag.
     * Links werden selbst umbenannt, Verzeichnisse mitsamt Inhalt. Anders als
     * {@see rename()} braucht das Ziel den vollen Pfad.
     *
     * @param string $oldPath Der bisherige Pfad.
     * @param string $newPath Der neue Pfad.
     * @return bool True, wenn dieser Aufruf die Datei umbenannt hat.
     */
    public static function tryRename(string $oldPath, string $newPath): bool {
        return !self::isImpossiblePath($oldPath) && !self::isImpossiblePath($newPath) && @rename($oldPath, $newPath);
    }

    /**
     * Erstellt eine Datei mit dem angegebenen Inhalt und den Berechtigungen. Die Rechte
     * stehen, bevor Inhalt darin steht; scheitert ein Schritt, bleibt keine Datei zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @param int $permissions Die Berechtigungen für die Datei (Standard: 0644).
     * @param string $content Der Inhalt der Datei (Standard: leer).
     * @throws FileExistsException Wenn die Datei bereits existiert.
     * @throws FileNotWrittenException Wenn die Datei nicht geschrieben werden kann.
     * @throws Exception Wenn ein Fehler beim Setzen der Berechtigungen auftritt.
     */
    public static function create(string $file, int $permissions = 0644, string $content = ''): void {
        self::validateNotReservedName($file);

        if (self::exists($file)) {
            self::logErrorAndThrow(FileExistsException::class, "Datei existiert bereits: $file");
        }

        $handle = self::openForOwner($file);
        if ($handle === false) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Erstellen der Datei: $file");
        }

        $permitted = @chmod($file, $permissions);
        $written = $permitted && @fwrite($handle, $content) === strlen($content);
        fclose($handle);
        if (!$written) {
            @unlink($file);
            if (!$permitted) {
                self::logErrorAndThrow(Exception::class, "Fehler beim Setzen von Rechten (0" . decoct($permissions) . ") für Datei: $file");
            }
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Erstellen der Datei: $file");
        }

        self::logInfo("Datei erstellt: $file mit Rechten 0" . decoct($permissions));
    }

    /**
     * Überprüft, ob der angegebene Pfad ein absoluter Pfad ist.
     *
     * @param string $path Der zu überprüfende Pfad.
     * @return bool True, wenn der Pfad absolut ist, andernfalls false.
     */
    public static function isAbsolutePath(string $path): bool {
        if (DIRECTORY_SEPARATOR === '/' && str_starts_with($path, '/')) {
            return true;
        }

        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^[a-zA-Z]:\\\\/', $path)) {
            return true;
        }

        if (DIRECTORY_SEPARATOR === '\\' && str_starts_with($path, '\\\\')) {
            return true;
        }

        return false;
    }

    /**
     * Überprüft, ob die Datei ein bestimmtes Schlüsselwort bzw. eine Liste von Schlüsselwörtern enthält.
     *
     * @param string $file Der Pfad zur Datei.
     * @param array<string>|string $keywords Die Schlüsselwörter, nach denen gesucht werden soll.
     * @param string|null $matchingLine Die Zeile, die das Schlüsselwort enthält (optional).
     * @param SearchMode $mode Der Suchmodus (Standard: CONTAINS).
     * @param bool $caseSensitive Ob die Suche Groß-/Kleinschreibung beachten soll (Standard: false).
     * @return bool True, wenn das Schlüsselwort gefunden wurde, andernfalls false.
     */
    public static function containsKeyword(string $file, array|string $keywords, ?string &$matchingLine = null, SearchMode $mode = SearchMode::CONTAINS, bool $caseSensitive = false): bool {
        if (!self::isReadable($file)) {
            return self::logErrorAndReturn(false, "Datei nicht lesbar oder nicht vorhanden: $file");
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            return self::logErrorAndReturn(false, "Fehler beim Öffnen der Datei: $file");
        }

        $keywordsString = is_array($keywords) ? implode(', ', $keywords) : $keywords;

        while (($line = fgets($handle)) !== false) {
            if (StringHelper::containsKeyword($line, $keywords, $mode, $caseSensitive)) {
                $matchingLine = trim($line);
                fclose($handle);
                return self::logDebugAndReturn(true, "Schlüsselwörter [$keywordsString] in Datei gefunden: $matchingLine");
            }
        }

        fclose($handle);
        return self::logDebugAndReturn(false, "Keine Übereinstimmung in Datei: $file");
    }

    /**
     * Ermittelt die Anzahl der Textzeilen in einer Datei. Ein Zeilenumbruch beendet eine
     * Zeile und beginnt keine neue: "a\nb\n" hat zwei Zeilen, eine leere Datei keine.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $skipEmpty Leere Zeilen nicht mitzählen (Standard: false).
     * @return int Die Anzahl der Zeilen.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     */
    public static function lineCount(string $file, bool $skipEmpty = false): int {
        $file = self::getRealPath($file);
        if (!self::isReadable($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
        }

        $lines = 0;
        $handle = fopen($file, "r");
        if ($handle === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Öffnen der Datei für Zeilenzählung: $file");
        }

        while (($line = fgets($handle)) !== false) {
            if ($skipEmpty && trim($line) === '') {
                continue;
            }
            $lines++;
        }
        fclose($handle);
        return self::logDebugAndReturn($lines, "Anzahl der Zeilen in $file: $lines");
    }

    /**
     * Ermittelt die Anzahl der Zeichen (Bytes) in einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @return int Die Anzahl der Zeichen (Bytes).
     * @throws FileNotFoundException Wenn die Datei nicht gefunden wird.
     */
    public static function charCount(string $file, string $encoding = "UTF-8"): int {
        $file = self::getRealPath($file);
        if (!self::isReadable($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht lesbar: $file");
        }

        $content = file_get_contents($file);
        if ($content === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Lesen der Datei zur Zeichenzählung: $file");
        }

        $length = mb_strlen($content, $encoding);
        return self::logDebugAndReturn($length, "Anzahl der Zeichen in $file: $length");
    }

    /**
     * Gibt die Dateierweiterung zurück.
     */
    public static function extension(string $file): string {
        return pathinfo($file, PATHINFO_EXTENSION);
    }

    /**
     * Gibt den Dateinamen zurück.
     */
    public static function filename(string $file, bool $withExtension = true): string {
        return $withExtension ? basename($file) : pathinfo($file, PATHINFO_FILENAME);
    }

    /**
     * Gibt das Verzeichnis der Datei zurück.
     */
    public static function directory(string $file): string {
        return dirname($file);
    }

    /**
     * Überprüft, ob die Datei eine bestimmte Erweiterung hat.
     *
     * @param array<string>|string $extensions  Endung(en), optional mit führendem Punkt
     */
    public static function isExtension(string $file, array|string $extensions, bool $caseSensitive = false): bool {
        // aktuelle Endung der Datei ermitteln
        $fileExt = ltrim(self::extension($file), '.');

        // Eingaben normalisieren -> Punkt vorne entfernen
        if (is_array($extensions)) {
            $extensions = array_map(fn ($ext) => ltrim($ext, '.'), $extensions);
        } else {
            $extensions = ltrim($extensions, '.');
        }

        if (!$caseSensitive) {
            $fileExt = strtolower($fileExt);
            $extensions = is_array($extensions) ? array_map('strtolower', $extensions) : strtolower($extensions);
        }

        if (is_array($extensions)) {
            return in_array($fileExt, $extensions, true);
        }
        return $fileExt === $extensions;
    }

    /**
     * Ändert die Dateierweiterung.
     */
    public static function changeExtension(string $file, string $newExtension): string {
        $dir = self::directory($file);
        $filename = self::filename($file, false);
        return $dir . DIRECTORY_SEPARATOR . $filename . '.' . ltrim($newExtension, '.');
    }

    /**
     * Fügt einen Anhang an den Dateinamen an.
     */
    public static function appendToFilename(string $file, string $appendix): string {
        $dir = self::directory($file);
        $filename = self::filename($file, false);
        $extension = self::extension($file);
        return $dir . DIRECTORY_SEPARATOR . $filename . $appendix . ($extension ? '.' . $extension : '');
    }

    /**
     * Fügt einen Präfix an den Dateinamen an.
     */
    public static function prependToFilename(string $file, string $prefix): string {
        $dir = self::directory($file);
        $filename = self::filename($file, false);
        $extension = self::extension($file);
        return $dir . DIRECTORY_SEPARATOR . $prefix . $filename . ($extension ? '.' . $extension : '');
    }

    /**
     * Überprüft, ob die Datei einen bestimmten MIME-Typ hat.
     *
     * @param array<string>|string $mimeTypes
     */
    public static function isMimeType(string $file, array|string $mimeTypes, bool $caseSensitive = false): bool {
        $fileMimeType = self::mimeType($file);
        if ($fileMimeType === false) {
            return false;
        }
        if (!$caseSensitive) {
            $fileMimeType = strtolower($fileMimeType);
            $mimeTypes = is_array($mimeTypes) ? array_map('strtolower', $mimeTypes) : strtolower($mimeTypes);
        }
        if (is_array($mimeTypes)) {
            return in_array($fileMimeType, $mimeTypes, true);
        }
        return $fileMimeType === $mimeTypes;
    }

    /**
     * MIME-Typ -> übliche Endung. Je Endung steht der kanonische MIME-Typ zuerst;
     * {@see mimeTypeForExtension()} liest die Tabelle rückwärts.
     *
     * @var array<string, string>
     */
    private const EXTENSION_BY_MIME = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/tiff' => 'tif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/bmp' => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/svg+xml' => 'svg',
        'image/heic' => 'heic',
        'image/heic-sequence' => 'heic',
        'image/heif' => 'heif',
        'image/heif-sequence' => 'heif',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'application/xml' => 'xml',
        'text/xml' => 'xml',
        'application/x-xml' => 'xml',
        'text/csv' => 'csv',
        'application/csv' => 'csv',
        'text/plain' => 'txt',
        'text/html' => 'html',
        'application/xhtml+xml' => 'html',
        'text/css' => 'css',
        'text/markdown' => 'md',
        'text/x-markdown' => 'md',
        'text/calendar' => 'ics',
        'text/vcard' => 'vcf',
        'text/x-vcard' => 'vcf',
        'text/yaml' => 'yaml',
        'application/yaml' => 'yaml',
        'application/x-yaml' => 'yaml',
        'application/json' => 'json',
        'application/ld+json' => 'jsonld',
        'application/javascript' => 'js',
        'text/javascript' => 'js',
        'application/sql' => 'sql',
        'application/zip' => 'zip',
        'application/x-zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/gzip' => 'gz',
        'application/x-gzip' => 'gz',
        'application/x-tar' => 'tar',
        'application/x-7z-compressed' => '7z',
        'application/vnd.rar' => 'rar',
        'application/x-rar' => 'rar',
        'application/x-rar-compressed' => 'rar',
        'application/x-bzip2' => 'bz2',
        'application/x-xz' => 'xz',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-excel.sheet.macroenabled.12' => 'xlsm',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-word.document.macroenabled.12' => 'docm',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.ms-powerpoint.presentation.macroenabled.12' => 'pptm',
        'application/vnd.ms-excel' => 'xls',
        'application/msword' => 'doc',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
        'application/vnd.oasis.opendocument.graphics' => 'odg',
        'application/rtf' => 'rtf',
        'text/rtf' => 'rtf',
        'application/epub+zip' => 'epub',
        'message/rfc822' => 'eml',
        'application/vnd.ms-outlook' => 'msg',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
        'audio/vnd.wave' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/flac' => 'flac',
        'audio/x-flac' => 'flac',
        'audio/aac' => 'aac',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/opus' => 'opus',
        'video/mp4' => 'mp4',
        'video/mpeg' => 'mpeg',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'video/x-msvideo' => 'avi',
        'video/x-matroska' => 'mkv',
        'font/woff' => 'woff',
        'application/font-woff' => 'woff',
        'font/woff2' => 'woff2',
        'font/ttf' => 'ttf',
        'application/x-font-ttf' => 'ttf',
        'font/otf' => 'otf',
        'application/x-font-opentype' => 'otf',
    ];

    /**
     * Liefert die übliche Dateiendung (ohne Punkt) zu einem MIME-Typ.
     *
     * Umkehrhelfer zu {@see mimeType()}: nützlich, wenn Inhalte ohne Dateinamen
     * vorliegen (z.B. HTTP-Downloads mit Content-Type) und ein Dateiname erzeugt
     * werden soll. MIME-Parameter (z.B. "; charset=utf-8") werden ignoriert,
     * Groß-/Kleinschreibung spielt keine Rolle. Bei MIME-Typen mit mehreren
     * gebräuchlichen Endungen wird die üblichste gewählt (z.B. image/jpeg -> jpg).
     *
     * @param string $mimeType Der MIME-Typ (z.B. "application/pdf" oder "text/csv; charset=utf-8").
     * @return string|null Die Dateiendung ohne Punkt oder null bei unbekanntem MIME-Typ.
     */
    public static function extensionForMimeType(string $mimeType): ?string {
        $normalized = strtolower(trim(explode(';', $mimeType, 2)[0]));

        return self::EXTENSION_BY_MIME[$normalized] ?? null;
    }

    /**
     * Liefert den kanonischen MIME-Typ zu einer Dateiendung — Umkehrung von
     * {@see extensionForMimeType()} aus derselben Tabelle. Übliche Nebenformen
     * (jpeg, tiff, htm, yml) werden erkannt; ein führender Punkt ist erlaubt.
     *
     * @param string $extension Die Dateiendung (z. B. "pdf", ".JPEG").
     * @return string|null Der MIME-Typ oder null bei unbekannter Endung.
     */
    public static function mimeTypeForExtension(string $extension): ?string {
        $extension = strtolower(ltrim(trim($extension), '.'));
        $extension = match ($extension) {
            'jpeg', 'jpe' => 'jpg',
            'tiff' => 'tif',
            'htm' => 'html',
            'yml' => 'yaml',
            default => $extension,
        };

        $mime = array_search($extension, self::EXTENSION_BY_MIME, true);

        return $mime === false ? null : $mime;
    }

    /**
     * Prüft ob der Dateiname ein Windows-reservierter Gerätename ist.
     * Diese Namen existieren unter Windows "virtuell" und file_exists() gibt fälschlicherweise true zurück.
     * Diese Prüfung ist auch auf Linux für Samba-Kompatibilität relevant.
     *
     * @param string $file Der Pfad zur Datei.
     * @return bool True wenn es ein reservierter Name ist.
     */
    public static function isWindowsReservedName(string $file): bool {
        $basename = pathinfo($file, PATHINFO_FILENAME);
        return in_array(strtoupper($basename), self::WINDOWS_RESERVED_NAMES, true);
    }

    /**
     * Ob der Pfad auf diesem System ein Gerät statt einer Datei meint. Nur Windows deutet
     * `aux.pdf` so; anderswo sind solche Dateien gewöhnliche Dateien und müssen zu sehen,
     * zu lesen und zu löschen sein. Angelegt werden sie nirgends ({@see validateNotReservedName()}).
     *
     * @internal
     */
    public static function isDeviceName(string $path): bool {
        return Platform::isWindows() && self::isWindowsReservedName($path);
    }

    /**
     * Bereinigt einen Dateinamen für sichere Verwendung im Dateisystem.
     * Entfernt Pfade und ungültige Zeichen. Ersetzt Sonderzeichen durch Unterstriche.
     *
     * @param string $filename Der zu bereinigende Dateiname (kann Pfad und Extension enthalten).
     * @param bool $keepExtension True um die originale Dateierweiterung beizubehalten (Standard: false).
     * @param int $maxLength Maximale Länge des bereinigten Namens (Standard: 255, ohne Extension).
     * @return string Bereinigter Dateiname, leer wenn nichts übrig bleibt.
     */
    public static function sanitizeFilename(string $filename, bool $keepExtension = false, int $maxLength = 255): string {
        if (empty($filename)) {
            return '';
        }

        $base = basename($filename);
        $name = pathinfo($base, PATHINFO_FILENAME);
        $ext = pathinfo($base, PATHINFO_EXTENSION);

        // Nur alphanumerisch, Bindestrich, Unterstrich und Punkt erlauben
        $name = preg_replace('/[^a-zA-Z0-9\-_.]/', '_', $name) ?? $name;

        // Mehrfache Unterstriche/Bindestriche zusammenfassen
        $name = preg_replace('/[_\-]{2,}/', '_', $name) ?? $name;

        // Trim und Längenbegrenzung
        $name = substr(trim($name, '_-.'), 0, $maxLength);

        // Windows-reservierte Namen abfangen
        if (self::isWindowsReservedName($name)) {
            $name = '_' . $name;
        }

        if ($keepExtension && !empty($ext)) {
            // Extension ebenfalls bereinigen (nur alphanumerisch)
            $ext = preg_replace('/[^a-zA-Z0-9]/', '', $ext);
            return !empty($name) ? $name . '.' . $ext : '';
        }

        return $name;
    }

    /**
     * Bereinigt einen Dateinamen für Anzeige und Ablage-Metadaten, ohne ihn nach
     * ASCII zu wandeln (anders als {@see sanitizeFilename()}): „Übersicht März.pdf"
     * bleibt lesbar. Entfernt wird nur, was einen Pfad oder Steuerbefehl bilden
     * könnte — Pfadanteile fallen weg, Steuerzeichen (C0, DEL, C1) sowie Zeilen-
     * und Absatztrenner (U+2028/U+2029) werden zu `_`.
     *
     * Unsichtbare Formatzeichen (Unicode-Kategorie Cf) entfallen ganz:
     * Richtungssteuerung (U+202A–U+202E, U+2066–U+2069, U+200E/U+200F,
     * U+061C), Nullbreiten-Zeichen (U+200B–U+200D, U+2060), BOM, weiches
     * Trennzeichen. Sonst erschiene „Rechnung\u{202E}fdp.exe" als
     * „Rechnungexe.pdf" (bis 2.17.0 durchgelassen).
     *
     * Nicht für Dateisystempfade gedacht, deren Namen der Nutzer bestimmt: dort
     * gehört ein generierter Name hin, der Anzeigename in die Metadaten.
     *
     * @param string $name Der ursprüngliche Name (auch mit Pfad).
     * @param int $maxLength Maximale Länge in Zeichen (Standard: 255).
     * @param string $fallback Ersatz, wenn nichts übrig bleibt.
     * @return string Der bereinigte Name.
     */
    public static function sanitizeDisplayName(string $name, int $maxLength = 255, string $fallback = 'file'): string {
        $name = mb_scrub($name, 'UTF-8');
        // Unsichtbare Formatzeichen zuerst: sie dürfen weder die Anzeige umkehren
        // noch einen Namen aus „." und „.." oder einen leeren Namen verdecken.
        $name = preg_replace('/\p{Cf}/u', '', $name) ?? '';
        // Letzter Pfadanteil — basename() hinge von der Locale ab.
        $parts = preg_split('#[/\\\\]#u', $name) ?: [$name];
        $name = (string) end($parts);
        $name = preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}]/u', '_', $name) ?? '';
        $name = mb_substr($name, 0, max(1, $maxLength));

        return $name === '' || $name === '.' || $name === '..' ? $fallback : $name;
    }

    /**
     * Liest die ersten N Zeilen einer Datei (wie Unix 'head').
     *
     * @param string $file      Pfad zur Datei.
     * @param int $lines        Anzahl der Zeilen vom Anfang (Standard: 10).
     * @param bool $skipEmpty   Leere Zeilen überspringen (Standard: false).
     * @return string[] Array mit den ersten Zeilen der Datei.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden oder lesbar ist.
     * @throws InvalidArgumentException Wenn $lines <= 0.
     */
    public static function head(string $file, int $lines = 10, bool $skipEmpty = false): array {
        if ($lines <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Anzahl der Zeilen muss größer als 0 sein.");
        }

        return self::readLinesAsArray($file, $skipEmpty, $lines, 1);
    }

    /**
     * Liest die ersten N Zeilen einer Datei und konvertiert zu UTF-8.
     *
     * @param string $file      Pfad zur Datei.
     * @param int $lines        Anzahl der Zeilen vom Anfang (Standard: 10).
     * @param bool $skipEmpty   Leere Zeilen überspringen (Standard: false).
     * @return string[] Array mit den ersten Zeilen der Datei in UTF-8.
     * @throws FileNotFoundException Wenn die Datei nicht gefunden oder lesbar ist.
     * @throws InvalidArgumentException Wenn $lines <= 0.
     */
    public static function headAsUtf8(string $file, int $lines = 10, bool $skipEmpty = false): array {
        if ($lines <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Anzahl der Zeilen muss größer als 0 sein.");
        }

        return self::readLinesAsArrayUtf8($file, $skipEmpty, $lines, 1);
    }

    /**
     * Hängt Daten an das Ende einer Datei an.
     *
     * @param string $file Der Pfad zur Datei.
     * @param string $data Die anzuhängenden Daten.
     * @param bool $newline Zeilenumbruch vor den Daten einfügen (Standard: false).
     * @param bool $lock Datei beim Schreiben sperren, wenn mehrere Prozesse anhängen (Standard: false).
     * @throws FileNotWrittenException Wenn die Datei nicht geschrieben werden kann.
     */
    public static function append(string $file, string $data, bool $newline = false, bool $lock = false): void {
        self::validateNotReservedName($file);

        $file = self::getRealPath($file);
        $content = $newline && self::exists($file) && self::size($file) > 0 ? PHP_EOL . $data : $data;

        if (file_put_contents($file, $content, $lock ? FILE_APPEND | LOCK_EX : FILE_APPEND) === false) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Anhängen an die Datei: $file");
        }
        self::logDebug("Daten erfolgreich an Datei angehängt: $file");
    }

    /**
     * Fügt Daten am Anfang einer Datei ein.
     *
     * @param string $file Der Pfad zur Datei.
     * @param string $data Die einzufügenden Daten.
     * @param bool $newline Zeilenumbruch nach den Daten einfügen (Standard: false).
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     * @throws FileNotWrittenException Wenn die Datei nicht geschrieben werden kann.
     */
    public static function prepend(string $file, string $data, bool $newline = false): void {
        self::validateNotReservedName($file);

        $file = self::getRealPath($file);
        $existingContent = self::exists($file) ? self::read($file) : '';
        $content = $newline ? $data . PHP_EOL . $existingContent : $data . $existingContent;

        if (file_put_contents($file, $content) === false) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Voranstellen an die Datei: $file");
        }
        self::logDebug("Daten erfolgreich am Anfang der Datei eingefügt: $file");
    }

    /**
     * Erstellt eine leere Datei oder aktualisiert den Zeitstempel (wie Unix 'touch').
     *
     * @param string $file Der Pfad zur Datei.
     * @param int|null $time Optionaler Unix-Timestamp für die Modifikationszeit.
     * @param int|null $atime Optionaler Unix-Timestamp für die Zugriffszeit.
     * @throws FileNotWrittenException Wenn die Datei nicht erstellt/aktualisiert werden kann.
     */
    public static function touch(string $file, ?int $time = null, ?int $atime = null): void {
        self::validateNotReservedName($file);

        $file = self::getRealPath($file);
        $time = $time ?? time();
        $atime = $atime ?? $time;

        if (!touch($file, $time, $atime)) {
            self::logErrorAndThrow(FileNotWrittenException::class, "Fehler beim Touch der Datei: $file");
        }
        self::logDebug("Touch erfolgreich: $file");
    }

    /**
     * Gibt den Zeitpunkt der letzten Modifikation zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @return int Unix-Timestamp der letzten Modifikation.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function modifiedTime(string $file): int {
        $file = self::resolveFile($file);
        $time = filemtime($file);
        if ($time === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen der Modifikationszeit: $file");
        }
        return $time;
    }

    /**
     * Zeitpunkt der letzten Modifikation einer Datei, die ein anderer Prozess
     * jederzeit wegnehmen darf: null statt Ausnahme und ohne Protokolleintrag
     * (siehe {@see tryRead()}).
     *
     * @param string $file Der Pfad zur Datei.
     * @return int|null Unix-Timestamp oder null, wenn die Datei fehlt.
     */
    public static function tryModifiedTime(string $file): ?int {
        $time = self::isImpossiblePath($file) ? false : @filemtime($file);

        return $time === false ? null : $time;
    }

    /**
     * Gibt den Erstellungszeitpunkt zurück (plattformabhängig).
     * Hinweis: Auf Unix-Systemen wird oft die ctime (inode change time) zurückgegeben.
     *
     * @param string $file Der Pfad zur Datei.
     * @return int Unix-Timestamp der Erstellung.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function createdTime(string $file): int {
        $file = self::resolveFile($file);
        $time = filectime($file);
        if ($time === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen der Erstellungszeit: $file");
        }
        return $time;
    }

    /**
     * Gibt den Zeitpunkt des letzten Zugriffs zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @return int Unix-Timestamp des letzten Zugriffs.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function accessTime(string $file): int {
        $file = self::resolveFile($file);
        $time = fileatime($file);
        if ($time === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen der Zugriffszeit: $file");
        }
        return $time;
    }

    /**
     * Gibt die Berechtigungen einer Datei zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $octal Als Oktalzahl zurückgeben (Standard: true), sonst als Integer.
     * @return string|int Berechtigungen als Oktalstring (z.B. '0644') oder Integer.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function permissions(string $file, bool $octal = true): string|int {
        $file = self::resolveFile($file);

        $perms = fileperms($file);
        if ($perms === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen der Berechtigungen: $file");
        }

        // Nur die letzten 4 Oktalziffern (Berechtigungen ohne Dateityp)
        $perms = $perms & 0777;

        return $octal ? sprintf('%04o', $perms) : $perms;
    }

    /**
     * Ob der Pfad dem Benutzer dieses Prozesses gehört und kein Link ist. Für Dateien und
     * Verzeichnisse mit vorhersagbarem Namen im gemeinsamen Temp-Ordner: Dort kann auch ein
     * anderer Benutzer etwas ablegen. Unter Windows, das keine Unix-Rechte kennt, wird nur
     * auf Links geprüft.
     *
     * @param string $path Datei oder Verzeichnis.
     * @param bool $exclusive Zusätzlich verlangen, dass Gruppe und andere keine Rechte haben (Standard: false).
     */
    public static function isOwnedByProcess(string $path, bool $exclusive = false): bool {
        if (self::isImpossiblePath($path)) {
            return false;
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) === 0120000) {
            return false;
        }

        return Platform::isWindows()
            || ($stat['uid'] === self::processUserId() && (!$exclusive || ($stat['mode'] & 0077) === 0));
    }

    /**
     * Effektive Benutzerkennung; ohne ext-posix die einer selbst angelegten Datei
     * (getmyuid() nennt den Eigentümer des Skripts, nicht den des Prozesses).
     */
    private static function processUserId(): ?int {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        $handle = @tmpfile();
        $stat = $handle === false ? false : fstat($handle);

        return $stat === false ? null : $stat['uid'];
    }

    /**
     * Gibt den Eigentümer einer Datei zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $asName Als Benutzername zurückgeben (Standard: true), sonst als UID.
     * @return string|int Benutzername oder UID.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function owner(string $file, bool $asName = true): string|int {
        $file = self::resolveFile($file);

        $uid = fileowner($file);
        if ($uid === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen des Eigentümers: $file");
        }

        if (!$asName) {
            return $uid;
        }

        // posix_getpwuid nur auf Unix verfügbar
        if (function_exists('posix_getpwuid')) {
            $info = posix_getpwuid($uid);
            if ($info !== false) {
                return $info['name'];
            }
        }

        return $uid;
    }

    /**
     * Gibt die Gruppe einer Datei zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @param bool $asName Als Gruppenname zurückgeben (Standard: true), sonst als GID.
     * @return string|int Gruppenname oder GID.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function group(string $file, bool $asName = true): string|int {
        $file = self::resolveFile($file);

        $gid = filegroup($file);
        if ($gid === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Abrufen der Gruppe: $file");
        }

        if (!$asName) {
            return $gid;
        }

        // posix_getgrgid nur auf Unix verfügbar
        if (function_exists('posix_getgrgid')) {
            $info = posix_getgrgid($gid);
            if ($info !== false) {
                return $info['name'];
            }
        }

        return $gid;
    }

    /**
     * Berechnet den Hash einer Datei.
     *
     * @param string $file Der Pfad zur Datei.
     * @param HashAlgorithm|string $algorithm Hash-Algorithmus (Standard: SHA-256); Strings weiter erlaubt ('md5', 'sha1', …).
     * @return string Der berechnete Hash.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     * @throws InvalidArgumentException Wenn der Algorithmus ungültig ist.
     */
    public static function hash(string $file, HashAlgorithm|string $algorithm = HashAlgorithm::SHA256): string {
        $file = self::resolveFile($file);
        $algorithm = $algorithm instanceof HashAlgorithm ? $algorithm->value : $algorithm;

        if (!in_array($algorithm, hash_algos(), true)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Ungültiger Hash-Algorithmus: $algorithm");
        }

        $hash = hash_file($algorithm, $file);
        if ($hash === false) {
            self::logErrorAndThrow(FileNotFoundException::class, "Fehler beim Berechnen des Hash für: $file");
        }

        return self::logDebugAndReturn($hash, "Hash ($algorithm) berechnet für: $file");
    }

    /**
     * Vergleicht zwei Dateien auf Gleichheit.
     *
     * @param string $file1 Pfad zur ersten Datei.
     * @param string $file2 Pfad zur zweiten Datei.
     * @param bool $byHash Vergleich per Hash (Standard: true) oder byte-für-byte (false).
     * @param HashAlgorithm|string $algorithm Hash-Algorithmus für Hash-Vergleich (Standard: SHA-256).
     * @return bool True wenn die Dateien identisch sind.
     * @throws FileNotFoundException Wenn eine der Dateien nicht existiert.
     */
    public static function compare(string $file1, string $file2, bool $byHash = true, HashAlgorithm|string $algorithm = HashAlgorithm::SHA256): bool {
        $file1 = self::resolveFile($file1);
        $file2 = self::resolveFile($file2);

        // Schneller Größenvergleich zuerst
        if (self::size($file1) !== self::size($file2)) {
            return false;
        }

        if ($byHash) {
            return self::hash($file1, $algorithm) === self::hash($file2, $algorithm);
        }

        // Byte-für-byte Vergleich
        $handle1 = fopen($file1, 'rb');
        $handle2 = fopen($file2, 'rb');

        if ($handle1 === false || $handle2 === false) {
            if ($handle1) {
                fclose($handle1);
            }
            if ($handle2) {
                fclose($handle2);
            }
            return false;
        }

        $equal = true;
        while (!feof($handle1) && !feof($handle2)) {
            if (fread($handle1, 8192) !== fread($handle2, 8192)) {
                $equal = false;
                break;
            }
        }

        // Prüfe ob beide Dateien am Ende sind
        if ($equal && (feof($handle1) !== feof($handle2))) {
            $equal = false;
        }

        fclose($handle1);
        fclose($handle2);

        return $equal;
    }

    /**
     * Prüft ob eine Datei leer ist (0 Bytes).
     *
     * @param string $file Der Pfad zur Datei.
     * @return bool True wenn die Datei leer ist.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function isEmpty(string $file): bool {
        return self::size($file) === 0;
    }

    /**
     * Filtert Zeilen einer Datei nach einem Pattern (wie Unix 'grep').
     *
     * @param string $file Der Pfad zur Datei.
     * @param string $pattern Das Suchmuster (Regex oder String).
     * @param bool $isRegex Pattern als Regex interpretieren (Standard: false).
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: false).
     * @param bool $invert Nicht-passende Zeilen zurückgeben (Standard: false).
     * @return string[] Array mit den passenden Zeilen.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function grep(string $file, string $pattern, bool $isRegex = false, bool $caseSensitive = false, bool $invert = false): array {
        $file = self::resolveFile($file);
        $result = [];

        foreach (self::readLines($file) as $line) {
            $matches = false;

            if ($isRegex) {
                $flags = $caseSensitive ? '' : 'i';
                $matches = preg_match("/$pattern/$flags", $line) === 1;
            } else {
                $matches = $caseSensitive
                    ? str_contains($line, $pattern)
                    : str_contains(strtolower($line), strtolower($pattern));
            }

            if ($invert ? !$matches : $matches) {
                $result[] = $line;
            }
        }

        return self::logDebugAndReturn($result, "Grep: " . count($result) . " Zeilen gefunden in $file");
    }

    /**
     * Filtert Zeilen einer Datei nach einem Pattern und gibt Zeilennummern zurück.
     *
     * @param string $file Der Pfad zur Datei.
     * @param string $pattern Das Suchmuster (Regex oder String).
     * @param bool $isRegex Pattern als Regex interpretieren (Standard: false).
     * @param bool $caseSensitive Groß-/Kleinschreibung beachten (Standard: false).
     * @return array<int, string> Array mit Zeilennummer => Inhalt.
     * @throws FileNotFoundException Wenn die Datei nicht existiert.
     */
    public static function grepWithLineNumbers(string $file, string $pattern, bool $isRegex = false, bool $caseSensitive = false): array {
        $file = self::resolveFile($file);
        $result = [];
        $lineNumber = 0;

        foreach (self::readLines($file) as $line) {
            $lineNumber++;
            $matches = false;

            if ($isRegex) {
                $flags = $caseSensitive ? '' : 'i';
                $matches = preg_match("/$pattern/$flags", $line) === 1;
            } else {
                $matches = $caseSensitive
                    ? str_contains($line, $pattern)
                    : str_contains(strtolower($line), strtolower($pattern));
            }

            if ($matches) {
                $result[$lineNumber] = $line;
            }
        }

        return $result;
    }
}
