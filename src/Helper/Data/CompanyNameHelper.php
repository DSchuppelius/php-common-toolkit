<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CompanyNameHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

/**
 * Firmennamen vergleichen: Rechtsform erkennen und abtrennen, Kernwörter
 * bilden, zwei Namen oder einen Namen in einem Text abgleichen.
 *
 * Die Rechtsform wird als Wortfolge erkannt („GmbH & Co. KG“, „UG
 * (haftungsbeschränkt)“, „e. K.“, „Ges.m.b.H.“), nicht als Sperrliste
 * einzelner Wörter — „E. K. Kranbau“ behält sein „E“ und „K“. Kurze Formen
 * ohne Punkt (AG, KG, SE, SA, BV …) zählen nur am Ende des Namens oder vor
 * einem Zusatz nach Komma, Klammer oder Gedankenstrich; mitten im Namen sind
 * sie eher Kürzel („SE Consulting“).
 */
class CompanyNameHelper {
    /** Füllwörter, die in keinem Firmennamen unterscheiden. */
    public const STOPWORDS = ['und', 'and', 'et', 'co', 'cie', 'mit', 'gesellschaft'];

    /** Erste Rechtsform einer Verbindung „<Form> & Co. KG“. */
    private const COMPOUND_BASE = 'GmbH|G\.\s?m\.\s?b\.\s?H\.?|UG\s*\(\s*haftungsbeschr(?:änkt|aenkt|\.)?\s*\)|UG|AG|SE|Ltd\.?|Limited|Inc\.?|Stiftung|(?-i:e)\.\s?K\.?|B\.\s?V\.|S\.?\s?[àa]\.?\s?r\.?\s?l\.?';

    /** Ende des Namens oder Beginn eines Zusatzes. */
    private const AT_END = '(?=\s*$|\s*[,;(\[\/|·•]|\s+[\-–]\s)';

    /**
     * Rechtsformen in Suchreihenfolge: an derselben Stelle gewinnt die erste,
     * deshalb stehen längere vor ihren Anfängen („PartG mbB“ vor „PartG“).
     * Je Eintrag: kanonische Schreibweise, Muster, nur am Ende.
     *
     * @var list<array{0: string, 1: string, 2: bool}>
     */
    private const FORMS = [
        ['UG (haftungsbeschränkt)', '(?:UG|Unternehmergesellschaft)\s*(?:\(\s*haftungsbeschr(?:änkt|aenkt|\.)?\s*\)|haftungsbeschr(?:änkt|aenkt|\.))', false],
        ['gGmbH', 'gGmbH', false],
        ['GmbH', 'GmbH|G\.\s?m\.\s?b\.\s?H\.?|Ges\.?\s?m\.?\s?b\.?\s?H\.?|Gesellschaft\s+mit\s+beschr(?:ä|ae)nkter\s+Haftung', false],
        ['mbH', 'mbH|m\.\s?b\.\s?H\.?', false],
        ['PartG mbB', 'PartG\s?mbB|Partnerschaftsgesellschaft\s+(?:mbB|mit\s+beschr(?:ä|ae)nkter\s+Berufshaftung)', false],
        ['PartG', 'PartG|Partnerschaftsgesellschaft', false],
        ['KGaA', 'KGaA|Kommanditgesellschaft\s+auf\s+Aktien', false],
        ['KG', 'Kommanditgesellschaft', false],
        ['OHG', 'OHG|offene\s+Handelsgesellschaft', false],
        ['eGbR', 'eGbR', false],
        ['GbR', 'GbR|Gesellschaft\s+b(?:ü|ue)rgerlichen\s+Rechts', false],
        ['GesbR', 'Ges\.?\s?n?\.?\s?b\.?\s?R\.?', false],
        ['AG', 'Aktiengesellschaft', false],
        ['e. K.', '(?-i:e)\.\s?(?:K|Kfm|Kfr|Kffr)\.?|eingetragene[rn]?\s+(?:Kaufmann|Kauffrau)', false],
        ['e. V.', '(?-i:e)\.\s?V\.?|eingetragener\s+Verein', false],
        ['e. U.', '(?-i:e)\.\s?U\.', false],
        ['S.à r.l.', 'S\.?\s?[àa]\.?\s?r\.?\s?l\.?', false],
        ['Sagl', 'Sagl', false],
        ['Pty Ltd', 'Pty\.?\s?Ltd\.?', false],
        ['Ltd.', 'Ltd\.?', false],
        ['Inc.', 'Inc\.?', false],
        ['LLC', 'LLC|L\.\s?L\.\s?C\.', false],
        ['Corp.', 'Corp\.?', false],
        ['UG', 'UG', true],
        ['KG', 'KG', true],
        ['AG', 'AG', true],
        ['SE', '(?-i:SE)', true],
        ['eG', '(?-i:eG)|e\.\s?G\.', true],
        ['e. K.', 'E\.\s?(?:K|Kfm|Kfr|Kffr)\.?', true],
        ['e. V.', 'E\.\s?V\.?', true],
        ['OG', '(?-i:OG)', true],
        ['S.A.S.', 'S\.\s?A\.\s?S\.|(?-i:SAS)', true],
        ['S.A.', 'S\.\s?A\.|(?-i:SA)', true],
        ['S.r.l.', 'S\.\s?r\.\s?l\.|(?-i:SRL|Srl)', true],
        ['S.p.A.', 'S\.\s?p\.\s?A\.|(?-i:SpA|SPA)', true],
        ['S.L.', 'S\.\s?L\.|(?-i:SL)', true],
        ['B.V.', 'B\.\s?V\.|(?-i:BV)', true],
        ['N.V.', 'N\.\s?V\.|(?-i:NV)', true],
        ['Ltd.', 'Limited', true],
        ['Inc.', 'Incorporated', true],
        ['Corp.', 'Corporation', true],
        ['LLP', 'LLP', true],
        ['plc', 'PLC', true],
        ['A/S', 'A\/S', true],
        ['ApS', '(?-i:ApS)', true],
        ['AB', '(?-i:AB)', true],
        ['Oy', '(?-i:Oy)', true],
    ];

    private static ?string $pattern = null;

    /**
     * Vergleichsschlüssel: Kleinbuchstaben, ASCII (Umlaute ausgeschrieben,
     * Akzente gefaltet), jedes andere Zeichen als ein Leerzeichen. Die
     * Rechtsform bleibt — „Muster GmbH“ ergibt „muster gmbh“.
     */
    public static function normalize(string $name): string {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(StringHelper::toAscii($name))) ?? '');
    }

    /**
     * Rechtsform des Namens in kanonischer Schreibweise („GmbH & Co. KG“,
     * „UG (haftungsbeschränkt)“, „e. K.“); Schreibvarianten wie „Ges.m.b.H.“
     * oder „Gesellschaft mit beschränkter Haftung“ ergeben „GmbH“. Bei mehreren
     * gilt die letzte.
     */
    public static function legalForm(string $name): ?string {
        $forms = self::findLegalForms($name);

        return $forms === [] ? null : $forms[count($forms) - 1]['form'];
    }

    /** Der Name ohne Rechtsform; Satzzeichen, die nur zu ihr gehörten, entfallen mit. */
    public static function stripLegalForm(string $name): string {
        $name = StringHelper::normalizeWhitespace($name, true);
        $forms = self::findLegalForms($name);
        if ($forms === []) {
            return $name;
        }

        $rest = '';
        $position = 0;
        foreach ($forms as $form) {
            $rest .= substr($name, $position, $form['offset'] - $position) . ' ';
            $position = $form['offset'] + $form['length'];
        }
        $rest .= substr($name, $position);
        $rest = preg_replace('/\(\s*\)/u', ' ', $rest) ?? $rest;
        $rest = preg_replace('/\s+([,;)\]])/u', '$1', StringHelper::normalizeWhitespace($rest, true)) ?? $rest;

        return preg_replace('/^[\s,;&+·•|\/\-–]+|[\s,;&+·•|\/\-–]+$/u', '', $rest) ?? $rest;
    }

    /**
     * Kernwörter des Namens: ohne Rechtsform und Füllwörter ({@see STOPWORDS}),
     * normalisiert, ohne Dubletten, in Reihenfolge des Namens.
     *
     * @param array<string> $extraStopwords Weitere Wörter, die nicht zählen (Ort, Branche, „Service“).
     * @return list<string>
     */
    public static function coreTokens(string $name, array $extraStopwords = []): array {
        $stopwords = array_fill_keys(self::STOPWORDS, true);
        foreach ($extraStopwords as $stopword) {
            foreach (explode(' ', self::normalize($stopword)) as $token) {
                $stopwords[$token] = true;
            }
        }

        $tokens = [];
        foreach (explode(' ', self::normalize(self::stripLegalForm($name))) as $token) {
            if ($token !== '' && !isset($stopwords[$token])) {
                $tokens[$token] = true;
            }
        }

        return array_map('strval', array_keys($tokens));
    }

    /**
     * Derselbe Betrieb? Alle Kernwörter des kürzeren Namens stehen im längeren,
     * die Reihenfolge zählt nicht („Fliesen Wendt“ = „Wendt Fliesen GmbH“).
     * Mindestens eines muss `$minTokenLength` Zeichen haben, sonst träfe ein
     * Kürzel wie „HGS“ jede Firma mit diesem Kürzel.
     *
     * @param array<string> $extraStopwords
     */
    public static function sameCompany(string $a, string $b, int $minTokenLength = 4, array $extraStopwords = []): bool {
        return self::tokensMatch(self::coreTokens($a, $extraStopwords), self::coreTokens($b, $extraStopwords), $minTokenLength);
    }

    /**
     * Wie {@see sameCompany()} auf schon gebildeten Kernwörtern — für viele
     * Vergleiche gegen dieselben Namen.
     *
     * @param list<string> $tokensA
     * @param list<string> $tokensB
     */
    public static function tokensMatch(array $tokensA, array $tokensB, int $minTokenLength = 4): bool {
        if ($tokensA === [] || $tokensB === []) {
            return false;
        }
        [$short, $long] = count($tokensA) <= count($tokensB) ? [$tokensA, $tokensB] : [$tokensB, $tokensA];
        if (array_diff($short, $long) !== []) {
            return false;
        }

        return self::hasLongToken($short, $minTokenLength);
    }

    /**
     * Nennt der Text den Namen? Alle Kernwörter stehen als Wörter im Text,
     * eines mit mindestens `$minTokenLength` Zeichen — oder die
     * leerzeichenfreie Form des Namens (mit und ohne Rechtsform) bzw. eines
     * Alias steht als Wort oder als Folge aufeinanderfolgender Wörter im Text
     * („Hof24“ und „Hof 24“ nennen „Hof 24 GmbH“). Nie als Teilwort:
     * „Mustermann“ nennt „Muster GmbH“ nicht.
     *
     * @param array<string|null> $aliases Weitere Schreibweisen (Kurzname, Matchcode); kürzere als `$minTokenLength` entfallen.
     * @param array<string> $extraStopwords
     */
    public static function mentionedIn(string $name, string $text, array $aliases = [], array $extraStopwords = [], int $minTokenLength = 4): bool {
        $words = explode(' ', self::normalize($text));
        $tokens = self::coreTokens($name, $extraStopwords);
        if ($tokens !== [] && array_diff($tokens, $words) === [] && self::hasLongToken($tokens, $minTokenLength)) {
            return true;
        }

        $keys = [];
        foreach ([$name, self::stripLegalForm($name), ...$aliases] as $candidate) {
            $key = str_replace(' ', '', self::normalize((string) $candidate));
            if (mb_strlen($key) >= max(1, $minTokenLength)) {
                $keys[$key] = true;
            }
        }
        foreach (array_keys($keys) as $key) {
            if (self::wordRunEquals($words, (string) $key)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private static function hasLongToken(array $tokens, int $minTokenLength): bool {
        foreach ($tokens as $token) {
            if (mb_strlen($token) >= $minTokenLength) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ist der Schlüssel ein Wort des Textes oder eine Folge aufeinanderfolgender
     * Wörter ohne Leerzeichen („hof24“ = „hof“ + „24“)?
     *
     * @param list<string> $words
     */
    private static function wordRunEquals(array $words, string $key): bool {
        $length = strlen($key);
        $count = count($words);
        for ($start = 0; $start < $count; $start++) {
            $run = '';
            for ($i = $start; $i < $count && strlen($run) < $length; $i++) {
                $run .= $words[$i];
            }
            if ($run === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rechtsformen im Namen mit Byte-Lage, von links nach rechts.
     *
     * @return list<array{form: string, offset: int, length: int}>
     */
    private static function findLegalForms(string $name): array {
        if (trim($name) === '' || preg_match_all(self::pattern(), $name, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) < 1) {
            return [];
        }

        $forms = [];
        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            if ($text === null) {
                continue;
            }
            $form = null;
            if (($match['compound'][0] ?? null) !== null) {
                $form = self::canonical((string) $match['base'][0]) . ' & Co. ' . self::canonical((string) $match['tail'][0]);
            } else {
                foreach (self::FORMS as $index => [$canonical]) {
                    if (($match['f' . $index][0] ?? null) !== null) {
                        $form = $canonical;

                        break;
                    }
                }
            }
            if ($form !== null) {
                $forms[] = ['form' => $form, 'offset' => (int) $offset, 'length' => strlen($text)];
            }
        }

        return $forms;
    }

    /** Kanonische Schreibweise eines Teils einer Verbindung; unbekannte Teile bleiben, wie sie sind. */
    private static function canonical(string $fragment): string {
        $fragment = StringHelper::normalizeWhitespace($fragment, true);
        foreach (self::FORMS as [$canonical, $pattern]) {
            if (preg_match('/^(?:' . $pattern . ')$/iu', $fragment) === 1) {
                return $canonical;
            }
        }

        return $fragment;
    }

    /** Ein Muster für alle Rechtsformen; welche traf, verrät die benannte Gruppe. */
    private static function pattern(): string {
        if (self::$pattern !== null) {
            return self::$pattern;
        }

        $alternatives = ['(?<compound>(?<base>' . self::COMPOUND_BASE . ')\s*(?:&|\+|und|and)\s*Co\.?\s*(?<tail>KGaA|KG|OHG)(?![\p{L}\p{N}]))'];
        foreach (self::FORMS as $index => [, $pattern, $atEnd]) {
            $alternatives[] = '(?<f' . $index . '>(?:' . $pattern . ')(?![\p{L}\p{N}])' . ($atEnd ? self::AT_END : '') . ')';
        }

        return self::$pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', $alternatives) . ')/iu';
    }
}
