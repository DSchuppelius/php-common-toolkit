<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TaxNumberHelperExtractTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\TaxNumberHelper;
use Tests\Contracts\BaseTestCase;

/**
 * Steuernummern im Freitext; alle Nummern sind Formatmuster. Schlüssel ohne
 * führende Null macht PHP zu int — auf beiden Seiten des Vergleichs.
 */
class TaxNumberHelperExtractTest extends BaseTestCase {
    public function test_labeled_number_keeps_its_spelling(): void {
        $text = "Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.\nSteuernummer: 21/815/08150";

        $this->assertSame(['21/815/08150'], TaxNumberHelper::extractStNrs($text));
    }

    public function test_label_variants(): void {
        foreach (['Steuer-Nr. 123/456/78901', 'St.-Nr.: 123/456/78901', 'StNr 12345678901', 'Steuer-Nummer: 123 456 78901', "Steuernummer:\n123/456/78901"] as $text) {
            $this->assertSame(['12345678901'], array_map(TaxNumberHelper::normalize(...), TaxNumberHelper::extractStNrs($text)), $text);
        }
        $this->assertSame(['123/4567/8901'], TaxNumberHelper::extractStNrs('St.Nr. 123/4567/8901'));
    }

    public function test_trailing_number_does_not_join_a_grouped_tax_number(): void {
        $this->assertSame(['21 815 08150'], TaxNumberHelper::extractStNrs('Steuer-Nr. 21 815 08150 12 Seiten'));
    }

    public function test_free_digit_run_behind_a_label(): void {
        $this->assertSame(['21/815/0815/0'], TaxNumberHelper::extractStNrs('Steuernummer 21/815/0815/0'));
    }

    public function test_vat_label_is_no_tax_number_label(): void {
        $this->assertSame([], TaxNumberHelper::extractStNrs('Umsatzsteuer-Nr.: 21/815/08150'));
        $this->assertSame([], TaxNumberHelper::extractStNrs('USt-Nr. 21/815/08150'));
        $this->assertSame([], TaxNumberHelper::extractStNrs('Steuernummern siehe unten: 21/815/08150'));
    }

    public function test_without_label_only_the_slashed_spelling(): void {
        $text = "Rechnung 21/815/08150 vom 10.12.2026\nTelefon 0561 123 45678\nKonto 2181508150";

        $this->assertSame([], TaxNumberHelper::extractStNrs($text));
        $this->assertSame(['21/815/08150'], TaxNumberHelper::extractStNrs($text, false));
        $this->assertSame([], TaxNumberHelper::extractStNrs('Datum 10/12/2026', false));
    }

    public function test_duplicates_keep_the_first_spelling_in_text_order(): void {
        $text = "Kopf 21/815/08150\nSteuernummer: 21 815 08150\nSt.-Nr. 123/456/78901";

        $this->assertSame(['21 815 08150', '123/456/78901'], TaxNumberHelper::extractStNrs($text));
        $this->assertSame(['21/815/08150', '123/456/78901'], TaxNumberHelper::extractStNrs($text, false));
    }

    public function test_empty_input(): void {
        $this->assertSame([], TaxNumberHelper::extractStNrs(null));
        $this->assertSame([], TaxNumberHelper::extractStNrs(''));
        $this->assertSame([], TaxNumberHelper::extractStNrs('Steuernummer: folgt'));
    }
}
