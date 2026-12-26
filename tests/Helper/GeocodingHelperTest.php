<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GeocodingHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Geo\GeocodingHelper;
use Tests\Contracts\BaseTestCase;

/** Gegen einen lokalen Stellvertreter für Nominatim; keine Anfrage verlässt den Rechner. */
final class GeocodingHelperTest extends BaseTestCase {
    /** Hier nimmt nie jemand Verbindungen an. */
    private const NO_SERVER = 'http://127.0.0.1:1/reverse';

    private string $folder = '';

    /** @var list<resource> */
    private array $processes = [];

    protected function setUp(): void {
        parent::setUp();
        $this->folder = Folder::createTemp('geocache');
        GeocodingHelper::resetConfig();
        GeocodingHelper::clearCache();
    }

    protected function tearDown(): void {
        GeocodingHelper::resetConfig();
        GeocodingHelper::clearCache();
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        Folder::delete($this->folder, true);
        parent::tearDown();
    }

    /**
     * Startet einen Server, der die Antworten der Reihe nach je einmal ausliefert.
     *
     * @param list<string> $bodies
     */
    private function serve(array $bodies): string {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            foreach (array_slice($argv, 1) as $body) {
                $client = stream_socket_accept($server, 10);
                while (($line = fgets($client)) !== false && rtrim($line) !== '') {
                }
                fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                fclose($client);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-n', '-r', $script, '--', ...$bodies], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        return 'http://' . trim((string) fgets($pipes[1])) . '/reverse';
    }

    public function test_an_address_is_resolved_once_and_then_remembered(): void {
        GeocodingHelper::configure([
            'url' => $this->serve(['{"address":{"road":"Musterweg","house_number":"5","suburb":"Altstadt","town":"Musterstadt","country":"Deutschland"}}']),
            'rate_limit' => false,
        ]);

        $this->assertSame('Musterstadt', GeocodingHelper::reverseGeocode(48.123456, 11.654321));
        $this->assertSame('Musterweg 5, Altstadt, Musterstadt', GeocodingHelper::reverseGeocode(48.123456, 11.654321, false));
        $this->assertSame([3 => 'Musterstadt'], GeocodingHelper::batchReverseGeocode([3 => ['lat' => 48.123456, 'lng' => 11.654321]]));
    }

    /** Der Verlauf aufgelöster Koordinaten ist ein Bewegungsprofil; abgelegt wird er nur auf Wunsch. */
    public function test_without_a_cache_file_nothing_reaches_the_disk(): void {
        GeocodingHelper::configure(['url' => $this->serve(['{"address":{"city":"Musterstadt"}}']), 'rate_limit' => false]);
        $this->assertSame('Musterstadt', GeocodingHelper::reverseGeocode(12.34567, 76.54321));

        foreach (glob(sys_get_temp_dir() . '/*geocache*.json') ?: [] as $file) {
            $this->assertStringNotContainsString('12.34567,76.54321', File::read($file));
        }
    }

    public function test_the_cache_file_is_readable_for_the_owner_only(): void {
        $file = $this->folder . '/orte.json';
        GeocodingHelper::configure(['url' => $this->serve(['{"address":{"city":"Musterstadt","country":"Deutschland"}}']), 'rate_limit' => false, 'cache_file' => $file]);
        $this->assertSame('Musterstadt', GeocodingHelper::reverseGeocode(48.1, 11.5));

        $this->assertSame('{"48.1,11.5":{"city":"Musterstadt"}}', File::read($file));
        $this->assertSame(0600, fileperms($file) & 0777);

        GeocodingHelper::clearCache();
        $this->assertFileDoesNotExist($file);
    }

    public function test_a_cache_file_answers_without_a_request(): void {
        $file = $this->folder . '/orte.json';
        File::write($file, '{"48.1,11.5":{"village":"Musterdorf"}}');
        GeocodingHelper::configure(['url' => self::NO_SERVER, 'rate_limit' => false, 'cache_file' => $file]);

        $this->assertSame('Musterdorf', GeocodingHelper::reverseGeocode(48.1, 11.5));
    }

    public function test_unusable_cache_entries_are_skipped(): void {
        $file = $this->folder . '/orte.json';
        File::write($file, '{"48.1,11.5":"kein Feld","48.2,11.5":{"city":["a"]},"48.3,11.5":{"city":["a"],"county":"Musterkreis"}}');
        GeocodingHelper::configure(['url' => self::NO_SERVER, 'rate_limit' => false, 'cache_file' => $file]);

        $this->assertNull(GeocodingHelper::reverseGeocode(48.1, 11.5));
        $this->assertNull(GeocodingHelper::reverseGeocode(48.2, 11.5));
        $this->assertSame('Musterkreis', GeocodingHelper::reverseGeocode(48.3, 11.5));
    }

    public function test_a_broken_cache_file_is_ignored(): void {
        $file = $this->folder . '/orte.json';
        File::write($file, '{"48.1,11.5":');
        GeocodingHelper::configure(['url' => self::NO_SERVER, 'rate_limit' => false, 'cache_file' => $file]);

        $this->assertNull(GeocodingHelper::reverseGeocode(48.1, 11.5));
    }

    public function test_unusable_answers_give_no_place(): void {
        GeocodingHelper::configure([
            'url' => $this->serve(['{"error":"Unable to geocode"}', '{"address":"Musterstadt"}', 'kein JSON', '{"address":{"city":["a"],"town":"Musterstadt"}}', '{"address":{"country":"Deutschland"}}']),
            'rate_limit' => false,
        ]);

        $this->assertNull(GeocodingHelper::reverseGeocode(1.0, 1.0));
        $this->assertNull(GeocodingHelper::reverseGeocode(1.0, 2.0));
        $this->assertNull(GeocodingHelper::reverseGeocode(1.0, 3.0));
        $this->assertSame('Musterstadt', GeocodingHelper::reverseGeocode(1.0, 4.0));
        $this->assertSame('Musterstadt', GeocodingHelper::reverseGeocode(1.0, 4.0), 'auch aus dem Speicher');
        $this->assertSame('Unbekannt', GeocodingHelper::reverseGeocode(1.0, 5.0));
    }

    public function test_only_known_settings_are_taken_over(): void {
        GeocodingHelper::configure(['url' => self::NO_SERVER, 'rate_limit' => null, 'fremd' => 'x']);

        $this->assertSame(self::NO_SERVER, GeocodingHelper::getConfiguredUrl());
        $this->assertTrue(GeocodingHelper::isRateLimitEnabled());
        $this->assertFalse(GeocodingHelper::isAvailable());

        GeocodingHelper::resetConfig();
        $this->assertSame('https://nominatim.openstreetmap.org/reverse', GeocodingHelper::getConfiguredUrl());
    }
}
