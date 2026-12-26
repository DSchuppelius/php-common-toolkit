<?php
/*
 * Created on   : Wed Jan 08 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FolderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\Folder;
use ERRORToolkit\Exceptions\FileSystem\FolderNotFoundException;
use Tests\Contracts\BaseTestCase;

class FolderTest extends BaseTestCase {
    private string $testDir;

    protected function setUp(): void {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . '/folder_test_' . uniqid();
        mkdir($this->testDir, 0755, true);
    }

    protected function tearDown(): void {
        if (is_dir($this->testDir)) {
            $this->recursiveDelete($this->testDir);
        }
        parent::tearDown();
    }

    private function recursiveDelete(string $dir): void {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }

    public function test_size(): void {
        // Erstelle Testdateien
        file_put_contents($this->testDir . '/file1.txt', str_repeat('a', 100));
        file_put_contents($this->testDir . '/file2.txt', str_repeat('b', 200));
        mkdir($this->testDir . '/subdir');
        file_put_contents($this->testDir . '/subdir/file3.txt', str_repeat('c', 300));

        // Rekursiv
        $size = Folder::size($this->testDir, true);
        $this->assertEquals(600, $size);

        // Nicht rekursiv
        $sizeNonRecursive = Folder::size($this->testDir, false);
        $this->assertEquals(300, $sizeNonRecursive);
    }

    public function test_is_empty(): void {
        $this->assertTrue(Folder::isEmpty($this->testDir));

        file_put_contents($this->testDir . '/file.txt', 'content');
        $this->assertFalse(Folder::isEmpty($this->testDir));
    }

    public function test_clean(): void {
        file_put_contents($this->testDir . '/file1.txt', 'content');
        mkdir($this->testDir . '/subdir');
        file_put_contents($this->testDir . '/subdir/file2.txt', 'content');

        Folder::clean($this->testDir, true);

        $this->assertTrue(Folder::isEmpty($this->testDir));
        $this->assertTrue(Folder::exists($this->testDir));
    }

    public function test_file_count(): void {
        file_put_contents($this->testDir . '/file1.txt', 'content');
        file_put_contents($this->testDir . '/file2.php', 'content');
        mkdir($this->testDir . '/subdir');
        file_put_contents($this->testDir . '/subdir/file3.txt', 'content');

        // Nicht rekursiv
        $this->assertEquals(2, Folder::fileCount($this->testDir, false));

        // Rekursiv
        $this->assertEquals(3, Folder::fileCount($this->testDir, true));

        // Mit Extension-Filter
        $this->assertEquals(2, Folder::fileCount($this->testDir, true, ['txt']));
        $this->assertEquals(1, Folder::fileCount($this->testDir, true, ['php']));
    }

    public function test_folder_count(): void {
        mkdir($this->testDir . '/sub1');
        mkdir($this->testDir . '/sub2');
        mkdir($this->testDir . '/sub1/subsub');

        $this->assertEquals(2, Folder::folderCount($this->testDir, false));
        $this->assertEquals(3, Folder::folderCount($this->testDir, true));
    }

    public function test_find_by_pattern(): void {
        file_put_contents($this->testDir . '/file1.txt', 'content');
        file_put_contents($this->testDir . '/file2.php', 'content');
        file_put_contents($this->testDir . '/file3.txt', 'content');

        $txtFiles = Folder::findByPattern($this->testDir, '*.txt', false);
        $this->assertCount(2, $txtFiles);

        $phpFiles = Folder::findByPattern($this->testDir, '*.php', false);
        $this->assertCount(1, $phpFiles);
    }

    public function test_get_newest_and_oldest(): void {
        file_put_contents($this->testDir . '/old.txt', 'old');
        sleep(1);
        file_put_contents($this->testDir . '/new.txt', 'new');

        $newest = Folder::getNewest($this->testDir);
        $oldest = Folder::getOldest($this->testDir);

        if ($newest === null || $oldest === null) {
            self::fail('getNewest/getOldest sollten Dateien liefern');
        }
        $this->assertStringContainsString('new.txt', $newest);
        $this->assertStringContainsString('old.txt', $oldest);
    }

    public function test_get_largest(): void {
        file_put_contents($this->testDir . '/small.txt', str_repeat('a', 10));
        file_put_contents($this->testDir . '/large.txt', str_repeat('b', 1000));

        $largest = Folder::getLargest($this->testDir);
        if ($largest === null) {
            self::fail('getLargest sollte eine Datei liefern');
        }
        $this->assertStringContainsString('large.txt', $largest);
    }

    public function test_size_throws_exception_for_non_existing_folder(): void {
        $this->expectException(FolderNotFoundException::class);
        Folder::size('/path/to/nonexistent/folder');
    }

    public function test_is_empty_throws_exception_for_non_existing_folder(): void {
        $this->expectException(FolderNotFoundException::class);
        Folder::isEmpty('/path/to/nonexistent/folder');
    }

    public function test_get_newest_returns_null_for_empty_folder(): void {
        $this->assertNull(Folder::getNewest($this->testDir));
    }

    public function test_get_oldest_returns_null_for_empty_folder(): void {
        $this->assertNull(Folder::getOldest($this->testDir));
    }

    public function test_is_blocked_by_open_basedir_with_no_restriction(): void {
        // Wenn open_basedir nicht gesetzt ist, sollte nichts blockiert sein
        $currentOpenBasedir = ini_get('open_basedir');

        if (empty($currentOpenBasedir)) {
            $this->assertFalse(Folder::isBlockedByOpenBasedir('/some/random/path'));
            $this->assertFalse(Folder::isBlockedByOpenBasedir($this->testDir));
        } else {
            // Wenn open_basedir gesetzt ist, sollte das temp-Verzeichnis nicht blockiert sein
            $this->assertFalse(Folder::isBlockedByOpenBasedir($this->testDir));
        }
    }

    public function test_is_blocked_by_open_basedir_with_allowed_path(): void {
        // Test mit temporärem Verzeichnis, das normalerweise erlaubt ist
        $tempDir = sys_get_temp_dir();

        // Das temp-Verzeichnis sollte nicht blockiert sein
        $this->assertFalse(Folder::isBlockedByOpenBasedir($tempDir));
    }

    public function test_exists_returns_false_for_blocked_path(): void {
        // Dieser Test prüft indirekt die open_basedir-Integration in exists()
        $currentOpenBasedir = ini_get('open_basedir');

        if (!empty($currentOpenBasedir)) {
            // Prüfe einen Pfad, der wahrscheinlich nicht in open_basedir ist
            $blockedPath = '/root/somefolder';
            if (Folder::isBlockedByOpenBasedir($blockedPath)) {
                $this->assertFalse(Folder::exists($blockedPath));
            }
        }

        // Standard-Test: Nicht-existierendes Verzeichnis
        $this->assertFalse(Folder::exists('/nonexistent/path/folder'));
    }

    public function test_create_keeps_an_existing_directory(): void {
        file_put_contents($this->testDir . '/inhalt.txt', 'x');
        Folder::create($this->testDir, 0700);

        $this->assertFileExists($this->testDir . '/inhalt.txt');
        $this->assertSame(0755, fileperms($this->testDir) & 0777);
    }

    public function test_create_names_the_reason_when_a_file_blocks_the_path(): void {
        file_put_contents($this->testDir . '/datei', 'x');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('~datei/unter \(mkdir\(\): .+\)$~');
        Folder::create($this->testDir . '/datei/unter', 0755, true);
    }

    /**
     * Mehrere Prozesse legen dieselben Ordner im selben Moment an: Keiner darf daran
     * scheitern, dass ein anderer schneller war.
     */
    public function test_create_survives_other_processes_creating_the_same_directory(): void {
        $script = $this->testDir . '/anlegen.php';
        file_put_contents($script, '<?php
            require $argv[1];
            ERRORToolkit\LoggerRegistry::setLogger(new Psr\Log\NullLogger);
            $errors = 0;
            while (!file_exists($argv[2] . "/los")) { usleep(100); }
            for ($i = 0; $i < 400; $i++) {
                try {
                    CommonToolkit\Helper\FileSystem\Folder::create("$argv[2]/ziel/$i/a/b", 0755, true);
                    $errors += is_dir("$argv[2]/ziel/$i/a/b") ? 0 : 1;
                } catch (Throwable) {
                    $errors++;
                }
            }
            echo $errors;
        ');
        mkdir($this->testDir . '/ziel');
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $processes = $outputs = [];
        foreach (range(1, 4) as $index) {
            $process = proc_open([PHP_BINARY, $script, $autoload, $this->testDir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $processes[$index] = $process;
            $outputs[$index] = $pipes[1];
        }
        usleep(300_000);
        touch($this->testDir . '/los');
        foreach ($processes as $index => $process) {
            $this->assertSame('0', stream_get_contents($outputs[$index]));
            proc_close($process);
        }
    }

    public function test_create_temp_makes_a_fresh_private_directory_and_its_parent(): void {
        $parent = $this->testDir . '/neu/tief';
        $a = Folder::createTemp('job-', 0700, $parent);
        $b = Folder::createTemp('job-', 0700, $parent);

        $this->assertNotSame($a, $b);
        $this->assertDirectoryExists($a);
        $this->assertStringStartsWith($parent . DIRECTORY_SEPARATOR . 'job-', $a);
        $this->assertSame(0700, fileperms($a) & 0777);
    }

    public function test_with_temp_removes_the_directory_with_its_content_even_on_failure(): void {
        $seen = Folder::withTemp(function (string $dir): string {
            file_put_contents($dir . '/a.txt', 'x');
            mkdir($dir . '/sub');
            file_put_contents($dir . '/sub/b.txt', 'y');

            return $dir;
        }, 'w-', $this->testDir);
        $this->assertDirectoryDoesNotExist($seen);

        $kept = null;
        $caught = null;
        try {
            Folder::withTemp(function (string $dir) use (&$kept): void {
                $kept = $dir;
                throw new \RuntimeException('Abbruch');
            }, 'w-', $this->testDir);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $this->assertSame('Abbruch', $caught->getMessage());
        $this->assertNotNull($kept);
        $this->assertDirectoryDoesNotExist($kept);
    }

    // ===== stille Varianten =====

    public function test_try_delete_removes_only_empty_directories(): void {
        $dir = $this->testDir . '/leer';
        mkdir($dir);
        file_put_contents($dir . '/inhalt.txt', 'x');

        $this->assertFalse(Folder::tryDelete($dir));
        $this->assertFileExists($dir . '/inhalt.txt');

        unlink($dir . '/inhalt.txt');
        $this->assertTrue(Folder::tryDelete($dir));
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertFalse(Folder::tryDelete($dir));
    }

    public function test_access_checks_without_logging_give_the_same_answer(): void {
        $file = $this->testDir . '/datei.txt';
        file_put_contents($file, 'x');

        foreach ([$this->testDir => true, $this->testDir . '/fehlt' => false, $file => false] as $path => $expected) {
            $this->assertSame($expected, Folder::isReadable($path, logging: false), $path);
            $this->assertSame($expected, Folder::isWritable($path, logging: false), $path);
        }
    }
}
