<?php
/*
 * Created on   : Thu Apr 03 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BaseTestCase.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Contracts;

use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\LoggerRegistry;
use ERRORToolkit\Traits\ErrorLog;
use PHPUnit\Framework\TestCase;

abstract class BaseTestCase extends TestCase {
    use ErrorLog;

    protected function setUp(): void {
        parent::setUp();

        LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
    }

    /**
     * Liest eine Datei als String und schlägt fehl, wenn sie nicht lesbar ist.
     * Vermeidet `string|false`-Verkettungen in den Tests.
     */
    protected function readFile(string $path): string {
        $content = file_get_contents($path);
        if ($content === false) {
            self::fail("Datei nicht lesbar: $path");
        }
        return $content;
    }

    /**
     * Prüft lineare Laufzeit am Verhältnis zweier Größen: Achtfache Eingabe
     * darf nicht viel mehr als achtmal so lange rechnen, quadratisch wäre es
     * das Vierundsechzigfache. Eine feste Zahl von Sekunden hinge am Rechner.
     *
     * @template TInput
     * @template TResult
     *
     * @param callable(int): TInput $input Eingabe der verlangten Größe, nicht mitgemessen.
     * @param callable(TInput): TResult $work
     * @return TResult Ergebnis für die volle Größe.
     */
    protected static function assertLinearTime(int $size, callable $input, callable $work): mixed {
        $measure = static function (mixed $data) use ($work): array {
            $start = self::cpuSeconds();
            $result = $work($data);

            return [self::cpuSeconds() - $start, $result];
        };

        $small = $input(intdiv($size, 8));
        $data = $input($size);
        // Der kürzeste von mehreren Läufen: Störungen verlängern nur.
        $base = min($measure($small)[0], $measure($small)[0], $measure($small)[0]);
        // Unter 2 ms wäre das Verhältnis Rauschen.
        $limit = 24 * max($base, 0.002);
        [$seconds, $result] = $measure($data);
        for ($retry = 0; $seconds >= $limit && $seconds < 2 * $limit && $retry < 2; $retry++) {
            $seconds = min($seconds, $measure($data)[0]);
        }
        self::assertLessThan($limit, $seconds, sprintf('Achtfache Eingabe, %.0f-fache Rechenzeit (%.4f s, %.4f s).', $seconds / max($base, 1e-6), $base, $seconds));

        return $result;
    }

    /**
     * Rechenzeit dieses Prozesses in Sekunden. Die Uhr liefe auf einem
     * ausgelasteten Rechner weiter.
     */
    protected static function cpuSeconds(): float {
        $usage = getrusage();
        if ($usage === false) {
            self::markTestSkipped('getrusage() liefert keine Rechenzeit.');
        }

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }
}
