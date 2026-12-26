<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileContentDetectionTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\FileSystem\FileTypes\ZipFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * MIME-Typ und Zeichensatz gehören zum Inhalt, nicht zum Pfad: Liegt unter demselben
 * Pfad etwas Neues, gilt das Neue - gleich, wer es dorthin gelegt hat.
 */
class FileContentDetectionTest extends BaseTestCase {
    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

    private const TEXT = 'Grüße aus Köln, schöne Straße, Übergröße für Änderungen';

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        $this->dir = Folder::createTemp('ctk-inhalt-');
    }

    protected function tearDown(): void {
        Folder::delete($this->dir, true);
        parent::tearDown();
    }

    /** @return array<string, array{callable(string, string): void}> */
    public static function replacements(): array {
        return [
            'copy() von PHP' => [static function (string $source, string $target): void {
                copy($source, $target);
            }],
            'File::move()' => [static function (string $source, string $target): void {
                File::move($source, dirname($target), basename($target));
            }],
            'File::copyStream()' => [static function (string $source, string $target): void {
                File::copyStream($source, $target);
            }],
        ];
    }

    /** @param callable(string, string): void $replace */
    #[DataProvider('replacements')]
    public function test_mime_type_follows_the_content_at_the_path(callable $replace): void {
        $file = $this->dir . '/eingang.bin';
        file_put_contents($file, self::PDF);
        $archive = $this->dir . '/quelle.zip';
        ZipFile::createFromEntries([['archiveName' => 'a.txt', 'content' => 'A']], $archive);

        $this->assertSame('application/pdf', File::mimeType($file));
        $this->assertFalse(ZipFile::isZipFile($file));

        $replace($archive, $file);

        $this->assertSame('application/zip', File::mimeType($file));
        $this->assertTrue(ZipFile::isZipFile($file));
    }

    /** @return array<string, array{callable(string, string): void}> */
    public static function rewrites(): array {
        return [
            'File::write()' => [static function (string $file, string $content): void {
                File::write($file, $content);
            }],
            'File::writeStream()' => [static function (string $file, string $content): void {
                File::writeStream($file, [$content]);
            }],
            'file_put_contents() von PHP' => [static function (string $file, string $content): void {
                file_put_contents($file, $content);
            }],
        ];
    }

    /** @param callable(string, string): void $rewrite */
    #[DataProvider('rewrites')]
    public function test_encoding_follows_the_content_at_the_path(callable $rewrite): void {
        $file = $this->dir . '/import.txt';
        file_put_contents($file, mb_convert_encoding(self::TEXT, 'ISO-8859-1', 'UTF-8'));
        $this->assertReadsText($file);

        $rewrite($file, self::TEXT);

        $this->assertSame('UTF-8', File::chardet($file));
        $this->assertReadsText($file);

        // Und zurück: auch ein Ergebnis aus der Stichprobe darf nicht stehen bleiben.
        $rewrite($file, (string) mb_convert_encoding(self::TEXT, 'ISO-8859-1', 'UTF-8'));

        $this->assertReadsText($file);
    }

    private function assertReadsText(string $file): void {
        $this->assertSame(self::TEXT, File::readAsUtf8($file));
    }

    public function test_encoding_follows_appended_text(): void {
        $file = $this->dir . '/anhang.txt';
        file_put_contents($file, "Kopf\n");
        $this->assertSame('ASCII', File::chardet($file));

        File::append($file, self::TEXT);

        $this->assertSame('UTF-8', File::chardet($file));
    }
}
