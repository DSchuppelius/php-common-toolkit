<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XLSXDocumentParserLimitsTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Entities\XLSX;

use CommonToolkit\Entities\XLSX\{Document, Row};
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Parsers\XLSXDocumentParser;
use PHPUnit\Framework\Attributes\{DataProvider, RunInSeparateProcess};
use Tests\Contracts\BaseTestCase;
use ZipArchive;

/**
 * XLSX aus fremder Hand: keine DOCTYPE in irgendeinem Teil, keine Spalte
 * hinter XFD, kein Blatt, das erst beim Auffüllen groß wird, und eine
 * Zeilengrenze, die beim Lesen greift.
 */
class XLSXDocumentParserLimitsTest extends BaseTestCase {
    private const NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void {
        array_map('unlink', $this->files);
        $this->files = [];
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function partsWithDoctype(): array {
        $cases = [];
        foreach (['xl/sharedStrings.xml', 'xl/styles.xml', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'] as $part) {
            $cases[$part] = [$part, false];
            $cases["$part in UTF-16"] = [$part, true];
        }

        return $cases;
    }

    #[DataProvider('partsWithDoctype')]
    public function test_doctype_is_refused_in_every_part(string $part, bool $utf16): void {
        $entity = '<!DOCTYPE x [<!ENTITY e "' . str_repeat('A', 50_000) . '">]>';
        $parts = $this->parts('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>&e;</t></is></c></row>');
        $parts['xl/sharedStrings.xml'] = '<sst ' . self::NS . '><si><t>' . str_repeat('&e;', 2_000) . '</t></si></sst>';
        foreach ($parts as $name => $xml) {
            $parts[$name] = $name === $part ? $entity . $xml : str_replace('&e;', 'e', $xml);
        }
        if ($utf16) {
            $parts[$part] = "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $parts[$part], 'UTF-16LE', 'UTF-8');
        }
        $before = memory_get_peak_usage();

        try {
            XLSXDocumentParser::fromFile($this->file($parts));
            $this->fail('Eine DOCTYPE muss abgelehnt werden.');
        } catch (MalformedDocumentException $e) {
            $this->assertStringContainsString('DOCTYPE', $e->getMessage());
            $this->assertStringNotContainsString('AAAA', $e->getMessage());
        }
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    public function test_column_beyond_xfd_is_refused(): void {
        $last = XLSXDocumentParser::fromFile($this->file($this->parts('<row r="1"><c r="XFD1"><v>7</v></c></row>')), false);
        $this->assertSame(16384, $this->rows($last)[0]->count());
        $this->assertSame(7, $this->rows($last)[0]->getCell(16383)?->getValue());

        foreach (['XFE1', 'ZZZZZ1', 'XFDA1', str_repeat('Z', 500) . '1'] as $reference) {
            try {
                XLSXDocumentParser::fromFile($this->file($this->parts("<row r=\"1\"><c r=\"$reference\"><v>7</v></c></row>")), false);
                $this->fail("Spalte $reference muss abgelehnt werden.");
            } catch (MalformedDocumentException $e) {
                $this->assertStringContainsString('XFD', $e->getMessage());
            }
        }
    }

    public function test_sheet_of_almost_empty_wide_rows_is_refused(): void {
        $file = $this->file($this->parts(str_repeat('<row><c r="XFD1"><v>1</v></c></row>', 2_000)));

        try {
            XLSXDocumentParser::fromFile($file);
            $this->fail('32 Millionen leere Zellen müssen abgelehnt werden.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_STRUCTURE, $e->getKind());
        }
    }

    /** Jedes Blatt für sich ist erlaubt, erst alle zusammen sprengen den Speicher. */
    public function test_empty_cells_count_over_all_sheets(): void {
        $rows = str_repeat('<row><c r="XFD1"><v>1</v></c></row>', 200);
        $file = $this->file($this->sheets(array_fill(0, 6, $rows)));
        $this->assertCount(200, $this->rows(XLSXDocumentParser::fromFile($file, false, 3)));

        try {
            XLSXDocumentParser::fromFile($file, false);
            $this->fail('19 Millionen leere Zellen müssen abgelehnt werden.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_STRUCTURE, $e->getKind());
        }
    }

    public function test_row_without_references_ends_at_xfd(): void {
        $file = $this->file($this->parts('<row>' . str_repeat('<c><v>1</v></c>', 16_384) . '</row>'));
        $this->assertCount(16_384, $this->rows(XLSXDocumentParser::fromFile($file, false))[0]);

        foreach (['<c/>', '<c r="A1"/>'] as $cell) {
            try {
                XLSXDocumentParser::fromFile($this->file($this->parts('<row>' . str_repeat($cell, 16_386) . '</row>')), false);
                $this->fail('Eine Zeile hat höchstens 16384 Zellen.');
            } catch (MalformedDocumentException $e) {
                $this->assertStringContainsString('XFD', $e->getMessage());
            }
        }
    }

    public function test_cell_without_reference_follows_the_previous_one(): void {
        $rows = $this->rows(XLSXDocumentParser::fromFile($this->file($this->parts('<row><c r="B1"><v>1</v></c><c><v>2</v></c><c r="E1"><v>3</v></c></row>')), false));

        $this->assertSame(['', '1', '2', '', '3'], $rows[0]->toStringArray());
    }

    /**
     * Teile, die entpackt ein Vielfaches ihrer Dateigröße belegen.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function inflatingParts(): array {
        $relationships = 'xmlns="http://schemas.openxmlformats.org/package/2006/relationships"';

        return [
            'Zellformate' => ['xl/styles.xml', '<styleSheet ' . self::NS . '><cellXfs>', '<xf/>', '</cellXfs></styleSheet>'],
            'Texte' => ['xl/sharedStrings.xml', '<sst ' . self::NS . '>', '<si/>', '</sst>'],
            'Zeilen' => ['xl/worksheets/sheet1.xml', '<worksheet ' . self::NS . '><sheetData>', '<row/>', '</sheetData></worksheet>'],
            'Zellen' => ['xl/worksheets/sheet1.xml', '<worksheet ' . self::NS . '><sheetData>', '<row><c/><c/></row>', '</sheetData></worksheet>'],
            'Verweise' => ['xl/_rels/workbook.xml.rels', "<Relationships $relationships>", '<Relationship/>', '</Relationships>'],
        ];
    }

    #[DataProvider('inflatingParts')]
    public function test_elements_count_over_the_whole_workbook(string $part, string $start, string $element, string $end): void {
        $parts = $this->parts('<row r="1"><c r="A1"><v>1</v></c></row>');
        $parts[$part] = $start . str_repeat($element, 1_000_001) . $end;

        try {
            XLSXDocumentParser::fromFile($this->file($parts), false, null, 20_000_000);
            $this->fail('Eine Million fast leere Elemente müssen abgelehnt werden.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_STRUCTURE, $e->getKind());
        }
    }

    #[DataProvider('inflatingParts')]
    public function test_workbook_stops_before_the_memory_limit(string $part, string $start, string $element, string $end): void {
        $parts = $this->parts('<row r="1"><c r="A1"><v>1</v></c></row>');
        $xml = $start;
        for ($i = 0; $i < 300_000; $i++) {
            // Verschiedene Kennungen, damit jeder Verweis Platz belegt
            $xml .= $element === '<Relationship/>' ? "<Relationship Id=\"rId$i\" Target=\"worksheets/sheet$i.xml\"/>" : str_repeat($element, 4);
        }
        $parts[$part] = $xml . $end;
        $file = $this->file($parts);
        unset($xml, $parts);
        gc_collect_cycles();
        gc_mem_caches();
        $previous = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 40 * 1024 * 1024));

        try {
            XLSXDocumentParser::fromFile($file, false);
            $this->fail('Die Mappe passt nicht in den Speicher.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_MEMORY, $e->getKind());
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    /** Formate und Verzeichnisse gehen nicht als DOM in den Speicher, den das memory_limit nicht sieht. */
    #[RunInSeparateProcess]
    public function test_small_parts_are_streamed(): void {
        $parts = $this->parts('<row r="1"><c r="A1"><v>1</v></c></row>');
        foreach (['xl/styles.xml', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'docProps/core.xml'] as $part) {
            $xml = $parts[$part] ?? '<a/>';
            $parts[$part] = (string) preg_replace('~/>$|(</\w+>)$~', '', $xml);
            $parts[$part] .= (str_ends_with($xml, '/>') ? '>' : '') . str_repeat('<x/>', 700_000);
            preg_match('~^<(\w+)~', $xml, $root);
            $parts[$part] .= '</' . ($root[1] ?? 'a') . '>';
        }
        $file = $this->file($parts);
        unset($parts, $xml);
        $rss = $this->residentKilobytes();

        $this->assertSame(1, $this->rows(XLSXDocumentParser::fromFile($file, false))[0]->getCell(0)?->getValue());
        if ($rss !== null) {
            $this->assertLessThan(40_000, $this->residentKilobytes() - $rss);
        }
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function numbers(): array {
        return [
            'Ganzzahl' => ['42', 42],
            'negativ' => ['-7', -7],
            'führende Null' => ['007', 7],
            'Dezimalpunkt' => ['1.0', 1.0],
            'klein mit Exponent' => ['1E-3', 0.001],
            'klein mit kleinem e' => ['5e-05', 0.00005],
            'groß mit Exponent' => ['1E+20', 1.0E+20],
            'größte Ganzzahl' => ['9223372036854775807', PHP_INT_MAX],
            'lange Nummer' => ['12345678901234567890', '12345678901234567890'],
            'lange negative Nummer' => ['-12345678901234567890', '-12345678901234567890'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_keep_their_value(string $xml, mixed $expected): void {
        $cell = $this->rows(XLSXDocumentParser::fromFile($this->file($this->parts("<row><c><v>$xml</v></c></row>")), false))[0]->getCell(0);

        $this->assertSame($expected, $cell?->getValue());
        $this->assertTrue($cell?->isNumeric());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function numberFormats(): array {
        return [
            'Millimeter' => ['0.00 "mm"', false],
            'Kilometer je Stunde' => ['0 "km/h:"', false],
            'offenes Literal' => ['0 "mm', false],
            'Escape' => ['0 \\m\\m', false],
            'Farbe und Währung' => ['[Red]#,##0.00 [$GmbH yy]', false],
            'Abstand' => ['0_y_y', false],
            'Datum' => ['dd.mm.yyyy', true],
            'Datum mit Sprache' => ['[$-407]d. mmmm yyyy', true],
            'Datum mit Literal' => ['"am "dd/mm/yy', true],
            'verstrichene Zeit' => ['[h]:mm:ss', true],
            'verstrichene Minuten' => ['[mm]:ss', true],
            'nur verstrichene Minuten' => ['[mm]', true],
        ];
    }

    #[DataProvider('numberFormats')]
    public function test_only_date_formats_make_a_date(string $format, bool $isDate): void {
        $parts = $this->parts('<row><c s="1"><v>12.5</v></c></row>');
        $parts['xl/styles.xml'] = '<styleSheet ' . self::NS . '><numFmts><numFmt numFmtId="164" formatCode="' . htmlspecialchars($format, ENT_XML1 | ENT_QUOTES) . '"/></numFmts>'
            . '<cellStyleXfs><xf numFmtId="14"/></cellStyleXfs><cellXfs><xf numFmtId="0"/><xf numFmtId="164"/></cellXfs>'
            . '<dxfs><dxf><numFmt numFmtId="164" formatCode="General"/></dxf></dxfs></styleSheet>';
        $cell = $this->rows(XLSXDocumentParser::fromFile($this->file($parts), false))[0]->getCell(0);

        $this->assertSame($isDate, $cell?->isDate());
        if (!$isDate) {
            $this->assertSame(12.5, $cell->getValue());
        }
        $this->assertSame($format, $cell->getFormat());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sheetTargets(): array {
        return [
            'relativ' => ['worksheets/sheet1.xml'],
            'ab der Wurzel' => ['/xl/worksheets/sheet1.xml'],
            'mit Punkt' => ['./worksheets/sheet1.xml'],
            'über den Elternordner' => ['../xl/worksheets/sheet1.xml'],
            'Wurzel ohne Schrägstrich' => ['xl/worksheets/sheet1.xml'],
        ];
    }

    #[DataProvider('sheetTargets')]
    public function test_sheet_is_found_under_every_valid_target(string $target): void {
        $parts = $this->parts('<row r="1"><c r="A1"><v>1</v></c></row>');
        $parts['xl/_rels/workbook.xml.rels'] = str_replace('worksheets/sheet1.xml', $target, $parts['xl/_rels/workbook.xml.rels']);

        $document = XLSXDocumentParser::fromFile($this->file($parts), false);
        $this->assertCount(1, $document->getSheets());
        $this->assertSame(1, $this->rows($document)[0]->getCell(0)?->getValue());
    }

    public function test_missing_or_repeated_sheet_is_an_error(): void {
        $missing = $this->sheets(['<row><c><v>1</v></c></row>', '']);
        unset($missing['xl/worksheets/sheet2.xml']);
        $this->assertCount(1, XLSXDocumentParser::fromFile($this->file($missing), false, 0)->getSheets());

        $repeated = $this->sheets(['<row><c><v>1</v></c></row>', '']);
        $repeated['xl/_rels/workbook.xml.rels'] = str_replace('sheet2.xml', 'sheet1.xml', $repeated['xl/_rels/workbook.xml.rels']);

        foreach (['fehlt' => $missing, 'denselben' => $repeated] as $reason => $parts) {
            try {
                XLSXDocumentParser::fromFile($this->file($parts), false);
                $this->fail('Die Mappe ist unvollständig.');
            } catch (MalformedDocumentException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function test_metadata_is_read(): void {
        $parts = $this->parts('');
        $parts['docProps/core.xml'] = '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/">'
            . '<dc:creator>Erika &amp; Co</dc:creator><dc:title/><cp:lastModifiedBy>X</cp:lastModifiedBy><dcterms:created>2026-01-02T03:04:05Z</dcterms:created><dcterms:modified>kein Datum</dcterms:modified></cp:coreProperties>';

        $document = XLSXDocumentParser::fromFile($this->file($parts));
        $this->assertSame(['Erika & Co', '', null], [$document->getCreator(), $document->getTitle(), $document->getDescription()]);
        $this->assertSame('2026-01-02 03:04:05', $document->getCreated()?->format('Y-m-d H:i:s'));
        $this->assertNull($document->getModified());
    }

    /** Die Zeilengrenze greift beim Lesen, nicht erst nach dem Laden des ganzen Blatts. */
    public function test_row_limit_applies_while_reading(): void {
        $file = $this->file($this->parts(str_repeat('<row><c><v>1</v></c></row>', 600_000)));
        gc_collect_cycles();
        $rss = $this->residentKilobytes();

        $start = self::cpuSeconds();
        try {
            XLSXDocumentParser::fromFile($file, true, null, XLSXDocumentParser::DEFAULT_MAX_UNCOMPRESSED_BYTES, 100);
            $this->fail('Die Zeilengrenze muss greifen.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ROWS, $e->getKind());
        }
        $this->assertLessThan(1.5, self::cpuSeconds() - $start);
        if ($rss !== null) {
            $this->assertLessThan(60_000, $this->residentKilobytes() - $rss, 'Kein DOM des ganzen Blatts.');
        }
    }

    public function test_damaged_sheet_is_refused_instead_of_read_as_empty(): void {
        foreach (['<row r="1"><c r="A1"><v>1</v></c></row><row', '<row r="1"><c r="A1"><v>1</v></row>'] as $rows) {
            $parts = $this->parts('');
            $parts['xl/worksheets/sheet1.xml'] = '<worksheet ' . self::NS . "><sheetData>$rows";
            try {
                XLSXDocumentParser::fromFile($this->file($parts), false);
                $this->fail('Ein beschädigtes Blatt muss abgelehnt werden.');
            } catch (MalformedDocumentException $e) {
                $this->assertStringContainsString('xl/worksheets/sheet1.xml', $e->getMessage());
            }
        }
    }

    /** Beschädigte Metadaten kosten nur die Metadaten. */
    public function test_damaged_metadata_does_not_refuse_the_file(): void {
        $parts = $this->parts('<row r="1"><c r="A1"><v>1</v></c></row>');
        $parts['docProps/core.xml'] = '<cp:coreProperties><dc:creator>Muster & Co</dc:creator>';

        $document = XLSXDocumentParser::fromFile($this->file($parts), false);
        $this->assertNull($document->getCreator());
        $this->assertSame(1, $this->rows($document)[0]->getCell(0)?->getValue());
    }

    public function test_cell_forms_are_read_as_before(): void {
        $parts = $this->parts(
            '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="C2" t="s"><v>1</v></c><c r="D2"/></row>'
            . '<!-- Kommentar --><row r="5"/>'
            . '<row><c t="inlineStr"><is><t xml:space="preserve"> a </t></is></c><c t="b"><v>1</v></c><c t="e"><v>#DIV/0!</v></c>'
            . '<c t="str"><f>A1&amp;"x"</f><v><![CDATA[<b>]]> &amp; c</v></c><c s="1"><v>45000</v></c><c><v>1.5</v></c><c><v/></c><c t="s"><v>2</v></c></row>'
        );
        $parts['xl/sharedStrings.xml'] = '<sst ' . self::NS . "><si><t>eins</t></si><si><r><rPr><b/></rPr><t>zw</t></r>\n<r><t>ei</t></r></si><si/></sst>";
        $parts['xl/styles.xml'] = '<styleSheet ' . self::NS . '><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>';

        $rows = $this->rows(XLSXDocumentParser::fromFile($this->file($parts), false));
        $this->assertSame([2, 5, 0], array_map(static fn (Row $row): int => $row->getRowIndex(), $rows));
        $this->assertSame([['eins', '', 'zwei', ''], []], [$rows[0]->toStringArray(), $rows[1]->toStringArray()]);
        $this->assertSame([' a ', '1', '#DIV/0!', '<b> & c', '2023-03-15 00:00:00', '1.5', '', ''], array_map(static fn (string $value): string => $value === '2023-03-15' ? '2023-03-15 00:00:00' : $value, $rows[2]->toStringArray()));
    }

    /**
     * @return array<string, string>
     */
    private function parts(string $rows): array {
        return [
            'xl/workbook.xml' => '<workbook ' . self::NS . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Blatt" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/styles.xml' => '<styleSheet ' . self::NS . '/>',
            'xl/worksheets/sheet1.xml' => '<worksheet ' . self::NS . "><sheetData>$rows</sheetData></worksheet>",
        ];
    }

    /**
     * Mappe mit einem Blatt je Eintrag.
     *
     * @param list<string> $sheets Zeilen je Blatt
     * @return array<string, string>
     */
    private function sheets(array $sheets): array {
        $parts = $this->parts('');
        $names = $targets = '';
        foreach ($sheets as $index => $rows) {
            $number = $index + 1;
            $names .= "<sheet name=\"Blatt $number\" sheetId=\"$number\" r:id=\"rId$number\"/>";
            $targets .= "<Relationship Id=\"rId$number\" Target=\"worksheets/sheet$number.xml\"/>";
            $parts["xl/worksheets/sheet$number.xml"] = '<worksheet ' . self::NS . "><sheetData>$rows</sheetData></worksheet>";
        }
        $parts['xl/workbook.xml'] = '<workbook ' . self::NS . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $names . '</sheets></workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $targets . '</Relationships>';

        return $parts;
    }

    /**
     * @param array<string, string> $parts
     */
    private function file(array $parts): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $this->files[] = $file;
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();

        return $file;
    }

    /**
     * @return Row[]
     */
    private function rows(Document $document): array {
        return $document->getSheets()[0]->getRows();
    }

    private function residentKilobytes(): ?int {
        $status = @file_get_contents('/proc/self/status');

        return $status !== false && preg_match('/^VmHWM:\s+(\d+)/m', $status, $m) === 1 ? (int) $m[1] : null;
    }
}
