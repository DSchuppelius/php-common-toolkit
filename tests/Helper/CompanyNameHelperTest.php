<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CompanyNameHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\CompanyNameHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/** Firmennamen; alle Namen sind erfunden. */
class CompanyNameHelperTest extends BaseTestCase {
    /** Stoppwörter, wie sie eine Anwendung für ihren Bestand mitgibt (Ort, Branche, Anrede). */
    private const APP_STOPWORDS = ['die', 'der', 'das', 'von', 'service', 'services', 'berlin', 'haus', 'herr', 'frau', 'fam', 'familie', 'dienstleistungen', 'dienstleistung', 'gruppe', 'group', 'company'];

    /** @return array<string, array{string, ?string, string}> */
    public static function legalForms(): array {
        return [
            'GmbH & Co. KG' => ['Ahornfeld GmbH & Co. KG', 'GmbH & Co. KG', 'Ahornfeld'],
            'GmbH und Co KG' => ['Ahornfeld GmbH und Co KG', 'GmbH & Co. KG', 'Ahornfeld'],
            'UG & Co. KG' => ['Muster UG (haftungsbeschr.) & Co. KG', 'UG (haftungsbeschränkt) & Co. KG', 'Muster'],
            'AG & Co. KGaA' => ['Muster AG & Co. KGaA', 'AG & Co. KGaA', 'Muster'],
            'UG (haftungsbeschränkt)' => ['Muster UG (haftungsbeschränkt)', 'UG (haftungsbeschränkt)', 'Muster'],
            'UG haftungsbeschraenkt' => ['Muster UG haftungsbeschraenkt', 'UG (haftungsbeschränkt)', 'Muster'],
            'UG' => ['Muster UG', 'UG', 'Muster'],
            'e. K.' => ['Erika Beispiel e. K.', 'e. K.', 'Erika Beispiel'],
            'e.Kfm.' => ['Erika Beispiel e.Kfm.', 'e. K.', 'Erika Beispiel'],
            'e.V.' => ['Jugendhilfe Beispiel e.V.', 'e. V.', 'Jugendhilfe Beispiel'],
            'eingetragener Verein' => ['Jugendhilfe Beispiel eingetragener Verein', 'e. V.', 'Jugendhilfe Beispiel'],
            'PartG mbB' => ['Ahorn Birke PartG mbB', 'PartG mbB', 'Ahorn Birke'],
            'Partnerschaftsgesellschaft mbB' => ['Ahorn und Birke Architekten Partnerschaftsgesellschaft mbB', 'PartG mbB', 'Ahorn und Birke Architekten'],
            'PartG' => ['Ahorn Birke PartG', 'PartG', 'Ahorn Birke'],
            'AG' => ['Muster AG', 'AG', 'Muster'],
            'Aktiengesellschaft' => ['Muster Aktiengesellschaft', 'AG', 'Muster'],
            'SE' => ['Muster SE', 'SE', 'Muster'],
            'KGaA' => ['Muster KGaA', 'KGaA', 'Muster'],
            'KG' => ['Muster KG', 'KG', 'Muster'],
            'OHG' => ['Muster OHG', 'OHG', 'Muster'],
            'GbR' => ['Muster GbR', 'GbR', 'Muster'],
            'eGbR' => ['Muster eGbR', 'eGbR', 'Muster'],
            'mbH' => ['Gesellschaft für Datenverarbeitung mbH', 'mbH', 'Gesellschaft für Datenverarbeitung'],
            'gGmbH' => ['Jugendhilfe Beispiel gGmbH', 'gGmbH', 'Jugendhilfe Beispiel'],
            'GmbH ausgeschrieben' => ['Beispiel Gesellschaft mit beschränkter Haftung', 'GmbH', 'Beispiel'],
            'GmbH AT Ges.m.b.H.' => ['Beispiel Ges.m.b.H.', 'GmbH', 'Beispiel'],
            'GmbH AT GesmbH' => ['Beispiel GesmbH', 'GmbH', 'Beispiel'],
            'GmbH AT Ges. m. b. H.' => ['Beispiel Ges. m. b. H.', 'GmbH', 'Beispiel'],
            'GmbH G.m.b.H.' => ['Beispiel G.m.b.H.', 'GmbH', 'Beispiel'],
            'OG AT' => ['Beispiel OG', 'OG', 'Beispiel'],
            'e.U. AT' => ['Beispiel e.U.', 'e. U.', 'Beispiel'],
            'Sàrl CH' => ['Beispiel Sàrl', 'S.à r.l.', 'Beispiel'],
            'S.à r.l.' => ['Beispiel S.à r.l.', 'S.à r.l.', 'Beispiel'],
            'SA CH' => ['Beispiel SA', 'S.A.', 'Beispiel'],
            'Ltd.' => ['Beispiel Ltd.', 'Ltd.', 'Beispiel'],
            'Limited' => ['Beispiel Limited', 'Ltd.', 'Beispiel'],
            'Inc.' => ['Beispiel Inc.', 'Inc.', 'Beispiel'],
            'LLC' => ['Beispiel LLC', 'LLC', 'Beispiel'],
            'B.V.' => ['Beispiel Werkzeug B.V.', 'B.V.', 'Beispiel Werkzeug'],
            'eG' => ['Volksbank Musterstadt eG', 'eG', 'Volksbank Musterstadt'],
            'Bindestrich' => ['Muster-Verwaltungs-GmbH', 'GmbH', 'Muster-Verwaltungs'],
            'Zusatz nach Komma' => ['Beispiel AG, Zweigniederlassung Musterstadt', 'AG', 'Beispiel, Zweigniederlassung Musterstadt'],
            'Zusatz in Klammern' => ['Muster GmbH (Zweigniederlassung Musterstadt)', 'GmbH', 'Muster (Zweigniederlassung Musterstadt)'],
            '& Co. bleibt Teil der Firma' => ['Müller & Co. KG', 'KG', 'Müller & Co.'],
            'ohne Rechtsform' => ['Fliesen Wendler', null, 'Fliesen Wendler'],
        ];
    }

    #[DataProvider('legalForms')]
    public function test_legal_form_as_word_sequence(string $name, ?string $form, string $stripped): void {
        $this->assertSame($form, CompanyNameHelper::legalForm($name));
        $this->assertSame($stripped, CompanyNameHelper::stripLegalForm($name));
    }

    public function test_short_forms_only_at_the_end_and_no_single_letter_list(): void {
        $this->assertNull(CompanyNameHelper::legalForm('SE Consulting'));
        $this->assertSame(['se', 'consulting'], CompanyNameHelper::coreTokens('SE Consulting'));
        $this->assertNull(CompanyNameHelper::legalForm('AG Logistik Musterstadt'));
        $this->assertNull(CompanyNameHelper::legalForm('E. K. Kranbau'));
        $this->assertSame(['e', 'k', 'kranbau'], CompanyNameHelper::coreTokens('E. K. Kranbau'));
        $this->assertNull(CompanyNameHelper::legalForm('Muster EG'));
        $this->assertSame('e. V.', CompanyNameHelper::legalForm('Sportverein Beispiel E.V.'));
    }

    public function test_normalize_is_a_plain_comparison_key(): void {
        $this->assertSame('mueller soehne gmbh', CompanyNameHelper::normalize('Müller & Söhne GmbH'));
        $this->assertSame('cafe beispiel', CompanyNameHelper::normalize('Café  Beispiel'));
        $this->assertSame('strasse 1', CompanyNameHelper::normalize(' Straße 1 '));
    }

    public function test_core_tokens_drop_legal_form_fillers_and_extra_stopwords(): void {
        $this->assertSame(['ahornfeld'], CompanyNameHelper::coreTokens('Ahornfeld GmbH & Co. KG'));
        $this->assertSame(['berg', 'tal', 'elektroinstallationen'], CompanyNameHelper::coreTokens('Berg&Tal Elektroinstallationen GmbH'));
        $this->assertSame(['berg', 'tal'], CompanyNameHelper::coreTokens('Berg und Tal'));
        $this->assertSame(['party', 'wiesel'], CompanyNameHelper::coreTokens('Party-Service-Wiesel GmbH', ['Service']));
        $this->assertSame(['mueller'], CompanyNameHelper::coreTokens('Müller & Co. KG'));
        $this->assertSame([], CompanyNameHelper::coreTokens('GmbH'));
    }

    /**
     * Dieselben Fälle wie der Namensvergleich der Anwendung (Marktplatz-Abgleich),
     * mit erfundenen Namen.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function pairs(): array {
        return [
            'Rechtsform zählt nicht' => ['Ahornfeld GmbH & Co. KG', 'Ahornfeld', true],
            'Reihenfolge zählt nicht' => ['Fliesen Wendler', 'Wendler Fliesen', true],
            'Ampersand wie und' => ['Berg&Tal Elektroinstallationen GmbH', 'Berg und Tal', true],
            'Vereinszusatz' => ['Jugendhilfe', 'Jugendhilfe e.V.', true],
            'Nachname im langen Namen' => ['Frank Ahorn und Stefan Birke Architekten Partnerschaftsgesellschaft mbB', 'Ahorn', true],
            'Bindestriche' => ['Party Service Wiesel GmbH', 'Party-Service-Wiesel GmbH', true],
            'andere Firma gleiche Branche' => ['QRT Versorgungstechnik GmbH', 'Quellbach Versorgungstechnik', false],
            'nur kurzes Kürzel' => ['HGS Berlin GmbH', 'HGS Gebäude-Service GmbH', false],
            'fremd' => ['Falkner Marking Systems', 'LASERWERK Musterstadt/Falkner M.S.', false],
            'nur Füllwörter' => ['Service GmbH', 'Haus Service', false],
        ];
    }

    #[DataProvider('pairs')]
    public function test_same_company_like_the_marketplace_matcher(string $a, string $b, bool $expected): void {
        $this->assertSame($expected, CompanyNameHelper::sameCompany($a, $b, 4, self::APP_STOPWORDS));
        $this->assertSame($expected, CompanyNameHelper::sameCompany($b, $a, 4, self::APP_STOPWORDS), 'symmetrisch');
    }

    /** Fälle der Rechnungsprüfung: Absender und eigene Organisation. */
    public function test_same_company_like_the_invoice_check(): void {
        $this->assertTrue(CompanyNameHelper::sameCompany('Musterfirma GmbH', 'Musterfirma'));
        $this->assertTrue(CompanyNameHelper::sameCompany('Musterfirma GmbH', 'MUSTERFIRMA G.m.b.H.'));
        $this->assertFalse(CompanyNameHelper::sameCompany('Beispiel Bürotechnik GmbH', 'Musterfirma GmbH'));
        $this->assertFalse(CompanyNameHelper::sameCompany('Andere Handels GmbH', 'Musterfirma GmbH'));
        $this->assertFalse(CompanyNameHelper::sameCompany('Beispiel Werkzeug B.V.', 'Musterfirma GmbH'));
        $this->assertTrue(CompanyNameHelper::sameCompany('ABC Bau', 'ABC Bau GmbH', 3), 'kürzere Mindestlänge');
        $this->assertFalse(CompanyNameHelper::sameCompany('ABC Bau', 'ABC Bau GmbH'));
    }

    public function test_tokens_match_on_prepared_tokens(): void {
        $company = CompanyNameHelper::coreTokens('Berg&Tal Elektroinstallationen GmbH');

        $this->assertTrue(CompanyNameHelper::tokensMatch($company, CompanyNameHelper::coreTokens('Berg und Tal')));
        $this->assertFalse(CompanyNameHelper::tokensMatch($company, []));
    }

    /**
     * @return array<string, array{string, string, list<string|null>, bool}>
     */
    public static function mentions(): array {
        return [
            'Kernwörter ohne Rechtsform' => ['Muster GmbH', 'Lizenzen für Muster', [], true],
            'zusammengeschrieben als ein Wort' => ['Beispiel 24 GmbH', 'Beispiel24 Lizenzen', [], true],
            'zusammengeschrieben als Wortfolge' => ['Hof 24 GmbH', 'M365 Hof 24', [], true],
            'kein Teilwort' => ['Muster GmbH', 'Lizenzen für Mustermann', [], false],
            'kein Teilwort im Rückfall' => ['Hof 24 GmbH', 'Hof24Lizenzen', [], false],
            'Alias als Wort' => ['Steuerbüro Zahlenwerk', 'M365 STBK', ['STBK'], true],
            'kurzer Alias entfällt' => ['Steuerbüro Zahlenwerk', 'M365 STB', ['STB'], false],
            'Alias null entfällt' => ['Steuerbüro Zahlenwerk', 'M365', [null], false],
            'alle Kernwörter nötig' => ['Berg&Tal Elektroinstallationen GmbH', 'Lizenzen Berg und Tal', [], false],
            'Reihenfolge egal' => ['Fliesen Wendler', 'Wendler Fliesen Lizenzen', [], true],
            'nur kurze Kernwörter' => ['HGS Berlin GmbH', 'Lizenzen HGS', [], false],
            'Umlaute und Rechtsform im Text' => ['Ökotherm Service GmbH', 'Rechnung an Ökotherm Service GmbH', [], true],
        ];
    }

    /** @param list<string|null> $aliases */
    #[DataProvider('mentions')]
    public function test_mentioned_in(string $name, string $text, array $aliases, bool $expected): void {
        $this->assertSame($expected, CompanyNameHelper::mentionedIn($name, $text, $aliases, self::APP_STOPWORDS));
    }

    public function test_mentioned_in_invoice_text(): void {
        $this->assertTrue(CompanyNameHelper::mentionedIn('Musterfirma GmbH', 'Lieferung an Musterfirma'));
        $this->assertFalse(CompanyNameHelper::mentionedIn('Musterfirma GmbH', 'Lieferung an Musterfirmen'));
        $this->assertTrue(CompanyNameHelper::mentionedIn('Muster GmbH', 'Rechnung MusterGmbH'), 'mit Rechtsform zusammengeschrieben');
    }
}
