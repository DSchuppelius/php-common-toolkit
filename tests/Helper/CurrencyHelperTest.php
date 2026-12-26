<?php
/*
 * Created on   : Wed Apr 02 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CurrencyHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\CurrencyHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

class CurrencyHelperTest extends BaseTestCase {
    public function test_format(): void {
        $formatted = CurrencyHelper::format(1234.56, 'EUR', 'de_DE');
        $this->assertStringContainsString('€', $formatted);
    }

    public function test_parse(): void {
        $amount = CurrencyHelper::parse('1.234,56 €', 'EUR', 'de_DE');
        $this->assertEquals(1234.56, $amount);
    }

    public function test_round(): void {
        $this->assertEquals(1234.57, CurrencyHelper::round(1234.567));
    }

    public function test_equals(): void {
        $this->assertTrue(CurrencyHelper::equals(100.00, 100.001));
        $this->assertTrue(CurrencyHelper::equals(100.00, 100.01));
        $this->assertTrue(CurrencyHelper::equals(100.00, 99.99));
        $this->assertFalse(CurrencyHelper::equals(100.00, 100.05));
        $this->assertFalse(CurrencyHelper::equals(100.00, 99.95));
    }

    public function test_is_currency(): void {
        $format = '';
        $this->assertTrue(CurrencyHelper::isCurrency("1.234,56", $format));
        $this->assertEquals("DE", $format);

        $this->assertTrue(CurrencyHelper::isCurrency("1,234.56", $format));
        $this->assertEquals("US", $format);

        $this->assertFalse(CurrencyHelper::isCurrency("abc123", $format));
    }

    public function test_us_to_de(): void {
        $this->assertEquals("1234,56", CurrencyHelper::usToDe("1,234.56"));
    }

    public function test_de_to_us(): void {
        $this->assertEquals("1234.56", CurrencyHelper::deToUs("1.234,56"));
    }

    public function test_negate_amount(): void {
        $this->assertSame('-96,53', CurrencyHelper::negateAmount('96,53'));
        $this->assertSame('96,53', CurrencyHelper::negateAmount('-96,53'));
        $this->assertSame('-1.234,56', CurrencyHelper::negateAmount(' 1.234,56 '));
        $this->assertSame('1.234,56', CurrencyHelper::negateAmount(' -1.234,56 '));
    }

    /** @return array<string, array{string, string}> */
    public static function usAmounts(): array {
        return [
            'drei Nachkommastellen, führende 0' => ['0.125', '0,125'],
            'drei Nachkommastellen' => ['1.234', '1,234'],
            'negativ' => ['-12.345', '-12,345'],
            'Tausendergruppe' => ['1,234', '1234,00'],
            'mehrere Gruppen' => ['1,234,567.89', '1234567,89'],
            'schon deutsch' => ['0,125', '0,125'],
            'schon deutsch, zwei Stellen' => ['12,50', '12,50'],
            'schon deutsch mit Gruppe' => ['1.234,56', '1234,56'],
            'schon deutsch, mehrere Gruppen' => ['1.234.567', '1234567,00'],
            'keine Gruppe' => ['1,2345', '1,2345'],
            'ganze Zahl' => ['12345', '12345,00'],
            'leer' => ['', ''],
        ];
    }

    #[DataProvider('usAmounts')]
    public function test_us_to_de_keeps_the_magnitude(string $us, string $de): void {
        $this->assertSame($de, CurrencyHelper::usToDe($us));
    }

    /** @return array<string, array{string, string}> */
    public static function germanAmounts(): array {
        return [
            'drei Nachkommastellen, führende 0' => ['0,125', '0.125'],
            'drei Nachkommastellen' => ['1,234', '1.234'],
            'Tausendergruppe' => ['1.234', '1234'],
            'mehrere Gruppen' => ['1.234.567,89', '1234567.89'],
            'schon englisch' => ['0.125', '0.125'],
            'schon englisch, zwei Stellen' => ['12.50', '12.50'],
            'schon englisch mit Gruppe' => ['1,234.56', '1234.56'],
            'schon englisch, drei Stellen' => ['1,234.567', '1234.567'],
            'schon englisch, mehrere Gruppen' => ['1,234,567', '1234567'],
        ];
    }

    #[DataProvider('germanAmounts')]
    public function test_de_to_us_keeps_the_magnitude(string $de, string $us): void {
        $this->assertSame($us, CurrencyHelper::deToUs($de));
    }

    /** @return array<string, array{string, string, string}> */
    public static function ambiguousAmounts(): array {
        return [
            'Komma mit drei Stellen' => ['1,234', 'DE', '1,234'],
            'Komma mit vier Stellen' => ['1,2345', 'DE', '1,2345'],
            'führende 0' => ['0,125', 'DE', '0,125'],
            'Punkt mit drei Stellen' => ['12.345', 'US', '12,345'],
            'zwei Punktgruppen' => ['1.234.567', 'DE', '1.234.567'],
            'zwei Kommagruppen' => ['1,234,567', 'US', '1234567,00'],
            'beide Trenner, englisch' => ['1,234.56', 'US', '1234,56'],
            'beide Trenner, deutsch' => ['1.234,56', 'DE', '1.234,56'],
            'deutsch mit Pluszeichen' => ['+1.234,56', 'DE', '+1.234,56'],
        ];
    }

    #[DataProvider('ambiguousAmounts')]
    public function test_the_format_is_read_like_in_the_number_helper(string $input, string $format, string $normalized): void {
        $this->assertSame($format, CurrencyHelper::detectCurrencyFormat($input));
        $this->assertSame($normalized, CurrencyHelper::normalizeAmount($input));
        $this->assertTrue(CurrencyHelper::equalsExact($input, CurrencyHelper::deToUs($normalized), 4));
    }

    public function test_parse_accepts_amounts_without_symbol_and_with_plain_spaces(): void {
        $this->assertSame(12.5, CurrencyHelper::parse('12,50', 'EUR', 'de_DE'));
        $this->assertSame(-1234.5, CurrencyHelper::parse('-1.234,50', 'EUR', 'de_DE'));
        $this->assertSame(12.5, CurrencyHelper::parse('12,50 €', 'EUR', 'de_DE'));
        $this->assertSame(12.5, CurrencyHelper::parse(' 12,50 EUR ', 'EUR', 'de_DE'));
        $this->assertSame(1234.5, CurrencyHelper::parse("1\u{202F}234,50 €", 'EUR', 'fr_FR'));
    }

    #[DataProvider('unreadableAmounts')]
    public function test_parse_rejects_other_currencies_and_rests(string $input): void {
        $this->expectException(RuntimeException::class);
        CurrencyHelper::parse($input, 'EUR', 'de_DE');
    }

    /** @return array<string, array{string}> */
    public static function unreadableAmounts(): array {
        return [
            'andere Währung' => ['12,50 $'],
            'Rest hinter der Zahl' => ['12,50 abc'],
            'anderes Zahlenformat' => ['12.50'],
            'leer' => [''],
        ];
    }
}
