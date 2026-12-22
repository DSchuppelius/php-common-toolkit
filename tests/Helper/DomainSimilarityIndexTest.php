<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainSimilarityIndexTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Enums\DomainSimilarityReason as Reason;
use CommonToolkit\Helper\Data\DomainSimilarityIndex;
use CommonToolkit\ValueObjects\DomainSimilarity;
use ERRORToolkit\LoggerRegistry;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;

/**
 * Nur erfundene Namen und example-Domains; paypal nur als Beispiel aus UTS #39.
 */
class DomainSimilarityIndexTest extends BaseTestCase {
    private DomainSimilarityIndex $index;

    protected function setUp(): void {
        parent::setUp();
        $this->index = new DomainSimilarityIndex([
            'paypal.example', 'mustermann.example', 'werkstatt.example', 'logistik.example',
            'firmagmbh.de', 'Firma.DE', 'beispielfirma.example', 'abc.example',
        ]);
    }

    public function test_cyrillic_a_is_confusable_and_mixed_script(): void {
        foreach (["p\u{0430}ypal.example", 'xn--pypal-4ve.example'] as $domain) {
            $result = $this->index->check($domain);

            $this->assertTrue($result->isSimilar(), $domain);
            $this->assertSame('paypal.example', $result->getKnownDomain());
            $this->assertSame([Reason::Confusable, Reason::MixedScript], $result->getReasons());
            $this->assertSame(0, $result->getDistance());
            $this->assertSame('xn--pypal-4ve.example', $result->getDomain());
        }
    }

    public function test_ascii_lookalikes(): void {
        $cases = [
            'rnustermann.example' => 'mustermann.example',
            'vverkstatt.example' => 'werkstatt.example',
            'l0gistik.example' => 'logistik.example',
            '1ogistik.example' => 'logistik.example',
        ];
        foreach ($cases as $domain => $known) {
            $result = $this->index->check($domain);

            $this->assertSame($known, $result->getKnownDomain(), $domain);
            $this->assertSame([Reason::AsciiLookalike], $result->getReasons(), $domain);
            $this->assertSame(0, $result->getDistance(), $domain);
        }
    }

    public function test_hyphen_added_or_missing(): void {
        $added = $this->index->check('firma-gmbh.de');
        $this->assertSame('firmagmbh.de', $added->getKnownDomain());
        $this->assertSame([Reason::Hyphenation], $added->getReasons());
        $this->assertSame(1, $added->getDistance());

        $missing = (new DomainSimilarityIndex(['firma-gmbh.de']))->check('firmagmbh.de');
        $this->assertSame([Reason::Hyphenation], $missing->getReasons());

        $combined = $this->index->check('rnuster-mann.example');
        $this->assertSame([Reason::AsciiLookalike, Reason::Hyphenation], $combined->getReasons());
    }

    public function test_other_top_level_domain(): void {
        $result = $this->index->check('firma.com');

        $this->assertSame('Firma.DE', $result->getKnownDomain());
        $this->assertSame([Reason::OtherSuffix], $result->getReasons());
        $this->assertSame(0, $result->getDistance());
        $this->assertSame([Reason::Hyphenation, Reason::OtherSuffix], $this->index->check('firma-gmbh.co.uk')->getReasons());
    }

    public function test_known_domain_as_subdomain_of_foreign_one(): void {
        $result = $this->index->check('firma.de.example.net');

        $this->assertSame('Firma.DE', $result->getKnownDomain());
        $this->assertSame([Reason::EmbeddedDomain], $result->getReasons());
        $this->assertSame(0, $result->getDistance());
        $this->assertTrue($this->index->check('login.firma.de.konto-pruefung.example')->hasReason(Reason::EmbeddedDomain));
    }

    public function test_same_domain_is_not_similar(): void {
        foreach (['firma.de', 'FIRMA.DE.', 'mail.firma.de', 'PayPal.Example'] as $domain) {
            $result = $this->index->check($domain);

            $this->assertFalse($result->isSimilar(), $domain);
            $this->assertTrue($result->isKnown(), $domain);
            $this->assertNull($result->getKnownDomain());
            $this->assertNull($result->getDistance());
            $this->assertSame([], $this->index->matches($domain));
        }

        $idn = new DomainSimilarityIndex(['Bücher.example']);
        $this->assertTrue($idn->check('xn--bcher-kva.example')->isKnown());
    }

    public function test_tenants_of_a_shared_platform_are_separate_domains(): void {
        $index = new DomainSimilarityIndex(['musterfirma.onmicrosoft.com']);

        $this->assertTrue($index->check('mail.musterfirma.onmicrosoft.com')->isKnown());
        $this->assertFalse($index->check('fremdfirma.onmicrosoft.com')->isKnown(), 'Ein fremder Tenant ist nicht dieselbe Domain.');
        $this->assertTrue($index->check('musterflrma.onmicrosoft.com')->isSimilar(), 'Doppelgänger zwischen Tenants fallen auf.');
    }

    public function test_completely_different_name_is_not_similar(): void {
        $result = $this->index->check('gartenbau-meier.example');

        $this->assertFalse($result->isSimilar());
        $this->assertFalse($result->isKnown());
        $this->assertSame('gartenbau-meier.example', $result->getDomain());
        $this->assertSame([], $result->getReasons());
        $this->assertSame([], $this->index->matches('gartenbau-meier.example'));
    }

    public function test_edit_distance_depends_on_label_length(): void {
        $swapped = $this->index->check('beispeilfirma.example');
        $this->assertSame([Reason::EditDistance], $swapped->getReasons());
        $this->assertSame(1, $swapped->getDistance());

        // Zwei Zeichen fehlen: bei 13 Zeichen erlaubt
        $this->assertSame(2, $this->index->check('bespielfrma.example')->getDistance());
        // Fünf Zeichen erlauben eins, drei Zeichen keins
        $this->assertSame([Reason::EditDistance], $this->index->check('flrma.de')->getReasons());
        $this->assertFalse($this->index->check('abd.example')->isSimilar());
        $this->assertFalse($this->index->check('fxrxa.de')->isSimilar());

        $strict = new DomainSimilarityIndex(['firma.de'], maxDistance: 0);
        $this->assertFalse($strict->check('flrma.de')->isSimilar());
        $this->assertTrue($strict->check('firrna.de')->isSimilar());
    }

    public function test_matches_are_ordered_by_distance(): void {
        $index = new DomainSimilarityIndex(['firma.de', 'firma.com', 'firmen.example']);

        $matches = $index->matches('firma.net');
        $this->assertSame(['firma.com', 'firma.de'], array_map(static fn (DomainSimilarity $m): ?string => $m->getKnownDomain(), $matches));
        $this->assertSame('firma.com', $index->check('firma.net')->getKnownDomain());

        // Gleicher Abstand: gleiches Suffix vor fremdem
        $mixed = $index->matches('firme.de');
        $this->assertSame(['firma.de', 'firma.com', 'firmen.example'], array_map(static fn (DomainSimilarity $m): ?string => $m->getKnownDomain(), $mixed));
        $this->assertSame([Reason::EditDistance], $mixed[0]->getReasons());
        $this->assertSame([Reason::EditDistance, Reason::OtherSuffix], $mixed[1]->getReasons());
    }

    public function test_spellings_of_the_same_registrable_domain_count_once(): void {
        $index = new DomainSimilarityIndex(['mail.firma.de', 'Firma.de', 'firma.de']);

        $this->assertCount(1, $index);
        $matches = $index->matches('flrma.de');
        $this->assertCount(1, $matches);
        $this->assertSame('mail.firma.de', $matches[0]->getKnownDomain());
    }

    public function test_invalid_input(): void {
        $result = $this->index->check('kein domainname');

        $this->assertNull($result->getDomain());
        $this->assertFalse($result->isSimilar());
        $this->assertFalse($result->isKnown());
        $this->assertSame([], $this->index->matches('192.0.2.1'));
        $this->assertFalse($this->index->check('co.uk')->isSimilar());
    }

    public function test_invalid_known_domains_are_skipped_without_naming_them(): void {
        $log = $this->captureLog(function (): void {
            $index = new DomainSimilarityIndex(['geheim..example', 'firma.de', 'firma.de', 'co.uk']);
            $this->assertCount(1, $index);
        });

        $this->assertCount(1, $log);
        $this->assertSame('warning', $log[0][0]);
        $this->assertStringContainsString('2 bekannte Domains', $log[0][1]);
        $this->assertStringNotContainsString('geheim', $log[0][1]);
    }

    public function test_max_distance_must_be_between_0_and_2(): void {
        $this->expectException(InvalidArgumentException::class);
        new DomainSimilarityIndex(['firma.de'], maxDistance: 3);
    }

    /**
     * Sammelt die Log-Einträge während $action als [Stufe, Meldung].
     *
     * @return list<array{0: string, 1: string}>
     */
    private function captureLog(callable $action): array {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };

        LoggerRegistry::setLogger($logger);
        try {
            $action();
        } finally {
            LoggerRegistry::resetLogger();
        }

        return $logger->records;
    }
}
