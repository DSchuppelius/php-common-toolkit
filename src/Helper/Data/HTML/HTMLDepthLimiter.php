<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLDepthLimiter.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data\HTML;

/**
 * Begrenzt im HTML-Text die Schachtelung, damit libxml2 bis zum Ende liest.
 *
 * Steht ein Starttag tiefer als erlaubt, schließt ein eingefügtes Endtag
 * vorher das innerste offene Element. Der Text bleibt vollständig und in
 * seiner Reihenfolge, die äußeren Ebenen bleiben unverändert. Dafür führt die
 * Klasse Buch, was laut Text offen ist und was der Parser davon noch offen
 * hat; das Endtag eines vorzeitig geschlossenen Elements entfällt. Kostet
 * lineare Zeit.
 *
 * Die Regeln für Endtags sind die von libxml2, vereinfacht: Wer lädt, prüft
 * danach mit {@see HTMLParserGuard::aborted()}, ob es gereicht hat.
 *
 * @internal Baustein von {@see HTMLSanitizer} und {@see \CommonToolkit\Parsers\HTMLDocumentParser}.
 */
final class HTMLDepthLimiter {
    /** Seit dieser Fassung zerlegt libxml2 den Text wie im HTML5-Standard. */
    private const HTML5_TOKENIZER = 21400;

    /** Leere Elemente, die davor noch als offen galten. */
    private const ONCE_NESTED = ['bgsound', 'embed', 'keygen', 'source', 'track', 'wbr'];

    /** Ein Endtag wirkt nicht über ein offenes Element höheren Rangs hinweg. */
    private const PRIORITY = [
        'div' => 150, 'td' => 160, 'th' => 160, 'tr' => 170, 'thead' => 180, 'tbody' => 180, 'tfoot' => 180, 'table' => 190,
    ];

    private const DEFAULT_PRIORITY = 100;

    /** Starttags, die ein innerstes Element ohne Endtag schließen. */
    private const CLOSES = [
        'a' => ['a'], 'p' => ['p', 'b', 'big', 'i', 's', 'small', 'strike', 'tt', 'u', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
        'center' => ['p', 'b', 'i', 'font'], 'li' => ['p', 'li'], 'dt' => ['p', 'dd'], 'dd' => ['p', 'dt'],
        'option' => ['option'], 'optgroup' => ['option'], 'form' => ['p', 'form', 'ul', 'ol', 'dl'],
        'table' => ['p', 'a', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
        'td' => ['p', 'td', 'th', 'a', 'b', 'i', 'u', 'font', 'span'], 'th' => ['p', 'td', 'th', 'a', 'b', 'i', 'u', 'font', 'span'],
        'tr' => ['p', 'td', 'th', 'tr'], 'tbody' => ['p', 'td', 'th', 'tr', 'thead', 'tbody', 'tfoot'], 'tfoot' => ['p', 'td', 'th', 'tr', 'thead', 'tbody'],
        'address' => ['p'], 'blockquote' => ['p'], 'caption' => ['p'], 'colgroup' => ['p', 'caption', 'colgroup'], 'div' => ['p'], 'dl' => ['p', 'dt'],
        'fieldset' => ['p', 'a'], 'h1' => ['p'], 'h2' => ['p'], 'h3' => ['p'], 'h4' => ['p'], 'h5' => ['p'], 'h6' => ['p'],
        'ol' => ['p'], 'pre' => ['p', 'ul'], 'ul' => ['p'],
    ];

    /** @var list<string> Offene Elemente laut Text, von außen nach innen. */
    private array $open = [];

    /** @var list<int> Davon die Stellen, die auch der Parser noch offen hat. */
    private array $inTree = [];

    /** @var array<string, list<int>> Stellen der offenen Elemente je Name. */
    private array $byName = [];

    /** @var array<int, list<int>> Stellen der offenen Elemente je Rang. */
    private array $byPriority = [];

    /** Wie viele Elemente, die ihren Inhalt behalten, im Baum offen sind. */
    private int $wholeInTree = 0;

    /** @param array<string, true> $whole */
    private function __construct(private readonly int $limit, private readonly array $whole) {}

    /**
     * Elemente aus $whole werden nie vorzeitig geschlossen; in ihnen entfallen
     * stattdessen Starttags, die zu tief stehen. Das brauchen Elemente, die
     * später samt Inhalt wegfallen, und solche, deren Text zu ihnen gehört.
     *
     * @param list<string> $whole
     */
    public static function limit(string $html, int $limit, array $whole = []): string {
        return (new self($limit, array_fill_keys($whole, true)))->rewrite($html);
    }

    private function rewrite(string $html): string {
        if (substr_count($html, '<') <= $this->limit) {
            return $html;
        }
        // Davor waren nur Skript und Stil Rohtext, `plaintext` ein gewöhnliches Element.
        $html5 = LIBXML_VERSION >= self::HTML5_TOKENIZER;
        $token = HTMLParserGuard::tokenPattern($html5 ? HTMLParserGuard::RAW_TEXT : 'script|style', emptyElements: true);

        $result = '';
        $copied = $offset = 0;
        while (preg_match($token, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$tag, $start] = $match[0];
            $offset = $start + strlen($tag);
            if (!isset($match[4])) {
                continue;
            }
            $name = strtolower($match[4][0]);
            if ($match[3][0] !== '') {
                [$insert, $keep] = $this->endTag($name);
            } elseif ($html5 && $name === 'plaintext') {
                break;
            } elseif (str_ends_with($match[5][0] ?? '', '/')) {
                continue; // Für libxml2 ein leeres Element.
            } else {
                [$insert, $keep] = $this->startTag($name);
            }
            if ($insert !== '' || !$keep) {
                $result .= substr($html, $copied, $start - $copied) . $insert;
                $copied = $keep ? $start : $offset;
            }
        }

        return $result . substr($html, $copied);
    }

    /** @return array{string, bool} Einzufügender Text davor und ob das Tag bleibt. */
    private function startTag(string $name): array {
        $empty = $name !== 'p' && in_array($name, HTMLParserGuard::NEVER_NESTED, true);
        if ($empty && (LIBXML_VERSION >= self::HTML5_TOKENIZER || !in_array($name, self::ONCE_NESTED, true))) {
            return ['', true];
        }
        while ($this->open !== [] && in_array($this->open[count($this->open) - 1], self::CLOSES[$name] ?? [], true)) {
            $this->pop();
        }

        $insert = '';
        $keep = true;
        if (count($this->inTree) >= $this->limit) {
            $innermost = $this->open[$this->last($this->inTree)];
            $keep = $this->wholeInTree === 0 || (isset($this->whole[$name]) && !isset($this->whole[$innermost]));
            if ($keep) {
                array_pop($this->inTree);
                $insert = "</$innermost>";
            }
        }

        $position = count($this->open);
        $this->open[] = $name;
        $this->byName[$name][] = $position;
        $this->byPriority[self::PRIORITY[$name] ?? self::DEFAULT_PRIORITY][] = $position;
        if ($keep) {
            $this->inTree[] = $position;
            $this->wholeInTree += isset($this->whole[$name]) ? 1 : 0;
        }

        return [$insert, $keep];
    }

    /** @return array{string, bool} Einzufügender Text davor und ob das Tag bleibt. */
    private function endTag(string $name): array {
        $target = $this->last($this->byName[$name] ?? []);
        if ($target < 0) {
            return ['', true];
        }
        $barrier = -1;
        // Nur über die Schlüssel: Eine zweite Referenz auf die Listen kostete beim Kürzen je eine Kopie.
        foreach (array_keys($this->byPriority) as $priority) {
            if ($priority > (self::PRIORITY[$name] ?? self::DEFAULT_PRIORITY)) {
                $barrier = max($barrier, $this->last($this->byPriority[$priority]));
            }
        }
        if ($barrier > $target) {
            // Wirkungslos; ohne das Element dazwischen träfe es ein anderes.
            return ['', in_array($barrier, $this->inTree, true)];
        }

        $insert = '';
        while (count($this->open) > $target + 1) {
            $closed = $this->pop();
            $insert .= $closed === null ? '' : "</$closed>";
        }

        // Bleibt das Endtag, schließt es die inneren Elemente mit.
        return $this->pop() === null ? [$insert, false] : ['', true];
    }

    /** Nimmt das innerste Element heraus; sein Name, wenn der Parser es noch offen hat. */
    private function pop(): ?string {
        $name = (string) array_pop($this->open);
        array_pop($this->byName[$name]);
        array_pop($this->byPriority[self::PRIORITY[$name] ?? self::DEFAULT_PRIORITY]);
        if ($this->last($this->inTree) !== count($this->open)) {
            return null;
        }
        array_pop($this->inTree);
        $this->wholeInTree -= isset($this->whole[$name]) ? 1 : 0;

        return $name;
    }

    /** @param list<int> $positions */
    private function last(array $positions): int {
        return $positions === [] ? -1 : $positions[count($positions) - 1];
    }
}
