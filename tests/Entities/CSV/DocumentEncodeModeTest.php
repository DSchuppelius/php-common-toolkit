<?php
/*
 * Created on   : Wed Jul 01 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DocumentEncodeModeTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Entities\CSV;

use CommonToolkit\Builders\CSVDocumentBuilder;
use CommonToolkit\Entities\CSV\{DataLine, HeaderLine};
use CommonToolkit\Entities\CSV\Document;
use CommonToolkit\Generators\CSV\CSVGenerator;
use CommonToolkit\Helper\Data\CSV\StringHelper;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Parsers\CSVDocumentParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class DocumentEncodeModeTest extends BaseTestCase {
    private function buildDoc(): Document {
        return (new CSVDocumentBuilder)
            ->setHeader(new HeaderLine(['a', 'b', 'c'], ';', '"'))
            ->addRow(new DataLine(['Meyer; Sohn', 'sagt "hallo"', 'plain'], ';', '"'))
            ->build();
    }

    public function test_encode_mode_safely_quotes_fresh_values(): void {
        // Opt-in: aus Rohwerten erzeugte Felder werden RFC-4180-sicher encodiert.
        $encoded = $this->buildDoc()->toString(';', '"', null, null, true);

        $this->assertStringContainsString('"Meyer; Sohn";"sagt ""hallo""";plain', $encoded);

        // Die Datenzeile splittet wieder in genau 3 Felder — das ; im Wert ist
        // geschützt (kein zusätzlicher Spaltentrenner).
        $lines = preg_split('/\r\n|\n/', $encoded) ?: [];
        $this->assertCount(3, StringHelper::parseLineToFields($lines[1], ';', '"'));
    }

    public function test_default_is_rfc_safe_and_false_opts_into_roundtrip(): void {
        $doc = $this->buildDoc();

        // Default (encodeValues=true): RFC-4180-sichere Ausgabe.
        $this->assertStringContainsString('"Meyer; Sohn"', $doc->toString(';', '"'));

        // Explizit false = bisheriges round-trip-Verhalten (Opt-out): frisch
        // gebaute Werte werden NICHT umschlossen.
        $this->assertStringNotContainsString('"Meyer; Sohn"', $doc->toString(';', '"', null, null, false));
    }

    /** @return array<string, array{string}> */
    public static function rfc4180Files(): array {
        return [
            'Zollzeichen' => ["Text;Menge\n\"5\"\" Rohr\";2"],
            'ganz in Anführungszeichen' => ["Text;Menge\n\"\"\"Zur Post\"\"\";2"],
            'Anführungszeichen am Rand' => ["Text;Menge\n\"\"\"Muster\"\" GmbH\";2\n\"Rohr 5\"\"\";3"],
            'Trennzeichen und Umbruch' => ["Text;Menge\n\"A \"\"B\"\"; C\nD\";2"],
            'ungequotete Werte' => ["Betrag;Aktiv;Nummer\n1.234,50;false;99999999999999999999\n1E-3;true;+5"],
            'in der Kopfzeile' => ["\"Maß \"\"Zoll\"\"\";Menge\nRohr;2"],
        ];
    }

    #[DataProvider('rfc4180Files')]
    public function test_reading_and_writing_gives_the_same_file(string $csv): void {
        $doc = CSVDocumentParser::fromString($csv, ';');

        $this->assertSame($csv, str_replace("\r\n", "\n", $doc->toString()));
        $this->assertSame($csv, str_replace("\r\n", "\n", (new CSVGenerator)->generate($doc)));
    }

    public function test_columns_and_assoc_rows_are_decoded(): void {
        $doc = CSVDocumentParser::fromString("\"Maß \"\"Zoll\"\"\";Text;Leer\n1;\"5\"\" Rohr\";\"\"\n2;\"\"\"Zur Post\"\"\";\"\"\"\"", ';');

        $this->assertSame([
            ['Maß "Zoll"' => '1', 'Text' => '5" Rohr', 'Leer' => ''],
            ['Maß "Zoll"' => '2', 'Text' => '"Zur Post"', 'Leer' => ''],
        ], $doc->toAssoc());
        $this->assertSame(['5" Rohr', '"Zur Post"'], $doc->getColumnByName('Text'));
        $this->assertSame(['5" Rohr', '"Zur Post"'], $doc->getColumnByIndex(1));
        // Der Spaltenname aus toAssoc() findet die Spalte, die Schreibweise der Datei weiterhin auch.
        $this->assertSame(['1', '2'], $doc->getColumnByName('Maß "Zoll"'));
        $this->assertSame(['1', '2'], $doc->getColumnByName('Maß ""Zoll""'));
        $this->assertTrue($doc->getHeader()?->hasColumn('Maß "Zoll"'));
    }

    public function test_other_enclosure_is_encoded_for_the_target(): void {
        $doc = CSVDocumentParser::fromString("Text;Menge\n'Peter''s \"Eck\"';2", ';', "'");

        $this->assertSame([['Text' => 'Peter\'s "Eck"', 'Menge' => '2']], $doc->toAssoc());
        $this->assertStringEndsWith('"Peter\'s ""Eck""";2', $doc->toString(';', '"'));
    }

    /** @param list<list<string>> $rows */
    private static function document(array $rows): Document {
        return new Document(new HeaderLine(['=Name', 'Betrag'], ';'), array_map(static fn (array $row): DataLine => new DataLine($row, ';'), $rows), ';');
    }

    public function test_formulas_are_written_as_text_on_request(): void {
        $document = self::document([['=HYPERLINK("https://beispiel.test";"x")', '-5,00'], ['=1', '@SUM(A1)'], ['Müller', '+1']]);
        $plain = "=Name;Betrag\n\"=HYPERLINK(\"\"https://beispiel.test\"\";\"\"x\"\")\";-5,00\n=1;@SUM(A1)\nMüller;+1";
        $guarded = "'=Name;Betrag\n\"'=HYPERLINK(\"\"https://beispiel.test\"\";\"\"x\"\")\";'-5,00\n'=1;'@SUM(A1)\nMüller;'+1";
        $generator = new CSVGenerator;

        $this->assertSame($plain, $document->toString());
        $this->assertSame($guarded, $generator->generate($document, guardFormulaInjection: true));
        $this->assertSame("\xEF\xBB\xBF" . $guarded, $generator->generateWithBom($document, guardFormulaInjection: true));
        // Vorzeichen von Beträgen bleiben mit eigener Liste stehen.
        $this->assertStringContainsString(";-5,00\n'=1;'@SUM(A1)\nMüller;+1", $generator->generate($document, guardFormulaInjection: true, formulaPrefixes: ['=', '@']));
    }

    public function test_a_document_carries_its_formula_guard(): void {
        $document = self::document([['=1+1', '-5,00']]);
        $document->setGuardFormulaInjection(true, ['=']);

        $this->assertTrue($document->getGuardFormulaInjection());
        $this->assertSame("'=Name;Betrag\n'=1+1;-5,00", $document->toString());
        $this->assertSame("'=Name;Betrag\n'=1+1;-5,00", $document->sliceRows(0, 1)->toString());
        $this->assertSame("=Name;Betrag\n=1+1;-5,00", (new CSVGenerator)->generate($document, guardFormulaInjection: false));

        $path = sys_get_temp_dir() . '/ctk_csv_guard_' . uniqid() . '.csv';
        try {
            $document->toFile($path, withBom: false);
            $this->assertSame("'=Name;Betrag\n'=1+1;-5,00", File::read($path));
        } finally {
            File::tryDelete($path);
        }
    }

    /** Die Wiedergabe des gelesenen Quotings ändert keine Werte und kann nichts entschärfen. */
    public function test_the_guard_needs_encoded_values(): void {
        $document = self::document([['=1+1', '1']]);
        $document->setGuardFormulaInjection(true);

        $this->expectException(InvalidArgumentException::class);
        $document->toString(encodeValues: false);
    }
}
