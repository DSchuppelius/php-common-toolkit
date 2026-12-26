<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FilePermissionTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Platform;
use ERRORToolkit\Exceptions\FileSystem\FileExistsException;
use Exception;
use Tests\Contracts\BaseTestCase;
use Tests\Support\RecordingFileStreamWrapper;

/**
 * Neue Dateien dürfen auch zwischen Anlegen und chmod nicht für andere lesbar sein:
 * Wer sie in diesem Moment öffnet, behält den Zugriff auf den später geschriebenen
 * Inhalt. Der Stream-Wrapper hält dafür die Reihenfolge der Schritte fest.
 */
class FilePermissionTest extends BaseTestCase {
    private const SCHEME = 'ctkrechte';

    protected function setUp(): void {
        parent::setUp();
        RecordingFileStreamWrapper::reset();
        stream_wrapper_register(self::SCHEME, RecordingFileStreamWrapper::class);
        umask(0022);
    }

    protected function tearDown(): void {
        stream_wrapper_unregister(self::SCHEME);
        parent::tearDown();
    }

    public function test_create_temp_opens_the_file_for_the_owner_only(): void {
        $path = File::createTemp('geheim', 'tmp', null, 0640, self::SCHEME . '://ordner');

        $this->assertSame(['open x umask 0077', 'chmod 0640', 'write geheim'], RecordingFileStreamWrapper::steps($path));
        $this->assertSame(0022, umask());
    }

    public function test_write_with_permissions_opens_the_file_for_the_owner_only(): void {
        $path = self::SCHEME . '://ordner/schluessel';
        File::write($path, 'geheim', 0600);

        $this->assertSame(['open x umask 0077', 'chmod 0600', 'open w umask 0022', 'write geheim'], RecordingFileStreamWrapper::steps($path));
        $this->assertSame(0022, umask());
    }

    public function test_create_writes_the_content_after_the_permissions(): void {
        $path = self::SCHEME . '://ordner/schluessel';
        File::create($path, 0600, 'geheim');

        $this->assertSame(['open x umask 0077', 'chmod 0600', 'write geheim'], RecordingFileStreamWrapper::steps($path));
        $this->assertSame(0022, umask());
    }

    public function test_create_removes_its_file_when_the_permissions_cannot_be_set(): void {
        $path = self::SCHEME . '://ordner/schluessel';
        RecordingFileStreamWrapper::$failChmod = true;

        try {
            File::create($path, 0600, 'geheim');
            $this->fail('Exception erwartet.');
        } catch (Exception $e) {
            $this->assertStringContainsString('0600', $e->getMessage());
        }
        $this->assertSame(['open x umask 0077', 'chmod 0600', 'unlink'], RecordingFileStreamWrapper::steps($path));
        $this->assertSame(0022, umask());
    }

    /** Für Dateien mit vorhersagbarem Namen im gemeinsamen Temp-Ordner, die auch ein anderer Nutzer anlegen kann. */
    public function test_is_owned_by_process(): void {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Windows kennt keine Unix-Rechte.');
        }
        Folder::withTemp(function (string $dir): void {
            file_put_contents($dir . '/eigen', 'x');
            symlink($dir . '/eigen', $dir . '/link');

            foreach ([0600 => true, 0700 => true, 0640 => false, 0604 => false, 0666 => false] as $mode => $exclusive) {
                chmod($dir . '/eigen', $mode);
                $this->assertTrue(File::isOwnedByProcess($dir . '/eigen'));
                $this->assertSame($exclusive, File::isOwnedByProcess($dir . '/eigen', true), decoct($mode));
            }
            $this->assertTrue(File::isOwnedByProcess($dir, true));
            $this->assertFalse(File::isOwnedByProcess($dir . '/link'));
            $this->assertFalse(File::isOwnedByProcess($dir . '/fehlt'));
            $this->assertFalse(File::isOwnedByProcess("nul\0byte"));
            $this->assertSame(fileowner('/') === fileowner($dir), File::isOwnedByProcess('/'));
        }, 'ctk-rechte-');
    }

    public function test_create_sets_content_and_permissions(): void {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Windows kennt keine Unix-Rechte.');
        }
        Folder::withTemp(function (string $dir): void {
            // Mehr Rechte, als die umask zuließe: Es gilt der angeforderte Wert.
            File::create($dir . '/datei', 0666, 'Inhalt');
            $this->assertSame('Inhalt', $this->readFile($dir . '/datei'));
            $this->assertSame('0666', File::permissions($dir . '/datei'));

            $this->expectException(FileExistsException::class);
            File::create($dir . '/datei', 0600, 'anderer Inhalt');
        }, 'ctk-rechte-');
    }
}
