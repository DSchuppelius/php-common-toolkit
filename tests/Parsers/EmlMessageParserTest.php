<?php
/*
 * Created on   : Sun Nov 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EmlMessageParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\Mail\Recipient;
use CommonToolkit\Enums\Mail\RecipientType;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Parsers\EmlMessageParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Internet-Nachrichten (.eml) lesen — ausschließlich mit hier gebauten
 * Nachrichten (keine echten Dateien, keine echten Personen).
 */
class EmlMessageParserTest extends BaseTestCase {
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR";

    public function test_reads_plain_message_with_headers(): void {
        $message = EmlMessageParser::fromString(self::eml([
            'From: Erika Beispiel <erika@example.com>',
            'To: Max Muster <max@example.org>, team@example.org',
            'Cc: "Muster, Moritz" <moritz@example.org>',
            'Bcc: archiv@example.org',
            'Subject: Angebot 12',
            'Date: Tue, 3 Nov 2026 10:15:30 +0100',
            'Message-ID: <a1@example.com>',
            'In-Reply-To: <a0@example.com>',
            'References: <x1@example.com> <a0@example.com>',
        ], "Guten Tag,\r\nanbei das Angebot.\r\n"));

        $this->assertSame('Angebot 12', $message->getSubject());
        $this->assertSame('Erika Beispiel', $message->getFrom()?->getName());
        $this->assertSame('erika@example.com', $message->getFrom()->getAddress());
        $this->assertSame(
            [['Max Muster', 'max@example.org', RecipientType::To], ['', 'team@example.org', RecipientType::To], ['Muster, Moritz', 'moritz@example.org', RecipientType::Cc], ['', 'archiv@example.org', RecipientType::Bcc]],
            array_map(static fn (Recipient $r): array => [$r->getName(), $r->getAddress(), $r->getType()], $message->getRecipients()),
        );
        $this->assertSame('2026-11-03 09:15:30 UTC', $message->getDate()?->format('Y-m-d H:i:s T'));
        $this->assertSame('<a1@example.com>', $message->getMessageId());
        $this->assertSame('<a0@example.com>', $message->getInReplyTo());
        $this->assertSame(['<x1@example.com>', '<a0@example.com>'], $message->getReferences());
        $this->assertSame("Guten Tag,\r\nanbei das Angebot.\r\n", $message->getTextBody());
        $this->assertNull($message->getHtmlBody());
        $this->assertFalse($message->hasRtfBody());
        $this->assertSame([], $message->getAttachments());
        $this->assertStringStartsWith('From: Erika Beispiel', (string) $message->getHeaders());
        $this->assertStringEndsWith('<a0@example.com>', (string) $message->getHeaders());
    }

    public function test_accepts_bare_line_feeds_bom_and_mbox_line(): void {
        $message = EmlMessageParser::fromString("\xEF\xBB\xBFFrom erika@example.com Tue Nov  3 10:15:30 2026\nSubject: Kurz\nFrom: erika@example.com\n\nText\n");

        $this->assertSame('Kurz', $message->getSubject());
        $this->assertSame('erika@example.com', $message->getFrom()?->getAddress());
        $this->assertSame("Text\n", $message->getTextBody());
    }

    public function test_decodes_encoded_words_and_folded_headers(): void {
        $message = EmlMessageParser::fromString(self::eml([
            'From: =?UTF-8?Q?J=C3=BCrgen_B=C3=BCro?= <juergen@example.com>',
            'To: =?ISO-8859-1?Q?M=FCller=2C_Ute?= <ute@example.com>, "=?UTF-8?B?QsO8cm8=?=" <buero@example.com>',
            'Subject: =?UTF-8?B?QW5nZWJvdCBmw7xyIEI=?=',
            ' =?UTF-8?B?w7xybw==?=',
        ], 'x'));

        $this->assertSame('Jürgen Büro', $message->getFrom()?->getName());
        $this->assertSame('Müller, Ute', $message->getTo()[0]->getName());
        $this->assertSame('ute@example.com', $message->getTo()[0]->getAddress());
        $this->assertSame('Büro', $message->getTo()[1]->getName());
        $this->assertSame('Angebot für Büro', $message->getSubject());
    }

    public function test_joins_character_split_across_encoded_words(): void {
        // "ü" (C3 BC) auf zwei Wörter verteilt: einzeln gewandelt gingen beide Bytes verloren.
        $message = EmlMessageParser::fromString(self::eml(['Subject: =?UTF-8?B?QsM=?= =?UTF-8?B?vHJv?=', 'From: a@example.com'], 'x'));

        $this->assertSame('Büro', $message->getSubject());
    }

    public function test_keeps_raw_utf8_and_repairs_latin1_headers(): void {
        $message = EmlMessageParser::fromString(self::eml(['Subject: Grüße', "From: B\xFCro <buero@example.com>"], 'x'));

        $this->assertSame('Grüße', $message->getSubject());
        $this->assertSame('Büro', $message->getFrom()?->getName());
    }

    public function test_resolves_groups_comments_and_routes(): void {
        $message = EmlMessageParser::fromString(self::eml([
            'From: erika@example.com (Erika Beispiel)',
            'To: Team: a@example.com, B <b@example.com>;, <@relay.example:c@example.com>, d@[IPv6:2001:db8::1]',
            'Cc: undisclosed-recipients:;',
        ], 'x'));

        $this->assertSame('Erika Beispiel', $message->getFrom()?->getName());
        $this->assertSame('erika@example.com', $message->getFrom()->getAddress());
        $this->assertSame(
            ['a@example.com', 'b@example.com', 'c@example.com', 'd@[IPv6:2001:db8::1]'],
            array_map(static fn (Recipient $r): string => $r->getAddress(), $message->getTo()),
        );
        $this->assertSame('B', $message->getTo()[1]->getName());
        $this->assertSame([], $message->getCc());
    }

    public function test_reads_alternative_bodies_with_charset_and_transfer_encoding(): void {
        $message = EmlMessageParser::fromString(self::eml(
            ['From: a@example.com', 'Content-Type: multipart/alternative; boundary="alt"'],
            self::multipart('alt', [
                "Content-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nGr=FC=DFe aus dem B=\r\n=FCro",
                "Content-Type: text/html; charset=\"utf-8\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode('<p>Grüße aus dem Büro</p>'), 20),
            ]),
        ));

        $this->assertSame('Grüße aus dem Büro', $message->getTextBody());
        $this->assertSame('<p>Grüße aus dem Büro</p>', $message->getHtmlBody());
        $this->assertSame([], $message->getAttachments());
    }

    public function test_reads_attachments_inline_images_and_filenames(): void {
        $related = self::multipart('rel', [
            "Content-Type: text/html; charset=utf-8\r\n\r\n<p>Logo <img src=\"cid:logo@example.com\"></p>",
            "Content-Type: image/png\r\nContent-ID: <logo@example.com>\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode(self::PNG),
        ]);
        $message = EmlMessageParser::fromString(self::eml(
            ['From: a@example.com', 'Content-Type: multipart/mixed; boundary=mix'],
            self::multipart('mix', [
                "Content-Type: multipart/related; boundary=\"rel\"\r\n\r\n" . $related,
                "Content-Type: application/pdf; name=\"kurz.pdf\"\r\nContent-Disposition: attachment;\r\n filename*0*=UTF-8''Angebot%20f%C3%BCr;\r\n filename*1=\" Büro.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-1.7 Inhalt'),
                "Content-Type: text/plain; name=\"=?UTF-8?Q?notiz_f=C3=BCr_dich.txt?=\"\r\nContent-Disposition: attachment\r\n\r\nNotiz",
                "Content-Disposition: attachment; filename=roh.bin\r\n\r\nroh",
            ]),
        ));

        $this->assertSame('<p>Logo <img src="cid:logo@example.com"></p>', $message->getHtmlBody());
        $this->assertNull($message->getTextBody());
        [$image, $pdf, $note, $raw] = $message->getAttachments();

        $this->assertSame('', $image->getFilename());
        $this->assertSame('image/png', $image->getMimeType());
        $this->assertSame(self::PNG, $image->getContent());
        $this->assertSame('logo@example.com', $image->getContentId());
        $this->assertTrue($image->isInline());

        $this->assertSame('Angebot für Büro.pdf', $pdf->getFilename());
        $this->assertSame('%PDF-1.7 Inhalt', $pdf->getContent());
        $this->assertSame(15, $pdf->getSize());
        $this->assertFalse($pdf->isInline());
        $this->assertNull($pdf->getContentId());

        $this->assertSame('notiz für dich.txt', $note->getFilename());
        $this->assertSame('text/plain', $note->getMimeType());
        $this->assertSame('Notiz', $note->getContent());

        $this->assertSame('roh.bin', $raw->getFilename());
        $this->assertNull($raw->getMimeType());
    }

    public function test_appends_further_text_parts_outside_alternative(): void {
        $message = EmlMessageParser::fromString(self::eml(
            ['From: a@example.com', 'Content-Type: multipart/mixed; boundary=mix'],
            self::multipart('mix', ["Content-Type: text/plain\r\n\r\nErster Teil", "\r\nFußzeile der Liste"]),
        ));

        $this->assertSame("Erster Teil\nFußzeile der Liste", $message->getTextBody());
    }

    public function test_reads_embedded_messages_recursively(): void {
        $inner = self::eml(
            ['From: innen@example.com', 'Subject: Weitergeleitet', 'Content-Type: multipart/mixed; boundary=in'],
            self::multipart('in', ["Content-Type: text/plain\r\n\r\nInnen", "Content-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=daten.bin\r\n\r\n1234"]),
        );
        $message = EmlMessageParser::fromString(self::eml(
            ['From: a@example.com', 'Content-Type: multipart/mixed; boundary=out'],
            self::multipart('out', [
                "Content-Type: text/plain\r\n\r\nAußen",
                "Content-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"weiter.eml\"\r\n\r\n" . $inner,
                "Content-Type: message/rfc822\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($inner)),
            ]),
        ));

        $this->assertSame('Außen', $message->getTextBody());
        [$plain, $encoded] = $message->getAttachments();
        $this->assertTrue($plain->isMessage());
        $this->assertSame('weiter.eml', $plain->getFilename());
        $this->assertSame('message/rfc822', $plain->getMimeType());
        $this->assertSame('', $plain->getContent());
        $this->assertSame(strlen($inner), $plain->getSize());
        $this->assertSame('Weitergeleitet', $plain->getMessage()?->getSubject());
        $this->assertSame('Innen', $plain->getMessage()->getTextBody());
        $this->assertSame('daten.bin', $plain->getMessage()->getAttachments()[0]->getFilename());
        $this->assertSame('innen@example.com', $encoded->getMessage()?->getFrom()?->getAddress());
        $this->assertSame('1234', $encoded->getMessage()->getAttachments()[0]->getContent());
    }

    public function test_tolerates_missing_closing_boundary_prefix_boundaries_and_padding(): void {
        $message = EmlMessageParser::fromString(self::eml(
            ['From: a@example.com', 'Content-Type: multipart/mixed; boundary=b'],
            "Vorspann\r\n--b\r\nContent-Type: text/plain\r\n\r\nZeile\r\n--b2 ist keine Grenze\r\n--b  \r\nContent-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\nSGFsbG8=\r\nV2VsdA==\r\n",
        ));

        $this->assertSame("Zeile\r\n--b2 ist keine Grenze", $message->getTextBody());
        $this->assertSame('HalloWelt', $message->getAttachments()[0]->getContent());
    }

    public function test_treats_multipart_without_boundary_as_text(): void {
        $message = EmlMessageParser::fromString(self::eml(['From: a@example.com', 'Content-Type: multipart/mixed'], 'nur Text'));

        $this->assertSame('nur Text', $message->getTextBody());
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function dates(): array {
        return [
            'ohne Wochentag' => ['3 Nov 2026 10:15 +0000', '2026-11-03 10:15:00'],
            'mit Kommentar' => ['Tue,  3 Nov 2026 10:15:30 +0100 (CET)', '2026-11-03 09:15:30'],
            'Zonenkürzel' => ['Tue, 03 Nov 2026 10:15:30 GMT', '2026-11-03 10:15:30'],
            'ISO' => ['2026-11-03T10:15:30+01:00', '2026-11-03 09:15:30'],
            'relativ' => ['tomorrow', null],
            'unlesbar' => ['kein Datum 12:00', null],
            'mit NUL-Byte' => ["Mon, 1 Jun 2026 10:00:\x0000 +0200", null],
            'leer' => ['', null],
        ];
    }

    #[DataProvider('dates')]
    public function test_reads_date(string $header, ?string $expected): void {
        $message = EmlMessageParser::fromString(self::eml(['From: a@example.com', 'Date: ' . $header], 'x'));

        $this->assertSame($expected, $message->getDate()?->format('Y-m-d H:i:s'));
    }

    public function test_rejects_input_without_mail_header(): void {
        $this->expectException(MalformedDocumentException::class);

        EmlMessageParser::fromString("Dies ist ein Brief.\r\n\r\nKein Kopf.", documentName: 'brief.eml');
    }

    public function test_embedded_message_needs_no_mail_header(): void {
        $message = EmlMessageParser::fromString(self::eml(['From: a@example.com', 'Content-Type: message/rfc822'], "X-Eigen: 1\r\n\r\nInnen"));

        $this->assertSame('Innen', $message->getAttachments()[0]->getMessage()?->getTextBody());
    }

    public function test_limits_file_size(): void {
        $this->assertLimit(DocumentLimitExceededException::KIND_BYTES, static fn () => EmlMessageParser::fromString(self::eml(['From: a@example.com'], str_repeat('x', 200)), 100));
    }

    public function test_limits_attachment_count_and_bytes_across_levels(): void {
        $part = "Content-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=a.bin\r\n\r\n" . str_repeat('x', 40);
        $inner = self::eml(['From: i@example.com', 'Content-Type: multipart/mixed; boundary=in'], self::multipart('in', [$part]));
        $eml = self::eml(['From: a@example.com', 'Content-Type: multipart/mixed; boundary=out'], self::multipart('out', [$part, "Content-Type: message/rfc822\r\n\r\n" . $inner]));

        $this->assertCount(2, EmlMessageParser::fromString($eml, maxAttachments: 3)->getAttachments());
        $this->assertLimit(DocumentLimitExceededException::KIND_ENTRIES, static fn () => EmlMessageParser::fromString($eml, maxAttachments: 2));
        $this->assertLimit(DocumentLimitExceededException::KIND_BYTES, static fn () => EmlMessageParser::fromString($eml, maxAttachmentBytes: strlen($inner) + 79));
    }

    public function test_limits_depth_of_embedded_messages(): void {
        $eml = self::eml(['From: c@example.com'], 'innen');
        foreach (['b', 'a'] as $sender) {
            $eml = self::eml(["From: $sender@example.com", 'Content-Type: message/rfc822'], $eml);
        }

        $this->assertSame('innen', EmlMessageParser::fromString($eml)->getAttachments()[0]->getMessage()?->getAttachments()[0]->getMessage()?->getTextBody());
        $this->assertLimit(DocumentLimitExceededException::KIND_DEPTH, static fn () => EmlMessageParser::fromString($eml, maxDepth: 1));
        $this->assertLimit(DocumentLimitExceededException::KIND_DEPTH, static fn () => EmlMessageParser::assertStructure($eml, maxDepth: 1));
    }

    public function test_limits_structure(): void {
        $structure = DocumentLimitExceededException::KIND_STRUCTURE;

        // Teppich aus Trennzeilen
        $carpet = self::eml(['From: a@example.com', 'Content-Type: multipart/mixed; boundary=b'], str_repeat("--b\r\n", 500));
        $this->assertLimit($structure, static fn () => EmlMessageParser::fromString($carpet));

        // Kopfbereich ohne Ende
        $header = "From: a@example.com\r\n" . str_repeat("X-Fuell: wert\r\n", 12000);
        $this->assertLimit($structure, static fn () => EmlMessageParser::fromString($header));

        // multipart in multipart …
        $nested = "Content-Type: text/plain\r\n\r\ninnen";
        for ($level = 9; $level >= 1; $level--) {
            $nested = "Content-Type: multipart/mixed; boundary=b$level\r\n\r\n" . self::multipart("b$level", [$nested]);
        }
        $this->assertLimit($structure, static fn () => EmlMessageParser::fromString("From: a@example.com\r\n" . $nested));
    }

    public function test_structure_check_counts_without_decoding(): void {
        $part = "Content-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode(str_repeat('x', 300));
        $eml = self::eml(['From: a@example.com', 'Content-Type: multipart/mixed; boundary=b'], self::multipart('b', [$part, $part]));

        EmlMessageParser::assertStructure($eml, maxAttachments: 2);
        $this->assertLimit(DocumentLimitExceededException::KIND_ENTRIES, static fn () => EmlMessageParser::assertStructure($eml, maxAttachments: 1));
        $this->assertLimit(DocumentLimitExceededException::KIND_BYTES, static fn () => EmlMessageParser::assertStructure($eml, 100));

        $this->expectException(MalformedDocumentException::class);
        EmlMessageParser::assertStructure('kein Kopf');
    }

    public function test_large_inputs_stay_linear(): void {
        $addresses = implode(', ', array_map(static fn (int $i): string => "\"Person, $i\" <p$i@example.com>", range(1, 2500)));
        $eml = self::eml(
            ['From: a@example.com', 'To: ' . $addresses, 'Content-Type: multipart/mixed; boundary=b'],
            self::multipart('b', ["Content-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(str_repeat("\0\1\2\3", 2_000_000)))]),
        );

        $started = microtime(true);
        $message = EmlMessageParser::fromString($eml);

        $this->assertCount(2500, $message->getTo());
        $this->assertSame('Person, 2500', $message->getTo()[2499]->getName());
        $this->assertSame(8_000_000, $message->getAttachments()[0]->getSize());
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    public function test_reads_from_file_and_checks_limits(): void {
        $path = tempnam(sys_get_temp_dir(), 'eml');
        $this->assertIsString($path);
        file_put_contents($path, self::eml(['From: a@example.com', 'Subject: Datei'], 'Inhalt'));

        try {
            $this->assertSame('Datei', EmlMessageParser::fromFile($path)->getSubject());
            $this->assertLimit(DocumentLimitExceededException::KIND_BYTES, static fn () => EmlMessageParser::fromFile($path, 10));
        } finally {
            unlink($path);
        }

        $this->expectException(InvalidArgumentException::class);
        EmlMessageParser::fromString('x', 0);
    }

    private function assertLimit(string $kind, callable $call): void {
        try {
            $call();
            $this->fail("Grenze $kind wurde nicht ausgelöst.");
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame($kind, $e->getKind());
        }
    }

    /** @param list<string> $headers */
    private static function eml(array $headers, string $body): string {
        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    /** @param list<string> $parts */
    private static function multipart(string $boundary, array $parts): string {
        $out = '';
        foreach ($parts as $part) {
            $out .= "--$boundary\r\n$part\r\n";
        }

        return $out . "--$boundary--\r\n";
    }
}
