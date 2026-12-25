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
 * Hält Eingaben von den HTML-Parsern fern, an denen sie quadratisch rechnen.
 *
 * Der HTML5-Parser sucht je Blockelement in allen offenen Elementen und baut
 * in jedem neuen Absatz alle noch offenen Formate nach; 16 KB kosteten so 17 s
 * und über 1 GB. Beide Parser vergleichen jedes Attribut mit allen vorigen des
 * Elements. Geschätzt wird am Text und im Zweifel zu hoch: Ein Endtag zählt
 * nur, wenn es das zuletzt geöffnete Element schließt.
 *
 * @internal Baustein von {@see HTMLSanitizer}.
 */
final class HTMLParserGuard {
    /** So viele Attribute liest ein Parser höchstens je Element. */
    public const MAX_ATTRIBUTES = 200;

    /** So viele Elemente dürfen für den HTML5-Parser zugleich offen sein. */
    private const MAX_OPEN = 1000;

    /** Offene Formate, über alle Tags summiert: so viele Elemente baut der HTML5-Parser höchstens nach. */
    private const MAX_REOPENED = 100_000;

    /** Bis zu so vielen Tags lohnt keine Schätzung. */
    private const ALWAYS_FINE = 300;

    /** Elemente ohne Inhalt und `p`, das sich selbst schließt: Sie verschachteln nicht. */
    private const NEVER_NESTED = ['p', 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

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

        $attributes = '(?:' . self::ATTRIBUTE . ')*+[\t\n\f\r\x20/]*+>';
        $token = '~<!--(?:-?>|.*?(?:--!?>|\z))'
            . '|<(?:[!?]|/(?![a-z]))[^>]*+'
            . '|<(script|style|title|textarea|xmp|iframe|noembed|noframes)(?=[\t\n\f\r\x20/>])' . $attributes . '(.*?)(?:</\1(?=[\t\n\f\r\x20/>])|\z)'
            . '|<(/?)([a-z][^\t\n\f\r\x20/>]*+)(?:' . $attributes . ')?+~is';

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
}
