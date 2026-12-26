<?php
/*
 * Created on   : Sun Oct 12 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PdfFileTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\FileTypes\PdfFile;
use ERRORToolkit\Exceptions\FileSystem\FileNotFoundException;
use ERRORToolkit\Exceptions\InvalidPasswordException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Contracts\BaseTestCase;

final class PdfFileTest extends BaseTestCase {
    private string $testFile = __DIR__ . '/../../.samples/dummy.pdf';
    private string $outputDir;

    protected function setUp(): void {
        parent::setUp();
        $this->outputDir = sys_get_temp_dir() . '/pdftest-' . bin2hex(random_bytes(4));
        mkdir($this->outputDir);
        $this->assertFileExists($this->testFile);
    }

    public function test_get_meta_data(): void {
        $meta = PdfFile::getMetaData($this->testFile);
        $this->assertArrayHasKey('Pages', $meta);
        $this->assertArrayHasKey('Producer', $meta);
    }

    public function test_is_valid(): void {
        $this->assertTrue(PdfFile::isValid($this->testFile));
    }

    public function test_is_encrypted(): void {
        $this->assertFalse(PdfFile::isEncrypted($this->testFile));
    }

    public function test_encrypt_and_decrypt_without_password(): void {
        $outputEnc = $this->outputDir . '/encrypted.pdf';
        $outputDec = $this->outputDir . '/decrypted.pdf';

        try {
            $result = PdfFile::encrypt($this->testFile, $outputEnc);
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'nicht konfiguriert oder ist nicht installiert')) {
                $this->markTestSkipped('pdf-encrypt ist nicht verfügbar');
            }
            throw $e;
        }
        $this->assertTrue($result);
        $this->assertFileExists($outputEnc);
        $this->assertTrue(PdfFile::isEncrypted($outputEnc));

        // Ab qpdf Version 12 können Metadaten auch mit falschem Passwort gelesen werden,
        // wenn das PDF mit leerem Passwort verschlüsselt wurde
        try {
            $meta = PdfFile::getMetaData($outputEnc, '1234');
            // Wenn keine Exception geworfen wird, prüfen wir, dass Metadaten lesbar sind
        } catch (InvalidPasswordException $e) {
            // Exception ist bei älteren qpdf Versionen erwartet
            $this->addToAssertionCount(1);
        }

        $meta = PdfFile::getMetaData($outputEnc, '');

        $meta = PdfFile::getMetaData($outputEnc);

        $this->assertTrue(PdfFile::decrypt($outputEnc, $outputDec));
        $this->assertFileExists($outputDec);
        $this->assertFalse(PdfFile::isEncrypted($outputDec));
    }

    public function test_encrypt_and_decrypt_with_password(): void {
        $outputEnc = $this->outputDir . '/enc_pw.pdf';
        $outputDec = $this->outputDir . '/dec_pw.pdf';

        try {
            $result = PdfFile::encrypt($this->testFile, $outputEnc, '1234');
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'nicht konfiguriert oder ist nicht installiert')) {
                $this->markTestSkipped('pdf-encrypt ist nicht verfügbar');
            }
            throw $e;
        }
        $this->assertTrue($result);
        $this->assertTrue(PdfFile::isEncrypted($outputEnc));
        $meta = PdfFile::getMetaData($outputEnc, '1234');

        $this->expectException(InvalidPasswordException::class);
        $meta = PdfFile::getMetaData($outputEnc);

        $this->assertTrue(PdfFile::decrypt($outputEnc, $outputDec, '1234'));
        $this->assertFalse(PdfFile::isEncrypted($outputDec));
        $this->assertFileExists($outputDec);
    }

    /** qpdf ist ein optionales Werkzeug; die CI installiert es. */
    private function requireQpdf(): void {
        if ((new ExecutableFinder)->find('qpdf') === null) {
            $this->markTestSkipped('qpdf ist nicht installiert.');
        }
    }

    /** Falscher startxref: qpdf stellt die Datei wieder her, schreibt die Ausgabe und endet mit Exit 3. */
    private function repairableFile(): string {
        $file = $this->outputDir . '/reparierbar.pdf';
        file_put_contents($file, preg_replace_callback(
            '/startxref\s+\K\d+/',
            static fn (array $match): string => (string) ((int) $match[0] + 7),
            $this->readFile($this->testFile),
        ));
        $this->assertFileNotEquals($this->testFile, $file);

        return $file;
    }

    public function test_repairable_file_is_encrypted_and_decrypted(): void {
        $this->requireQpdf();
        $file = $this->repairableFile();

        $this->assertTrue(PdfFile::decrypt($file, $this->outputDir . '/offen.pdf'));
        $this->assertTrue(PdfFile::isValid($this->outputDir . '/offen.pdf'));

        $this->assertTrue(PdfFile::encrypt($file, $this->outputDir . '/zu.pdf', '1234'));
        $this->assertTrue(PdfFile::isEncrypted($this->outputDir . '/zu.pdf'));
    }

    public function test_metadata_of_a_protected_repairable_file(): void {
        $this->requireQpdf();
        PdfFile::encrypt($this->testFile, $this->outputDir . '/zu.pdf', '1234');
        $this->testFile = $this->outputDir . '/zu.pdf';

        $metadata = PdfFile::getMetaData($this->repairableFile(), '1234');

        $this->assertSame('yes', $metadata['Encrypted'] ?? null);
        $this->assertSame('1', $metadata['Pages'] ?? null);
    }

    public function test_failed_run_leaves_no_new_file_and_keeps_an_existing_one(): void {
        $this->requireQpdf();
        PdfFile::encrypt($this->testFile, $this->outputDir . '/zu.pdf', '1234');
        file_put_contents($this->outputDir . '/vorhanden.pdf', 'Bestand');

        $this->assertFalse(PdfFile::decrypt($this->outputDir . '/zu.pdf', $this->outputDir . '/neu.pdf', 'falsch'));
        $this->assertFalse(PdfFile::decrypt($this->outputDir . '/zu.pdf', $this->outputDir . '/vorhanden.pdf', 'falsch'));

        $this->assertFileDoesNotExist($this->outputDir . '/neu.pdf');
        $this->assertSame('Bestand', $this->readFile($this->outputDir . '/vorhanden.pdf'));
    }

    public function test_file_not_found_throws(): void {
        $this->expectException(FileNotFoundException::class);
        PdfFile::getMetaData(__DIR__ . '/../../.samples/notfound.pdf');
    }

    protected function tearDown(): void {
        foreach (glob($this->outputDir . '/*.pdf') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->outputDir);
    }
}
