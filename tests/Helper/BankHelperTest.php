<?php
/*
 * Created on   : Sun Nov 23 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BankHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Enums\CountryCode;
use CommonToolkit\Helper\Data\BankHelper;
use CommonToolkit\ValueObjects\Iban;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class BankHelperTest extends BaseTestCase {
    /**
     * @return array{BLZ: string, KTO: string}
     */
    private function splitIbanOrFail(string $iban): array {
        $parts = BankHelper::splitIBAN($iban);
        if ($parts === false) {
            self::fail("splitIBAN($iban) sollte ein Array liefern");
        }
        return $parts;
    }

    /**
     * @return array<string, string>
     */
    private function splitComponentsOrFail(string $iban): array {
        $components = BankHelper::splitIBANComponents($iban);
        if ($components === false) {
            self::fail("splitIBANComponents($iban) sollte ein Array liefern");
        }
        return $components;
    }

    public function test_is_blz(): void {
        $this->assertTrue(BankHelper::isBLZ("10000000"));
        $this->assertFalse(BankHelper::isBLZ("123"));
    }

    public function test_is_konto(): void {
        $this->assertTrue(BankHelper::isKTO("1234567890"));
        $this->assertFalse(BankHelper::isKTO("abc"));
    }

    public function test_is_iban(): void {
        $this->assertTrue(BankHelper::isIBAN("DE44500105175407324931"));
        $this->assertFalse(BankHelper::isIBAN("INVALID_IBAN"));
    }

    public function test_is_iban_needs_digits_as_check_digits(): void {
        // Name ohne Leerzeichen in der Länge des "Lands" (MD = 24): keine IBAN
        $this->assertFalse(BankHelper::isIBAN("MDCM SFRAJMV GEFQCEO OZDBNR"));
        $this->assertFalse(BankHelper::validateIBAN("MDCMSFRAJMVGEFQCEOOZDBNR"));
        $this->assertFalse(BankHelper::isIBAN("DEXY500105175407324931"));
        $this->assertTrue(BankHelper::isIBAN("GB29 NWBK 6016 1331 9268 19"));
    }

    public function test_shortest_iban_of_the_registry_is_recognised(): void {
        $iban = 'NO9386011117947';
        $this->assertTrue(BankHelper::isIBAN($iban));
        $this->assertTrue(BankHelper::validateIBAN('NO93 8601 1117 947', true));
        $this->assertSame($iban, Iban::tryFrom($iban)?->getValue());
        $this->assertSame('86011117947', (BankHelper::splitIBANComponents($iban) ?: [])['bban'] ?? null);
        $this->assertSame([$iban], BankHelper::extractIBANs('Konto NO93 8601 1117 947 bitte', true, true));
        $this->assertSame(1, preg_match('/^' . BankHelper::IBAN_REGEX . '$/', $iban));

        $this->assertFalse(BankHelper::isIBAN('NO938601111794'));
        $this->assertFalse(BankHelper::isIBAN('DE8937040044053'));
    }

    public function test_check_iban_valid(): void {
        $this->assertTrue(BankHelper::checkIBAN("DE89370400440532013000"));
    }

    public function test_check_iban_invalid(): void {
        $this->assertFalse(BankHelper::checkIBAN("DE00500105175407324931"));
        // Buchstaben als Prüfziffer bestehen Mod 97 zufällig, sind nach ISO 13616 aber keine IBAN.
        $this->assertFalse(BankHelper::checkIBAN("DECZ370400440532013000"));
    }

    public function test_generate_iban(): void {
        $iban = BankHelper::generateIBAN("DE", "100500001234567890");
        $this->assertEquals("DE46100500001234567890", $iban);
        $ibanGermany = BankHelper::generateGermanIBAN("10050000", "1234567890");
        $this->assertEquals("DE46100500001234567890", $ibanGermany);
        $this->assertMatchesRegularExpression('/^DE\d{2}100500001234567890$/', $ibanGermany);
        $this->assertTrue(BankHelper::checkIBAN($ibanGermany));
    }

    public function test_generate_iban_pads_check_digits(): void {
        $this->assertSame('GB29NWBK60161331926819', BankHelper::generateIBAN('GB', 'NWBK60161331926819'));
        $this->assertSame('DE09123456780001234567', BankHelper::generateIBAN('DE', '123456780001234567'));
        $this->assertTrue(BankHelper::checkIBAN('de09 1234 5678 0001 2345 67'));
        $this->assertFalse(BankHelper::checkIBAN('DE10123456780001234567'));
    }

    /** Fremde Zeichen fielen sonst still aus der Prüfziffernrechnung, die IBAN wäre ungültig. */
    public function test_generate_iban_rejects_other_characters(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('andere Zeichen als A-Z und 0-9');
        BankHelper::generateIBAN('DE', '37040044-532013000');
    }

    /**
     * Bundesbank-IBAN-Regelwerk: Deutsche Bank, Commerzbank/comdirect und
     * Norisbank führen die Kontonummer mit zweistelliger Unterkontonummer.
     * Ohne die Regel entstünde aus "1234567" die rechnerisch gültige, aber
     * nicht existierende DE14100708480001234567.
     */
    public function test_generate_german_iban_appends_sub_account(): void {
        $this->assertEquals('DE41100708480123456700', BankHelper::generateGermanIBAN('10070848', '1234567'), 'Deutsche Bank, siebenstellig');
        $this->assertEquals('DE14120400000012345600', BankHelper::generateGermanIBAN('12040000', '123456'), 'Commerzbank, sechsstellig');
        $this->assertEquals('DE48200411110765432100', BankHelper::generateGermanIBAN('20041111', '7654321'), 'comdirect, siebenstellig');
    }

    /**
     * Die Regel darf nur greifen, wo sie hingehört: Achtstellige und längere
     * Kontonummern tragen die Unterkontonummer bereits, andere Institute
     * kennen sie gar nicht.
     */
    public function test_generate_german_iban_leaves_other_accounts_untouched(): void {
        // Commerzbank, neunstellig – die Unterkontonummer steckt schon drin
        $this->assertEquals('DE68100400000123456700', BankHelper::generateGermanIBAN('10040000', '123456700'));
        // Berliner Sparkasse: kein Institut mit Unterkontonummer
        $this->assertEquals('DE46100500001234567890', BankHelper::generateGermanIBAN('10050000', '1234567890'));
        // Sparkasse, siebenstellig – Länge allein löst die Regel nicht aus
        $this->assertEquals('DE65100500000001234567', BankHelper::generateGermanIBAN('10050000', '1234567'));
    }

    public function test_split_iban(): void {
        $parts = $this->splitIbanOrFail("DE44500105175407324931");
        $this->assertEquals("50010517", $parts['BLZ']);
        $this->assertEquals("5407324931", $parts['KTO']);
    }

    public function test_bic_from_iban_loads_file(): void {
        $iban = "DE44500105175407324931";
        $bic = BankHelper::bicFromIban($iban);
        $this->assertIsString($bic);
    }

    public function test_check_bic_returns_bankname(): void {
        $bic = BankHelper::checkBIC("COBADEFF");
        if ($bic === false) {
            self::fail("checkBIC sollte einen Banknamen liefern");
        }
        $this->assertStringContainsString("COMMERZBANK", $bic);
    }

    public function test_is_bic(): void {
        $this->assertTrue(BankHelper::isBIC("COBADEFFXXX"));
        $this->assertTrue(BankHelper::isBIC("COBADEFF"));
        $this->assertTrue(BankHelper::isBIC("PPLXLUL2"));
        $this->assertTrue(BankHelper::isBIC("NOVHSCSC")); // Seychellen — Nicht-SEPA-Land zählt
        $this->assertFalse(BankHelper::isBIC("INVALID"));
    }

    /**
     * Stellen 5-6 müssen ein ISO-3166-Land sein: vorher galt JEDES
     * Großbuchstaben-Wort mit 8/11 Zeichen als BIC — Kontoauszugs-Vokabular
     * wanderte so als Gegen-BIC in die Ausgabe.
     */
    public function test_is_bic_requires_iso_country_code(): void {
        $this->assertFalse(BankHelper::isBIC("BUCHUNGSTAG")); // "UN" ist kein Land
        $this->assertFalse(BankHelper::isBIC("ABCDQQ22"));    // "QQ" ist kein Land
        $this->assertFalse(BankHelper::isBIC("RECHNUNGEN"));  // 10 Zeichen, Formatfehler

        // Dokumentierte Grenze: Wörter, deren Stellen 5-6 zufällig ein Land
        // sind, bleiben strukturell gültige BICs (ISO 9362 gibt ohne
        // Verzeichnis-Lookup nicht mehr her).
        $this->assertTrue(BankHelper::isBIC("DEUTSCHLAND")); // "SC" = Seychellen
    }

    public function test_format_iban_groups_of_four(): void {
        $this->assertSame("DE44 5001 0517 5407 3249 31", BankHelper::formatIBAN("DE44500105175407324931"));
        $this->assertSame("DE44 5001 0517 5407 3249 31", BankHelper::formatIBAN("de44 5001 0517 5407 3249 31"));
        $this->assertSame("", BankHelper::formatIBAN(null));
        $this->assertSame("", BankHelper::formatIBAN("   "));
    }

    public function test_is_iban_anon(): void {
        $this->assertTrue(BankHelper::isIBANAnon("DEXX30020900532XXXX486"));
        $this->assertFalse(BankHelper::isIBANAnon("DE44500105175407324931"));
    }

    // ========== Internationale IBAN-Tests ==========

    public function test_check_iban_international(): void {
        // Österreich
        $this->assertTrue(BankHelper::checkIBAN("AT611904300234573201"));
        // Schweiz
        $this->assertTrue(BankHelper::checkIBAN("CH9300762011623852957"));
        // Frankreich
        $this->assertTrue(BankHelper::checkIBAN("FR1420041010050500013M02606"));
        // Italien
        $this->assertTrue(BankHelper::checkIBAN("IT60X0542811101000000123456"));
        // Spanien
        $this->assertTrue(BankHelper::checkIBAN("ES9121000418450200051332"));
        // Niederlande
        $this->assertTrue(BankHelper::checkIBAN("NL91ABNA0417164300"));
        // Großbritannien
        $this->assertTrue(BankHelper::checkIBAN("GB29NWBK60161331926819"));
        // Polen
        $this->assertTrue(BankHelper::checkIBAN("PL61109010140000071219812874"));
        // Belgien
        $this->assertTrue(BankHelper::checkIBAN("BE68539007547034"));
        // Weitere Länder
        $this->assertTrue(BankHelper::checkIBAN("AD1200012030200359100100")); // Andorra
        $this->assertTrue(BankHelper::checkIBAN("AE070331234567890123456"));  // VAE
        $this->assertTrue(BankHelper::checkIBAN("AL47212110090000000235698741")); // Albanien
        $this->assertTrue(BankHelper::checkIBAN("BA391290079401028494"));     // Bosnien
        $this->assertTrue(BankHelper::checkIBAN("RS35260005601001611379"));   // Serbien
        $this->assertTrue(BankHelper::checkIBAN("ME25505000012345678951"));   // Montenegro
        $this->assertTrue(BankHelper::checkIBAN("SA0380000000608010167519")); // Saudi-Arabien
        $this->assertTrue(BankHelper::checkIBAN("IL620108000000099999999"));  // Israel
    }

    public function test_check_iban_international_invalid(): void {
        // Falsche Prüfziffer
        $this->assertFalse(BankHelper::checkIBAN("AT001904300234573201"));
        // Falsche Länge
        $this->assertFalse(BankHelper::checkIBAN("CH93007620116238529"));
    }

    public function test_split_iban_components_german(): void {
        $components = $this->splitComponentsOrFail("DE44500105175407324931");
        $this->assertEquals("DE", $components['countryCode']);
        $this->assertEquals("44", $components['checkDigits']);
        $this->assertEquals("500105175407324931", $components['bban']);
        $this->assertEquals("50010517", $components['bankCode']);
        $this->assertEquals("5407324931", $components['accountNumber']);
    }

    public function test_split_iban_components_austrian(): void {
        $components = $this->splitComponentsOrFail("AT611904300234573201");
        $this->assertEquals("AT", $components['countryCode']);
        $this->assertEquals("61", $components['checkDigits']);
        $this->assertEquals("19043", $components['bankCode']);
        $this->assertEquals("00234573201", $components['accountNumber']);
    }

    public function test_split_iban_components_swiss(): void {
        $components = $this->splitComponentsOrFail("CH9300762011623852957");
        $this->assertEquals("CH", $components['countryCode']);
        $this->assertEquals("00762", $components['bankCode']);
        $this->assertEquals("011623852957", $components['accountNumber']);
    }

    public function test_split_iban_components_french(): void {
        $components = $this->splitComponentsOrFail("FR1420041010050500013M02606");
        $this->assertEquals("FR", $components['countryCode']);
        $this->assertEquals("20041", $components['bankCode']);
        $this->assertEquals("01005", $components['branchCode']);
        $this->assertEquals("0500013M026", $components['accountNumber']);
        $this->assertEquals("06", $components['nationalCheckDigits']);
    }

    public function test_split_iban_components_spanish(): void {
        $components = $this->splitComponentsOrFail("ES9121000418450200051332");
        $this->assertEquals("ES", $components['countryCode']);
        $this->assertEquals("2100", $components['bankCode']);
        $this->assertEquals("0418", $components['branchCode']);
        $this->assertEquals("45", $components['nationalCheckDigits']);
        $this->assertEquals("0200051332", $components['accountNumber']);
    }

    public function test_split_iban_components_british(): void {
        $components = $this->splitComponentsOrFail("GB29NWBK60161331926819");
        $this->assertEquals("GB", $components['countryCode']);
        $this->assertEquals("NWBK", $components['bankCode']);
        $this->assertEquals("601613", $components['branchCode']);
        $this->assertEquals("31926819", $components['accountNumber']);
    }

    public function test_split_iban_components_invalid(): void {
        $this->assertFalse(BankHelper::splitIBANComponents(null));
        $this->assertFalse(BankHelper::splitIBANComponents("INVALID"));
        $this->assertFalse(BankHelper::splitIBANComponents("XX123456789012345678"));
    }

    public function test_get_country_code_from_iban(): void {
        $this->assertEquals(CountryCode::Germany, BankHelper::getCountryCodeFromIBAN("DE44500105175407324931"));
        $this->assertEquals(CountryCode::Austria, BankHelper::getCountryCodeFromIBAN("AT611904300234573201"));
        $this->assertEquals(CountryCode::Switzerland, BankHelper::getCountryCodeFromIBAN("CH9300762011623852957"));
        $this->assertEquals(CountryCode::France, BankHelper::getCountryCodeFromIBAN("FR1420041010050500013M02606"));
        $this->assertEquals(CountryCode::UnitedKingdomOfGreatBritainAndNorthernIreland, BankHelper::getCountryCodeFromIBAN("GB29NWBK60161331926819"));
        $this->assertNull(BankHelper::getCountryCodeFromIBAN(null));
        $this->assertNull(BankHelper::getCountryCodeFromIBAN("XX"));
    }

    public function test_is_iban_from_country(): void {
        $this->assertTrue(BankHelper::isIBANFromCountry("DE44500105175407324931", "DE"));
        $this->assertTrue(BankHelper::isIBANFromCountry("AT611904300234573201", "AT"));
        $this->assertFalse(BankHelper::isIBANFromCountry("DE44500105175407324931", "AT"));
        $this->assertFalse(BankHelper::isIBANFromCountry(null, "DE"));
    }

    public function test_is_sepa_iban(): void {
        // SEPA-Länder
        $this->assertTrue(BankHelper::isSepaIBAN("DE44500105175407324931")); // Deutschland
        $this->assertTrue(BankHelper::isSepaIBAN("AT611904300234573201"));   // Österreich
        $this->assertTrue(BankHelper::isSepaIBAN("CH9300762011623852957"));  // Schweiz
        $this->assertTrue(BankHelper::isSepaIBAN("GB29NWBK60161331926819")); // UK
        $this->assertTrue(BankHelper::isSepaIBAN("FR1420041010050500013M02606")); // Frankreich

        // Ungültige IBAN
        $this->assertFalse(BankHelper::isSepaIBAN(null));
        $this->assertFalse(BankHelper::isSepaIBAN("INVALID"));
    }

    public function test_get_bank_code_from_iban(): void {
        $this->assertEquals("50010517", BankHelper::getBankCodeFromIBAN("DE44500105175407324931"));
        $this->assertEquals("19043", BankHelper::getBankCodeFromIBAN("AT611904300234573201"));
        $this->assertEquals("00762", BankHelper::getBankCodeFromIBAN("CH9300762011623852957"));
        $this->assertEquals("NWBK", BankHelper::getBankCodeFromIBAN("GB29NWBK60161331926819"));
        $this->assertNull(BankHelper::getBankCodeFromIBAN(null));
    }

    public function test_get_account_number_from_iban(): void {
        $this->assertEquals("5407324931", BankHelper::getAccountNumberFromIBAN("DE44500105175407324931"));
        $this->assertEquals("00234573201", BankHelper::getAccountNumberFromIBAN("AT611904300234573201"));
        $this->assertEquals("011623852957", BankHelper::getAccountNumberFromIBAN("CH9300762011623852957"));
        $this->assertEquals("31926819", BankHelper::getAccountNumberFromIBAN("GB29NWBK60161331926819"));
        $this->assertNull(BankHelper::getAccountNumberFromIBAN(null));
    }

    public function test_split_iban_only_works_for_german(): void {
        // splitIBAN ist deprecated und funktioniert nur für deutsche IBANs
        $this->assertIsArray(BankHelper::splitIBAN("DE44500105175407324931"));
        $this->assertFalse(BankHelper::splitIBAN("AT611904300234573201"));
        $this->assertFalse(BankHelper::splitIBAN("CH9300762011623852957"));
    }

    public function test_split_iban_components_additional_countries(): void {
        // Andorra
        $components = $this->splitComponentsOrFail("AD1200012030200359100100");
        $this->assertEquals("AD", $components['countryCode']);
        $this->assertEquals("0001", $components['bankCode']);
        $this->assertEquals("2030", $components['branchCode']);
        $this->assertEquals("200359100100", $components['accountNumber']);

        // VAE
        $components = $this->splitComponentsOrFail("AE070331234567890123456");
        $this->assertEquals("AE", $components['countryCode']);
        $this->assertEquals("033", $components['bankCode']);
        $this->assertEquals("1234567890123456", $components['accountNumber']);

        // Albanien
        $components = $this->splitComponentsOrFail("AL47212110090000000235698741");
        $this->assertEquals("AL", $components['countryCode']);
        $this->assertEquals("21211009", $components['bankCode']);
        $this->assertEquals("0000000235698741", $components['accountNumber']);

        // Bosnien
        $components = $this->splitComponentsOrFail("BA391290079401028494");
        $this->assertEquals("BA", $components['countryCode']);
        $this->assertEquals("129", $components['bankCode']);
        $this->assertEquals("007", $components['branchCode']);
        $this->assertEquals("9401028494", $components['accountNumber']);

        // Serbien
        $components = $this->splitComponentsOrFail("RS35260005601001611379");
        $this->assertEquals("RS", $components['countryCode']);
        $this->assertEquals("260", $components['bankCode']);
        $this->assertEquals("005601001611379", $components['accountNumber']);

        // Montenegro
        $components = $this->splitComponentsOrFail("ME25505000012345678951");
        $this->assertEquals("ME", $components['countryCode']);
        $this->assertEquals("505", $components['bankCode']);
        $this->assertEquals("000012345678951", $components['accountNumber']);

        // Saudi-Arabien
        $components = $this->splitComponentsOrFail("SA0380000000608010167519");
        $this->assertEquals("SA", $components['countryCode']);
        $this->assertEquals("80", $components['bankCode']);
        $this->assertEquals("000000608010167519", $components['accountNumber']);

        // Israel
        $components = $this->splitComponentsOrFail("IL620108000000099999999");
        $this->assertEquals("IL", $components['countryCode']);
        $this->assertEquals("010", $components['bankCode']);
        $this->assertEquals("800", $components['branchCode']);
        $this->assertEquals("0000099999999", $components['accountNumber']);
    }

    /**
     * extractIBAN() bricht beim ersten gueltigen Treffer ab und muss dabei
     * exakt das erste Element von extractIBANs() liefern.
     */
    public function test_extract_iban_matches_first_of_extract_ibans(): void {
        $texts = [
            '',
            'kein iban enthalten',
            'DE25100800000012345605',
            'x DE25100800000012345605 y DE89370400440532013000',
            'DE00000000000000000000 dann DE89370400440532013000',
            'DE89 3704 0044 0532 0130 00',
            'ABCD1234567890123 DE89370400440532013000',
            str_repeat('DE99000000000000000001 ', 20) . 'DE89370400440532013000',
            'FR7630006000011234567890189 DE89370400440532013000',
            'IBAN DE89 3704 0044 0532 0130 00 BIC COBADEFFXXX',
            'DE89370400440532013000 Konto',
            'DE89 3704 0044 0532 0130 001234',
        ];
        foreach ($texts as $text) {
            foreach ([[false, false], [true, false], [false, true], [true, true]] as [$strict, $spaceTolerant]) {
                $this->assertSame(
                    BankHelper::extractIBANs($text, $strict, $spaceTolerant)[0] ?? null,
                    BankHelper::extractIBAN($text, $strict, $spaceTolerant),
                    "Text '$text' (strict=" . var_export($strict, true) . ', spaceTolerant=' . var_export($spaceTolerant, true) . ')'
                );
            }
        }
        $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('ABCD1234567890123 DE89370400440532013000'));
        $this->assertNull(BankHelper::extractIBAN(null));
    }

    /** CH: der SIX-Bankenstamm wird zur Laufzeit geholt (nicht ausgeliefert). */
    private static function hatSchweizerBankenstamm(): bool {
        return is_readable(__DIR__ . '/../../data/bankmaster_V3.csv');
    }

    /** LU: das ABBL-Register ist nicht offen abrufbar, die Tabelle wird lokal erzeugt. */
    private static function hatLuxemburgerTabelle(): bool {
        return is_readable(__DIR__ . '/../../data/iban-bankcode-bic.local.csv');
    }

    public function test_bic_from_iban_for_countries_with_numeric_bank_code(): void {
        // AT und BE führen einen numerischen Bankcode in der IBAN; der BIC steckt
        // — anders als in den Niederlanden — nicht darin, sondern nur in der Liste der
        // jeweiligen Stelle (OeNB, NBB). Beide liegen bei.
        self::assertSame('TRWIBEB1', BankHelper::bicFromIBAN('BE16967023680187'), 'BE: Bankcode = Stellen 5-7');
        self::assertSame('RLNWATWWXXX', BankHelper::bicFromIBAN('AT263200000012345678'), 'AT: BLZ = Stellen 5-9');
    }

    public function test_bic_from_iban_for_switzerland(): void {
        if (!self::hatSchweizerBankenstamm()) {
            self::markTestSkipped('SIX-Bankenstamm fehlt (kein Netzabruf möglich).');
        }
        self::assertSame('KBBECH22XXX', BankHelper::bicFromIBAN('CH8930790000012345678'), 'CH: IID = Stellen 5-9');
    }

    public function test_bic_from_iban_strips_leading_zeros_of_bank_code(): void {
        if (!self::hatSchweizerBankenstamm()) {
            self::markTestSkipped('SIX-Bankenstamm fehlt (kein Netzabruf möglich).');
        }
        // Die IBAN füllt den Bankcode auf feste Breite auf ("CH32 3000 0…" -> IID 30000),
        // die Quellen führen ihn ohne Auffüllung.
        self::assertSame('POFICHBEXXX', BankHelper::bicFromIBAN('CH7430000000012345678'));
    }

    public function test_bic_from_iban_for_luxembourg(): void {
        if (!self::hatLuxemburgerTabelle()) {
            self::markTestSkipped('LU-Tabelle fehlt — bin/update-bankcodes.php --lu=<ABBL-Register.xlsx>.');
        }
        // LU: dreistelliger Bankcode, Zuordnung aus dem ABBL-Register.
        self::assertSame('BCEELULL', BankHelper::bicFromIBAN('LU280019400644750000'));
    }

    public function test_bic_from_iban_returns_null_for_country_without_table(): void {
        // Länder ohne Tabelle liefern weiterhin null statt einer geratenen Angabe.
        self::assertNull(BankHelper::bicFromIBAN('FR1420041010050500013M02606'));
    }

    public function test_bic_or_from_iban_keeps_a_given_bic_or_blz(): void {
        self::assertSame('COBADEFFXXX', BankHelper::bicOrFromIBAN('COBADEFFXXX', 'NL91ABNA0417164300'));
        self::assertSame('37040044', BankHelper::bicOrFromIBAN('37040044', 'NL91ABNA0417164300'));
    }

    public function test_bic_or_from_iban_derives_only_from_a_valid_iban(): void {
        self::assertSame('COBADEFFXXX', BankHelper::bicOrFromIBAN('', 'de89 3704 0044 0532 0130 00'));
        self::assertSame('ABNANL2AXXX', BankHelper::bicOrFromIBAN(null, 'NL91 ABNA 0417 1643 00'));
        self::assertSame('RLNWATWWXXX', BankHelper::bicOrFromIBAN(' ', 'AT263200000012345678'));
        self::assertNull(BankHelper::bicOrFromIBAN('', 'DE89370400440532013001'), 'Prüfsumme falsch');
        self::assertNull(BankHelper::bicOrFromIBAN('', 'DE85999999990001234567'), 'Bankleitzahl unbekannt');
        self::assertNull(BankHelper::bicOrFromIBAN('', 'DE00PSEUDO0000000000'), 'Pseudo-IBAN');
        self::assertNull(BankHelper::bicOrFromIBAN('', '0532013000'), 'Kontonummer statt IBAN');
        // Falsche Prüfziffer: bicFromIBAN() fände die Bank, die Regel leitet nichts her.
        self::assertSame('ABNANL2AXXX', BankHelper::bicFromIBAN('NL92ABNA0417164300'));
        self::assertNull(BankHelper::bicOrFromIBAN('', 'NL92ABNA0417164300'));
        self::assertNull(BankHelper::bicOrFromIBAN('', 'FR1420041010050500013M02606'));
        self::assertNull(BankHelper::bicOrFromIBAN('', ''));
        self::assertNull(BankHelper::bicOrFromIBAN(null, null));
    }

    /** Gruppierte IBAN mit Folgetext auf derselben Zeile (Befund workDiary 2026-10-20). */
    public function test_extract_iban_space_tolerant_stops_at_the_group_boundary(): void {
        foreach ([false, true] as $strict) {
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('IBAN DE89 3704 0044 0532 0130 00 BIC COBADEFFXXX', $strict, true));
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('DE89370400440532013000 Konto', $strict, true));
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('Bank: DE89 3704 0044 0532 0130 00 · BIC COBADEFFXXX', $strict, true));
            $this->assertSame(['DE89370400440532013000'], BankHelper::extractIBANs('IBAN DE89 3704 0044 0532 0130 00 BIC COBADEFFXXX', $strict, true));
        }
        $this->assertNull(BankHelper::extractIBAN('DE89 3704 0044 0532 0130 001234', true, true), 'Endet die Länderlänge mitten in einer Gruppe, ist es keine IBAN.');
    }

    /**
     * Mehrere IBANs im Fließtext: Folgetext in Großschreibung griff in die
     * nächste IBAN und verschluckte sie (Befund workDiary 2.17.1).
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function freeTextProvider(): array {
        return [
            'Großwort zwischen zwei IBANs' => [
                'Zahlung an DE89 3704 0044 0532 0130 00 UND DE02 1203 0000 0000 2020 51 BITTE PRÜFEN',
                ['DE89370400440532013000', 'DE02120300000000202051'],
            ],
            'drei IBANs, je mit Großwort dazwischen' => [
                'DE89 3704 0044 0532 0130 00 ODER DE02 1203 0000 0000 2020 51 ODER AT61 1904 3002 3457 3201',
                ['DE89370400440532013000', 'DE02120300000000202051', 'AT611904300234573201'],
            ],
            'BIC zwischen zwei IBANs' => [
                'IBAN: DE89 3704 0044 0532 0130 00 BIC COBADEFFXXX oder AT61 1904 3002 3457 3201 BIC BKAUATWW',
                ['DE89370400440532013000', 'AT611904300234573201'],
            ],
            'kleingeschrieben' => [
                'bitte an de89 3704 0044 0532 0130 00 und de02 1203 0000 0000 2020 51 überweisen',
                ['DE89370400440532013000', 'DE02120300000000202051'],
            ],
            'gemischte Schreibweise der IBANs' => [
                'DE89 3704 0044 0532 0130 00 / gb29 nwbk 6016 1331 9268 19 / De02 1203 0000 0000 2020 51',
                ['DE89370400440532013000', 'GB29NWBK60161331926819', 'DE02120300000000202051'],
            ],
            'Zeichenfolge vor der IBAN, die selbst wie ein IBAN-Anfang aussieht' => [
                'Ref AB12 DE02 1203 0000 0000 2020 51 danke',
                ['DE02120300000000202051'],
            ],
            'zusammenhängend und gruppiert gemischt' => [
                'Konto de89370400440532013000, Ersatz DE02 1203 0000 0000 2020 51.',
                ['DE89370400440532013000', 'DE02120300000000202051'],
            ],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('freeTextProvider')]
    public function test_extract_ibans_space_tolerant_finds_every_iban_in_free_text(string $text, array $expected): void {
        foreach ([false, true] as $strict) {
            $this->assertSame($expected, BankHelper::extractIBANs($text, $strict, true), 'strict=' . var_export($strict, true));
            $this->assertSame($expected[0], BankHelper::extractIBAN($text, $strict, true));
        }
    }

    public function test_extract_ibans_strict_skips_an_invalid_iban_without_hiding_the_next(): void {
        $text = 'DE00 3704 0044 0532 0130 00 UND DE02 1203 0000 0000 2020 51';

        $this->assertSame(['DE02120300000000202051'], BankHelper::extractIBANs($text, true, true));
        $this->assertSame(['DE00370400440532013000', 'DE02120300000000202051'], BankHelper::extractIBANs($text, false, true));
    }

    public function test_extract_ibans_finds_lowercase_without_spaces(): void {
        $this->assertSame(['DE89370400440532013000', 'DE02120300000000202051'], BankHelper::extractIBANs('de89370400440532013000 und DE02120300000000202051', true));
        $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('iban: de89370400440532013000', true));
    }

    public function test_a_glued_word_in_the_other_case_is_not_part_of_the_iban(): void {
        foreach ([false, true] as $spaceTolerant) {
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('DE89370400440532013000und', true, $spaceTolerant));
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('de89370400440532013000UND', true, $spaceTolerant));
            $this->assertSame('DE89370400440532013000', BankHelper::extractIBAN('DE89370400440532013000EURund', true, $spaceTolerant), 'Währung angeklebt, wie bisher');
            $this->assertNull(BankHelper::extractIBAN('DE89370400440532013000ABC', true, $spaceTolerant), 'gleiche Schreibweise angeklebt bleibt keine IBAN');
        }
    }

    /** Ein Zeilenumbruch am Ende bräche in zeilenorientierten Ausgaben (MT940, DATEV, CSV) den Satz um. */
    public function test_a_trailing_line_break_is_no_valid_bank_data(): void {
        $this->assertFalse(BankHelper::isBLZ("37040044\n"));
        $this->assertFalse(BankHelper::isKTO("0532013000\n"));
        $this->assertFalse(BankHelper::isBIC("COBADEFFXXX\n"));
        $this->assertFalse(BankHelper::hasBICFormat("COBADEFF\n"));
        $this->assertFalse(BankHelper::isIBANAnon("DEXX30020900532XXXX486\n"));
    }

    /** ISO 9362 kennt nur Großbuchstaben; {@see BankHelper::normalizeBIC()} schreibt sie groß. */
    public function test_a_lower_case_branch_code_is_no_bic(): void {
        $this->assertFalse(BankHelper::isBIC('COBADEFFxxx'));
        $this->assertTrue(BankHelper::isBIC((string) BankHelper::normalizeBIC('COBADEFFxxx')));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function incompleteAccounts(): array {
        return [
            'leere BLZ' => ['', '532013000', 'Ungültige BLZ'],
            'BLZ zu kurz' => ['3704004', '532013000', 'Ungültige BLZ'],
            'BLZ zu lang' => ['370400440', '532013000', 'Ungültige BLZ'],
            'leere Kontonummer' => ['37040044', '', 'Ungültige Kontonummer'],
            'Kontonummer ohne Ziffern' => ['37040044', 'unbekannt', 'Ungültige Kontonummer'],
            'Kontonummer zu lang' => ['37040044', '12345678901', 'Ungültige Kontonummer'],
        ];
    }

    /** Aufgefüllt entstünde aus unvollständigen Angaben eine prüfzifferngültige IBAN eines fremden Kontos. */
    #[DataProvider('incompleteAccounts')]
    public function test_generate_german_iban_rejects_incomplete_accounts(string $blz, string $kto, string $message): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        BankHelper::generateGermanIBAN($blz, $kto);
    }

    public function test_generate_german_iban_accepts_grouped_numbers(): void {
        $this->assertSame('DE89370400440532013000', BankHelper::generateGermanIBAN('370 400 44', '532 013 000'));
    }

    public function test_generated_ibans_pass_the_format_check(): void {
        $iban = BankHelper::generateIBAN('gb', 'nwbk60161331926819');
        $this->assertSame('GB29NWBK60161331926819', $iban);
        $this->assertTrue(BankHelper::isIBAN($iban));
    }
}
