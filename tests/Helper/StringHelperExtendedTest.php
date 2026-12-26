<?php
/*
 * Created on   : Wed Jan 08 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StringHelperExtendedTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\StringHelper;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class StringHelperExtendedTest extends BaseTestCase {
    public function test_slugify(): void {
        $this->assertEquals('hello-world', StringHelper::slugify('Hello World'));
        $this->assertEquals('mueller-strasse', StringHelper::slugify('Müller Straße'));
        $this->assertEquals('test-und-mehr', StringHelper::slugify('Test & mehr'));
        $this->assertEquals('multiple-spaces', StringHelper::slugify('Multiple    Spaces'));
        $this->assertEquals('Hello_World', StringHelper::slugify('Hello World', '_', false));
    }

    public function test_camel_to_snake(): void {
        $this->assertEquals('hello_world', StringHelper::camelToSnake('helloWorld'));
        $this->assertEquals('my_test_method', StringHelper::camelToSnake('myTestMethod'));
        $this->assertEquals('http_response', StringHelper::camelToSnake('HttpResponse'));
    }

    public function test_snake_to_camel(): void {
        $this->assertEquals('helloWorld', StringHelper::snakeToCamel('hello_world'));
        $this->assertEquals('myTestMethod', StringHelper::snakeToCamel('my_test_method'));
        $this->assertEquals('HelloWorld', StringHelper::snakeToCamel('hello_world', true));
    }

    public function test_kebab_to_camel(): void {
        $this->assertEquals('helloWorld', StringHelper::kebabToCamel('hello-world'));
        $this->assertEquals('myTestMethod', StringHelper::kebabToCamel('my-test-method'));
        $this->assertEquals('HelloWorld', StringHelper::kebabToCamel('hello-world', true));
    }

    public function test_camel_to_kebab(): void {
        $this->assertEquals('hello-world', StringHelper::camelToKebab('helloWorld'));
        $this->assertEquals('my-test-method', StringHelper::camelToKebab('myTestMethod'));
    }

    public function test_mask(): void {
        $this->assertEquals('****1234', StringHelper::mask('12341234', 0, 4));
        $this->assertEquals('12****34', StringHelper::mask('12341234', 2, 2));
        $this->assertEquals('1******4', StringHelper::mask('12341234', 1, 1));
        $this->assertEquals('1234', StringHelper::mask('1234', 2, 2)); // Zu kurz zum Maskieren
    }

    public function test_mask_email(): void {
        $this->assertEquals('j***@example.com', StringHelper::maskEmail('john@example.com'));
        $this->assertEquals('ab@example.com', StringHelper::maskEmail('ab@example.com')); // Zu kurz zum Maskieren
        $this->assertEquals('a**@example.com', StringHelper::maskEmail('abc@example.com'));
    }

    public function test_word_count(): void {
        $this->assertEquals(3, StringHelper::wordCount('Eins zwei drei'));
        $this->assertEquals(5, StringHelper::wordCount('Dies ist ein längerer Text'));
        $this->assertEquals(0, StringHelper::wordCount(''));
        $this->assertEquals(1, StringHelper::wordCount('Wort'));
    }

    public function test_starts_with(): void {
        $this->assertTrue(StringHelper::startsWith('Hello World', 'Hello'));
        $this->assertFalse(StringHelper::startsWith('Hello World', 'hello'));
        $this->assertTrue(StringHelper::startsWith('Hello World', 'hello', false));
    }

    public function test_ends_with(): void {
        $this->assertTrue(StringHelper::endsWith('Hello World', 'World'));
        $this->assertFalse(StringHelper::endsWith('Hello World', 'world'));
        $this->assertTrue(StringHelper::endsWith('Hello World', 'world', false));
    }

    public function test_excerpt(): void {
        $text = 'Dies ist ein längerer Text mit vielen Wörtern darin.';
        $excerpt = StringHelper::excerpt($text, 'längerer', 10);
        $this->assertNotNull($excerpt);
        $this->assertStringContainsString('längerer', $excerpt);
        $this->assertStringStartsWith('...', $excerpt);

        $this->assertNull(StringHelper::excerpt($text, 'nichtvorhanden'));
    }

    public function test_title_case(): void {
        $this->assertEquals('Hello World', StringHelper::titleCase('hello world'));
        $this->assertEquals('Müller Und Meier', StringHelper::titleCase('müller und meier'));
    }

    public function test_reverse(): void {
        $this->assertEquals('olleH', StringHelper::reverse('Hello'));
        $this->assertEquals('relläM', StringHelper::reverse('Mäller'));
    }

    public function test_is_alpha(): void {
        $this->assertTrue(StringHelper::isAlpha('Hello'));
        $this->assertTrue(StringHelper::isAlpha('Müller'));
        $this->assertFalse(StringHelper::isAlpha('Hello123'));
        $this->assertFalse(StringHelper::isAlpha('Hello World'));
    }

    public function test_is_alphanumeric(): void {
        $this->assertTrue(StringHelper::isAlphanumeric('Hello123'));
        $this->assertTrue(StringHelper::isAlphanumeric('Müller2'));
        $this->assertFalse(StringHelper::isAlphanumeric('Hello 123'));
    }

    public function test_is_numeric(): void {
        $this->assertTrue(StringHelper::isNumeric('12345'));
        $this->assertFalse(StringHelper::isNumeric('123.45'));
        $this->assertFalse(StringHelper::isNumeric('abc'));
    }

    public function test_count_occurrences(): void {
        $this->assertEquals(3, StringHelper::countOccurrences('ababab', 'ab'));
        $this->assertEquals(2, StringHelper::countOccurrences('Hello HELLO', 'hello', false));
        $this->assertEquals(1, StringHelper::countOccurrences('Hello HELLO', 'Hello', true));
    }

    public function test_pad(): void {
        $this->assertEquals('test      ', StringHelper::pad('test', 10));
        $this->assertEquals('      test', StringHelper::pad('test', 10, ' ', STR_PAD_LEFT));
        $this->assertEquals('   test   ', StringHelper::pad('test', 10, ' ', STR_PAD_BOTH));
        $this->assertEquals('test000000', StringHelper::pad('test', 10, '0'));
    }

    public function test_remove_digits(): void {
        $this->assertEquals('abc', StringHelper::removeDigits('a1b2c3'));
        $this->assertEquals('Hello', StringHelper::removeDigits('Hello'));
    }

    public function test_extract_digits(): void {
        $this->assertEquals('123', StringHelper::extractDigits('a1b2c3'));
        $this->assertEquals('', StringHelper::extractDigits('Hello'));
    }

    public function test_normalize_line_endings(): void {
        $text = "Line1\r\nLine2\rLine3\nLine4";
        $normalized = StringHelper::normalizeLineEndings($text, "\n");
        $this->assertEquals("Line1\nLine2\nLine3\nLine4", $normalized);
    }

    public function test_collapse_whitespace(): void {
        $this->assertEquals('a b c', StringHelper::collapseWhitespace('a    b    c'));
        $this->assertEquals('hello world', StringHelper::collapseWhitespace("hello\t\n  world"));
    }

    public function test_collapse_whitespace_unicode_opt_in(): void {
        $nbsp = "a\u{00A0}\u{00A0}b\u{202F}c\u{3000} d";
        // Standard unverändert: NBSP & Co. bleiben stehen.
        $this->assertSame($nbsp, StringHelper::collapseWhitespace($nbsp));
        $this->assertSame('a b c d', StringHelper::collapseWhitespace($nbsp, true));
        $this->assertSame(' a b ', StringHelper::collapseWhitespace("\u{00A0}a\u{2009}\tb\u{2028}", true));
        $this->assertSame('', StringHelper::collapseWhitespace(null, true));
        $this->assertSame('', StringHelper::collapseWhitespace('', true));
        // Kein Leerraum im Unicode-Sinn: ZWSP bleibt erhalten.
        $this->assertSame("a\u{200B}b", StringHelper::collapseWhitespace("a\u{200B}b", true));
        // Ungültiges UTF-8 → ASCII-Variante statt Leerstring.
        $this->assertSame("a b\xFF", StringHelper::collapseWhitespace("a \t b\xFF", true));
    }

    public function test_remove_whitespace(): void {
        $this->assertSame('DE123456789', StringHelper::removeWhitespace("DE 123\t456\n789"));
        $this->assertSame('', StringHelper::removeWhitespace(null));
        $this->assertSame('', StringHelper::removeWhitespace(" \t "));
        // NBSP nur mit $unicode.
        $this->assertSame("12\u{00A0}345", StringHelper::removeWhitespace("12\u{00A0}345"));
        $this->assertSame('12345', StringHelper::removeWhitespace("12\u{00A0}3\u{202F}45", true));
        // Ungültiges UTF-8 → ASCII-Variante statt Leerstring.
        $this->assertSame("ab\xFF", StringHelper::removeWhitespace("a b\xFF", true));
    }

    public function test_normalize_whitespace_unicode_opt_in(): void {
        $input = "\u{00A0} Preis:\u{00A0}\u{00A0}12\u{202F}€ \u{3000}";
        // Standard unverändert: NBSP am Rand bleibt, nur ASCII-Leerraum wird behandelt.
        $this->assertSame("\u{00A0} Preis:\u{00A0}\u{00A0}12\u{202F}€ \u{3000}", StringHelper::normalizeWhitespace($input));
        $this->assertSame('Preis: 12 €', StringHelper::normalizeWhitespace($input, true));
        $this->assertSame('', StringHelper::normalizeWhitespace("\u{00A0}\u{3000}\t", true));
        $this->assertSame('', StringHelper::normalizeWhitespace(null, true));
        $this->assertSame("a b\xFF", StringHelper::normalizeWhitespace(" a \n b\xFF ", true));
    }

    public function test_wrap(): void {
        $text = 'Dies ist ein langer Text der umgebrochen werden soll.';
        $wrapped = StringHelper::wrap($text, 20);
        $lines = explode("\n", $wrapped);

        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(20, mb_strlen($line));
        }
    }

    public function test_wrap_with_cut(): void {
        $text = 'Superlangeeeeesssssswort';
        $wrapped = StringHelper::wrap($text, 10, "\n", true);
        $lines = explode("\n", $wrapped);

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(10, mb_strlen($line));
        }
    }

    public function test_between(): void {
        $text = 'Vor [Inhalt] Nach';
        $this->assertEquals('Inhalt', StringHelper::between($text, '[', ']'));
        $this->assertEquals('[Inhalt]', StringHelper::between($text, '[', ']', true));
        $this->assertNull(StringHelper::between($text, '{', '}'));
    }

    public function test_contains_any(): void {
        $text = 'Hello World';
        $this->assertTrue(StringHelper::containsAny($text, ['Hello', 'Goodbye']));
        $this->assertTrue(StringHelper::containsAny($text, ['World']));
        $this->assertFalse(StringHelper::containsAny($text, ['Goodbye', 'Farewell']));
        $this->assertTrue(StringHelper::containsAny($text, ['hello'], false));
        $this->assertFalse(StringHelper::containsAny($text, ['hello'], true));
    }

    public function test_contains_all(): void {
        $text = 'Hello World Test';
        $this->assertTrue(StringHelper::containsAll($text, ['Hello', 'World']));
        $this->assertFalse(StringHelper::containsAll($text, ['Hello', 'Goodbye']));
        $this->assertTrue(StringHelper::containsAll($text, []));
        $this->assertTrue(StringHelper::containsAll($text, ['hello', 'world'], false));
    }

    public function test_strip_html(): void {
        $html = '<p>Hello <strong>World</strong></p>';
        $this->assertEquals('Hello World', StringHelper::stripHtml($html));
    }

    public function test_repeat(): void {
        $this->assertEquals('abcabcabc', StringHelper::repeat('abc', 3));
        $this->assertEquals('abc-abc-abc', StringHelper::repeat('abc', 3, '-'));
        $this->assertEquals('', StringHelper::repeat('abc', 0));
        $this->assertEquals('', StringHelper::repeat('abc', -1));
    }

    public function test_repair_invalid_utf8_keeps_valid_characters_and_maps_invalid_bytes(): void {
        $this->assertSame('abc', StringHelper::repairInvalidUtf8('abc'));
        $this->assertSame("G\u{00DC}NTER", StringHelper::repairInvalidUtf8("G\xDCNTER"));
        // gemischt: gueltiges UTF-8 bleibt, nur das einzelne Latin-1-Byte wird umgedeutet
        $this->assertSame("\u{00DC}\u{00E4}x", StringHelper::repairInvalidUtf8("\xDC\xC3\xA4x"));
        $this->assertSame("B\u{00F6}ke \u{20AC} \u{20AC}", StringHelper::repairInvalidUtf8("B\xF6ke \xE2\x82\xAC \x80"));
    }

    /**
     * Lange gueltige Strecke vor dem Legacy-Byte: der gierige Lauf brach mit
     * "JIT stack limit exhausted" ab, mb_scrub() machte das Byte zu "?"
     * (MT940 mit 18 KB, ckonverter 22.10.2026).
     */
    public function test_repair_invalid_utf8_survives_long_valid_runs(): void {
        $text = str_repeat("Zeile mit M\u{00FC}nchen und Text\r\n", 20000) . "Abrechnungsgeb\xFChr";

        $repaired = StringHelper::repairInvalidUtf8($text);

        $this->assertTrue(mb_check_encoding($repaired, 'UTF-8'));
        $this->assertStringEndsWith("Abrechnungsgeb\u{00FC}hr", $repaired);
        $this->assertStringNotContainsString('?', $repaired);
    }

    /**
     * Die ungueltigen Bytes bestimmen ihr Encoding selbst: CP850 hinter einem
     * ASCII-Dateianfang wurde fest als Windows-1252 gelesen ("Gesch" + 0x84 + "ft"
     * als Anfuehrungszeichen statt "Geschaeft", v1-Bankumsaetze, 22.10.2026).
     */
    public function test_legacy_encoding_of_invalid_bytes(): void {
        $this->assertSame('CP850', StringHelper::legacyEncodingOfInvalidBytes("Umbuchung Gesch\x84ft zu Gesch\x84ft, Gr\x81\xE1e"));
        $this->assertContains(StringHelper::legacyEncodingOfInvalidBytes("Gr\xFCn und Stra\xDFe, M\xFCnchen"), ['Windows-1252', 'ISO-8859-1', 'ISO-8859-15']);
        // gueltige UTF-8-Zeichen zaehlen nicht als Legacy-Bytes
        $this->assertSame('CP850', StringHelper::legacyEncodingOfInvalidBytes("M\u{00FC}nchen \u{00E4}\u{00F6} Gesch\x84ft Gesch\x84ftsjahr"));
        $this->assertSame('Windows-1252', StringHelper::legacyEncodingOfInvalidBytes('rein ascii'));
        $this->assertSame("Gesch\u{00E4}ft", StringHelper::repairInvalidUtf8("Gesch\x84ft", null));
    }

    /** Lange Texte: die Heuristik sieht nur Fenster um die Legacy-Bytes, Ergebnis gleich. */
    public function test_legacy_encoding_of_invalid_bytes_samples_long_texts(): void {
        $text = str_repeat("Zeile mit M\u{00FC}nchen und Text;1,00;Gesch\x84ft;Gr\x81\xE1e\r\n", 40000);
        $this->assertGreaterThan(1_000_000, strlen($text));

        $start = microtime(true);
        $this->assertSame('CP850', StringHelper::legacyEncodingOfInvalidBytes($text));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    /** @return array<string, array{int, string, string}> */
    public static function tightLengths(): array {
        return [
            'kürzer als das Suffix' => [2, '...', 'ab'],
            'so lang wie das Suffix' => [3, '...', 'abc'],
            'gerade länger als das Suffix' => [4, '...', 'a...'],
            'null' => [0, '...', ''],
            'negativ' => [-5, '...', ''],
            'negativ ohne Suffix' => [-5, '', ''],
        ];
    }

    #[DataProvider('tightLengths')]
    public function test_truncate_never_exceeds_the_maximum(int $maxLength, string $suffix, string $expected): void {
        $this->assertSame($expected, StringHelper::truncate('abcdefgh', $maxLength, $suffix));
    }

    public function test_wrap_breaks_where_the_white_space_does_not_fit(): void {
        $this->assertSame("Rechnung\nNr", StringHelper::wrap('Rechnung   Nr', 10));
        $this->assertSame("Rechnung\nNr 7", StringHelper::wrap("Rechnung \t Nr 7", 10));
        $this->assertSame('Rechnung Nr', StringHelper::wrap('Rechnung Nr', 11));
    }

    public function test_parse_to_typed_value_keeps_phone_numbers(): void {
        $this->assertSame('+4930123456', StringHelper::parseToTypedValue('+4930123456'));
        $this->assertSame(100, StringHelper::parseToTypedValue('+100'));
        $this->assertSame(12.5, StringHelper::parseToTypedValue('+12,50'));
    }

    public function test_parse_to_typed_value_reads_numbers_without_timestamps(): void {
        $this->assertInstanceOf(DateTimeImmutable::class, StringHelper::parseToTypedValue('1234567890'));
        $this->assertSame(1234567890, StringHelper::parseToTypedValue('1234567890', detectTimestamps: false));
        $this->assertInstanceOf(DateTimeImmutable::class, StringHelper::parseToTypedValue('2024-01-15', detectTimestamps: false));
    }
}
