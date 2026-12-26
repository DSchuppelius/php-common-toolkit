<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XLSXDocumentParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use CommonToolkit\Entities\XLSX\{Cell, Document, Row, Sheet};
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Helper\Data\XmlHelper;
use CommonToolkit\Helper\FileSystem\File;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Parser für XLSX-Dateien (Office Open XML Format).
 * Analog zu CSVDocumentParser.
 */
class XLSXDocumentParser extends HelperAbstract {
    /**
     * Standard-Obergrenze für die Summe der entpackten Größen aller ZIP-Einträge (256 MiB).
     * Schutz gegen ZIP-Bomben: geprüft anhand der Central-Directory-Angaben, bevor ein
     * Eintrag entpackt wird, und erneut an der tatsächlich gelesenen Länge.
     */
    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 256 * 1024 * 1024;

    /** Standard für die Zeilenbegrenzung je Blatt: null = unbegrenzt. */
    public const DEFAULT_MAX_ROWS = null;

    /** Letzte Spalte eines Blatts (XFD), 0-basiert. */
    private const MAX_COLUMN_INDEX = 16383;

    /**
     * Höchstzahl leerer Zellen je Mappe, die Lücken zwischen den Werten füllen: Eine einzige Zelle in
     * Spalte XFD ergibt 16383 davon. Gilt nicht, wenn die Größengrenze bewusst abgeschaltet ist.
     */
    private const MAX_PADDED_CELLS = 10_000_000;

    /**
     * So viele Byte XML braucht eine Zelle mit Wert mindestens (`<c r="A1"><v>1</v></c>`). Daraus folgt
     * die Höchstzahl der Elemente je Mappe: Leere Elemente (`<c/>`) belegen im Speicher das
     * Dreißigfache ihrer Größe, eine Mappe mit Werten erreicht die Zahl nicht.
     */
    private const MIN_BYTES_PER_ITEM = 24;

    /** Eine Zeile belegt mit ihrer Zellenliste so viel wie vier Zellen. */
    private const ITEMS_PER_ROW = 4;

    /** Untergrenze der Höchstzahl, damit eine eng gesetzte Größengrenze keine knapp geschriebene Mappe abweist. */
    private const MIN_ITEM_LIMIT = 1_000_000;

    /**
     * So viel bleibt bis zum `memory_limit` frei, höchstens aber ein Sechzehntel davon: für den längsten
     * Text am Stück, den libxml liefert (10 MB), und den Verschnitt der Speicherverwaltung.
     */
    private const MEMORY_RESERVE = 16 * 1024 * 1024;

    /** Ab dieser Größe holt PHP Speicher am Stück vom System, statt freie Teile zu nutzen. */
    private const MEMORY_CHUNK = 2 * 1024 * 1024;

    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PACKAGE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @var array<int, string> Shared Strings Cache */
    protected array $sharedStrings = [];

    /** @var array<int, string> Number Formats Cache */
    protected array $numberFormats = [];

    /** @var array<int, int> Cell Styles -> Number Format Mapping */
    protected array $cellStyles = [];

    /** Obergrenze für die entpackte Gesamtgröße des aktuellen Archivs (null = unbegrenzt). */
    protected ?int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES;

    /** Obergrenze für Datenzeilen je Blatt (null = unbegrenzt). */
    protected ?int $maxRows = self::DEFAULT_MAX_ROWS;

    /** Dateiname (ohne Pfad) des aktuellen Archivs für Fehlermeldungen. */
    protected string $archiveName = '';

    /** Aufgefüllte leere Zellen der Mappe. */
    private int $paddedCells = 0;

    /** Gelesene Zeilen, Zellen, Texte, Formate und Verzeichniseinträge der Mappe. */
    private int $items = 0;

    /** `memory_limit` in Byte; null = keines. */
    private ?int $memoryLimit = null;

    private ?Cell $emptyCell = null;

    /** Gelesene XML-Knoten ({@see advance()}). */
    private int $readNodes = 0;

    /**
     * Parst eine XLSX-Datei in ein XLSX-Document.
     *
     * @param string    $file                 Der Pfad zur XLSX-Datei
     * @param bool      $hasHeader            Ob die erste Zeile als Header interpretiert werden soll
     * @param int|null  $sheetIndex           Nur ein bestimmtes Sheet laden (0-basiert), null = alle
     * @param int|null  $maxUncompressedBytes Obergrenze für die Summe der entpackten Größen aller
     *                                        ZIP-Einträge (Standard: {@see DEFAULT_MAX_UNCOMPRESSED_BYTES}
     *                                        = 256 MiB); null = unbegrenzt (bewusster Opt-out)
     * @param int|null  $maxRows              Obergrenze für Datenzeilen je Blatt (ohne Header);
     *                                        null = unbegrenzt. Überschreitung wirft, kürzt nicht still.
     * @return Document Das geparste XLSX-Dokument
     * @throws InvalidArgumentException Wenn eine Grenze <= 0 ist
     * @throws MalformedDocumentException Wenn ein XML-Teil beschädigt ist, eine DOCTYPE hat, ein genanntes Blatt fehlt
     *                                    oder eine Zeile hinter Spalte XFD reicht
     * @throws DocumentLimitExceededException Wenn eine Grenze überschritten ist, die Mappe aus zu vielen Elementen
     *                                        besteht, zu dünn besetzt ist oder nicht in das `memory_limit` passt
     * @throws RuntimeException Bei Dateizugriffsfehlern
     */
    public static function fromFile(
        string $file,
        bool $hasHeader = true,
        ?int $sheetIndex = null,
        ?int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        ?int $maxRows = self::DEFAULT_MAX_ROWS
    ): Document {
        if ($maxUncompressedBytes !== null && $maxUncompressedBytes <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxUncompressedBytes muss > 0 sein (oder null für unbegrenzt), erhalten: $maxUncompressedBytes");
        }
        if ($maxRows !== null && $maxRows <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxRows muss > 0 sein (oder null für unbegrenzt), erhalten: $maxRows");
        }

        $file = File::resolveFile($file);

        return self::parseWithLimits($file, basename($file), $hasHeader, $sheetIndex, $maxUncompressedBytes, $maxRows);
    }

    /**
     * Wie {@see fromFile()}, aber aus einem Binärstring (Upload im Speicher,
     * Mail-Anhang, API-Antwort) — ohne Temp-Datei-Verwaltung beim Aufrufer.
     *
     * @param string $bytes Der XLSX-Inhalt.
     * @param bool $hasHeader Ob die erste Zeile Spaltenüberschriften enthält.
     * @param int|null $sheetIndex Index des Arbeitsblatts (null = erstes).
     * @param int|null $maxUncompressedBytes Obergrenze entpackter Bytes (null = unbegrenzt).
     * @param int|null $maxRows Obergrenze der Zeilen (null = unbegrenzt).
     * @param string $documentName Name für Meldungen und Limit-Exceptions.
     * @throws InvalidArgumentException Bei leerem Inhalt oder ungültigen Limits.
     */
    public static function fromString(
        string $bytes,
        bool $hasHeader = true,
        ?int $sheetIndex = null,
        ?int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        ?int $maxRows = self::DEFAULT_MAX_ROWS,
        string $documentName = 'upload.xlsx'
    ): Document {
        if ($bytes === '') {
            self::logErrorAndThrow(InvalidArgumentException::class, 'XLSX-Inhalt ist leer.');
        }
        if ($maxUncompressedBytes !== null && $maxUncompressedBytes <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxUncompressedBytes muss > 0 sein (oder null für unbegrenzt), erhalten: $maxUncompressedBytes");
        }
        if ($maxRows !== null && $maxRows <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxRows muss > 0 sein (oder null für unbegrenzt), erhalten: $maxRows");
        }

        return File::withTemp(
            $bytes,
            static fn (string $path): Document => self::parseWithLimits($path, $documentName, $hasHeader, $sheetIndex, $maxUncompressedBytes, $maxRows),
            'ctk_xlsx_',
            'xlsx',
        );
    }

    private static function parseWithLimits(string $file, string $archiveName, bool $hasHeader, ?int $sheetIndex, ?int $maxUncompressedBytes, ?int $maxRows): Document {
        $parser = new self;
        $parser->maxUncompressedBytes = $maxUncompressedBytes;
        $parser->maxRows = $maxRows;
        $parser->archiveName = $archiveName;
        $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $parser->memoryLimit = $memoryLimit > 0 ? $memoryLimit : null;

        return $parser->parse($file, $hasHeader, $sheetIndex);
    }

    /**
     * Interne Parse-Methode.
     */
    protected function parse(string $file, bool $hasHeader, ?int $sheetIndex): Document {
        $zip = new ZipArchive;

        if ($zip->open($file) !== true) {
            self::logErrorAndThrow(RuntimeException::class, "Kann XLSX-Datei nicht öffnen: $file");
        }

        try {
            // Entpackte Gesamtgröße prüfen, bevor irgendein Eintrag gelesen wird (ZIP-Bomben-Schutz)
            $this->assertUncompressedSizeWithinLimit($zip);

            // Shared Strings laden
            $this->loadSharedStrings($zip);

            // Styles laden (für Datumsformate)
            $this->loadStyles($zip);

            // Metadaten laden
            $metadata = $this->loadMetadata($zip);

            // Workbook laden um Sheet-Namen zu bekommen
            $sheetInfos = $this->loadWorkbook($zip);

            // Sheets parsen
            $sheets = [];
            foreach ($sheetInfos as $idx => $info) {
                if ($sheetIndex !== null && $idx !== $sheetIndex) {
                    continue;
                }

                $sheets[] = $this->parseSheet($zip, $info['path'], $info['name'], $hasHeader, $idx);
            }

            return new Document(
                $sheets,
                $metadata['creator'] ?? null,
                $metadata['title'] ?? null,
                $metadata['description'] ?? null,
                $metadata['created'] ?? null,
                $metadata['modified'] ?? null
            );
        } finally {
            $zip->close();
        }
    }

    /**
     * Prüft die Summe der entpackten Größen aller Archiv-Einträge (Central Directory)
     * gegen die konfigurierte Obergrenze.
     *
     * @throws RuntimeException Wenn die Summe die Grenze überschreitet
     */
    protected function assertUncompressedSizeWithinLimit(ZipArchive $zip): void {
        if ($this->maxUncompressedBytes === null) {
            return;
        }

        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $total += (int) $stat['size'];
            if ($total > $this->maxUncompressedBytes) {
                $this->throwUncompressedLimitExceeded($total);
            }
        }
    }

    /**
     * @throws RuntimeException
     */
    protected function throwUncompressedLimitExceeded(int $actual, ?string $entry = null): never {
        $limit = (int) $this->maxUncompressedBytes;
        $where = $entry !== null ? "Eintrag $entry, " : '';
        $message = "XLSX überschreitet die erlaubte entpackte Größe: $actual > $limit Bytes ({$where}Datei {$this->archiveName})";
        self::logError($message);

        throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_BYTES, $limit, $actual, $this->archiveName);
    }

    /**
     * Lädt die Shared Strings aus dem XLSX-Archiv.
     */
    protected function loadSharedStrings(ZipArchive $zip): void {
        $this->sharedStrings = [];

        $this->readStreamed($zip, 'xl/sharedStrings.xml', function (XMLReader $reader): void {
            while ($this->advance($reader)) {
                if (!$this->isElement($reader, 'si')) {
                    continue;
                }
                $text = '';
                if (!$reader->isEmptyElement) {
                    // Entweder <t> direkt oder <r><t> für Rich Text
                    $depth = $reader->depth;
                    while ($this->advance($reader) && !$this->closes($reader, $depth)) {
                        if ($this->isElement($reader, 't')) {
                            $this->readText($reader, $text);
                        }
                    }
                }
                $this->countItem();
                $this->assertMemory(self::growth(count($this->sharedStrings)));
                $this->sharedStrings[] = self::decodeXstring($text);
            }
        });
    }

    /**
     * Lädt die Styles (für Datumsformate) aus dem XLSX-Archiv.
     */
    protected function loadStyles(ZipArchive $zip): void {
        $this->numberFormats = [];
        $this->cellStyles = [];

        // Standard-Datumsformate nach ECMA-376
        $builtInFormats = [
            14 => 'mm-dd-yy',
            15 => 'd-mmm-yy',
            16 => 'd-mmm',
            17 => 'mmm-yy',
            18 => 'h:mm AM/PM',
            19 => 'h:mm:ss AM/PM',
            20 => 'h:mm',
            21 => 'h:mm:ss',
            22 => 'm/d/yy h:mm',
            45 => 'mm:ss',
            46 => '[h]:mm:ss',
            47 => 'mmss.0',
        ];
        $this->numberFormats = $builtInFormats;

        $this->readStreamed($zip, 'xl/styles.xml', function (XMLReader $reader): void {
            while ($this->advance($reader)) {
                if ($reader->isEmptyElement) {
                    continue;
                }
                $depth = $reader->depth;
                if ($this->isElement($reader, 'numFmts')) {
                    // Custom Number Formats
                    while ($this->nextChild($reader, $depth, 'numFmt')) {
                        $this->countItem();
                        $this->assertMemory(self::growth(count($this->numberFormats), false));
                        $this->numberFormats[(int) $reader->getAttribute('numFmtId')] = (string) $reader->getAttribute('formatCode');
                    }
                } elseif ($this->isElement($reader, 'cellXfs')) {
                    // Cell XFs (Zellformate)
                    while ($this->nextChild($reader, $depth, 'xf')) {
                        $this->countItem();
                        $this->assertMemory(self::growth(count($this->cellStyles)));
                        $this->cellStyles[] = (int) $reader->getAttribute('numFmtId');
                    }
                }
            }
        });
    }

    /**
     * Lädt die Metadaten aus dem XLSX-Archiv.
     *
     * @return array{creator: ?string, title: ?string, description: ?string, created: ?DateTimeImmutable, modified: ?DateTimeImmutable}
     */
    protected function loadMetadata(ZipArchive $zip): array {
        $fields = [
            'http://purl.org/dc/elements/1.1/ creator' => 'creator',
            'http://purl.org/dc/elements/1.1/ title' => 'title',
            'http://purl.org/dc/elements/1.1/ description' => 'description',
            'http://purl.org/dc/terms/ created' => 'created',
            'http://purl.org/dc/terms/ modified' => 'modified',
        ];
        /** @var array<string, string> $values */
        $values = [];

        // Core Properties: Beiwerk - ein beschädigter Eintrag kostet nur die Metadaten
        try {
            $this->readStreamed($zip, 'docProps/core.xml', function (XMLReader $reader) use ($fields, &$values): void {
                while ($this->advance($reader)) {
                    $field = $reader->nodeType === XMLReader::ELEMENT ? $fields["$reader->namespaceURI $reader->localName"] ?? null : null;
                    if ($field !== null && !isset($values[$field])) {
                        $values[$field] = '';
                        $this->readText($reader, $values[$field]);
                    }
                }
            });
        } catch (MalformedDocumentException) {
            $values = [];
        }

        return [
            'creator' => $values['creator'] ?? null,
            'title' => $values['title'] ?? null,
            'description' => $values['description'] ?? null,
            'created' => self::metadataDate($values['created'] ?? null),
            'modified' => self::metadataDate($values['modified'] ?? null),
        ];
    }

    private static function metadataDate(?string $value): ?DateTimeImmutable {
        try {
            return $value === null ? null : new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Lädt die Workbook-Informationen (Sheet-Namen und Pfade).
     *
     * @return array<int, array{name: string, path: string}>
     */
    protected function loadWorkbook(ZipArchive $zip): array {
        // Relationships laden für Sheet-Pfade
        $rels = $this->loadRelationships($zip, 'xl/_rels/workbook.xml.rels');

        /** @var array<string, array{name: string, path: string}> $sheets */
        $sheets = [];
        $found = $this->readStreamed($zip, 'xl/workbook.xml', function (XMLReader $reader) use ($rels, &$sheets): void {
            while ($this->advance($reader)) {
                if (!$this->isElement($reader, 'sheets') || $reader->isEmptyElement) {
                    continue;
                }
                $depth = $reader->depth;
                while ($this->nextChild($reader, $depth, 'sheet')) {
                    $this->countItem();
                    $this->assertMemory(self::growth(count($sheets), false));
                    $id = $reader->getAttributeNs('id', self::NS_RELATIONSHIPS) ?? $reader->getAttribute('r:id');
                    $target = $rels[(string) $id] ?? null;
                    $path = $target === null ? 'xl/worksheets/sheet' . (count($sheets) + 1) . '.xml' : self::partName($target);
                    // Sonst ließe sich ein Blatt beliebig oft lesen, und die Größengrenze zählte es nur einmal.
                    if (isset($sheets[$path])) {
                        $this->rejectEntry('xl/workbook.xml', 'zwei Blätter verweisen auf denselben Eintrag');
                    }
                    $sheets[$path] = ['name' => self::decodeXstring((string) $reader->getAttribute('name')), 'path' => $path];
                }
            }
        });
        if (!$found) {
            self::logErrorAndThrow(RuntimeException::class, 'Workbook.xml nicht gefunden');
        }

        return array_values($sheets);
    }

    /**
     * Name des Eintrags zu einem Ziel aus `xl/_rels/workbook.xml.rels`: ab der Wurzel des Pakets
     * (`/xl/worksheets/sheet1.xml`) oder relativ zu `xl/`.
     */
    private static function partName(string $target): string {
        // `xl/…` ohne führenden Schrägstrich ist falsch adressiert, aber verbreitet.
        $path = str_starts_with($target, '/') || str_starts_with($target, 'xl/') ? $target : "xl/$target";
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Lädt die Relationships aus einer .rels-Datei.
     *
     * @return array<string, string> rId => Target
     */
    protected function loadRelationships(ZipArchive $zip, string $path): array {
        /** @var array<string, string> $rels */
        $rels = [];
        $this->readStreamed($zip, $path, function (XMLReader $reader) use (&$rels): void {
            while ($this->advance($reader)) {
                if ($this->isElement($reader, 'Relationship', self::NS_PACKAGE_RELATIONSHIPS)) {
                    $this->countItem();
                    $this->assertMemory(self::growth(count($rels), false));
                    $rels[(string) $reader->getAttribute('Id')] = (string) $reader->getAttribute('Target');
                }
            }
        });

        return $rels;
    }

    /**
     * Parst ein einzelnes Worksheet. Das Blatt wird gestreamt: Der Speicher
     * wächst mit den gelesenen Zeilen, nicht mit der Größe des XML, und die
     * Zeilengrenze greift schon beim Lesen.
     */
    protected function parseSheet(ZipArchive $zip, string $path, string $name, bool $hasHeader, int $sheetIndex): Sheet {
        $rows = [];
        $header = null;
        $isFirstRow = true;

        $found = $this->readStreamed($zip, $path, function (XMLReader $reader) use (&$rows, &$header, &$isFirstRow, $hasHeader, $name): void {
            while ($this->advance($reader)) {
                if (!$this->isElement($reader, 'sheetData') || $reader->isEmptyElement) {
                    continue;
                }
                $sheetData = $reader->depth;
                while ($this->nextChild($reader, $sheetData, 'row')) {
                    if (!($hasHeader && $isFirstRow) && $this->maxRows !== null && count($rows) >= $this->maxRows) {
                        $this->throwSheetLimitExceeded(DocumentLimitExceededException::KIND_ROWS, $this->maxRows, "XLSX-Blatt '$name' überschreitet die erlaubte Zeilenzahl: mehr als {$this->maxRows} Datenzeilen");
                    }

                    $this->countItem(self::ITEMS_PER_ROW);
                    $this->assertMemory(self::growth(count($rows)));
                    $rowIndex = (int) $reader->getAttribute('r');
                    $row = new Row($this->parseRowCells($reader, $name), $rowIndex);

                    if ($hasHeader && $isFirstRow) {
                        $header = $row;
                    } else {
                        $rows[] = $row;
                    }
                    $isFirstRow = false;
                }
            }
        });
        if (!$found) {
            $this->rejectEntry($path, 'fehlt im Archiv');
        }

        return new Sheet($name, $header, $rows, $sheetIndex);
    }

    /**
     * @throws DocumentLimitExceededException
     */
    private function throwSheetLimitExceeded(string $kind, int $limit, string $message): never {
        $message .= " (Datei {$this->archiveName})";
        self::logError($message);

        throw new DocumentLimitExceededException($message, $kind, $limit, null, $this->archiveName);
    }

    /**
     * Parst die Zellen der Zeile, auf deren Startmarke der Leser steht.
     *
     * @return Cell[]
     */
    protected function parseRowCells(XMLReader $reader, string $sheetName): array {
        if ($reader->isEmptyElement) {
            return [];
        }

        $cells = [];
        $expectedCol = 0;
        $rowDepth = $reader->depth;
        while ($this->nextChild($reader, $rowDepth, 'c')) {
            $this->countItem();
            // Zellreferenz (z.B. "A1", "B2") parsen; ohne sie folgt die Zelle auf die vorige
            $ref = (string) $reader->getAttribute('r');
            $colIndex = $ref === '' ? $expectedCol : $this->columnRefToIndex($ref);
            if ($colIndex > self::MAX_COLUMN_INDEX || count($cells) > self::MAX_COLUMN_INDEX) {
                $message = "XLSX-Blatt '$sheetName' reicht hinter Spalte XFD (Datei {$this->archiveName})";
                self::logError($message);

                throw new MalformedDocumentException($message, $this->archiveName);
            }

            // Leere Zellen für übersprungene Spalten einfügen
            if ($expectedCol < $colIndex) {
                $this->paddedCells += $colIndex - $expectedCol;
                if ($this->maxUncompressedBytes !== null && $this->paddedCells > self::MAX_PADDED_CELLS) {
                    $this->throwSheetLimitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, self::MAX_PADDED_CELLS, "XLSX-Mappe ist zu breit und zu dünn besetzt (Blatt '$sheetName'): mehr als " . self::MAX_PADDED_CELLS . ' leere Zellen zwischen den Werten');
                }
                $empty = $this->emptyCell ??= new Cell(null);
                for (; $expectedCol < $colIndex; $expectedCol++) {
                    $cells[] = $empty;
                }
            }

            $cells[] = $this->parseCell($reader);
            $expectedCol = $colIndex + 1;
        }

        return $cells;
    }

    /**
     * Parst die Zelle, auf deren Startmarke der Leser steht.
     */
    protected function parseCell(XMLReader $reader): Cell {
        $type = (string) $reader->getAttribute('t');
        $style = (string) $reader->getAttribute('s');
        $format = null;

        // Wert (<v>) und erstes <t> (Inline-String) extrahieren
        $value = null;
        $text = null;
        if (!$reader->isEmptyElement) {
            $depth = $reader->depth;
            while ($this->advance($reader) && !$this->closes($reader, $depth)) {
                if ($value === null && $reader->depth === $depth + 1 && $this->isElement($reader, 'v')) {
                    $value = '';
                    $this->readText($reader, $value);
                } elseif ($text === null && $this->isElement($reader, 't')) {
                    $text = '';
                    $this->readText($reader, $text);
                }
            }
        }

        // Format bestimmen
        if ($style !== '') {
            $styleIdx = (int) $style;
            if (isset($this->cellStyles[$styleIdx])) {
                $numFmtId = $this->cellStyles[$styleIdx];
                $format = $this->numberFormats[$numFmtId] ?? null;
            }
        }

        // Typ-spezifische Verarbeitung
        switch ($type) {
            case 's': // Shared String
                $idx = (int) $value;
                $value = $this->sharedStrings[$idx] ?? '';
                break;

            case 'inlineStr': // Inline String
                $value = self::decodeXstring($text ?? '');
                break;

            case 'b': // Boolean
                $value = $value === '1';
                break;

            case 'e': // Error (`#DIV/0!`, `#N/A` …)
                $value = $value === null || $value === '' ? '#ERROR!' : $value;
                break;

            case 'str': // Formula String
                $value = $value === null ? null : self::decodeXstring($value);
                break;

            case 'n': // Number (explizit)
            case '':  // Number (implizit)
            default:
                if ($value !== null && $value !== '') {
                    // Prüfen ob es ein Datum ist
                    if ($this->isDateFormat($format)) {
                        $type = 'd';
                        $value = $this->excelDateToDateTime($value);
                    } elseif (is_numeric($value)) {
                        $type = 'n';
                        $number = $value + 0;
                        // Ziffernfolgen jenseits von int bleiben Text: Als float verlören sie Stellen.
                        $value = is_float($number) && preg_match('/^-?\d+$/', $value) === 1 ? $value : $number;
                    }
                }
                break;
        }

        return new Cell($value, $type ?: null, $format);
    }

    // ===== Grenzen der Mappe =====

    /**
     * Zählt ein gelesenes Element der Mappe über alle Einträge und Blätter hinweg.
     *
     * @param int $weight Speicherbedarf in Zellen
     * @throws DocumentLimitExceededException
     */
    private function countItem(int $weight = 1): void {
        $this->items += $weight;
        if ($this->maxUncompressedBytes === null || $this->items <= self::MIN_ITEM_LIMIT) {
            return;
        }
        $limit = max(self::MIN_ITEM_LIMIT, intdiv($this->maxUncompressedBytes, self::MIN_BYTES_PER_ITEM));
        if ($this->items > $limit) {
            $this->throwSheetLimitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, $limit, "XLSX-Mappe besteht aus zu vielen Elementen (Zeilen, Zellen, Texte, Formate): mehr als $limit");
        }
    }

    /**
     * Bricht ab, bevor das `memory_limit` den ganzen Prozess beendet: Wie viel eine Mappe belegt,
     * zeigt sich erst beim Lesen, und ein Abbruch durch PHP lässt sich nicht fangen.
     *
     * @param int $upcoming Bytes, die als Nächstes am Stück dazukommen
     * @throws DocumentLimitExceededException
     */
    private function assertMemory(int $upcoming = 0): void {
        if ($this->memoryLimit === null) {
            return;
        }
        $reserve = min(self::MEMORY_RESERVE, intdiv($this->memoryLimit, 16));
        if (memory_get_usage() + $upcoming + $reserve > $this->memoryLimit
            || ($upcoming >= self::MEMORY_CHUNK && memory_get_usage(true) + $upcoming > $this->memoryLimit)) {
            $this->throwSheetLimitExceeded(DocumentLimitExceededException::KIND_MEMORY, $this->memoryLimit, "XLSX-Mappe passt nicht in den Arbeitsspeicher: memory_limit {$this->memoryLimit} Bytes");
        }
    }

    /**
     * Bytes, die ein Array mit $count Einträgen für den nächsten braucht: Bei jeder Zweierpotenz
     * verdoppelt es sich. Ein Platz belegt 16 Byte in einer Liste und 36 mit eigenen Schlüsseln.
     */
    private static function growth(int $count, bool $list = true): int {
        return $count > 0 && ($count & ($count - 1)) === 0 ? $count * 2 * ($list ? 16 : 36) : 0;
    }

    // ===== Streaming =====

    /**
     * Liest einen XML-Eintrag des Archivs mit einem Streaming-Leser. Der
     * Eintrag geht über eine Temp-Datei, damit weder das XML noch ein DOM (ein
     * Vielfaches davon) im Speicher liegt.
     *
     * @param callable(XMLReader): void $read Liest über {@see advance()}
     * @return bool false, wenn der Eintrag nicht existiert
     * @throws DocumentLimitExceededException Wenn der Eintrag die Größengrenze überschreitet
     * @throws MalformedDocumentException Wenn der Eintrag beschädigt ist oder eine DOCTYPE hat
     */
    private function readStreamed(ZipArchive $zip, string $name, callable $read): bool {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return false;
        }
        $limit = $this->maxUncompressedBytes;
        if ($limit !== null && $stat['size'] > $limit) {
            $this->throwUncompressedLimitExceeded($stat['size'], $name);
        }

        $source = $zip->getStream($name);
        $path = tempnam(sys_get_temp_dir(), 'ctk_xlsx_');
        if ($source === false || $path === false) {
            self::logErrorAndThrow(RuntimeException::class, "Kann XLSX-Eintrag nicht lesen: $name (Datei {$this->archiveName})");
        }

        $useInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        try {
            // Auch die tatsächliche Länge zählt: Die Angabe im Archiv stammt vom Absender.
            $target = fopen($path, 'wb');
            $length = $target === false ? false : @stream_copy_to_stream($source, $target, $limit === null ? null : $limit + 1);
            if ($target !== false) {
                fclose($target);
            }
            if ($limit !== null && $length > $limit) {
                $this->throwUncompressedLimitExceeded((int) $length, $name);
            }
            if ($length !== $stat['size'] || !@$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                $this->rejectEntry($name, 'unvollständig');
            }

            $read($reader);

            $error = libxml_get_last_error();
            if ($error !== false && $error->level === LIBXML_ERR_FATAL) {
                // Neuere Fassungen von libxml2 lesen voraus und brechen vor dem Knoten der DOCTYPE ab.
                if (XmlHelper::hasDoctype((string) file_get_contents($path, false, null, 0, 65536))) {
                    $this->rejectDoctype();
                }
                $this->rejectEntry($name, 'kein gültiges XML, Zeile ' . $error->line);
            }

            return true;
        } finally {
            @$reader->close();
            fclose($source);
            @unlink($path);
            libxml_clear_errors();
            libxml_use_internal_errors($useInternalErrors);
        }
    }

    /**
     * @throws MalformedDocumentException
     */
    private function rejectEntry(string $name, string $reason): never {
        $message = "XLSX-Eintrag $name ist beschädigt: $reason (Datei {$this->archiveName})";
        self::logError($message);

        throw new MalformedDocumentException($message, $this->archiveName);
    }

    /**
     * @throws MalformedDocumentException
     */
    private function rejectDoctype(): never {
        $message = "XLSX-Datei mit DOCTYPE wird nicht gelesen (Datei {$this->archiveName})";
        self::logError($message);

        throw new MalformedDocumentException($message, $this->archiveName);
    }

    /**
     * Nächster Knoten. OOXML kennt keine DOCTYPE; mit ihr kämen Entities, die
     * wenige Byte auf Gigabyte vervielfachen.
     *
     * @phpstan-impure
     * @throws MalformedDocumentException Bei einer DOCTYPE
     */
    private function advance(XMLReader $reader): bool {
        // Meldungen ohne Folgen (etwa ein nicht deklarierter Präfix) sammelt libxml unbegrenzt.
        if ((++$this->readNodes & 0xFFFF) === 0) {
            libxml_clear_errors();
        }
        if (!@$reader->read()) {
            return false;
        }
        if ($reader->nodeType === XMLReader::DOC_TYPE) {
            $this->rejectDoctype();
        }

        return true;
    }

    /** Geht zum nächsten Kindelement $name des Elements in Tiefe $parentDepth; false an dessen Ende. */
    private function nextChild(XMLReader $reader, int $parentDepth, string $name): bool {
        while ($this->advance($reader)) {
            if ($this->closes($reader, $parentDepth)) {
                return false;
            }
            if ($reader->depth === $parentDepth + 1 && $this->isElement($reader, $name)) {
                return true;
            }
        }

        return false;
    }

    private function isElement(XMLReader $reader, string $name, string $namespace = self::NS_MAIN): bool {
        return $reader->nodeType === XMLReader::ELEMENT && $reader->localName === $name && $reader->namespaceURI === $namespace;
    }

    private function closes(XMLReader $reader, int $depth): bool {
        return $reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth;
    }

    /** Hängt den Text des Elements, auf dessen Startmarke der Leser steht, samt Unterelementen an $text an. */
    private function readText(XMLReader $reader, string &$text): void {
        if ($reader->isEmptyElement) {
            return;
        }
        $depth = $reader->depth;
        while ($this->advance($reader) && !$this->closes($reader, $depth)) {
            if (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE], true)) {
                $chunk = $reader->value;
                // Beim Anhängen liegen alter und neuer Text kurz nebeneinander.
                $this->assertMemory(strlen($text) + strlen($chunk));
                $text .= $chunk;
            }
        }
    }

    /**
     * Löst `_xHHHH_` auf (ST_Xstring, ECMA-376 Teil 1): So schreiben Excel und der
     * XLSXGenerator Zeichen, die XML nicht kennt. `_x0000_` bleibt stehen, weil ein
     * NUL-Byte in Werten viele PHP-Funktionen und Datenbanken abbrechen lässt, ebenso
     * die Hälfte eines Ersatzpaars (D800 bis DFFF), die für sich kein Zeichen ist.
     */
    private static function decodeXstring(string $text): string {
        if (!str_contains($text, '_x')) {
            return $text;
        }

        return preg_replace_callback(
            '/_x(?!0000|[Dd][89A-Fa-f])([0-9A-Fa-f]{4})_/',
            static fn (array $match): string => mb_chr((int) hexdec($match[1]), 'UTF-8'),
            $text,
        ) ?? $text;
    }

    /**
     * Konvertiert eine Spaltenreferenz (z.B. "A", "AB") in einen 0-basierten Index.
     */
    protected function columnRefToIndex(string $ref): int {
        // Nur die Buchstaben extrahieren; vier davon liegen schon hinter XFD
        preg_match('/^([A-Z]+)/', strtoupper(substr($ref, 0, 4)), $matches);
        $letters = $matches[1] ?? 'A';

        $index = 0;
        $len = strlen($letters);

        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    /**
     * Prüft ob ein Format ein Datumsformat ist.
     */
    protected function isDateFormat(?string $format): bool {
        if ($format === null) {
            return false;
        }

        // Literale ("mm", \m), Füll- und Abstandszeichen (*x, _x) und Klammern ([Red], [$-407]) sind kein
        // Datum; nur verstrichene Zeit ([h], [mm]) steht auch in Klammern.
        $format = preg_replace('/"[^"]*"?|[\\\\_*].|\[(?!(?:h+|m+|s+)\])[^\]]*\]/iu', '', $format) ?? $format;

        // Typische Datumsformat-Zeichen
        $datePatterns = ['yy', 'mm', 'dd', 'h:', ':ss', 'AM/PM'];

        foreach ($datePatterns as $pattern) {
            if (stripos($format, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Konvertiert einen Excel-Datumswert in ein DateTime-Objekt: die Ortszeit der
     * Zelle in der PHP-Standardzone, denn eine Zeitzone nennt XLSX nicht.
     */
    protected function excelDateToDateTime(string $value): ?DateTimeImmutable {
        if (!is_numeric($value)) {
            return null;
        }

        $excelDate = (float) $value;

        // Excel-Epoche ist 1899-12-30: Ab Serial 61 (= 01.03.1900) gleicht die
        // Basis den fiktiven 29.02.1900 (Lotus-1-2-3-Bug, Serial 60) direkt aus.
        // Serials < 60 liegen vor dem fiktiven Schalttag, dort gilt
        // Serial 1 = 01.01.1900, Serial 59 = 28.02.1900 -> ein Tag addieren.
        // Serial 60 selbst (den 29.02.1900 gibt es nicht) fällt auf den 28.02.1900.
        $epoch = new DateTimeImmutable('1899-12-30');

        if ($excelDate < 60) {
            $excelDate += 1;
        }

        $days = (int) floor($excelDate);
        $fraction = $excelDate - $days;

        $date = $epoch->modify("+{$days} days");

        // Zeitanteil hinzufügen
        if ($fraction > 0) {
            $seconds = (int) round($fraction * 86400);
            $date = $date->modify("+{$seconds} seconds");
        }

        return $date;
    }
}
