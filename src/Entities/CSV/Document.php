<?php
/*
 * Created on   : Wed Oct 29 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Document.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace CommonToolkit\Entities\CSV;

use Closure;
use CommonToolkit\Contracts\Abstracts\TextDocumentAbstract;
use CommonToolkit\Contracts\Interfaces\CSV\FieldInterface;
use CommonToolkit\Enums\CountryCode;
use CommonToolkit\Generators\CSV\CSVGenerator;
use CommonToolkit\Helper\Data\NumberHelper;
use RuntimeException;

/**
 * CSV-Dokument mit Header und Datenzeilen.
 * Erbt von TextDocumentAbstract für Encoding-, BOM- und Zeilenumbruch-Handling.
 *
 * Verwendet:
 * - CSVGenerator: Generierung von CSV-Strings
 */
class Document extends TextDocumentAbstract {
    protected ?HeaderLine $header;
    /** @var DataLine[] */
    protected array $rows;

    protected string $delimiter;
    protected string $enclosure;
    protected ?ColumnWidthConfig $columnWidthConfig = null;

    /**
     * Steuert ob beim CSV-Export der Header mit ausgegeben werden soll.
     * Standard ist true - kann in Subklassen überschrieben werden.
     */
    protected bool $exportWithHeader = true;

    /** Ob der CSV-Export Formeln entschärft; aus, weil ein Apostroph den Wert für Programme ändert. */
    protected bool $guardFormulaInjection = false;

    /** @var list<string>|null Eigene Präfixliste zum Entschärfen */
    protected ?array $formulaPrefixes = null;

    /**
     * Vom Parser gemeldete Zeilen, die im toleranten Modus (strict=false) aufgefüllt
     * oder gekürzt wurden: Quell-Zeilennummer (1-basiert, inkl. Header) => ursprüngliche Feldzahl.
     *
     * @var array<int, int>
     */
    protected array $repairedRows = [];

    /**
     * @param DataLine[] $rows
     */
    public function __construct(?HeaderLine $header = null, array $rows = [], string $delimiter = ',', string $enclosure = '"', ?ColumnWidthConfig $columnWidthConfig = null, string $encoding = self::DEFAULT_ENCODING) {
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->columnWidthConfig = $columnWidthConfig;
        $this->encoding = $encoding;
        $this->header = $header;
        $this->rows = $rows;
    }

    /**
     * Prüft ob eine Spalte mit dem gegebenen Namen existiert.
     *
     * @param string $columnName Name der Spalte
     * @return bool True wenn die Spalte existiert
     */
    public function hasColumn(string $columnName): bool {
        return $this->header?->hasColumn($columnName) ?? false;
    }

    /**
     * Prüft ob ein Header vorhanden ist.
     */
    public function hasHeader(): bool {
        return $this->header !== null;
    }

    public function getHeader(): ?HeaderLine {
        return $this->header;
    }

    /** @return DataLine[] */
    public function getRows(): array {
        return array_values($this->rows);
    }

    public function getRow(int $index): ?DataLine {
        return $this->rows[$index] ?? null;
    }

    /**
     * Gibt die erste Datenzeile zurück.
     *
     * @return DataLine|null Die erste Datenzeile oder null wenn keine Zeilen vorhanden
     */
    public function getFirstRow(): ?DataLine {
        return $this->rows[0] ?? null;
    }

    /**
     * Gibt die letzte Datenzeile zurück.
     *
     * @return DataLine|null Die letzte Datenzeile oder null wenn keine Zeilen vorhanden
     */
    public function getLastRow(): ?DataLine {
        if ($this->rows === []) {
            return null;
        }

        return $this->rows[array_key_last($this->rows)];
    }

    public function countRows(): int {
        return count($this->rows);
    }

    /**
     * Erzeugt eine Kopie dieses Dokuments mit ausgetauschten Datenzeilen.
     *
     * Verwendet clone statt new static(), damit Subklassen den Konstruktor frei
     * anpassen können (z.B. DATEV-Dokumente mit zusätzlichem MetaHeader-Parameter),
     * ohne dass die abgeleiteten Filter-/Slice-/Sortier-Operationen brechen.
     *
     * @param DataLine[] $rows Die neuen Datenzeilen
     * @return static Kopie mit übernommener Konfiguration und neuen Zeilen
     */
    protected function withRows(array $rows): static {
        $clone = clone $this;
        $clone->rows = $rows;

        return $clone;
    }

    /**
     * Filtert Zeilen anhand einer Callback-Funktion und gibt ein neues Document zurück.
     * Das Callback erhält jede DataLine und den Zeilen-Index als Parameter.
     *
     * Beispiel: Nur Zeilen mit Betrag > 100:
     *   $filtered = $doc->filterRows(fn(DataLine $row) => (float) $row->getField(2)?->getValue() > 100);
     *
     * @param Closure(DataLine, int): bool $predicate Callback das true für beizubehaltende Zeilen zurückgibt
     * @return static Neues Document mit gefilterten Zeilen
     */
    public function filterRows(Closure $predicate): static {
        $filtered = [];
        foreach ($this->rows as $index => $row) {
            if ($predicate($row, $index)) {
                $filtered[] = $row;
            }
        }

        return $this->withRows($filtered);
    }

    /**
     * Gibt ein neues Document mit einem Ausschnitt der Zeilen zurück.
     * Analog zu array_slice() – nützlich bei CSVs mit Vor-/Nachspann-Zeilen.
     *
     * @param int $offset Start-Index (0-basiert). Negative Werte zählen vom Ende.
     * @param int|null $length Anzahl der Zeilen. Null = bis zum Ende.
     * @return static Neues Document mit dem Zeilenausschnitt
     */
    public function sliceRows(int $offset, ?int $length = null): static {
        $sliced = array_slice($this->rows, $offset, $length);

        return $this->withRows($sliced);
    }

    /**
     * Sortiert die Zeilen nach einer Spalte und gibt ein neues Document zurück.
     *
     * @param string $columnName Name der Spalte zum Sortieren
     * @param bool $ascending Aufsteigend sortieren (Standard: true)
     * @param bool $numeric Numerische Sortierung verwenden (Standard: false = alphabetisch)
     * @param CountryCode|null $country Länder-Code für Zahlenformat bei numerischer Sortierung
     * @return static Neues Document mit sortierten Zeilen
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function sortByColumn(string $columnName, bool $ascending = true, bool $numeric = false, ?CountryCode $country = null): static {
        $index = $this->getColumnIndex($columnName);

        if ($index === null) {
            $available = implode(', ', $this->getColumnNames());
            $this->logErrorAndThrow(RuntimeException::class, "Spalte '$columnName' nicht im Header gefunden. Verfügbar: $available");
        }

        return $this->sortByColumnIndex($index, $ascending, $numeric, $country);
    }

    /**
     * Sortiert die Zeilen nach einem Spalten-Index und gibt ein neues Document zurück.
     *
     * @param int $index Index der Spalte zum Sortieren
     * @param bool $ascending Aufsteigend sortieren (Standard: true)
     * @param bool $numeric Numerische Sortierung verwenden (Standard: false = alphabetisch)
     * @param CountryCode|null $country Länder-Code für Zahlenformat bei numerischer Sortierung
     * @return static Neues Document mit sortierten Zeilen
     */
    public function sortByColumnIndex(int $index, bool $ascending = true, bool $numeric = false, ?CountryCode $country = null): static {
        $sorted = $this->rows;

        usort($sorted, function (DataLine $a, DataLine $b) use ($index, $ascending, $numeric, $country): int {
            $valA = $a->getField($index)?->getValue() ?? '';
            $valB = $b->getField($index)?->getValue() ?? '';

            if ($numeric) {
                $numA = NumberHelper::normalizeDecimal($valA, $country);
                $numB = NumberHelper::normalizeDecimal($valB, $country);
                $cmp = $numA <=> $numB;
            } else {
                $cmp = strnatcasecmp($valA, $valB);
            }

            return $ascending ? $cmp : -$cmp;
        });

        return $this->withRows($sorted);
    }

    public function getDelimiter(): string {
        return $this->delimiter;
    }

    /**
     * Gibt zurück, ob der Header beim Export ausgegeben wird.
     */
    public function getExportWithHeader(): bool {
        return $this->exportWithHeader;
    }

    /**
     * Setzt, ob der Header beim Export ausgegeben werden soll.
     */
    public function setExportWithHeader(bool $exportWithHeader): void {
        $this->exportWithHeader = $exportWithHeader;
    }

    /**
     * Gibt zurück, ob der Export Werte entschärft, die ein Tabellenprogramm als Formel ausführt.
     */
    public function getGuardFormulaInjection(): bool {
        return $this->guardFormulaInjection;
    }

    /**
     * @return list<string>|null Eigene Präfixliste, null = Vorgabe des StringHelper
     */
    public function getFormulaPrefixes(): ?array {
        return $this->formulaPrefixes;
    }

    /**
     * Setzt, ob der Export Formeln entschärft (CWE-1236): Beginnt ein Wert mit einem der
     * Präfixe, steht ein Apostroph davor. Empfohlen für Dateien mit fremden Texten, die
     * Menschen in Excel öffnen; nicht für Dateien, die ein Programm einliest.
     *
     * Die Vorgabe trifft auch Vorzeichen (`-5,00`, `+49 …`); stehen Beträge als Text im
     * Dokument, eine Liste ohne `-` und `+` angeben.
     *
     * @param list<string>|null $prefixes Eigene Präfixliste (null = StringHelper::FORMULA_PREFIXES)
     */
    public function setGuardFormulaInjection(bool $guardFormulaInjection, ?array $prefixes = null): void {
        $this->guardFormulaInjection = $guardFormulaInjection;
        $this->formulaPrefixes = $prefixes;
    }

    /**
     * Setzt das Trennzeichen für den CSV-Export.
     *
     * @param string $delimiter Das Trennzeichen (z.B. ',' oder ';').
     */
    public function setDelimiter(string $delimiter): void {
        $this->delimiter = $delimiter;
    }

    public function getEnclosure(): string {
        return $this->enclosure;
    }

    /**
     * Setzt das Einschlusszeichen für den CSV-Export.
     *
     * @param string $enclosure Das Einschlusszeichen (z.B. '"').
     */
    public function setEnclosure(string $enclosure): void {
        $this->enclosure = $enclosure;
    }

    /**
     * Setzt die Spaltenbreiten-Konfiguration.
     */
    public function setColumnWidthConfig(?ColumnWidthConfig $config): void {
        $this->columnWidthConfig = $config;
    }

    /**
     * Gibt die Spaltenbreiten-Konfiguration zurück.
     */
    public function getColumnWidthConfig(): ?ColumnWidthConfig {
        return $this->columnWidthConfig;
    }

    /**
     * Überprüft, ob alle Zeilen die gleiche Anzahl an Feldern haben wie der Header (falls vorhanden) oder die erste Zeile.
     */
    public function isConsistent(): bool {
        if ($this->rows === []) {
            return true;
        }
        $expected = $this->header?->countFields() ?? $this->rows[0]->countFields();

        foreach ($this->rows as $i => $row) {
            $actual = $row->countFields();
            if ($actual !== $expected) {
                return $this->logErrorAndReturn(false, "CSV-Zeile $i hat abweichende Feldanzahl (erwartet: $expected, gefunden: $actual)");
            }
        }
        return true;
    }

    /**
     * Liefert die erwartete Feldzahl je Zeile: die des Headers, sonst die der ersten Datenzeile.
     *
     * @return int|null null wenn weder Header noch Zeilen vorhanden sind
     */
    public function expectedFieldCount(): ?int {
        return $this->header?->countFields() ?? ($this->rows[0] ?? null)?->countFields();
    }

    /**
     * Listet alle Zeilen, deren Feldzahl von der erwarteten (Header bzw. erste Zeile) abweicht.
     *
     * Schlüssel ist die Zeilennummer im Dokument, 1-basiert inkl. Header (Header = 1,
     * erste Datenzeile = 2; ohne Header beginnt die erste Datenzeile bei 1), Wert die
     * gefundene Feldzahl. Wurde das Dokument tolerant geparst (strict=false), sind die
     * reparierten Zeilen bereits angeglichen; sie erscheinen hier trotzdem mit ihrer
     * ursprünglichen Feldzahl unter der Quell-Zeilennummer des Parsers.
     *
     * @return array<int, int> Zeilennummer => gefundene Feldzahl (leer = konsistent)
     */
    public function inconsistentRows(): array {
        $result = $this->repairedRows;
        $expected = $this->expectedFieldCount();

        if ($expected !== null) {
            $offset = $this->header !== null ? 2 : 1;
            foreach (array_values($this->rows) as $i => $row) {
                $actual = $row->countFields();
                if ($actual !== $expected) {
                    $result[$i + $offset] = $actual;
                }
            }
        }

        ksort($result);
        return $result;
    }

    /**
     * Merkt sich Zeilen, die beim toleranten Parsen (strict=false) aufgefüllt oder gekürzt wurden.
     * Wird vom CSVDocumentParser gesetzt; die Zeilen selbst sind danach konsistent
     * ({@see isConsistent()} bleibt true), {@see inconsistentRows()} nennt sie weiterhin.
     *
     * @param array<int, int> $rows Quell-Zeilennummer (1-basiert, inkl. Header) => ursprüngliche Feldzahl
     */
    public function markRepairedRows(array $rows): void {
        foreach ($rows as $lineNumber => $fieldCount) {
            $this->repairedRows[$lineNumber] = $fieldCount;
        }
    }

    /**
     * Liefert die im toleranten Modus reparierten Zeilen.
     *
     * @return array<int, int> Quell-Zeilennummer (1-basiert, inkl. Header) => ursprüngliche Feldzahl
     */
    public function repairedRows(): array {
        return $this->repairedRows;
    }

    /**
     * Wandelt das gesamte CSV-Dokument in eine rohe CSV-Zeichenkette um.
     *
     * @param string|null $delimiter Das Trennzeichen. Wenn null, wird das Standard-Trennzeichen verwendet.
     * @param string|null $enclosure Das Einschlusszeichen. Wenn null, wird das Standard-Einschlusszeichen verwendet.
     * @param int|null $enclosureRepeat Die Anzahl der Enclosure-Wiederholungen.
     * @param string|null $targetEncoding Das Ziel-Encoding. Wenn null, wird das Dokument-Encoding verwendet.
     */
    public function toString(?string $delimiter = null, ?string $enclosure = null, ?int $enclosureRepeat = null, ?string $targetEncoding = null, bool $encodeValues = true): string {
        return (new CSVGenerator)->generate($this, $delimiter, $enclosure, $enclosureRepeat, $targetEncoding, $this->exportWithHeader, $encodeValues);
    }

    /**
     * Schreibt das gesamte CSV-Dokument in eine Datei.
     *
     * @param string      $file            Der Pfad zur Zieldatei.
     * @param string|null $delimiter       Das Trennzeichen. Wenn null, wird das Standard-Trennzeichen verwendet.
     * @param string|null $enclosure       Das Einschlusszeichen. Wenn null, wird das Standard-Einschlusszeichen verwendet.
     * @param int|null    $enclosureRepeat Die Anzahl der Enclosure-Wiederholungen.
     * @param string|null $targetEncoding  Das Ziel-Encoding. Wenn null, wird das Dokument-Encoding verwendet.
     * @param bool        $withBom         Ob ein BOM (Byte Order Mark) am Anfang der Datei geschrieben werden soll (Standard: true für bessere Encoding-Erkennung).
     *
     * @throws RuntimeException
     */
    public function toFile(string $file, ?string $delimiter = null, ?string $enclosure = null, ?int $enclosureRepeat = null, ?string $targetEncoding = null, bool $withBom = true, bool $encodeValues = true): void {
        (new CSVGenerator)->toFile($this, $file, $delimiter, $enclosure, $enclosureRepeat, $targetEncoding, $withBom, $this->exportWithHeader, $encodeValues);
    }

    /**
     * Wandelt das CSV-Dokument in ein assoziatives Array um. Spaltennamen und Werte sind der
     * Inhalt der Zellen ({@see FieldInterface::getDecodedValue()}).
     *
     * @return list<array<string, string>>
     */
    public function toAssoc(): array {
        if (!$this->header) {
            return [];
        }
        $keys = array_map(fn ($f) => $f->getDecodedValue(), $this->header->getFields());
        $assoc = [];
        foreach ($this->rows as $row) {
            $values = array_map(fn ($f) => $f->getDecodedValue(), $row->getFields());
            $assoc[] = array_combine($keys, $values);
        }
        return $assoc;
    }

    /**
     * Findet den Index einer Spalte anhand des Header-Namens.
     * Delegiert an HeaderLine::getColumnIndex().
     *
     * @param string $columnName Name der Spalte
     * @param bool   $normalized Tolerant vergleichen (BOM/Trim/Whitespace/Groß-Klein), siehe {@see HeaderLine::getColumnIndex()}
     * @return int|null Index der Spalte oder null wenn nicht gefunden
     */
    public function getColumnIndex(string $columnName, bool $normalized = false): ?int {
        return $this->header?->getColumnIndex($columnName, $normalized);
    }

    /**
     * Findet den Index der ersten Spalte, die einem der Aliasnamen entspricht.
     * Delegiert an HeaderLine::getColumnIndexByAliases().
     *
     * @param array<string> $aliases    Alternative Spaltennamen in Prioritätsreihenfolge
     * @param bool          $normalized Tolerant vergleichen (Standard: true)
     * @return int|null Index der Spalte oder null wenn kein Alias passt (oder kein Header vorhanden)
     */
    public function getColumnIndexByAliases(array $aliases, bool $normalized = true): ?int {
        return $this->header?->getColumnIndexByAliases($aliases, $normalized);
    }

    /**
     * Liefert alle Field-Objekte einer Spalte anhand des Header-Namens.
     * Bietet vollständigen Zugriff auf Field-Metadaten (Wert, Raw-Wert, Quote-Info, etc.).
     *
     * @param string $columnName Name der Spalte
     * @return list<FieldInterface|null> Field-Objekte der Spalte; null für Zeilen ohne dieses Feld
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function getFieldsByName(string $columnName): array {
        $index = $this->getColumnIndex($columnName);

        if ($index === null) {
            $available = implode(', ', $this->getColumnNames());
            $this->logErrorAndThrow(RuntimeException::class, "Spalte '$columnName' nicht im Header gefunden. Verfügbar: $available");
        }

        return $this->getFieldsByIndex($index);
    }

    /**
     * Liefert alle Werte einer Spalte anhand des Header-Namens.
     *
     * @param string $columnName Name der Spalte
     * @return list<string> Array mit allen Werten der Spalte ({@see FieldInterface::getDecodedValue()})
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function getColumnByName(string $columnName): array {
        $fields = $this->getFieldsByName($columnName);
        return array_map(fn ($field) => $field?->getDecodedValue() ?? '', $fields);
    }

    /**
     * Liefert alle Field-Objekte einer Spalte anhand des Index.
     * Bietet vollständigen Zugriff auf Field-Metadaten (Wert, Raw-Wert, Quote-Info, etc.).
     *
     * Zeilen, die an diesem Index kein Feld besitzen (kürzere Zeilen), liefern null.
     *
     * @param int $index Index der Spalte
     * @return list<FieldInterface|null> Field-Objekte der Spalte; null für Zeilen ohne dieses Feld
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function getFieldsByIndex(int $index): array {
        if ($index < 0) {
            $maxIndex = ($this->header?->countFields() ?? 0) - 1;
            $this->logErrorAndThrow(RuntimeException::class, "Spalten-Index '$index' ist ungültig (gültiger Bereich: 0-$maxIndex)");
        }

        $fields = [];
        foreach ($this->rows as $row) {
            $field = $row->getField($index);
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Liefert alle Werte einer Spalte anhand des Index.
     *
     * @param int $index Index der Spalte
     * @return list<string> Array mit allen Werten der Spalte ({@see FieldInterface::getDecodedValue()})
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function getColumnByIndex(int $index): array {
        $fields = $this->getFieldsByIndex($index);
        return array_map(fn ($field) => $field?->getDecodedValue() ?? '', $fields);
    }

    /**
     * Liefert eindeutige Werte einer Spalte anhand des Header-Namens.
     *
     * @param string $columnName Name der Spalte
     * @return list<string> Array mit eindeutigen Werten (Reihenfolge des ersten Vorkommens)
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function uniqueColumnByName(string $columnName): array {
        $index = $this->getColumnIndex($columnName);

        if ($index === null) {
            $available = implode(', ', $this->getColumnNames());
            $this->logErrorAndThrow(RuntimeException::class, "Spalte '$columnName' nicht im Header gefunden. Verfügbar: $available");
        }

        return $this->uniqueColumnByIndex($index);
    }

    /**
     * Liefert eindeutige Werte einer Spalte anhand des Index.
     *
     * @param int $index Index der Spalte
     * @return list<string> Array mit eindeutigen Werten (Reihenfolge des ersten Vorkommens)
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function uniqueColumnByIndex(int $index): array {
        $values = $this->getColumnByIndex($index);

        return array_values(array_unique($values));
    }

    /**
     * Berechnet die Summe einer Spalte anhand des Header-Namens.
     * Verwendet NumberHelper für präzise Berechnung (BC Math).
     *
     * @param string $columnName Name der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string Die Summe als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function sumColumnByName(string $columnName, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $index = $this->resolveColumnIndex($columnName);

        return $this->sumColumnByIndex($index, $scale, $country, $skipNonNumeric);
    }

    /**
     * Berechnet die Summe einer Spalte anhand des Index.
     * Verwendet NumberHelper für präzise Berechnung (BC Math).
     *
     * @param int $index Index der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return numeric-string Die Summe als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn der Index ungültig ist oder nicht-numerische Werte gefunden werden
     */
    public function sumColumnByIndex(int $index, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $numbers = $this->extractNumericValues($index, $scale, $country, $skipNonNumeric);

        // bcadd sicherstellt korrekte Dezimalstellen auch bei leerem Array
        return bcadd(NumberHelper::sumPrecise($numbers, $scale), '0', $scale);
    }

    /**
     * Berechnet den Durchschnitt einer Spalte anhand des Header-Namens.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param string $columnName Name der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string Der Durchschnitt als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function avgColumnByName(string $columnName, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $index = $this->resolveColumnIndex($columnName);

        return $this->avgColumnByIndex($index, $scale, $country, $skipNonNumeric);
    }

    /**
     * Berechnet den Durchschnitt einer Spalte anhand des Index.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param int $index Index der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string Der Durchschnitt als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function avgColumnByIndex(int $index, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $numbers = $this->extractNumericValues($index, $scale, $country, $skipNonNumeric);

        if ($numbers === []) {
            return bcadd('0', '0', $scale);
        }

        $sum = NumberHelper::sumPrecise($numbers, $scale);
        $count = (string) count($numbers);

        return bcdiv($sum, $count, $scale);
    }

    /**
     * Ermittelt den Minimalwert einer Spalte anhand des Header-Namens.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param string $columnName Name der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string|null Der Minimalwert als String oder null bei leerem Ergebnis
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function minColumnByName(string $columnName, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): ?string {
        $index = $this->resolveColumnIndex($columnName);

        return $this->minColumnByIndex($index, $scale, $country, $skipNonNumeric);
    }

    /**
     * Ermittelt den Minimalwert einer Spalte anhand des Index.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param int $index Index der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string|null Der Minimalwert als String oder null bei leerem Ergebnis
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function minColumnByIndex(int $index, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): ?string {
        $numbers = $this->extractNumericValues($index, $scale, $country, $skipNonNumeric);

        if ($numbers === []) {
            return null;
        }

        $min = $numbers[0];
        foreach ($numbers as $number) {
            if (bccomp($number, $min, $scale) < 0) {
                $min = $number;
            }
        }

        return $min;
    }

    /**
     * Ermittelt den Maximalwert einer Spalte anhand des Header-Namens.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param string $columnName Name der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string|null Der Maximalwert als String oder null bei leerem Ergebnis
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    public function maxColumnByName(string $columnName, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): ?string {
        $index = $this->resolveColumnIndex($columnName);

        return $this->maxColumnByIndex($index, $scale, $country, $skipNonNumeric);
    }

    /**
     * Ermittelt den Maximalwert einer Spalte anhand des Index.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param int $index Index der Spalte
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string|null Der Maximalwert als String oder null bei leerem Ergebnis
     * @throws RuntimeException Wenn der Index ungültig ist
     */
    public function maxColumnByIndex(int $index, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): ?string {
        $numbers = $this->extractNumericValues($index, $scale, $country, $skipNonNumeric);

        if ($numbers === []) {
            return null;
        }

        $max = $numbers[0];
        foreach ($numbers as $number) {
            if (bccomp($number, $max, $scale) > 0) {
                $max = $number;
            }
        }

        return $max;
    }

    /**
     * Berechnet die Differenz zweier Spalten (Soll - Haben) anhand der Header-Namen.
     * Nützlich für Soll/Haben-Verrechnung in Buchhaltungs-CSVs.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param string $positiveColumn Name der Soll-Spalte (wird addiert)
     * @param string $negativeColumn Name der Haben-Spalte (wird subtrahiert)
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string Die Differenz als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn eine Spalte nicht gefunden wird
     */
    public function diffColumnsByName(string $positiveColumn, string $negativeColumn, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $positiveIndex = $this->resolveColumnIndex($positiveColumn);
        $negativeIndex = $this->resolveColumnIndex($negativeColumn);

        return $this->diffColumnsByIndex($positiveIndex, $negativeIndex, $scale, $country, $skipNonNumeric);
    }

    /**
     * Berechnet die Differenz zweier Spalten (A - B) anhand der Spalten-Indizes.
     * Nützlich für Soll/Haben-Verrechnung in Buchhaltungs-CSVs.
     * Verwendet BC Math für präzise Berechnung.
     *
     * @param int $positiveIndex Index der Spalte die addiert wird
     * @param int $negativeIndex Index der Spalte die subtrahiert wird
     * @param int $scale Anzahl Dezimalstellen für die Berechnung (Standard: 2)
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung (Standard: null)
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler (Standard: true)
     * @return string Die Differenz als String (im US-Format für BC Math Kompatibilität)
     * @throws RuntimeException Wenn ein Index ungültig ist
     */
    public function diffColumnsByIndex(int $positiveIndex, int $negativeIndex, int $scale = 2, ?CountryCode $country = null, bool $skipNonNumeric = true): string {
        $sumPositive = $this->sumColumnByIndex($positiveIndex, $scale, $country, $skipNonNumeric);
        $sumNegative = $this->sumColumnByIndex($negativeIndex, $scale, $country, $skipNonNumeric);

        return bcsub($sumPositive, $sumNegative, $scale);
    }

    /**
     * Liefert alle Header-Namen als Array.
     *
     * @return array<string> Array mit allen Spalten-Namen
     */
    public function getColumnNames(): array {
        return $this->header?->getColumnNames() ?? [];
    }

    /**
     * Vergleicht dieses CSV-Dokument mit einem anderen auf Gleichheit.
     *
     * @param Document $other Das andere CSV-Dokument zum Vergleichen.
     */
    public function equals(Document $other): bool {
        if ($this->delimiter !== $other->delimiter) {
            return false;
        }
        if ($this->enclosure !== $other->enclosure) {
            return false;
        }
        if (($this->header === null) !== ($other->header === null)) {
            return false;
        }
        if ($this->header !== null && $other->header !== null) {
            if (!$this->header->equals($other->header)) {
                return false;
            }
        }
        if ($this->countRows() !== $other->countRows()) {
            return false;
        }
        foreach ($this->rows as $i => $row) {
            if (!$row->equals($other->rows[$i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Löst einen Spalten-Namen zu einem Index auf.
     * Wirft eine Exception wenn die Spalte nicht gefunden wird.
     *
     * @param string $columnName Name der Spalte
     * @return int Index der Spalte
     * @throws RuntimeException Wenn die Spalte nicht gefunden wird
     */
    protected function resolveColumnIndex(string $columnName): int {
        $index = $this->getColumnIndex($columnName);

        if ($index === null) {
            $available = implode(', ', $this->getColumnNames());
            $this->logErrorAndThrow(RuntimeException::class, "Spalte '$columnName' nicht im Header gefunden. Verfügbar: $available");
        }

        return $index;
    }

    /**
     * Extrahiert alle numerischen Werte einer Spalte als normalisierte Strings.
     * Zentrale Helper-Methode für sum, avg, min, max Berechnungen.
     *
     * @param int $index Index der Spalte
     * @param int $scale Anzahl Dezimalstellen
     * @param CountryCode|null $country Länder-Code für Zahlenformat-Erkennung
     * @param bool $skipNonNumeric Nicht-numerische Werte überspringen statt Fehler
     * @return list<numeric-string> Normalisierte Zahlenwerte als Strings (US-Format)
     * @throws RuntimeException Bei ungültigem Index oder nicht-numerischen Werten (wenn skipNonNumeric=false)
     */
    protected function extractNumericValues(int $index, int $scale, ?CountryCode $country, bool $skipNonNumeric): array {
        $fields = $this->getFieldsByIndex($index);
        $numbers = [];

        foreach ($fields as $rowIndex => $field) {
            if ($field === null || $field->isBlank()) {
                if ($skipNonNumeric) {
                    continue;
                }
                $this->logErrorAndThrow(RuntimeException::class, "Leerer Wert in Zeile $rowIndex, Spalte $index");
            }

            $typed = $field->getTypedValue();

            if (is_int($typed) || is_float($typed)) {
                $numbers[] = number_format((float) $typed, $scale, '.', '');
                continue;
            }

            $value = is_string($typed) ? trim($typed) : trim($field->getValue());

            if ($value === '') {
                if ($skipNonNumeric) {
                    continue;
                }
                $this->logErrorAndThrow(RuntimeException::class, "Leerer Wert in Zeile $rowIndex, Spalte $index");
            }

            $normalized = NumberHelper::normalizeDecimal($value, $country);

            if (!is_finite($normalized)) {
                if ($skipNonNumeric) {
                    continue;
                }
                $this->logErrorAndThrow(RuntimeException::class, "Nicht-numerischer Wert in Zeile $rowIndex, Spalte $index");
            }

            $numbers[] = number_format($normalized, $scale, '.', '');
        }

        return $numbers;
    }

    /**
     * Gibt das CSV-Dokument als String zurück.
     */
    public function __toString(): string {
        return $this->toString();
    }

    /**
     * Gibt den Wert eines Feldes zurück.
     *
     * @param int $rowIndex Index der Zeile.
     * @param int $fieldIndex Index des Feldes.
     * @return string|null Der Wert oder null wenn nicht vorhanden.
     */
    protected function getFieldValue(int $rowIndex, int $fieldIndex): ?string {
        $row = $this->rows[$rowIndex] ?? null;
        if ($row === null) {
            return null;
        }

        $field = $row->getField($fieldIndex);
        return $field?->getValue();
    }

    /**
     * Setzt den Wert eines Feldes.
     * Nutzt das immutable Pattern: Erstellt neue Field- und Line-Objekte.
     * Behält den bisherigen Quoting-Status des Feldes bei.
     *
     * @param int $rowIndex Index der Zeile.
     * @param int $fieldIndex Index des Feldes.
     * @param mixed $value Der neue Wert (wird zu String konvertiert).
     * @throws RuntimeException Wenn Zeile oder Feld nicht existiert.
     */
    protected function setFieldValue(int $rowIndex, int $fieldIndex, mixed $value): void {
        // Ermittle den aktuellen Quoting-Status (Validierung erfolgt in setFieldValueWithQuoting)
        $quoted = $this->rows[$rowIndex]->getField($fieldIndex)?->isQuoted() ?? false;
        $this->setFieldValueWithQuoting($rowIndex, $fieldIndex, $value, $quoted);
    }

    /**
     * Setzt den Wert eines Feldes mit expliziter Quoting-Kontrolle.
     * Nutzt das immutable Pattern: Erstellt neue Field- und Line-Objekte.
     *
     * @param int $rowIndex Index der Zeile.
     * @param int $fieldIndex Index des Feldes.
     * @param mixed $value Der neue Wert (wird zu String konvertiert).
     * @param bool $quoted Ob der Wert gequotet sein soll.
     * @throws RuntimeException Wenn Zeile oder Feld nicht existiert.
     */
    protected function setFieldValueWithQuoting(int $rowIndex, int $fieldIndex, mixed $value, bool $quoted): void {
        if (!isset($this->rows[$rowIndex])) {
            $maxRow = $this->countRows() - 1;
            $this->logErrorAndThrow(RuntimeException::class, "Zeile $rowIndex existiert nicht (gültiger Bereich: 0-$maxRow)");
        }

        $row = $this->rows[$rowIndex];
        $fields = $row->getFields();

        if (!isset($fields[$fieldIndex])) {
            $maxField = $row->countFields() - 1;
            $this->logErrorAndThrow(RuntimeException::class, "Feld $fieldIndex existiert nicht in Zeile $rowIndex (gültiger Bereich: 0-$maxField)");
        }

        $stringValue = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_null($value) => '',
            default => (string) $value,
        };

        $fields[$fieldIndex] = $fields[$fieldIndex]->withValue($stringValue)->withQuoted($quoted);

        $this->rows[$rowIndex] = new DataLine($fields, $this->delimiter, $this->enclosure);
    }
}
