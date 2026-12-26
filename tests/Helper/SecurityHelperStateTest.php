<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : SecurityHelperStateTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\SecurityHelper;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Platform;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

/**
 * CSRF-Geheimnis und Ratenbegrenzung liegen unter vorhersagbarem Namen im gemeinsamen
 * Temp-Ordner: Was ein anderer Nutzer dort ablegt, darf nicht gelten, und gleichzeitige
 * Prozesse dürfen einander nicht überholen.
 */
class SecurityHelperStateTest extends BaseTestCase {
    private const PLANTED = 'untergeschobenes-geheimnis-0123456789';

    private string $csrfFile;

    private string|false $configured = false;

    protected function setUp(): void {
        parent::setUp();
        if (Platform::isWindows()) {
            $this->markTestSkipped('Windows kennt keine Unix-Rechte.');
        }
        $this->configured = getenv('CSRF_SECRET');
        putenv('CSRF_SECRET');
        $directory = dirname((string) (new ReflectionClass(SecurityHelper::class))->getFileName());
        $this->csrfFile = sys_get_temp_dir() . '/csrf-secret-' . hash('sha256', $directory) . '.key';
        $this->forgetSecret();
        File::tryDelete($this->csrfFile);
    }

    protected function tearDown(): void {
        if (isset($this->csrfFile)) {
            File::tryDelete($this->csrfFile);
            $this->forgetSecret();
            if ($this->configured !== false) {
                putenv('CSRF_SECRET=' . $this->configured);
            }
        }
        parent::tearDown();
    }

    /** Wie ein neuer Prozess: Das Geheimnis kommt wieder aus der Datei. */
    private function forgetSecret(): void {
        (new ReflectionProperty(SecurityHelper::class, 'csrfSecret'))->setValue(null, null);
    }

    private function isValidWithSecret(string $token, string $secret): bool {
        SecurityHelper::setCsrfSecret($secret);
        try {
            return SecurityHelper::validateCsrfToken($token, 'sitzung');
        } finally {
            $this->forgetSecret();
        }
    }

    public function test_generated_secret_is_kept_in_a_private_file(): void {
        $token = SecurityHelper::generateCsrfToken('sitzung');
        $this->assertSame('0600', File::permissions($this->csrfFile));

        $this->forgetSecret();

        $this->assertTrue(SecurityHelper::validateCsrfToken($token, 'sitzung'));
        $this->assertTrue($this->isValidWithSecret($token, $this->readFile($this->csrfFile)));
        $this->assertSame([], $this->leftoverSecretFiles());
    }

    #[TestWith([0644])]
    #[TestWith([0620])]
    public function test_secret_file_open_to_others_is_replaced(int $mode): void {
        file_put_contents($this->csrfFile, self::PLANTED);
        chmod($this->csrfFile, $mode);

        $token = SecurityHelper::generateCsrfToken('sitzung');

        $this->assertFalse($this->isValidWithSecret($token, self::PLANTED));
        $this->assertSame('0600', File::permissions($this->csrfFile));
        $this->assertTrue($this->isValidWithSecret($token, $this->readFile($this->csrfFile)));
    }

    public function test_linked_secret_file_is_not_used(): void {
        Folder::withTemp(function (string $dir): void {
            file_put_contents($dir . '/fremd', self::PLANTED);
            chmod($dir . '/fremd', 0600);
            symlink($dir . '/fremd', $this->csrfFile);

            $token = SecurityHelper::generateCsrfToken('sitzung');

            $this->assertFalse($this->isValidWithSecret($token, self::PLANTED));
            $this->assertSame(self::PLANTED, $this->readFile($dir . '/fremd'));
        }, 'ctk-csrf-');
    }

    /** Ohne Ablage gilt das Geheimnis wenigstens in diesem Prozess. */
    public function test_blocked_secret_file_falls_back_to_the_process(): void {
        mkdir($this->csrfFile);
        try {
            $token = SecurityHelper::generateCsrfToken('sitzung');

            $this->assertTrue(SecurityHelper::validateCsrfToken($token, 'sitzung'));
            $this->assertSame([], $this->leftoverSecretFiles());
        } finally {
            rmdir($this->csrfFile);
        }
    }

    /**
     * Zwischendateien beim Anlegen des Geheimnisses. Die Schlüsseldateien
     * anderer Installationen desselben Rechners (Name nach deren Pfad) zählen nicht.
     *
     * @return list<string>
     */
    private function leftoverSecretFiles(): array {
        return array_values(array_filter(
            glob(sys_get_temp_dir() . '/csrf-secret-*') ?: [],
            static fn (string $file): bool => preg_match('/csrf-secret-[0-9a-f]{64}\.key$/D', $file) !== 1
        ));
    }

    private function rateLimitFile(string $identifier): string {
        return sys_get_temp_dir() . '/rate_limit_' . hash('sha256', $identifier . '_default') . '.tmp';
    }

    public function test_rate_limit_state_is_private_and_expires(): void {
        $identifier = uniqid('nutzer');
        try {
            $this->assertTrue(SecurityHelper::checkRateLimit($identifier, 2, 60));
            $this->assertSame('0600', File::permissions($this->rateLimitFile($identifier)));
            $this->assertTrue(SecurityHelper::checkRateLimit($identifier, 2, 60));
            $this->assertFalse(SecurityHelper::checkRateLimit($identifier, 2, 60));

            // Zwei Versuche von vor zwei Minuten, so auch von früheren Fassungen geschrieben.
            file_put_contents($this->rateLimitFile($identifier), json_encode(['1' => time() - 120, '2' => time() - 120]));
            chmod($this->rateLimitFile($identifier), 0664);

            $this->assertTrue(SecurityHelper::checkRateLimit($identifier, 2, 60));
            $this->assertSame('0600', File::permissions($this->rateLimitFile($identifier)));
        } finally {
            File::tryDelete($this->rateLimitFile($identifier));
        }
    }

    #[TestWith([''])]
    #[TestWith(['[17'])]
    #[TestWith(['"text"'])]
    #[TestWith(['["kein Zeitpunkt"]'])]
    public function test_unreadable_rate_limit_state_denies_for_one_window(string $state): void {
        $identifier = uniqid('nutzer');
        try {
            $this->assertTrue(SecurityHelper::checkRateLimit($identifier, 2, 60));
            file_put_contents($this->rateLimitFile($identifier), $state);

            $this->assertFalse(SecurityHelper::checkRateLimit($identifier, 2, 60));
            $this->assertFalse(SecurityHelper::checkRateLimit($identifier, 2, 60));

            // Danach zählt sie wieder: Ein Zeitfenster von null Sekunden ist sofort vorbei.
            $this->assertTrue(SecurityHelper::checkRateLimit($identifier, 2, 0));
        } finally {
            File::tryDelete($this->rateLimitFile($identifier));
        }
    }

    public function test_linked_rate_limit_state_denies_and_stays_untouched(): void {
        $identifier = uniqid('nutzer');
        Folder::withTemp(function (string $dir) use ($identifier): void {
            file_put_contents($dir . '/fremd', '[]');
            symlink($dir . '/fremd', $this->rateLimitFile($identifier));
            try {
                $this->assertFalse(SecurityHelper::checkRateLimit($identifier, 2, 60));
                $this->assertSame('[]', $this->readFile($dir . '/fremd'));
            } finally {
                File::tryDelete($this->rateLimitFile($identifier));
            }
        }, 'ctk-rate-');
    }

    public function test_parallel_processes_share_one_limit(): void {
        $identifier = uniqid('nutzer');
        $script = 'require $argv[1];
            ERRORToolkit\LoggerRegistry::setLogger(new Psr\Log\NullLogger);
            while (!file_exists($argv[2])) { usleep(100); }
            $allowed = 0;
            for ($i = 0; $i < 25; $i++) {
                $allowed += CommonToolkit\Helper\Data\SecurityHelper::checkRateLimit($argv[3], 60, 600) ? 1 : 0;
            }
            echo $allowed;';
        Folder::withTemp(function (string $dir) use ($identifier, $script): void {
            $processes = [];
            foreach (range(1, 6) as $index) {
                $processes[$index] = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $dir . '/los', $identifier], null, null, null, 60.0);
                $processes[$index]->start();
            }
            usleep(500_000);
            touch($dir . '/los');

            $allowed = 0;
            foreach ($processes as $process) {
                $process->wait();
                $this->assertMatchesRegularExpression('/^\d+$/', $process->getOutput(), $process->getErrorOutput());
                $allowed += (int) $process->getOutput();
            }
            File::tryDelete($this->rateLimitFile($identifier));

            $this->assertSame(60, $allowed);
        }, 'ctk-rate-');
    }
}
