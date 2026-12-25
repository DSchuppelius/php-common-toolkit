<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MediaHelperWhisperLogTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper\Media;

use CommonToolkit\Entities\Executables\ShellResult;
use CommonToolkit\Helper\FileSystem\Folder;
use CommonToolkit\Helper\Media\MediaHelper;
use CommonToolkit\Helper\Platform;
use ERRORToolkit\LoggerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use Stringable;
use Tests\Contracts\BaseTestCase;

/**
 * Whisper schreibt jedes erkannte Segment nach stdout. Bricht der Lauf danach
 * ab, darf der gesprochene Text in keiner Protokollzeile stehen (Nachscan
 * 25.12.2026, N4-19). Eine Attrappe spielt Whisper samt Segmentausgabe.
 */
class MediaHelperWhisperLogTest extends BaseTestCase {
    private const SPOKEN = 'Diktat fuer Erika Muster';

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (Platform::isWindows()) {
            $this->markTestSkipped('Die Attrappe ist ein sh-Skript.');
        }
        $this->dir = sys_get_temp_dir() . '/whisper-log-' . bin2hex(random_bytes(4));
        Folder::create($this->dir);
    }

    protected function tearDown(): void {
        if (isset($this->dir)) {
            Folder::delete($this->dir, true);
        }
        parent::tearDown();
    }

    /** @return array<string, array{string, float, list<string>}> */
    public static function failures(): array {
        $trace = "printf 'Traceback (most recent call last):\\nRuntimeError: No space left on device\\n' >&2";

        return [
            'Abbruch' => ["$trace; exit 1", 20.0, ['Whisper-Transkription fehlgeschlagen (Code 1)', 'No space left on device']],
            'Ende ohne Ausgabedatei' => ["$trace; exit 0", 20.0, ['Whisper hat keine Ausgabedatei erstellt', 'No space left on device']],
            'Zeitgrenze' => ['exec sleep 5', 0.5, ['Whisper-Transkription fehlgeschlagen (Code 124)', 'Zeitgrenze 0.5 s ueberschritten']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('failures')]
    public function test_a_failed_run_logs_the_reason_but_not_the_spoken_text(string $ending, float $timeout, array $expected): void {
        [$result, $log] = $this->transcribe($ending, $timeout);

        $this->assertNull($result);
        foreach ($expected as $part) {
            $this->assertStringContainsString($part, $log);
        }
        $this->assertStringNotContainsString(self::SPOKEN, $log);
    }

    public function test_a_successful_run_returns_the_text_and_does_not_log_it(): void {
        [$result, $log] = $this->transcribe("printf '%s\\n' '" . self::SPOKEN . "' > '{$this->dir}/ansage.txt'", 20.0);

        $this->assertSame(self::SPOKEN, $result);
        $this->assertStringNotContainsString(self::SPOKEN, $log);
        // Schon die Ausgabe der Segmente ist abgeschaltet
        $this->assertStringContainsString('--verbose False', (string) file_get_contents($this->dir . '/argv'));
    }

    public function test_error_tail_keeps_the_last_filled_lines(): void {
        $result = new ShellResult(1, 'stdout', "eins\n\n 10%|#\r 20%|##\r\nzwei  \n" . str_repeat('x', 12) . "\n", false, 0.1);

        $this->assertSame(" 20%|##\nzwei\nxxxxxxxxxx ...", $result->errorTail(3, 10));
        $this->assertSame('', (new ShellResult(0, 'stdout', "\n \n", false, 0.1))->errorTail());
    }

    /** @return array{?string, string} Ergebnis und alle Protokollzeilen, auch DEBUG */
    private function transcribe(string $ending, float $timeout): array {
        $script = $this->dir . '/whisper';
        file_put_contents($script, "#!/bin/sh\nprintf '%s ' \"\$@\" > '{$this->dir}/argv'\nprintf '[00:00.000 --> 00:02.000]  %s\\n' '" . self::SPOKEN . "'\n$ending\n");
        chmod($script, 0700);

        $logger = new class extends AbstractLogger {
            public string $lines = '';

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->lines .= $level . ': ' . $message . ' ' . json_encode($context) . "\n";
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $result = (new ReflectionMethod(MediaHelper::class, 'runWhisper'))
                ->invoke(null, $script, $this->dir . '/ansage.wav', $this->dir, 'base', '', 'auto', 'transcribe', 'cpu', 'txt', $timeout);
        } finally {
            LoggerRegistry::resetLogger();
        }

        return [$result, $logger->lines];
    }
}
