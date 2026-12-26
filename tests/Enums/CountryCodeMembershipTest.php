<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CountryCodeMembershipTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Enums;

use CommonToolkit\Enums\CountryCode;
use CommonToolkit\Helper\Data\BankHelper;
use CommonToolkit\ValueObjects\Iban;
use Tests\Contracts\BaseTestCase;

/**
 * Mitgliederlisten, die sich durch Beitritte ändern. Bei der Pflege Stichtag und
 * Listen gemeinsam nachführen.
 */
final class CountryCodeMembershipTest extends BaseTestCase {
    /** Eurozone nach der EZB, Stand 26.12.2026: 21 Staaten, zuletzt Bulgarien zum 01.01.2026. */
    public function test_euro_area(): void {
        $euro = array_map(
            static fn (CountryCode $country): string => $country->value,
            array_values(array_filter(CountryCode::cases(), static fn (CountryCode $country): bool => $country->hasEuroCurrency())),
        );
        sort($euro);

        $this->assertSame(
            ['AT', 'BE', 'BG', 'CY', 'DE', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'SI', 'SK'],
            $euro,
        );
    }

    /** SEPA-Raum, Stand 26.12.2026: EU, EWR und die übrigen Teilnehmer, zuletzt Serbien. */
    public function test_sepa_area(): void {
        $participants = [
            'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
            'IS', 'LI', 'NO',
            'AD', 'AL', 'CH', 'GB', 'MC', 'MD', 'ME', 'MK', 'RS', 'SM', 'VA',
        ];
        foreach ($participants as $code) {
            $this->assertTrue(CountryCode::from($code)->isSEPA(), $code);
        }

        foreach (['BA', 'TR', 'UA', 'US', 'XK'] as $code) {
            $this->assertFalse(CountryCode::from($code)->isSEPA(), $code);
        }
    }

    public function test_ibans_of_recent_participants_are_sepa_ibans(): void {
        // Beispiel-IBAN aus dem SWIFT-IBAN-Register
        $this->assertTrue(BankHelper::isSepaIBAN('RS35260005601001611379'));
        $this->assertTrue(Iban::of('RS35260005601001611379')->isSepa());
    }
}
