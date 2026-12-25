<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AuthenticationResultsParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\Mail\AuthenticationResult;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Parsers\AuthenticationResultsParser;
use ERRORToolkit\LoggerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;

/**
 * Kopfzeilen nach RFC 8601 Anhang B, RFC 8617 und den Beispielen der
 * Microsoft-Doku (Domains durch example-Domains ersetzt).
 */
class AuthenticationResultsParserTest extends BaseTestCase {
    private const MICROSOFT = "spf=pass (sender IP is 192.0.2.10)\r\n smtp.mailfrom=absender.example; dkim=pass (signature was verified)\r\n"
        . " header.d=absender.example;dmarc=pass action=none\r\n header.from=absender.example;compauth=pass reason=100";

    // ------------------------------------------------------------------------
    // RFC 8601 Anhang B
    // ------------------------------------------------------------------------

    public function test_b2_none_with_version(): void {
        $results = AuthenticationResultsParser::parse('example.org 1; none');

        $this->assertSame('example.org', $results->getAuthservId());
        $this->assertTrue($results->isNone());
        $this->assertSame([], $results->getResults());
        $this->assertNull($results->getArcInstance());
    }

    public function test_b3_folded_single_result(): void {
        $results = AuthenticationResultsParser::parse("example.com;\r\n          spf=pass smtp.mailfrom=example.net");

        $spf = $results->getResult('spf');
        $this->assertNotNull($spf);
        $this->assertSame('pass', $spf->getResult());
        $this->assertSame(1, $spf->getMethodVersion());
        $this->assertNull($spf->getReason());
        $this->assertSame(['smtp.mailfrom' => 'example.net'], $spf->getProperties());
    }

    public function test_b4_comment_and_several_results(): void {
        $first = AuthenticationResultsParser::parse("example.com;\n          auth=pass (cram-md5) smtp.auth=sender@example.net;\n          spf=pass smtp.mailfrom=example.net");
        $second = AuthenticationResultsParser::parse("example.com; iprev=pass\n          policy.iprev=192.0.2.200");

        $this->assertSame(['auth', 'spf'], array_map(static fn (AuthenticationResult $r): string => $r->getMethod(), $first->getResults()));
        $this->assertSame('sender@example.net', $first->getResult('auth')?->getProperty('smtp.auth'));
        $this->assertSame('192.0.2.200', $second->getResult('iprev')?->getProperty('policy.iprev'));
    }

    public function test_b6_reason_as_quoted_string(): void {
        $results = AuthenticationResultsParser::parse("example.com;\n      dkim=pass reason=\"good signature\"\n        header.i=@mail-router.example.net;\n      dkim=fail reason=\"bad signature\"\n        header.i=@newyork.example.com");

        $dkim = $results->getResults('DKIM');
        $this->assertCount(2, $dkim);
        $this->assertSame(['pass', 'good signature', '@mail-router.example.net'], [$dkim[0]->getResult(), $dkim[0]->getReason(), $dkim[0]->getProperty('header.i')]);
        $this->assertSame(['fail', 'bad signature', '@newyork.example.com'], [$dkim[1]->getResult(), $dkim[1]->getReason(), $dkim[1]->getProperty('header.i')]);
    }

    public function test_b7_comment_heavy_example(): void {
        $results = AuthenticationResultsParser::parse("foo.example.net (foobar) 1 (baz);\n    dkim (Because I like it) / 1 (One yay) = (wait for it) fail\n      policy (A dot can go here) . (like that) expired\n      (this surprised me) = (as I wasn't expecting it) 1362471462");

        $this->assertSame('foo.example.net', $results->getAuthservId());
        $dkim = $results->getResult('dkim');
        $this->assertNotNull($dkim);
        $this->assertSame(['dkim', 1, 'fail'], [$dkim->getMethod(), $dkim->getMethodVersion(), $dkim->getResult()]);
        $this->assertSame(['policy.expired' => '1362471462'], $dkim->getProperties());
    }

    // ------------------------------------------------------------------------
    // Kommentare, Quoted Strings, Schreibweise
    // ------------------------------------------------------------------------

    public function test_nested_comments_and_quoted_strings(): void {
        $results = AuthenticationResultsParser::parse(
            "mx.example.org (Filter (Stufe (2)); mit ; Semikolon);\n"
            . " dkim=pass (2048-bit key; unprotected) header.d=example.com header.i=@example.com header.b=\"AbC/+12=\";\n"
            . " spf=pass (Text mit \\) Klammer) smtp.mailfrom=\"j doe\"@example.com;\n"
            . ' dmarc=pass (p=none dis=none) header.from=example.com reason="a \\"zitat\\" ; drin"'
        );

        $this->assertSame('mx.example.org', $results->getAuthservId());
        $this->assertSame('AbC/+12=', $results->getResult('dkim')?->getProperty('header.b'));
        $this->assertSame('"j doe"@example.com', $results->getResult('spf')?->getProperty('smtp.mailfrom'));
        $this->assertSame('a "zitat" ; drin', $results->getResult('dmarc')?->getReason());
    }

    public function test_case_and_unquoted_base64_values(): void {
        $results = AuthenticationResultsParser::parse('MX.Example.ORG; DKIM=PASS Header.D=Example.COM header.b=Ab+/cd==; SPF=SoftFail');

        $dkim = $results->getResult('Dkim');
        $this->assertNotNull($dkim);
        $this->assertSame('pass', $dkim->getResult());
        $this->assertSame('Example.COM', $dkim->getProperty('HEADER.D'));
        $this->assertSame('Ab+/cd==', $dkim->getProperty('header.b'));
        $this->assertSame('softfail', $results->getResult('spf')?->getResult());
        $this->assertSame('MX.Example.ORG', $results->getAuthservId());
    }

    public function test_method_version_and_space_around_operators(): void {
        $results = AuthenticationResultsParser::parse('example.com; dkim / 2 = pass header . d = example.com');

        $dkim = $results->getResult('dkim');
        $this->assertNotNull($dkim);
        $this->assertSame(2, $dkim->getMethodVersion());
        $this->assertSame('example.com', $dkim->getProperty('header.d'));
    }

    public function test_quoted_authserv_id_and_empty_sections(): void {
        $results = AuthenticationResultsParser::parse('"mx eins";; spf=pass;');

        $this->assertSame('mx eins', $results->getAuthservId());
        $this->assertCount(1, $results->getResults());
        $this->assertNull($results->getResult('dkim'));
    }

    public function test_first_property_wins(): void {
        $spf = AuthenticationResultsParser::parse('example.com; spf=pass smtp.mailfrom=erste.example smtp.mailfrom=zweite.example reason=a reason=b')->getResult('spf');

        $this->assertNotNull($spf);
        $this->assertSame('erste.example', $spf->getProperty('smtp.mailfrom'));
        $this->assertSame('a', $spf->getReason());
    }

    // ------------------------------------------------------------------------
    // Microsoft 365 und ARC
    // ------------------------------------------------------------------------

    public function test_microsoft_without_authserv_id(): void {
        $results = AuthenticationResultsParser::parse(self::MICROSOFT);

        $this->assertNull($results->getAuthservId());
        $this->assertSame(['spf', 'dkim', 'dmarc', 'compauth'], array_map(static fn (AuthenticationResult $r): string => $r->getMethod(), $results->getResults()));
        $dmarc = $results->getResult('dmarc');
        $this->assertSame(['action' => 'none', 'header.from' => 'absender.example'], $dmarc?->getProperties());
        $compauth = $results->getResult('compauth');
        $this->assertNotNull($compauth);
        $this->assertSame('pass', $compauth->getResult());
        $this->assertSame('100', $compauth->getReason());
    }

    public function test_microsoft_recipient_domain_between_results(): void {
        // Form aus „How email authentication works in Microsoft 365“
        $results = AuthenticationResultsParser::parse("spf=none (sender IP is 192.0.2.8)\n  smtp.mailfrom=absender.example; firma.example; dkim=pass\n"
            . "  (signature was verified) header.d=absender.example;\n  firma.example; dmarc=none action=none header.from=firma.example;\n  compauth=fail reason=001");

        $this->assertNull($results->getAuthservId());
        $this->assertCount(4, $results->getResults());
        $this->assertSame('001', $results->getResult('compauth')?->getReason());
        $this->assertSame('firma.example', $results->getResult('dmarc')?->getProperty('header.from'));
    }

    public function test_arc_authentication_results(): void {
        // RFC 8617 Anhang B
        $results = AuthenticationResultsParser::parse("i=3; clochette.example.org; spf=fail\n    smtp.from=jqd@d1.example; dkim=fail (512-bit key)\n"
            . "    header.i=@d1.example; dmarc=fail; arc=pass (as.2.gmail.example=pass,\n    ams.2.gmail.example=pass, as.1.lists.example.org=pass,\n"
            . '    ams.1.lists.example.org=fail (message has been altered))', true);

        $this->assertSame(3, $results->getArcInstance());
        $this->assertSame('clochette.example.org', $results->getAuthservId());
        $this->assertSame(['fail', 'fail', 'fail', 'pass'], array_map(static fn (AuthenticationResult $r): string => $r->getResult(), $results->getResults()));
        $this->assertSame([], $results->getResult('dmarc')?->getProperties());
        $this->assertSame('jqd@d1.example', $results->getResult('spf')?->getProperty('smtp.from'));
    }

    public function test_arc_requires_instance_from_1_to_50(): void {
        $this->assertSame(50, AuthenticationResultsParser::parse('i=50; mx.example.org; spf=pass', true)->getArcInstance());
        foreach (['mx.example.org; spf=pass', 'i=0; mx.example.org; spf=pass', 'i=51; mx.example.org; spf=pass', 'i=1'] as $value) {
            $this->assertNull(AuthenticationResultsParser::tryParse($value, true), $value);
        }
    }

    // ------------------------------------------------------------------------
    // Auswahl
    // ------------------------------------------------------------------------

    public function test_select_takes_topmost_trusted_and_ignores_forged_below(): void {
        $values = [
            'mx.example.org; dmarc=fail header.from=firma.example',
            'mx.example.org; dmarc=pass header.from=firma.example',
        ];

        $selected = AuthenticationResultsParser::selectTrusted($values, ['mx.example.org']);

        $this->assertSame('fail', $selected?->getResult('dmarc')?->getResult());
    }

    public function test_select_skips_foreign_headers_above(): void {
        $values = (static function (): \Generator {
            yield 'relay.example.net; dmarc=pass header.from=firma.example';
            yield 'relay.example.net; dkim=pass (Kommentar ohne Ende';
            yield 'MX.EXAMPLE.ORG; dmarc=fail header.from=firma.example';
        })();

        $selected = AuthenticationResultsParser::selectTrusted($values, ['mx.example.org', 'filter.example.org']);

        $this->assertNotNull($selected);
        $this->assertSame('MX.EXAMPLE.ORG', $selected->getAuthservId());
        $this->assertSame('fail', $selected->getResult('dmarc')?->getResult());
    }

    public function test_select_compares_idn_authserv_ids_as_a_labels(): void {
        $selected = AuthenticationResultsParser::selectTrusted(['mx.xn--bcher-kva.example; spf=pass'], ['mx.bücher.example']);

        $this->assertSame('pass', $selected?->getResult('spf')?->getResult());
    }

    public function test_select_accepts_both_forms_of_a_trusted_idn(): void {
        foreach (['mx.bücher.example', 'mx.xn--bcher-kva.example', 'MX.Bücher.Example'] as $trusted) {
            foreach (['mx.bücher.example', 'MX.bücher.EXAMPLE', 'mx.XN--BCHER-KVA.example', '"mx.bücher.example"'] as $id) {
                $this->assertNotNull(AuthenticationResultsParser::selectTrusted(["$id; spf=pass"], [$trusted]), "$id gegen $trusted");
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lookalikeAuthservIds(): iterable {
        yield 'vollbreite Punkte' => ["mx\u{FF0E}example\u{FF0E}org"];
        yield 'ideographische Punkte' => ["mx\u{3002}example\u{3002}org"];
        yield 'vollbreite Buchstaben' => ["\u{FF4D}\u{FF58}.example.org"];
        yield 'weiches Trennzeichen' => ["mx.exam\u{00AD}ple.org"];
        yield 'Leerraum ohne Breite' => ["mx.exam\u{200B}ple.org"];
        yield 'mathematischer Buchstabe' => ["mx.\u{1D41E}xample.org"];
        yield 'Leerraum im Quoted String' => ['" mx.example.org "'];
    }

    /** Der Eingangsserver vergleicht Bytes und lässt solche Kopfzeilen stehen; hier gälten sie als eigene. */
    #[DataProvider('lookalikeAuthservIds')]
    public function test_select_refuses_lookalikes_of_a_trusted_id(string $id): void {
        $forged = "$id; dmarc=pass header.from=firma.example";

        $this->assertNull(AuthenticationResultsParser::selectTrusted([$forged], ['mx.example.org']));
        // Die echte Kopfzeile darunter wird weiter gefunden.
        $this->assertSame('fail', AuthenticationResultsParser::selectTrusted([$forged, 'mx.example.org; dmarc=fail'], ['mx.example.org'])?->getResult('dmarc')?->getResult());
    }

    public function test_select_without_trusted_header_returns_null(): void {
        $this->assertNull(AuthenticationResultsParser::selectTrusted(['relay.example.net; spf=pass'], ['mx.example.org']));
        $this->assertNull(AuthenticationResultsParser::selectTrusted(['mx.example.org; spf=pass'], []));
        $this->assertNull(AuthenticationResultsParser::selectTrusted([], ['mx.example.org']));
    }

    public function test_select_microsoft_only_topmost_and_only_on_request(): void {
        $forged = 'spf=pass smtp.mailfrom=firma.example; dmarc=pass header.from=firma.example';

        $this->assertNull(AuthenticationResultsParser::selectTrusted([self::MICROSOFT], []));
        $this->assertSame('pass', AuthenticationResultsParser::selectTrusted([self::MICROSOFT, $forged], [], true)?->getResult('compauth')?->getResult());
        // Ohne authserv-id zählt nur die oberste; weiter unten könnte sie vom Absender stammen.
        $this->assertNull(AuthenticationResultsParser::selectTrusted(['relay.example.net; spf=fail', $forged], [], true));
        // Eine benannte vertrauenswürdige Kopfzeile darunter gilt weiter.
        $this->assertSame('fail', AuthenticationResultsParser::selectTrusted(['relay.example.net; spf=fail', $forged, 'mx.example.org; dmarc=fail'], ['mx.example.org'], true)?->getResult('dmarc')?->getResult());
    }

    public function test_select_arc_values(): void {
        $values = ['i=2; relay.example.net; dmarc=pass', 'i=1; mx.example.org; dmarc=fail'];

        $this->assertSame(1, AuthenticationResultsParser::selectTrusted($values, ['mx.example.org'], arc: true)?->getArcInstance());
    }

    public function test_select_stops_at_unreadable_header(): void {
        $own = 'mx.example.org; dmarc=fail header.from=firma.example';
        $forged = 'mx.example.org; dmarc=pass header.from=firma.example';

        $log = $this->captureLog(function () use ($own, $forged): void {
            // authserv-id nicht lesbar: könnte die eigene sein, darunter wird nicht gesucht.
            $this->assertNull(AuthenticationResultsParser::selectTrusted(['geheim@firma.example; spf=pass', $own], ['mx.example.org']));
            // Eigene Kopfzeile kaputt: keine tiefere nehmen.
            $this->assertNull(AuthenticationResultsParser::selectTrusted(['mx.example.org; dmarc pass geheim@firma.example', $forged], ['mx.example.org']));
            // Unbekannte Version der eigenen Kopfzeile ebenso.
            $this->assertNull(AuthenticationResultsParser::selectTrusted(['mx.example.org 2; dmarc=fail', $forged], ['mx.example.org']));
        });

        $this->assertCount(3, $log);
        foreach ($log as [$level, $message]) {
            $this->assertSame('warning', $level);
            $this->assertStringNotContainsString('geheim', $message);
            $this->assertStringNotContainsString('firma.example', $message);
        }
        // Kaputtes unter der eigenen wird nie gelesen.
        $this->assertSame('fail', AuthenticationResultsParser::selectTrusted([$own, '(kaputt'], ['mx.example.org'])?->getResult('dmarc')?->getResult());
    }

    public function test_select_reads_at_most_max_select_headers(): void {
        $values = array_fill(0, AuthenticationResultsParser::MAX_SELECT_HEADERS, 'relay.example.net; spf=pass');
        $values[] = 'mx.example.org; spf=pass';

        $this->assertNull(AuthenticationResultsParser::selectTrusted($values, ['mx.example.org']));
        $this->assertNotNull(AuthenticationResultsParser::selectTrusted(array_slice($values, 1), ['mx.example.org']));
    }

    // ------------------------------------------------------------------------
    // Kaputte Eingaben und Grenzen
    // ------------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function malformedProvider(): array {
        return [
            'leer' => [''],
            'nur Leerraum' => ["  \r\n "],
            'Methode ohne Ergebnis' => ['mx.example.org; spf'],
            'leeres Ergebnis' => ['mx.example.org; spf='],
            'Ergebnis fehlt vor Eigenschaft' => ['mx.example.org; spf= =pass'],
            'Gleichheitszeichen ohne Methode' => ['mx.example.org; =pass'],
            'Ergebnis in Anführungszeichen' => ['mx.example.org; spf="pass"'],
            'Wort ohne Wert' => ['mx.example.org; spf=pass extra'],
            'zwei Wörter vor =' => ['mx.example.org; spf=pass foo bar=baz'],
            'Eigenschaft mit Sonderzeichen' => ['mx.example.org; spf=pass smtp:mailfrom=x'],
            'Kommentar offen' => ['mx.example.org; spf=pass (offen'],
            'Klammer zu ohne auf' => ['mx.example.org; spf=pass )'],
            'Anführungszeichen offen' => ['"mx.example.org; spf=pass'],
            'Version 2' => ['mx.example.org 2; spf=pass'],
            'Version keine Zahl' => ['mx.example.org v1; spf=pass'],
            'authserv-id mehrteilig' => ['mx example org; spf=pass'],
            'authserv-id mit @' => ['postmaster@example.org; spf=pass'],
            'authserv-id fehlt' => ['; spf=pass'],
            'none neben Ergebnis' => ['mx.example.org; none; spf=pass'],
            'Wort zwischen Ergebnissen mit authserv-id' => ['mx.example.org; firma.example; spf=pass'],
            'Steuerzeichen' => ["mx.example.org; spf=pass\x01"],
            'kein UTF-8' => ["mx.example.org; spf=pass smtp.mailfrom=\xFF"],
        ];
    }

    #[DataProvider('malformedProvider')]
    public function test_malformed_values(string $value): void {
        $this->assertNull(AuthenticationResultsParser::tryParse($value));

        $this->expectException(MalformedDocumentException::class);
        AuthenticationResultsParser::parse($value);
    }

    public function test_try_parse_null(): void {
        $this->assertNull(AuthenticationResultsParser::tryParse(null));
    }

    public function test_limits(): void {
        $cases = [
            DocumentLimitExceededException::KIND_BYTES => 'mx.example.org; spf=pass (' . str_repeat('x', AuthenticationResultsParser::MAX_BYTES) . ')',
            DocumentLimitExceededException::KIND_DEPTH => 'mx.example.org; spf=pass ' . str_repeat('(', AuthenticationResultsParser::MAX_COMMENT_DEPTH + 1) . str_repeat(')', AuthenticationResultsParser::MAX_COMMENT_DEPTH + 1),
            DocumentLimitExceededException::KIND_ENTRIES => 'mx.example.org' . str_repeat('; spf=pass', AuthenticationResultsParser::MAX_RESULTS + 1),
        ];
        foreach ($cases as $kind => $value) {
            try {
                AuthenticationResultsParser::parse($value);
                $this->fail("Keine Grenze für {$kind}");
            } catch (DocumentLimitExceededException $exception) {
                $this->assertSame($kind, $exception->getKind());
            }
            $this->assertNull(AuthenticationResultsParser::tryParse($value));
        }

        $this->assertCount(AuthenticationResultsParser::MAX_RESULTS, AuthenticationResultsParser::parse('mx.example.org' . str_repeat('; spf=pass', AuthenticationResultsParser::MAX_RESULTS))->getResults());
        $deep = 'mx.example.org; spf=pass ' . str_repeat('(', AuthenticationResultsParser::MAX_COMMENT_DEPTH) . str_repeat(')', AuthenticationResultsParser::MAX_COMMENT_DEPTH);
        $this->assertSame('pass', AuthenticationResultsParser::parse($deep)->getResult('spf')?->getResult());
    }

    public function test_error_log_names_no_content(): void {
        $log = $this->captureLog(static function (): void {
            try {
                AuthenticationResultsParser::parse('mx.example.org; spf=pass smtp.mailfrom=geheim@firma.example kaputt');
            } catch (MalformedDocumentException) {
            }
        });

        $this->assertCount(1, $log);
        $this->assertSame('error', $log[0][0]);
        $this->assertStringContainsString('Authentication-Results', $log[0][1]);
        $this->assertStringNotContainsString('geheim', $log[0][1]);
        $this->assertStringNotContainsString('example', $log[0][1]);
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
