<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MboxReaderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\Mail\MboxEntry;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Parsers\{EmlMessageParser, MboxReader};
use ERRORToolkit\Exceptions\FileSystem\FileNotFoundException;
use ERRORToolkit\LoggerRegistry;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;
use Tests\Support\SyntheticMboxStream;

/**
 * mbox-Dateien zerlegen — nur mit hier gebauten Nachrichten (keine echten
 * Dateien, keine echten Personen).
 */
class MboxReaderTest extends BaseTestCase {
    private const THUNDERBIRD = "From - Tue Nov  3 10:15:30 2026\n";

    private const GMAIL = "From 1700000000000000001@xxx Tue Nov 03 10:15:30 +0100 2026\n";

    public function test_splits_messages_and_reads_envelope(): void {
        $mbox = self::THUNDERBIRD . self::mail('Erste', "Hallo\n")
            . "\n" . self::GMAIL . self::mail('Zweite', "Text\n\n")
            . "\nFrom erika@example.com  Sat Jan  2 01:05:34 2027\n" . self::mail('Dritte', "Ende\n") . "\n";
        $entries = iterator_to_array(MboxReader::fromString($mbox), false);

        $this->assertCount(3, $entries);
        $this->assertSame([1, 2, 3], array_map(static fn (MboxEntry $e): int => $e->getNumber(), $entries));

        [$first, $second, $third] = $entries;
        $this->assertSame(0, $first->getOffset());
        $this->assertNull($first->getEnvelopeSender());
        $this->assertSame('2026-11-03 10:15:30', $first->getEnvelopeDate()?->format('Y-m-d H:i:s'));
        $this->assertSame(self::mail('Erste', "Hallo\n"), $first->getRaw());
        $this->assertSame(strlen((string) $first->getRaw()), $first->getSize());
        $this->assertFalse($first->isSkipped());

        $this->assertSame(strlen(self::THUNDERBIRD . self::mail('Erste', "Hallo\n") . "\n"), $second->getOffset());
        $this->assertSame('1700000000000000001@xxx', $second->getEnvelopeSender());
        $this->assertSame('2026-11-03 09:15:30 UTC', $second->getEnvelopeDate()?->format('Y-m-d H:i:s T'));
        // Nur die Leerzeile vor der Trennzeile gehört zur Trennung, eine weitere bleibt Text.
        $this->assertSame(self::mail('Zweite', "Text\n\n"), $second->getRaw());

        $this->assertSame('erika@example.com', $third->getEnvelopeSender());
        $this->assertSame('2027-01-02 01:05:34', $third->getEnvelopeDate()?->format('Y-m-d H:i:s'));
        $this->assertSame(self::mail('Dritte', "Ende\n"), $third->getRaw());
        $this->assertSame('Dritte', EmlMessageParser::fromString((string) $third->getRaw())->getSubject());
    }

    public function test_undoes_mboxrd_quoting_only_for_from_lines(): void {
        $body = ">From der Zeile\n>>From doppelt\n> From mit Leerzeichen\n>Fromage\nText >From mitten\n";
        $entries = iterator_to_array(MboxReader::fromString(self::THUNDERBIRD . self::mail('Quoting', $body)), false);

        $this->assertSame(
            self::mail('Quoting', "From der Zeile\n>From doppelt\n> From mit Leerzeichen\n>Fromage\nText >From mitten\n"),
            $entries[0]->getRaw(),
        );
    }

    public function test_from_line_without_blank_line_before_stays_in_message(): void {
        $mbox = self::THUNDERBIRD . self::mail('Eins', "Zeile\nFrom keine Trennung\n") . "\n" . self::THUNDERBIRD . self::mail('Zwei', "x\n");
        $entries = iterator_to_array(MboxReader::fromString($mbox), false);

        $this->assertCount(2, $entries);
        $this->assertSame(self::mail('Eins', "Zeile\nFrom keine Trennung\n"), $entries[0]->getRaw());
    }

    public function test_crlf_lines_stay_and_feed_the_eml_parser(): void {
        $first = "From: a@example.org\r\nSubject: Eins\r\n\r\nZeile 1\r\n>From zitiert\r\n";
        $second = "From: b@example.org\r\nSubject: Zwei\r\n\r\nZeile 2\r\n";
        $mbox = "From a@example.org Mon Jan  4 08:00:00 2027\r\n{$first}\r\nFrom b@example.org Mon Jan  4 09:00:00 2027\r\n{$second}\r\n";
        $entries = iterator_to_array(MboxReader::fromString($mbox), false);

        $this->assertSame("From: a@example.org\r\nSubject: Eins\r\n\r\nZeile 1\r\nFrom zitiert\r\n", $entries[0]->getRaw());
        $this->assertSame($second, $entries[1]->getRaw());
        $message = EmlMessageParser::fromString((string) $entries[0]->getRaw());
        $this->assertSame('Eins', $message->getSubject());
        $this->assertSame("Zeile 1\r\nFrom zitiert\r\n", $message->getTextBody());
        $this->assertSame('2027-01-04 08:00:00', $entries[0]->getEnvelopeDate()?->format('Y-m-d H:i:s'));
    }

    public function test_empty_input_yields_nothing(): void {
        foreach (['', "\n\n", "\r\n", "\xEF\xBB\xBF"] as $input) {
            $this->assertSame([], iterator_to_array(MboxReader::fromString($input), false));
        }
    }

    public function test_leading_bom_and_blank_lines_are_skipped(): void {
        $entries = iterator_to_array(MboxReader::fromString("\xEF\xBB\xBF\n" . self::THUNDERBIRD . self::mail('Eins', "x\n")), false);

        $this->assertCount(1, $entries);
        $this->assertSame(4, $entries[0]->getOffset());
    }

    public function test_input_without_separator_is_malformed_without_content_in_message(): void {
        try {
            iterator_to_array(MboxReader::fromString(self::mail('Geheimer Betreff', "Text\n"), documentName: 'export.mbox'), false);
            $this->fail('MalformedDocumentException erwartet');
        } catch (MalformedDocumentException $e) {
            $this->assertSame('export.mbox', $e->getDocument());
            $this->assertStringContainsString('Byte 0', $e->getMessage());
            $this->assertStringNotContainsString('Geheimer', $e->getMessage());
            $this->assertStringNotContainsString('example', $e->getMessage());
        }
    }

    public function test_oversized_message_is_skipped_and_reported_by_position(): void {
        $big = self::mail('Vertraulich groß', str_repeat("0123456789\n", 50));
        $mbox = self::THUNDERBIRD . self::mail('Klein', "a\n") . "\n" . self::GMAIL . $big . "\n" . self::THUNDERBIRD . self::mail('Danach', "b\n");

        $entries = [];
        $log = $this->captureLog(function () use ($mbox, &$entries): void {
            $entries = iterator_to_array(MboxReader::fromString($mbox, maxMessageBytes: 200, documentName: 'export.mbox'), false);
        });

        $this->assertCount(3, $entries);
        $this->assertFalse($entries[0]->isSkipped());
        $this->assertTrue($entries[1]->isSkipped());
        $this->assertNull($entries[1]->getRaw());
        $this->assertSame(strlen($big), $entries[1]->getSize());
        $this->assertSame('1700000000000000001@xxx', $entries[1]->getEnvelopeSender());
        $this->assertSame(self::mail('Danach', "b\n"), $entries[2]->getRaw());

        $warnings = array_values(array_filter($log, static fn (array $r): bool => $r[0] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Nachricht 2', $warnings[0][1]);
        $this->assertStringContainsString('Byte ' . $entries[1]->getOffset(), $warnings[0][1]);
        foreach ($log as [, $text]) {
            $this->assertStringNotContainsString('Vertraulich', $text);
            $this->assertStringNotContainsString('example', $text);
            $this->assertStringNotContainsString('1700000000000000001', $text);
        }
    }

    public function test_too_many_messages_throw_after_the_limit_was_delivered(): void {
        $mbox = '';
        for ($i = 1; $i <= 4; $i++) {
            $mbox .= self::THUNDERBIRD . self::mail("Nr {$i}", "x\n") . "\n";
        }
        $seen = [];
        try {
            foreach (MboxReader::fromString($mbox, maxMessages: 3) as $entry) {
                $seen[] = $entry->getNumber();
            }
            $this->fail('DocumentLimitExceededException erwartet');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_ENTRIES, $e->getKind());
            $this->assertSame(3, $e->getLimit());
            $this->assertSame(4, $e->getActual());
            $this->assertStringNotContainsString('Nr ', $e->getMessage());
        }
        $this->assertSame([1, 2, 3], $seen);
    }

    public function test_long_lines_are_read_in_pieces(): void {
        $longLine = str_repeat('y', 200000) . "\n";
        $longEnvelope = 'From ' . str_repeat('z', 70000) . " Mon Jan  4 08:00:00 2027\n";
        $mbox = self::THUNDERBIRD . self::mail('Lang', $longLine . ">From " . str_repeat('q', 70000) . "\n") . "\n" . $longEnvelope . self::mail('Danach', "x\n");

        foreach ([MboxReader::fromString($mbox), MboxReader::fromStream(self::memoryStream($mbox))] as $reader) {
            $entries = iterator_to_array($reader, false);
            $this->assertCount(2, $entries);
            $this->assertSame(self::mail('Lang', $longLine . 'From ' . str_repeat('q', 70000) . "\n"), $entries[0]->getRaw());
            $this->assertNull($entries[1]->getEnvelopeSender());
            $this->assertSame(self::mail('Danach', "x\n"), $entries[1]->getRaw());
        }
    }

    public function test_reads_files_and_streams_from_their_position(): void {
        $mbox = self::THUNDERBIRD . self::mail('Eins', "x\n") . "\n" . self::THUNDERBIRD . self::mail('Zwei', "y\n");
        $path = (string) tempnam(sys_get_temp_dir(), 'mbox');
        file_put_contents($path, $mbox);
        try {
            $this->assertCount(2, iterator_to_array(MboxReader::fromFile($path), false));
        } finally {
            unlink($path);
        }

        $stream = self::memoryStream("Vorspann\n" . $mbox);
        fgets($stream);
        $entries = iterator_to_array(MboxReader::fromStream($stream, documentName: 'teil.mbox'), false);
        $this->assertSame(['Eins', 'Zwei'], array_map(static fn (MboxEntry $e): string => EmlMessageParser::fromString((string) $e->getRaw())->getSubject(), $entries));
        $this->assertTrue(is_resource($stream), 'Der Stream des Aufrufers bleibt offen.');
        fclose($stream);
    }

    public function test_missing_file_and_invalid_arguments_throw_immediately(): void {
        try {
            MboxReader::fromFile(sys_get_temp_dir() . '/gibt-es-nicht-' . bin2hex(random_bytes(4)) . '.mbox');
            $this->fail('FileNotFoundException erwartet');
        } catch (FileNotFoundException) {
            $this->addToAssertionCount(1);
        }
        foreach ([[0, 1], [1, 0], [-1, 5]] as [$bytes, $messages]) {
            try {
                MboxReader::fromString('', $bytes, $messages);
                $this->fail('InvalidArgumentException erwartet');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $closed = self::memoryStream('');
        fclose($closed);
        $this->expectException(InvalidArgumentException::class);
        MboxReader::fromStream($closed);
    }

    public function test_unreadable_envelope_parts_are_null(): void {
        $mbox = "From \xFF\xFE irgendwann\n" . self::mail('Eins', "x\n") . "\nFrom MAILER-DAEMON Fri Feb 30 12:00:00 2027\n" . self::mail('Zwei', "y\n")
            . "\nFrom  Wed Mar  3 07:08:09 2027 +0200\n" . self::mail('Drei', "z\n");
        $entries = iterator_to_array(MboxReader::fromString($mbox), false);

        $this->assertNull($entries[0]->getEnvelopeSender());
        $this->assertNull($entries[0]->getEnvelopeDate());
        $this->assertSame('MAILER-DAEMON', $entries[1]->getEnvelopeSender());
        $this->assertNull($entries[1]->getEnvelopeDate(), '30. Februar');
        $this->assertNull($entries[2]->getEnvelopeSender());
        $this->assertSame('2027-03-03 05:08:09', $entries[2]->getEnvelopeDate()?->format('Y-m-d H:i:s'));
    }

    public function test_large_stream_keeps_memory_flat(): void {
        SyntheticMboxStream::register();
        $messages = 1600;
        $lines = 64;
        $stream = fopen(SyntheticMboxStream::SCHEME . "://{$messages}/{$lines}", 'rb');
        $this->assertIsResource($stream);

        // Ohne memory_reset_peak_usage (PHP 8.1) zählt eine frühere Spitze mit; die Prüfung wird dann nur schwächer.
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $ceiling = max(memory_get_peak_usage(), memory_get_usage()) + 8 * 1024 * 1024;
        $count = 0;
        $bytes = 0;
        foreach (MboxReader::fromStream($stream) as $entry) {
            $count++;
            $bytes += strlen((string) $entry->getRaw());
            if ($entry->getNumber() === 1) {
                $this->assertStringContainsString("\n\nFrom Zeile 0\n", (string) $entry->getRaw());
            }
        }
        $peak = memory_get_peak_usage();
        fclose($stream);

        $this->assertSame($messages, $count);
        $expected = 0;
        for ($i = 1; $i <= $messages; $i++) {
            $expected += SyntheticMboxStream::rawSize($i, $lines);
        }
        $this->assertSame($expected, $bytes);
        $this->assertGreaterThan(90 * 1024 * 1024, $bytes);
        $this->assertLessThan($ceiling, $peak, 'Der Leser hält nur die laufende Nachricht im Speicher.');
    }

    // --- Hilfen ---------------------------------------------------------------

    private static function mail(string $subject, string $body): string {
        return "From: Erika Beispiel <erika@example.com>\nTo: max@example.org\nSubject: {$subject}\nDate: Tue, 3 Nov 2026 10:15:30 +0100\n\n{$body}";
    }

    /** @return resource */
    private static function memoryStream(string $content) {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    /**
     * Sammelt die Log-Einträge während $action als [Stufe, Meldung].
     *
     * @return list<array{0: string, 1: string}>
     */
    private function captureLog(callable $action): array {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };

        LoggerRegistry::setLogger($logger);
        try {
            $action();
        } finally {
            LoggerRegistry::resetLogger();
        }

        return $logger->records;
    }
}
