<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZipFile.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\FileSystem\FileTypes;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\FileSystem\{File, Files, Folder};
use ERRORToolkit\Exceptions\FileSystem\{FileNotFoundException, FolderNotFoundException};
use Exception;
use InvalidArgumentException;
use ZipArchive;

/**
 * Meldungen und Logeinträge nennen einen Archiv-Eintrag nur über seine
 * laufende Nummer (1-basiert), nie über seinen Namen: Eintragsnamen sind
 * Nutzdaten (etwa Mailbetreffe in einem Postfach-Export). Lokale Pfade von
 * Archiv-, Quell- und Zieldateien bleiben in den Meldungen.
 *
 * Ausnahme: Scheitert ein Archiv an seinem Inhalt (beschädigt, Zip-Slip,
 * unlesbarer Eintrag), nennt nur die Exception das Archiv, die Fehlerzeile im
 * Log nicht. Auch der Name eines Archivs stammt oft vom Absender (hochgeladene
 * Datei, Mailanhang); welche Datei es war, weiß der Aufrufer.
 */
class ZipFile extends HelperAbstract {
    /** So viele Verzeichnisse je Datei-Eintrag legt {@see extract()} höchstens an, sobald ein Limit gesetzt ist. */
    public const DIRECTORIES_PER_ENTRY = 10;

    /** Ohne `maxEntries` zählen die Dateien im Archiv, mindestens aber so viele. */
    private const MIN_FILES_FOR_DIRECTORIES = 100;

    /** @var array<string> Gültige MIME-Types für ZIP-Dateien */
    private const ZIP_MIME_TYPES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/x-zip',
    ];

    /**
     * Überprüft, ob die ZipArchive-Erweiterung vorhanden ist.
     * Falls nicht, wird ein Fehler geloggt und eine Exception geworfen.
     */
    private static function checkZipExtension(): void {
        if (!class_exists('ZipArchive')) {
            self::logErrorAndThrow(Exception::class, "PHP ZipArchive-Erweiterung fehlt. ZIP-Operationen nicht möglich.");
        }
    }

    /**
     * Prüft ob eine Datei anhand des MIME-Types eine ZIP-Datei ist.
     *
     * @param string $file Zu prüfende Datei.
     * @return bool True, wenn die Datei eine ZIP-Datei ist.
     */
    public static function isZipFile(string $file): bool {
        if (!File::exists($file)) {
            return false;
        }

        $mimeType = File::mimeType($file);
        if ($mimeType === false) {
            return false;
        }

        return in_array($mimeType, self::ZIP_MIME_TYPES, true);
    }

    /**
     * Prüft ob der Dateiname eine ZIP-Erweiterung hat.
     *
     * @param string $filename Der Dateiname (mit oder ohne Pfad).
     * @return bool True, wenn die Datei eine .zip-Erweiterung hat.
     */
    public static function hasZipExtension(string $filename): bool {
        return File::isExtension($filename, 'zip');
    }

    /**
     * Erstellt eine ZIP-Datei aus mehreren Dateien. Ein vorhandenes Archiv am Ziel wird
     * ersetzt, nicht ergänzt; scheitert der Aufbau, bleibt es unverändert.
     *
     * @param array<array-key, string|array<string, string>> $files Dateien als Array von Strings (Dateipfade) oder Arrays mit 'path' und optionalem 'archiveName'.
     * @param string $destination Zielpfad für das ZIP-Archiv.
     * @return bool Immer true; ein Misserfolg ist eine Exception.
     * @throws Exception Falls das Archiv nicht erstellt werden kann oder es keine der Dateien gibt.
     */
    public static function create(array $files, string $destination): bool {
        self::checkZipExtension();

        $destination = File::getRealPath($destination);

        $sources = [];
        foreach ($files as $fileEntry) {
            // Unterstütze sowohl einfache Strings als auch Arrays mit path/archiveName
            if (is_array($fileEntry)) {
                $filePath = $fileEntry['path'] ?? null;
                $archiveName = $fileEntry['archiveName'] ?? ($filePath !== null ? basename($filePath) : null);
            } else {
                $filePath = $fileEntry;
                $archiveName = basename($fileEntry);
            }

            if ($filePath === null) {
                self::logWarning("Ungültiger Dateieintrag übersprungen.");
                continue;
            }

            $filePath = File::getRealPath($filePath);
            if (!File::exists($filePath)) {
                self::logWarning("Datei nicht gefunden: $filePath - Datei wird übersprungen.");
                continue;
            }

            $sources[] = [$filePath, $archiveName ?? basename($filePath)];
        }

        // Ohne Eintrag schriebe libzip keine Datei und meldete trotzdem Erfolg.
        if ($sources === []) {
            self::logErrorAndThrow(Exception::class, "Keine Datei für das ZIP-Archiv vorhanden: $destination");
        }

        // Nicht mit OVERWRITE: Das ersetzte auch eine Datei, die gar kein Archiv ist.
        $zip = new ZipArchive;
        if ($zip->open($destination, ZipArchive::CREATE) !== true) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Erstellen des ZIP-Archivs: $destination");
        }
        for ($index = $zip->numFiles - 1; $index >= 0; $index--) {
            $zip->deleteIndex($index);
        }
        $zip->setArchiveComment('');

        foreach ($sources as [$filePath, $archiveName]) {
            if (!$zip->addFile($filePath, $archiveName)) {
                // Ohne unchangeAll() schriebe close() bzw. der Destruktor ein Teilarchiv.
                $zip->unchangeAll();
                $zip->close();
                self::logErrorAndThrow(Exception::class, "Fehler beim Hinzufügen der Datei zum ZIP-Archiv: $filePath");
            }
        }

        // `@`: Eine nicht lesbare Quelle fällt erst hier auf; Frameworks machten aus der
        // Warnung eine ErrorException vor der dokumentierten Exception.
        if (!@$zip->close()) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Abschließen des ZIP-Archivs: $destination");
        }

        return self::logDebugAndReturn(true, "ZIP-Archiv erfolgreich erstellt: $destination (" . count($sources) . ' Dateien)');
    }

    /**
     * Erstellt eine ZIP-Datei aus einem Verzeichnis. Ein vorhandenes Archiv wird ersetzt
     * wie bei {@see create()}; liegt es im Quellverzeichnis, gehört es nicht zum Inhalt.
     *
     * Symbolische Links werden ausgelassen; bei verlinkten Dateien steht eine Warnung im
     * Protokoll. Sonst landete Inhalt von außerhalb im Archiv.
     *
     * @param string $sourceDir Das Quellverzeichnis.
     * @param string $destination Zielpfad für das ZIP-Archiv.
     * @param string|null $baseName Optionaler Basis-Ordnername im Archiv (null = kein Präfix).
     * @param bool $followSymlinks Ob der Inhalt verlinkter Dateien und Verzeichnisse ins Archiv kommt (Standard: false).
     * @return bool Immer true; ein Misserfolg ist eine Exception.
     * @throws FolderNotFoundException Falls das Quellverzeichnis nicht existiert.
     * @throws Exception Falls das Archiv nicht erstellt werden kann oder das Verzeichnis keine Datei enthält.
     */
    public static function createFromDirectory(string $sourceDir, string $destination, ?string $baseName = null, bool $followSymlinks = false): bool {
        $sourceDir = File::getRealPath($sourceDir);

        if (!Folder::exists($sourceDir)) {
            self::logErrorAndThrow(FolderNotFoundException::class, "Quellverzeichnis nicht gefunden: $sourceDir");
        }

        $files = [];
        $foundFiles = Files::get($sourceDir, true, followSymlinks: $followSymlinks);
        $destination = File::getRealPath($destination);

        foreach ($foundFiles as $filePath) {
            if ($filePath === $destination) {
                continue;
            }
            if (!$followSymlinks && is_link($filePath)) {
                self::logWarning("Symbolischer Link wird nicht archiviert: $filePath");
                continue;
            }

            // Berechne relativen Pfad zum Quellverzeichnis
            $relativePath = substr($filePath, strlen($sourceDir) + 1);

            if ($baseName !== null) {
                $relativePath = $baseName . '/' . $relativePath;
            }

            $files[] = [
                'path' => $filePath,
                'archiveName' => $relativePath,
            ];
        }

        self::logDebug("Erstelle ZIP aus Verzeichnis: $sourceDir mit " . count($files) . " Dateien");
        return self::create($files, $destination);
    }

    /**
     * Extrahiert eine ZIP-Datei in einen Zielordner mit Zip-Slip-Schutz.
     *
     * Die optionalen Limits deckeln Zip-Bomben — dieselbe Semantik wie in
     * {@see self::readEntries()}, hier zusätzlich mit Kompressionsverhältnis:
     * ein Archiv aus wenigen Kilobyte, das sich zu Gigabyte entfaltet, füllt
     * sonst die Platte, bevor irgendeine Größenprüfung greift.
     *
     * Geprüft wird die deklarierte Größe. Der Header eines Archivs ist aber eine
     * Behauptung des Absenders: Weicht der Inhalt in Größe oder Prüfsumme davon
     * ab, gilt der Eintrag als nicht lesbar. Schlägt ein Limit an, bricht der Vorgang ab; bereits geschriebene
     * Dateien bleiben liegen — das Aufräumen des Zielordners gehört dem
     * Aufrufer, der ihn angelegt hat.
     *
     * Unter Windows reservierte Namen (`aux.csv`) bekommen ein `_` davor, ein
     * Eintrag für den Zielordner selbst (`./`) entfällt.
     *
     * @param string $file ZIP-Datei, die extrahiert werden soll.
     * @param string $destinationFolder Zielverzeichnis.
     * @param bool $deleteSourceFile Ob die ZIP-Datei nach dem Extrahieren gelöscht werden soll.
     * @param int|null $maxEntries Maximale Anzahl Datei-Einträge (null = unbegrenzt); höchstens
     *        {@see DIRECTORIES_PER_ENTRY} mal so viele Verzeichnisse legt der Aufruf an.
     * @param int|null $maxBytes Maximale entpackte Gesamtbytes (null = unbegrenzt).
     * @param float|null $maxRatio Maximales Verhältnis entpackt/komprimiert (null = unbegrenzt). Ist nur
     *        `$maxBytes` oder `$maxRatio` gesetzt, richtet sich die Zahl der Verzeichnisse nach den Dateien
     *        im Archiv (das {@see DIRECTORIES_PER_ENTRY}-fache, mindestens 1000).
     * @param (callable(string): bool)|null $skipEntry Liefert true für Einträge, die nicht entpackt werden
     *        sollen (z. B. ausführbare Endungen in hochgeladenen Paketen). Gefragt wird nach dem Pfad, der
     *        im Zielordner entstünde, nicht nach der Schreibweise im Archiv (`x/../a.php`). Übersprungene
     *        Einträge werden weder geschrieben noch auf die Limits angerechnet; die Zip-Slip-Prüfung gilt trotzdem.
     * @throws Exception Falls die Datei nicht extrahiert werden kann.
     * @throws InvalidArgumentException Falls ein Path-Traversal-Angriff erkannt wird, ein Eintrag eine Datei
     *         zugleich als Verzeichnis braucht oder ein Limit-Parameter ungültig ist.
     * @throws DocumentLimitExceededException Falls ein Limit (Einträge, Bytes, Kompressionsverhältnis) überschritten wird — Art über getKind().
     */
    public static function extract(
        string $file,
        string $destinationFolder,
        bool $deleteSourceFile = true,
        ?int $maxEntries = null,
        ?int $maxBytes = null,
        ?float $maxRatio = null,
        ?callable $skipEntry = null
    ): void {
        self::checkZipExtension();

        if ($maxEntries !== null && $maxEntries < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxEntries muss mindestens 1 sein: $maxEntries");
        }
        if ($maxBytes !== null && $maxBytes < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxBytes muss mindestens 1 sein: $maxBytes");
        }
        if ($maxRatio !== null && $maxRatio <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxRatio muss größer als 0 sein: $maxRatio");
        }

        $file = File::getRealPath($file);
        $destinationFolder = File::getRealPath($destinationFolder);

        if (!File::exists($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "ZIP-Datei nicht gefunden: $file");
        }

        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            self::rejectArchive(Exception::class, 'Fehler beim Öffnen der ZIP-Datei', $file);
        }

        if (!Folder::exists($destinationFolder)) {
            Folder::create($destinationFolder, 0755, true);
        }

        // Zip-Slip-Schutz: Jede Datei einzeln prüfen und extrahieren
        $destinationReal = realpath($destinationFolder);
        if ($destinationReal === false) {
            $zip->close();
            self::logErrorAndThrow(Exception::class, "Zielverzeichnis konnte nicht aufgelöst werden: $destinationFolder");
        }
        $destinationReal = rtrim($destinationReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $totalBytes = 0;
        $fileCount = 0;
        $directoryCount = 0;
        $maxDirectories = match (true) {
            $maxEntries !== null => $maxEntries * self::DIRECTORIES_PER_ENTRY,
            $maxBytes !== null || $maxRatio !== null => max(self::MIN_FILES_FOR_DIRECTORIES, self::countFileEntries($zip)) * self::DIRECTORIES_PER_ENTRY,
            default => null,
        };

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName === false) {
                continue;
            }
            $number = $i + 1;

            // Zieldatei-Pfad berechnen und normalisieren
            $targetPath = $destinationReal . $entryName;
            $targetPathReal = self::normalizePath($targetPath);

            // `./` und leere Namen meinen den Zielordner selbst.
            if ($targetPathReal . DIRECTORY_SEPARATOR === $destinationReal) {
                continue;
            }

            // Zip-Slip-Prüfung: Ist der Zielpfad innerhalb des Zielverzeichnisses?
            if (!str_starts_with($targetPathReal, $destinationReal)) {
                $zip->close();
                self::rejectArchive(
                    InvalidArgumentException::class,
                    "Zip-Slip-Angriff erkannt! Eintrag $number versucht außerhalb des Zielverzeichnisses zu schreiben",
                    $file
                );
            }

            $segments = array_map(
                static fn (string $segment): string => File::isWindowsReservedName($segment) ? "_$segment" : $segment,
                explode(DIRECTORY_SEPARATOR, substr($targetPathReal, strlen($destinationReal)))
            );
            $isDirectory = self::isDirectoryEntry($entryName);

            // Vom Aufrufer ausgeschlossene Einträge: weder schreiben noch zählen.
            // Die Zip-Slip-Prüfung davor gilt trotzdem — ein Ausbruchspfad bleibt
            // ein Angriff, auch wenn der Eintrag übersprungen würde.
            if ($skipEntry !== null && !$isDirectory && $skipEntry(implode('/', $segments)) === true) {
                continue;
            }

            if (!$isDirectory) {
                $fileCount++;
                if ($maxEntries !== null && $fileCount > $maxEntries) {
                    $zip->close();
                    self::throwLimitExceeded(DocumentLimitExceededException::KIND_ENTRIES, $maxEntries, "ZIP-Archiv überschreitet das Entry-Limit von $maxEntries Datei-Einträgen.", $fileCount, basename($file));
                }
            }

            // Fehlende Verzeichnisse einzeln anlegen, damit das Limit vor dem nächsten greift.
            $targetDir = rtrim($destinationReal, DIRECTORY_SEPARATOR);
            foreach ($isDirectory ? $segments : array_slice($segments, 0, -1) as $segment) {
                $targetDir .= DIRECTORY_SEPARATOR . $segment;
                if (is_dir($targetDir)) {
                    continue;
                }
                $directoryCount++;
                if ($maxDirectories !== null && $directoryCount > $maxDirectories) {
                    $zip->close();
                    self::throwLimitExceeded(DocumentLimitExceededException::KIND_ENTRIES, $maxEntries ?? $maxDirectories, "ZIP-Archiv legt zu viele Verzeichnisse an (höchstens $maxDirectories).", $directoryCount, basename($file));
                }
                if (!@mkdir($targetDir, 0755) && !is_dir($targetDir)) {
                    $zip->close();
                    self::rejectEntry($number, file_exists($targetDir), $file);
                }
            }

            if ($isDirectory) {
                continue;
            }

            // Deklarierte Größe und Kompressionsverhältnis vorab prüfen, damit
            // eine Zip-Bombe gar nicht erst entpackt wird …
            if ($maxBytes !== null || $maxRatio !== null) {
                $stat = $zip->statIndex($i);
                if ($stat !== false) {
                    if ($maxBytes !== null && $totalBytes + (int) $stat['size'] > $maxBytes) {
                        $zip->close();
                        self::throwLimitExceeded(DocumentLimitExceededException::KIND_BYTES, $maxBytes, "ZIP-Archiv überschreitet das Byte-Limit von $maxBytes Bytes (entpackt).", $totalBytes + (int) $stat['size'], basename($file));
                    }
                    // comp_size 0 heißt leerer Eintrag, nicht unendliches Verhältnis.
                    if ($maxRatio !== null && (int) $stat['comp_size'] > 0 && (float) $stat['size'] / (float) $stat['comp_size'] > $maxRatio) {
                        $zip->close();
                        self::throwLimitExceeded(DocumentLimitExceededException::KIND_RATIO, $maxRatio, "Eintrag $number überschreitet das Kompressionsverhältnis von $maxRatio.", null, basename($file));
                    }
                }
            }

            // … und nur annehmen, was der Deklaration entspricht.
            $content = self::readEntry($zip, $i);
            if ($content === null) {
                $zip->close();
                self::rejectArchive(Exception::class, "Fehler beim Lesen von Eintrag $number", $file);
            }
            $totalBytes += strlen($content);

            // Nicht über Folder/File: Deren Meldungen und debug-Zeilen nennen den Pfad.
            $targetFile = $targetDir . DIRECTORY_SEPARATOR . end($segments);
            if (@file_put_contents($targetFile, $content) === false) {
                $zip->close();
                self::rejectEntry($number, is_dir($targetFile), $file);
            }
            File::forgetCaches($targetFile);
        }

        $zip->close();
        self::logDebug("ZIP-Datei erfolgreich extrahiert: $file nach $destinationFolder");

        if ($deleteSourceFile) {
            File::delete($file);
        }
    }

    /**
     * Inhalt eines Eintrags oder null, wenn er sich nicht lesen lässt oder nicht die
     * Größe und Prüfsumme hat, die das Archiv angibt. getFromIndex() liest nur bis zur
     * angegebenen Größe: Ist sie zu klein, käme der Inhalt ohne Meldung gekürzt an.
     */
    private static function readEntry(ZipArchive $zip, int $index): ?string {
        // `@`: ext/zip warnt bei Lesefehlern, Frameworks machen daraus eine ErrorException.
        $stat = $zip->statIndex($index);
        $stream = $stat === false ? false : @$zip->getStreamIndex($index);
        if ($stat === false || $stream === false) {
            return null;
        }

        // Ein Byte mehr als angegeben genügt, um eine zu kleine Angabe zu erkennen.
        $content = @stream_get_contents($stream, $stat['size'] + 1);
        fclose($stream);

        return $content !== false && strlen($content) === $stat['size'] && crc32($content) === $stat['crc'] ? $content : null;
    }

    /** Ein Verzeichnis endet auf einen Trenner, auch auf `\`, `/.` und `/..`. */
    private static function isDirectoryEntry(string $entryName): bool {
        return preg_match('~[/\\\\]\.{0,2}$~D', $entryName) === 1;
    }

    private static function countFileEntries(ZipArchive $zip): int {
        $count = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName !== false && !self::isDirectoryEntry($entryName)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Liest ein ZIP-Archiv aus einem Binärstring und liefert Pfad -> Inhalt.
     *
     * Für In-Memory-Verarbeitung (API-Antworten, Datenbank-Blobs, Uploads)
     * ohne eigene Tempdatei-Verwaltung beim Aufrufer. Verzeichniseinträge
     * werden übersprungen. Jeder Eintragspfad durchläuft den harten
     * Zip-Slip-Guard {@see self::assertSafeEntryPath()}.
     *
     * Optionale Limits deckeln Zip-Bomben: $maxEntries begrenzt die Anzahl
     * der Datei-Einträge, $maxBytes die entpackte Gesamtgröße in Bytes
     * (geprüft an der deklarierten Größe; ein Eintrag, der davon abweicht,
     * gilt als nicht lesbar).
     *
     * @param string $zipBinary Das ZIP-Archiv als Binärstring.
     * @param int|null $maxEntries Maximale Anzahl Datei-Einträge (null = unbegrenzt).
     * @param int|null $maxBytes Maximale entpackte Gesamtbytes (null = unbegrenzt).
     * @param (callable(string): bool)|null $skipEntry Liefert true für Einträge, die nicht gelesen werden sollen;
     *        sie zählen nicht gegen die Limits, die Zip-Slip-Prüfung gilt trotzdem.
     * @return array<string, string> Eintragspfad -> Inhalt.
     * @throws InvalidArgumentException Bei unsicheren Eintragspfaden oder ungültigen Limit-Parametern.
     * @throws DocumentLimitExceededException Bei überschrittenem Entry- oder Byte-Limit — Art über getKind().
     * @throws Exception Falls der Binärstring kein lesbares ZIP-Archiv ist.
     */
    public static function readEntries(string $zipBinary, ?int $maxEntries = null, ?int $maxBytes = null, ?callable $skipEntry = null): array {
        self::checkZipExtension();
        self::assertReadLimits($maxEntries, $maxBytes);

        $tempFile = self::createTempZipFile($zipBinary);
        try {
            $entries = self::readEntriesFromPath($tempFile, $maxEntries, $maxBytes, $skipEntry, null);
        } finally {
            @unlink($tempFile);
        }

        return self::logDebugAndReturn($entries, "ZIP-Binär gelesen: " . count($entries) . " Einträge");
    }

    /**
     * Wie {@see self::readEntries()}, liest aber direkt aus einer ZIP-Datei —
     * große Uploads müssen nicht erst als String in den Speicher.
     *
     * @param string $file Pfad der ZIP-Datei.
     * @param int|null $maxEntries Maximale Anzahl Datei-Einträge (null = unbegrenzt).
     * @param int|null $maxBytes Maximale entpackte Gesamtbytes (null = unbegrenzt).
     * @param (callable(string): bool)|null $skipEntry Liefert true für Einträge, die nicht gelesen werden sollen.
     * @return array<string, string> Eintragspfad -> Inhalt.
     * @throws FileNotFoundException Falls die Datei nicht existiert.
     * @throws InvalidArgumentException Bei unsicheren Eintragspfaden oder ungültigen Limit-Parametern.
     * @throws DocumentLimitExceededException Bei überschrittenem Entry- oder Byte-Limit — Art über getKind().
     * @throws Exception Falls die Datei kein lesbares ZIP-Archiv ist.
     */
    public static function readEntriesFromFile(string $file, ?int $maxEntries = null, ?int $maxBytes = null, ?callable $skipEntry = null): array {
        self::checkZipExtension();
        self::assertReadLimits($maxEntries, $maxBytes);

        if (!File::isFile($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "ZIP-Datei nicht gefunden: $file");
        }

        $entries = self::readEntriesFromPath($file, $maxEntries, $maxBytes, $skipEntry, basename($file));

        return self::logDebugAndReturn($entries, "ZIP-Datei gelesen: $file (" . count($entries) . " Einträge)");
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertReadLimits(?int $maxEntries, ?int $maxBytes): void {
        if ($maxEntries !== null && $maxEntries < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxEntries muss mindestens 1 sein: $maxEntries");
        }
        if ($maxBytes !== null && $maxBytes < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxBytes muss mindestens 1 sein: $maxBytes");
        }
    }

    /**
     * Gemeinsamer Lesekern für {@see readEntries()} und {@see readEntriesFromFile()}.
     *
     * @param (callable(string): bool)|null $skipEntry
     * @return array<string, string>
     * @throws Exception
     */
    private static function readEntriesFromPath(string $path, ?int $maxEntries, ?int $maxBytes, ?callable $skipEntry, ?string $document): array {
        $zip = new ZipArchive;
        $opened = false;
        $entries = [];

        try {
            $openResult = $zip->open($path);
            if ($openResult !== true) {
                // false -> 0 (unbekannter Fehler), sonst der ZipArchive-Fehlercode
                self::logErrorAndThrow(Exception::class, "Kein lesbares ZIP-Archiv: " . self::getErrorMessage((int) $openResult));
            }
            $opened = true;

            $totalBytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($entryName === false || str_ends_with($entryName, '/')) {
                    // Verzeichniseinträge liefern keinen Inhalt
                    continue;
                }
                $number = $i + 1;

                self::assertSafeEntryPath($entryName, $number);

                if ($skipEntry !== null && $skipEntry($entryName) === true) {
                    continue;
                }

                if ($maxEntries !== null && count($entries) >= $maxEntries) {
                    self::throwLimitExceeded(DocumentLimitExceededException::KIND_ENTRIES, $maxEntries, "ZIP-Archiv überschreitet das Entry-Limit von $maxEntries Datei-Einträgen.", count($entries) + 1, $document);
                }

                // Deklarierte Größe vorab prüfen, damit eine Zip-Bombe gar
                // nicht erst entpackt wird …
                if ($maxBytes !== null) {
                    $stat = $zip->statIndex($i);
                    if ($stat !== false && $totalBytes + (int) $stat['size'] > $maxBytes) {
                        self::throwLimitExceeded(DocumentLimitExceededException::KIND_BYTES, $maxBytes, "ZIP-Archiv überschreitet das Byte-Limit von $maxBytes Bytes (entpackt).", $totalBytes + (int) $stat['size'], $document);
                    }
                }

                // … und nur annehmen, was der Deklaration entspricht.
                $content = self::readEntry($zip, $i);
                if ($content === null) {
                    self::rejectArchive(Exception::class, "Fehler beim Lesen von Eintrag $number", $document);
                }
                $totalBytes += strlen($content);

                $entries[$entryName] = $content;
            }

            $zip->close();
            $opened = false;
        } finally {
            if ($opened) {
                $zip->close();
            }
        }

        return $entries;
    }

    /**
     * Limit-Überschreitung protokollieren und als typisierte Exception werfen —
     * Aufrufer unterscheiden Art/Limit über die Klasse statt über den Meldungstext.
     *
     * @throws DocumentLimitExceededException
     */
    private static function throwLimitExceeded(string $kind, int|float $limit, string $message, ?int $actual = null, ?string $document = null): never {
        self::logError($message);

        throw new DocumentLimitExceededException($message, $kind, $limit, $actual, $document);
    }

    /**
     * Ein Archiv scheitert an seinem Inhalt: die Fehlerzeile ohne das Archiv,
     * die Exception mit ihm (siehe Klassenbeschreibung).
     *
     * @param class-string<Exception> $exceptionClass
     * @param string|null $archive Pfad oder Name des Archivs; null, wenn es keinen gibt (Binärstring).
     * @throws Exception
     */
    private static function rejectArchive(string $exceptionClass, string $message, ?string $archive): never {
        self::logError($message);

        throw new $exceptionClass($archive === null ? $message : "$message: $archive");
    }

    /**
     * Ein Eintrag ließ sich nicht schreiben - an seinem Inhalt (derselbe Pfad
     * als Datei und als Verzeichnis) oder am Zielordner.
     *
     * @throws Exception
     */
    private static function rejectEntry(int $number, bool $isConflict, string $archive): never {
        if ($isConflict) {
            self::rejectArchive(InvalidArgumentException::class, "Eintrag $number braucht denselben Pfad als Datei und als Verzeichnis", $archive);
        }
        self::rejectArchive(Exception::class, "Fehler beim Schreiben von Eintrag $number", $archive);
    }

    /**
     * Baut ein ZIP-Archiv als Binärstring aus Pfad -> Inhalt.
     *
     * Gegenstück zu {@see self::readEntries()} für In-Memory-Erzeugung
     * (z. B. Download-Antworten) ohne Datei-Zwischenschritt beim Aufrufer.
     * Alle Eintragspfade durchlaufen VOR dem Schreiben den Zip-Slip-Guard
     * {@see self::assertSafeEntryPath()}.
     *
     * @param array<string, string> $entries Eintragspfad -> Inhalt (mindestens ein Eintrag).
     * @return string Das ZIP-Archiv als Binärstring.
     * @throws InvalidArgumentException Bei leerer Eintragsliste oder unsicheren Eintragspfaden.
     * @throws Exception Falls das Archiv nicht erzeugt werden kann.
     */
    public static function createFromStrings(array $entries): string {
        self::checkZipExtension();

        if ($entries === []) {
            self::logErrorAndThrow(InvalidArgumentException::class, "createFromStrings() verlangt mindestens einen Eintrag.");
        }

        // Pfade vollständig validieren, bevor irgendetwas geschrieben wird.
        $number = 0;
        foreach (array_keys($entries) as $entryName) {
            self::assertSafeEntryPath((string) $entryName, ++$number);
        }

        $tempFile = self::createTempZipFile('');

        $zip = new ZipArchive;
        $opened = false;

        try {
            // OVERWRITE, da tempnam() die Datei bereits (leer) angelegt hat.
            $openResult = $zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($openResult !== true) {
                self::logErrorAndThrow(Exception::class, "Fehler beim Erstellen des In-Memory-ZIP-Archivs: $tempFile");
            }
            $opened = true;

            $number = 0;
            foreach ($entries as $entryName => $content) {
                $number++;
                if (!$zip->addFromString((string) $entryName, $content)) {
                    self::logErrorAndThrow(Exception::class, "Fehler beim Hinzufügen von Eintrag $number zum In-Memory-ZIP-Archiv.");
                }
            }

            if (!$zip->close()) {
                $opened = false;
                self::logErrorAndThrow(Exception::class, "Fehler beim Abschließen des In-Memory-ZIP-Archivs: $tempFile");
            }
            $opened = false;

            $binary = file_get_contents($tempFile);
            if ($binary === false) {
                self::logErrorAndThrow(Exception::class, "Fehler beim Lesen des erzeugten ZIP-Archivs: $tempFile");
            }
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($tempFile);
        }

        return self::logDebugAndReturn($binary, "ZIP-Binär erzeugt: " . count($entries) . " Einträge (" . strlen($binary) . " Bytes)");
    }

    /**
     * Ob diese PHP/libzip-Installation ZIP-Einträge mit AES-256 verschlüsseln kann.
     */
    public static function supportsEncryption(): bool {
        return class_exists(ZipArchive::class) && defined('ZipArchive::EM_AES_256');
    }

    /**
     * Baut ein ZIP-Archiv aus gemischten Einträgen — Dateien von der Platte und
     * Inhalte aus Strings — und schreibt es nach `$destination`.
     *
     * Jeder Eintrag nennt `archiveName` und genau eines von `path` (Datei) oder
     * `content` (String). Alle Namen durchlaufen vorab den Zip-Slip-Guard. Mit
     * Passwort werden ALLE Einträge per AES-256 verschlüsselt; fehlt dafür die
     * Unterstützung ({@see supportsEncryption()}), wirft die Methode — ein
     * Archiv, das stillschweigend unverschlüsselt bleibt, entsteht nie.
     * Scheitert der Aufbau, bleibt keine halbe Datei zurück.
     *
     * @param list<array{archiveName: string, path?: string, content?: string}> $entries
     * @param string $destination Zielpfad des Archivs (wird überschrieben).
     * @param string|null $password Passwort für AES-256; null/leer = unverschlüsselt.
     * @throws InvalidArgumentException Bei leerer Liste, ungültigen Einträgen oder unsicheren Namen.
     * @throws FileNotFoundException Wenn eine Quelldatei fehlt.
     * @throws Exception Wenn Verschlüsselung fehlt oder das Archiv nicht geschrieben werden kann.
     */
    public static function createFromEntries(array $entries, string $destination, ?string $password = null): void {
        self::checkZipExtension();

        if ($entries === []) {
            self::logErrorAndThrow(InvalidArgumentException::class, "createFromEntries() verlangt mindestens einen Eintrag.");
        }

        $encrypt = $password !== null && $password !== '';
        if ($encrypt && !self::supportsEncryption()) {
            self::logErrorAndThrow(Exception::class, "AES-256-Verschlüsselung für ZIP-Archive ist auf diesem System nicht verfügbar.");
        }

        // Alles vorab prüfen, bevor irgendetwas geschrieben wird.
        /** @var list<array{string, ?string, ?string, int}> $checked Name, Pfad, Inhalt, Nummer */
        $checked = [];
        $number = 0;
        foreach ($entries as $entry) {
            $number++;
            $name = $entry['archiveName'];
            self::assertSafeEntryPath($name, $number);
            $path = $entry['path'] ?? null;
            $content = $entry['content'] ?? null;
            if (($path === null) === ($content === null)) {
                self::logErrorAndThrow(InvalidArgumentException::class, "Eintrag $number braucht genau eines von 'path' oder 'content'.");
            }
            if ($path !== null && !File::isFile($path)) {
                self::logErrorAndThrow(FileNotFoundException::class, "Quelldatei für Eintrag $number nicht gefunden: $path");
            }
            $checked[] = [$name, $path, $content, $number];
        }

        $zip = new ZipArchive;
        $openResult = $zip->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openResult !== true) {
            self::logErrorAndThrow(Exception::class, "Fehler beim Erstellen des ZIP-Archivs $destination: " . self::getErrorMessage((int) $openResult));
        }

        try {
            foreach ($checked as [$name, $path, $content, $number]) {
                $added = $path !== null
                    ? $zip->addFile($path, $name)
                    : $zip->addFromString($name, (string) $content);
                if (!$added || ($encrypt && !$zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password))) {
                    self::logErrorAndThrow(Exception::class, "Fehler beim Hinzufügen von Eintrag $number zum ZIP-Archiv: $destination");
                }
            }
        } catch (\Throwable $e) {
            // Ohne unchangeAll() schriebe close() bzw. der Destruktor ein Teilarchiv.
            $zip->unchangeAll();
            $zip->close();
            @unlink($destination);
            throw $e;
        }

        if (!$zip->close()) {
            @unlink($destination);
            self::logErrorAndThrow(Exception::class, "Fehler beim Abschließen des ZIP-Archivs: $destination");
        }

        self::logDebug("ZIP-Archiv erstellt: $destination (" . count($entries) . " Einträge" . ($encrypt ? ', AES-256' : '') . ')');
    }

    /**
     * Schreibt einen Binärstring in eine temporäre ZIP-Arbeitsdatei.
     *
     * @param string $zipBinary Der zu schreibende Inhalt (leer für neue Archive).
     * @return string Pfad der temporären Datei (Aufrufer löscht).
     * @throws Exception Falls die Tempdatei nicht angelegt/geschrieben werden kann.
     */
    private static function createTempZipFile(string $zipBinary): string {
        $tempFile = tempnam(sys_get_temp_dir(), 'ctk_zip_');
        if ($tempFile === false) {
            self::logErrorAndThrow(Exception::class, "Temporäre ZIP-Datei konnte nicht angelegt werden.");
        }

        if (file_put_contents($tempFile, $zipBinary) === false) {
            @unlink($tempFile);
            self::logErrorAndThrow(Exception::class, "Temporäre ZIP-Datei konnte nicht geschrieben werden: $tempFile");
        }

        return $tempFile;
    }

    /**
     * Harter Zip-Slip-Guard für Archiv-Eintragspfade (In-Memory-Varianten).
     *
     * Lehnt ab: leere Pfade, NUL-Bytes, Backslashes (Windows-Trenner-Varianten,
     * mit denen Slash-Normalisierungen umgangen werden), absolute Pfade
     * (führender Slash oder Laufwerksangabe wie "C:") sowie "."-/".."- und
     * leere Segmente. Bewusst strenger als eine reine str_contains('..')-
     * Prüfung: "..geheim.txt" bleibt erlaubt, "a/../b" nicht.
     *
     * @param string $entryName Der zu prüfende Eintragspfad.
     * @param int $number Laufende Nummer des Eintrags (1-basiert) für die Meldung.
     * @throws InvalidArgumentException Bei unsicherem Pfad.
     */
    private static function assertSafeEntryPath(string $entryName, int $number): void {
        if (trim($entryName) === '') {
            self::logErrorAndThrow(InvalidArgumentException::class, "Leerer Archiv-Eintragspfad ist nicht zulässig (Eintrag $number).");
        }
        if (str_contains($entryName, "\0")) {
            self::logErrorAndThrow(InvalidArgumentException::class, "NUL-Byte im Archiv-Eintragspfad (Eintrag $number).");
        }
        if (str_contains($entryName, '\\')) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Backslash im Archiv-Eintragspfad (Zip-Slip-Variante, Eintrag $number).");
        }
        if (str_starts_with($entryName, '/') || preg_match('/^[A-Za-z]:/', $entryName) === 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Absoluter Archiv-Eintragspfad ist nicht zulässig (Eintrag $number).");
        }

        foreach (explode('/', $entryName) as $segment) {
            if ($segment === '..' || $segment === '.') {
                self::logErrorAndThrow(InvalidArgumentException::class, "Pfad-Traversal im Archiv-Eintragspfad erkannt (Eintrag $number).");
            }
            if ($segment === '') {
                self::logErrorAndThrow(InvalidArgumentException::class, "Leeres Pfadsegment im Archiv-Eintragspfad (Eintrag $number).");
            }
        }
    }

    /**
     * Normalisiert einen Pfad und löst . und .. auf (ohne realpath, da Datei noch nicht existiert).
     *
     * @param string $path Der zu normalisierende Pfad.
     * @return string Der normalisierte Pfad.
     */
    private static function normalizePath(string $path): string {
        // Backslashes durch Slashes ersetzen
        $path = str_replace('\\', '/', $path);

        // Doppelte Slashes entfernen
        $path = preg_replace('#/+#', '/', $path) ?? $path;

        // Pfadteile verarbeiten
        $parts = explode('/', $path);
        $result = [];

        foreach ($parts as $part) {
            if ($part === '..') {
                if (!empty($result) && end($result) !== '') {
                    array_pop($result);
                }
            } elseif ($part !== '.' && $part !== '') {
                $result[] = $part;
            } elseif ($part === '' && empty($result)) {
                // Root-Slash beibehalten
                $result[] = '';
            }
        }

        return implode(DIRECTORY_SEPARATOR, $result);
    }

    /**
     * Prüft, ob eine ZIP-Datei gültig ist.
     *
     * @param string $file Zu prüfende ZIP-Datei.
     * @return bool True, wenn die Datei gültig ist, sonst False.
     * @throws FileNotFoundException Falls die Datei nicht existiert.
     */
    public static function isValid(string $file): bool {
        self::checkZipExtension();

        $file = File::getRealPath($file);

        if (!File::exists($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "Datei nicht gefunden: $file");
        }

        $zip = new ZipArchive;
        $result = $zip->open($file);

        if ($result === true) {
            self::logDebug("ZIP-Datei ist gültig: $file");
            $zip->close();
            return true;
        }

        // Fehlercodes besser behandeln; ohne den Pfad, den kennt der Aufrufer
        // (siehe Klassenbeschreibung)
        $errorMessages = [
            ZipArchive::ER_NOZIP => 'Die Datei ist keine gültige ZIP-Datei',
            ZipArchive::ER_INCONS => 'Das ZIP-Archiv ist inkonsistent',
            ZipArchive::ER_MEMORY => 'Speicherproblem beim Öffnen des ZIP-Archivs',
            ZipArchive::ER_READ => 'Fehler beim Lesen des ZIP-Archivs',
            ZipArchive::ER_CRC => 'CRC-Fehler im ZIP-Archiv',
            ZipArchive::ER_OPEN => 'Fehler beim Öffnen des ZIP-Archivs',
        ];

        $errorMessage = $errorMessages[$result] ?? 'Unbekannter Fehler beim Öffnen der ZIP-Datei';
        return self::logErrorAndReturn(false, $errorMessage);
    }

    /**
     * Listet die Inhalte einer ZIP-Datei ohne Extraktion auf.
     *
     * @param string $file ZIP-Datei, deren Inhalte aufgelistet werden sollen.
     * @return array<int, array{name: string, size: int, compressedSize: int, isDirectory: bool}> Liste der Einträge.
     * @throws FileNotFoundException Falls die ZIP-Datei nicht existiert.
     * @throws Exception Falls die ZIP-Datei nicht geöffnet werden kann.
     */
    public static function listContents(string $file): array {
        self::checkZipExtension();

        $file = File::getRealPath($file);

        if (!File::exists($file)) {
            self::logErrorAndThrow(FileNotFoundException::class, "ZIP-Datei nicht gefunden: $file");
        }

        $zip = new ZipArchive;
        $result = $zip->open($file);

        if ($result !== true) {
            self::rejectArchive(Exception::class, "Fehler beim Öffnen der ZIP-Datei (Code: $result)", $file);
        }

        $contents = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat !== false) {
                $contents[] = [
                    'name' => $stat['name'],
                    'size' => $stat['size'],
                    'compressedSize' => $stat['comp_size'],
                    'isDirectory' => str_ends_with($stat['name'], '/'),
                ];
            }
        }

        $zip->close();

        self::logDebug("ZIP-Inhalte aufgelistet: $file (" . count($contents) . " Einträge)");

        return $contents;
    }

    /**
     * Gibt eine lesbare Fehlermeldung für einen ZipArchive-Fehlercode zurück.
     *
     * @param int $errorCode Der Fehlercode von ZipArchive::open().
     * @return string Die Fehlermeldung.
     */
    public static function getErrorMessage(int $errorCode): string {
        return match ($errorCode) {
            ZipArchive::ER_EXISTS => "Datei existiert bereits",
            ZipArchive::ER_INCONS => "Inkonsistentes ZIP-Archiv",
            ZipArchive::ER_INVAL => "Ungültiges Argument",
            ZipArchive::ER_MEMORY => "Speicherfehler",
            ZipArchive::ER_NOENT => "Datei nicht gefunden",
            ZipArchive::ER_NOZIP => "Keine gültige ZIP-Datei",
            ZipArchive::ER_OPEN => "Datei konnte nicht geöffnet werden",
            ZipArchive::ER_READ => "Lesefehler",
            ZipArchive::ER_SEEK => "Seek-Fehler",
            ZipArchive::ER_CRC => "CRC-Prüfsummenfehler",
            default => "Unbekannter Fehler (Code: $errorCode)",
        };
    }
}
