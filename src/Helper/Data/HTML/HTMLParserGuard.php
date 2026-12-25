<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLParserGuard.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data\HTML;

/**
 * Hält Eingaben von den HTML-Parsern fern, an denen sie quadratisch rechnen
 * oder den Rest des Dokuments weglassen.
 *
 * Der HTML5-Parser sucht je Blockelement in allen offenen Elementen und baut
 * in jedem neuen Absatz alle noch offenen Formate nach; 16 KB kosteten so 17 s
 * und über 1 GB. Beide Parser vergleichen jedes Attribut mit allen vorigen des
 * Elements. Geschätzt wird am Text und im Zweifel zu hoch: Ein Endtag zählt
 * nur, wenn es das zuletzt geöffnete Element schließt.
 *
 * libxml2 hört ohne `LIBXML_PARSEHUGE` bei Tiefe 256 auf zu lesen, ab 2.14 mit
 * dem Schalter bei 2048; `loadHTML()` meldet trotzdem Erfolg. Wer lädt, fragt
 * {@see aborted()} und liest dann den Text aus {@see HTMLDepthLimiter}.
 *
 * @internal Baustein von {@see HTMLSanitizer} und {@see \CommonToolkit\Parsers\HTMLDocumentParser}.
 */
final class HTMLParserGuard {
    /** Seit dieser Fassung zerlegt libxml2 den Text wie im HTML5-Standard. */
    public const HTML5_TOKENIZER = 21400;

    /** So viele Attribute liest ein Parser höchstens je Element. */
    public const MAX_ATTRIBUTES = 200;

    /** So viele Elemente dürfen für den HTML5-Parser zugleich offen sein. */
    private const MAX_OPEN = 1000;

    /** Offene Formate, über alle Tags summiert: so viele Elemente baut der HTML5-Parser höchstens nach. */
    private const MAX_REOPENED = 100_000;

    /** Bis zu so vielen Tags lohnt keine Schätzung. */
    private const ALWAYS_FINE = 300;

    /** Elemente ohne Inhalt, `p`, das sich selbst schließt, und die Hülle: Sie verschachteln nicht. */
    public const NEVER_NESTED = [
        'html', 'head', 'body', 'p', 'area', 'base', 'basefont', 'bgsound', 'br', 'col', 'embed', 'frame', 'hr', 'img', 'input',
        'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    /** Elemente, deren Inhalt der HTML5-Tokenizer nicht als Tags liest. */
    public const RAW_TEXT = 'script|style|title|textarea|xmp|iframe|noembed|noframes';

    private const FORMATS = ['a', 'b', 'big', 'code', 'em', 'font', 'i', 'nobr', 's', 'small', 'strike', 'strong', 'tt', 'u'];

    /** Ein Attribut samt Trenner davor, geschnitten wie im HTML5-Standard. */
    private const ATTRIBUTE = <<<'REGEX'
        [\t\n\f\r\x20/]*+[^\t\n\f\r\x20/>][^\t\n\f\r\x20/>=]*+(?:[\t\n\f\r\x20]*+=[\t\n\f\r\x20]*+(?:"[^"]*+(?:"|\z)|'[^']*+(?:'|\z)|[^\t\n\f\r\x20>"'][^\t\n\f\r\x20>]*+)?+)?+
        REGEX;

    /**
     * Schließt Tags mit mehr als {@see MAX_ATTRIBUTES} Attributen nach dem
     * letzten erlaubten; der Rest wird Text. Geprüft wird jeder mögliche
     * Taganfang, ohne zu raten, ob er in einem Kommentar oder Skript steht:
     * Dort fällt das eingefügte Zeichen mit dem Inhalt weg. `<a<a<a` ist ein
     * einziger Name; was in ihm wieder wie ein Anfang aussieht, hat dieselben
     * Attribute und wird übersprungen.
     */
    public static function capAttributes(string $html): string {
        $pattern = '~</?+[a-z][^\t\n\f\r\x20/>]*+(*SKIP)(?=(?:' . self::ATTRIBUTE . '){' . self::MAX_ATTRIBUTES . '}()' . self::ATTRIBUTE . ')~i';
        $offset = 0;
        while (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $html = substr_replace($html, ' >', $match[1][1], 0);
            $offset = $match[0][1] + strlen($match[0][0]);
        }

        return $html;
    }

    /**
     * Liest der HTML5-Parser den Text in vertretbarer Zeit? Sonst bleibt
     * libxml2, das unabhängig von der Tiefe rechnet.
     */
    public static function suitsHtml5(string $html): bool {
        $tags = substr_count($html, '<');
        if ($tags <= self::ALWAYS_FINE) {
            return true;
        }
        // Hier gelten andere Regeln dafür, was ein Tag ist; ein Endtag im Text ließe sich nicht mehr erkennen.
        if ($tags > self::MAX_OPEN && preg_match('~<(?:svg|math|select|frameset|plaintext)(?=[\t\n\f\r\x20/>])~i', $html) === 1) {
            return false;
        }

        $token = self::tokenPattern(self::RAW_TEXT);
        $open = [];
        $formats = $reopened = $offset = 0;
        while (($found = preg_match($token, $html, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (!isset($match[4])) {
                // Ein Skript im Skript verschiebt dessen Ende.
                if (isset($match[2]) && strcasecmp($match[1][0], 'script') === 0 && stripos($match[2][0], '<script') !== false) {
                    return false;
                }

                continue;
            }
            $name = strtolower($match[4][0]);
            $isFormat = in_array($name, self::FORMATS, true);
            if ($match[3][0] !== '') {
                if (end($open) === $name) {
                    array_pop($open);
                    $formats -= (int) $isFormat;
                }
            } elseif (!in_array($name, self::NEVER_NESTED, true)) {
                $open[] = $name;
                $formats += (int) $isFormat;
            }
            $reopened += $formats;
            if (count($open) > self::MAX_OPEN || $reopened > self::MAX_REOPENED) {
                return false;
            }
        }

        return $found === 0;
    }

    /**
     * Nimmt `</body>` und `</html>` heraus, wenn danach noch etwas kommt, etwa
     * ein angehängter Hinweis: Hinter `</body>` liest libxml2 außerhalb des
     * Bodys weiter, hinter `</html>` gar nicht mehr. Der HTML5-Parser liest
     * den Rest in den Body. Ältere Fassungen beenden auch ein Skript am ersten
     * Endtag; für sie fallen die Tags dort ebenfalls weg.
     */
    public static function openDocumentEnd(string $html): string {
        if (preg_match('~</(?:body|html)(?=[\t\n\f\r\x20/>])[^>]*+(*SKIP)>\s*+(?!</(?:body|html)[\t\n\f\r\x20/>])(?=.)~is', $html) !== 1) {
            return $html;
        }

        return preg_replace_callback(
            self::tokenPattern(LIBXML_VERSION >= self::HTML5_TOKENIZER ? self::RAW_TEXT : '(?!)'),
            static fn (array $match): string => ($match[3] ?? '') !== '' && in_array(strtolower($match[4]), ['body', 'html'], true) ? '<!---->' : $match[0],
            $html,
        ) ?? $html;
    }

    /**
     * Hat libxml2 beim letzten Laden aufgegeben? Verlangt interne
     * Fehlerbehandlung; der Baum ist dann nur ein Anfang des Dokuments.
     */
    public static function aborted(): bool {
        foreach (libxml_get_errors() as $error) {
            if ($error->level === LIBXML_ERR_FATAL) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ein Kommentar, ein Rohtext-Element samt Inhalt (Gruppen 1 und 2) oder
     * ein Tag (3 = Schrägstrich, 4 = Name, 5 = Zeichen vor `>`, etwa `/`).
     * `<script/>` ist im HTML5-Standard trotz Schrägstrich offen, für libxml2 leer.
     */
    public static function tokenPattern(string $rawText, bool $emptyElements = false): string {
        $attributes = '(?:' . self::ATTRIBUTE . ')*+';
        $space = '[\t\n\f\r\x20/]';
        $open = $emptyElements ? '(?<!/)>' : '>';

        return '~<!--(?:-?>|.*?(?:--!?>|\z))'
            . '|<(?:[!?]|/(?![a-z]))[^>]*+'
            . "|<($rawText)(?=$space|>)$attributes$space*+$open(.*?)(?:</\\1(?=$space|>)|\\z)"
            . "|<(/?)([a-z][^\\t\\n\\f\\r\\x20/>]*+)(?:$attributes($space*+)>)?+~is";
    }
}
