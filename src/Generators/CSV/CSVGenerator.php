<?php
/*
 * Created on   : Wed Jan 01 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CSVGenerator.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Generators\CSV;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use CommonToolkit\Entities\CSV\{ColumnWidthConfig, DataLine, Document, HeaderLine};
use CommonToolkit\Helper\Data\CSV\StringHelper as CsvStringHelper;
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\FileSystem\File;
use InvalidArgumentException;

/**
 * Generator für CSV-Dokumente.
 *
 * Wandelt Document-Objekte in CSV-Strings um mit Unterstützung für:
 * - Benutzerdefinierte Trennzeichen und Einschlusszeichen
 * - Spaltenbreiten-Konfiguration
 * - Encoding-Konvertierung
 * - BOM-Unterstützung
 */
class CSVGenerator extends HelperAbstract {
    /** Standard-Zeilentrennzeichen */
    protected const LINE_SEPARATOR = "\n";

    /**
     * Generiert einen CSV-String aus einem Document.
     *
     * @param Document $document Das CSV-Dokument
     * @param string|null $delimiter Das Trennzeichen. Wenn null, wird das Dokument-Trennzeichen verwendet.
     * @param string|null $enclosure Das Einschlusszeichen. Wenn null, wird das Dokument-Einschlusszeichen verwendet.
     * @param int|null $enclosureRepeat Die Anzahl der Enclosure-Wiederholungen.
     * @param string|null $targetEncoding Das Ziel-Encoding. Wenn null, wird das Dokument-Encoding verwendet.
     * @param bool $includeHeader Ob der Header mit ausgegeben werden soll. Standard: true.
     * @param bool $encodeValues RFC-4180-sichere Ausgabe-Encodierung je Feld (Standard: true):
     *                           bedingtes Quoting + Verdopplung eingebetteter Enclosures.
     *                           false = bisheriges round-trip-Verhalten (reproduziert das beim
     *                           Parsen erkannte Quoting; für format-exakte Wiedergabe).
     * @param bool|null $guardFormulaInjection Ob Formeln entschärft werden (CWE-1236). Wenn null, gilt
     *                           {@see Document::setGuardFormulaInjection()}. Nur mit $encodeValues.
     * @param list<string>|null $formulaPrefixes Eigene Präfixliste. Wenn null, gilt die des Dokuments.
     * @return string Der generierte CSV-String
     * @throws InvalidArgumentException Wenn entschärft werden soll, die Werte aber unverändert wiedergegeben werden
     */
    public function generate(
        Document $document,
        ?string $delimiter = null,
        ?string $enclosure = null,
        ?int $enclosureRepeat = null,
        ?string $targetEncoding = null,
        bool $includeHeader = true,
        bool $encodeValues = true,
        ?bool $guardFormulaInjection = null,
        ?array $formulaPrefixes = null
    ): string {
        $prefixes = null;
        if ($guardFormulaInjection ?? $document->getGuardFormulaInjection()) {
            if (!$encodeValues) {
                self::logErrorAndThrow(InvalidArgumentException::class, 'Formeln lassen sich nur mit encodeValues=true entschärfen');
            }
            $prefixes = $formulaPrefixes ?? $document->getFormulaPrefixes() ?? CsvStringHelper::FORMULA_PREFIXES;
        }
        $delimiter ??= $document->getDelimiter();
        $enclosure ??= $document->getEnclosure();
        $targetEncoding ??= $document->getEncoding();
        $columnWidthConfig = $document->getColumnWidthConfig();

        $lines = [];

        // Header generieren (ohne Spaltenbreiten-Kürzung)
        $header = $document->getHeader();
        if ($header !== null && $includeHeader) {
            $lines[] = $encodeValues
                ? $this->generateLineEncoded($header, $delimiter, $enclosure, formulaPrefixes: $prefixes)
                : $this->generateLineWithEnclosureRepeat($header, $delimiter, $enclosure, $enclosureRepeat);
        }

        // Datenzeilen generieren
        foreach ($document->getRows() as $row) {
            if ($encodeValues) {
                $lines[] = $this->generateLineEncoded($row, $delimiter, $enclosure, $columnWidthConfig, $header, $prefixes);
            } elseif ($columnWidthConfig !== null) {
                $lines[] = $this->generateLineWithColumnWidth(
                    $row,
                    $header,
                    $columnWidthConfig,
                    $delimiter,
                    $enclosure
                );
            } else {
                $lines[] = $this->generateLineWithEnclosureRepeat($row, $delimiter, $enclosure, $enclosureRepeat);
            }
        }

        $result = implode(self::LINE_SEPARATOR, $lines);

        // Encoding-Konvertierung
        return $this->convertEncoding($result, $targetEncoding);
    }

    /**
     * Generiert eine CSV-Zeile mit optionalem Enclosure-Repeat.
     * Erzeugt bei Bedarf temporäre Felder statt das Quelldokument zu mutieren.
     *
     * @param HeaderLine|DataLine $line Die Zeile
     * @param string $delimiter Das Trennzeichen
     * @param string $enclosure Das Einschlusszeichen
     * @param int|null $enclosureRepeat Optionale Enclosure-Wiederholungen
     * @return string Die formatierte CSV-Zeile
     */
    protected function generateLineWithEnclosureRepeat(HeaderLine|DataLine $line, string $delimiter, string $enclosure, ?int $enclosureRepeat = null): string {
        if ($enclosureRepeat === null) {
            return $line->toString($delimiter, $enclosure);
        }

        $parts = [];
        foreach ($line->getFields() as $field) {
            $tempField = clone $field;
            $tempField->setEnclosureRepeat($enclosureRepeat);
            $parts[] = $tempField->toString($enclosure);
        }

        return implode($delimiter, $parts);
    }

    /**
     * Generiert eine CSV-Zeile.
     *
     * @param HeaderLine|DataLine $line Die Zeile
     * @param string $delimiter Das Trennzeichen
     * @param string $enclosure Das Einschlusszeichen
     * @return string Die formatierte CSV-Zeile
     */
    protected function generateLine(HeaderLine|DataLine $line, string $delimiter, string $enclosure): string {
        return $line->toString($delimiter, $enclosure);
    }

    /**
     * Generiert eine CSV-Zeile im Ausgabe-Encode-Modus (Serialisierung frisch
     * erzeugter Werte): jeder Feldwert wird über {@see StringHelper::encodeField()}
     * nach RFC 4180 encodiert — bedingtes Quoting bei Trennzeichen/Enclosure/
     * Zeilenumbruch plus Verdopplung eingebetteter Enclosures, unabhängig davon,
     * ob das Feld beim Parsen als quoted markiert war. Gegenstück zum
     * round-trip-orientierten {@see generateLine()}. Ein gelesenes Feld geht mit
     * seinem Inhalt ein, damit `"5"" Rohr"` nicht doppelt kodiert wird. Optionale
     * ColumnWidth-Kürzung wird vor dem Encoden angewandt.
     *
     * @param list<string>|null $formulaPrefixes Präfixe, vor die ein Apostroph kommt (null = keine)
     */
    protected function generateLineEncoded(HeaderLine|DataLine $line, string $delimiter, string $enclosure, ?ColumnWidthConfig $config = null, ?HeaderLine $header = null, ?array $formulaPrefixes = null): string {
        $parts = [];
        foreach ($line->getFields() as $index => $field) {
            $value = $field->getDecodedValue();
            if ($config !== null) {
                $columnKey = $this->getColumnKey($header, $index, $config);
                if ($config->hasWidthConfig($columnKey)) {
                    $value = $config->truncateValue($value, $columnKey);
                }
            }
            if ($formulaPrefixes !== null) {
                $value = CsvStringHelper::neutralizeFormulaInjection($value, $formulaPrefixes);
            }
            $parts[] = CsvStringHelper::encodeField($value, $delimiter, $enclosure);
        }

        return implode($delimiter, $parts);
    }

    /**
     * Generiert eine CSV-Zeile mit Spaltenbreiten-Verarbeitung.
     *
     * @param DataLine $row Die Datenzeile
     * @param HeaderLine|null $header Der Header (für Spaltennamen)
     * @param ColumnWidthConfig $config Die Spaltenbreiten-Konfiguration
     * @param string $delimiter Das Trennzeichen
     * @param string $enclosure Das Einschlusszeichen
     * @return string Die formatierte CSV-Zeile
     */
    protected function generateLineWithColumnWidth(
        DataLine $row,
        ?HeaderLine $header,
        ColumnWidthConfig $config,
        string $delimiter,
        string $enclosure
    ): string {
        $parts = [];

        foreach ($row->getFields() as $index => $field) {
            $columnKey = $this->getColumnKey($header, $index, $config);
            $value = $field->getValue();

            // ColumnWidthConfig kümmert sich um Kürzung UND Padding
            if ($config->hasWidthConfig($columnKey)) {
                $processedValue = $config->truncateValue($value, $columnKey);

                if ($processedValue !== $value) {
                    // Wert wurde modifiziert - temporäres Field erstellen
                    $tempField = clone $field;
                    $tempField->setValue($processedValue);
                    $parts[] = $tempField->toString($enclosure);
                } else {
                    $parts[] = $field->toString($enclosure);
                }
            } else {
                $parts[] = $field->toString($enclosure);
            }
        }

        return implode($delimiter, $parts);
    }

    /**
     * Bestimmt den Spalten-Key für einen Field-Index.
     *
     * Bei vorhandenem Header hat der Spaltenname Vorrang; ist für ihn keine
     * explizite Breite konfiguriert, wohl aber für den Index, wird der Index
     * verwendet (Config erlaubt beides, siehe docs/CSV-Spaltenbreiten.md).
     *
     * @param HeaderLine|null $header Der Header
     * @param int $index Field-Index
     * @param ColumnWidthConfig|null $config Optionale Breiten-Konfiguration für den Namen/Index-Fallback
     * @return string|int Spaltenname (falls Header vorhanden) oder Index
     */
    protected function getColumnKey(?HeaderLine $header, int $index, ?ColumnWidthConfig $config = null): string|int {
        $name = null;
        if ($header !== null) {
            $headerField = $header->getField($index);
            if ($headerField !== null) {
                $name = $headerField->getValue();
            }
        }

        if ($name === null) {
            return $index;
        }

        if ($config !== null && !$config->hasExplicitWidth($name) && $config->hasExplicitWidth($index)) {
            return $index;
        }

        return $name;
    }

    /**
     * Konvertiert den String in das Ziel-Encoding.
     *
     * @param string $content Der Inhalt
     * @param string $targetEncoding Das Ziel-Encoding
     * @return string Der konvertierte String
     */
    protected function convertEncoding(string $content, string $targetEncoding): string {
        if ($targetEncoding !== Document::DEFAULT_ENCODING) {
            return StringHelper::convertEncoding($content, Document::DEFAULT_ENCODING, $targetEncoding);
        }

        return $content;
    }

    /**
     * Generiert einen CSV-String mit BOM (Byte Order Mark).
     *
     * @param Document $document Das CSV-Dokument
     * @param string|null $targetEncoding Das Ziel-Encoding
     * @param string|null $delimiter Das Trennzeichen
     * @param string|null $enclosure Das Einschlusszeichen
     * @param bool|null $guardFormulaInjection Ob Formeln entschärft werden (CWE-1236). Wenn null, gilt
     *                           {@see Document::setGuardFormulaInjection()}. Nur mit $encodeValues.
     * @param list<string>|null $formulaPrefixes Eigene Präfixliste. Wenn null, gilt die des Dokuments.
     * @return string Der CSV-String mit BOM
     */
    public function generateWithBom(
        Document $document,
        ?string $targetEncoding = null,
        ?string $delimiter = null,
        ?string $enclosure = null,
        bool $encodeValues = true,
        ?bool $guardFormulaInjection = null,
        ?array $formulaPrefixes = null
    ): string {
        $targetEncoding ??= $document->getEncoding();
        $csv = $this->generate($document, $delimiter, $enclosure, null, $targetEncoding, true, $encodeValues, $guardFormulaInjection, $formulaPrefixes);

        $bom = StringHelper::getBomForEncoding($targetEncoding);
        if ($bom !== null) {
            return $bom . $csv;
        }

        return $csv;
    }

    /**
     * Schreibt das CSV-Dokument in eine Datei.
     *
     * @param Document $document Das CSV-Dokument
     * @param string $file Der Pfad zur Zieldatei
     * @param string|null $delimiter Das Trennzeichen
     * @param string|null $enclosure Das Einschlusszeichen
     * @param int|null $enclosureRepeat Die Anzahl der Enclosure-Wiederholungen
     * @param string|null $targetEncoding Das Ziel-Encoding
     * @param bool $withBom Ob ein BOM geschrieben werden soll
     * @param bool $includeHeader Ob der Header mit ausgegeben werden soll
     * @param bool|null $guardFormulaInjection Ob Formeln entschärft werden (CWE-1236). Wenn null, gilt
     *                           {@see Document::setGuardFormulaInjection()}. Nur mit $encodeValues.
     * @param list<string>|null $formulaPrefixes Eigene Präfixliste. Wenn null, gilt die des Dokuments.
     */
    public function toFile(
        Document $document,
        string $file,
        ?string $delimiter = null,
        ?string $enclosure = null,
        ?int $enclosureRepeat = null,
        ?string $targetEncoding = null,
        bool $withBom = true,
        bool $includeHeader = true,
        bool $encodeValues = true,
        ?bool $guardFormulaInjection = null,
        ?array $formulaPrefixes = null
    ): void {
        $targetEncoding ??= $document->getEncoding();

        if ($withBom) {
            $csv = $this->generateWithBom($document, $targetEncoding, $delimiter, $enclosure, $encodeValues, $guardFormulaInjection, $formulaPrefixes);
        } else {
            $csv = $this->generate($document, $delimiter, $enclosure, $enclosureRepeat, $targetEncoding, $includeHeader, $encodeValues, $guardFormulaInjection, $formulaPrefixes);
        }

        File::write($file, $csv);
    }
}
