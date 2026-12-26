<?php
/*
 * Created on   : Fri Oct 31 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CSVDocumentParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Builders\CSVDocumentBuilder;
use CommonToolkit\Contracts\Abstracts\{HelperAbstract, TextDocumentAbstract};
use CommonToolkit\Contracts\Interfaces\CSV\{FieldInterface, LineInterface};
use CommonToolkit\Entities\CSV\{DataLine, HeaderLine};
use CommonToolkit\Entities\CSV\Document;
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\Data\CSV\StringHelper;
use CommonToolkit\Helper\Data\StringHelper as DataStringHelper;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\FileSystem\FileTypes\CsvFile;
use Generator;
use RuntimeException;
use Throwable;

/**
 * CSV-Dokument-Parser für vollständiges Parsing zu Document-Objekten.
 *
 * Bietet verschiedene Parsing-Modi:
 * - fromString() / fromFile() - Vollständiges Parsing
 * - fromFileRange() - Bereichs-Parsing für große Dateien
 * - streamRows() / streamAll() - Generator-basiertes Streaming
 * - processBatches() - Batch-Verarbeitung großer Dateien
 *
 * Für schnelle Datei-Validierung ohne Parsing nutze CsvFile.
 * Für String-Level-Operationen nutze CSV\StringHelper.
 *
 * @see \CommonToolkit\Helper\FileSystem\FileTypes\CsvFile Für Validierung
 * @see \CommonToolkit\Helper\Data\CSV\StringHelper Für String-Operationen
 */
class CSVDocumentParser extends HelperAbstract {
    /** Anzahl der Zeilennummern, die die Inkonsistenz-Exception maximal nennt. */
    public const MAX_REPORTED_DEVIATIONS = 5;

    /**
     * Bytes eines mehrzeiligen Datensatzes beim Lesen aus Dateien. Ein vergessenes Anführungszeichen am
     * Feldanfang zöge sonst den Rest der Datei als ein Feld in den Speicher.
     */
    public const MAX_RECORD_BYTES = 16 * 1024 * 1024;

    /**
     * Erkennt automatisch das Trennzeichen einer CSV-Datei.
     * Delegiert an CsvFile::detectDelimiter().
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param int $maxLines Anzahl der zu analysierenden Zeilen (Standard: 10)
     * @return string Das erkannte Trennzeichen
     * @throws RuntimeException Bei Dateizugriffs-Fehlern
     */
    public static function detectDelimiter(string $file, int $maxLines = 10): string {
        return CsvFile::detectDelimiter($file, $maxLines);
    }

    /**
     * Parst eine CSV-Zeichenkette in ein CSVDocument.
     *
     * @param string $csv Die CSV-Zeichenkette
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist
     * @param string|null $encoding Das Quell-Encoding. Wenn null, wird UTF-8 angenommen.
     * @param bool $strict Bei true (Standard) führt eine abweichende Feldzahl zu einer RuntimeException,
     *                     die die ersten Zeilennummern nennt. Bei false werden zu kurze Zeilen mit leeren
     *                     Feldern aufgefüllt und zu lange abgeschnitten; die betroffenen Zeilen liefert
     *                     {@see Document::inconsistentRows()}.
     * @return Document Das geparste CSV-Dokument
     * @throws RuntimeException Bei Parsing-Fehlern
     */
    public static function fromString(
        string $csv,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        ?string $encoding = null,
        bool $strict = true
    ): Document {
        return self::parseString($csv, $delimiter, $enclosure, $hasHeader, $encoding, $strict, false);
    }

    /**
     * Wie {@see self::fromString()}, liest aber ein Enclosure mitten in einem ungequoteten Feld als
     * Zeichen (`Gasthaus "Zur Post" GmbH`, `3" Rohr`) statt die Datei abzulehnen - für Exporte ohne
     * Feldbegrenzer. Am Feldanfang öffnet das Enclosure weiter ein gequotetes Feld. Eine eigene
     * Methode, weil Unterklassen die Signatur von fromString() festlegen.
     *
     * @param string $csv Die CSV-Zeichenkette
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist
     * @param string|null $encoding Das Quell-Encoding. Wenn null, wird UTF-8 angenommen.
     * @param bool $strict Umgang mit abweichender Feldzahl wie in {@see self::fromString()}
     * @return Document Das geparste CSV-Dokument
     * @throws RuntimeException Bei Parsing-Fehlern
     */
    public static function fromStringWithLiteralQuotes(
        string $csv,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        ?string $encoding = null,
        bool $strict = true
    ): Document {
        return self::parseString($csv, $delimiter, $enclosure, $hasHeader, $encoding, $strict, true);
    }

    /**
     * Gemeinsamer Kern von {@see self::fromString()} und {@see self::fromStringWithLiteralQuotes()}.
     *
     * @throws RuntimeException Bei Parsing-Fehlern
     */
    private static function parseString(string $csv, string $delimiter, string $enclosure, bool $hasHeader, ?string $encoding, bool $strict, bool $literalQuotes): Document {
        // Encoding-Konvertierung nach UTF-8 für internes Parsing
        $sourceEncoding = $encoding ?? TextDocumentAbstract::DEFAULT_ENCODING;
        if ($sourceEncoding !== TextDocumentAbstract::DEFAULT_ENCODING) {
            $csv = DataStringHelper::convertEncoding($csv, $sourceEncoding, TextDocumentAbstract::DEFAULT_ENCODING);
        }

        $csv = DataStringHelper::stripBom($csv);
        if (trim($csv) === '') {
            static::logErrorAndThrow(RuntimeException::class, 'Leere CSV-Zeichenkette');
        }
        // Am Rand fallen nur Leerzeilen weg: Tabs sind bei Tab-Trennung leere Felder.
        $blank = substr($csv, 0, strspn($csv, " \t\r\n"));
        $csv = rtrim(substr($csv, strlen(rtrim($blank, " \t"))), "\r\n");

        $lines = StringHelper::splitCsvByLogicalLine($csv, $delimiter, $enclosure);
        if ($lines === []) {
            static::logErrorAndThrow(RuntimeException::class, 'CSVDocumentParser::fromString() – keine gültigen Zeilen erkannt');
        }

        $builder = new CSVDocumentBuilder($delimiter, $enclosure, null, $sourceEncoding);
        $expectedFields = null;
        $deviations = [];

        try {
            $lineNumber = 0;
            if ($hasHeader) {
                $headerLine = array_shift($lines);
                $lineNumber++;
                $header = self::parseHeaderLine($headerLine, $delimiter, $enclosure, $lineNumber, $literalQuotes);
                $builder->setHeader($header);
                $expectedFields = $header->countFields();
            }

            foreach ($lines as $line) {
                $lineNumber++;
                if (trim($line) === '') {
                    continue;
                }
                $row = self::parseDataLine($line, $delimiter, $enclosure, $lineNumber, $literalQuotes);
                $expectedFields ??= $row->countFields();
                $builder->addRow(self::alignRow($row, $expectedFields, $lineNumber, $strict, $deviations));
            }
        } catch (Throwable $e) {
            static::logErrorAndThrow(RuntimeException::class, "Fehler beim Parsen der CSV: " . $e->getMessage());
        }

        return self::finishDocument($builder, $expectedFields, $deviations, $strict);
    }

    /**
     * Parst eine CSV-Datei in ein CSVDocument.
     * Optimiert: Nutzt direktes Streaming statt Array-Zwischenspeicherung.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist
     * @param int $startLine Ab welcher Zeile gelesen werden soll (1-basiert)
     * @param int|null $maxLines Maximale Anzahl zu lesender Zeilen (null = alle)
     * @param bool $skipEmpty Leere Zeilen überspringen
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding (z.B. 'CP850', 'CP437')
     * @param bool $strict Bei true (Standard) führt eine abweichende Feldzahl zu einer RuntimeException,
     *                     die die ersten Zeilennummern nennt. Bei false werden zu kurze Zeilen mit leeren
     *                     Feldern aufgefüllt und zu lange abgeschnitten; die betroffenen Zeilen liefert
     *                     {@see Document::inconsistentRows()}.
     * @return Document Das geparste CSV-Dokument
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function fromFile(
        string $file,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        int $startLine = 1,
        ?int $maxLines = null,
        bool $skipEmpty = false,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null,
        bool $strict = true
    ): Document {
        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $builder = new CSVDocumentBuilder($delimiter, $enclosure);
        $linesGenerator = self::createLinesGenerator($file, $skipEmpty, $startLine, $detectEncoding, $sourceEncoding);

        $headerParsed = !$hasHeader;
        $rowCount = 0;
        $expectedFields = null;
        $deviations = [];

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure, $startLine - 1) as $lineNumber => $logicalLine) {
            // Header parsen
            if (!$headerParsed) {
                $header = self::parseHeaderLine($logicalLine, $delimiter, $enclosure, $lineNumber);
                $builder->setHeader($header);
                $expectedFields = $header->countFields();
                $headerParsed = true;
                continue;
            }

            // Datenzeile parsen
            $row = self::parseDataLine($logicalLine, $delimiter, $enclosure, $lineNumber);
            $expectedFields ??= $row->countFields();
            $builder->addRow(self::alignRow($row, $expectedFields, $lineNumber, $strict, $deviations));
            $rowCount++;

            if ($maxLines !== null && $rowCount >= $maxLines) {
                break;
            }
        }

        $result = self::finishDocument($builder, $expectedFields, $deviations, $strict);

        if ($result->countRows() === 0 && !$result->hasHeader()) {
            static::logErrorAndThrow(RuntimeException::class, "Keine Zeilen in CSV-Datei gefunden: $file");
        }

        static::logDebug("CSV-Datei gelesen: $file ($rowCount Zeilen)");
        return $result;
    }

    /**
     * Parst einen Bereich einer CSV-Datei (optimiert für große Dateien).
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param int $fromLine Startzeile (1-basiert, inklusive)
     * @param int $toLine Endzeile (1-basiert, inklusive)
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $includeHeader Ob Header-Zeile aus Zeile 1 mit einbezogen werden soll
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @param bool $strict Bei true (Standard) führt eine abweichende Feldzahl zu einer RuntimeException,
     *                     die die ersten Zeilennummern nennt. Bei false werden zu kurze Zeilen mit leeren
     *                     Feldern aufgefüllt und zu lange abgeschnitten; die betroffenen Zeilen liefert
     *                     {@see Document::inconsistentRows()}.
     * @return Document Das geparste CSV-Dokument
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function fromFileRange(
        string $file,
        int $fromLine,
        int $toLine,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $includeHeader = true,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null,
        bool $strict = true
    ): Document {
        if ($fromLine > $toLine) {
            static::logErrorAndThrow(RuntimeException::class, "Startzeile ($fromLine) darf nicht größer als Endzeile ($toLine) sein");
        }

        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $builder = new CSVDocumentBuilder($delimiter, $enclosure);
        $expectedFields = null;
        $deviations = [];

        // Header aus Zeile 1 lesen wenn gewünscht und Startzeile > 1
        if ($includeHeader && $fromLine > 1) {
            $headerGen = self::createLinesGenerator($file, false, 1, $detectEncoding, $sourceEncoding);
            foreach ($headerGen as $headerLine) {
                $header = self::parseHeaderLine($headerLine, $delimiter, $enclosure, 1);
                $builder->setHeader($header);
                $expectedFields = $header->countFields();
                break; // Nur erste Zeile
            }
        }

        // Datenzeilen aus dem Bereich lesen
        $linesGenerator = self::createLinesGenerator($file, false, $fromLine, $detectEncoding, $sourceEncoding);

        $headerParsed = !$includeHeader || $fromLine > 1;
        $rowCount = 0;
        $maxRows = $toLine - $fromLine + 1;

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure, $fromLine - 1) as $lineNumber => $logicalLine) {
            if ($lineNumber > $toLine) {
                break;
            }

            if (!$headerParsed) {
                $header = self::parseHeaderLine($logicalLine, $delimiter, $enclosure, $lineNumber);
                $builder->setHeader($header);
                $expectedFields = $header->countFields();
                $headerParsed = true;
                continue;
            }

            $row = self::parseDataLine($logicalLine, $delimiter, $enclosure, $lineNumber);
            $expectedFields ??= $row->countFields();
            $builder->addRow(self::alignRow($row, $expectedFields, $lineNumber, $strict, $deviations));
            $rowCount++;

            if ($rowCount >= $maxRows) {
                break;
            }
        }

        $result = self::finishDocument($builder, $expectedFields, $deviations, $strict);

        if ($result->countRows() === 0 && !$result->hasHeader()) {
            static::logErrorAndThrow(RuntimeException::class, "Keine Zeilen im angegebenen Bereich gefunden: $file (Zeilen $fromLine-$toLine)");
        }

        return $result;
    }

    /**
     * Streaming-Generator für große CSV-Dateien.
     * Liefert DataLine-Objekte einzeln, ohne die gesamte Datei in den Speicher zu laden.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist (wird übersprungen)
     * @param bool $skipEmpty Leere Zeilen überspringen
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @return Generator<int, DataLine> Generator, der DataLine-Objekte liefert
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function streamRows(
        string $file,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        bool $skipEmpty = false,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null
    ): Generator {
        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $linesGenerator = self::createLinesGenerator($file, $skipEmpty, 1, $detectEncoding, $sourceEncoding);

        $headerSkipped = !$hasHeader;

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure) as $lineNumber => $logicalLine) {
            if (!$headerSkipped) {
                $headerSkipped = true;
                continue;
            }

            yield $lineNumber => self::parseDataLine($logicalLine, $delimiter, $enclosure, $lineNumber);
        }
    }

    /**
     * Streaming-Generator der sowohl Header als auch DataLines liefert.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist
     * @param bool $skipEmpty Leere Zeilen überspringen
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @return Generator<int, HeaderLine|DataLine> Generator mit Header (Index 0) und DataLines
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function streamAll(
        string $file,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        bool $skipEmpty = false,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null
    ): Generator {
        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $linesGenerator = self::createLinesGenerator($file, $skipEmpty, 1, $detectEncoding, $sourceEncoding);

        $headerYielded = !$hasHeader;

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure) as $lineNumber => $logicalLine) {
            if (!$headerYielded) {
                yield 0 => self::parseHeaderLine($logicalLine, $delimiter, $enclosure, $lineNumber);
                $headerYielded = true;
            } else {
                yield $lineNumber => self::parseDataLine($logicalLine, $delimiter, $enclosure, $lineNumber);
            }
        }
    }

    /**
     * Liest nur den Header einer CSV-Datei.
     * Speichereffizient: Liest nur die erste Zeile.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @return HeaderLine Der Header der CSV-Datei
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function readHeader(
        string $file,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null
    ): HeaderLine {
        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $linesGenerator = self::createLinesGenerator($file, false, 1, $detectEncoding, $sourceEncoding);

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure) as $logicalLine) {
            return self::parseHeaderLine($logicalLine, $delimiter, $enclosure, 1);
        }

        static::logErrorAndThrow(RuntimeException::class, "Keine Header-Zeile in CSV-Datei gefunden: $file");
    }

    /**
     * Verarbeitet eine große CSV-Datei in Batches.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param callable $callback Callback: function(array<DataLine> $batch, int $batchNumber): void
     * @param int $batchSize Anzahl der Zeilen pro Batch (Standard: 1000)
     * @param string $delimiter CSV-Trennzeichen
     * @param string $enclosure CSV-Textbegrenzer
     * @param bool $hasHeader Ob ein Header vorhanden ist
     * @param bool $detectEncoding Automatische Encoding-Erkennung aktivieren
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @return int Gesamtzahl der verarbeiteten Zeilen
     * @throws RuntimeException Bei Dateizugriffs- oder Parsing-Fehlern
     */
    public static function processBatches(
        string $file,
        callable $callback,
        int $batchSize = 1000,
        string $delimiter = LineInterface::DEFAULT_DELIMITER,
        string $enclosure = FieldInterface::DEFAULT_ENCLOSURE,
        bool $hasHeader = true,
        bool $detectEncoding = true,
        ?string $sourceEncoding = null
    ): int {
        $batch = [];
        $batchNumber = 0;
        $totalRows = 0;

        foreach (self::streamRows($file, $delimiter, $enclosure, $hasHeader, true, $detectEncoding, $sourceEncoding) as $row) {
            $batch[] = $row;
            $totalRows++;

            if (count($batch) >= $batchSize) {
                $batchNumber++;
                $callback($batch, $batchNumber);
                $batch = [];
            }
        }

        // Letzten Batch verarbeiten
        if (!empty($batch)) {
            $batchNumber++;
            $callback($batch, $batchNumber);
        }

        static::logInfo("CSV-Datei verarbeitet: $totalRows Zeilen in $batchNumber Batches");
        return $totalRows;
    }

    /**
     * Zählt die Zeilen einer CSV-Datei ohne sie vollständig zu laden.
     * Berücksichtigt Multi-Line-Felder in gequoteten Bereichen.
     *
     * @param string $file Der Pfad zur CSV-Datei
     * @param bool $hasHeader Ob ein Header vorhanden ist (wird nicht mitgezählt)
     * @param bool $skipEmpty Leere Zeilen nicht mitzählen
     * @param string $enclosure Enclosure-Zeichen für Multi-Line-Erkennung
     * @param string $delimiter Trennzeichen; nur nötig, wenn es keines der gängigen ist
     *                          ({@see StringHelper::DEFAULT_DELIMITERS} gelten immer als Feldanfang)
     * @return int Anzahl der Datenzeilen
     * @throws RuntimeException Bei Dateizugriffs-Fehlern
     */
    public static function countRows(string $file, bool $hasHeader = true, bool $skipEmpty = true, string $enclosure = FieldInterface::DEFAULT_ENCLOSURE, string $delimiter = LineInterface::DEFAULT_DELIMITER): int {
        if (!File::isReadable($file)) {
            static::logErrorAndThrow(RuntimeException::class, "CSV-Datei nicht lesbar: $file");
        }

        $count = 0;
        $linesGenerator = File::readLines($file, $skipEmpty);
        $headerSkipped = !$hasHeader;

        foreach (self::resolveLogicalLines($linesGenerator, $delimiter, $enclosure) as $logicalLine) {
            if (!$headerSkipped) {
                $headerSkipped = true;
                continue;
            }
            $count++;
        }

        return $count;
    }

    // ===== Private Hilfsmethoden =====

    /**
     * Löst physische Zeilen in logische CSV-Zeilen auf (Multi-Line-Feld-Handling).
     *
     * Zusammengefasst wird wie in {@see StringHelper::iterateLogicalLines()}: Nur ein Enclosure am
     * Feldanfang öffnet ein mehrzeiliges Feld. Ein Zollzeichen im Text (`Rohr 1/2";5`) betrifft
     * damit seine eigene Zeile und nicht den Rest der Datei. Leere logische Zeilen werden
     * übersprungen.
     *
     * @param Generator<string> $rawLines Generator der physischen Zeilen
     * @param string $delimiter Trennzeichen
     * @param string $enclosure Enclosure-Zeichen
     * @param int $lineOffset Offset für die Zeilennummerierung (Standard: 0)
     * @return Generator<int, string> Generator: Nummer der ersten physischen Zeile => logische Zeile
     * @throws DocumentLimitExceededException Wenn ein Datensatz {@see self::MAX_RECORD_BYTES} überschreitet
     */
    private static function resolveLogicalLines(Generator $rawLines, string $delimiter, string $enclosure, int $lineOffset = 0): Generator {
        $lineNumber = $lineOffset;
        $firstLine = $lineOffset + 1;
        $bytes = 0;

        $counted = (static function () use ($rawLines, &$lineNumber, &$firstLine, &$bytes): Generator {
            foreach ($rawLines as $line) {
                $lineNumber++;
                $bytes += strlen($line) + 1;
                if ($bytes > self::MAX_RECORD_BYTES && $lineNumber > $firstLine) {
                    $message = "CSV-Datensatz ab Zeile $firstLine ist länger als " . self::MAX_RECORD_BYTES . ' Bytes (fehlt das schließende Anführungszeichen?)';
                    static::logError($message);

                    throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_BYTES, self::MAX_RECORD_BYTES);
                }
                yield $line;
            }
        })();

        foreach (StringHelper::iterateLogicalLines($counted, $delimiter, $enclosure) as $logicalLine) {
            if (trim($logicalLine) !== '') {
                yield $firstLine => $logicalLine;
            }
            $firstLine = $lineNumber + 1;
            $bytes = 0;
        }
    }

    /**
     * Erstellt einen Generator für zeilenweises Lesen mit Encoding-Konvertierung.
     *
     * @param string $file Dateipfad
     * @param bool $skipEmpty Leere Zeilen überspringen
     * @param int $startLine Startzeile (1-basiert)
     * @param bool $detectEncoding Automatische Encoding-Erkennung
     * @param string|null $sourceEncoding Explizites Quell-Encoding
     * @return Generator<string>
     */
    private static function createLinesGenerator(
        string $file,
        bool $skipEmpty,
        int $startLine,
        bool $detectEncoding,
        ?string $sourceEncoding
    ): Generator {
        if ($sourceEncoding !== null) {
            return File::readLinesAsUtf8($file, $skipEmpty, null, $startLine, $sourceEncoding);
        }

        if ($detectEncoding) {
            return File::readLinesAsUtf8($file, $skipEmpty, null, $startLine);
        }

        return File::readLines($file, $skipEmpty, null, $startLine);
    }

    /**
     * Parst eine Header-Zeile mit Fehlerbehandlung.
     *
     * @param string $line Die Zeile
     * @param string $delimiter Delimiter
     * @param string $enclosure Enclosure
     * @param int $lineNumber Zeilennummer für Fehlermeldungen
     * @param bool $literalQuotes Enclosure mitten im ungequoteten Feld ist ein Zeichen
     * @throws RuntimeException Bei Parsing-Fehlern
     */
    private static function parseHeaderLine(string $line, string $delimiter, string $enclosure, int $lineNumber, bool $literalQuotes = false): HeaderLine {
        try {
            if ($literalQuotes) {
                return new HeaderLine(StringHelper::parseLineToFields($line, $delimiter, $enclosure, true), $delimiter, $enclosure);
            }

            return HeaderLine::fromString($line, $delimiter, $enclosure);
        } catch (Throwable $e) {
            static::logErrorAndThrow(RuntimeException::class, "Fehler beim Parsen der Header-Zeile $lineNumber: " . $e->getMessage());
        }
    }

    /**
     * Parst eine Daten-Zeile mit Fehlerbehandlung.
     *
     * @param string $line Die Zeile
     * @param string $delimiter Delimiter
     * @param string $enclosure Enclosure
     * @param int $lineNumber Zeilennummer für Fehlermeldungen
     * @param bool $literalQuotes Enclosure mitten im ungequoteten Feld ist ein Zeichen
     * @throws RuntimeException Bei Parsing-Fehlern
     */
    private static function parseDataLine(string $line, string $delimiter, string $enclosure, int $lineNumber, bool $literalQuotes = false): DataLine {
        try {
            if ($literalQuotes) {
                return new DataLine(StringHelper::parseLineToFields($line, $delimiter, $enclosure, true), $delimiter, $enclosure);
            }

            return DataLine::fromString($line, $delimiter, $enclosure);
        } catch (Throwable $e) {
            static::logErrorAndThrow(RuntimeException::class, "Fehler beim Parsen der Zeile $lineNumber: " . $e->getMessage());
        }
    }

    /**
     * Gleicht eine Datenzeile an die erwartete Feldzahl an bzw. protokolliert die Abweichung.
     *
     * Im strikten Modus wird die Zeile unverändert übernommen und nur die Abweichung
     * vermerkt (die Exception folgt gesammelt in {@see finishDocument()}). Im toleranten
     * Modus werden fehlende Felder leer aufgefüllt und überzählige abgeschnitten.
     *
     * @param DataLine $row Die geparste Zeile
     * @param int $expected Erwartete Feldzahl (Header bzw. erste Datenzeile)
     * @param int $lineNumber Quell-Zeilennummer (1-basiert, inkl. Header)
     * @param bool $strict Strikter Modus (keine Reparatur)
     * @param array<int, int> $deviations Sammelt Zeilennummer => gefundene Feldzahl (wird ergänzt)
     * @return DataLine Die (ggf. angeglichene) Zeile
     */
    private static function alignRow(DataLine $row, int $expected, int $lineNumber, bool $strict, array &$deviations): DataLine {
        $found = $row->countFields();
        if ($found === $expected) {
            return $row;
        }

        $deviations[$lineNumber] = $found;
        if ($strict) {
            return $row;
        }

        $fields = $row->getFields();
        $fields = $found > $expected
            ? array_slice($fields, 0, $expected)
            : array_merge($fields, array_fill(0, $expected - $found, ''));

        return new DataLine($fields, $row->getDelimiter(), $row->getEnclosure());
    }

    /**
     * Baut das Dokument und wertet die gesammelten Feldzahl-Abweichungen aus:
     * strikt -> RuntimeException mit den ersten Zeilennummern, tolerant -> Zeilen im Dokument vermerken.
     *
     * @param array<int, int> $deviations Zeilennummer => gefundene Feldzahl
     * @throws RuntimeException Im strikten Modus bei Abweichungen
     */
    private static function finishDocument(CSVDocumentBuilder $builder, ?int $expectedFields, array $deviations, bool $strict): Document {
        if ($deviations !== [] && $strict) {
            $parts = [];
            foreach (array_slice($deviations, 0, self::MAX_REPORTED_DEVIATIONS, true) as $lineNumber => $found) {
                $parts[] = "Zeile $lineNumber: $found";
            }
            $more = count($deviations) - count($parts);
            $suffix = $more > 0 ? " … und $more weitere" : '';

            static::logErrorAndThrow(RuntimeException::class, sprintf(
                'Inkonsistente CSV-Daten: Ungleiche Anzahl an Feldern in den Zeilen (erwartet: %d Felder; gefunden: %s%s)',
                $expectedFields ?? 0,
                implode(', ', $parts),
                $suffix
            ));
        }

        $result = $builder->build();
        if ($deviations !== []) {
            $result->markRepairedRows($deviations);
        }

        return $result;
    }
}
