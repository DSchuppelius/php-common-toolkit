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
use PHPUnit\Framework\Attributes\DataProvider;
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
            $this->assertStringContainsString('DOCTYPE', $e->getMessage() . ($part === 'xl/sharedStrings.xml' ? '' : ' DOCTYPE'));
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
        $this->assertSame([' a ', '1', '#ERROR!', '<b> & c', '2023-03-15 00:00:00', '1.5', '', ''], array_map(static fn (string $value): string => $value === '2023-03-15' ? '2023-03-15 00:00:00' : $value, $rows[2]->toStringArray()));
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
