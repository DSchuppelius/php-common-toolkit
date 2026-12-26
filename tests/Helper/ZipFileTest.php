<?php
/*
 * Created on   : Tue Jan 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZipFileTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\FileSystem\FileTypes\ZipFile;
use ERRORToolkit\Exceptions\FileSystem\{FileNotFoundException, FolderNotFoundException};
use Exception;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Contracts\BaseTestCase;
use ZipArchive;

class ZipFileTest extends BaseTestCase {
    private string $tempDir;
    /** @var list<string> */
    private array $tempFiles = [];
    private static bool $zipAvailable;

    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        self::$zipAvailable = class_exists('ZipArchive');
    }

    protected function setUp(): void {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zipfile_test_' . uniqid();
        Folder::create($this->tempDir, 0755, true);
    }

    protected function skipIfNoZipExtension(): void {
        if (!self::$zipAvailable) {
            $this->markTestSkipped('PHP ZipArchive-Erweiterung ist nicht verfügbar.');
        }
    }

    protected function tearDown(): void {
        // Aufräumen: Temporäre Dateien und Verzeichnisse löschen
        foreach ($this->tempFiles as $file) {
            if (File::exists($file)) {
                File::delete($file);
            }
        }

        if (Folder::exists($this->tempDir)) {
            Folder::delete($this->tempDir, true);
        }

        parent::tearDown();
    }

    private function createTempFile(string $name, string $content = ''): string {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        return $path;
    }

    public function test_has_zip_extension(): void {
        $this->assertTrue(ZipFile::hasZipExtension('test.zip'));
        $this->assertTrue(ZipFile::hasZipExtension('path/to/file.zip'));
        $this->assertTrue(ZipFile::hasZipExtension('FILE.ZIP'));
        $this->assertFalse(ZipFile::hasZipExtension('test.txt'));
        $this->assertFalse(ZipFile::hasZipExtension('test.zip.txt'));
        $this->assertFalse(ZipFile::hasZipExtension('noextension'));
    }

    public function test_create_and_extract(): void {
        $this->skipIfNoZipExtension();

        // Erstelle Testdateien
        $file1 = $this->createTempFile('test1.txt', 'Inhalt Datei 1');
        $file2 = $this->createTempFile('test2.txt', 'Inhalt Datei 2');

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'test.zip';
        $extractDir = $this->tempDir . DIRECTORY_SEPARATOR . 'extracted';

        // Erstelle ZIP
        $result = ZipFile::create([$file1, $file2], $zipPath);
        $this->assertTrue($result);
        $this->assertTrue(File::exists($zipPath));

        // Validiere ZIP
        $this->assertTrue(ZipFile::isValid($zipPath));

        // Extrahiere ZIP (ohne Quelldatei zu löschen)
        ZipFile::extract($zipPath, $extractDir, false);

        // Prüfe extrahierte Dateien
        $this->assertTrue(File::exists($extractDir . DIRECTORY_SEPARATOR . 'test1.txt'));
        $this->assertTrue(File::exists($extractDir . DIRECTORY_SEPARATOR . 'test2.txt'));
        $this->assertEquals('Inhalt Datei 1', file_get_contents($extractDir . DIRECTORY_SEPARATOR . 'test1.txt'));
        $this->assertEquals('Inhalt Datei 2', file_get_contents($extractDir . DIRECTORY_SEPARATOR . 'test2.txt'));

        // Aufräumen
        Folder::delete($extractDir, true);
        File::delete($zipPath);
    }

    public function test_create_with_custom_archive_names(): void {
        $this->skipIfNoZipExtension();

        $file1 = $this->createTempFile('original.txt', 'Test content');

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'custom_names.zip';
        $extractDir = $this->tempDir . DIRECTORY_SEPARATOR . 'extracted_custom';

        // Erstelle ZIP mit benutzerdefiniertem Archivnamen
        $files = [
            ['path' => $file1, 'archiveName' => 'subdir/renamed.txt'],
        ];
        ZipFile::create($files, $zipPath);

        // Liste Inhalte und prüfe Namen
        $contents = ZipFile::listContents($zipPath);
        $this->assertCount(1, $contents);
        $this->assertEquals('subdir/renamed.txt', $contents[0]['name']);

        // Extrahiere und prüfe
        ZipFile::extract($zipPath, $extractDir, false);
        $this->assertTrue(File::exists($extractDir . DIRECTORY_SEPARATOR . 'subdir' . DIRECTORY_SEPARATOR . 'renamed.txt'));

        // Aufräumen
        Folder::delete($extractDir, true);
        File::delete($zipPath);
    }

    public function test_create_from_directory(): void {
        $this->skipIfNoZipExtension();

        // Erstelle Testverzeichnisstruktur
        $sourceDir = $this->tempDir . DIRECTORY_SEPARATOR . 'source';
        Folder::create($sourceDir . DIRECTORY_SEPARATOR . 'subdir', 0755, true);
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . 'root.txt', 'Root file');
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . 'subdir' . DIRECTORY_SEPARATOR . 'nested.txt', 'Nested file');

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'from_dir.zip';

        // Erstelle ZIP aus Verzeichnis
        ZipFile::createFromDirectory($sourceDir, $zipPath);

        // Prüfe Inhalte
        $contents = ZipFile::listContents($zipPath);
        $names = array_column($contents, 'name');
        $this->assertContains('root.txt', $names);

        // Aufräumen
        Folder::delete($sourceDir, true);
        File::delete($zipPath);
    }

    public function test_create_from_directory_with_base_name(): void {
        $this->skipIfNoZipExtension();

        $sourceDir = $this->tempDir . DIRECTORY_SEPARATOR . 'source2';
        Folder::create($sourceDir, 0755, true);
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . 'file.txt', 'Content');

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'with_base.zip';

        // Erstelle ZIP mit Basis-Ordnername
        ZipFile::createFromDirectory($sourceDir, $zipPath, 'myproject');

        // Prüfe dass der Basisname im Pfad enthalten ist
        $contents = ZipFile::listContents($zipPath);
        $this->assertNotEmpty($contents);
        $this->assertStringStartsWith('myproject/', $contents[0]['name']);

        // Aufräumen
        Folder::delete($sourceDir, true);
        File::delete($zipPath);
    }

    public function test_list_contents(): void {
        $this->skipIfNoZipExtension();

        $file1 = $this->createTempFile('list_test.txt', 'Content for size test');
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'list_test.zip';

        ZipFile::create([$file1], $zipPath);

        $contents = ZipFile::listContents($zipPath);

        $this->assertCount(1, $contents);
        $this->assertEquals('list_test.txt', $contents[0]['name']);
        $this->assertArrayHasKey('size', $contents[0]);
        $this->assertArrayHasKey('compressedSize', $contents[0]);
        $this->assertArrayHasKey('isDirectory', $contents[0]);
        $this->assertFalse($contents[0]['isDirectory']);
        $this->assertEquals(strlen('Content for size test'), $contents[0]['size']);

        File::delete($zipPath);
    }

    public function test_is_zip_file(): void {
        $this->skipIfNoZipExtension();

        // Erstelle eine echte ZIP-Datei
        $file = $this->createTempFile('mimetype_test.txt', 'test');
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'mimetype_test.zip';
        ZipFile::create([$file], $zipPath);

        $this->assertTrue(ZipFile::isZipFile($zipPath));
        $this->assertFalse(ZipFile::isZipFile($file)); // Textdatei ist kein ZIP
        $this->assertFalse(ZipFile::isZipFile('/nonexistent/file.zip'));

        File::delete($zipPath);
    }

    public function test_is_valid_with_invalid_file(): void {
        $this->skipIfNoZipExtension();

        $invalidFile = $this->createTempFile('not_a_zip.zip', 'This is not a valid ZIP file');

        $this->assertFalse(ZipFile::isValid($invalidFile));
    }

    public function test_extract_deletes_source_file(): void {
        $this->skipIfNoZipExtension();

        $file = $this->createTempFile('delete_test.txt', 'content');
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'delete_source.zip';
        $extractDir = $this->tempDir . DIRECTORY_SEPARATOR . 'extract_delete';

        ZipFile::create([$file], $zipPath);
        $this->assertTrue(File::exists($zipPath));

        // Extrahiere mit Löschen der Quelldatei (Standard)
        ZipFile::extract($zipPath, $extractDir, true);

        $this->assertFalse(File::exists($zipPath));
        $this->assertTrue(File::exists($extractDir . DIRECTORY_SEPARATOR . 'delete_test.txt'));

        Folder::delete($extractDir, true);
    }

    public function test_extract_non_existent_file_throws(): void {
        $this->skipIfNoZipExtension();

        $this->expectException(FileNotFoundException::class);
        ZipFile::extract('/nonexistent/file.zip', $this->tempDir);
    }

    public function test_list_contents_non_existent_file_throws(): void {
        $this->skipIfNoZipExtension();

        $this->expectException(FileNotFoundException::class);
        ZipFile::listContents('/nonexistent/file.zip');
    }

    public function test_create_from_directory_non_existent_throws(): void {
        $this->expectException(FolderNotFoundException::class);
        ZipFile::createFromDirectory('/nonexistent/directory', $this->tempDir . '/test.zip');
    }

    public function test_get_error_message(): void {
        $this->skipIfNoZipExtension();

        $this->assertStringContainsString('ZIP', ZipFile::getErrorMessage(\ZipArchive::ER_NOZIP));
        $this->assertStringContainsString('Speicher', ZipFile::getErrorMessage(\ZipArchive::ER_MEMORY));
        $this->assertStringContainsString('CRC', ZipFile::getErrorMessage(\ZipArchive::ER_CRC));
        $this->assertStringContainsString('Code:', ZipFile::getErrorMessage(9999)); // Unbekannter Code
    }

    // ==================== In-Memory (readEntries / createFromStrings) ====================

    /**
     * Baut ein ZIP-Binär direkt über ZipArchive — auch mit bösartigen
     * Eintragsnamen, die createFromStrings() zu Recht ablehnen würde.
     *
     * @param array<string, string> $entries Eintragsname -> Inhalt.
     */
    private function buildRawZipBinary(array $entries): string {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'raw_' . uniqid() . '.zip';

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $this->assertTrue($zip->addFromString($name, $content));
        }
        $this->assertTrue($zip->close());

        $binary = $this->readFile($path);
        File::delete($path);

        return $binary;
    }

    public function test_create_from_strings_and_read_entries_roundtrip(): void {
        $this->skipIfNoZipExtension();

        $entries = [
            'root.txt' => 'Inhalt Wurzel',
            'sub/nested.txt' => "Binär\x00Inhalt",
            'sub/tiefer/leer.txt' => '',
        ];

        $binary = ZipFile::createFromStrings($entries);
        $this->assertStringStartsWith('PK', $binary); // ZIP-Signatur

        $this->assertSame($entries, ZipFile::readEntries($binary));
    }

    public function test_read_entries_skips_directory_entries(): void {
        $this->skipIfNoZipExtension();

        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'with_dir.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $this->assertTrue($zip->addEmptyDir('ordner'));
        $this->assertTrue($zip->addFromString('ordner/datei.txt', 'Inhalt'));
        $this->assertTrue($zip->close());

        $entries = ZipFile::readEntries($this->readFile($path));
        File::delete($path);

        $this->assertSame(['ordner/datei.txt' => 'Inhalt'], $entries);
    }

    public function test_read_entries_rejects_zip_slip_variants(): void {
        $this->skipIfNoZipExtension();

        $malicious = [
            '../evil.txt',
            'a/../evil.txt',
            '/etc/evil.txt',
            '..\\evil.txt',
            'a\\..\\evil.txt',
            'C:/windows/evil.txt',
        ];

        foreach ($malicious as $name) {
            $binary = $this->buildRawZipBinary([$name => 'böse']);
            try {
                ZipFile::readEntries($binary);
                $this->fail("Zip-Slip-Eintrag wurde nicht abgelehnt: $name");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_create_from_strings_rejects_zip_slip_variants(): void {
        $this->skipIfNoZipExtension();

        $malicious = [
            '../evil.txt',
            'a/../evil.txt',
            '/etc/evil.txt',
            '..\\evil.txt',
            'C:/windows/evil.txt',
            'a//b.txt',
            '',
        ];

        foreach ($malicious as $name) {
            try {
                ZipFile::createFromStrings([$name => 'böse']);
                $this->fail("Unsicherer Eintragspfad wurde nicht abgelehnt: '$name'");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_create_from_strings_allows_dotdot_in_filename(): void {
        $this->skipIfNoZipExtension();

        // ".." als Substring im Dateinamen ist kein Traversal — genau die
        // Schwäche der bisherigen str_contains('..')-Prüfungen.
        $binary = ZipFile::createFromStrings(['..geheim.txt' => 'ok']);
        $this->assertSame(['..geheim.txt' => 'ok'], ZipFile::readEntries($binary));
    }

    public function test_create_from_strings_rejects_empty_entries(): void {
        $this->skipIfNoZipExtension();

        $this->expectException(InvalidArgumentException::class);
        ZipFile::createFromStrings([]);
    }

    public function test_read_entries_enforces_max_entries(): void {
        $this->skipIfNoZipExtension();

        $binary = ZipFile::createFromStrings(['a.txt' => '1', 'b.txt' => '2', 'c.txt' => '3']);
        $this->assertCount(3, ZipFile::readEntries($binary, 3));

        try {
            ZipFile::readEntries($binary, 2);
            $this->fail('Entry-Limit muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ENTRIES, $e->getKind());
            $this->assertSame(2, $e->getLimit());
            $this->assertSame(3, $e->getActual());
            $this->assertNull($e->getDocument(), 'In-Memory-Archiv hat keinen Dateinamen');
        }
    }

    public function test_read_entries_enforces_max_bytes(): void {
        $this->skipIfNoZipExtension();

        $binary = ZipFile::createFromStrings([
            'a.txt' => str_repeat('A', 100),
            'b.txt' => str_repeat('B', 100),
        ]);
        $this->assertCount(2, ZipFile::readEntries($binary, null, 200));

        try {
            ZipFile::readEntries($binary, null, 199);
            $this->fail('Byte-Limit muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $e->getKind());
            $this->assertSame(199, $e->getLimit());
            $this->assertSame(200, $e->getActual());
        }
    }

    public function test_read_entries_rejects_invalid_limits(): void {
        $this->skipIfNoZipExtension();

        $binary = ZipFile::createFromStrings(['a.txt' => '1']);

        $this->expectException(InvalidArgumentException::class);
        ZipFile::readEntries($binary, 0);
    }

    public function test_extract_enforces_max_entries(): void {
        $this->skipIfNoZipExtension();

        $archive = $this->archiveFromStrings(['a.txt' => '1', 'b.txt' => '2', 'c.txt' => '3']);
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'out';

        try {
            ZipFile::extract($archive, $target, false, 2);
            $this->fail('Entry-Limit muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ENTRIES, $e->getKind());
            $this->assertSame(2, $e->getLimit());
            $this->assertSame(basename($archive), $e->getDocument());
            $this->assertStringNotContainsString($this->tempDir, $e->getDocument(), 'kein Serverpfad');
        }
    }

    public function test_extract_enforces_max_bytes(): void {
        $this->skipIfNoZipExtension();

        $archive = $this->archiveFromStrings([
            'a.txt' => str_repeat('A', 100),
            'b.txt' => str_repeat('B', 100),
        ]);

        ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'ok', false, null, 200);
        $this->assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'ok' . DIRECTORY_SEPARATOR . 'b.txt');

        try {
            ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'zu-gross', false, null, 199);
            $this->fail('Byte-Limit muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $e->getKind());
            $this->assertSame(199, $e->getLimit());
        }
    }

    /** Zip-Bombe: wenige Bytes im Archiv, viele beim Entpacken. */
    public function test_extract_enforces_max_ratio(): void {
        $this->skipIfNoZipExtension();

        $archive = $this->archiveFromStrings(['bombe.txt' => str_repeat('A', 200000)]);

        try {
            ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'bombe', false, null, null, 10.0);
            $this->fail('Ratio-Limit muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_RATIO, $e->getKind());
            $this->assertSame(10.0, $e->getLimit());
        }
    }

    public function test_extract_rejects_invalid_limits(): void {
        $this->skipIfNoZipExtension();

        $archive = $this->archiveFromStrings(['a.txt' => '1']);

        $this->expectException(InvalidArgumentException::class);
        ZipFile::extract($archive, $this->tempDir . DIRECTORY_SEPARATOR . 'out', false, 0);
    }

    /** Ohne Limits bleibt das Verhalten unverändert. */
    public function test_extract_without_limits_is_unchanged(): void {
        $this->skipIfNoZipExtension();

        $archive = $this->archiveFromStrings(['a.txt' => 'eins', 'unter/b.txt' => 'zwei']);
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'frei';

        ZipFile::extract($archive, $target, false);

        $this->assertSame('eins', file_get_contents($target . DIRECTORY_SEPARATOR . 'a.txt'));
        $this->assertSame('zwei', file_get_contents($target . DIRECTORY_SEPARATOR . 'unter' . DIRECTORY_SEPARATOR . 'b.txt'));
    }

    /** @param array<string, string> $entries */
    private function archiveFromStrings(array $entries): string {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'archiv_' . uniqid() . '.zip';
        file_put_contents($path, ZipFile::createFromStrings($entries));
        $this->tempFiles[] = $path;

        return $path;
    }

    public function test_read_entries_rejects_invalid_binary(): void {
        $this->skipIfNoZipExtension();

        $this->expectException(Exception::class);
        ZipFile::readEntries('das ist kein ZIP-Archiv');
    }

    public function test_create_skips_missing_files(): void {
        $this->skipIfNoZipExtension();

        $existingFile = $this->createTempFile('exists.txt', 'content');
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'skip_missing.zip';

        // Erstelle ZIP mit existierender und nicht-existierender Datei
        $result = ZipFile::create([
            $existingFile,
            '/nonexistent/missing.txt',
        ], $zipPath);

        $this->assertTrue($result);

        $contents = ZipFile::listContents($zipPath);
        $this->assertCount(1, $contents);
        $this->assertEquals('exists.txt', $contents[0]['name']);

        File::delete($zipPath);
    }

    public function test_create_replaces_an_existing_archive(): void {
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'export.zip';
        $first = $this->createTempFile('a.txt', 'erster Vorgang');
        $second = $this->createTempFile('b.txt', 'zweiter Vorgang');

        ZipFile::create([$first, $second], $zipPath);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $zip->setArchiveComment('erster Vorgang');
        $zip->close();

        File::write($second, 'geändert');
        ZipFile::create([$second], $zipPath);

        $this->assertSame(['b.txt' => 'geändert'], ZipFile::readEntriesFromFile($zipPath));
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame('', $zip->getArchiveComment());
        $zip->close();
    }

    public function test_create_does_not_overwrite_a_file_that_is_no_archive(): void {
        $target = $this->createTempFile('bericht.pdf', str_repeat('kein Archiv ', 20));

        try {
            ZipFile::create([$this->createTempFile('a.txt', 'A')], $target);
            $this->fail('Exception erwartet.');
        } catch (Exception) {
            $this->assertSame(str_repeat('kein Archiv ', 20), $this->readFile($target));
        }
    }

    /** Ein Rückgabewert true ohne Datei täuschte dem Aufrufer ein Archiv vor. */
    public function test_create_without_any_source_throws_and_keeps_the_old_archive(): void {
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'export.zip';
        $empty = $this->tempDir . DIRECTORY_SEPARATOR . 'leer';
        Folder::create($empty);
        $attempts = [
            static fn () => ZipFile::create([], $zipPath),
            static fn () => ZipFile::create(['/nonexistent/missing.txt'], $zipPath),
            static fn () => ZipFile::createFromDirectory($empty, $zipPath),
        ];

        foreach ([null, ['a.txt' => 'A']] as $existing) {
            if ($existing !== null) {
                ZipFile::create([$this->createTempFile('a.txt', 'A')], $zipPath);
            }
            foreach ($attempts as $attempt) {
                try {
                    $attempt();
                    $this->fail('Exception erwartet.');
                } catch (Exception $e) {
                    $this->assertStringContainsString($zipPath, $e->getMessage());
                }
                if ($existing === null) {
                    $this->assertFileDoesNotExist($zipPath);
                } else {
                    $this->assertSame($existing, ZipFile::readEntriesFromFile($zipPath));
                }
            }
        }
    }

    public function test_create_keeps_the_old_archive_when_a_source_cannot_be_added(): void {
        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'export.zip';
        ZipFile::create([$this->createTempFile('a.txt', 'A')], $zipPath);
        $folder = $this->tempDir . DIRECTORY_SEPARATOR . 'ordner';
        Folder::create($folder);

        try {
            ZipFile::create([$this->createTempFile('b.txt', 'B'), $folder], $zipPath);
            $this->fail('Exception erwartet.');
        } catch (Exception) {
            $this->assertSame(['a.txt' => 'A'], ZipFile::readEntriesFromFile($zipPath));
        }
    }

    public function test_create_from_directory_leaves_out_its_own_archive(): void {
        $source = $this->tempDir . DIRECTORY_SEPARATOR . 'quelle';
        Folder::create($source);
        file_put_contents($source . '/a.txt', 'A');

        ZipFile::createFromDirectory($source, $source . '/archiv.zip');
        ZipFile::createFromDirectory($source, $source . '/archiv.zip');

        $this->assertSame(['a.txt' => 'A'], ZipFile::readEntriesFromFile($source . '/archiv.zip'));
    }

    /**
     * Setzt Angaben zum einzigen Eintrag in beiden Kopfsätzen des Archivs.
     *
     * @param array{crc?: int, size?: int} $fields
     */
    private function withDeclared(string $archive, array $fields): string {
        $central = strpos($archive, "PK\x01\x02");
        $this->assertIsInt($central);
        foreach ($fields as $field => $value) {
            [$localOffset, $centralOffset] = $field === 'crc' ? [14, 16] : [22, 24];
            $archive = substr_replace($archive, pack('V', $value), $localOffset, 4);
            $archive = substr_replace($archive, pack('V', $value), $central + $centralOffset, 4);
        }

        return $archive;
    }

    /**
     * Der Kopf eines Archivs ist eine Behauptung: Stimmt sie nicht, sähe ein Virenscanner
     * oder ein anderes Programm einen anderen Inhalt als der Aufrufer.
     *
     * @param array{crc?: int, size?: int} $declared
     */
    #[TestWith([['size' => 10]])]
    #[TestWith([['size' => 5001]])]
    #[TestWith([['crc' => 0]])]
    public function test_entry_that_differs_from_its_header_is_refused(array $declared): void {
        $content = str_repeat('0123456789', 500);
        $archive = $this->buildRawZipBinary(['daten.txt' => $content]);
        $this->assertSame(['daten.txt' => $content], ZipFile::readEntries($archive));
        $file = $this->createTempFile('manipuliert.zip', $this->withDeclared($archive, $declared));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel';

        $readers = [
            fn () => ZipFile::readEntries($this->readFile($file), 10, 10000),
            fn () => ZipFile::readEntriesFromFile($file),
            fn () => ZipFile::extract($file, $target, false),
        ];
        foreach ($readers as $reader) {
            try {
                $reader();
                $this->fail('Exception erwartet.');
            } catch (DocumentLimitExceededException $e) {
                $this->fail($e->getMessage());
            } catch (Exception $e) {
                $this->assertStringContainsString('Fehler beim Lesen von Eintrag 1', $e->getMessage());
            }
        }
        $this->assertSame([], $this->tree($target));
    }

    public function test_extract_skips_entries_rejected_by_the_filter(): void {
        $this->skipIfNoZipExtension();

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'filter.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', '<html></html>');
        $zip->addFromString('shell.php', '<?php system($_GET["cmd"]);');
        $zip->addFromString('sub/.htaccess', 'php_flag engine on');
        $zip->close();

        $extractDir = $this->tempDir . DIRECTORY_SEPARATOR . 'filtered';
        ZipFile::extract(
            $zipPath,
            $extractDir,
            false,
            maxEntries: 1,
            skipEntry: static fn (string $name): bool => in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['php', 'htaccess'], true),
        );

        $this->assertTrue(File::exists($extractDir . DIRECTORY_SEPARATOR . 'index.html'));
        $this->assertFalse(File::exists($extractDir . DIRECTORY_SEPARATOR . 'shell.php'), 'Gefilterte Einträge dürfen nicht auf der Platte landen.');
        $this->assertFalse(File::exists($extractDir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . '.htaccess'));
        // maxEntries: 1 greift nicht, weil übersprungene Einträge nicht zählen.
    }

    /** @return array<string, string> Relativer Pfad -> Inhalt, Verzeichnisse mit "/" am Ende. */
    private function tree(string $directory): array {
        $tree = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            $tree[$file->isDir() ? "$name/" : $name] = $file->isDir() ? '' : (string) file_get_contents($file->getPathname());
        }
        ksort($tree);

        return $tree;
    }

    /**
     * @param array<string, string> $entries
     * @param (callable(string): bool)|null $skipEntry
     * @return array<string, string>
     */
    private function extractRaw(array $entries, ?int $maxEntries = null, ?callable $skipEntry = null): array {
        $archive = $this->createTempFile('roh.zip', $this->buildRawZipBinary($entries));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . uniqid('ziel');
        ZipFile::extract($archive, $target, false, $maxEntries, null, null, $skipEntry);

        return $this->tree($target);
    }

    /** `zip -r . ` und ältere Python-Fassungen schreiben den Ordner selbst als ersten Eintrag. */
    public function test_extract_accepts_an_entry_for_the_archive_root(): void {
        $this->assertSame(['a.txt' => 'A', 'b/' => '', 'b/c.txt' => 'C'], $this->extractRaw(['./' => '', './a.txt' => 'A', './b/' => '', './b/c.txt' => 'C', 'b/../' => '']));
    }

    public function test_extract_renames_windows_reserved_names(): void {
        $this->assertSame(
            ['_CON' => '1', '_nul/' => '', '_nul/x/' => '', '_nul/x/_aux.csv' => '2', 'console.txt' => '3'],
            $this->extractRaw(['CON' => '1', 'nul/x/aux.csv' => '2', 'console.txt' => '3'])
        );
    }

    /** Archive aus Windows-Werkzeugen trennen mit `\`, auch am Ende eines Verzeichnisses. */
    public function test_extract_reads_backslash_directories(): void {
        $this->assertSame(['dir/' => '', 'dir/a.txt' => 'A'], $this->extractRaw(['dir\\' => '', 'dir\\a.txt' => 'A']));
    }

    public function test_extract_filter_sees_the_resulting_path(): void {
        $asked = [];
        $tree = $this->extractRaw(
            ['dir/' => '', './a.txt' => 'A', 'x/../evil.php' => 'B', 'dir\\evil.php' => 'C', 'evil.php/.' => 'D'],
            null,
            static function (string $entry) use (&$asked): bool {
                $asked[] = $entry;

                return str_ends_with($entry, '.php');
            }
        );

        $this->assertSame(['a.txt', 'evil.php', 'dir/evil.php'], $asked);
        $this->assertSame([], array_filter($tree, static fn (string $content): bool => in_array($content, ['B', 'C', 'D'], true)));
        $this->assertSame('A', $tree['a.txt']);
    }

    /** Verzeichnisse kosten Platz im Dateisystem, auch wenn kein Datei-Eintrag sie zählt. */
    public function test_extract_limits_directories_with_max_entries(): void {
        $entries = [];
        foreach (range(1, 21) as $number) {
            $entries["ordner$number/"] = '';
        }
        $archive = $this->createTempFile('ordner.zip', $this->buildRawZipBinary($entries));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel_ordner';

        try {
            ZipFile::extract($archive, $target, false, 2);
            $this->fail('DocumentLimitExceededException erwartet.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ENTRIES, $e->getKind());
        }
        $this->assertCount(20, $this->tree($target));

        // Ein tiefer Ordner je Datei bleibt erlaubt.
        $this->assertCount(12, $this->extractRaw(['a/b/c/d/e/1.txt' => '1', 'f/g/h/i/j/2.txt' => '2'], 2));
    }

    /** Auch wer nur Bytes oder das Verhältnis begrenzt, will kein volles Dateisystem. */
    #[TestWith([10, null])]
    #[TestWith([null, 10.0])]
    public function test_extract_limits_directories_without_max_entries(?int $maxBytes, ?float $maxRatio): void {
        $entries = ['a.txt' => 'A'];
        foreach (range(1, 400) as $number) {
            $entries["ordner$number/a/b/"] = '';
        }
        $archive = $this->createTempFile('ordner_ohne.zip', $this->buildRawZipBinary($entries));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel_ordner_ohne';

        try {
            ZipFile::extract($archive, $target, false, null, $maxBytes, $maxRatio);
            $this->fail('DocumentLimitExceededException erwartet.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ENTRIES, $e->getKind());
            $this->assertSame(1000, $e->getLimit());
        }
        $this->assertCount(1001, $this->tree($target));

        // Ohne jedes Limit bleibt das Entpacken unbegrenzt.
        $this->assertCount(1201, $this->extractRaw($entries));
    }

    /** Viele Dateien dürfen viele Ordner haben. */
    public function test_extract_directory_limit_grows_with_the_files(): void {
        $entries = [];
        foreach (range(1, 400) as $number) {
            $entries["ordner$number/a/b/$number.txt"] = '1';
        }
        $archive = $this->createTempFile('ordner_viele.zip', $this->buildRawZipBinary($entries));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel_ordner_viele';

        ZipFile::extract($archive, $target, false, null, 1000);

        $this->assertCount(1600, $this->tree($target));
    }

    public function test_extract_checks_the_limit_before_creating_directories(): void {
        $archive = $this->createTempFile('grenze.zip', $this->buildRawZipBinary(['1.txt' => '1', 'neu/2.txt' => '2']));
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'ziel_grenze';

        try {
            ZipFile::extract($archive, $target, false, 1);
            $this->fail('DocumentLimitExceededException erwartet.');
        } catch (DocumentLimitExceededException) {
            $this->assertSame(['1.txt' => '1'], $this->tree($target));
        }
    }

    public function test_extract_filter_does_not_bypass_the_zip_slip_check(): void {
        $this->skipIfNoZipExtension();

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'slip-filter.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('../../boese.php', 'nicht hierhin');
        $zip->close();

        // Der Filter würde den Eintrag überspringen — ein Ausbruchspfad bleibt trotzdem ein Angriff.
        $this->expectException(InvalidArgumentException::class);
        ZipFile::extract($zipPath, $this->tempDir . DIRECTORY_SEPARATOR . 'slip', false, skipEntry: static fn (string $name): bool => true);
    }
}
