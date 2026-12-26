<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : WebLinkHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\WebLinkHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class WebLinkHelperTest extends BaseTestCase {
    #[DataProvider('validUrlProvider')]
    public function test_is_url_with_valid_urls(string $url): void {
        $this->assertTrue(WebLinkHelper::isUrl($url));
    }

    #[DataProvider('invalidUrlProvider')]
    public function test_is_url_with_invalid_urls(?string $url): void {
        $this->assertFalse(WebLinkHelper::isUrl($url));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validUrlProvider(): array {
        return [
            'https url' => ['https://example.com'],
            'http url' => ['http://example.com'],
            'ftp url' => ['ftp://ftp.example.com'],
            'url with path' => ['https://example.com/path/to/file'],
            'url with query' => ['https://example.com?param=value'],
            'url with fragment' => ['https://example.com#section'],
            'url with port' => ['https://example.com:8080'],
            'url with all parts' => ['https://user:pass@example.com:8080/path?query=value#fragment'],
            'localhost' => ['http://localhost'],
            'ip address' => ['http://192.168.1.1'],
        ];
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function invalidUrlProvider(): array {
        return [
            'null' => [null],
            'empty string' => [''],
            'plain text' => ['not a url'],
            'missing scheme' => ['example.com'],
            'missing host' => ['https://'],
            'javascript scheme' => ['javascript:alert(1)'],
        ];
    }

    public function test_is_http_url(): void {
        $this->assertTrue(WebLinkHelper::isHttpUrl('https://example.com'));
        $this->assertTrue(WebLinkHelper::isHttpUrl('http://example.com'));
        $this->assertFalse(WebLinkHelper::isHttpUrl('ftp://ftp.example.com'));
        $this->assertFalse(WebLinkHelper::isHttpUrl(null));
        $this->assertTrue(WebLinkHelper::isHttpUrl('HTTPS://example.com'));
        $this->assertFalse(WebLinkHelper::isHttpUrl('javascript:alert(1)'));
        $this->assertFalse(WebLinkHelper::isHttpUrl('javascript://example.com/%0Aalert(1)'));
    }

    public function test_is_secure(): void {
        $this->assertTrue(WebLinkHelper::isSecure('https://example.com'));
        $this->assertFalse(WebLinkHelper::isSecure('http://example.com'));
        $this->assertFalse(WebLinkHelper::isSecure('ftp://ftp.example.com'));
        $this->assertTrue(WebLinkHelper::isSecure('HTTPS://example.com'));
    }

    public function test_validate_url(): void {
        $this->assertTrue(WebLinkHelper::validateUrl('https://example.com'));
        $this->assertTrue(WebLinkHelper::validateUrl('http://example.com'));

        // Mit eingeschränkten Schemas
        $this->assertTrue(WebLinkHelper::validateUrl('https://example.com', false, ['https']));
        $this->assertFalse(WebLinkHelper::validateUrl('http://example.com', false, ['https']));
    }

    public function test_normalize(): void {
        // Standard-Port entfernen
        $this->assertEquals(
            'https://example.com/',
            WebLinkHelper::normalize('https://example.com:443/')
        );

        $this->assertEquals(
            'http://example.com/',
            WebLinkHelper::normalize('http://example.com:80/')
        );

        // Nicht-Standard-Port beibehalten
        $this->assertEquals(
            'https://example.com:8080/',
            WebLinkHelper::normalize('https://example.com:8080/')
        );

        // Host zu Kleinbuchstaben
        $this->assertEquals(
            'https://example.com/Path',
            WebLinkHelper::normalize('https://EXAMPLE.COM/Path')
        );

        // Query-Parameter sortieren
        $this->assertEquals(
            'https://example.com/path?a=1&b=2',
            WebLinkHelper::normalize('https://example.com/path?b=2&a=1')
        );

        // Ungültige URL
        $this->assertNull(WebLinkHelper::normalize('not a url'));
    }

    public function test_get_scheme(): void {
        $this->assertEquals('https', WebLinkHelper::getScheme('https://example.com'));
        $this->assertEquals('http', WebLinkHelper::getScheme('http://example.com'));
        $this->assertEquals('ftp', WebLinkHelper::getScheme('ftp://ftp.example.com'));
        $this->assertNull(WebLinkHelper::getScheme(null));
    }

    public function test_get_host(): void {
        $this->assertEquals('example.com', WebLinkHelper::getHost('https://example.com/path'));
        $this->assertEquals('sub.example.com', WebLinkHelper::getHost('https://sub.example.com'));
        $this->assertEquals('192.168.1.1', WebLinkHelper::getHost('http://192.168.1.1:8080'));
        $this->assertNull(WebLinkHelper::getHost(null));
    }

    public function test_get_domain(): void {
        $this->assertEquals('example.com', WebLinkHelper::getDomain('https://example.com'));
        $this->assertEquals('example.com', WebLinkHelper::getDomain('https://www.example.com'));
        $this->assertEquals('example.com', WebLinkHelper::getDomain('https://sub.domain.example.com'));
        $this->assertEquals('example.co.uk', WebLinkHelper::getDomain('https://www.example.co.uk'));
        $this->assertEquals('192.168.1.1', WebLinkHelper::getDomain('http://192.168.1.1'));
    }

    public function test_get_subdomain(): void {
        $this->assertNull(WebLinkHelper::getSubdomain('https://example.com'));
        $this->assertEquals('www', WebLinkHelper::getSubdomain('https://www.example.com'));
        $this->assertEquals('sub.domain', WebLinkHelper::getSubdomain('https://sub.domain.example.com'));
    }

    public function test_get_port(): void {
        $this->assertNull(WebLinkHelper::getPort('https://example.com'));
        $this->assertEquals(8080, WebLinkHelper::getPort('https://example.com:8080'));
        $this->assertEquals(443, WebLinkHelper::getPort('https://example.com:443'));
    }

    public function test_get_path(): void {
        $this->assertEquals('/path/to/file', WebLinkHelper::getPath('https://example.com/path/to/file'));
        $this->assertEquals('/path', WebLinkHelper::getPath('https://example.com/path?query=value'));
        $this->assertNull(WebLinkHelper::getPath('https://example.com'));
    }

    public function test_get_query_string(): void {
        $this->assertEquals('param=value', WebLinkHelper::getQueryString('https://example.com?param=value'));
        $this->assertEquals('a=1&b=2', WebLinkHelper::getQueryString('https://example.com?a=1&b=2'));
        $this->assertNull(WebLinkHelper::getQueryString('https://example.com'));
    }

    public function test_get_query_params(): void {
        $this->assertEquals(
            ['param' => 'value'],
            WebLinkHelper::getQueryParams('https://example.com?param=value')
        );
        $this->assertEquals(
            ['a' => '1', 'b' => '2'],
            WebLinkHelper::getQueryParams('https://example.com?a=1&b=2')
        );
        $this->assertEquals([], WebLinkHelper::getQueryParams('https://example.com'));
    }

    public function test_get_query_param(): void {
        $url = 'https://example.com?a=1&b=2&c=3';
        $this->assertEquals('1', WebLinkHelper::getQueryParam($url, 'a'));
        $this->assertEquals('2', WebLinkHelper::getQueryParam($url, 'b'));
        $this->assertNull(WebLinkHelper::getQueryParam($url, 'nonexistent'));
    }

    public function test_get_fragment(): void {
        $this->assertEquals('section', WebLinkHelper::getFragment('https://example.com#section'));
        $this->assertEquals('top', WebLinkHelper::getFragment('https://example.com/path?q=v#top'));
        $this->assertNull(WebLinkHelper::getFragment('https://example.com'));
    }

    public function test_add_query_params(): void {
        // Parameter hinzufügen
        $this->assertEquals(
            'https://example.com?new=param',
            WebLinkHelper::addQueryParams('https://example.com', ['new' => 'param'])
        );

        // Parameter ersetzen
        $this->assertEquals(
            'https://example.com?existing=new',
            WebLinkHelper::addQueryParams('https://example.com?existing=old', ['existing' => 'new'])
        );

        // Fragment beibehalten
        $result = WebLinkHelper::addQueryParams('https://example.com#section', ['param' => 'value']);
        if ($result === null) {
            self::fail('addQueryParams sollte eine URL liefern');
        }
        $this->assertStringContainsString('param=value', $result);
        $this->assertStringContainsString('#section', $result);
    }

    public function test_remove_query_params(): void {
        $this->assertEquals(
            'https://example.com?b=2',
            WebLinkHelper::removeQueryParams('https://example.com?a=1&b=2', ['a'])
        );

        $this->assertEquals(
            'https://example.com',
            WebLinkHelper::removeQueryParams('https://example.com?a=1', ['a'])
        );
    }

    public function test_resolve_relative(): void {
        $baseUrl = 'https://example.com/path/to/page.html';

        // Absoluter Pfad
        $this->assertEquals(
            'https://example.com/other/path',
            WebLinkHelper::resolveRelative($baseUrl, '/other/path')
        );

        // Relativer Pfad
        $this->assertEquals(
            'https://example.com/path/to/file.html',
            WebLinkHelper::resolveRelative($baseUrl, 'file.html')
        );

        // Mit .. navigieren
        $this->assertEquals(
            'https://example.com/path/other.html',
            WebLinkHelper::resolveRelative($baseUrl, '../other.html')
        );

        // Absolute URL bleibt unverändert
        $this->assertEquals(
            'https://other.com/path',
            WebLinkHelper::resolveRelative($baseUrl, 'https://other.com/path')
        );
    }

    public function test_extract_urls(): void {
        $text = 'Besuche https://example.com und http://test.org für mehr Info.';
        $urls = WebLinkHelper::extractUrls($text);

        $this->assertCount(2, $urls);
        $this->assertContains('https://example.com', $urls);
        $this->assertContains('http://test.org', $urls);

        // Duplikate entfernen
        $textWithDupes = 'https://example.com und https://example.com nochmal';
        $this->assertCount(1, WebLinkHelper::extractUrls($textWithDupes, true));
        $this->assertCount(2, WebLinkHelper::extractUrls($textWithDupes, false));
    }

    public function test_belongs_to_domain(): void {
        $this->assertTrue(WebLinkHelper::belongsToDomain('https://example.com', 'example.com'));
        $this->assertTrue(WebLinkHelper::belongsToDomain('https://www.example.com', 'example.com'));
        $this->assertTrue(WebLinkHelper::belongsToDomain('https://sub.example.com', 'example.com'));

        // Ohne Subdomains
        $this->assertFalse(WebLinkHelper::belongsToDomain('https://sub.example.com', 'example.com', false));
        $this->assertTrue(WebLinkHelper::belongsToDomain('https://example.com', 'example.com', false));

        // Andere Domain
        $this->assertFalse(WebLinkHelper::belongsToDomain('https://other.com', 'example.com'));
    }

    public function test_slugify(): void {
        $this->assertEquals('hello-world', WebLinkHelper::slugify('Hello World'));
        $this->assertEquals('das-ist-ein-test', WebLinkHelper::slugify('Das ist ein Test!'));
        $this->assertEquals('deutsche-umlaute-aeoeuess', WebLinkHelper::slugify('Deutsche Umlaute: äöüß'));
        $this->assertEquals('hello_world', WebLinkHelper::slugify('Hello World', '_'));
    }

    public function test_get_file_extension(): void {
        $this->assertEquals('html', WebLinkHelper::getFileExtension('https://example.com/page.html'));
        $this->assertEquals('pdf', WebLinkHelper::getFileExtension('https://example.com/doc.PDF'));
        $this->assertEquals('jpg', WebLinkHelper::getFileExtension('https://example.com/image.jpg?size=large'));
        $this->assertNull(WebLinkHelper::getFileExtension('https://example.com/noextension'));
        $this->assertNull(WebLinkHelper::getFileExtension('https://example.com/'));
    }

    public function test_get_filename(): void {
        $this->assertEquals('document.pdf', WebLinkHelper::getFilename('https://example.com/path/document.pdf'));
        $this->assertEquals('document', WebLinkHelper::getFilename('https://example.com/path/document.pdf', false));
        $this->assertEquals('file.tar.gz', WebLinkHelper::getFilename('https://example.com/file.tar.gz'));
        $this->assertEquals('file.tar', WebLinkHelper::getFilename('https://example.com/file.tar.gz', false));
    }

    public function test_encode(): void {
        $url = 'https://example.com/path with spaces/file name.html';
        $encoded = WebLinkHelper::encode($url);
        if ($encoded === null) {
            self::fail('encode sollte eine URL liefern');
        }
        $this->assertStringContainsString('path%20with%20spaces', $encoded);
        $this->assertStringContainsString('file%20name.html', $encoded);
    }

    public function test_decode(): void {
        $encoded = 'https://example.com/path%20with%20spaces/file%20name.html';
        $decoded = WebLinkHelper::decode($encoded);
        $this->assertEquals('https://example.com/path with spaces/file name.html', $decoded);
    }

    public function test_is_online_with_invalid_url(): void {
        $this->assertFalse(WebLinkHelper::isOnline(null));
        $this->assertFalse(WebLinkHelper::isOnline(''));
        $this->assertFalse(WebLinkHelper::isOnline('not a url'));
    }

    public function test_is_online_with_dns_only_check(): void {
        // google.com sollte immer DNS-Einträge haben
        $this->assertTrue(WebLinkHelper::isOnline('https://google.com', 3, false));

        // Nicht existierende Domain
        $this->assertFalse(WebLinkHelper::isOnline('https://this-domain-does-not-exist-12345.com', 3, false));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function blockedTargets(): array {
        return [
            'Loopback' => ['http://127.0.0.1/', []],
            'Provider-Netz' => ['http://100.64.0.1/', []],
            'NAT64 auf Metadatendienst' => ['http://[64:ff9b::a9fe:a9fe]/', []],
            'Loopback IPv6' => ['http://[::1]:8080/', []],
            'Name auf privates Netz' => ['http://intern.example/', ['10.0.0.1']],
            'AAAA auf internes Netz' => ['http://gemischt.example/', ['93.184.216.34', 'fd00::1']],
            'A auf internes Netz' => ['http://gemischt.example/', ['192.168.0.1', '2606:4700:4700::1111']],
            'nur AAAA, link-local' => ['http://sechs.example/', ['fe80::1']],
            'nicht auflösbar' => ['http://fehlt.example/', []],
        ];
    }

    /** @param list<string> $addresses */
    #[DataProvider('blockedTargets')]
    public function test_targets_that_are_not_global_are_not_contacted(string $url, array $addresses): void {
        WebLinkHelperProbe::reset($addresses);

        $this->assertFalse(WebLinkHelperProbe::isReachable($url));
        $this->assertFalse(WebLinkHelperProbe::isOnline($url));
        $this->assertFalse(WebLinkHelperProbe::isOnline($url, 3, false));
        $this->assertSame([], WebLinkHelperProbe::$contacted);
    }

    public function test_requests_go_to_the_checked_address(): void {
        WebLinkHelperProbe::reset(['93.184.216.34', '2606:4700:4700::1111']);

        $this->assertTrue(WebLinkHelperProbe::isReachable('https://www.example.org/pfad'));
        $this->assertTrue(WebLinkHelperProbe::isOnline('https://www.example.org/pfad'));
        $this->assertTrue(WebLinkHelperProbe::isOnline('http://www.example.org:8080/'));
        $this->assertSame(['93.184.216.34', '93.184.216.34:443', '93.184.216.34:8080'], WebLinkHelperProbe::$contacted);
        $this->assertSame(3, WebLinkHelperProbe::$lookups, 'nach der Prüfung wird der Name nicht noch einmal aufgelöst');
    }

    public function test_the_next_address_is_tried_when_one_does_not_answer(): void {
        WebLinkHelperProbe::reset(['93.184.216.34', '2606:4700:4700::1111'], ['93.184.216.34']);

        $this->assertTrue(WebLinkHelperProbe::isReachable('http://www.example.org/'));
        $this->assertTrue(WebLinkHelperProbe::isOnline('http://www.example.org/'));
        $this->assertSame(['93.184.216.34', '2606:4700:4700::1111', '93.184.216.34:80', '2606:4700:4700::1111:80'], WebLinkHelperProbe::$contacted);
    }

    public function test_an_address_in_the_url_needs_no_lookup(): void {
        WebLinkHelperProbe::reset([]);

        $this->assertTrue(WebLinkHelperProbe::isReachable('http://[2606:4700:4700::1111]/'));
        $this->assertTrue(WebLinkHelperProbe::isOnline('http://93.184.216.34/'));
        $this->assertSame(['2606:4700:4700::1111', '93.184.216.34:80'], WebLinkHelperProbe::$contacted);
        $this->assertSame(0, WebLinkHelperProbe::$lookups);
    }

    /** Der Server sieht den Namen aus der URL, obwohl die Verbindung zur Adresse geht. */
    public function test_the_request_keeps_the_name_of_the_url(): void {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            $client = stream_socket_accept($server, 10);
            while (($line = fgets($client)) !== false && rtrim($line) !== '') {
                echo $line;
            }
            fwrite($client, "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:1/\r\nContent-Length: 0\r\n\r\n");
            PHP;
        $process = proc_open([PHP_BINARY, '-n', '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        $port = (int) substr((string) strrchr((string) fgets($pipes[1]), ':'), 1);
        $status = WebLinkHelperProbe::askServer("http://nutzer:geheim@www.example.org:$port/pfad?x=1#anker", '127.0.0.1');
        $request = (string) stream_get_contents($pipes[1]);
        array_map(fclose(...), $pipes);
        proc_close($process);

        $this->assertSame(302, $status);
        $this->assertStringContainsString("HEAD /pfad?x=1 HTTP/1.1\r\n", $request);
        $this->assertStringContainsString("Host: www.example.org:$port\r\n", $request);
        $this->assertStringContainsString('Authorization: Basic ' . base64_encode('nutzer:geheim'), $request);
    }

    public function test_has_valid_dns(): void {
        // Bekannte Domains
        $this->assertTrue(WebLinkHelper::hasValidDns('google.com'));
        $this->assertTrue(WebLinkHelper::hasValidDns('github.com'));

        // IP-Adressen
        $this->assertTrue(WebLinkHelper::hasValidDns('8.8.8.8'));
        $this->assertTrue(WebLinkHelper::hasValidDns('127.0.0.1'));

        // Nicht existierende Domain
        $this->assertFalse(WebLinkHelper::hasValidDns('this-domain-does-not-exist-12345.com'));
    }

    public function test_is_absolute_iri(): void {
        foreach (['http://adlnet.gov/expapi/verbs/completed', 'urn:uuid:9fe4b3f2-6b1e-4c2a-8f1d-2a3b4c5d6e7f', 'tag:example.org,2026:kurs', 'mailto:a@example.org', 'https://example.org/kurs/übung'] as $iri) {
            $this->assertTrue(\CommonToolkit\Helper\Data\WebLinkHelper::isAbsoluteIri($iri), $iri);
        }
        foreach ([null, '', 'kurs/übung', '/relativ', 'http://example.org/mit leerzeichen', '1http://x', 'http:', "http://x\n"] as $iri) {
            $this->assertFalse(\CommonToolkit\Helper\Data\WebLinkHelper::isAbsoluteIri($iri), var_export($iri, true));
        }
    }

    public function test_origin(): void {
        $this->assertSame('https://work.example.org', \CommonToolkit\Helper\Data\WebLinkHelper::origin('https://work.example.org/pfad?x=1#y'));
        $this->assertSame('http://localhost:8080', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://localhost:8080/'));
        $this->assertSame('http://[::1]:8000', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://[::1]:8000/a'));

        foreach ([null, '', 'work.example.org', 'ftp://example.org', "https://x;script-src 'unsafe-inline';y", 'https://ex ample.org', 'javascript:alert(1)'] as $url) {
            $this->assertNull(\CommonToolkit\Helper\Data\WebLinkHelper::origin($url), var_export($url, true));
        }

        $this->assertSame('ftp://example.org', \CommonToolkit\Helper\Data\WebLinkHelper::origin('ftp://example.org/datei', ['ftp']));
    }

    public function test_origin_lowercases_scheme_and_host(): void {
        $this->assertSame('https://work.example.org', \CommonToolkit\Helper\Data\WebLinkHelper::origin('HTTPS://Work.EXAMPLE.org/Pfad/Bleibt'));
        $this->assertSame('http://localhost:8080', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://LocalHost:8080'));
        $this->assertSame('http://192.168.0.1:81', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://192.168.0.1:81/'));
        $this->assertSame('http://[fe80::1]', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://[FE80::1]/'));
        $this->assertSame('https://[2001:db8::abcd]:8443', \CommonToolkit\Helper\Data\WebLinkHelper::origin('https://[2001:DB8::ABCD]:8443/x'));
        $this->assertSame('http://[::ffff:192.0.2.1]', \CommonToolkit\Helper\Data\WebLinkHelper::origin('http://[::FFFF:192.0.2.1]'));
        $this->assertNull(\CommonToolkit\Helper\Data\WebLinkHelper::origin('https://Exämple.org/'));
    }

    public function test_added_parameters_stand_before_the_fragment(): void {
        $this->assertSame('https://x.de/p?t=1#frag', WebLinkHelper::addQueryParams('https://x.de/p#frag', ['t' => 1]));
        $this->assertSame('https://x.de/p?a=1&t=1#f?x=2', WebLinkHelper::addQueryParams('https://x.de/p?a=1#f?x=2', ['t' => 1]));
    }

    /** Umbenannte oder zusammengefasste Parameter brächen signierte Adressen. */
    public function test_untouched_parameters_stay_literally(): void {
        $url = 'https://x.de/p?sig.v=1&id=1&id=2&a+b=3&leer&c=%C3%A4';

        $this->assertSame($url . '&t=1', WebLinkHelper::addQueryParams($url, ['t' => 1]));
        $this->assertSame($url, WebLinkHelper::addQueryParams($url, []));
        $this->assertSame($url, WebLinkHelper::addQueryParams($url, ['neu' => null]));
        $this->assertSame($url . '#f', WebLinkHelper::removeQueryParams($url . '#f', ['unbekannt', 'i']));
        $this->assertSame('https://x.de/p?id=1&id=2&leer&c=%C3%A4', WebLinkHelper::removeQueryParams($url, ['sig.v', 'a b']));
    }

    public function test_replaced_parameters_keep_their_position(): void {
        $url = 'https://x.de/p?a=1&id=1&id=2&f[x]=1&f%5By%5D=2&z=9';

        $this->assertSame('https://x.de/p?a=1&id=3&f[x]=1&f%5By%5D=2&z=9', WebLinkHelper::addQueryParams($url, ['id' => 3]));
        $this->assertSame('https://x.de/p?a=1&id=1&id=2&f=neu&z=9', WebLinkHelper::addQueryParams($url, ['f' => 'neu']));
        $this->assertSame('https://x.de/p?a=1&f[x]=1&f%5By%5D=2&z=9', WebLinkHelper::addQueryParams($url, ['id' => null]));
        $this->assertSame($url . '&b=%C3%A4+%26', WebLinkHelper::addQueryParams($url, ['a' => 5, 'b' => 'ä &'], false));
        $this->assertSame('https://x.de/p?a=1&id=1&id=2&z=9', WebLinkHelper::removeQueryParams($url, ['f']));
    }

    public function test_normalize_sorts_without_changing_parameters(): void {
        $this->assertSame('https://x.de/p?a=2&a=3&b.c=1', WebLinkHelper::normalize('https://x.de/p/?b.c=1&a=2&a=3'));
        $this->assertSame('https://x.de/p?a=3&a=2&z=%20#Teil', WebLinkHelper::normalize('HTTPS://X.de/p?z=%20&a=3&a=2#Teil'));
    }

    public function test_normalize_keeps_addresses_without_host(): void {
        $this->assertSame('mailto:Info@example.org?subject=Hallo', WebLinkHelper::normalize('mailto:Info@example.org?subject=Hallo'));
    }

    public function test_the_scheme_is_compared_without_case(): void {
        $this->assertTrue(WebLinkHelper::validateUrl('HTTPS://example.com/'));
        $this->assertTrue(WebLinkHelper::validateUrl('https://example.com/', false, ['HTTPS']));
        $this->assertFalse(WebLinkHelper::validateUrl('HTTP://example.com/', false, ['https']));
    }

    /**
     * Beispiele aus RFC 3986, Abschnitt 5.4.
     *
     * @return array<string, array{string, string}>
     */
    public static function references(): array {
        return [
            'g' => ['g', 'http://a/b/c/g'],
            './g' => ['./g', 'http://a/b/c/g'],
            'g/' => ['g/', 'http://a/b/c/g/'],
            '/g' => ['/g', 'http://a/g'],
            '//g' => ['//g', 'http://g'],
            '?y' => ['?y', 'http://a/b/c/d;p?y'],
            'g?y' => ['g?y', 'http://a/b/c/g?y'],
            '#s' => ['#s', 'http://a/b/c/d;p?q#s'],
            'g#s' => ['g#s', 'http://a/b/c/g#s'],
            'g?y#s' => ['g?y#s', 'http://a/b/c/g?y#s'],
            ';x' => [';x', 'http://a/b/c/;x'],
            'leer' => ['', 'http://a/b/c/d;p?q'],
            '.' => ['.', 'http://a/b/c/'],
            './' => ['./', 'http://a/b/c/'],
            '..' => ['..', 'http://a/b/'],
            '../g' => ['../g', 'http://a/b/g'],
            '../..' => ['../..', 'http://a/'],
            '../../g' => ['../../g', 'http://a/g'],
            '../../../g' => ['../../../g', 'http://a/g'],
            '/./g' => ['/./g', 'http://a/g'],
            '/../g' => ['/../g', 'http://a/g'],
            'g.' => ['g.', 'http://a/b/c/g.'],
            '..g' => ['..g', 'http://a/b/c/..g'],
            './g/.' => ['./g/.', 'http://a/b/c/g/'],
            'g/../h' => ['g/../h', 'http://a/b/c/h'],
            'g;x=1/../y' => ['g;x=1/../y', 'http://a/b/c/y'],
            'g?y/../x' => ['g?y/../x', 'http://a/b/c/g?y/../x'],
            'g#s/../x' => ['g#s/../x', 'http://a/b/c/g#s/../x'],
        ];
    }

    #[DataProvider('references')]
    public function test_references_are_resolved_as_in_the_rfc(string $reference, string $expected): void {
        $this->assertSame($expected, WebLinkHelper::resolveRelative('http://a/b/c/d;p?q', $reference));
    }

    public function test_resolving_keeps_the_authority_of_the_base(): void {
        $this->assertSame('https://nutzer:geheim@x.de:8443/a/c', WebLinkHelper::resolveRelative('https://nutzer:geheim@x.de:8443/a/b?x=1#f', 'c'));
        $this->assertSame('https://x.de/a/b/c', WebLinkHelper::resolveRelative('https://x.de/a/b/', 'c'));
        $this->assertSame('https://x.de/c', WebLinkHelper::resolveRelative('https://x.de', 'c'));
    }

    /** `filter_var()` lehnt Umlaute ab, eine Weiterleitung mit solchem Ziel ist trotzdem kein Pfad. */
    public function test_a_reference_with_scheme_and_host_is_no_path(): void {
        $this->assertSame('https://müller.example/x', WebLinkHelper::resolveRelative('https://x.de/a', 'https://müller.example/x'));
    }

    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function domains(): array {
        return [
            'gv.at' => ['https://a.b.gv.at/', 'b.gv.at', 'a'],
            'co.at' => ['https://www.firma.co.at/', 'firma.co.at', 'www'],
            'com.pl' => ['https://shop.firma.com.pl/', 'firma.com.pl', 'shop'],
            'Großschreibung bleibt' => ['https://WWW.Example.COM/', 'Example.COM', 'WWW'],
            'Umlautdomain' => ['https://www.müller.de/', 'müller.de', 'www'],
            'Unterstrich in der Subdomain' => ['https://mein_dienst.example.com/', 'example.com', 'mein_dienst'],
            'abschließender Punkt' => ['https://www.example.com./', 'example.com', 'www'],
            'ohne Endung' => ['http://localhost:8080/', 'localhost', null],
            'öffentliches Suffix' => ['https://co.uk/', 'co.uk', null],
            'IPv6' => ['http://[::1]/', '[::1]', null],
        ];
    }

    #[DataProvider('domains')]
    public function test_the_domain_follows_the_public_suffix_list(string $url, string $domain, ?string $subdomain): void {
        $this->assertSame($domain, WebLinkHelper::getDomain($url));
        $this->assertSame($subdomain, WebLinkHelper::getSubdomain($url));
    }

    public function test_extracted_urls_keep_their_own_parenthesis(): void {
        $text = 'Siehe https://de.wikipedia.org/wiki/Foo_(Bar), (auch https://example.com/a) und (https://example.com/b_(c)).';

        $this->assertSame(
            ['https://de.wikipedia.org/wiki/Foo_(Bar)', 'https://example.com/a', 'https://example.com/b_(c)'],
            WebLinkHelper::extractUrls($text),
        );
    }

    public function test_encode_keeps_what_is_already_encoded(): void {
        $this->assertSame('https://x.de/a%20b/c%20d', WebLinkHelper::encode('https://x.de/a%20b/c d'));
        $this->assertSame('https://u%40v:p%20w@x.de/100%25/%C3%A4?q=1#t%20u', WebLinkHelper::encode('https://u%40v:p w@x.de/100%/ä?q=1#t%20u'));

        $encoded = (string) WebLinkHelper::encode('https://x.de/a b/50% auf ä');
        $this->assertSame($encoded, WebLinkHelper::encode($encoded));
    }

    public function test_encode_keeps_addresses_without_host(): void {
        $this->assertSame('mailto:a@b.de', WebLinkHelper::encode('mailto:a@b.de'));
        $this->assertSame('mailto:a@b.de?subject=Hallo', WebLinkHelper::encode('mailto:a@b.de?subject=Hallo'));
        $this->assertSame('tel:+4930123456', WebLinkHelper::encode('tel:+4930123456'));
        $this->assertSame('/a%20b/c', WebLinkHelper::encode('/a b/c'));
    }
}

/** Löst jeden Namen in eine feste Liste auf und hält fest, wohin verbunden würde. */
class WebLinkHelperProbe extends WebLinkHelper {
    /** @var list<string> */
    public static array $contacted = [];

    public static int $lookups = 0;

    /** @var list<string> */
    private static array $addresses = [];

    /** @var list<string> */
    private static array $silent = [];

    /**
     * @param list<string> $addresses
     * @param list<string> $silent Adressen, die nicht antworten.
     */
    public static function reset(array $addresses, array $silent = []): void {
        self::$addresses = $addresses;
        self::$silent = $silent;
        self::$contacted = [];
        self::$lookups = 0;
    }

    public static function askServer(string $url, string $ip): ?int {
        return parent::requestStatus($url, $ip, 5.0);
    }

    protected static function resolveHost(string $host): array {
        self::$lookups++;

        return self::$addresses;
    }

    protected static function requestStatus(string $url, string $ip, float $timeout): ?int {
        self::$contacted[] = $ip;

        return in_array($ip, self::$silent, true) ? null : 200;
    }

    protected static function canConnect(string $ip, int $port, float $timeout): bool {
        self::$contacted[] = "$ip:$port";

        return !in_array($ip, self::$silent, true);
    }
}
