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
use InvalidArgumentException;
use Psr\Log\{AbstractLogger, LogLevel};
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

    /** Erfundener Archivname vom Absender; nur die Exception darf ihn nennen. */
    private const ARCHIVE = 'Kontoauszug Max Muster 2026';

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

    public function test_extract_reports_unwritable_entries_by_number(): void {
        $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'konflikt.zip';
        foreach ([
            [self::SECRET => 'a', self::SECRET . '/b.txt' => 'b'],
            [self::SECRET . '/b.txt' => 'b', self::SECRET => 'a'],
        ] as $entries) {
            file_put_contents($archive, $this->rawArchive($entries));
            $target = $this->tempDir . DIRECTORY_SEPARATOR . uniqid('ziel');
            $message = $this->failureMessage(static fn () => ZipFile::extract($archive, $target, false), InvalidArgumentException::class);
            $this->assertStringContainsString('Eintrag 2', $message);
        }

        // Ein Name, den kein Dateisystem annimmt, liegt nicht am Aufbau des Archivs.
        file_put_contents($archive, $this->rawArchive([self::SECRET . str_repeat('x', 300) => 'a']));
        $message = $this->failureMessage(fn () => ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ziel', false));
        $this->assertStringContainsString('Fehler beim Schreiben von Eintrag 1', $message);
    }

    public function test_extract_logs_no_entry_names(): void {
        $archive = $this->tempDir . DIRECTORY_SEPARATOR . 'gut.zip';
        file_put_contents($archive, $this->rawArchive([self::SECRET . '/' => '', self::SECRET . '/' . self::SECRET . '.eml' => 'b']));

        $records = $this->captureLog(fn () => ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ziel', false));

        $this->assertNotSame([], $records);
        foreach ($records as $record) {
            $this->assertStringNotContainsString(self::SECRET, $record);
        }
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
     * Scheitert ein Archiv an seinem Inhalt, nennt die Exception das Archiv,
     * die Fehlerzeile im Log nicht: Auch sein Name stammt oft vom Absender.
     */
    public function test_archive_failing_on_its_content_is_named_in_the_exception_not_in_the_log(): void {
        $slip = $this->tempDir . DIRECTORY_SEPARATOR . self::ARCHIVE . ' slip.zip';
        file_put_contents($slip, $this->rawArchive(['ok.eml' => 'a', '../../b.eml' => 'b']));
        $broken = $this->tempDir . DIRECTORY_SEPARATOR . self::ARCHIVE . ' kaputt.zip';
        file_put_contents($broken, 'keine ZIP-Datei');
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel';

        $cases = [
            'Zip-Slip' => [$slip, static fn () => ZipFile::extract($slip, $target, false)],
            'extract beschädigt' => [$broken, static fn () => ZipFile::extract($broken, $target, false)],
            'listContents beschädigt' => [$broken, static fn () => ZipFile::listContents($broken)],
        ];
        if (ZipFile::supportsEncryption()) {
            $locked = $this->tempDir . DIRECTORY_SEPARATOR . self::ARCHIVE . ' verschluesselt.zip';
            ZipFile::createFromEntries([['archiveName' => 'a.eml', 'content' => 'x']], $locked, 'geheim');
            $cases['extract unlesbar'] = [$locked, static fn () => ZipFile::extract($locked, $target, false)];
            $cases['readEntriesFromFile unlesbar'] = [basename($locked), static fn () => ZipFile::readEntriesFromFile($locked)];
        }

        foreach ($cases as $case => [$archive, $action]) {
            $message = null;
            $errors = $this->captureLog(static function () use ($action, &$message): void {
                try {
                    $action();
                } catch (Throwable $e) {
                    $message = $e->getMessage();
                }
            }, errorsOnly: true);

            $this->assertNotNull($message, "$case: der Aufruf muss scheitern");
            $this->assertStringContainsString($archive, $message, "$case: die Exception nennt das Archiv");
            $this->assertNotSame([], $errors, "$case: die Fehlerzeile muss ankommen, sonst prüft der Test nichts");
            foreach ($errors as $record) {
                $this->assertStringNotContainsString(self::ARCHIVE, $record, $case);
            }
        }

        // isValid() wirft nicht: Der Aufrufer kennt die Datei, das Log nennt sie nicht
        $errors = $this->captureLog(fn () => $this->assertFalse(ZipFile::isValid($broken)), errorsOnly: true);
        $this->assertSame(['Die Datei ist keine gültige ZIP-Datei'], $errors);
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

    /**
     * @param bool $errorsOnly Nur Warnungen und schwerer; die debug-Zeilen nennen lokale Pfade.
     * @return list<string>
     */
    private function captureLog(callable $action, bool $errorsOnly = false): array {
        $logger = new class($errorsOnly) extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function __construct(private readonly bool $errorsOnly) {}

            public function log($level, string|Stringable $message, array $context = []): void {
                if ($this->errorsOnly && in_array($level, [LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE], true)) {
                    return;
                }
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
