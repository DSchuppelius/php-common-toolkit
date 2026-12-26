<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TaxNumberHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\TaxNumberHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class TaxNumberHelperTest extends BaseTestCase {
    // ========================================
    // IdNr Format-Tests
    // ========================================

    public function test_is_id_nr_with_valid_format(): void {
        // Gültige IdNr-Formate (11 Ziffern, in den ersten zehn genau eine mehrfach)
        $this->assertTrue(TaxNumberHelper::isIdNr('86095742719')); // Beispiel mit Prüfziffer
        $this->assertTrue(TaxNumberHelper::isIdNr('12314567890')); // 1 doppelt
    }

    public function test_is_id_nr_with_spaces(): void {
        // Mit Leerzeichen formatiert
        $this->assertTrue(TaxNumberHelper::isIdNr('86 095 742 719'));
        $this->assertTrue(TaxNumberHelper::isIdNr('12 314 567 890'));
    }

    public function test_is_id_nr_with_invalid_format(): void {
        $this->assertFalse(TaxNumberHelper::isIdNr(null));
        $this->assertFalse(TaxNumberHelper::isIdNr(''));
        $this->assertFalse(TaxNumberHelper::isIdNr('1234567890')); // Zu kurz (10 Ziffern)
        $this->assertFalse(TaxNumberHelper::isIdNr('123456789012')); // Zu lang (12 Ziffern)
        $this->assertFalse(TaxNumberHelper::isIdNr('0234567890A')); // Buchstabe enthalten
    }

    public function test_is_id_nr_with_leading_zero(): void {
        // Erste Ziffer darf nicht 0 sein
        $this->assertFalse(TaxNumberHelper::isIdNr('01234567890'));
    }

    // ========================================
    // IdNr Validierungs-Tests (mit Prüfziffer)
    // ========================================

    public function test_validate_id_nr_with_valid_checksum(): void {
        // Bekannte gültige IdNr mit korrekter Prüfziffer
        $this->assertTrue(TaxNumberHelper::validateIdNr('86095742719'));
    }

    public function test_validate_id_nr_with_invalid_checksum(): void {
        // Ungültige Prüfziffer
        $this->assertFalse(TaxNumberHelper::validateIdNr('12345678901'));
        $this->assertFalse(TaxNumberHelper::validateIdNr('86095742710'));
    }

    // ========================================
    // Steuernummer Format-Tests
    // ========================================

    public function test_is_st_nr_with_valid_format(): void {
        $this->assertTrue(TaxNumberHelper::isStNr('1234567890'));
        $this->assertTrue(TaxNumberHelper::isStNr('12345678901'));
        $this->assertTrue(TaxNumberHelper::isStNr('123456789012'));
        $this->assertTrue(TaxNumberHelper::isStNr('1234567890123'));
    }

    public function test_is_st_nr_with_formatted_input(): void {
        // Mit Schrägstrichen
        $this->assertTrue(TaxNumberHelper::isStNr('123/456/78901'));
        $this->assertTrue(TaxNumberHelper::isStNr('12/345/67890'));
    }

    public function test_is_st_nr_with_invalid_format(): void {
        $this->assertFalse(TaxNumberHelper::isStNr(null));
        $this->assertFalse(TaxNumberHelper::isStNr(''));
        $this->assertFalse(TaxNumberHelper::isStNr('123456789')); // Zu kurz
        $this->assertFalse(TaxNumberHelper::isStNr('12345678901234')); // Zu lang
    }

    // ========================================
    // Bundeseinheitliche Steuernummer Tests
    // ========================================

    public function test_is_unified_st_nr_with_valid_format(): void {
        $this->assertTrue(TaxNumberHelper::isUnifiedStNr('1121081508150'));
        $this->assertTrue(TaxNumberHelper::isUnifiedStNr('5133081508159'));
    }

    public function test_is_unified_st_nr_with_invalid_format(): void {
        $this->assertFalse(TaxNumberHelper::isUnifiedStNr('123456789012')); // 12 Ziffern
        $this->assertFalse(TaxNumberHelper::isUnifiedStNr('12345678901234')); // 14 Ziffern
    }

    // ========================================
    // Normalisierungs-Tests
    // ========================================

    public function test_normalize_removes_non_digits(): void {
        $this->assertEquals('12345678901', TaxNumberHelper::normalize('12 345 678 901'));
        $this->assertEquals('1234567890123', TaxNumberHelper::normalize('123/456/7890123'));
        $this->assertEquals('1234567890123', TaxNumberHelper::normalize('123-456-7890123'));
    }

    // ========================================
    // Format-Tests
    // ========================================

    public function test_format_id_nr(): void {
        $this->assertEquals('12 345 678 901', TaxNumberHelper::formatIdNr('12345678901'));
        $this->assertEquals('86 095 742 719', TaxNumberHelper::formatIdNr('86095742719'));
    }

    public function test_format_id_nr_with_invalid_length(): void {
        // Bei ungültiger Länge wird unverändert zurückgegeben
        $this->assertEquals('1234567890', TaxNumberHelper::formatIdNr('1234567890'));
    }

    public function test_format_st_nr_with_state(): void {
        // NRW Format: FFF/BBBB/UUUP
        $formatted = TaxNumberHelper::formatStNr('5133081508159', 'NW');
        $this->assertEquals('513/3081/508159', $formatted);
    }

    public function test_format_st_nr_default(): void {
        // Standard-Formatierung für 13-stellige Nummer
        $formatted = TaxNumberHelper::formatStNr('1234567890123');
        $this->assertEquals('1234/5678/90123', $formatted);
    }

    // ========================================
    // Bundesland-Tests
    // ========================================

    public function test_get_federal_states(): void {
        $states = TaxNumberHelper::getFederalStates();

        $this->assertArrayHasKey('BY', $states);
        $this->assertArrayHasKey('NW', $states);
        $this->assertArrayHasKey('BE', $states);
        $this->assertEquals('Bayern', $states['BY']);
        $this->assertEquals('Nordrhein-Westfalen', $states['NW']);
    }

    public function test_get_federal_state_from_st_nr(): void {
        // Berlin (11)
        $this->assertEquals('BE', TaxNumberHelper::getFederalStateFromStNr('1121081508150'));

        // NRW (5)
        $this->assertEquals('NW', TaxNumberHelper::getFederalStateFromStNr('5133081508159'));

        // Bayern (9)
        $this->assertEquals('BY', TaxNumberHelper::getFederalStateFromStNr('9123456789012'));

        // Hamburg (22)
        $this->assertEquals('HH', TaxNumberHelper::getFederalStateFromStNr('2212345678901'));
    }

    public function test_get_federal_state_from_st_nr_with_unknown(): void {
        $this->assertNull(TaxNumberHelper::getFederalStateFromStNr(''));
        $this->assertNull(TaxNumberHelper::getFederalStateFromStNr('0'));
    }

    // ========================================
    // Konvertierungs-Tests
    // ========================================

    public function test_to_unified_format_with_valid_input(): void {
        $this->assertSame('5133081508159', TaxNumberHelper::toUnifiedFormat('133/8150/8159', 'NW'));
    }

    public function test_to_unified_format_with_invalid_state(): void {
        $result = TaxNumberHelper::toUnifiedFormat('1234567890', 'XX');
        $this->assertNull($result);
    }

    public function test_to_unified_format_with_invalid_length(): void {
        $result = TaxNumberHelper::toUnifiedFormat('12345', 'NW');
        $this->assertNull($result);
    }

    /**
     * Beispiele aus „Prüfung der Steuer- und Steueridentifikationsnummer“ (ELSTER).
     *
     * @return array<string, array{string, string, string}>
     */
    public static function officialStNrs(): array {
        return [
            'Baden-Württemberg' => ['BW', '66815/08156', '2866081508156'],
            'Bayern' => ['BY', '198/815/08152', '9198081508152'],
            'Berlin' => ['BE', '97/815/08154', '1197081508154'],
            'Brandenburg' => ['BB', '098/815/08157', '3098081508157'],
            'Bremen' => ['HB', '97 123 01233', '2497012301233'],
            'Hamburg' => ['HH', '93/815/08150', '2293081508150'],
            'Hessen' => ['HE', '053 815 08158', '2653081508158'],
            'Mecklenburg-Vorpommern' => ['MV', '098/815/08157', '4098081508157'],
            'Niedersachsen' => ['NI', '88/815/08158', '2388081508158'],
            'Nordrhein-Westfalen' => ['NW', '400/8150/8159', '5400081508159'],
            'Rheinland-Pfalz' => ['RP', '99/815/08152', '2799081508152'],
            'Saarland' => ['SL', '096/815/08187', '1096081508187'],
            'Sachsen' => ['SN', '248/815/08156', '3248081508156'],
            'Sachsen-Anhalt' => ['ST', '198/815/08152', '3198081508152'],
            'Schleswig-Holstein' => ['SH', '38/815/08154', '2138081508154'],
            'Thüringen' => ['TH', '198/815/08152', '4198081508152'],
        ];
    }

    #[DataProvider('officialStNrs')]
    public function test_to_unified_format_follows_the_official_schema(string $state, string $stNr, string $unified): void {
        $this->assertSame($unified, TaxNumberHelper::toUnifiedFormat($stNr, $state));
        $this->assertSame($unified, TaxNumberHelper::toUnifiedFormat($unified, $state));
        $this->assertTrue(TaxNumberHelper::isUnifiedStNr($unified));
    }

    public function test_to_unified_format_rejects_numbers_of_another_shape(): void {
        $this->assertNull(TaxNumberHelper::toUnifiedFormat('1234567890', 'NW'), 'Nordrhein-Westfalen schreibt 11 Stellen');
        $this->assertNull(TaxNumberHelper::toUnifiedFormat('198/815/08152', 'BE'), 'Berlin schreibt 10 Stellen');
        $this->assertNull(TaxNumberHelper::toUnifiedFormat('153 815 08158', 'HE'), 'Hessen beginnt elfstellig mit 0');
        $this->assertNull(TaxNumberHelper::toUnifiedFormat('9198081508152', 'BE'), 'Nummer eines anderen Landes');
        $this->assertNull(TaxNumberHelper::toUnifiedFormat('9198181508152', 'BY'), 'fünfte Stelle ist nicht 0');
    }

    public function test_hessian_number_without_leading_zero(): void {
        $this->assertSame('2653081508158', TaxNumberHelper::toUnifiedFormat('53/815/08158', 'HE'));
    }

    public function test_the_fifth_digit_of_a_unified_number_is_zero(): void {
        $this->assertFalse(TaxNumberHelper::isUnifiedStNr('1102181508150'));
    }

    public function test_exactly_one_digit_of_an_id_nr_repeats(): void {
        foreach (['86095742719', '47036892816', '65929970489', '57549285017', '25768131411'] as $idNr) {
            $this->assertTrue(TaxNumberHelper::validateIdNr($idNr), $idNr);
        }

        $this->assertFalse(TaxNumberHelper::isIdNr('11223344553'), 'fünf Ziffern doppelt');
        $this->assertFalse(TaxNumberHelper::isIdNr('12312345678'), 'drei Ziffern doppelt');
        $this->assertFalse(TaxNumberHelper::isIdNr('11112345678'), 'eine Ziffer vierfach');
        $this->assertFalse(TaxNumberHelper::isIdNr('11123456780'), 'drei gleiche Ziffern hintereinander');
        $this->assertFalse(TaxNumberHelper::isIdNr('12345678901'), 'keine Ziffer doppelt');
        $this->assertTrue(TaxNumberHelper::isIdNr('11213456780'), 'eine Ziffer dreifach');
    }
}
