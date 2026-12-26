<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XLSXGeneratorTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Generators;

use CommonToolkit\Entities\XLSX\{Document, Row, Sheet};
use CommonToolkit\Generators\XLSX\XLSXGenerator;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Parsers\XLSXDocumentParser;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;
use ZipArchive;

class XLSXGeneratorTest extends BaseTestCase {
    private string $path;

    private string $timezone;

    protected function setUp(): void {
        parent::setUp();
        $this->path = sys_get_temp_dir() . '/ctk_xlsx_generator_' . uniqid() . '.xlsx';
        $this->timezone = date_default_timezone_get();
    }

    protected function tearDown(): void {
        date_default_timezone_set($this->timezone);
        File::tryDelete($this->path);
        parent::tearDown();
    }

    /** @param list<mixed> $values Eine Spalte */
    private function write(array $values, string $name = 'Daten'): void {
        $rows = array_map(static fn (mixed $value): Row => Row::fromArray([$value]), $values);
        XLSXGenerator::toFile(new Document([new Sheet($name, null, $rows)]), $this->path);
    }

    /** @return list<mixed> */
    private function read(): array {
        return array_values(XLSXDocumentParser::fromFile($this->path, false)->getFirstSheet()?->getColumn(0) ?? []);
    }

    private function part(string $name): string {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->path));
        $xml = (string) $zip->getFromName($name);
        $zip->close();
        $this->assertTrue((new DOMDocument)->loadXML($xml), "$name ist nicht wohlgeformt");

        return $xml;
    }

    public function test_characters_xml_does_not_know_survive(): void {
        $texts = ["Text\x0BZeile", "\x00\x1F", "Ende\u{FFFF}", 'wörtlich _x000B_ und _x0041_x0042_', "zwei\nZeilen", ' Rand ', '_x _X0041_'];
        $this->write($texts);

        $xml = $this->part('xl/sharedStrings.xml');
        $this->assertStringContainsString('<t>Text_x000B_Zeile</t>', $xml);
        $this->assertStringContainsString('<t>wörtlich _x005F_x000B_ und _x005F_x0041_x005F_x0042_</t>', $xml);
        // Ohne die Angabe schneidet Excel den Leerraum am Rand ab.
        $this->assertStringContainsString('<t xml:space="preserve"> Rand </t>', $xml);
        // Ein NUL-Byte aus einer fremden Mappe kommt nicht in die Werte.
        $texts[1] = "_x0000_\x1F";
        $this->assertSame($texts, $this->read());
    }

    public function test_escapes_of_other_programs_are_resolved_where_they_name_a_character(): void {
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><t>a_x000d_b</t></is></c></row>'
            . '<row r="2"><c r="A2" t="str"><v>_xD83D_ _x00E4_ _x0000_ _x12_</v></c></row></sheetData></worksheet>';
        $this->write(['leer']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->path));
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        $this->assertSame(["a\rb", '_xD83D_ ä _x0000_ _x12_'], $this->read());
    }

    public function test_invalid_utf8_stays_visible(): void {
        $this->write(["kaputt \xE4 Text"]);

        $this->assertSame(["kaputt \u{FFFD} Text"], $this->read());
    }

    public function test_document_properties_stay_well_formed(): void {
        $document = new Document([new Sheet('Daten')], "Erika\x0B", "Titel \xE4", null, new DateTimeImmutable('2026-06-01 00:30', new DateTimeZone('Europe/Berlin')));
        XLSXGenerator::toFile($document, $this->path);

        $this->assertStringContainsString('2026-05-31T22:30:00Z', $this->part('docProps/core.xml'));
        $parsed = XLSXDocumentParser::fromFile($this->path);
        $this->assertSame("Erika\u{FFFD}", $parsed->getCreator());
        $this->assertSame("Titel \u{FFFD}", $parsed->getTitle());
    }

    public function test_numbers_excel_cannot_store_become_error_cells(): void {
        $this->write([NAN, INF, -INF, 1.5]);

        $this->assertSame(['#NUM!', '#NUM!', '#NUM!', 1.5], $this->read());
    }

    /** @return array<string, array{string, string, string}> */
    public static function localTimes(): array {
        return [
            'nach Mitternacht, Vorgabe UTC' => ['UTC', 'Europe/Berlin', '2026-06-01 00:30:00'],
            'Mitternacht, Vorgabe UTC' => ['UTC', 'Europe/Berlin', '2026-06-01 00:00:00'],
            'spät am Abend, Vorgabe Berlin' => ['Europe/Berlin', 'America/New_York', '2026-06-01 23:30:00'],
            'Tag der Umstellung auf Sommerzeit' => ['Europe/Berlin', 'Europe/Berlin', '2026-03-29 08:00:00'],
            'Tag der Umstellung auf Winterzeit' => ['Europe/Berlin', 'UTC', '2026-10-25 23:59:59'],
            'vor dem Schalttag, den nur Excel kennt' => ['UTC', 'Asia/Tokyo', '1900-02-28 06:00:00'],
        ];
    }

    /** XLSX kennt keine Zeitzone: In der Zelle steht die Ortszeit des Werts, und so kommt sie zurück. */
    #[DataProvider('localTimes')]
    public function test_dates_keep_the_wall_clock(string $default, string $zone, string $local): void {
        date_default_timezone_set($default);
        $this->write([new DateTimeImmutable($local, new DateTimeZone($zone))]);

        $value = $this->read()[0];
        $this->assertInstanceOf(DateTimeInterface::class, $value);
        $this->assertSame($local, $value->format('Y-m-d H:i:s'));
        $this->assertSame($default, $value->getTimezone()->getName());
    }

    /** LibreOffice schneidet ab statt zu runden: Mit 14 Stellen zeigt es 00:29:59. */
    public function test_times_are_written_with_full_precision(): void {
        $this->write([new DateTimeImmutable('2026-06-01 00:30:00')]);

        $this->assertStringContainsString('<v>46174.020833333336</v>', $this->part('xl/worksheets/sheet1.xml'));
    }

    /** @return array<string, array{list<string>}> */
    public static function rejectedNames(): array {
        return [
            'leer' => [['']],
            'zu lang' => [[str_repeat('ä', 32)]],
            'zu lang in UTF-16' => [[str_repeat('a', 30) . '😀']],
            'Schrägstrich' => [['Soll/Haben']],
            'Klammer' => [['Umsatz [EUR]']],
            'Apostroph am Rand' => [["'Daten'"]],
            'Steuerzeichen' => [["Da\x0Bten"]],
            'kein UTF-8' => [["Umsätze \xE4"]],
            'doppelt' => [['Daten', 'DATEN']],
        ];
    }

    /** @param list<string> $names */
    #[DataProvider('rejectedNames')]
    public function test_sheet_names_excel_refuses_are_rejected(array $names): void {
        try {
            XLSXGenerator::toFile(new Document(array_map(static fn (string $name): Sheet => new Sheet($name), $names)), $this->path);
            $this->fail('InvalidArgumentException erwartet');
        } catch (InvalidArgumentException) {
            $this->assertFileDoesNotExist($this->path);
        }
    }

    public function test_allowed_sheet_names(): void {
        $names = [str_repeat('ä', 31), "Müller's & Söhne", '_x0041_', '2026-06 (1)'];
        XLSXGenerator::toFile(new Document(array_map(static fn (string $name): Sheet => new Sheet($name), $names)), $this->path);

        $this->assertSame($names, XLSXDocumentParser::fromFile($this->path)->getSheetNames());
    }
}
