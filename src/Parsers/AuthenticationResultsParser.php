<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AuthenticationResultsParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Entities\Mail\{AuthenticationResult, AuthenticationResults};
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use ERRORToolkit\Traits\ErrorLog;

/**
 * Liest den Wert einer Kopfzeile `Authentication-Results` (RFC 8601) oder
 * `ARC-Authentication-Results` (RFC 8617, mit Instanz `i=`), ohne den Namen
 * der Kopfzeile.
 *
 * Syntax nach RFC 8601 Abschnitt 2.2: authserv-id mit optionaler Version,
 * dann `none` oder Ergebnisse `methode[/version]=ergebnis` mit `reason=` und
 * Eigenschaften `ptype.property=wert`. Kommentare (auch verschachtelt),
 * Quoted Strings, Faltung und Leerraum um `=`, `.` und `/` sind erlaubt;
 * Methoden, Ergebnisse und Eigenschaftsnamen werden kleingeschrieben.
 *
 * Geduldet, weil Microsoft 365 so schreibt (learn.microsoft.com, „Anti-spam
 * message headers“ und „How email authentication works in Microsoft 365“):
 * ein Kopf ohne authserv-id, Eigenschaften ohne Typ (`action=none`) und
 * Abschnitte aus nur einem Wort zwischen den Ergebnissen (`; contoso.com;`),
 * letztere nur in Köpfen ohne authserv-id. Leere Abschnitte (`;;`, `;` am
 * Ende) werden übergangen.
 *
 * Fehler: {@see parse()} wirft {@see MalformedDocumentException} bei kaputter
 * Syntax oder einer anderen Kopfversion als 1 (RFC 8601 Abschnitt 2.6) und
 * {@see DocumentLimitExceededException} über den Grenzen (`bytes`, `entries`,
 * `depth`); {@see tryParse()} liefert dann null. Meldungen nennen nur
 * Byte-Positionen, nie Inhalte.
 *
 * @example
 * ```php
 * $results = AuthenticationResultsParser::selectTrusted($headerValues, ['mx.example.org']);
 * $dmarc = $results?->getResult('dmarc');
 * if ($dmarc !== null && $dmarc->getResult() === 'pass') {
 *     $from = $dmarc->getProperty('header.from');
 * }
 * ```
 *
 * @phpstan-type Token array{0: int, 1: string, 2: string, 3: bool, 4: int}
 */
final class AuthenticationResultsParser {
    use ErrorLog;

    /** Längster Wert einer Kopfzeile in Byte. */
    public const MAX_BYTES = 32768;

    /** Höchstzahl der Ergebnisse einer Kopfzeile. */
    public const MAX_RESULTS = 100;

    /** Tiefste Verschachtelung von Kommentaren. */
    public const MAX_COMMENT_DEPTH = 32;

    /** So viele Kopfzeilen liest {@see selectTrusted()} von oben; darunter sucht es nicht weiter. */
    public const MAX_SELECT_HEADERS = 100;

    private const WORD = 1;

    private const QUOTED = 2;

    private const EQUALS = 3;

    private const TOKEN_STOP = " \t\r\n();=\"";

    private function __construct(private readonly bool $arc) {}

    /**
     * Liest den Wert einer Kopfzeile.
     *
     * @param bool $arc true für `ARC-Authentication-Results` (beginnt mit `i=`).
     * @throws MalformedDocumentException     Bei kaputter Syntax oder unbekannter Version.
     * @throws DocumentLimitExceededException Über den Grenzen der Klasse.
     */
    public static function parse(string $value, bool $arc = false): AuthenticationResults {
        $parser = new self($arc);
        try {
            return $parser->decode($value);
        } catch (MalformedDocumentException|DocumentLimitExceededException $exception) {
            self::logError($exception->getMessage());

            throw $exception;
        }
    }

    /** Wie {@see parse()}, liefert aber null bei null, leerem oder kaputtem Wert. */
    public static function tryParse(?string $value, bool $arc = false): ?AuthenticationResults {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return (new self($arc))->decode($value);
        } catch (MalformedDocumentException|DocumentLimitExceededException) {
            return null;
        }
    }

    /**
     * Wählt die oberste Kopfzeile eines vertrauenswürdigen Prüfdienstes.
     *
     * Kopfzeilen werden oben angefügt (RFC 8601 Abschnitt 4.1); alles unter
     * der eigenen kann der Absender geschrieben haben. Deshalb gilt die erste
     * Kopfzeile von oben, deren authserv-id in `$trustedAuthservIds` steht.
     * Verglichen werden die Bytes ohne ASCII-Groß-/Kleinschreibung; eine IDN
     * gilt in beiden Formen (U- und A-Label). Unicode-Varianten wie vollbreite
     * Punkte oder ein weiches Trennzeichen gelten nicht: Der Eingangsserver
     * hält sie für fremd und lässt sie stehen. Kopfzeilen fremder Dienste
     * werden übersprungen, ohne dass ihr Rest gelesen wird.
     *
     * Eine Kopfzeile ohne authserv-id (Microsoft 365) zählt nur mit
     * `$acceptTopmostWithoutAuthservId` und nur an erster Stelle: Eine solche
     * weiter unten könnte vom Absender stammen.
     *
     * Kaputte Kopfzeilen: Lässt sich bei einer Kopfzeile nicht einmal die
     * authserv-id lesen oder ist die gewählte Kopfzeile selbst kaputt (auch
     * Version ≠ 1 oder Grenze überschritten), endet die Suche mit null und
     * einer Warnung im Log. Weitersuchen hieße, eine tiefere und damit
     * womöglich gefälschte Kopfzeile zu nehmen. Die Methode wirft nie wegen
     * des Inhalts der Kopfzeilen.
     *
     * Sicher ist die Auswahl nur, wenn der eigene Eingangsserver fremde
     * Kopfzeilen mit seiner authserv-id entfernt (RFC 8601 Abschnitt 5).
     *
     * @param iterable<string> $headerValues        Werte aller Kopfzeilen dieses Namens, oben zuerst.
     * @param array<string>    $trustedAuthservIds  authserv-ids der eigenen Prüfdienste.
     * @param bool             $arc                 Werte von `ARC-Authentication-Results`.
     */
    public static function selectTrusted(iterable $headerValues, array $trustedAuthservIds, bool $acceptTopmostWithoutAuthservId = false, bool $arc = false): ?AuthenticationResults {
        $trusted = [];
        foreach ($trustedAuthservIds as $id) {
            foreach (self::authservForms($id) as $form) {
                $trusted[$form] = true;
            }
        }

        $parser = new self($arc);
        $position = 0;
        foreach ($headerValues as $value) {
            if ($position >= self::MAX_SELECT_HEADERS) {
                self::logWarning("{$parser->label()}: mehr als " . self::MAX_SELECT_HEADERS . ' Kopfzeilen ohne vertrauenswürdige, Suche beendet.');

                return null;
            }
            $position++;

            try {
                [, $authservId] = $parser->head($parser->segments($parser->checked($value), $arc ? 2 : 1));
            } catch (MalformedDocumentException|DocumentLimitExceededException $exception) {
                self::logWarning("Kopfzeile Nr. {$position} nicht lesbar, Suche beendet ohne Ergebnis. {$exception->getMessage()}");

                return null;
            }

            $isTrusted = $authservId === null
                ? $acceptTopmostWithoutAuthservId && $position === 1
                : isset($trusted[strtolower($authservId)]);
            if (!$isTrusted) {
                continue;
            }

            try {
                return $parser->decode($value);
            } catch (MalformedDocumentException|DocumentLimitExceededException $exception) {
                self::logWarning("Vertrauenswürdige Kopfzeile Nr. {$position} nicht lesbar, kein Ergebnis. {$exception->getMessage()}");

                return null;
            }
        }

        return null;
    }

    // ========================================================================
    // Lesen
    // ========================================================================

    private function decode(string $value): AuthenticationResults {
        $segments = $this->segments($this->checked($value));
        [$instance, $authservId, $version, $first] = $this->head($segments);
        if ($version !== 1) {
            $this->malformed("Version {$version} wird nicht unterstützt.");
        }

        return new AuthenticationResults($authservId, $this->results($segments, $first, $authservId !== null), $instance);
    }

    private function checked(string $value): string {
        if (strlen($value) > self::MAX_BYTES) {
            $message = "{$this->label()}: " . strlen($value) . ' Byte bei einer Grenze von ' . self::MAX_BYTES . ' Byte.';

            throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_BYTES, self::MAX_BYTES, strlen($value));
        }
        if (trim($value) === '') {
            $this->malformed('Wert ist leer.');
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $this->malformed('kein gültiges UTF-8.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value, $match, PREG_OFFSET_CAPTURE) === 1) {
            $this->malformed("Steuerzeichen an Byte {$match[0][1]}.");
        }

        return $value;
    }

    /**
     * Zerlegt den Wert an `;` außerhalb von Kommentaren und Quoted Strings in
     * Abschnitte aus Wörtern, Quoted Strings und `=`. Mit `$limit` endet das
     * Lesen nach so vielen Abschnitten (Kopf für {@see selectTrusted()}).
     *
     * @return list<list<Token>>
     */
    private function segments(string $value, ?int $limit = null): array {
        $segments = [];
        $current = [];
        $length = strlen($value);
        $spaced = true;
        $i = 0;
        while ($i < $length) {
            $char = $value[$i];
            if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
                $spaced = true;
                $i++;
            } elseif ($char === '(') {
                $i = $this->skipComment($value, $i);
                $spaced = true;
            } elseif ($char === ')') {
                $this->malformed("schließende Klammer ohne öffnende an Byte {$i}.");
            } elseif ($char === ';') {
                $segments[] = $current;
                $current = [];
                $spaced = true;
                $i++;
                if ($limit !== null && count($segments) >= $limit) {
                    return $segments;
                }
            } elseif ($char === '=') {
                $current[] = [self::EQUALS, '=', '=', $spaced, $i];
                $spaced = false;
                $i++;
            } elseif ($char === '"') {
                [$text, $end] = $this->quoted($value, $i);
                $current[] = [self::QUOTED, $text, substr($value, $i, $end - $i), $spaced, $i];
                $spaced = false;
                $i = $end;
            } else {
                $span = strcspn($value, self::TOKEN_STOP, $i);
                $word = substr($value, $i, $span);
                $current[] = [self::WORD, $word, $word, $spaced, $i];
                $spaced = false;
                $i += $span;
            }
        }
        $segments[] = $current;

        return $segments;
    }

    private function skipComment(string $value, int $start): int {
        $length = strlen($value);
        $depth = 0;
        $i = $start;
        while ($i < $length) {
            $char = $value[$i];
            if ($char === '\\') {
                $i += 2;

                continue;
            }
            if ($char === '(') {
                if (++$depth > self::MAX_COMMENT_DEPTH) {
                    $message = "{$this->label()}: Kommentare ab Byte {$start} tiefer als " . self::MAX_COMMENT_DEPTH . ' Ebenen.';

                    throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_DEPTH, self::MAX_COMMENT_DEPTH);
                }
            } elseif ($char === ')' && --$depth === 0) {
                return $i + 1;
            }
            $i++;
            $i += strcspn($value, '\\()', $i);
        }
        $this->malformed("Kommentar ab Byte {$start} nicht geschlossen.");
    }

    /** @return array{0: string, 1: int} Inhalt und Position hinter dem schließenden Anführungszeichen */
    private function quoted(string $value, int $start): array {
        $length = strlen($value);
        $text = '';
        $i = $start + 1;
        while ($i < $length) {
            $span = strcspn($value, "\"\\\r\n", $i);
            $text .= substr($value, $i, $span);
            $i += $span;
            if ($i >= $length) {
                break;
            }
            $char = $value[$i];
            if ($char === '"') {
                return [$text, $i + 1];
            }
            if ($char === '\\') {
                if ($i + 1 >= $length) {
                    break;
                }
                $text .= $value[$i + 1];
                $i += 2;

                continue;
            }
            // Zeilenumbruch einer Faltung
            $i++;
        }
        $this->malformed("Anführungszeichen ab Byte {$start} nicht geschlossen.");
    }

    // ========================================================================
    // Aufbau
    // ========================================================================

    /**
     * @param list<list<Token>> $segments
     * @return array{0: ?int, 1: ?string, 2: int, 3: int} ARC-Instanz, authserv-id, Version, erster Ergebnis-Abschnitt
     */
    private function head(array $segments): array {
        $index = 0;
        $instance = null;
        if ($this->arc) {
            $segment = $segments[0];
            if (count($segment) !== 3 || $segment[0][0] !== self::WORD || strtolower($segment[0][1]) !== 'i'
                || $segment[1][0] !== self::EQUALS || $segment[2][0] !== self::WORD || preg_match('/^[0-9]{1,2}$/D', $segment[2][1]) !== 1
                || (int) $segment[2][1] < 1 || (int) $segment[2][1] > 50) {
                $this->malformed('Instanz "i=" (1–50) fehlt am Anfang.');
            }
            $instance = (int) $segment[2][1];
            $index = 1;
            if (!isset($segments[1])) {
                $this->malformed('nach der Instanz fehlt der Inhalt.');
            }
        }

        $segment = $segments[$index];
        foreach ($segment as $token) {
            if ($token[0] === self::EQUALS) {
                return [$instance, null, 1, $index];
            }
        }
        if ($segment === [] || count($segment) > 2) {
            $this->malformed('authserv-id fehlt oder ist mehrteilig.');
        }
        [$id] = $segment;
        $authservId = $id[0] === self::QUOTED ? $id[1] : $id[2];
        if ($authservId === '' || ($id[0] === self::WORD && preg_match('/[<>@,:\\\\\/\[\]?]/', $authservId) === 1)) {
            $this->malformed("authserv-id an Byte {$id[4]} ist ungültig.");
        }
        $version = 1;
        if (isset($segment[1])) {
            if ($segment[1][0] !== self::WORD || preg_match('/^[0-9]{1,9}$/D', $segment[1][1]) !== 1) {
                $this->malformed("Version an Byte {$segment[1][4]} ist ungültig.");
            }
            $version = (int) $segment[1][1];
        }

        return [$instance, $authservId, $version, $index + 1];
    }

    /**
     * @param list<list<Token>> $segments
     * @return list<AuthenticationResult>
     */
    private function results(array $segments, int $first, bool $hasAuthservId): array {
        $results = [];
        $none = false;
        $count = count($segments);
        for ($s = $first; $s < $count; $s++) {
            $segment = $segments[$s];
            if ($segment === []) {
                continue;
            }
            if (count($segment) === 1 && $segment[0][0] === self::WORD && strtolower($segment[0][1]) === 'none') {
                $none = true;

                continue;
            }
            if (!in_array(self::EQUALS, array_column($segment, 0), true)) {
                // Microsoft schreibt zwischen die Ergebnisse die Domain des Empfängers.
                if (!$hasAuthservId && count($segment) === 1) {
                    continue;
                }
                $this->malformed("Abschnitt an Byte {$segment[0][4]} enthält kein Ergebnis.");
            }
            if (count($results) >= self::MAX_RESULTS) {
                $message = "{$this->label()}: mehr als " . self::MAX_RESULTS . ' Ergebnisse.';

                throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_ENTRIES, self::MAX_RESULTS);
            }
            $results[] = $this->result($segment);
        }
        if ($none && $results !== []) {
            $this->malformed('"none" steht neben Ergebnissen.');
        }

        return $results;
    }

    /** @param list<Token> $tokens */
    private function result(array $tokens): AuthenticationResult {
        $pairs = $this->pairs($tokens);
        [$key, $value, $quoted, $offset] = $pairs[0];
        if (preg_match('/^([a-z0-9-]*[a-z0-9])(?:\/([0-9]{1,9}))?$/iD', $key, $method) !== 1) {
            $this->malformed("Methode an Byte {$offset} ist ungültig.");
        }
        if ($quoted || preg_match('/^[a-z0-9-]*[a-z0-9]$/iD', $value) !== 1) {
            $this->malformed("Ergebnis der Methode an Byte {$offset} ist ungültig.");
        }

        $reason = null;
        $properties = [];
        foreach (array_slice($pairs, 1) as [$name, $propertyValue, , $position]) {
            $name = strtolower($name);
            if ($name === 'reason') {
                $reason ??= $propertyValue;

                continue;
            }
            if (preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/D', $name) !== 1) {
                $this->malformed("Eigenschaft an Byte {$position} ist ungültig.");
            }
            if (!array_key_exists($name, $properties)) {
                $properties[$name] = $propertyValue;
            }
        }

        $version = isset($method[2]) ? (int) $method[2] : 1;

        return new AuthenticationResult(strtolower($method[1]), $version, strtolower($value), $reason, $properties);
    }

    /**
     * Folge `name=wert`. Ein Wert ist ein Wort oder Quoted String; was ohne
     * Leerraum anschließt, gehört dazu (`"j doe"@example.com`, `abc==`).
     *
     * @param list<Token> $tokens
     * @return non-empty-list<array{0: string, 1: string, 2: bool, 3: int}> Name, Wert, Wert war Quoted String, Position
     */
    private function pairs(array $tokens): array {
        $pairs = [];
        $count = count($tokens);
        $i = 0;
        while ($i < $count) {
            $start = $i;
            while ($i < $count && $tokens[$i][0] === self::WORD) {
                $i++;
            }
            if ($i === $start || $i >= $count || $tokens[$i][0] !== self::EQUALS) {
                $this->malformed('Angabe an Byte ' . $tokens[min($i, $count - 1)][4] . ' ohne "name=wert".');
            }
            $key = $this->joinKey(array_slice($tokens, $start, $i - $start));
            $i++;

            $value = '';
            $quoted = false;
            if ($i < $count) {
                $first = $tokens[$i];
                if ($first[0] === self::EQUALS) {
                    $this->malformed("Wert an Byte {$first[4]} fehlt.");
                }
                $i++;
                $value = $first[1];
                $quoted = $first[0] === self::QUOTED;
                $raw = $first[2];
                while ($i < $count && !$tokens[$i][3]
                    && ($first[0] !== self::QUOTED || ($tokens[$i][0] === self::WORD && str_starts_with($tokens[$i][1], '@')))) {
                    $raw .= $tokens[$i][2];
                    $value = $raw;
                    $quoted = false;
                    $i++;
                }
            }
            $pairs[] = [$key, $value, $quoted, $tokens[$start][4]];
        }
        if ($pairs === []) {
            $this->malformed('Abschnitt ohne Ergebnis.');
        }

        return $pairs;
    }

    /**
     * Leerraum ist nur um "." und "/" erlaubt (`policy . expired`, `dkim / 1`).
     *
     * @param list<Token> $words
     */
    private function joinKey(array $words): string {
        $key = $words[0][1];
        $count = count($words);
        for ($k = 1; $k < $count; $k++) {
            $next = $words[$k][1];
            if (!str_ends_with($key, '.') && !str_ends_with($key, '/') && !str_starts_with($next, '.') && !str_starts_with($next, '/')) {
                $this->malformed("zwei Wörter vor \"=\" an Byte {$words[$k][4]}.");
            }
            $key .= $next;
        }

        return $key;
    }

    // ========================================================================
    // Hilfen
    // ========================================================================

    /**
     * Schreibweisen einer vertrauten authserv-id: wie angegeben, als A-Label
     * und als U-Label. Abgebildet wird nur diese Seite, nie die Kopfzeile.
     *
     * @return list<string>
     */
    private static function authservForms(string $id): array {
        $id = trim($id);
        if ($id === '') {
            return [];
        }
        $forms = [strtolower($id)];
        $ascii = idn_to_ascii($id, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($ascii !== false && $ascii !== '') {
            $forms[] = strtolower($ascii);
            $unicode = idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);
            if ($unicode !== false && $unicode !== '') {
                $forms[] = strtolower($unicode);
            }
        }

        return $forms;
    }

    private function label(): string {
        return $this->arc ? 'ARC-Authentication-Results' : 'Authentication-Results';
    }

    /** @throws MalformedDocumentException */
    private function malformed(string $message): never {
        throw new MalformedDocumentException("{$this->label()}: {$message}");
    }
}
