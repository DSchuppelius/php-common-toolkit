<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CompanyIdHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\CompanyIdHelper;
use Tests\Contracts\BaseTestCase;

class CompanyIdHelperTest extends BaseTestCase {
    // ========================================
    // Handelsregisternummer Tests
    // ========================================

    public function test_is_hr_number_with_valid_formats(): void {
        $this->assertTrue(CompanyIdHelper::isHRNumber('HRB 12345'));
        $this->assertTrue(CompanyIdHelper::isHRNumber('HRA 1234'));
        $this->assertTrue(CompanyIdHelper::isHRNumber('HRB12345'));
        // Roundtrip: die eigene formatHRNumber()-Ausgabe ("HRB 12345 B",
        // Leerzeichen vor dem Suffix) muss wieder erkannt werden.
        $this->assertTrue(CompanyIdHelper::isHRNumber('HRB 12345 B'));
        $this->assertTrue(CompanyIdHelper::isHRNumber(CompanyIdHelper::formatHRNumber('hrb12345b')));
        $this->assertTrue(CompanyIdHelper::isHRNumber('GnR 123'));
        $this->assertTrue(CompanyIdHelper::isHRNumber('PR 12345'));
        $this->assertTrue(CompanyIdHelper::isHRNumber('VR 1234'));
        $this->assertTrue(CompanyIdHelper::isHRNumber('HRB 12345B')); // Mit Suffix
    }

    public function test_is_hr_number_with_invalid_formats(): void {
        $this->assertFalse(CompanyIdHelper::isHRNumber(null));
        $this->assertFalse(CompanyIdHelper::isHRNumber(''));
        $this->assertFalse(CompanyIdHelper::isHRNumber('12345')); // Kein Präfix
        $this->assertFalse(CompanyIdHelper::isHRNumber('XYZ 12345')); // Ungültiges Präfix
        $this->assertFalse(CompanyIdHelper::isHRNumber('HRB 1234567')); // Zu lang (7 Ziffern)
        $this->assertFalse(CompanyIdHelper::isHRNumber('HRB')); // Keine Nummer
    }

    public function test_parse_hr_number(): void {
        $result = CompanyIdHelper::parseHRNumber('HRB 12345');
        $this->assertEquals('HRB', $result['prefix']);
        $this->assertEquals('12345', $result['number']);
        $this->assertNull($result['suffix']);

        $result = CompanyIdHelper::parseHRNumber('HRA 1234B');
        $this->assertEquals('HRA', $result['prefix']);
        $this->assertEquals('1234', $result['number']);
        $this->assertEquals('B', $result['suffix']);
    }

    public function test_parse_hr_number_with_invalid(): void {
        $result = CompanyIdHelper::parseHRNumber('invalid');
        $this->assertNull($result['prefix']);
        $this->assertNull($result['number']);
    }

    public function test_format_hr_number(): void {
        $this->assertEquals('HRB 12345', CompanyIdHelper::formatHRNumber('HRB12345'));
        $this->assertEquals('HRA 1234 B', CompanyIdHelper::formatHRNumber('HRA1234B'));
    }

    // ========================================
    // LEI Tests
    // ========================================

    public function test_is_lei_with_valid_format(): void {
        $this->assertTrue(CompanyIdHelper::isLEI('529900RDKKCVES7WJZ75'));
        $this->assertTrue(CompanyIdHelper::isLEI('5299 00RD KKCV ES7W JZ75')); // Mit Leerzeichen
    }

    public function test_is_lei_with_invalid_format(): void {
        $this->assertFalse(CompanyIdHelper::isLEI(null));
        $this->assertFalse(CompanyIdHelper::isLEI(''));
        $this->assertFalse(CompanyIdHelper::isLEI('529900RDKKCVES7WJZ7')); // Zu kurz (19)
        $this->assertFalse(CompanyIdHelper::isLEI('529900RDKKCVES7WJZ756')); // Zu lang (21)
        $this->assertFalse(CompanyIdHelper::isLEI('529900RDKKCVES7WJZ7!')); // Ungültiges Zeichen
    }

    public function test_validate_lei_with_valid_checksum(): void {
        // Bekannte gültige LEIs (aus öffentlichen Registern)
        $this->assertTrue(CompanyIdHelper::validateLEI('7LTWFZYICNSX8D621K86')); // Apple Inc.
        $this->assertTrue(CompanyIdHelper::validateLEI('HWUPKR0MPOU8FGXBT394')); // Deutsche Bank
    }

    public function test_validate_lei_with_invalid_checksum(): void {
        $this->assertFalse(CompanyIdHelper::validateLEI('529900RDKKCVES7WJZ70'));
        $this->assertFalse(CompanyIdHelper::validateLEI('12345678901234567890'));
    }

    public function test_format_lei(): void {
        $this->assertEquals(
            '5299 00RD KKCV ES7W JZ75',
            CompanyIdHelper::formatLEI('529900RDKKCVES7WJZ75')
        );
    }

    // ========================================
    // D-U-N-S Tests
    // ========================================

    public function test_is_duns_with_valid_format(): void {
        $this->assertTrue(CompanyIdHelper::isDUNS('123456789'));
        $this->assertTrue(CompanyIdHelper::isDUNS('12-345-6789')); // Mit Bindestrichen
        $this->assertTrue(CompanyIdHelper::isDUNS('12 345 6789')); // Mit Leerzeichen
    }

    public function test_is_duns_with_invalid_format(): void {
        $this->assertFalse(CompanyIdHelper::isDUNS(null));
        $this->assertFalse(CompanyIdHelper::isDUNS(''));
        $this->assertFalse(CompanyIdHelper::isDUNS('12345678')); // Zu kurz (8)
        $this->assertFalse(CompanyIdHelper::isDUNS('1234567890')); // Zu lang (10)
        $this->assertFalse(CompanyIdHelper::isDUNS('12345678A')); // Buchstabe
    }

    public function test_format_duns(): void {
        $this->assertEquals('12-345-6789', CompanyIdHelper::formatDUNS('123456789'));
    }

    // ========================================
    // GLN Tests
    // ========================================

    public function test_is_gln_with_valid_format(): void {
        $this->assertTrue(CompanyIdHelper::isGLN('4012345000016'));
        $this->assertTrue(CompanyIdHelper::isGLN('4005999999997'));
    }

    public function test_is_gln_with_invalid_format(): void {
        $this->assertFalse(CompanyIdHelper::isGLN(null));
        $this->assertFalse(CompanyIdHelper::isGLN(''));
        $this->assertFalse(CompanyIdHelper::isGLN('401234500001')); // Zu kurz (12)
        $this->assertFalse(CompanyIdHelper::isGLN('40123450000161')); // Zu lang (14)
    }

    public function test_validate_gln_with_valid_checksum(): void {
        $this->assertTrue(CompanyIdHelper::validateGLN('4012345000016'));
        $this->assertTrue(CompanyIdHelper::validateGLN('4005999999997'));
    }

    public function test_validate_gln_with_invalid_checksum(): void {
        $this->assertFalse(CompanyIdHelper::validateGLN('4012345000010'));
        $this->assertFalse(CompanyIdHelper::validateGLN('4012345000011'));
    }

    public function test_format_gln(): void {
        $this->assertEquals('4-012345-00001-6', CompanyIdHelper::formatGLN('4012345000016'));
    }

    // ========================================
    // W-IdNr Tests
    // ========================================

    public function test_is_w_id_nr_with_valid_format(): void {
        $this->assertTrue(CompanyIdHelper::isWIdNr('DE123456789'));
        $this->assertTrue(CompanyIdHelper::isWIdNr('de123456789')); // Kleinbuchstaben
        $this->assertTrue(CompanyIdHelper::isWIdNr('DE 123 456 789')); // Mit Leerzeichen
    }

    public function test_is_w_id_nr_with_invalid_format(): void {
        $this->assertFalse(CompanyIdHelper::isWIdNr(null));
        $this->assertFalse(CompanyIdHelper::isWIdNr(''));
        $this->assertFalse(CompanyIdHelper::isWIdNr('DE12345678')); // Zu kurz
        $this->assertFalse(CompanyIdHelper::isWIdNr('DE1234567890')); // Zu lang
        $this->assertFalse(CompanyIdHelper::isWIdNr('FR123456789')); // Falscher Ländercode
    }

    // ========================================
    // EAN Tests
    // ========================================

    public function test_is_ean_with_valid_formats(): void {
        $this->assertTrue(CompanyIdHelper::isEAN('12345678', 8)); // EAN-8
        $this->assertTrue(CompanyIdHelper::isEAN('123456789012', 12)); // UPC-A
        $this->assertTrue(CompanyIdHelper::isEAN('1234567890123', 13)); // EAN-13
        $this->assertTrue(CompanyIdHelper::isEAN('12345678901234', 14)); // GTIN-14
    }

    public function test_is_ean_with_invalid_formats(): void {
        $this->assertFalse(CompanyIdHelper::isEAN(null));
        $this->assertFalse(CompanyIdHelper::isEAN(''));
        $this->assertFalse(CompanyIdHelper::isEAN('123456789012', 13)); // Falsche Länge
        $this->assertFalse(CompanyIdHelper::isEAN('12345', 5)); // Ungültige Länge
    }

    public function test_validate_ean_with_valid_checksum(): void {
        $this->assertTrue(CompanyIdHelper::validateEAN('4006381333931')); // EAN-13
        $this->assertTrue(CompanyIdHelper::validateEAN('96385074')); // EAN-8
    }

    /**
     * Regression: Die GS1-Prüfziffer muss RECHTS verankert sein. Für Längen ≠ 13
     * (EAN-8, UPC-A/GTIN-12, GTIN-14) ergab die zuvor links-verankerte Gewichtung
     * falsche Prüfziffern und wies gültige Codes ab.
     */
    public function test_validate_ean_checksum_all_lengths(): void {
        $this->assertTrue(CompanyIdHelper::validateEAN('40170725'), 'EAN-8');
        $this->assertTrue(CompanyIdHelper::validateEAN('036000291452'), 'UPC-A/GTIN-12');
        $this->assertTrue(CompanyIdHelper::validateEAN('4006381333931'), 'EAN-13');
        $this->assertTrue(CompanyIdHelper::validateEAN('00012345600012'), 'GTIN-14');
    }

    public function test_validate_ean_with_invalid_checksum(): void {
        $this->assertFalse(CompanyIdHelper::validateEAN('4006381333932'));
        $this->assertFalse(CompanyIdHelper::validateEAN('96385075'));
        $this->assertFalse(CompanyIdHelper::validateEAN('40170720')); // EAN-8, falsche Prüfziffer
        $this->assertFalse(CompanyIdHelper::validateEAN('036000291453')); // UPC-A, falsche Prüfziffer
    }

    // ========================================
    // Normalisierungs-Tests
    // ========================================

    public function test_normalize_lei(): void {
        $this->assertEquals('529900RDKKCVES7WJZ75', CompanyIdHelper::normalizeLEI('5299 00RD KKCV ES7W JZ75'));
        $this->assertEquals('529900RDKKCVES7WJZ75', CompanyIdHelper::normalizeLEI('529900rdkkcves7wjz75'));
    }

    public function test_normalize_duns(): void {
        $this->assertEquals('123456789', CompanyIdHelper::normalizeDUNS('12-345-6789'));
        $this->assertEquals('123456789', CompanyIdHelper::normalizeDUNS('12 345 6789'));
    }

    public function test_extract_hr_number_from_register_text(): void {
        $this->assertSame(['prefix' => 'HRB', 'number' => '12345', 'suffix' => null, 'court' => 'Musterstadt'], CompanyIdHelper::extractHRNumber('HRB 12345, Amtsgericht Musterstadt'));
        $this->assertSame(['prefix' => 'HRB', 'number' => '12345', 'suffix' => 'B', 'court' => 'Berlin (Charlottenburg)'], CompanyIdHelper::extractHRNumber('Amtsgericht Berlin (Charlottenburg) HRB 12345 B'));
        $this->assertSame(['prefix' => 'HRB', 'number' => '1234', 'suffix' => null, 'court' => 'Musterstadt'], CompanyIdHelper::extractHRNumber('Registergericht: AG Musterstadt, HR B 1234'));
        $this->assertSame(['prefix' => 'HRA', 'number' => '4711', 'suffix' => null, 'court' => 'Musterstadt'], CompanyIdHelper::extractHRNumber("Sitz: Musterstadt;\nAmtsgericht Musterstadt, HRA 4711"));
        $this->assertSame(['prefix' => 'GNR', 'number' => '123', 'suffix' => null, 'court' => 'Neustadt a. d. Weinstraße'], CompanyIdHelper::extractHRNumber('GnR 123 Amtsgericht Neustadt a. d. Weinstraße'));
        $this->assertSame(['prefix' => 'HRB', 'number' => '12345', 'suffix' => 'B', 'court' => null], CompanyIdHelper::extractHRNumber('hrb12345b'));
        $this->assertSame('HRA', CompanyIdHelper::extractHRNumber('HR-A 5')['prefix'] ?? null);
    }

    public function test_extract_hr_number_does_not_take_the_legal_form_for_a_court(): void {
        $this->assertSame(['prefix' => 'HRB', 'number' => '12345', 'suffix' => null, 'court' => null], CompanyIdHelper::extractHRNumber('Muster AG, HRB 12345'));
        $this->assertSame(['prefix' => 'HRB', 'number' => '1', 'suffix' => null, 'court' => null], CompanyIdHelper::extractHRNumber('Muster AG Musterstadt HRB 1'));
        $this->assertSame(['prefix' => 'PR', 'number' => '12', 'suffix' => null, 'court' => 'Essen'], CompanyIdHelper::extractHRNumber('Partnerschaftsregister PR 12, AG Essen'));
        $this->assertSame(['prefix' => 'HRB', 'number' => '123', 'suffix' => null, 'court' => null], CompanyIdHelper::extractHRNumber('HRB 123 a. d. Weinstraße'));
    }

    public function test_extract_hr_number_without_number(): void {
        $this->assertNull(CompanyIdHelper::extractHRNumber(null));
        $this->assertNull(CompanyIdHelper::extractHRNumber('   '));
        $this->assertNull(CompanyIdHelper::extractHRNumber('Amtsgericht Musterstadt'));
        $this->assertNull(CompanyIdHelper::extractHRNumber('USt-IdNr. DE123456789'));
        $this->assertNull(CompanyIdHelper::extractHRNumber('SHRB 12345'));
    }

    /** Wer fremde Zeichen abstreift, hält beliebigen Text mit passender Ziffernzahl für eine Nummer. */
    public function test_numbers_with_foreign_characters_are_rejected(): void {
        $this->assertFalse(CompanyIdHelper::validateEAN('abc4006381333931xyz'));
        $this->assertFalse(CompanyIdHelper::isEAN('abc4006381333931xyz'));
        $this->assertFalse(CompanyIdHelper::isGLN('GLN4012345000016'));
        $this->assertFalse(CompanyIdHelper::validateGLN('4012345000016?'));
        $this->assertFalse(CompanyIdHelper::isDUNS('Tel. 123456789'));
        $this->assertFalse(CompanyIdHelper::isLEI('529900RDKKCVES7WJZ75!'));
        $this->assertFalse(CompanyIdHelper::validateEAN("4006381333931\n"));
    }

    public function test_numbers_with_common_separators_are_accepted(): void {
        $this->assertTrue(CompanyIdHelper::validateEAN('4 006381 333931'));
        $this->assertTrue(CompanyIdHelper::isEAN('4-006381-333931'));
        $this->assertTrue(CompanyIdHelper::validateGLN(CompanyIdHelper::formatGLN('4012345000016')));
        $this->assertTrue(CompanyIdHelper::isDUNS(CompanyIdHelper::formatDUNS('123456789')));
        $this->assertTrue(CompanyIdHelper::isDUNS("123\u{00A0}456\u{00A0}789"));
        $this->assertTrue(CompanyIdHelper::isLEI(CompanyIdHelper::formatLEI('529900RDKKCVES7WJZ75')));
    }

    /** § 1 Abs. 1 WIdV: DE, neun Ziffern und das fünfstellige Unterscheidungsmerkmal nach dem Bindestrich. */
    public function test_is_w_id_nr_with_distinguishing_feature(): void {
        $this->assertTrue(CompanyIdHelper::isWIdNr('DE123456789-00001'));
        $this->assertTrue(CompanyIdHelper::isWIdNr('de 123 456 789 - 00001'));

        $this->assertFalse(CompanyIdHelper::isWIdNr('DE12345678900001'));
        $this->assertFalse(CompanyIdHelper::isWIdNr('DE123456789-0001'));
        $this->assertFalse(CompanyIdHelper::isWIdNr('DE123456789-'));
        $this->assertFalse(CompanyIdHelper::isWIdNr('DE123456789/00001'));
        $this->assertFalse(CompanyIdHelper::isWIdNr("DE123456789-00001\n"));
    }
}
