<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RecordingFileStreamWrapper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Support;

/**
 * Stream-Wrapper im Speicher, der festhält, in welcher Reihenfolge und unter welcher
 * umask Dateien geöffnet, mit Rechten versehen und beschrieben werden.
 */
class RecordingFileStreamWrapper {
    /** @var resource|null */
    public $context;

    public static bool $failChmod = false;

    /** @var array<string, string> Inhalt je Pfad */
    private static array $files = [];

    /** @var array<string, list<string>> Schritte je Pfad */
    private static array $steps = [];

    private string $path = '';

    public static function reset(): void {
        self::$files = self::$steps = [];
        self::$failChmod = false;
    }

    /** @return list<string> */
    public static function steps(string $path): array {
        return self::$steps[$path] ?? [];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
        $mode = rtrim($mode, 'bt');
        if ($mode === 'x' && isset(self::$files[$path])) {
            return false;
        }
        $this->path = $path;
        self::$files[$path] = '';
        self::$steps[$path][] = sprintf('open %s umask %04o', $mode, umask());

        return true;
    }

    public function stream_write(string $data): int {
        if ($data !== '') {
            self::$steps[$this->path][] = 'write ' . $data;
            self::$files[$this->path] .= $data;
        }

        return strlen($data);
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool {
        if ($option !== STREAM_META_ACCESS || !is_int($value)) {
            return false;
        }
        self::$steps[$path][] = sprintf('chmod %04o', $value);

        return !self::$failChmod;
    }

    public function unlink(string $path): bool {
        self::$steps[$path][] = 'unlink';
        unset(self::$files[$path]);

        return true;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false {
        return isset(self::$files[$path]) ? ['mode' => 0100600, 'size' => strlen(self::$files[$path])] : false;
    }

    /** @return array<string, int> */
    public function stream_stat(): array {
        return ['mode' => 0100600, 'size' => strlen(self::$files[$this->path])];
    }

    public function stream_flush(): bool {
        return true;
    }

    public function stream_close(): void {}
}
