<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileReservedNameTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Files, Folder};
use CommonToolkit\Helper\Platform;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Contracts\BaseTestCase;

/**
 * Windows-Gerätenamen (aux.pdf, con.txt) sind außerhalb von Windows gewöhnliche
 * Dateien. Angelegt werden sie nicht, vorhandene sind aber zu sehen, zu lesen und
 * zu löschen - sonst hält der Aufrufer eine Datei für gelöscht, die noch da ist.
 */
class FileReservedNameTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unter Windows lassen sich solche Dateien nicht anlegen.');
        }
        $this->dir = Folder::createTemp('ctk-geraet-');
    }

    protected function tearDown(): void {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    #[TestWith(['aux.pdf'])]
    #[TestWith(['con.txt'])]
    #[TestWith(['NUL'])]
    #[TestWith(['com1.csv'])]
    public function test_existing_file_is_visible_readable_and_deletable(string $name): void {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, "Inhalt\n");

        $this->assertTrue(File::exists($file));
        $this->assertTrue(File::isFile($file));
        $this->assertFalse(File::isLink($file));
        $this->assertTrue(Files::exists([$file]));
        $this->assertTrue(File::isReadable($file));
        $this->assertSame("Inhalt\n", File::read($file));
        $this->assertSame(7, File::size($file));
        $this->assertSame('text/plain', File::mimeType($file));

        File::delete($file);

        $this->assertFileDoesNotExist($file);
        $this->assertFalse(File::exists($file));
    }

    public function test_link_with_reserved_name_is_a_link(): void {
        symlink($this->dir, $this->dir . '/aux');

        $this->assertTrue(File::isLink($this->dir . '/aux'));
    }

    public function test_folder_with_reserved_name_is_visible_and_deletable(): void {
        $folder = $this->dir . '/aux';
        mkdir($folder);
        file_put_contents($folder . '/con.txt', 'x');

        $this->assertTrue(Folder::exists($folder));
        $this->assertTrue(Folder::isDirectory($folder));
        $this->assertTrue(Folder::isReadable($folder));
        $this->assertTrue(Folder::isReadable($folder, false));
        $this->assertTrue(Folder::isWritable($folder));
        $this->assertTrue(Folder::isWritable($folder, false));
        $this->assertSame([$folder . '/con.txt'], Files::get($folder));

        Folder::delete($folder, true);

        $this->assertDirectoryDoesNotExist($folder);
    }

    public function test_clean_leaves_nothing_behind(): void {
        file_put_contents($this->dir . '/con.txt', 'x');
        file_put_contents($this->dir . '/a.txt', 'x');
        mkdir($this->dir . '/prn');
        file_put_contents($this->dir . '/prn/nul.csv', 'x');

        Folder::clean($this->dir);

        $this->assertSame(['.', '..'], scandir($this->dir));
    }

    /** Anlegen bleibt gesperrt: Windows könnte die Datei nicht öffnen. */
    public function test_reserved_names_are_still_refused_as_target(): void {
        $source = $this->dir . '/quelle.txt';
        file_put_contents($source, 'neu');
        $existing = $this->dir . '/aux.txt';
        file_put_contents($existing, 'alt');
        symlink($source, $this->dir . '/prn.txt');

        $attempts = [
            fn () => File::write($this->dir . '/con.txt', 'x'),
            fn () => File::create($this->dir . '/con.txt'),
            fn () => File::touch($this->dir . '/con.txt'),
            fn () => File::append($existing, 'x'),
            fn () => File::copy($source, $existing),
            fn () => File::copy($existing, $this->dir . '/prn.txt'),
            fn () => File::rename($source, $this->dir . '/con.txt'),
            fn () => File::move($source, $this->dir, 'con.txt'),
            fn () => Folder::create($this->dir . '/aux'),
        ];
        foreach ($attempts as $number => $attempt) {
            try {
                $attempt();
                $this->fail("Versuch $number: InvalidArgumentException erwartet.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('alt', $this->readFile($existing));
        $this->assertSame('neu', $this->readFile($source));
        $this->assertFileDoesNotExist($this->dir . '/con.txt');
    }
}
