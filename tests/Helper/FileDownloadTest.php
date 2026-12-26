<?php
/*
 * Created on   : Sat Jun 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileDownloadTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\LoggerRegistry;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;

/**
 * Tests für File::download().
 *
 * Diese Tests laufen vollständig offline: statt echter Netzwerkaufrufe wird der
 * 'http'-Stream-Wrapper temporär durch einen In-Memory-Wrapper ersetzt. Dadurch
 * geht KEIN echter Socket auf (funktioniert auch unter voller Netzwerk-Isolation).
 */
class FileDownloadTest extends BaseTestCase {
    private string $tmpDir;

    protected function setUp(): void {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/file-download-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void {
        // Wrapper sicher zurücksetzen, falls ein Test ihn nicht selbst restauriert hat.
        @stream_wrapper_restore('http');

        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
    }

    /**
     * @return list<string>
     */
    private function listDir(): array {
        $entries = scandir($this->tmpDir) ?: [];
        return array_values(array_filter($entries, fn ($e) => $e !== '.' && $e !== '..'));
    }

    public function test_successful_download_writes_destination(): void {
        InMemoryHttpStreamWrapper::$payload = "Zeile A\nZeile B\n";
        InMemoryHttpStreamWrapper::$failAfter = null;

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            $destination = $this->tmpDir . '/result.txt';
            $bytes = File::download('http://example.test/data', $destination);
        } finally {
            stream_wrapper_restore('http');
        }

        $this->assertSame(strlen("Zeile A\nZeile B\n"), $bytes, 'Rückgabe muss Byte-Anzahl sein');
        $this->assertFileExists($destination);
        $this->assertSame("Zeile A\nZeile B\n", file_get_contents($destination));

        // Keine Temp-Reste nach Erfolg.
        $this->assertSame(['result.txt'], $this->listDir(), 'Es darf nur die Zieldatei verbleiben, keine .tmp-Datei');
    }

    public function test_successful_download_replaces_existing_destination(): void {
        $destination = $this->tmpDir . '/result.txt';
        file_put_contents($destination, 'ALTER INHALT');

        InMemoryHttpStreamWrapper::$payload = "NEUER INHALT";
        InMemoryHttpStreamWrapper::$failAfter = null;

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            $bytes = File::download('http://example.test/data', $destination);
        } finally {
            stream_wrapper_restore('http');
        }

        $this->assertSame(strlen('NEUER INHALT'), $bytes);
        $this->assertSame('NEUER INHALT', file_get_contents($destination));
        $this->assertSame(['result.txt'], $this->listDir(), 'Keine Temp-Reste nach Erfolg');
    }

    /**
     * KERN-REGRESSIONSTEST: Eine bereits vorhandene, gültige Zieldatei muss bei einem
     * abbrechenden Download UNVERÄNDERT bleiben und es dürfen keine .tmp-Reste übrig sein.
     */
    public function test_aborted_download_leaves_existing_destination_untouched(): void {
        $destination = $this->tmpDir . '/result.txt';
        $original = "GUELTIGER BESTAND\nzeile2\n";
        file_put_contents($destination, $original);

        // Quelle öffnet erfolgreich, bricht aber nach einem Chunk mit einem Lesefehler ab.
        InMemoryHttpStreamWrapper::$payload = str_repeat('X', 100000);
        InMemoryHttpStreamWrapper::$failAfter = 1; // nach dem 1. read schlägt der nächste fehl

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            $result = File::download('http://example.test/broken', $destination);
        } finally {
            stream_wrapper_restore('http');
        }

        $this->assertFalse($result, 'Abbrechender Download muss false liefern');
        $this->assertFileExists($destination, 'Zieldatei muss weiterhin existieren');
        $this->assertSame($original, file_get_contents($destination), 'Bestehende Zieldatei muss UNVERÄNDERT bleiben');
        $this->assertSame(['result.txt'], $this->listDir(), 'Keine .tmp-Reste im Verzeichnis');
    }

    public function test_unreachable_source_leaves_existing_destination_untouched(): void {
        $destination = $this->tmpDir . '/result.txt';
        $original = "GUELTIGER BESTAND";
        file_put_contents($destination, $original);

        // Quelle lässt sich gar nicht erst öffnen.
        InMemoryHttpStreamWrapper::$payload = '';
        InMemoryHttpStreamWrapper::$failOpen = true;

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            $result = @File::download('http://example.test/unreachable', $destination);
        } finally {
            stream_wrapper_restore('http');
            InMemoryHttpStreamWrapper::$failOpen = false;
        }

        $this->assertFalse($result);
        $this->assertSame($original, file_get_contents($destination), 'Zieldatei bleibt unangetastet');
        $this->assertSame(['result.txt'], $this->listDir(), 'Keine .tmp-Reste im Verzeichnis');
    }

    public function test_failed_rename_returns_false_without_leftovers(): void {
        // Ziel ist ein Verzeichnis: rename() einer Datei darauf scheitert.
        $destination = $this->tmpDir . '/zielordner';
        mkdir($destination);

        InMemoryHttpStreamWrapper::$payload = "Inhalt\n";
        InMemoryHttpStreamWrapper::$failAfter = null;

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            $result = File::download('http://example.test/data', $destination);
        } finally {
            stream_wrapper_restore('http');
        }

        try {
            $this->assertFalse($result, 'Gescheitertes Verschieben muss false liefern');
            $this->assertDirectoryExists($destination, 'Ziel bleibt unangetastet');
            $this->assertSame(['zielordner'], $this->listDir(), 'Keine .tmp-Reste im Verzeichnis');
        } finally {
            @rmdir($destination);
        }
    }

    public function test_exception_from_progress_callback_propagates_without_leftovers(): void {
        $destination = $this->tmpDir . '/result.txt';
        $original = "GUELTIGER BESTAND\n";
        file_put_contents($destination, $original);

        InMemoryHttpStreamWrapper::$payload = str_repeat('Y', 50000);
        InMemoryHttpStreamWrapper::$failAfter = null;

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        $caught = null;
        try {
            File::download('http://example.test/data', $destination, 8192, null, static function (): void {
                throw new \RuntimeException('Abbruch durch den Aufrufer');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        } finally {
            stream_wrapper_restore('http');
        }

        $this->assertNotNull($caught, 'Die Ausnahme aus dem Callback muss beim Aufrufer ankommen');
        $this->assertSame('Abbruch durch den Aufrufer', $caught->getMessage());
        $this->assertSame($original, file_get_contents($destination), 'Bestehende Zieldatei muss UNVERÄNDERT bleiben');
        $this->assertSame(['result.txt'], $this->listDir(), 'Keine .tmp-Reste im Verzeichnis');
    }

    public function test_invalid_url_scheme_returns_false(): void {
        $destination = $this->tmpDir . '/result.txt';
        $this->assertFalse(File::download('file:///etc/hosts', $destination));
        $this->assertFileDoesNotExist($destination);
    }

    /**
     * @template T
     * @param callable(): T $block
     * @return T
     */
    private function withHttp(callable $block, string $payload = '', bool $failOpen = false): mixed {
        InMemoryHttpStreamWrapper::$payload = $payload;
        InMemoryHttpStreamWrapper::$failAfter = null;
        InMemoryHttpStreamWrapper::$failOpen = $failOpen;
        InMemoryHttpStreamWrapper::$httpOptions = [];

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', InMemoryHttpStreamWrapper::class);
        try {
            return $block();
        } finally {
            stream_wrapper_restore('http');
            InMemoryHttpStreamWrapper::$failOpen = false;
        }
    }

    /** So trennt ein Aufrufer Pfade aus fremden Daten von Adressen, ohne dass eine Anfrage hinausgeht. */
    public function test_path_checks_refuse_a_url_without_requesting_it(): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $url = 'http://' . stream_socket_get_name($server, false) . '/geheim.txt';

        try {
            $this->assertFalse(File::isFile($url));
            $this->assertFalse(File::exists($url));
            $this->assertNull(Folder::resolveWithin($this->tmpDir, $url));
            $this->assertFalse(@stream_socket_accept($server, 0.0), 'Es darf keine Verbindung ankommen.');
        } finally {
            fclose($server);
        }
    }

    public function test_reading_a_url_has_a_time_limit(): void {
        $url = 'http://example.test/data';

        $this->assertSame('Antwort', $this->withHttp(static fn (): string => File::read($url), 'Antwort'));
        $this->assertSame(30, InMemoryHttpStreamWrapper::option('timeout'));

        $this->assertSame('Antwort', $this->withHttp(static fn (): ?string => File::tryRead($url), 'Antwort'));
        $this->assertSame(30, InMemoryHttpStreamWrapper::option('timeout'));
    }

    public function test_reading_a_url_takes_http_options(): void {
        $options = ['timeout' => 2, 'ignore_errors' => true];

        foreach (['read', 'tryRead'] as $method) {
            $this->withHttp(static fn (): ?string => File::$method('http://example.test/data', $options), 'Antwort');
            $this->assertSame(2, InMemoryHttpStreamWrapper::option('timeout'), $method);
            $this->assertTrue(InMemoryHttpStreamWrapper::option('ignore_errors'), $method);
        }
    }

    public function test_try_read_returns_null_for_an_unreachable_url(): void {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->lines[] = (string) $message;
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $this->assertNull($this->withHttp(static fn (): ?string => File::tryRead('http://example.test/data'), failOpen: true));
        } finally {
            LoggerRegistry::resetLogger();
        }
        // Die Adresse kann persönliche Angaben tragen
        $this->assertSame([], $logger->lines);
    }
}

/**
 * In-Memory-Ersatz für den 'http'-Stream-Wrapper. Liefert eine konfigurierbare
 * Nutzlast und kann optional das Öffnen oder einen Lesevorgang fehlschlagen lassen.
 */
class InMemoryHttpStreamWrapper {
    /** @var resource|null */
    public $context;

    public static string $payload = '';
    public static bool $failOpen = false;
    /** @var array<string, mixed> HTTP-Optionen des letzten Aufrufs */
    public static array $httpOptions = [];
    /** @var int|null Nach wievielen erfolgreichen Reads der nächste Read fehlschlägt (null = nie). */
    public static ?int $failAfter = null;

    private int $position = 0;
    private int $reads = 0;

    public static function option(string $name): mixed {
        return self::$httpOptions[$name] ?? null;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
        if (self::$failOpen) {
            return false;
        }
        $this->position = 0;
        $this->reads = 0;
        self::$httpOptions = is_resource($this->context) ? (stream_context_get_options($this->context)['http'] ?? []) : [];
        return true;
    }

    public function stream_read(int $count): string|false {
        if (self::$failAfter !== null && $this->reads >= self::$failAfter) {
            return false; // simuliert abbrechende Quelle
        }
        $this->reads++;
        $chunk = substr(self::$payload, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool {
        return $this->position >= strlen(self::$payload);
    }

    /**
     * @return array<mixed>
     */
    public function stream_stat(): array {
        return [];
    }

    public function stream_close(): void {}
}
