<?php
/*
 * Created on   : Mon Dec 15 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CSVDocumentParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Contracts\Interfaces\CSV\FieldInterface;
use CommonToolkit\Entities\CSV\{DataLine, HeaderLine};
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Parsers\CSVDocumentParser;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

class CSVDocumentParserTest extends BaseTestCase {
    private string $testFileComma;
    private string $testFileSemicolon;
    private string $testFileTab;
    private string $testFileEmpty;
    private string $testFileMalformed;
    private string $testFileMultiLine;
    private string $testFileQuoted;
    private string $testFileDoubleQuoted;
    private string $testFileInconsistentQuoted;
    private string $testFileAnsi;
    private string $testFileIso;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void {
        foreach ($this->temporaryFiles as $file) {
            File::delete($file);
        }
        parent::tearDown();
    }

    protected function setUp(): void {
        $base = dirname(__DIR__, 2) . '/.samples/';
        $this->testFileComma = $base . 'comma.csv';
        $this->testFileSemicolon = $base . 'semicolon.csv';
        $this->testFileTab = $base . 'tab.csv';
        $this->testFileEmpty = $base . 'empty.csv';
        $this->testFileMalformed = $base . 'malformed.csv';
        $this->testFileMultiLine = $base . 'multiline.csv';
        $this->testFileQuoted = $base . 'quoted.csv';
        $this->testFileDoubleQuoted = $base . 'doublequoted.csv';
        $this->testFileInconsistentQuoted = $base . 'quoted-inkonsistent.csv';
        $this->testFileAnsi = $base . 'ansi.csv';
        $this->testFileIso = $base . 'iso.csv';
    }

    public function test_parse_comma_separated_csv(): void {
        $csv = $this->readFile($this->testFileComma);
        $doc = CSVDocumentParser::fromString($csv, ',', '"');

        $this->assertInstanceOf(HeaderLine::class, $doc->getHeader());
        $this->assertGreaterThan(0, $doc->countRows(), 'Mindestens eine Datenzeile erwartet');
        $this->assertInstanceOf(DataLine::class, $doc->getRow(0));

        $rebuilt = $doc->toString();
        $this->assertNotEmpty($rebuilt);
        $this->assertStringContainsString(',', $rebuilt);
    }

    /**
     * Mehrzeiliger Export, der je Zeile einfach-gequotete Felder mit einem Feld
     * mischt, das RFC4180-escapte Quotes (eingebettetes JSON) enthält – z. B.
     * PayPal-Aktivitäten-CSV. Muss vollständig (Header + alle Zeilen) parsen.
     */
    public function test_parse_mixed_single_and_escaped_quoted_csv(): void {
        $csv = "\"Datum\",\"Betrag\",\"Meta\"\n"
            . "\"09.01.2023\",\"60,00\",\"{\"\"order_id\"\":5227,\"\"order_key\"\":\"\"wc_a\"\"}\"\n"
            . "\"10.01.2023\",\"-2,18\",\"{\"\"order_id\"\":5228,\"\"note\"\":\"\"x,y\"\"}\"\n";

        $doc = CSVDocumentParser::fromString($csv, ',', '"');

        $this->assertSame(2, $doc->countRows());
        $row0 = $doc->getRow(0);
        $this->assertNotNull($row0);
        $this->assertSame(3, $row0->countFields());
        $this->assertSame('60,00', $row0->getField(1)?->getValue());
        $this->assertSame('{""order_id"":5227,""order_key"":""wc_a""}', $row0->getField(2)?->getValue());
        $this->assertSame('-2,18', $doc->getRow(1)?->getField(1)?->getValue());
    }

    public function test_parse_semicolon_separated_csv(): void {
        $csv = $this->readFile($this->testFileSemicolon);
        $doc = CSVDocumentParser::fromString($csv, ';', '"');
        $this->assertGreaterThan(0, $doc->countRows());
    }

    public function test_parse_tab_separated_csv(): void {
        $csv = $this->readFile($this->testFileTab);
        $doc = CSVDocumentParser::fromString($csv, "\t", '"');
        $this->assertGreaterThan(0, $doc->countRows());
    }

    public function test_parse_quoted_csv(): void {
        $csv = $this->readFile($this->testFileQuoted);
        $doc = CSVDocumentParser::fromString($csv, ',', '"');

        $row = $doc->getRow(0);
        $this->assertNotNull($row);
        $this->assertStringContainsString('"', $row->toString());
    }

    public function test_parse_double_quoted_csv(): void {
        $csv = $this->readFile($this->testFileDoubleQuoted);
        $doc = CSVDocumentParser::fromString($csv, ',', '"');

        $header = $doc->getHeader();
        if ($header === null) {
            self::fail('CSV sollte einen Header haben');
        }
        [$strict, $nonStrict] = $header->getEnclosureRepeatRange();
        $this->assertGreaterThanOrEqual(2, $nonStrict);
    }

    public function test_detect_multi_line_csv(): void {
        $csv = $this->readFile($this->testFileMultiLine);
        $doc = CSVDocumentParser::fromString($csv, ',', '"');

        $this->assertGreaterThan(1, $doc->countRows());
        $multiLineValue = $doc->getRow(0)?->getField(2)?->getValue() ?? '';
        $this->assertStringContainsString("\n", $multiLineValue, 'Mehrzeiliger Inhalt erwartet');
    }

    public function test_empty_csv_should_throw(): void {
        $csv = $this->readFile($this->testFileEmpty);
        $this->expectException(RuntimeException::class);
        CSVDocumentParser::fromString($csv);
    }

    public function test_malformed_csv_should_throw(): void {
        $csv = $this->readFile($this->testFileMalformed);
        $this->expectException(RuntimeException::class);
        CSVDocumentParser::fromString($csv);
    }

    public function test_inconsistent_quoted_csv_should_throw(): void {
        $csv = $this->readFile($this->testFileInconsistentQuoted);
        $this->expectException(RuntimeException::class);
        CSVDocumentParser::fromString($csv);
    }

    public function test_inconsistent_csv_message_names_line_numbers(): void {
        // Zeile 1 = Header, Zeile 3 hat nur 2 statt 3 Felder
        $csv = $this->readFile($this->testFileMalformed);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Inkonsistente CSV-Daten: Ungleiche Anzahl an Feldern in den Zeilen (erwartet: 3 Felder; gefunden: Zeile 3: 2)');
        CSVDocumentParser::fromString($csv);
    }

    public function test_inconsistent_csv_message_lists_at_most_five_lines(): void {
        $csv = "A;B;C\n1;2;3\n1;2\n1\n1;2;3;4\n\n1;2;3;4;5\n1;2;3\n1\n1;2\n";

        try {
            CSVDocumentParser::fromString($csv, ';');
            $this->fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            // Leerzeile 6 zählt in der Nummerierung mit, ist aber keine Abweichung
            $this->assertStringContainsString('erwartet: 3 Felder; gefunden: Zeile 3: 2, Zeile 4: 1, Zeile 5: 4, Zeile 7: 5, Zeile 9: 1 … und 1 weitere)', $e->getMessage());
            $this->assertStringNotContainsString('Zeile 10', $e->getMessage());
        }
    }

    public function test_from_string_lenient_pads_and_truncates(): void {
        $csv = "A;B;C\n1;2;3\n1;2\n1;2;3;4\n1\n";
        $doc = CSVDocumentParser::fromString($csv, ';', '"', true, null, false);

        $this->assertTrue($doc->isConsistent(), 'Nach der Reparatur sind alle Zeilen gleich breit');
        $this->assertSame(4, $doc->countRows());
        $this->assertSame(['1', '2', ''], array_map(fn ($f) => $f->getValue(), $doc->getRow(1)?->getFields() ?? []));
        $this->assertSame(['1', '2', '3'], array_map(fn ($f) => $f->getValue(), $doc->getRow(2)?->getFields() ?? []));
        $this->assertSame(['1', '', ''], array_map(fn ($f) => $f->getValue(), $doc->getRow(3)?->getFields() ?? []));

        // Betroffene Zeilen bleiben nachvollziehbar (Quell-Zeilennummer => ursprüngliche Feldzahl)
        $this->assertSame([3 => 2, 4 => 4, 5 => 1], $doc->inconsistentRows());
        $this->assertSame([3 => 2, 4 => 4, 5 => 1], $doc->repairedRows());
        $this->assertSame(['A' => '1', 'B' => '', 'C' => ''], $doc->toAssoc()[3]);
    }

    public function test_from_string_lenient_without_header_uses_first_row_as_reference(): void {
        $doc = CSVDocumentParser::fromString("1;2;3\n4;5\n", ';', '"', false, null, false);

        $this->assertSame(2, $doc->countRows());
        $this->assertSame(3, $doc->getRow(1)?->countFields());
        $this->assertSame([2 => 2], $doc->inconsistentRows());
    }

    public function test_from_file_strict_message_and_lenient_repair(): void {
        try {
            CSVDocumentParser::fromFile($this->testFileMalformed);
            $this->fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('(erwartet: 3 Felder; gefunden: Zeile 3: 2)', $e->getMessage());
        }

        $doc = CSVDocumentParser::fromFile($this->testFileMalformed, strict: false);
        $this->assertTrue($doc->isConsistent());
        $this->assertSame(2, $doc->countRows());
        $this->assertSame(['2', 'Anna', ''], array_map(fn ($f) => $f->getValue(), $doc->getRow(1)?->getFields() ?? []));
        $this->assertSame([3 => 2], $doc->inconsistentRows());
    }

    public function test_from_file_range_strict_and_lenient(): void {
        $base = sys_get_temp_dir() . '/csv_range_' . uniqid();
        $file = $base . '.csv';
        file_put_contents($file, "A,B,C\n1,2,3\n4,5\n6,7,8\n9,10,11,12\n");

        try {
            // Bereich 3–5 ohne Zeile 4 wäre konsistent; Zeile 3 (2 Felder) und 5 (4 Felder) weichen ab
            try {
                CSVDocumentParser::fromFileRange($file, 3, 5);
                $this->fail('RuntimeException erwartet');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('(erwartet: 3 Felder; gefunden: Zeile 3: 2, Zeile 5: 4)', $e->getMessage());
            }

            $doc = CSVDocumentParser::fromFileRange($file, 3, 5, strict: false);
            $this->assertTrue($doc->hasHeader());
            $this->assertSame(3, $doc->countRows());
            $this->assertTrue($doc->isConsistent());
            $this->assertSame([3 => 2, 5 => 4], $doc->inconsistentRows());
            $this->assertSame(['9', '10', '11'], array_map(fn ($f) => $f->getValue(), $doc->getRow(2)?->getFields() ?? []));
        } finally {
            unlink($file);
        }
    }

    public function test_round_trip_integrity(): void {
        $csv = $this->readFile($this->testFileComma);
        $doc = CSVDocumentParser::fromString($csv, ',', '"');
        $rebuilt = $doc->toString(',', '"');

        $doc2 = CSVDocumentParser::fromString($rebuilt, ',', '"');
        $this->assertTrue($doc->equals($doc2), 'Roundtrip sollte identisch bleiben');
    }

    public function test_parse_without_header(): void {
        $doc = CSVDocumentParser::fromString('"Alice","alice@example.com"', ',', '"', false);

        $this->assertFalse($doc->hasHeader());
        $this->assertEquals(1, $doc->countRows());

        $row = $doc->getRow(0);
        if ($row === null) {
            self::fail('Zeile 0 sollte existieren');
        }
        $field0 = $row->getField(0);
        $field1 = $row->getField(1);
        if ($field0 === null || $field1 === null) {
            self::fail('Felder 0 und 1 sollten existieren');
        }
        $this->assertEquals('Alice', $field0->getValue());
        $this->assertEquals('alice@example.com', $field1->getValue());
    }

    public function test_from_file_method(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $doc = CSVDocumentParser::fromFile($this->testFileComma, ',', '"', true);

        $this->assertTrue($doc->hasHeader());
        $this->assertGreaterThan(0, $doc->countRows());
    }

    public function test_from_file_with_start_line(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        // Teste ab Zeile 2 (überspringt Header)
        $doc = CSVDocumentParser::fromFile($this->testFileComma, ',', '"', true, 2);

        $this->assertTrue($doc->hasHeader());
        // Sollte weniger Zeilen haben als normale Parsing
        $normalDoc = CSVDocumentParser::fromFile($this->testFileComma, ',', '"', true);
        $this->assertLessThan($normalDoc->countRows(), $doc->countRows());
    }

    public function test_from_file_range(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        // Teste Zeilen 1-3
        $doc = CSVDocumentParser::fromFileRange($this->testFileComma, 1, 3, ',', '"', true);

        $this->assertTrue($doc->hasHeader());
        $this->assertLessThanOrEqual(2, $doc->countRows()); // Header + max 2 Datenzeilen
    }

    public function test_from_file_range_invalid_range(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Startzeile (5) darf nicht größer als Endzeile (3) sein');

        CSVDocumentParser::fromFileRange($this->testFileComma, 5, 3);
    }

    public function test_from_file_with_ansi_encoding(): void {
        if (!file_exists($this->testFileAnsi)) {
            $this->markTestSkipped('ansi.csv Test-Datei nicht gefunden');
        }

        $doc = CSVDocumentParser::fromFile($this->testFileAnsi, ';', '"', true);

        $this->assertTrue($doc->hasHeader());
        $this->assertGreaterThan(0, $doc->countRows());

        // Header prüfen - Umlaute müssen korrekt konvertiert sein
        $header = $doc->getHeader();
        $this->assertNotNull($header);
        $headerString = $header->toString();
        $this->assertTrue(mb_check_encoding($headerString, 'UTF-8'), 'Header muss gültiges UTF-8 sein');
        $this->assertStringContainsString('Straße', $headerString, 'Straße muss im Header korrekt konvertiert sein');

        // Datenzeilen prüfen - Umlaute müssen korrekt konvertiert sein
        $row = $doc->getRow(0);
        $this->assertNotNull($row);
        $rowString = $row->toString();
        $this->assertTrue(mb_check_encoding($rowString, 'UTF-8'), 'Datenzeile muss gültiges UTF-8 sein');
        $this->assertStringContainsString('München', $rowString, 'München muss in Datenzeile korrekt konvertiert sein');
    }

    public function test_from_file_with_ansi_encoding_all_rows(): void {
        if (!file_exists($this->testFileAnsi)) {
            $this->markTestSkipped('ansi.csv Test-Datei nicht gefunden');
        }

        $doc = CSVDocumentParser::fromFile($this->testFileAnsi, ';', '"', true);

        // Alle Datenzeilen durchgehen und Umlaute prüfen
        $expectedUmlauts = ['München', 'Köln'];
        $foundUmlauts = [];

        for ($i = 0; $i < $doc->countRows(); $i++) {
            $row = $doc->getRow($i);
            if ($row === null) {
                continue;
            }

            $rowString = $row->toString();
            $this->assertTrue(mb_check_encoding($rowString, 'UTF-8'), "Zeile $i muss gültiges UTF-8 sein");

            foreach ($expectedUmlauts as $umlaut) {
                if (str_contains($rowString, $umlaut)) {
                    $foundUmlauts[$umlaut] = true;
                }
            }
        }

        $this->assertCount(count($expectedUmlauts), $foundUmlauts, 'Alle erwarteten Umlaute müssen gefunden werden');
    }

    public function test_from_file_with_iso_encoding(): void {
        if (!file_exists($this->testFileIso)) {
            $this->markTestSkipped('iso.csv Test-Datei nicht gefunden');
        }

        $doc = CSVDocumentParser::fromFile($this->testFileIso, ';', '"', true);

        $this->assertTrue($doc->hasHeader());

        // Prüfen, dass der gesamte Inhalt gültiges UTF-8 ist
        $docString = $doc->toString();
        $this->assertTrue(mb_check_encoding($docString, 'UTF-8'), 'Gesamtes Dokument muss gültiges UTF-8 sein');
    }

    public function test_from_file_range_with_ansi_encoding(): void {
        if (!file_exists($this->testFileAnsi)) {
            $this->markTestSkipped('ansi.csv Test-Datei nicht gefunden');
        }

        // Teste Zeilen 1-2 (Header + erste Datenzeile)
        $doc = CSVDocumentParser::fromFileRange($this->testFileAnsi, 1, 2, ';', '"', true);

        $this->assertTrue($doc->hasHeader());
        $this->assertEquals(1, $doc->countRows(), 'Sollte genau eine Datenzeile haben');

        // Umlaute prüfen
        $row = $doc->getRow(0);
        $this->assertNotNull($row);
        $rowString = $row->toString();
        $this->assertTrue(mb_check_encoding($rowString, 'UTF-8'), 'Datenzeile muss gültiges UTF-8 sein');
        $this->assertStringContainsString('München', $rowString, 'München muss korrekt konvertiert sein');
    }

    public function test_from_string_with_encoding_parameter(): void {
        // Simuliere ISO-8859-1 kodierten Inhalt
        $isoContent = mb_convert_encoding("Name;Stadt\nTest;München", 'ISO-8859-1', 'UTF-8');

        $doc = CSVDocumentParser::fromString($isoContent, ';', '"', true, 'ISO-8859-1');

        $this->assertTrue($doc->hasHeader());
        $row = $doc->getRow(0);
        $this->assertNotNull($row);

        $rowString = $row->toString();
        $this->assertTrue(mb_check_encoding($rowString, 'UTF-8'), 'Datenzeile muss gültiges UTF-8 sein');
        $this->assertStringContainsString('München', $rowString, 'München muss korrekt konvertiert sein');
    }

    // ===== Streaming-Tests für große CSV-Dateien =====

    /** @return array<string, array{string, string, ?string, list<string>, list<list<string>>}> */
    public static function edges(): array {
        return [
            'leere Felder am Ende bei Tab-Trennung' => ["a\tb\tc\n1\t2\t3\n4\t\t\n", "\t", null, ['a', 'b', 'c'], [['1', '2', '3'], ['4', '', '']]],
            'leeres Feld am Anfang bei Tab-Trennung' => ["\n \r\n\tb\n1\t2\n\n", "\t", null, ['', 'b'], [['1', '2']]],
            'BOM' => ["\xEF\xBB\xBFName;X\n1;2", ';', null, ['Name', 'X'], [['1', '2']]],
            'BOM vor Leerzeile' => ["\xEF\xBB\xBF\r\nName;X\r\n1;2\r\n", ';', null, ['Name', 'X'], [['1', '2']]],
            'UTF-16 mit BOM' => ["\xFF\xFE" . mb_convert_encoding("Näme;X\n1;2\n", 'UTF-16LE', 'UTF-8'), ';', 'UTF-16LE', ['Näme', 'X'], [['1', '2']]],
        ];
    }

    /**
     * @param list<string> $header
     * @param list<list<string>> $rows
     */
    #[DataProvider('edges')]
    public function test_edges_of_a_string_are_read_like_those_of_a_file(string $csv, string $delimiter, ?string $encoding, array $header, array $rows): void {
        $values = static fn (HeaderLine|DataLine|null $line): array => array_map(static fn (FieldInterface $field): string => $field->getDecodedValue(), $line?->getFields() ?? []);

        foreach ([CSVDocumentParser::fromString(...), CSVDocumentParser::fromStringWithLiteralQuotes(...)] as $read) {
            $document = $read($csv, $delimiter, '"', true, $encoding);
            $this->assertSame($header, $values($document->getHeader()));
            $this->assertSame($rows, array_map($values, $document->getRows()));
        }
    }

    public function test_a_bom_alone_is_empty(): void {
        $this->expectException(RuntimeException::class);
        CSVDocumentParser::fromString("\xEF\xBB\xBF\r\n");
    }

    public function test_stream_rows(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $rowCount = 0;
        foreach (CSVDocumentParser::streamRows($this->testFileComma, ',', '"', true) as $lineNumber => $row) {
            $this->assertInstanceOf(DataLine::class, $row);
            $this->assertGreaterThan(0, $lineNumber);
            $rowCount++;
        }

        $this->assertGreaterThan(0, $rowCount, 'Mindestens eine Datenzeile erwartet');
    }

    public function test_stream_rows_without_header(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $rowCountWithHeader = 0;
        foreach (CSVDocumentParser::streamRows($this->testFileComma, ',', '"', true) as $row) {
            $rowCountWithHeader++;
        }

        $rowCountWithoutHeader = 0;
        foreach (CSVDocumentParser::streamRows($this->testFileComma, ',', '"', false) as $row) {
            $rowCountWithoutHeader++;
        }

        // Ohne Header sollte eine Zeile mehr geben (Header wird als DataLine behandelt)
        $this->assertEquals($rowCountWithHeader + 1, $rowCountWithoutHeader);
    }

    public function test_stream_all(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $headerFound = false;
        $rowCount = 0;

        foreach (CSVDocumentParser::streamAll($this->testFileComma, ',', '"', true) as $index => $line) {
            if ($index === 0) {
                $this->assertInstanceOf(HeaderLine::class, $line, 'Erste Zeile sollte HeaderLine sein');
                $headerFound = true;
            } else {
                $this->assertInstanceOf(DataLine::class, $line);
                $rowCount++;
            }
        }

        $this->assertTrue($headerFound, 'Header sollte gefunden werden');
        $this->assertGreaterThan(0, $rowCount, 'Mindestens eine Datenzeile erwartet');
    }

    public function test_stream_rows_with_multi_line_fields(): void {
        if (!file_exists($this->testFileMultiLine)) {
            $this->markTestSkipped('multiline.csv Test-Datei nicht gefunden');
        }

        $foundMultiLine = false;
        foreach (CSVDocumentParser::streamRows($this->testFileMultiLine, ',', '"', true) as $row) {
            $this->assertInstanceOf(DataLine::class, $row);

            // Prüfe ob eine Zeile einen Zeilenumbruch enthält
            foreach ($row->getFields() as $field) {
                if (str_contains($field->getValue(), "\n")) {
                    $foundMultiLine = true;
                    break 2;
                }
            }
        }

        $this->assertTrue($foundMultiLine, 'Mehrzeiliges Feld sollte erkannt werden');
    }

    public function test_read_header(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $header = CSVDocumentParser::readHeader($this->testFileComma, ',', '"');

        $this->assertInstanceOf(HeaderLine::class, $header);
        $this->assertGreaterThan(0, $header->countFields());
    }

    public function test_process_batches(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        $batchesProcessed = 0;
        $totalRowsFromBatches = 0;

        $totalRows = CSVDocumentParser::processBatches(
            $this->testFileComma,
            function (array $batch, int $batchNumber) use (&$batchesProcessed, &$totalRowsFromBatches) {
                $batchesProcessed++;
                $totalRowsFromBatches += count($batch);

                // Prüfe dass alle Elemente DataLines sind
                foreach ($batch as $row) {
                    $this->assertInstanceOf(DataLine::class, $row);
                }
            },
            batchSize: 2, // Kleine Batch-Größe für Tests
            delimiter: ',',
            enclosure: '"',
            hasHeader: true
        );

        $this->assertGreaterThan(0, $batchesProcessed, 'Mindestens ein Batch sollte verarbeitet werden');
        $this->assertEquals($totalRows, $totalRowsFromBatches, 'Gesamtzeilen sollten übereinstimmen');
    }

    public function test_stream_rows_with_encoding_conversion(): void {
        if (!file_exists($this->testFileAnsi)) {
            $this->markTestSkipped('ansi.csv Test-Datei nicht gefunden');
        }

        $foundMuenchen = false;
        foreach (CSVDocumentParser::streamRows($this->testFileAnsi, ';', '"', true, false, true) as $row) {
            $rowString = $row->toString();
            $this->assertTrue(mb_check_encoding($rowString, 'UTF-8'), 'Zeile muss gültiges UTF-8 sein');

            if (str_contains($rowString, 'München')) {
                $foundMuenchen = true;
            }
        }

        $this->assertTrue($foundMuenchen, 'München sollte korrekt konvertiert gefunden werden');
    }

    public function test_stream_rows_compared_to_from_file(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        // Vergleiche Streaming mit normalem Parsing
        $docFromFile = CSVDocumentParser::fromFile($this->testFileComma, ',', '"', true);

        $streamedRows = [];
        foreach (CSVDocumentParser::streamRows($this->testFileComma, ',', '"', true) as $row) {
            $streamedRows[] = $row;
        }

        $this->assertEquals($docFromFile->countRows(), count($streamedRows), 'Anzahl der Zeilen sollte übereinstimmen');

        // Vergleiche einzelne Zeilen
        for ($i = 0; $i < min(5, count($streamedRows)); $i++) {
            $fromFileRow = $docFromFile->getRow($i);
            $streamedRow = $streamedRows[$i];

            $this->assertNotNull($fromFileRow);
            $this->assertEquals(
                $fromFileRow->toString(),
                $streamedRow->toString(),
                "Zeile $i sollte übereinstimmen"
            );
        }
    }

    public function test_count_rows(): void {
        if (!file_exists($this->testFileComma)) {
            $this->markTestSkipped('Test-Datei nicht gefunden');
        }

        // Zähle mit Header
        $countWithHeader = CSVDocumentParser::countRows($this->testFileComma, true);

        // Zähle ohne Header (Header wird mitgezählt)
        $countWithoutHeader = CSVDocumentParser::countRows($this->testFileComma, false);

        // Mit Header sollte eine Zeile weniger sein
        $this->assertEquals($countWithHeader + 1, $countWithoutHeader);

        // Vergleiche mit normalem Parsing
        $doc = CSVDocumentParser::fromFile($this->testFileComma, ',', '"', true);
        $this->assertEquals($doc->countRows(), $countWithHeader, 'countRows sollte gleiche Anzahl wie Document liefern');
    }

    // ===== Unpaarige Anführungszeichen =====

    /** @return array<string, array{callable(string): mixed}> */
    public static function fileReaders(): array {
        return [
            'streamRows' => [static fn (string $file): array => iterator_to_array(CSVDocumentParser::streamRows($file, ';'))],
            'streamAll' => [static fn (string $file): array => iterator_to_array(CSVDocumentParser::streamAll($file, ';'))],
            'fromFile' => [static fn (string $file): mixed => CSVDocumentParser::fromFile($file, ';')],
            'fromFileRange' => [static fn (string $file): mixed => CSVDocumentParser::fromFileRange($file, 2, 5, ';')],
            'processBatches' => [static fn (string $file): int => CSVDocumentParser::processBatches($file, static fn () => null, delimiter: ';')],
        ];
    }

    /** @param callable(string): mixed $read */
    #[DataProvider('fileReaders')]
    public function test_stray_quote_is_reported_at_its_own_line(callable $read): void {
        $file = $this->csvFile("Text;Menge\nRohr 15;1\nRohr 1/2\";5\nRohr 20;2\nRohr 25;3\n");

        $this->assertStringContainsString('Fehler beim Parsen der Zeile 3:', $this->messageOf($read, $file));
    }

    /** @param callable(string): mixed $read */
    #[DataProvider('fileReaders')]
    public function test_open_field_is_reported_at_its_first_line(callable $read): void {
        $file = $this->csvFile("Text;Menge\nRohr 15;1\n\"Rohr 20;2\nRohr 25;3\nRohr 32;4\nRohr 40;5\n");

        $this->assertStringContainsString('Fehler beim Parsen der Zeile 3:', $this->messageOf($read, $file));
    }

    public function test_count_rows_counts_lines_after_a_stray_quote(): void {
        $this->assertSame(3, CSVDocumentParser::countRows($this->csvFile("Text;Menge\nRohr 1/2\";5\nRohr 20;2\n\"mehr\nzeilig\";3\n")));
    }

    public function test_rows_are_numbered_by_their_first_line(): void {
        $file = $this->csvFile("Text;Menge\n\"Rohr\n\nverzinkt\";1\nBogen;2\n");

        $values = [];
        foreach (CSVDocumentParser::streamRows($file, ';') as $lineNumber => $row) {
            $values[$lineNumber] = $row->getField(0)?->getValue();
        }

        $this->assertSame([2 => "Rohr\n\nverzinkt", 5 => 'Bogen'], $values);
    }

    public function test_open_field_over_many_lines_is_read_in_linear_time(): void {
        $message = self::assertLinearTime(
            80_000,
            fn (int $lines): string => $this->csvFile("Text;Menge\n\"Rohr;5\n" . str_repeat("Artikel mit einer etwas längeren Bezeichnung;12\n", $lines)),
            fn (string $file): string => $this->messageOf(static fn (string $file): array => iterator_to_array(CSVDocumentParser::streamRows($file, ';')), $file),
        );

        $this->assertStringContainsString('Fehler beim Parsen der Zeile 2:', $message);
    }

    public function test_record_over_the_limit_stops_reading(): void {
        $file = $this->csvFile("Text;Menge\nRohr;1\n\"Rohr;5\n" . str_repeat(str_repeat('x', 1023) . "\n", intdiv(CSVDocumentParser::MAX_RECORD_BYTES, 1024) + 10));

        foreach ([static fn (): int => CSVDocumentParser::countRows($file), static fn (): array => iterator_to_array(CSVDocumentParser::streamRows($file, ';'))] as $read) {
            $exception = null;
            try {
                $read();
            } catch (DocumentLimitExceededException $e) {
                $exception = $e;
            }

            $this->assertNotNull($exception);
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $exception->getKind());
            $this->assertSame(CSVDocumentParser::MAX_RECORD_BYTES, $exception->getLimit());
            $this->assertStringContainsString('ab Zeile 3', $exception->getMessage());
        }
    }

    private function csvFile(string $content): string {
        $file = sys_get_temp_dir() . '/' . uniqid('csv', true) . '.csv';
        $this->temporaryFiles[] = $file;
        File::write($file, $content);

        return $file;
    }

    /** @param callable(string): mixed $read */
    private function messageOf(callable $read, string $file): string {
        try {
            $read($file);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return 'keine Ausnahme';
    }
}
