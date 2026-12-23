<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : VatNumberHelperExtractTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\VatNumberHelper;
use Tests\Contracts\BaseTestCase;

/**
 * USt-IdNr. im Freitext. Alle Nummern sind erfunden; DE123456788,
 * DE271828180, ATU12345675, NL123456782B01, FR32123456789 und IT12345678903
 * tragen eine gültige Prüfziffer, DE123456789 bewusst eine falsche.
 */
class VatNumberHelperExtractTest extends BaseTestCase {
    public function test_finds_ids_in_invoice_text_in_order(): void {
        $text = "Beispiel Software GmbH · Ringstraße 5 · A-1010 Wien\nRechnungsnummer: AT-2028-0099\nUID: ATU12345675\nIhre USt-IdNr.: DE271828180";

        $this->assertSame(['ATU12345675', 'DE271828180'], VatNumberHelper::extractVatIds($text));
        $this->assertSame('ATU12345675', VatNumberHelper::extractVatId($text));
    }

    public function test_word_before_does_not_swallow_the_number(): void {
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds('RECHNUNG DE123456788'));
        $this->assertSame(['CHE123456789MWST'], VatNumberHelper::extractVatIds('MWST CHE-123.456.789 MWST'));
    }

    public function test_separators_space_dot_and_hyphen_after_the_prefix(): void {
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds('USt-IdNr. DE 123 456 788 Amtsgericht Musterstadt'));
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds('USt-IdNr.: DE-123456788'));
        $this->assertSame(['NL123456782B01'], VatNumberHelper::extractVatIds('BTW: NL 1234.56.782.B01'));
        $this->assertSame(['ATU12345675'], VatNumberHelper::extractVatIds("UID:\tATU 12345675"));
        $this->assertSame(['FR32123456789'], VatNumberHelper::extractVatIds('TVA intracommunautaire : FR 32 123 456 789'));
    }

    public function test_document_numbers_are_no_vat_ids(): void {
        // Bindestrich zwischen Zifferngruppen, Schrägstrich dahinter
        $this->assertSame([], VatNumberHelper::extractVatIds('Rechnung DE-2026-08150'));
        $this->assertSame([], VatNumberHelper::extractVatIds('Aktenzeichen RO-2026-0815'));
        $this->assertSame([], VatNumberHelper::extractVatIds('Vorgang DE123456788/01'));
        $this->assertSame([], VatNumberHelper::extractVatIds('NL-2027-0003'));
    }

    public function test_glued_digits_or_capitals_invalidate_but_lowercase_text_does_not(): void {
        $this->assertSame([], VatNumberHelper::extractVatIds('DE1234567881'));
        $this->assertSame([], VatNumberHelper::extractVatIds('DE123456788AMTSGERICHT'));
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds('USt-IdNr.DE123456788Amtsgericht'));
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds('DE123456788 Rechnung'));
    }

    public function test_country_code_must_be_upper_case_and_at_a_word_start(): void {
        $this->assertSame([], VatNumberHelper::extractVatIds('ust-idnr. de123456788'));
        $this->assertSame([], VatNumberHelper::extractVatIds('XDE123456788'));
    }

    public function test_strict_checks_the_check_digit(): void {
        $text = 'USt-IdNr.: DE123456789, Ihre USt-IdNr.: DE271828180';

        $this->assertSame(['DE123456789', 'DE271828180'], VatNumberHelper::extractVatIds($text));
        $this->assertSame(['DE271828180'], VatNumberHelper::extractVatIds($text, true));
        $this->assertSame('DE271828180', VatNumberHelper::extractVatId($text, true));
        $this->assertSame(['IT12345678903'], VatNumberHelper::extractVatIds('P.IVA IT12345678903', true));
    }

    public function test_result_is_normalized_and_without_duplicates(): void {
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds("DE 123 456 788\nUSt-IdNr. DE123456788"));
    }

    public function test_unknown_countries_by_shape_behind_the_checked_ones(): void {
        $this->assertSame([], VatNumberHelper::extractVatIds('VAT XY 1234567'));
        $this->assertSame(['XY1234567'], VatNumberHelper::extractVatIds('VAT XY 1234567 Rechnung', false, true));
        // Schweizer UID ohne MWST-Zusatz hat kein Muster im Toolkit
        $this->assertSame(['CHE123456789'], VatNumberHelper::extractVatIds('UID CHE-123.456.789', false, true));
        // Ein bekanntes Land mit falschem Format bleibt draußen
        $this->assertSame([], VatNumberHelper::extractVatIds('DE 12345', false, true));
        // Geprüfte Kennungen zuerst, auch wenn sie später stehen
        $this->assertSame(['DE271828180', 'XY1234567'], VatNumberHelper::extractVatIds('XY 1234567 und DE271828180', false, true));
        $this->assertSame('DE271828180', VatNumberHelper::extractVatId('XY 1234567 und DE271828180', false, true));
    }

    public function test_empty_or_broken_input_returns_nothing(): void {
        $this->assertSame([], VatNumberHelper::extractVatIds(null));
        $this->assertSame([], VatNumberHelper::extractVatIds(''));
        $this->assertNull(VatNumberHelper::extractVatId('Keine Nummer'));
        $this->assertSame(['DE123456788'], VatNumberHelper::extractVatIds("Ung\xFCltig DE123456788"));
    }
}
