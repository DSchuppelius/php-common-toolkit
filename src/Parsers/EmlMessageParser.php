<?php
/*
 * Created on   : Sun Nov 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EmlMessageParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Entities\Mail\{Address, Attachment, Message, Recipient};
use CommonToolkit\Enums\Mail\RecipientType;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\FileSystem\File;
use DateTimeImmutable;
use DateTimeZone;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use Throwable;

/**
 * Liest Internet-Nachrichten (.eml, RFC 5322 mit MIME) in eine formatneutrale
 * {@see Message} — reines PHP, ohne ext-imap und ohne iconv-Pflicht.
 *
 * Gelesen werden: Absender (erste Adresse der From-Kopfzeile), Empfänger
 * An/Cc/Bcc (Gruppen aufgelöst), Datum (Date-Kopfzeile, UTC), Betreff,
 * Message-ID, In-Reply-To, References, der Kopfbereich wie gespeichert, Text-
 * und HTML-Körper getrennt und Anhänge (Dateiname aus Content-Disposition,
 * sonst aus Content-Type; MIME-Typ, Inhalt, Content-ID, inline ja/nein).
 * Eingebettete Nachrichten (message/rfc822) werden rekursiv gelesen und stehen
 * als Anhang mit {@see Attachment::getMessage()} bereit.
 *
 * Kodierungen: kodierte Wörter in Kopfzeilen (RFC 2047, benachbarte Wörter
 * gleichen Zeichensatzes werden vor der Umwandlung zusammengefügt), Parameter
 * nach RFC 2231 (Fortsetzung, Zeichensatz), base64 und quoted-printable im
 * Körper. Texte ohne oder mit unbekanntem Zeichensatz gelten als UTF-8, sonst
 * als Windows-1252.
 *
 * Körper sind Teile vom Typ text/plain bzw. text/html ohne Dateinamen und
 * ohne `Content-Disposition: attachment`; mehrere solche Teile außerhalb einer
 * multipart/alternative werden aneinandergehängt. Alles andere ist Anhang.
 *
 * Der Leser arbeitet linear über Positionen im Eingabetext. Grenzen (jeweils
 * Parameter mit Vorgabe): Dateigröße, Anzahl der Anhänge über alle Ebenen,
 * Gesamtgröße der Anhänge (Daten und eingebettete Nachrichten, über alle
 * Ebenen) und Tiefe eingebetteter Nachrichten. Dazu feste Grenzen für den
 * Aufbau: Kopfbereich je Teil und zusammen, MIME-Teile (das Vierfache der
 * Anhangsgrenze, mindestens 50) und Verschachtelung der multipart-Teile.
 * Überschreitung wirft {@see DocumentLimitExceededException} (Aufbau:
 * {@see DocumentLimitExceededException::KIND_STRUCTURE}); eine Eingabe ohne
 * erkennbare Mail-Kopfzeile {@see MalformedDocumentException}.
 *
 * @example
 * ```php
 * $message = EmlMessageParser::fromFile('anfrage.eml');
 * $message->getFrom()?->getAddress();   // "max@example.com"
 * foreach ($message->getAttachments() as $attachment) {
 *     $attachment->isMessage() ? $attachment->getMessage() : $attachment->getContent();
 * }
 * ```
 */
final class EmlMessageParser {
    use ErrorLog;

    /** Vorgabe für die größte angenommene Datei (50 MiB). */
    public const DEFAULT_MAX_FILE_BYTES = 50 * 1024 * 1024;

    /** Vorgabe für die Anzahl der Anhänge über alle Ebenen. */
    public const DEFAULT_MAX_ATTACHMENTS = 100;

    /** Vorgabe für die Gesamtgröße der Anhänge über alle Ebenen (50 MiB). */
    public const DEFAULT_MAX_ATTACHMENT_BYTES = 50 * 1024 * 1024;

    /** Vorgabe für die Tiefe eingebetteter Nachrichten (Nachricht in Nachricht in Nachricht). */
    public const DEFAULT_MAX_DEPTH = 2;

    /** Kopfbereich einer Nachricht bzw. eines MIME-Teils in Byte. */
    public const MAX_HEADER_BYTES = 128 * 1024;

    /** Kopfbereiche aller Teile und eingebetteten Nachrichten zusammen. */
    public const MAX_TOTAL_HEADER_BYTES = 1024 * 1024;

    /** Verschachtelung von multipart-Teilen innerhalb einer Nachricht. */
    public const MAX_MIME_NESTING = 8;

    /** Kleinste Grenze für MIME-Teile, unabhängig von der Anhangsgrenze. */
    private const MIN_PARTS = 50;

    /** RFC 2046 erlaubt 70 Zeichen; manche Erzeuger überschreiten das. */
    private const MAX_BOUNDARY_LENGTH = 255;

    /** Kopfzeilen, von denen eine Eingabe mindestens eine tragen muss, um als Nachricht zu gelten. */
    private const MAIL_HEADERS = ['from', 'date', 'subject', 'message-id', 'to', 'received'];

    private const DATE_FORMATS = ['!D, d M Y H:i:s O', '!D, d M Y H:i O', '!d M Y H:i:s O', '!d M Y H:i O', '!D, d M Y H:i:s T', '!d M Y H:i:s T'];

    private int $attachmentCount = 0;

    private int $attachmentBytes = 0;

    private int $headerBytes = 0;

    private int $parts = 0;

    private function __construct(
        private readonly int $maxAttachments,
        private readonly int $maxAttachmentBytes,
        private readonly int $maxDepth,
        private readonly ?string $documentName,
        private readonly bool $structureOnly,
    ) {}

    // ========================================================================
    // Einstieg
    // ========================================================================

    /**
     * Liest eine .eml-Datei. Die Dateigröße wird vor dem Lesen geprüft.
     *
     * @param int $maxFileBytes       Größte angenommene Datei (> 0).
     * @param int $maxAttachments     Höchstzahl der Anhänge über alle Ebenen (>= 0).
     * @param int $maxAttachmentBytes Höchste Gesamtgröße der Anhänge über alle Ebenen (>= 0).
     * @param int $maxDepth           Höchste Tiefe eingebetteter Nachrichten (>= 0; 0 = keine erlaubt).
     * @throws InvalidArgumentException       Bei ungültigen Grenzen.
     * @throws DocumentLimitExceededException Bei Überschreitung einer Grenze ({@see DocumentLimitExceededException::getKind()}).
     * @throws MalformedDocumentException     Wenn die Datei keine Nachricht ist.
     * @throws \ERRORToolkit\Exceptions\FileSystem\FileNotFoundException Wenn die Datei fehlt.
     */
    public static function fromFile(
        string $path,
        int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        int $maxAttachments = self::DEFAULT_MAX_ATTACHMENTS,
        int $maxAttachmentBytes = self::DEFAULT_MAX_ATTACHMENT_BYTES,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ): Message {
        self::assertLimits($maxFileBytes, $maxAttachments, $maxAttachmentBytes, $maxDepth);
        $parser = new self($maxAttachments, $maxAttachmentBytes, $maxDepth, basename($path), false);
        $parser->assertSize(File::size($path), $maxFileBytes);

        return $parser->readTopLevel(File::read($path));
    }

    /**
     * Wie {@see fromFile()}, aber aus Bytes (Upload, Mail-Anhang, Datenbank).
     *
     * @param string|null $documentName Name für Meldungen und Exceptions (nie ein Serverpfad).
     * @throws InvalidArgumentException       Bei ungültigen Grenzen.
     * @throws DocumentLimitExceededException Bei Überschreitung einer Grenze.
     * @throws MalformedDocumentException     Wenn die Eingabe keine Nachricht ist.
     */
    public static function fromString(
        string $bytes,
        int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        int $maxAttachments = self::DEFAULT_MAX_ATTACHMENTS,
        int $maxAttachmentBytes = self::DEFAULT_MAX_ATTACHMENT_BYTES,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
        ?string $documentName = null,
    ): Message {
        self::assertLimits($maxFileBytes, $maxAttachments, $maxAttachmentBytes, $maxDepth);
        $parser = new self($maxAttachments, $maxAttachmentBytes, $maxDepth, $documentName, false);
        $parser->assertSize(strlen($bytes), $maxFileBytes);

        return $parser->readTopLevel($bytes);
    }

    /**
     * Billige Prüfung ohne Dekodieren der Inhalte, etwa beim Hochladen: Größe,
     * Mail-Kopfzeile, Aufbau, Anzahl der Anhänge und Tiefe eingebetteter
     * Nachrichten. Die Gesamtgröße der Anhänge prüft erst das Lesen.
     *
     * @param string|null $documentName Name für Meldungen und Exceptions (nie ein Serverpfad).
     * @throws InvalidArgumentException       Bei ungültigen Grenzen.
     * @throws DocumentLimitExceededException Bei Überschreitung einer Grenze.
     * @throws MalformedDocumentException     Wenn die Eingabe keine Nachricht ist.
     */
    public static function assertStructure(
        string $bytes,
        int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        int $maxAttachments = self::DEFAULT_MAX_ATTACHMENTS,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
        ?string $documentName = null,
    ): void {
        self::assertLimits($maxFileBytes, $maxAttachments, 0, $maxDepth);
        $parser = new self($maxAttachments, PHP_INT_MAX, $maxDepth, $documentName, true);
        $parser->assertSize(strlen($bytes), $maxFileBytes);
        $parser->readTopLevel($bytes);
    }

    // ========================================================================
    // Nachricht
    // ========================================================================

    private function readTopLevel(string $bytes): Message {
        $start = str_starts_with($bytes, "\xEF\xBB\xBF") ? 3 : 0;
        // mbox-Trennzeile ("From absender datum") vor den Kopfzeilen überspringen; mehrere Nachrichten trennt der MboxReader.
        if (substr_compare($bytes, 'From ', $start, 5) === 0) {
            $lineEnd = strpos($bytes, "\n", $start);
            $start = $lineEnd === false ? strlen($bytes) : $lineEnd + 1;
        }

        return $this->readMessage($bytes, $start, strlen($bytes), 0);
    }

    /** @param int $depth 0 = Datei, 1 = eingebettet, … */
    private function readMessage(string $blob, int $start, int $end, int $depth): Message {
        [$headers, $bodyStart, $rawHeader] = $this->readHeaders($blob, $start, $end);
        if ($depth === 0 && array_intersect(self::MAIL_HEADERS, array_keys($headers)) === []) {
            $this->malformed('keine Mail-Kopfzeile gefunden.');
        }

        $text = [];
        $html = [];
        $pending = [];
        $this->readEntity($headers, $blob, $bodyStart, $end, 1, $depth, $text, $html, $pending);

        $htmlBody = $html === [] ? null : implode("\n", $html);
        $attachments = [];
        foreach ($pending as $item) {
            if ($item instanceof Attachment) {
                $attachments[] = $item;

                continue;
            }
            $inline = $item['inline']
                || ($item['contentId'] !== null && $htmlBody !== null && stripos($htmlBody, 'cid:' . $item['contentId']) !== false);
            $attachments[] = new Attachment($item['filename'], $item['mimeType'], $item['content'], strlen($item['content']), $item['contentId'], $inline);
        }

        $recipients = [];
        foreach ([[RecipientType::To, 'to'], [RecipientType::Cc, 'cc'], [RecipientType::Bcc, 'bcc']] as [$type, $name]) {
            foreach (self::addresses(implode(', ', $headers[$name] ?? [])) as [$displayName, $address]) {
                $recipients[] = new Recipient($displayName, $address, $type);
            }
        }
        $from = self::addresses(implode(', ', $headers['from'] ?? []))[0] ?? null;

        return new Message(
            subject: self::collapse(self::decodeWords($headers['subject'][0] ?? '')),
            from: $from !== null ? new Address($from[0], $from[1]) : null,
            recipients: $recipients,
            date: self::date($headers['date'][0] ?? null),
            messageId: self::nonBlank($headers['message-id'][0] ?? null),
            inReplyTo: self::nonBlank($headers['in-reply-to'][0] ?? null),
            references: self::messageIds($headers['references'][0] ?? null),
            headers: $rawHeader === '' ? null : $rawHeader,
            textBody: $text === [] ? null : implode("\n", $text),
            htmlBody: $htmlBody,
            attachments: $attachments,
        );
    }

    /**
     * Ein MIME-Teil ab seinem Körper: multipart zerlegen, sonst Körper, Anhang
     * oder eingebettete Nachricht.
     *
     * @param array<string, list<string>>                                                                                              $headers
     * @param int                                                                                                                      $level   Verschachtelung der multipart-Teile, 1 = Nachricht selbst
     * @param list<string>                                                                                                             $text
     * @param list<string>                                                                                                             $html
     * @param list<Attachment|array{filename: string, mimeType: ?string, content: string, contentId: ?string, inline: bool}> $pending
     */
    private function readEntity(array $headers, string $blob, int $bodyStart, int $end, int $level, int $depth, array &$text, array &$html, array &$pending): void {
        $declared = isset($headers['content-type']);
        [$type, $parameters] = self::parameters($headers['content-type'][0] ?? 'text/plain');
        if (!str_contains($type, '/')) {
            $type = 'text/plain';
        }

        $boundary = $parameters['boundary'] ?? '';
        if (str_starts_with($type, 'multipart/') && $boundary !== '') {
            if ($level >= self::MAX_MIME_NESTING) {
                $this->limitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, self::MAX_MIME_NESTING, $level + 1, 'multipart-Teile zu tief verschachtelt.');
            }
            if (strlen($boundary) > self::MAX_BOUNDARY_LENGTH) {
                $this->malformed('Boundary zu lang.');
            }
            $alternative = $type === 'multipart/alternative';
            foreach ($this->splitParts($blob, $bodyStart, $end, $boundary) as [$partStart, $partEnd]) {
                [$partHeaders, $partBody] = $this->readHeaders($blob, $partStart, $partEnd);
                if ($alternative) {
                    // Varianten desselben Inhalts: je Art gilt die erste, nichts wird angehängt.
                    $partText = [];
                    $partHtml = [];
                    $this->readEntity($partHeaders, $blob, $partBody, $partEnd, $level + 1, $depth, $partText, $partHtml, $pending);
                    $text = $text === [] ? $partText : $text;
                    $html = $html === [] ? $partHtml : $html;

                    continue;
                }
                $this->readEntity($partHeaders, $blob, $partBody, $partEnd, $level + 1, $depth, $text, $html, $pending);
            }

            return;
        }
        if (str_starts_with($type, 'multipart/')) {
            // Ohne Boundary nicht zerlegbar: der Körper ist dann Text.
            $type = 'text/plain';
        }

        $encoding = strtolower(trim($headers['content-transfer-encoding'][0] ?? ''));
        [$disposition, $dispositionParameters] = self::parameters($headers['content-disposition'][0] ?? '');
        $filename = $dispositionParameters['filename'] ?? $parameters['name'] ?? '';

        if ($type === 'message/rfc822') {
            $pending[] = $this->readEmbedded($blob, $bodyStart, $end, $encoding, $filename, $depth);

            return;
        }

        if (($type === 'text/plain' || $type === 'text/html') && $filename === '' && $disposition !== 'attachment') {
            if ($this->structureOnly) {
                return;
            }
            $body = self::toUtf8(self::decodeBody(substr($blob, $bodyStart, max(0, $end - $bodyStart)), $encoding), $parameters['charset'] ?? null);
            if ($body !== '') {
                $type === 'text/html' ? $html[] = $body : $text[] = $body;
            }

            return;
        }

        if ($this->structureOnly) {
            $this->countAttachment(0);

            return;
        }
        $content = self::decodeBody(substr($blob, $bodyStart, max(0, $end - $bodyStart)), $encoding);
        $this->countAttachment(strlen($content));
        $contentId = self::nonBlank(trim($headers['content-id'][0] ?? '', " \t<>"));
        $pending[] = [
            'filename' => $filename,
            'mimeType' => $declared ? $type : null,
            'content' => $content,
            'contentId' => $contentId !== null ? self::toUtf8($contentId, null) : null,
            'inline' => $disposition === 'inline',
        ];
    }

    private function readEmbedded(string $blob, int $bodyStart, int $end, string $encoding, string $filename, int $depth): Attachment {
        if ($depth + 1 > $this->maxDepth) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_DEPTH, $this->maxDepth, $depth + 1, 'eingebettete Nachrichten zu tief verschachtelt.');
        }
        if ($encoding === 'base64' || $encoding === 'quoted-printable') {
            $inner = self::decodeBody(substr($blob, $bodyStart, max(0, $end - $bodyStart)), $encoding);
            $size = strlen($inner);
            $this->countAttachment($size);
            $message = $this->readMessage($inner, 0, $size, $depth + 1);
        } else {
            $size = max(0, $end - $bodyStart);
            $this->countAttachment($size);
            $message = $this->readMessage($blob, $bodyStart, $end, $depth + 1);
        }

        return new Attachment($filename, 'message/rfc822', '', $size, null, false, $message);
    }

    // ========================================================================
    // Aufbau
    // ========================================================================

    /**
     * Kopfbereich im Bereich [$start, $end): Kopfzeilen (Name klein, Werte
     * entfaltet), Beginn des Körpers und der Kopfbereich wie gespeichert.
     *
     * @return array{0: array<string, list<string>>, 1: int, 2: string}
     */
    private function readHeaders(string $blob, int $start, int $end): array {
        $length = $end - $start;
        if ($length <= 0) {
            return [[], $end, ''];
        }

        // Nur ein begrenztes Fenster ansehen — keine Kopie des ganzen Teils.
        $window = substr($blob, $start, min($length, self::MAX_HEADER_BYTES + 4));
        if ($window[0] === "\n") {
            return [[], $start + 1, ''];
        }
        if (str_starts_with($window, "\r\n")) {
            return [[], $start + 2, ''];
        }

        $lf = strpos($window, "\n\n");
        $crlf = strpos($window, "\n\r\n");
        if ($lf !== false && ($crlf === false || $lf < $crlf)) {
            $headerLength = $lf + 1;
            $bodyOffset = $lf + 2;
        } elseif ($crlf !== false) {
            $headerLength = $crlf + 1;
            $bodyOffset = $crlf + 3;
        } else {
            $headerLength = $length;
            $bodyOffset = $length;
        }
        $this->headerBytes += min($headerLength, self::MAX_HEADER_BYTES + 1);
        if ($headerLength > self::MAX_HEADER_BYTES) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, self::MAX_HEADER_BYTES, $headerLength, 'Kopfbereich zu groß.');
        }
        if ($this->headerBytes > self::MAX_TOTAL_HEADER_BYTES) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, self::MAX_TOTAL_HEADER_BYTES, $this->headerBytes, 'Kopfbereiche zusammen zu groß.');
        }

        $raw = substr($window, 0, $headerLength);
        $headers = [];
        foreach (preg_split('/\r?\n/', preg_replace('/\r?\n(?=[ \t])/', '', $raw) ?? $raw) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = strtolower(rtrim(substr($line, 0, $colon), " \t"));
            if ($name === '' || strcspn($name, " \t") !== strlen($name)) {
                continue;
            }
            $headers[$name][] = trim(substr($line, $colon + 1));
        }

        return [$headers, $start + $bodyOffset, rtrim($raw, "\r\n")];
    }

    /**
     * Teile eines multipart-Körpers: Bereiche zwischen den Trennzeilen
     * `--boundary`; ohne Schlusszeile reicht der letzte Teil bis zum Ende.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function splitParts(string $blob, int $start, int $end, string $boundary): array {
        if ($start >= $end) {
            return [];
        }
        $maxParts = max(self::MIN_PARTS, $this->maxAttachments * 4);
        $delimiter = '--' . $boundary;
        $delimiterLength = strlen($delimiter);
        // Erst zählen: ein Teppich aus Trennzeilen soll nicht Zeile für Zeile geprüft werden.
        $occurrences = substr_count($blob, $delimiter, $start, $end - $start);
        if ($occurrences > $maxParts + 1) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, $maxParts, $occurrences - 1, 'zu viele MIME-Teile.');
        }

        $parts = [];
        $partStart = null;
        $position = $start;
        while (($found = strpos($blob, $delimiter, $position)) !== false && $found + $delimiterLength <= $end) {
            $position = $found + $delimiterLength;
            if ($found > $start && $blob[$found - 1] !== "\n") {
                continue;
            }
            $after = $position;
            $closing = substr_compare($blob, '--', $after, 2) === 0 && $after + 2 <= $end;
            if ($closing) {
                $after += 2;
            }
            $after += strspn($blob, " \t", $after, max(0, $end - $after));
            if ($after < $end) {
                if ($blob[$after] === "\n") {
                    $after++;
                } elseif ($blob[$after] === "\r" && $after + 1 < $end && $blob[$after + 1] === "\n") {
                    $after += 2;
                } else {
                    continue;
                }
            }

            if ($partStart !== null) {
                $partEnd = $found;
                if ($partEnd > $partStart && $blob[$partEnd - 1] === "\n") {
                    $partEnd--;
                    if ($partEnd > $partStart && $blob[$partEnd - 1] === "\r") {
                        $partEnd--;
                    }
                }
                $parts[] = [$partStart, $partEnd];
            }
            $partStart = $closing ? null : $after;
            if ($closing) {
                break;
            }
            $position = $after;
        }
        if ($partStart !== null) {
            $parts[] = [$partStart, $end];
        }

        $this->parts += count($parts);
        if ($this->parts > $maxParts) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_STRUCTURE, $maxParts, $this->parts, 'zu viele MIME-Teile.');
        }

        return $parts;
    }

    // ========================================================================
    // Kopfzeilen
    // ========================================================================

    /**
     * Wert mit Parametern (Content-Type, Content-Disposition): Hauptwert klein
     * und die Parameter, Fortsetzungen und Zeichensatz nach RFC 2231 aufgelöst.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function parameters(string $value): array {
        $length = strlen($value);
        $position = strcspn($value, ';');
        $main = strtolower(trim(substr($value, 0, $position)));

        $raw = [];
        while ($position < $length) {
            $position++;
            $position += strspn($value, " \t", $position);
            $span = strcspn($value, '=;', $position);
            $name = strtolower(trim(substr($value, $position, $span)));
            $position += $span;
            if ($position >= $length || $value[$position] === ';') {
                continue;
            }
            $position++;
            $position += strspn($value, " \t", $position);
            if ($position < $length && $value[$position] === '"') {
                $position++;
                $parameter = '';
                while ($position < $length) {
                    $span = strcspn($value, '"\\', $position);
                    $parameter .= substr($value, $position, $span);
                    $position += $span;
                    if ($position >= $length) {
                        break;
                    }
                    if ($value[$position] === '\\' && $position + 1 < $length) {
                        $parameter .= $value[$position + 1];
                        $position += 2;

                        continue;
                    }
                    $position++;

                    break;
                }
                $position += strcspn($value, ';', $position);
            } else {
                $span = strcspn($value, ';', $position);
                $parameter = trim(substr($value, $position, $span));
                $position += $span;
            }
            if ($name !== '' && !isset($raw[$name])) {
                $raw[$name] = $parameter;
            }
        }

        $parameters = [];
        $segments = [];
        foreach ($raw as $name => $parameter) {
            $name = (string) $name;
            if (!str_contains($name, '*')) {
                $parameters[$name] = self::collapse(self::decodeWords($parameter));
            } elseif (preg_match('/^([^*]+)(?:\*(\d{1,3}))?(\*)?$/', $name, $match) === 1) {
                $segments[$match[1]][(int) ($match[2] ?? 0)] = [$parameter, ($match[3] ?? '') === '*'];
            }
        }
        foreach ($segments as $name => $list) {
            ksort($list);
            $charset = null;
            $joined = '';
            foreach ($list as $index => [$parameter, $extended]) {
                if ($extended && $index === array_key_first($list)) {
                    $pieces = explode("'", $parameter, 3);
                    if (count($pieces) === 3) {
                        $charset = $pieces[0];
                        $parameter = $pieces[2];
                    }
                }
                $joined .= $extended ? rawurldecode($parameter) : $parameter;
            }
            $parameters[(string) $name] = self::collapse(self::toUtf8($joined, $charset));
        }

        return [$main, $parameters];
    }

    /**
     * Adressliste (From, To, Cc, Bcc): Name und Adresse je Eintrag. Zerlegt
     * wird der rohe Wert — kodierte Wörter erst danach, damit ein kodiertes
     * Komma oder Anführungszeichen die Liste nicht teilt. Gruppen
     * (`Team: a@example.com, b@example.com;`) liefern ihre Mitglieder.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function addresses(string $value): array {
        $out = [];
        $length = strlen($value);
        $position = 0;
        $phrase = '';
        $angle = null;
        $comment = '';

        while ($position < $length) {
            $span = strcspn($value, '"(<[,;:\\', $position);
            if ($span > 0) {
                $phrase .= substr($value, $position, $span);
                $position += $span;

                continue;
            }
            switch ($value[$position]) {
                case '"':
                    $position++;
                    while ($position < $length) {
                        $span = strcspn($value, '"\\', $position);
                        $phrase .= substr($value, $position, $span);
                        $position += $span;
                        if ($position >= $length) {
                            break;
                        }
                        if ($value[$position] === '\\' && $position + 1 < $length) {
                            $phrase .= $value[$position + 1];
                            $position += 2;

                            continue;
                        }
                        $position++;

                        break;
                    }

                    break;
                case '(':
                    $position++;
                    $nesting = 1;
                    $comment = '';
                    while ($position < $length && $nesting > 0) {
                        $span = strcspn($value, '()\\', $position);
                        $comment .= substr($value, $position, $span);
                        $position += $span;
                        if ($position >= $length) {
                            break;
                        }
                        if ($value[$position] === '\\' && $position + 1 < $length) {
                            $comment .= $value[$position + 1];
                            $position += 2;

                            continue;
                        }
                        $nesting += $value[$position] === '(' ? 1 : -1;
                        if ($nesting > 0) {
                            $comment .= $value[$position];
                        }
                        $position++;
                    }
                    $comment = trim($comment);

                    break;
                case '<':
                    $close = strpos($value, '>', $position + 1);
                    $angle = $close === false ? substr($value, $position + 1) : substr($value, $position + 1, $close - $position - 1);
                    $position = $close === false ? $length : $close + 1;

                    break;
                case '[':
                    // Domain-Literal (auch IPv6 mit Doppelpunkten) am Stück übernehmen.
                    $close = strpos($value, ']', $position + 1);
                    $close = $close === false ? $length - 1 : $close;
                    $phrase .= substr($value, $position, $close - $position + 1);
                    $position = $close + 1;

                    break;
                case ':':
                    // Gruppenname verwerfen, die Mitglieder folgen.
                    $phrase = '';
                    $comment = '';
                    $position++;

                    break;
                case '\\':
                    $phrase .= $value[$position + 1] ?? '';
                    $position += 2;

                    break;
                default:
                    $entry = self::mailbox($phrase, $angle, $comment);
                    if ($entry !== null) {
                        $out[] = $entry;
                    }
                    $phrase = '';
                    $angle = null;
                    $comment = '';
                    $position++;
            }
        }
        $entry = self::mailbox($phrase, $angle, $comment);
        if ($entry !== null) {
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Ein Eintrag der Adressliste aus seinen Bestandteilen; null, wenn keine Adresse übrig bleibt.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function mailbox(string $phrase, ?string $angle, string $comment): ?array {
        $text = trim($phrase);
        if ($angle !== null) {
            $address = trim($angle);
            $route = strrpos($address, ':');
            if (str_starts_with($address, '@') && $route !== false) {
                $address = substr($address, $route + 1);
            }
            $name = $text !== '' ? $text : $comment;
        } else {
            $address = str_contains($text, '@') ? (preg_replace('/\s+/', '', $text) ?? $text) : $text;
            $name = $comment;
        }

        return $address === '' ? null : [self::collapse(self::decodeWords($name)), self::toUtf8($address, null)];
    }

    /**
     * Kodierte Wörter (RFC 2047) nach UTF-8. Leerraum zwischen benachbarten
     * Wörtern entfällt; Wörter gleichen Zeichensatzes werden als Bytes
     * zusammengefügt, bevor der Zeichensatz gewandelt wird — sonst zerfiele ein
     * Zeichen, das der Absender über zwei Wörter verteilt hat.
     */
    private static function decodeWords(string $value): string {
        if (!str_contains($value, '=?')) {
            return self::toUtf8($value, null);
        }
        $word = '=\?[^?\s]+\?[bBqQ]\?[^?]*\?=';
        $value = preg_replace('/(' . $word . ')\s+(?=' . $word . ')/', '$1', $value) ?? $value;
        $value = preg_replace_callback('/(?:' . $word . ')+/', static function (array $run): string {
            preg_match_all('/=\?([^?\s*]+)(?:\*[^?\s]*)?\?([bBqQ])\?([^?]*)\?=/', $run[0], $words, PREG_SET_ORDER);
            $out = '';
            $bytes = '';
            $charset = null;
            foreach ($words as [, $wordCharset, $wordEncoding, $payload]) {
                if ($charset !== null && strcasecmp($charset, $wordCharset) !== 0) {
                    $out .= self::toUtf8($bytes, $charset);
                    $bytes = '';
                }
                $charset = $wordCharset;
                $bytes .= strtolower($wordEncoding) === 'b'
                    ? self::decodeBody($payload, 'base64')
                    : quoted_printable_decode(str_replace('_', ' ', $payload));
            }

            return $out . ($charset !== null ? self::toUtf8($bytes, $charset) : $run[0]);
        }, $value) ?? $value;

        return self::toUtf8($value, null);
    }

    private static function date(?string $value): ?DateTimeImmutable {
        $value = self::nonBlank($value);
        if ($value === null) {
            return null;
        }
        $value = self::collapse(preg_replace('/\([^()]*\)/', '', $value) ?? $value);
        $utc = new DateTimeZone('UTC');
        try {
            foreach (self::DATE_FORMATS as $format) {
                $date = DateTimeImmutable::createFromFormat($format, $value);
                if ($date !== false) {
                    return $date->setTimezone($utc);
                }
            }
            // Freie Schreibweisen nur mit Jahr und Uhrzeit, nie relative Angaben ("tomorrow").
            if (preg_match('/\d{4}/', $value) !== 1 || preg_match('/\d{1,2}:\d{2}/', $value) !== 1) {
                return null;
            }

            return (new DateTimeImmutable($value))->setTimezone($utc);
        } catch (Throwable) { // auch der ValueError bei einem NUL-Byte
            return null;
        }
    }

    /** @return list<string> */
    private static function messageIds(?string $value): array {
        $value = self::nonBlank($value);
        if ($value === null) {
            return [];
        }
        if (preg_match_all('/<[^<>\s]+>/', $value, $matches) > 0) {
            return $matches[0];
        }

        return preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    // ========================================================================
    // Hilfen
    // ========================================================================

    /** Körper nach Content-Transfer-Encoding; 7bit, 8bit, binary und Unbekanntes bleiben wie sie sind. */
    private static function decodeBody(string $raw, string $encoding): string {
        if ($encoding === 'quoted-printable') {
            return quoted_printable_decode($raw);
        }
        if ($encoding !== 'base64') {
            return $raw;
        }
        // base64_decode() bricht an Füllzeichen mitten im Text ab (zeilenweise kodierte Körper).
        $clean = rtrim(preg_replace('/[^A-Za-z0-9+\/=]+/', '', $raw) ?? '', '=');
        if (!str_contains($clean, '=')) {
            return (string) base64_decode($clean, false);
        }
        $out = '';
        foreach (preg_split('/=+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
            $out .= (string) base64_decode($chunk, false);
        }

        return $out;
    }

    /**
     * Text nach UTF-8: mit Zeichensatz gewandelt, ohne oder mit unbekanntem
     * Zeichensatz als UTF-8 gelesen und sonst als Windows-1252 gedeutet.
     */
    private static function toUtf8(string $text, ?string $charset): string {
        if ($text === '') {
            return '';
        }
        $charset = strtolower(trim((string) $charset));
        if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'utf8' && $charset !== 'us-ascii' && $charset !== 'ascii') {
            try {
                return mb_scrub(StringHelper::convertToUtf8($text, $charset), 'UTF-8');
            } catch (Throwable) {
                // unbekannter Zeichensatz: wie ohne Angabe
            }
        }
        if ($charset === 'utf-8' || $charset === 'utf8') {
            return mb_scrub($text, 'UTF-8');
        }

        return mb_scrub(StringHelper::repairInvalidUtf8($text), 'UTF-8');
    }

    /** Leerraum zusammengezogen und getrimmt (entfaltete Kopfzeilen, Namen). */
    private static function collapse(string $value): string {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /** Getrimmter Wert, null wenn leer. */
    private static function nonBlank(?string $value): ?string {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    /** @throws DocumentLimitExceededException */
    private function countAttachment(int $size): void {
        if (++$this->attachmentCount > $this->maxAttachments) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_ENTRIES, $this->maxAttachments, $this->attachmentCount, 'zu viele Anhänge.');
        }
        $this->attachmentBytes += $size;
        if ($this->attachmentBytes > $this->maxAttachmentBytes) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_BYTES, $this->maxAttachmentBytes, $this->attachmentBytes, 'Anhänge zusammen zu groß.');
        }
    }

    /** @throws DocumentLimitExceededException */
    private function assertSize(int $size, int $maxFileBytes): void {
        if ($size > $maxFileBytes) {
            $this->limitExceeded(DocumentLimitExceededException::KIND_BYTES, $maxFileBytes, $size, 'Datei zu groß.');
        }
    }

    /** @throws InvalidArgumentException */
    private static function assertLimits(int $maxFileBytes, int $maxAttachments, int $maxAttachmentBytes, int $maxDepth): void {
        if ($maxFileBytes <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxFileBytes muss > 0 sein, erhalten: $maxFileBytes");
        }
        if ($maxAttachments < 0 || $maxAttachmentBytes < 0 || $maxDepth < 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Grenzen dürfen nicht negativ sein (maxAttachments $maxAttachments, maxAttachmentBytes $maxAttachmentBytes, maxDepth $maxDepth).");
        }
    }

    /** @throws DocumentLimitExceededException */
    private function limitExceeded(string $kind, int $limit, int $actual, string $message): never {
        $text = 'E-Mail-Nachricht' . ($this->documentName !== null ? ' ' . $this->documentName : '') . ': ' . $message;
        self::logError($text);

        throw new DocumentLimitExceededException($text, $kind, $limit, $actual, $this->documentName);
    }

    /** @throws MalformedDocumentException */
    private function malformed(string $message): never {
        $text = 'E-Mail-Nachricht' . ($this->documentName !== null ? ' ' . $this->documentName : '') . ': ' . $message;
        self::logError($text);

        throw new MalformedDocumentException($text, $this->documentName);
    }
}
