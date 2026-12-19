<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : SyntheticMboxStream.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Support;

/**
 * Stream-Wrapper, der eine mbox-Datei beliebiger Größe erst beim Lesen erzeugt,
 * damit ein Test große Eingaben ohne Datei und ohne den ganzen Inhalt im
 * Speicher prüfen kann. Ort: `synthetic-mbox://<nachrichten>/<zeilen>`; jede
 * Zeile hat 998 Zeichen, die erste Textzeile ist mboxrd-gequotet.
 */
final class SyntheticMboxStream {
    public const SCHEME = 'synthetic-mbox';

    /** @var resource|null vom Stream-Wrapper-Protokoll gesetzt */
    public $context;

    private int $messages = 0;

    private int $lines = 0;

    private int $current = 0;

    private string $pending = '';

    public static function register(): void {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    /** Größe des Rohtexts einer Nachricht, wie der Leser ihn liefert. */
    public static function rawSize(int $number, int $lines): int {
        return strlen(self::headers($number)) + strlen("From Zeile 0\n") + ($lines - 1) * 999;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
        $parts = parse_url($path);
        $this->messages = (int) ($parts['host'] ?? 0);
        $this->lines = max(1, (int) trim($parts['path'] ?? '1', '/'));

        return true;
    }

    public function stream_read(int $count): string {
        while (strlen($this->pending) < $count && $this->current < $this->messages) {
            $this->pending .= $this->message(++$this->current);
        }
        $chunk = substr($this->pending, 0, $count);
        $this->pending = substr($this->pending, strlen($chunk));

        return $chunk;
    }

    public function stream_eof(): bool {
        return $this->pending === '' && $this->current >= $this->messages;
    }

    /** @return array<int|string, int> */
    public function stream_stat(): array {
        return [];
    }

    private function message(int $number): string {
        return "From absender{$number}@example.invalid Mon Jan  4 08:00:00 2027\n"
            . self::headers($number)
            . ">From Zeile 0\n"
            . str_repeat(str_repeat('x', 998) . "\n", $this->lines - 1)
            . "\n";
    }

    private static function headers(int $number): string {
        return "From: absender{$number}@example.invalid\nSubject: Nachricht {$number}\n\n";
    }
}
