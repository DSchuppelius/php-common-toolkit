<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZipFileEntryNamesTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\FileSystem\FileTypes\ZipFile;
use CommonToolkit\Helper\FileSystem\Folder;
use ERRORToolkit\LoggerRegistry;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;
use Throwable;
use ZipArchive;

/**
 * Eintragsnamen sind Nutzdaten (etwa Mailbetreffe in einem Postfach-Export):
 * Meldungen und Logeinträge nennen den Eintrag nur über seine Nummer.
 */
class ZipFileEntryNamesTest extends BaseTestCase {
    /** Erfundener Betreff; darf in keiner Meldung stehen. */
    private const SECRET = 'Betreff Kündigung Erika Beispiel';

    private string $tempDir;

    protected function setUp(): void {
        parent::setUp();
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP ZipArchive-Erweiterung ist nicht verfügbar.');
        }
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zipnames_' . uniqid();
        Folder::create($this->tempDir, 0755, true);
    }

    protected function tearDown(): void {
        if (Folder::exists($this->tempDir)) {
            Folder::delete($this->tempDir, true);
        }
        parent::tearDown();
    }

    public function test_unsafe_entry_in_an_archive_is_reported_by_number(): void {
        $binary = $this->rawArchive(['ok.eml' => 'a', '../' . self::SECRET . '.eml' => 'b']);

        $message = $this->failureMessage(static fn () => ZipFile::readEntries($binary));

        $this->assertStringContainsString('Eintrag 2', $message);
    }

    public function test_unsafe_entry_name_passed_to_create_from_strings_is_reported_by_number(): void {
        $message = $this->failureMessage(static fn () => ZipFile::createFromStrings(['a.eml' => 'x', 'b.eml' => 'y', self::SECRET . '/../x.eml' => 'z']));

        $this->assertStringContainsString('Eintrag 3', $message);
    }

    public function test_create_from_entries_reports_entries_by_number_but_keeps_local_paths(): void {
        $destination = $this->tempDir . DIRECTORY_SEPARATOR . 'out.zip';
        $missing = $this->tempDir . DIRECTORY_SEPARATOR . 'fehlt.txt';

        $message = $this->failureMessage(static fn () => ZipFile::createFromEntries([['archiveName' => self::SECRET . '.eml']], $destination));
        $this->assertStringContainsString('Eintrag 1', $message);

        $message = $this->failureMessage(static fn () => ZipFile::createFromEntries([['archiveName' => 'a.eml', 'content' => 'x'], ['archiveName' => self::SECRET . '.eml', 'path' => $missing]], $destination));
        $this->assertStringContainsString('Eintrag 2', $message);
        $this->assertStringContainsString($missing, $message);

        $message = $this->failureMessage(static fn () => ZipFile::createFromEntries([['archiveName' => '/' . self::SECRET . '.eml', 'content' => 'x']], $destination));
        $this->assertStringContainsString('Eintrag 1', $message);
    }

    public function test_extract_reports_zip_slip_by_number_and_names_the_archive(): void {
        $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'slip.zip';
        file_put_contents($archive, $this->rawArchive(['ok.eml' => 'a', '../../' . self::SECRET . '.eml' => 'b']));

        $message = $this->failureMessage(fn () => ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ziel', false));

        $this->assertStringContainsString('Eintrag 2', $message);
        $this->assertStringContainsString($archive, $message);
    }

    public function test_extract_reports_compression_ratio_by_number(): void {
        $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'bombe.zip';
        file_put_contents($archive, ZipFile::createFromStrings([self::SECRET . '.eml' => str_repeat('A', 200000)]));

        $message = $this->failureMessage(fn () => ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ziel', false, null, null, 10.0), DocumentLimitExceededException::class);

        $this->assertStringContainsString('Eintrag 1', $message);
    }

    /** Ein verschlüsselter Eintrag ohne Passwort ist auf allen libzip-Versionen unlesbar. */
    public function test_unreadable_entry_is_reported_by_number(): void {
        if (!ZipFile::supportsEncryption()) {
            $this->markTestSkipped('libzip ohne AES-256.');
        }
        $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'verschluesselt.zip';
        ZipFile::createFromEntries([['archiveName' => self::SECRET . '.eml', 'content' => 'x'], ['archiveName' => 'b.eml', 'content' => 'y']], $archive, 'geheim');
        $binary = $this->readFile($archive);

        foreach ([
            static fn () => ZipFile::readEntries($binary),
            static fn () => ZipFile::readEntriesFromFile($archive),
            fn () => ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ziel', false),
        ] as $read) {
            $this->assertStringContainsString('Eintrag 1', $this->failureMessage($read));
        }
    }

    public function test_successful_runs_log_no_entry_names(): void {
        $records = $this->captureLog(function (): void {
            $binary = ZipFile::createFromStrings([self::SECRET . '.eml' => 'Inhalt']);
            ZipFile::readEntries($binary);
            $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'gut.zip';
            ZipFile::createFromEntries([['archiveName' => self::SECRET . '.eml', 'content' => 'Inhalt']], $archive);
            ZipFile::readEntriesFromFile($archive);
            ZipFile::listContents($archive);
        });

        $this->assertNotSame([], $records, 'Die Debug-Meldungen müssen ankommen, sonst prüft der Test nichts.');
        foreach ($records as $record) {
            $this->assertStringNotContainsString(self::SECRET, $record);
        }
    }

    /**
     * Wächter für Meldungen, die sich schwer provozieren lassen (etwa ein
     * Fehler von addFromString()): Keine Zeichenkette mit Platzhaltern in
     * ZipFile setzt eine Variable mit Eintragsnamen ein.
     */
    public function test_no_message_in_zip_file_interpolates_an_entry_name(): void {
        $tokens = token_get_all($this->readFile(dirname(__DIR__, 2) . '/src/Helper/FileSystem/FileTypes/ZipFile.php'));
        $inString = false;
        $found = [];
        foreach ($tokens as $token) {
            if ($token === '"') {
                $inString = !$inString;

                continue;
            }
            if ($inString && is_array($token) && $token[0] === T_VARIABLE && in_array($token[1], ['$entryName', '$name', '$archiveName'], true)) {
                $found[] = $token[1] . ' in Zeile ' . $token[2];
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Fängt die erwartete Exception und prüft, dass weder sie noch das Log den Namen trägt.
     *
     * @param class-string<Throwable> $expected
     */
    private function failureMessage(callable $action, string $expected = Throwable::class): string {
        $message = null;
        $records = $this->captureLog(static function () use ($action, $expected, &$message): void {
            try {
                $action();
            } catch (Throwable $e) {
                if (!$e instanceof $expected) {
                    throw $e;
                }
                $message = $e->getMessage();
            }
        });

        $this->assertNotNull($message, 'Der Aufruf muss scheitern.');
        $this->assertStringNotContainsString(self::SECRET, $message);
        foreach ($records as $record) {
            $this->assertStringNotContainsString(self::SECRET, $record);
        }

        return $message;
    }

    /** @return list<string> */
    private function captureLog(callable $action): array {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = (string) $message;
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

    /**
     * Archiv direkt über ZipArchive, auch mit Namen, die ZipFile ablehnt.
     *
     * @param array<string, string> $entries
     */
    private function rawArchive(array $entries): string {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'raw_' . uniqid() . '.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $this->assertTrue($zip->addFromString($name, $content));
        }
        $this->assertTrue($zip->close());

        return $this->readFile($path);
    }
}
