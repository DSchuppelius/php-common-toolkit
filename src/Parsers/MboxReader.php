<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MboxReader.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Entities\Mail\MboxEntry;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Helper\FileSystem\File;
use DateTimeImmutable;
use DateTimeZone;
use ERRORToolkit\Exceptions\FileSystem\FileNotFoundException;
use ERRORToolkit\Exceptions\FileSystemException;
use ERRORToolkit\Traits\ErrorLog;
use Generator;
use InvalidArgumentException;

/**
 * Zerlegt eine mbox-Datei (RFC 4155) in einzelne Nachrichten, die
 * {@see EmlMessageParser::fromString()} danach liest. Der Leser streamt: er
 * liest Stücke von höchstens 64 KiB und hält nur die laufende Nachricht im
 * Speicher, Exporte mit mehreren GB sind also kein Problem.
 *
 * Trennzeile ist eine Zeile, die mit "From " beginnt, am Anfang der Datei
 * (BOM und Leerzeilen davor werden übergangen) oder nach einer Leerzeile. Diese
 * Leerzeile gehört zur Trennung und fehlt im Rohtext, ebenso die letzte
 * Leerzeile der Datei. LF und CRLF bleiben, wie sie gelesen wurden.
 *
 * Quoting nach mboxrd: Eine Zeile `^>+From ` verliert ein ">". Thunderbird
 * schreibt seit Version 122 so (Mozilla-Bug 1719121, MboxMsgOutputStream),
 * Google Takeout nach Beobachtung auch. Bei mboxo-Schreibern (ältere
 * Thunderbird-Versionen, mutt, Pythons mailbox) stimmt die Rücknahme ebenso;
 * nur eine Zeile, die schon im Original mit ">From " begann, verliert dort ein
 * Zeichen.
 *
 * Content-Length (mboxcl, mboxcl2) wird bewusst nicht ausgewertet: Die
 * Kopfzeile stammt aus der Nachricht, also vom Absender, und könnte die
 * folgenden Nachrichten verschlucken. mboxcl2 (etwa Dovecots Ablage) quotet
 * nicht; eine Textzeile "From " nach einer Leerzeile trennt dort falsch: Die
 * Nachricht davor endet zu früh, das Bruchstück scheitert im EmlMessageParser
 * an der fehlenden Kopfzeile.
 * MMDF wird nicht gelesen.
 *
 * Grenzen: Eine Nachricht über `maxMessageBytes` wird übersprungen und
 * gemeldet ({@see MboxEntry::isSkipped()}, Warnung im Log), damit eine große
 * Mail nicht den Umstieg eines ganzen Archivs abbricht. Mehr als `maxMessages`
 * Nachrichten wirft {@see DocumentLimitExceededException} (`entries`), sobald
 * die nächste Trennzeile kommt; die ersten `maxMessages` sind dann geliefert.
 * Meldungen nennen nur Nummer und Byte-Position, nie Betreff oder Adressen.
 *
 * @example
 * ```php
 * foreach (MboxReader::fromFile('archiv.mbox') as $entry) {
 *     if ($entry->isSkipped()) {
 *         continue; // Nummer, Position und Größe melden
 *     }
 *     $message = EmlMessageParser::fromString((string) $entry->getRaw(), documentName: 'archiv.mbox#' . $entry->getNumber());
 * }
 * ```
 */
final class MboxReader {
    use ErrorLog;

    /** Vorgabe für die größte Nachricht (50 MiB, wie die Dateigrenze des EmlMessageParser). */
    public const DEFAULT_MAX_MESSAGE_BYTES = 50 * 1024 * 1024;

    /** Vorgabe für die Anzahl der Nachrichten einer Datei. */
    public const DEFAULT_MAX_MESSAGES = 100000;

    /** Längstes Stück, das auf einmal gelesen wird; längere Zeilen kommen in mehreren Stücken. */
    private const CHUNK_BYTES = 65536;

    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    private int $number = 0;

    /** Position der Trennzeile der laufenden Nachricht; null vor der ersten. */
    private ?int $offset = null;

    private ?string $sender = null;

    private ?DateTimeImmutable $date = null;

    private string $buffer = '';

    private int $size = 0;

    private function __construct(
        private readonly int $maxMessageBytes,
        private readonly int $maxMessages,
        private readonly ?string $documentName,
    ) {}

    /**
     * Liest eine mbox-Datei. Die Datei wird sofort geöffnet, gelesen wird erst
     * beim Durchlaufen.
     *
     * @param int $maxMessageBytes Größte Nachricht in Byte (> 0); größere werden übersprungen.
     * @param int $maxMessages     Höchstzahl der Nachrichten (> 0).
     * @return Generator<int, MboxEntry, mixed, void>
     * @throws InvalidArgumentException Bei ungültigen Grenzen.
     * @throws FileNotFoundException    Wenn die Datei fehlt oder nicht lesbar ist.
     */
    public static function fromFile(string $path, int $maxMessageBytes = self::DEFAULT_MAX_MESSAGE_BYTES, int $maxMessages = self::DEFAULT_MAX_MESSAGES): Generator {
        self::assertLimits($maxMessageBytes, $maxMessages);
        $stream = File::openStream($path, 'rb');
        if (!is_resource($stream)) {
            self::logErrorAndThrow(FileNotFoundException::class, 'mbox-Datei nicht lesbar: ' . basename($path));
        }
        $reader = new self($maxMessageBytes, $maxMessages, basename($path));

        return $reader->split(self::streamPieces($stream, true, $reader->label()));
    }

    /**
     * Liest aus einem geöffneten Stream ab seiner aktuellen Position (dort
     * beginnen auch die Byte-Positionen); der Aufrufer schließt ihn.
     *
     * @param resource    $stream
     * @param string|null $documentName Name für Meldungen und Exceptions (nie ein Serverpfad).
     * @return Generator<int, MboxEntry, mixed, void>
     * @throws InvalidArgumentException Bei ungültigen Grenzen oder ohne Stream.
     */
    public static function fromStream(mixed $stream, int $maxMessageBytes = self::DEFAULT_MAX_MESSAGE_BYTES, int $maxMessages = self::DEFAULT_MAX_MESSAGES, ?string $documentName = null): Generator {
        self::assertLimits($maxMessageBytes, $maxMessages);
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            self::logErrorAndThrow(InvalidArgumentException::class, 'MboxReader::fromStream erwartet einen geöffneten Stream.');
        }
        $reader = new self($maxMessageBytes, $maxMessages, $documentName);

        return $reader->split(self::streamPieces($stream, false, $reader->label()));
    }

    /**
     * Wie {@see fromStream()}, aber aus Bytes im Speicher (ohne Kopie).
     *
     * @param string|null $documentName Name für Meldungen und Exceptions (nie ein Serverpfad).
     * @return Generator<int, MboxEntry, mixed, void>
     * @throws InvalidArgumentException Bei ungültigen Grenzen.
     */
    public static function fromString(string $bytes, int $maxMessageBytes = self::DEFAULT_MAX_MESSAGE_BYTES, int $maxMessages = self::DEFAULT_MAX_MESSAGES, ?string $documentName = null): Generator {
        self::assertLimits($maxMessageBytes, $maxMessages);

        return (new self($maxMessageBytes, $maxMessages, $documentName))->split(self::stringPieces($bytes));
    }

    // ========================================================================
    // Zerlegen
    // ========================================================================

    /**
     * @param iterable<string> $pieces Zeilen bzw. Stücke überlanger Zeilen
     * @return Generator<int, MboxEntry, mixed, void>
     * @throws DocumentLimitExceededException Bei mehr als maxMessages Nachrichten.
     * @throws MalformedDocumentException     Wenn vor dem Inhalt keine Trennzeile steht.
     */
    private function split(iterable $pieces): Generator {
        $position = 0;
        $atLineStart = true;
        // Rest einer Trennzeile, die länger als ein Stück ist.
        $inEnvelope = false;
        // Eine Leerzeile wird zurückgehalten: vor einer Trennzeile gehört sie zur Trennung, sonst zum Text.
        $pendingBlank = null;

        foreach ($pieces as $piece) {
            $start = $position;
            $position += strlen($piece);
            $lineStart = $atLineStart;
            $atLineStart = str_ends_with($piece, "\n");
            if ($start === 0 && str_starts_with($piece, "\xEF\xBB\xBF")) {
                $piece = substr($piece, 3);
                $start = 3;
                if ($piece === '') {
                    continue;
                }
            }

            if (!$lineStart) {
                if ($inEnvelope) {
                    $inEnvelope = !$atLineStart;
                } elseif ($this->offset !== null) {
                    $this->append($piece);
                }

                continue;
            }

            if ($piece === "\n" || $piece === "\r\n") {
                if ($this->offset !== null) {
                    if ($pendingBlank !== null) {
                        $this->append($pendingBlank);
                    }
                    $pendingBlank = $piece;
                }

                continue;
            }

            if (str_starts_with($piece, 'From ') && ($this->offset === null || $pendingBlank !== null)) {
                if ($this->offset !== null) {
                    yield $this->finish($this->offset);
                }
                if ($this->number >= $this->maxMessages) {
                    $this->limitExceeded($this->maxMessages, $this->number + 1, "mehr als {$this->maxMessages} Nachrichten (Trennzeile ab Byte {$start}).");
                }
                $this->number++;
                $this->offset = $start;
                [$this->sender, $this->date] = self::envelope($piece);
                $pendingBlank = null;
                $inEnvelope = !$atLineStart;

                continue;
            }

            if ($this->offset === null) {
                $this->malformed("vor Byte {$start} steht keine From-Trennzeile.");
            }
            if ($pendingBlank !== null) {
                $this->append($pendingBlank);
                $pendingBlank = null;
            }
            if ($piece[0] === '>' && preg_match('/^>+From /', $piece) === 1) {
                $piece = substr($piece, 1);
            }
            $this->append($piece);
        }

        if ($this->offset !== null) {
            yield $this->finish($this->offset);
        }
    }

    /** Über der Grenze wird nur noch gezählt; der Puffer bleibt leer. */
    private function append(string $bytes): void {
        $this->size += strlen($bytes);
        if ($this->size <= $this->maxMessageBytes) {
            $this->buffer .= $bytes;
        } elseif ($this->buffer !== '') {
            $this->buffer = '';
        }
    }

    private function finish(int $offset): MboxEntry {
        $skipped = $this->size > $this->maxMessageBytes;
        if ($skipped) {
            self::logWarning("{$this->label()}: Nachricht {$this->number} ab Byte {$offset} übersprungen, {$this->size} Byte bei einer Grenze von {$this->maxMessageBytes} Byte.");
        }
        $entry = new MboxEntry($this->number, $offset, $this->size, $this->sender, $this->date, $skipped ? null : $this->buffer);
        $this->buffer = '';
        $this->size = 0;

        return $entry;
    }

    // ========================================================================
    // Quellen
    // ========================================================================

    /**
     * Zeilen eines Streams, überlange Zeilen in Stücken von höchstens CHUNK_BYTES.
     *
     * @param resource $stream
     * @return Generator<int, string, mixed, void>
     * @throws FileSystemException Bei einem Lesefehler mitten im Stream.
     */
    private static function streamPieces(mixed $stream, bool $close, string $label): Generator {
        $read = 0;
        try {
            while (($piece = fgets($stream, self::CHUNK_BYTES + 1)) !== false) {
                $read += strlen($piece);
                yield $piece;
            }
            if (!feof($stream)) {
                self::logErrorAndThrow(FileSystemException::class, "{$label}: Lesefehler nach Byte {$read}.");
            }
        } finally {
            if ($close) {
                fclose($stream);
            }
        }
    }

    /**
     * Wie {@see streamPieces()}; `strcspn` mit Längengrenze sucht das Zeilenende
     * nur im Fenster, damit eine riesige Zeile nicht für jedes Stück neu
     * durchsucht wird.
     *
     * @return Generator<int, string, mixed, void>
     */
    private static function stringPieces(string $bytes): Generator {
        $length = strlen($bytes);
        $position = 0;
        while ($position < $length) {
            $span = strcspn($bytes, "\n", $position, self::CHUNK_BYTES);
            $take = $span < self::CHUNK_BYTES && $position + $span < $length ? $span + 1 : $span;
            yield substr($bytes, $position, $take);
            $position += $take;
        }
    }

    // ========================================================================
    // Trennzeile
    // ========================================================================

    /**
     * "From absender datum": Absender ist das erste Wort ("-" bei Thunderbird
     * heißt unbekannt), das Datum im asctime-Format, wahlweise mit Zone vor oder
     * nach dem Jahr (Gmail: "+0000 2026").
     *
     * @return array{0: ?string, 1: ?DateTimeImmutable}
     */
    private static function envelope(string $line): array {
        $rest = rtrim(substr($line, 5), "\r\n");
        if ($rest === '' || $rest[0] === ' ' || $rest[0] === "\t") {
            return [null, self::envelopeDate(ltrim($rest))];
        }
        $parts = preg_split('/[ \t]+/', $rest, 2) ?: [$rest];
        $sender = $parts[0];
        if ($sender === '-' || preg_match('/^[^\x00-\x20\x7F]{1,998}$/u', $sender) !== 1) {
            $sender = null;
        }

        return [$sender, self::envelopeDate($parts[1] ?? '')];
    }

    private static function envelopeDate(string $text): ?DateTimeImmutable {
        $pattern = '/^(?:[A-Za-z]{3},?[ \t]+)?([A-Za-z]{3})[ \t]+(\d{1,2})[ \t]+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:[ \t]+([+-]\d{4}|[A-Za-z]{1,5}))?[ \t]+(\d{4})(?:[ \t]+([+-]\d{4}))?(?:[ \t]|$)/';
        if (preg_match($pattern, $text, $m) !== 1) {
            return null;
        }
        $month = self::MONTHS[strtoupper($m[1])] ?? 0;
        [$day, $hour, $minute, $second, $year] = [(int) $m[2], (int) $m[3], (int) $m[4], (int) ($m[5] !== '' ? $m[5] : 0), (int) $m[7]];
        if ($month === 0 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $offset = ($m[8] ?? '') !== '' ? $m[8] : $m[6];
        // Ohne Zone ist die Ortszeit des Schreibers unbekannt; Buchstabenzonen außer UTC/GMT sind mehrdeutig.
        $zone = new DateTimeZone(preg_match('/^[+-]\d{4}$/', $offset) === 1 ? $offset : 'UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-n-j G:i:s', sprintf('%d-%d-%d %d:%02d:%02d', $year, $month, $day, $hour, $minute, $second), $zone);

        return $date === false ? null : $date->setTimezone(new DateTimeZone('UTC'));
    }

    // ========================================================================
    // Meldungen
    // ========================================================================

    private function label(): string {
        return 'mbox-Datei' . ($this->documentName !== null ? ' ' . $this->documentName : '');
    }

    /** @throws InvalidArgumentException */
    private static function assertLimits(int $maxMessageBytes, int $maxMessages): void {
        if ($maxMessageBytes <= 0 || $maxMessages <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Grenzen müssen > 0 sein (maxMessageBytes $maxMessageBytes, maxMessages $maxMessages).");
        }
    }

    /** @throws DocumentLimitExceededException */
    private function limitExceeded(int $limit, int $actual, string $message): never {
        $text = $this->label() . ': ' . $message;
        self::logError($text);

        throw new DocumentLimitExceededException($text, DocumentLimitExceededException::KIND_ENTRIES, $limit, $actual, $this->documentName);
    }

    /** @throws MalformedDocumentException */
    private function malformed(string $message): never {
        $text = $this->label() . ': ' . $message;
        self::logError($text);

        throw new MalformedDocumentException($text, $this->documentName);
    }
}
