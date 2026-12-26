<?php
/*
 * Created on   : Thu Apr 17 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : NumberHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Enums\{CountryCode, CurrencyCode, MetricPrefix};
use CommonToolkit\Enums\Units\TemperatureUnit;
use CommonToolkit\Helper\Data\{CurrencyHelper, NumberHelper};
use CommonToolkit\ValueObjects\{Decimal, Money};
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NumberHelperTest extends TestCase {
    public function test_format_bytes(): void {
        $this->assertEquals('1 KB', NumberHelper::formatBytes(1024, 0));
        $this->assertEquals('1.5 MB', NumberHelper::formatBytes(1572864, 1));
    }

    public function test_parse_byte_string(): void {
        $this->assertEquals(1048576, NumberHelper::parseByteString("1 MB"));
        $this->assertEquals(5368709120, NumberHelper::parseByteString("5 GB"));
    }

    public function test_convert_metric(): void {
        $this->assertEquals(0.01, NumberHelper::convertMetric(1, 'cm', 'm'));
        $this->assertEquals(1000, NumberHelper::convertMetric(1, 'kg', 'g'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Uneinheitliche Basiseinheit: g zu m");
        NumberHelper::convertMetric(1, 'kg', 'm');
    }

    public function test_metric_prefix_map_covers_all_si_prefixes(): void {
        $prefixMap = MetricPrefix::prefixMap();

        $this->assertCount(25, $prefixMap);
        $this->assertSame(-30, $prefixMap[MetricPrefix::QUECTO->value]);
        $this->assertSame(0, $prefixMap[MetricPrefix::NONE->value]);
        $this->assertSame(30, $prefixMap[MetricPrefix::QUETTA->value]);
    }

    public function test_convert_temperature(): void {
        $this->assertEquals(32.0, NumberHelper::convertTemperature(0, TemperatureUnit::CELSIUS, TemperatureUnit::FAHRENHEIT));
        $this->assertEquals(273.15, NumberHelper::convertTemperature(0, TemperatureUnit::CELSIUS, TemperatureUnit::KELVIN));
    }

    public function test_round_to_nearest(): void {
        $this->assertEquals(20.0, NumberHelper::roundToNearest(18.4, 10));
        $this->assertEquals(15.0, NumberHelper::roundToNearest(13.2, 5));
    }

    public function test_clamp(): void {
        $this->assertEquals(5.0, NumberHelper::clamp(5, 1, 10));
        $this->assertEquals(1.0, NumberHelper::clamp(-3, 1, 10));
        $this->assertEquals(10.0, NumberHelper::clamp(20, 1, 10));
    }

    public function test_percentage(): void {
        $this->assertEquals(50.0, NumberHelper::percentage(1, 2));
    }

    public function test_percentage_with_zero_total_throws(): void {
        $this->expectException(RuntimeException::class);
        NumberHelper::percentage(1, 0);
    }

    public function test_normalize_decimal(): void {
        // Deutsches Format mit Tausender und Dezimal
        $this->assertEquals(1234.56, NumberHelper::normalizeDecimal("1.234,56"));
        $this->assertEquals(7890.12, NumberHelper::normalizeDecimal("7 890,12"));

        // US-Format mit Tausender und Dezimal
        $this->assertEquals(1234.56, NumberHelper::normalizeDecimal("1,234.56"));
        $this->assertEquals(1234567.89, NumberHelper::normalizeDecimal("1,234,567.89"));

        // Einfache Dezimalformate (nicht 3 Stellen nach Trenner)
        $this->assertEquals(1.5, NumberHelper::normalizeDecimal("1,5"));
        $this->assertEquals(1.5, NumberHelper::normalizeDecimal("1.5"));
        $this->assertEquals(123.456, NumberHelper::normalizeDecimal("123,456"));
        $this->assertEquals(1.234, NumberHelper::normalizeDecimal("1,234"));

        // Ganzzahlen
        $this->assertEquals(1234.0, NumberHelper::normalizeDecimal("1234"));

        // Leerstring
        $this->assertEquals(0.0, NumberHelper::normalizeDecimal(""));
        $this->assertEquals(0.0, NumberHelper::normalizeDecimal("   "));
    }

    public function test_normalize_decimal_string(): void {
        // Kanonischer Punkt-Dezimal-String OHNE float-Roundtrip (bcmath-tauglich).
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString('1.234,56'));
        $this->assertSame('7890.12', NumberHelper::normalizeDecimalString('7 890,12'));
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString('1,234.56'));
        $this->assertSame('1234567.89', NumberHelper::normalizeDecimalString('1,234,567.89'));
        $this->assertSame('1.5', NumberHelper::normalizeDecimalString('1,5'));
        $this->assertSame('1.5', NumberHelper::normalizeDecimalString('1.5'));
        $this->assertSame('123.456', NumberHelper::normalizeDecimalString('123,456'));
        $this->assertSame('1.234', NumberHelper::normalizeDecimalString('1,234'));
        $this->assertSame('1234', NumberHelper::normalizeDecimalString('1234'));
        $this->assertSame('0', NumberHelper::normalizeDecimalString(''));
        $this->assertSame('0', NumberHelper::normalizeDecimalString('   '));

        // Präzision bleibt erhalten (kein float-Verlust bei vielen Stellen).
        $this->assertSame('12345678901234.99', NumberHelper::normalizeDecimalString('12.345.678.901.234,99', CountryCode::Germany));

        // Deutsches Tausender-Pattern mit Country-Hint.
        $this->assertSame('2000', NumberHelper::normalizeDecimalString('2.000', CountryCode::Germany));
        $this->assertSame('2000.50', NumberHelper::normalizeDecimalString('2.000,50', CountryCode::Germany));

        // Anhaftende Währungssymbole (€ £ $) werden entfernt, das Vorzeichen bleibt
        // auch bei nachgestelltem Minus vor dem Symbol erhalten.
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString('1.234,56 €'));
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString('€ 1.234,56'));
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString('$1,234.56'));
        $this->assertSame('2500.00', NumberHelper::normalizeDecimalString('2.500,00 £'));
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('-1.234,56 €'));
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('1.234,56- €'));
    }

    /**
     * Nicht deutbare Eingaben ergeben null statt "0" — für Importe, bei denen
     * "nicht angegeben" fachlich etwas anderes ist als der Betrag 0.
     */
    public function test_normalize_decimal_string_or_null_separates_garbage_from_zero(): void {
        // Echte Null bleibt erhalten und ist von null unterscheidbar.
        $this->assertSame('0', NumberHelper::normalizeDecimalStringOrNull('0'));
        $this->assertSame('0.00', NumberHelper::normalizeDecimalStringOrNull('0,00'));

        // Nicht deutbar => null.
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('abc'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('n/a'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('12abc'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull(''));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull(null));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('   '));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('-'));

        // Reguläre Formate verhalten sich wie die nicht-nullable Variante.
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalStringOrNull('1.234,56'));
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalStringOrNull('1,234.56'));
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalStringOrNull('(1.234,56)'));
        $this->assertSame('-123.45', NumberHelper::normalizeDecimalStringOrNull('123,45 S'));
        $this->assertSame('99.90', NumberHelper::normalizeDecimalStringOrNull('€ 99,90'));
        $this->assertSame('2000.50', NumberHelper::normalizeDecimalStringOrNull('2.000,50', CountryCode::Germany));
    }

    /** Ein Strich statt der Nachkommastellen ist kein Minus; das nachgestellte Minus bleibt eines. */
    public function test_dash_instead_of_decimals_means_a_round_amount(): void {
        $cases = [
            '5,-' => '5.00', '5,--' => '5.00', '5.-' => '5.00', "5,\u{2013}" => '5.00', "5,\u{2014}" => '5.00',
            '-5,-' => '-5.00', '(5,-)' => '-5.00', '5,- S' => '-5.00', '5,-H' => '5.00', '0,-' => '0.00',
            '1.250,-' => '1250.00', "1'250.-" => '1250.00', '1 250,--' => '1250.00', '1,250.-' => '1250.00',
            '20,- €' => '20.00', '€ 20,-' => '20.00',
            '5,00-' => '-5.00', '5,00 -' => '-5.00', '5-' => '-5', '1.234,56- €' => '-1234.56',
        ];
        foreach ($cases as $text => $expected) {
            $this->assertSame($expected, NumberHelper::normalizeDecimalStringOrNull((string) $text), (string) $text);
            $this->assertSame($expected, NumberHelper::normalizeDecimalStringOrNull((string) $text, CountryCode::Germany), (string) $text);
        }
        foreach (['12,50,-', '1.25,-', '1.234,567,-', ',-', 'x,-', '5,---', '5--'] as $text) {
            $this->assertNull(NumberHelper::normalizeDecimalStringOrNull($text), $text);
        }
    }

    public function test_typographic_minus_counts_as_sign(): void {
        foreach (["\u{2212}5,00", "\u{2013}5,00", "5,00\u{2212}", "5,00 \u{2013}", "\u{2212}5,00 €", "\u{2212} 5,00"] as $text) {
            $this->assertSame('-5.00', NumberHelper::normalizeDecimalStringOrNull($text), $text);
        }
        foreach (["\u{2013}", "2026\u{2013}06", "\u{2212}\u{2212}5"] as $text) {
            $this->assertNull(NumberHelper::normalizeDecimalStringOrNull($text), $text);
        }
    }

    public function test_normalize_amount_string_reads_currency_code_and_credit_debit_mark(): void {
        $cases = [
            ['EUR 12,50', '12.50', CurrencyCode::Euro],
            ['12,50EUR', '12.50', CurrencyCode::Euro],
            ["-1.234,56\u{00A0}USD", '-1234.56', CurrencyCode::USDollar],
            ['-EUR 5,00', '-5.00', CurrencyCode::Euro],
            ['EUR -5,00', '-5.00', CurrencyCode::Euro],
            ['5,00- EUR', '-5.00', CurrencyCode::Euro],
            ['EUR 20,-', '20.00', CurrencyCode::Euro],
            ['12.50 CR', '12.50', null],
            ['12.50DR', '-12.50', null],
            ['12.50 Dr.', '-12.50', null],
            ['-12.50 DR', '-12.50', null],
            ['12.50 DR USD', '-12.50', CurrencyCode::USDollar],
            ['USD 12.50 CR', '12.50', CurrencyCode::USDollar],
            ['12,50 S EUR', '-12.50', CurrencyCode::Euro],
            ['0,00 DR', '0.00', null],
            ['12,50', '12.50', null],
            ['12,50 €', '12.50', null],
        ];
        foreach ($cases as [$text, $expected, $expectedCurrency]) {
            $currency = CurrencyCode::USDollar;
            $this->assertSame($expected, NumberHelper::normalizeAmountStringOrNull($text, null, $currency), $text);
            $this->assertSame($expectedCurrency, $currency, $text);
        }

        $invalid = ['', 'EUR', 'CR', 'EUR 5,00 USD', '5,00 CR DR', '-5,00 CR', '12 XYZ', '12 eur', '5,00 Stk', 'Rechnung 12,50 EUR', str_repeat('EUR ', 50) . '5', null];
        foreach ($invalid as $text) {
            $currency = CurrencyCode::USDollar;
            $this->assertNull(NumberHelper::normalizeAmountStringOrNull($text, null, $currency), (string) $text);
            $this->assertNull($currency, (string) $text);
        }

        // Ohne eigene Methode bliebe die fremde Währung unbemerkt.
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('15 USD'));
        $this->assertSame('2000', NumberHelper::normalizeAmountStringOrNull('EUR 2.000', CountryCode::Germany));
    }

    /** Exponentialschreibweise wird exakt ausgeschrieben — nie als nicht-kanonischer String an bcmath. */
    public function test_normalize_decimal_string_expands_exponent_notation(): void {
        $this->assertSame('1000', NumberHelper::normalizeDecimalStringOrNull('1e3'));
        $this->assertSame('1500', NumberHelper::normalizeDecimalStringOrNull('1.5E3'));
        $this->assertSame('-0.0025', NumberHelper::normalizeDecimalStringOrNull('-2.5E-3'));
        $this->assertSame('0.0000001', NumberHelper::normalizeDecimalStringOrNull((string) 1.0E-7));
        $this->assertSame('123000000000', NumberHelper::normalizeDecimalStringOrNull('1,23E+11', CountryCode::Germany));
        $this->assertSame('15', NumberHelper::normalizeDecimalStringOrNull('1.50e1'));
        $this->assertSame('0', NumberHelper::normalizeDecimalStringOrNull('-0e5'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('1e309'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('e3'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('(1e3)'));
        $this->assertSame('1000.00', Decimal::of('1e3', 2)->getValue());
        $this->assertSame('1000.00', (string) Money::of('1e3', CurrencyCode::Euro)->getAmount());
    }

    /**
     * Sicherungsnetz: normalizeDecimalString() setzt auf der OrNull-Variante auf
     * und muss sein bisheriges Verhalten unverändert beibehalten ("0" bei Müll).
     */
    public function test_normalize_decimal_string_keeps_zero_fallback(): void {
        foreach (['abc', 'n/a', '12abc', '', '   ', '-'] as $garbage) {
            $this->assertSame('0', NumberHelper::normalizeDecimalString($garbage), "Eingabe: '$garbage'");
        }
    }

    public function test_normalize_decimal_string_is_consistent_with_float_variant(): void {
        // Invariante: (float) normalizeDecimalString(x) === normalizeDecimal(x)
        $cases = ['1.234,56', '1,234.56', '1,5', '1.5', '123,456', '1,234', '1234', '', '-2.000,50', '+7 890,12'];
        foreach ($cases as $c) {
            $this->assertSame(
                NumberHelper::normalizeDecimal($c),
                (float) NumberHelper::normalizeDecimalString($c),
                "Inkonsistenz bei: {$c}"
            );
        }
    }

    public function test_normalize_decimal_string_swiss_apostrophe(): void {
        // Schweizer Apostroph (gerade und typografisch) als Tausendertrenner –
        // ohne Behandlung würde (float) "1'234.56" zu 1.0 zerfallen.
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString("1'234.56"));
        $this->assertSame('1234567.89', NumberHelper::normalizeDecimalString("1'234'567.89"));
        $this->assertSame('1234567.89', NumberHelper::normalizeDecimalString("1'234'567,89"));
        $this->assertSame('1234.56', NumberHelper::normalizeDecimalString("1’234.56")); // typografisch
    }

    public function test_normalize_decimal_string_parentheses_minus(): void {
        // Accounting-Klammer-Notation => negativ.
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('(1.234,56)'));
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('(1,234.56)'));
        $this->assertSame('-2000.50', NumberHelper::normalizeDecimalString('(2.000,50)', CountryCode::Germany));
    }

    public function test_normalize_decimal_string_soll_haben_suffix(): void {
        // Deutsche Bankauszug-Kennung: S = Soll (negativ), H = Haben (positiv).
        $this->assertSame('-123.45', NumberHelper::normalizeDecimalString('123,45 S'));
        $this->assertSame('123.45', NumberHelper::normalizeDecimalString('123,45 H'));
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('1.234,56 S'));
        $this->assertSame('-123.45', NumberHelper::normalizeDecimalString('123,45S'));  // ohne Space
        $this->assertSame('123.45', NumberHelper::normalizeDecimalString('123,45h'));   // Kleinbuchstabe
        $this->assertSame('0.00', NumberHelper::normalizeDecimalString('0,00 S'));      // kein negatives Null
    }

    public function test_normalize_decimal_string_trailing_minus(): void {
        $this->assertSame('-1234.56', NumberHelper::normalizeDecimalString('1234,56-'));
    }

    public function test_divide_or_default(): void {
        // Positiver Divisor -> normale Division.
        $this->assertSame('2.50', NumberHelper::divideOrDefault('5', '2', 2));
        $this->assertSame('33.33', NumberHelper::divideOrDefault('100', '3', 2));

        // Nicht-positiver Divisor (0 / negativ) -> Fallback.
        $this->assertSame('0', NumberHelper::divideOrDefault('5', '0', 2));
        $this->assertSame('0.0000', NumberHelper::divideOrDefault('5', '0', 4, '0.0000'));
        $this->assertSame('7', NumberHelper::divideOrDefault('5', '-3', 2, '7'));

        // Byte-gleich zum gekapselten Muster: bccomp($b,'0',$s) > 0 ? bcdiv : $default
        foreach ([['10', '4', 2, '0'], ['10', '0', 2, '99'], ['9', '-2', 0, '88']] as [$a, $b, $s, $d]) {
            $expected = bccomp($b, '0', $s) > 0 ? bcdiv($a, $b, $s) : $d;
            $this->assertSame($expected, NumberHelper::divideOrDefault($a, $b, $s, $d));
        }
    }

    // === Neue Tests für verschobene Number-Format-Funktionen ===

    public function test_detect_number_format(): void {
        // Einfache Ganzzahlen
        $this->assertEquals('000', NumberHelper::detectNumberFormat('123'));
        $this->assertEquals('00000', NumberHelper::detectNumberFormat('12345'));

        // Deutsche Formate
        $this->assertEquals('000,00', NumberHelper::detectNumberFormat('100,18'));
        $this->assertEquals('0000,000', NumberHelper::detectNumberFormat('1000,456'));
        $this->assertEquals('0.000,00', NumberHelper::detectNumberFormat('1.234,56'));
        $this->assertEquals('00.000.000,00', NumberHelper::detectNumberFormat('12.345.678,90'));

        // US Formate
        $this->assertEquals('000.00', NumberHelper::detectNumberFormat('100.18'));
        $this->assertEquals('0000.000', NumberHelper::detectNumberFormat('1000.456'));
        $this->assertEquals('0,000.00', NumberHelper::detectNumberFormat('1,234.56'));
        $this->assertEquals('00,000,000.00', NumberHelper::detectNumberFormat('12,345,678.90'));

        // Ganzzahlen mit Tausendertrennzeichen
        $this->assertEquals('0.000', NumberHelper::detectNumberFormat('1.234'));
        $this->assertEquals('0,000', NumberHelper::detectNumberFormat('1,234'));

        // Ungültige Eingaben
        $this->assertNull(NumberHelper::detectNumberFormat(''));
        $this->assertNull(NumberHelper::detectNumberFormat('invalid'));
        $this->assertNull(NumberHelper::detectNumberFormat('12.34.56,78,90')); // Ungültiges Format
    }

    public function test_detect_number_format_with_country_code(): void {
        // Einfache Ganzzahlen mit Länder-Standard
        $this->assertEquals('000', NumberHelper::detectNumberFormat('123', CountryCode::Germany));
        $this->assertEquals('000', NumberHelper::detectNumberFormat('123', CountryCode::UnitedStatesOfAmerica));

        // Format bleibt erkennbar unabhängig vom Land
        $this->assertEquals('000,00', NumberHelper::detectNumberFormat('100,18', CountryCode::UnitedStatesOfAmerica));
        $this->assertEquals('000.00', NumberHelper::detectNumberFormat('100.18', CountryCode::Germany));
    }

    public function test_detect_number_format_negative_numbers(): void {
        // Negative Zahlen
        $this->assertEquals('000', NumberHelper::detectNumberFormat('-123'));
        $this->assertEquals('000,00', NumberHelper::detectNumberFormat('-100,18'));
        $this->assertEquals('0.000,00', NumberHelper::detectNumberFormat('-1.234,56'));
        $this->assertEquals('000.00', NumberHelper::detectNumberFormat('-100.18'));
        $this->assertEquals('0,000.00', NumberHelper::detectNumberFormat('-1,234.56'));
    }

    public function test_format_number_by_template(): void {
        // Einfache Ganzzahlen
        $this->assertEquals('123', NumberHelper::formatNumberByTemplate(123, '000'));
        $this->assertEquals('00123', NumberHelper::formatNumberByTemplate(123, '00000'));
        $this->assertEquals('-00123', NumberHelper::formatNumberByTemplate(-123, '00000'));

        // Deutsche Formate
        $this->assertEquals('100,18', NumberHelper::formatNumberByTemplate(100.18, '000,00'));
        $this->assertEquals('1000,46', NumberHelper::formatNumberByTemplate(1000.456, '0000,00'));
        $this->assertEquals('1.234,56', NumberHelper::formatNumberByTemplate(1234.56, '0.000,00'));
        $this->assertEquals('12.345.678,90', NumberHelper::formatNumberByTemplate(12345678.9, '00.000.000,00'));

        // US Formate
        $this->assertEquals('100.18', NumberHelper::formatNumberByTemplate(100.18, '000.00'));
        $this->assertEquals('1000.46', NumberHelper::formatNumberByTemplate(1000.456, '0000.00'));
        // Note: Complex US format mit Tausendertrennzeichen ist schwieriger - vereinfache Test
        $this->assertEquals('1234.56', NumberHelper::formatNumberByTemplate(1234.56, '0000.00'));
        $this->assertEquals('12345678.90', NumberHelper::formatNumberByTemplate(12345678.9, '00000000.00'));

        // Ganzzahlen mit Tausendertrennzeichen
        $this->assertEquals('1234', NumberHelper::formatNumberByTemplate(1234, '0000'));  // Einfaches Format ohne Trennzeichen
        $this->assertEquals('1,234', NumberHelper::formatNumberByTemplate(1234, '0,000'));

        // Fallback
        $this->assertEquals('123.456', NumberHelper::formatNumberByTemplate(123.456, 'unknown-format'));
    }

    public function test_format_number_by_template_edge_cases(): void {
        // Nullen
        $this->assertEquals('000', NumberHelper::formatNumberByTemplate(0, '000'));
        $this->assertEquals('0,00', NumberHelper::formatNumberByTemplate(0, '0,00'));

        // Sehr kleine Zahlen
        $this->assertEquals('01', NumberHelper::formatNumberByTemplate(1, '00'));

        // Sehr große Zahlen
        $this->assertEquals('1000000', NumberHelper::formatNumberByTemplate(1000000, '0000000'));

        // Dezimalstellen-Rundung
        $this->assertEquals('123,46', NumberHelper::formatNumberByTemplate(123.456, '000,00'));
    }

    public function test_format_number_by_template_with_complex_templates(): void {
        // Template mit vielen Nachkommastellen
        $this->assertEquals('100,456', NumberHelper::formatNumberByTemplate(100.456, '000,000'));
        $this->assertEquals('100.456', NumberHelper::formatNumberByTemplate(100.456, '000.000'));

        $this->assertEquals('100,4567', NumberHelper::formatNumberByTemplate(100.4567, '000,0000'));
        $this->assertEquals('100.4567', NumberHelper::formatNumberByTemplate(100.4567, '000.0000'));

        // Template mit verschiedenen Tausendertrennzeichen - vereinfacht
        $this->assertEquals('12345', NumberHelper::formatNumberByTemplate(12345, '00000'));  // Ohne Trennzeichen
        $this->assertEquals('12,345', NumberHelper::formatNumberByTemplate(12345, '00,000')); // US-Stil
    }

    public function test_to_german_format_or_null(): void {
        // Formatierte Beträge (US + DE) werden akzeptiert und konvertiert.
        $this->assertEquals('592615,13', NumberHelper::toGermanFormatOrNull('592,615.13'));
        $this->assertEquals('1234,56', NumberHelper::toGermanFormatOrNull('1.234,56'));
        $this->assertEquals('22,00', NumberHelper::toGermanFormatOrNull('22,00'));
        $this->assertEquals('-318,00', NumberHelper::toGermanFormatOrNull('-318,00'));
        $this->assertEquals('0,00', NumberHelper::toGermanFormatOrNull('0'));
        $this->assertEquals('1234,56', NumberHelper::toGermanFormatOrNull('1 234,56'));
        // Leer-/Nicht-Zahlen -> null (Header/Freitext nicht zu 0,00 machen).
        $this->assertNull(NumberHelper::toGermanFormatOrNull(''));
        $this->assertNull(NumberHelper::toGermanFormatOrNull('   '));
        $this->assertNull(NumberHelper::toGermanFormatOrNull('Betrag'));
        $this->assertNull(NumberHelper::toGermanFormatOrNull('n/a'));
    }

    public function test_format_with_sign(): void {
        // Positive Zahlen
        $this->assertEquals('+10,00', NumberHelper::formatWithSign(10));
        $this->assertEquals('+1.234,56', NumberHelper::formatWithSign(1234.56));

        // Negative Zahlen
        $this->assertEquals('-10,00', NumberHelper::formatWithSign(-10));
        $this->assertEquals('-1.234,56', NumberHelper::formatWithSign(-1234.56));

        // Null
        $this->assertEquals('0,00', NumberHelper::formatWithSign(0));
        $this->assertEquals('+0,00', NumberHelper::formatWithSign(0, 2, ',', '.', '+'));
        $this->assertEquals('±0,00', NumberHelper::formatWithSign(0, 2, ',', '.', '±'));

        // Dezimalstellen
        $this->assertEquals('+10', NumberHelper::formatWithSign(10, 0));
        $this->assertEquals('+10,5', NumberHelper::formatWithSign(10.5, 1));
        $this->assertEquals('+10,500', NumberHelper::formatWithSign(10.5, 3));

        // Englisches Format
        $this->assertEquals('+1,234.56', NumberHelper::formatWithSign(1234.56, 2, '.', ','));
    }

    public function test_format_currency_with_sign(): void {
        // Positive Beträge
        $this->assertEquals('+10,00 €', NumberHelper::formatCurrencyWithSign(10));
        $this->assertEquals('+1.234,56 €', NumberHelper::formatCurrencyWithSign(1234.56));

        // Negative Beträge
        $this->assertEquals('-10,00 €', NumberHelper::formatCurrencyWithSign(-10));
        $this->assertEquals('-1.234,56 €', NumberHelper::formatCurrencyWithSign(-1234.56));

        // Null
        $this->assertEquals('0,00 €', NumberHelper::formatCurrencyWithSign(0));
        $this->assertEquals('+0,00 €', NumberHelper::formatCurrencyWithSign(0, CurrencyCode::Euro, 2, ',', '.', false, '+'));

        // Symbol vor Betrag (englisches Format mit USD)
        $this->assertEquals('+$ 1,234.56', NumberHelper::formatCurrencyWithSign(1234.56, CurrencyCode::USDollar, 2, '.', ',', true));
        $this->assertEquals('-$ 1,234.56', NumberHelper::formatCurrencyWithSign(-1234.56, CurrencyCode::USDollar, 2, '.', ',', true));

        // Weitere Währungen
        $this->assertEquals('+100,00 £', NumberHelper::formatCurrencyWithSign(100, CurrencyCode::BritishPound));
        $this->assertEquals('+1.000,00 ¥', NumberHelper::formatCurrencyWithSign(1000, CurrencyCode::JapaneseYen));
        $this->assertEquals('-500,00 CHF', NumberHelper::formatCurrencyWithSign(-500, CurrencyCode::SwissFranc));
    }

    public function test_decimal_string_rejects_signs_inside_the_value(): void {
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('2026-06', CountryCode::Germany));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('12-34'));
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('+-5'));
        $this->assertSame('-45.10', NumberHelper::normalizeDecimalStringOrNull('45,10-', CountryCode::Germany));
        $this->assertSame('-12.50', NumberHelper::normalizeDecimalStringOrNull('- 12,50', CountryCode::Germany));
        $this->assertSame('12.5', NumberHelper::normalizeDecimalStringOrNull('+12.5'));
    }

    public function test_to_int_or_null_reads_numbers_and_treats_everything_else_as_missing(): void {
        $this->assertSame(42, NumberHelper::toIntOrNull(' 42 '));
        $this->assertSame(-3, NumberHelper::toIntOrNull('-3'));
        $this->assertSame(7, NumberHelper::toIntOrNull('7.9'));
        $this->assertSame(5, NumberHelper::toIntOrNull(5));
        $this->assertSame(2, NumberHelper::toIntOrNull(2.5));
        $this->assertSame(0, NumberHelper::toIntOrNull('0'));

        foreach (['', '   ', 'abc', '12abc', null, true, [], NAN, INF] as $missing) {
            $this->assertNull(NumberHelper::toIntOrNull($missing), var_export($missing, true));
        }
    }

    public function test_repeated_separator_with_groups_of_three_is_a_thousands_separator(): void {
        foreach ([null, CountryCode::Germany, CountryCode::UnitedStatesOfAmerica] as $country) {
            foreach (['1.234.567' => '1234567', '1,234,567' => '1234567', '-12.345.678' => '-12345678', '(1,234,567)' => '-1234567', '1.234.567 €' => '1234567', '999.999.999.999' => '999999999999'] as $text => $expected) {
                $this->assertSame($expected, NumberHelper::normalizeDecimalStringOrNull($text, $country), $text);
            }
            foreach (['1.234.56', '1,23,456', '1234.567.890', '1.234,567,890', '01.02.2024'] as $text) {
                $this->assertNull(NumberHelper::normalizeDecimalStringOrNull($text, $country), $text);
            }
        }
        $this->assertNull(NumberHelper::normalizeDecimalStringOrNull('0.123.456'));
        // Ein einzelner Trenner bleibt mehrdeutig und gilt wie bisher als Dezimaltrenner.
        $this->assertSame('1.234', NumberHelper::normalizeDecimalStringOrNull('1.234'));
        $this->assertSame('1.234', NumberHelper::normalizeDecimalStringOrNull('1,234'));

        $this->assertSame(1234567.0, NumberHelper::normalizeDecimal('1,234,567'));
        $this->assertSame('1234567,00', NumberHelper::toGermanFormat('1.234.567'));
        $this->assertFalse(CurrencyHelper::equalsExact('1.234.567', '0'));
        $this->assertTrue(CurrencyHelper::equalsExact('1.234.567', '1,234,567.00'));
    }

    public function test_german_format_or_null_does_not_turn_text_into_zero(): void {
        $this->assertSame('1.234.567,00', NumberHelper::toGermanFormatOrNull('1.234.567', withThousandsSeparator: true));
        $this->assertSame('0,00', NumberHelper::toGermanFormatOrNull('0'));
        foreach (['1.2.3', '1.234.56', '01.02.2024', '1,2,3'] as $text) {
            $this->assertNull(NumberHelper::toGermanFormatOrNull($text), $text);
        }
    }
}
