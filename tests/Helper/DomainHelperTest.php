<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\DomainHelper;
use InvalidArgumentException;
use Spoofchecker;
use Tests\Contracts\BaseTestCase;

class DomainHelperTest extends BaseTestCase {
    public function test_normalize_and_punycode_both_ways(): void {
        $this->assertSame('xn--bcher-kva.example', DomainHelper::normalize(' Bücher.Example. '));
        $this->assertSame('xn--bcher-kva.example', DomainHelper::normalize('XN--BCHER-KVA.example'));
        $this->assertSame('bücher.example', DomainHelper::toUnicode('xn--bcher-kva.example'));
        $this->assertSame('bücher.example', DomainHelper::toUnicode('BÜCHER.example'));
        $this->assertSame('example.com', DomainHelper::normalize('EXAMPLE.com.'));
        // Nicht-transitional: ß bleibt ß, wie bei DENIC und in aktuellen Browsern.
        $this->assertSame('xn--strae-oqa.example', DomainHelper::normalize('straße.example'));
        // UTS #46 bildet Vollbreite und den ideografischen Punkt ab.
        $this->assertSame('firma.example', DomainHelper::normalize('ＦＩＲＭＡ。example'));
    }

    public function test_invalid_domains(): void {
        $invalid = [
            '', '.', '.example', 'a..example', 'example..', '192.0.2.1', 'ex ample.example', 'firma_x.example',
            '-firma.example', 'firma-.example', 'xn--a.example', str_repeat('a', 64) . '.example',
            "\xFF.example", str_repeat('a.', DomainHelper::MAX_INPUT_BYTES) . 'example',
        ];
        foreach ($invalid as $domain) {
            $this->assertNull(DomainHelper::normalize($domain), bin2hex($domain));
            $this->assertNull(DomainHelper::toUnicode($domain));
            $this->assertNull(DomainHelper::registrableDomain($domain));
            $this->assertNull(DomainHelper::publicSuffix($domain));
        }
    }

    public function test_public_suffix_and_registrable_domain(): void {
        $cases = [
            // Domain => [Suffix, registrierbare Domain]
            'firma.de' => ['de', 'firma.de'],
            'Shop.Firma.co.uk' => ['co.uk', 'firma.co.uk'],
            'co.uk' => ['co.uk', null],
            'firma.example' => ['example', 'firma.example'],
            'firma.de.example.net' => ['net', 'example.net'],
            // Platzhalter *.ck mit Ausnahme !www.ck
            'a.b.www.ck' => ['ck', 'www.ck'],
            'firma.beliebig.ck' => ['beliebig.ck', 'firma.beliebig.ck'],
            // Platzhalter *.kawasaki.jp mit Ausnahme !city.kawasaki.jp
            'x.y.kawasaki.jp' => ['y.kawasaki.jp', 'x.y.kawasaki.jp'],
            'www.city.kawasaki.jp' => ['kawasaki.jp', 'city.kawasaki.jp'],
            // Regel in Unicode
            'firma.公司.cn' => ['xn--55qx5d.cn', 'firma.xn--55qx5d.cn'],
            'localhost' => ['localhost', null],
            // Gemeinsame Plattformdomains: der Tenant ist registrierbar
            'firma.onmicrosoft.com' => ['onmicrosoft.com', 'firma.onmicrosoft.com'],
            'firma.mail.onmicrosoft.com' => ['mail.onmicrosoft.com', 'firma.mail.onmicrosoft.com'],
            'onmicrosoft.com' => ['onmicrosoft.com', null],
            'firma.sharepoint.com' => ['sharepoint.com', 'firma.sharepoint.com'],
            'support.firma.zendesk.com' => ['zendesk.com', 'firma.zendesk.com'],
            'firma.atlassian.net' => ['atlassian.net', 'firma.atlassian.net'],
        ];
        foreach ($cases as $domain => [$suffix, $registrable]) {
            $this->assertSame($suffix, DomainHelper::publicSuffix($domain), $domain);
            $this->assertSame($registrable, DomainHelper::registrableDomain($domain), $domain);
        }
    }

    public function test_skeleton_follows_uts39(): void {
        // Kyrillisches а (U+0430) in paypal – das Beispiel aus UTS #39
        $this->assertSame(DomainHelper::skeleton('paypal'), DomainHelper::skeleton("p\u{0430}ypal"));
        $this->assertSame(DomainHelper::skeleton('microsoft'), DomainHelper::skeleton('rnicrosoft'));
        $this->assertSame('l', DomainHelper::skeleton('1'));
        // Groß-/Kleinschreibung bleibt: 0 => O
        $this->assertSame('O', DomainHelper::skeleton('0'));
        // Default_Ignorable_Code_Point (Zero Width Joiner) fällt weg.
        $this->assertSame(DomainHelper::skeleton('firma'), DomainHelper::skeleton("fir\u{200D}ma"));
        $this->assertNotSame(DomainHelper::skeleton('müller'), DomainHelper::skeleton('muller'));
    }

    public function test_skeleton_agrees_with_icu_are_confusable(): void {
        $checker = new Spoofchecker;
        $pairs = [
            ['paypal', "p\u{0430}ypal"], ['rnicrosoft', 'microsoft'], ['examp1e', 'example'], ['g00gle', 'google'],
            ['vvidget', 'widget'], ["fir\u{200D}ma", 'firma'], ["\u{0455}\u{0441}\u{043E}\u{0440}\u{0435}", 'scope'],
            ['müller', 'muller'], ['firma', 'flrma'], ['beispiel', 'beispiel'],
        ];
        foreach ($pairs as [$a, $b]) {
            $this->assertSame($checker->areConfusable($a, $b), DomainHelper::skeleton($a) === DomainHelper::skeleton($b), "{$a} / {$b}");
        }
    }

    public function test_skeleton_rejects_invalid_utf8(): void {
        $this->expectException(InvalidArgumentException::class);
        DomainHelper::skeleton("\xFF");
    }

    public function test_mixed_script_per_label(): void {
        $this->assertTrue(DomainHelper::isMixedScript("p\u{0430}ypal.example"));
        $this->assertTrue(DomainHelper::isMixedScript('xn--pypal-4ve.example'));
        $this->assertTrue(DomainHelper::isMixedScript("firma-\u{0440}\u{0443}.example"));
        $this->assertFalse(DomainHelper::isMixedScript("\u{043F}\u{0440}\u{0438}\u{043C}\u{0435}\u{0440}.example"));
        $this->assertFalse(DomainHelper::isMixedScript('bücher.example'));
        $this->assertFalse(DomainHelper::isMixedScript('日本語ドメイン.example'));
        $this->assertFalse(DomainHelper::isMixedScript('firma-gmbh.example'));
        $this->assertFalse(DomainHelper::isMixedScript('a..b'));
    }
}
