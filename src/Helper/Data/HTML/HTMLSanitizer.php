<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLSanitizer.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data\HTML;

use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use UConverter;

/**
 * Bereinigt HTML nach einer Positivliste ({@see HTMLSanitizerPolicy}).
 *
 * Das Ergebnis wird neu aufgebaut und selbst serialisiert, nie aus der
 * Eingabe kopiert: Es enthält nur Elemente und geprüfte Attribute der Policy.
 * Fallende Elemente verschwinden samt Inhalt, unbekannte lösen sich in ihren
 * Text auf, Blockelemente außerhalb des Schemas werden eigene Absätze, loser
 * Inline-Inhalt sammelt sich in einem Absatz.
 *
 * Gelesen wird ab PHP 8.4 mit dem HTML5-Parser (`Dom\HTMLDocument`), davor
 * und bei extremer Verschachtelung ({@see HTMLParserGuard}) mit libxml2
 * (`DOMDocument`). Die Parser bauen fehlerhaftes HTML verschieden auf; die
 * Sicherheit hängt davon nicht ab, weil nur der Positivlisten-Aufbau das
 * Ergebnis schreibt.
 */
final class HTMLSanitizer {
    /** Schemata, deren Linkziel einen Host braucht (`//host`). */
    private const HOST_SCHEMES = ['http', 'https', 'ftp', 'ftps', 'ws', 'wss'];

    /** Davon ohne Benutzerangabe: `https://bank.example@boese.example` führt zu boese.example. */
    private const SCHEMES_WITHOUT_USER = ['http', 'https', 'ws', 'wss'];

    /** Tiefer schachtelt der Text für libxml2 nicht: Es hört sonst auf zu lesen und sucht je Endtag in allen offenen Elementen. */
    private const LEGACY_DEPTH = 250;

    private DOMDocument $out;

    public function __construct(private readonly HTMLSanitizerPolicy $policy = new HTMLSanitizerPolicy) {}

    /**
     * Bereinigtes HTML; leer, wenn kein sichtbarer Text bleibt.
     *
     * @throws DocumentLimitExceededException Wenn die Eingabe mehr Byte (`bytes`) oder Tags (`structure`) hat als die Policy erlaubt
     *                                        oder libxml2 sie wegen ihrer Schachtelung nicht zu Ende liest (`depth`).
     */
    public function clean(?string $html): string {
        $html = (string) $html;
        $bytes = strlen($html);
        if ($bytes > $this->policy->maxBytes) {
            throw new DocumentLimitExceededException("HTML überschreitet die Grenze von {$this->policy->maxBytes} Byte.", DocumentLimitExceededException::KIND_BYTES, $this->policy->maxBytes, $bytes);
        }
        $tags = substr_count($html, '<');
        if ($tags > $this->policy->maxTags) {
            throw new DocumentLimitExceededException("HTML überschreitet die Grenze von {$this->policy->maxTags} Tags.", DocumentLimitExceededException::KIND_STRUCTURE, $this->policy->maxTags, $tags);
        }
        if (trim($html) === '') {
            return '';
        }

        $this->out = new DOMDocument;
        $root = $this->out->appendChild($this->out->createElement('div'));
        $body = $this->parse($html);
        if ($body !== null) {
            $this->blocks($body->childNodes, $root, 0);
        }

        return self::hasVisibleText((string) $root->textContent) ? self::serialize($root) : '';
    }

    /**
     * Ob ein Linkziel erlaubt ist: Schema aus der Liste, ohne Steuer-, Leer-
     * und unsichtbare Formatzeichen (auch jenseits von ASCII), höchstens
     * $maxLength Byte. `http(s)`/`ftp(s)`/`ws(s)` brauchen einen Host,
     * `http(s)`/`ws(s)` ohne Benutzerangabe davor, `mailto:` eine Adresse,
     * andere Schemata irgendeinen Inhalt. {@see HTMLSanitizerPolicy::FORBIDDEN_SCHEMES} gelten nie.
     *
     * @param list<string> $schemes Erlaubte Schemata (Voreinstellung wie {@see HTMLSanitizerPolicy::richText()}).
     */
    public static function allowsHref(?string $href, array $schemes = ['https', 'mailto'], int $maxLength = 2048): bool {
        $href = trim((string) $href);
        if ($href === '' || strlen($href) > $maxLength || preg_match('/[\p{Cc}\p{Cf}\p{Z}]/u', $href) !== 0) {
            return false;
        }
        $colon = strpos($href, ':');
        if ($colon === false) {
            return false;
        }
        $scheme = strtolower(substr($href, 0, $colon));
        if (in_array($scheme, HTMLSanitizerPolicy::FORBIDDEN_SCHEMES, true) || !in_array($scheme, array_map('strtolower', $schemes), true)) {
            return false;
        }
        $rest = substr($href, $colon + 1);
        if ($scheme === 'mailto') {
            $address = strstr($rest, '?', true);

            return ($address === false ? $rest : $address) !== '';
        }
        if (in_array($scheme, self::SCHEMES_WITHOUT_USER, true) && str_contains(substr($rest, 0, 2 + strcspn($rest, '/?#', 2)), '@')) {
            return false;
        }
        if (in_array($scheme, self::HOST_SCHEMES, true)) {
            return str_starts_with($rest, '//') && (string) parse_url($href, PHP_URL_HOST) !== '';
        }

        return $rest !== '';
    }

    /**
     * Liest das Fragment in einen Body; NUL-Bytes fallen weg, ungültiges UTF-8
     * wird U+FFFD – beides wie im HTML5-Parser, damit libxml2 dasselbe sieht.
     *
     * @throws DocumentLimitExceededException Statt eines Teilergebnisses.
     */
    private function parse(string $html): ?DOMElement {
        $html = str_replace("\0", '', $html);
        if (!mb_check_encoding($html, 'UTF-8')) {
            $html = (string) UConverter::transcode($html, 'UTF-8', 'UTF-8');
        }
        $html = HTMLParserGuard::capAttributes($html);
        if (class_exists(\Dom\HTMLDocument::class, false) && HTMLParserGuard::suitsHtml5($html)) {
            return $this->parseHtml5('<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>');
        }

        // Hinter `</body>` liest libxml2 außerhalb des Bodys weiter, hinter `</html>` gar nicht mehr.
        $html = preg_replace('~</(?:body|html)(?:>|[\t\n\f\r\x20/][^>]*+(*SKIP)>)~i', '<!---->', $html) ?? $html;
        // Unterhalb von maxDepth zählt nur der Text; begrenzt wird deutlich tiefer.
        $limit = max(self::LEGACY_DEPTH, $this->policy->maxDepth + 10);
        $legacy = self::loadLegacy('<!DOCTYPE html><html><head></head><body>' . HTMLDepthLimiter::limit($html, $limit, $this->policy->dropped) . '</body></html>');
        if ($legacy === null) {
            throw new DocumentLimitExceededException('HTML ist zu tief verschachtelt und wird nicht gelesen.', DocumentLimitExceededException::KIND_DEPTH, $limit);
        }
        $body = $legacy->getElementsByTagName('body')->item(0);

        return $body instanceof DOMElement ? $body : null;
    }

    /**
     * Liest mit libxml2; `null`, wenn es vor dem Ende aufgibt. PARSEHUGE hebt
     * die Tiefengrenze von 256 an (bis 2.13 ganz auf, danach auf 2048), die
     * Größe ist schon begrenzt. libxml2 rät die Kodierung; als ASCII mit
     * Zeichenreferenzen gibt es nichts zu raten.
     */
    private static function loadLegacy(string $document): ?DOMDocument {
        $legacy = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $legacy->loadHTML(mb_encode_numericentity($document, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_PARSEHUGE);

            return HTMLParserGuard::aborted() ? null : $legacy;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Liest mit dem HTML5-Parser und überträgt den Baum in ein DOMDocument,
     * damit der Aufbau auf allen PHP-Versionen dieselben Knoten liest. Mit
     * kommen nur Text, Elemente und die Attribute, die die Policy prüft;
     * Elementnamen außerhalb von a-z0-9 trifft keine Regel, sie werden neutral.
     * Unterhalb von `maxDepth` zählt nur noch der Text ({@see blocks()},
     * {@see inlineNode()}); er kommt als ein Textknoten mit, denn jedes
     * Einhängen prüft die Vorfahrenkette - ein voll kopierter Baum kostet
     * quadratische Zeit in der Tiefe. Gelesen wird über `nodeType` hinter
     * `class_exists()`, weil die Analyse ab PHP 8.1 die Dom-Klassen nicht kennt.
     */
    private function parseHtml5(string $document): ?DOMElement {
        if (!class_exists(\Dom\HTMLDocument::class, false)) {
            return null;
        }
        $body = \Dom\HTMLDocument::createFromString($document, LIBXML_NOERROR, 'UTF-8')->body;
        if ($body === null) {
            return null;
        }
        $legacy = new DOMDocument;
        // Im Dokument hängend räumt libxml2 den Baum iterativ ab; frei hängend
        // gibt PHP ihn rekursiv frei, und tiefe Eingaben sprengen den Stapel.
        $root = $legacy->appendChild($legacy->createElement('body'));
        $attributes = ['href'];
        foreach ($this->policy->attributes as $rules) {
            array_push($attributes, ...array_keys($rules));
        }
        $attributes = array_unique($attributes);

        $stack = [[$body, $root, 0]];
        while ($stack !== []) {
            [$from, $to, $depth] = array_pop($stack);
            if ($depth > $this->policy->maxDepth) {
                $to->appendChild($legacy->createTextNode($this->flatHtml5Text($from)));

                continue;
            }
            foreach ($from->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                    $to->appendChild($legacy->createTextNode((string) $child->textContent));
                } elseif ($child->nodeType === XML_ELEMENT_NODE) {
                    $element = $legacy->createElement(self::html5ElementName($child));
                    foreach ($attributes as $attribute) {
                        $value = $child->getAttribute($attribute);
                        if ($value !== null) {
                            $element->setAttribute($attribute, (string) $value);
                        }
                    }
                    $to->appendChild($element);
                    $stack[] = [$child, $element, $depth + 1];
                }
            }
        }

        return $root;
    }

    /** Name eines Elements aus dem HTML5-Parser; außerhalb von a-z0-9 trifft ihn keine Regel. */
    private static function html5ElementName(object $element): string {
        $name = strtolower((string) ($element->localName ?? ''));

        return preg_match('/^[a-z][a-z0-9]*$/', $name) === 1 ? $name : 'x-unknown';
    }

    /** Wie {@see flatText()}, für den Inhalt eines Elements aus dem HTML5-Parser. */
    private function flatHtml5Text(object $element): string {
        $text = '';
        $stack = [$element];
        while ($stack !== []) {
            $current = array_pop($stack);
            if (is_string($current)) {
                $text .= $current;

                continue;
            }
            $children = [];
            foreach ($current->childNodes ?? [] as $child) {
                if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                    $children[] = (string) $child->textContent;
                } elseif ($child->nodeType === XML_ELEMENT_NODE && !in_array(self::html5ElementName($child), $this->policy->dropped, true)) {
                    $children[] = $child;
                }
            }
            array_push($stack, ...array_reverse($children));
        }

        return $text;
    }

    /**
     * Blockebene: Absätze, Listen und Container; loser Inline-Inhalt sammelt
     * sich in einem Absatz, bis ein Block ihn beendet.
     *
     * @param iterable<DOMNode> $nodes
     */
    private function blocks(iterable $nodes, DOMElement $target, int $depth): void {
        $open = null;
        foreach ($nodes as $node) {
            if (self::isText($node)) {
                $data = (string) $node->textContent;
                if ($open === null && trim($data) === '') {
                    continue;
                }
                $open ??= $this->appendNew($target, 'p');
                $open->appendChild($this->out->createTextNode($data));

                continue;
            }
            $name = self::elementName($node);
            if ($name === null || in_array($name, $this->policy->dropped, true)) {
                continue;
            }
            if ($depth >= $this->policy->maxDepth) {
                $open ??= $this->appendNew($target, 'p');
                $open->appendChild($this->out->createTextNode($this->flatText($node)));

                continue;
            }

            if ($name === 'p' || in_array($name, $this->policy->blocks, true)) {
                $this->closeParagraph($open);
                $open = null;
                $block = $this->appendNew($target, $name, $node);
                $this->inline($node, $block, $depth + 1, false);
            } elseif (in_array($name, $this->policy->lists, true)) {
                $this->closeParagraph($open);
                $open = null;
                $this->listItems($node, $target, $name, $depth + 1);
            } elseif (in_array($name, $this->policy->containers, true)) {
                $this->closeParagraph($open);
                $open = null;
                $container = $this->createElement($name, $node);
                $this->blocks($node->childNodes, $container, $depth + 1);
                if ($container->hasChildNodes()) {
                    $target->appendChild($container);
                }
            } elseif (in_array($name, $this->policy->flattened, true)) {
                $this->closeParagraph($open);
                $open = null;
                $this->blocks($node->childNodes, $target, $depth + 1);
            } else {
                $open ??= $this->appendNew($target, 'p');
                $this->inlineNode($node, $open, $depth, false);
            }
        }
        $this->closeParagraph($open);
    }

    /** Ein Absatz nur aus Leerraum entsteht aus Einrückung zwischen Blöcken und fällt weg. */
    private function closeParagraph(?DOMElement $paragraph): void {
        if ($paragraph !== null && trim((string) $paragraph->textContent) === '' && $paragraph->getElementsByTagName('br')->length === 0) {
            $paragraph->parentNode?->removeChild($paragraph);
        }
    }

    /** Listenpunkte; loser Inhalt zwischen ihnen wird ein eigener Punkt. */
    private function listItems(DOMNode $source, DOMElement $target, string $name, int $depth): void {
        $list = $this->createElement($name, $source);
        $last = null;
        $loose = [];
        foreach ($source->childNodes as $node) {
            $child = self::elementName($node);
            if ($child === 'li') {
                $last = $this->listItem($list, $loose, null, $depth) ?? $last;
                $loose = [];
                $last = $this->listItem($list, $node->childNodes, $node, $depth) ?? $last;
            } elseif ($child !== null && in_array($child, $this->policy->lists, true) && $last !== null && $loose === []) {
                // Liste direkt in der Liste (häufig beim Einfügen): gehört zum vorigen Punkt.
                $this->listItems($node, $last, $child, $depth + 1);
            } elseif (!(self::isText($node) && trim((string) $node->textContent) === '')) {
                $loose[] = $node;
            }
        }
        $this->listItem($list, $loose, null, $depth);
        if ($list->hasChildNodes()) {
            $target->appendChild($list);
        }
    }

    /**
     * @param iterable<DOMNode> $nodes
     * @return DOMElement|null der angelegte Punkt; null, wenn nichts blieb
     */
    private function listItem(DOMElement $list, iterable $nodes, ?DOMNode $source, int $depth): ?DOMElement {
        $item = $this->createElement('li', $source);
        $this->blocks($nodes, $item, $depth + 1);
        if (!$item->hasChildNodes()) {
            return null;
        }
        $list->appendChild($item);

        return $item;
    }

    /**
     * Inhalt eines Absatzes, Formats oder Links. Folgt Inhalt auf einen Block
     * mitten im Text, trennt ihn ein Umbruch, damit Zeilen nicht verkleben.
     */
    private function inline(DOMNode $source, DOMElement $target, int $depth, bool $inLink): void {
        $afterBlock = false;
        foreach ($source->childNodes as $node) {
            $name = self::elementName($node);
            $block = $name !== null && $this->isBlock($name);
            // Ein Block setzt seinen Umbruch selbst davor (inlineNode()).
            if ($afterBlock && !$block && ($name !== null ? !in_array($name, $this->policy->dropped, true) : self::isText($node) && trim((string) $node->textContent) !== '')) {
                $this->appendBreak($target);
                $afterBlock = false;
            }
            $this->inlineNode($node, $target, $depth, $inLink);
            if ($block && $target->hasChildNodes()) {
                $afterBlock = true;
            }
        }
    }

    private function inlineNode(DOMNode $node, DOMElement $target, int $depth, bool $inLink): void {
        if (self::isText($node)) {
            $target->appendChild($this->out->createTextNode((string) $node->textContent));

            return;
        }
        $name = self::elementName($node);
        if ($name === null || in_array($name, $this->policy->dropped, true)) {
            return;
        }
        if ($depth >= $this->policy->maxDepth) {
            $target->appendChild($this->out->createTextNode($this->flatText($node)));

            return;
        }
        if ($name === 'br') {
            $this->appendBreak($target);

            return;
        }
        if (isset($this->policy->inline[$name])) {
            $mark = $this->createElement($this->policy->inline[$name], $node);
            $this->inline($node, $mark, $depth + 1, $inLink);
            if ($mark->hasChildNodes()) {
                $target->appendChild($mark);
            }

            return;
        }
        if ($name === 'a' && !$inLink) {
            $href = self::attribute($node, 'href');
            if ($href !== null && $this->policy->allowsLink($href)) {
                $link = $this->out->createElement('a');
                $link->setAttribute('href', trim($href));
                $this->copyAttributes('a', $node, $link);
                $this->inline($node, $link, $depth + 1, true);
                if ($link->hasChildNodes()) {
                    $target->appendChild($link);
                }

                return;
            }
        }
        if ($this->isBlock($name) && $target->hasChildNodes()) {
            $this->appendBreak($target);
        }
        $this->inline($node, $target, $depth + 1, $inLink);
    }

    private function isBlock(string $name): bool {
        return $name === 'p' || $name === 'li'
            || in_array($name, $this->policy->blocks, true)
            || in_array($name, $this->policy->lists, true)
            || in_array($name, $this->policy->containers, true)
            || in_array($name, $this->policy->flattened, true);
    }

    private function appendBreak(DOMElement $target): void {
        $target->appendChild($this->policy->lineBreaks ? $this->out->createElement('br') : $this->out->createTextNode(' '));
    }

    /**
     * Text eines zu tief verschachtelten Teilbaums, ohne fallende Elemente;
     * iterativ, damit die Tiefe der Eingabe keinen Stapel kostet.
     */
    private function flatText(DOMNode $node): string {
        $text = '';
        $stack = [$node];
        while ($stack !== []) {
            $current = array_pop($stack);
            if (self::isText($current)) {
                $text .= (string) $current->textContent;

                continue;
            }
            $name = self::elementName($current);
            if ($name === null || in_array($name, $this->policy->dropped, true)) {
                continue;
            }
            $children = [];
            foreach ($current->childNodes as $child) {
                $children[] = $child;
            }
            array_push($stack, ...array_reverse($children));
        }

        return $text;
    }

    private function appendNew(DOMElement $target, string $name, ?DOMNode $source = null): DOMElement {
        $element = $this->createElement($name, $source);
        $target->appendChild($element);

        return $element;
    }

    private function createElement(string $name, ?DOMNode $source): DOMElement {
        $element = $this->out->createElement($name);
        if ($source !== null) {
            $this->copyAttributes($name, $source, $element);
        }

        return $element;
    }

    /** Nur Attribute der Positivliste, je Attribut geprüft. */
    private function copyAttributes(string $name, DOMNode $source, DOMElement $element): void {
        foreach (array_keys($this->policy->attributes[$name] ?? []) as $attribute) {
            $value = self::attribute($source, $attribute);
            $checked = $value === null ? null : $this->policy->attributeValue($name, $attribute, $value);
            if ($checked !== null) {
                $element->setAttribute($attribute, $checked);
            }
        }
    }

    private static function attribute(DOMNode $node, string $name): ?string {
        if ($node instanceof DOMElement && $node->hasAttribute($name)) {
            return $node->getAttribute($name);
        }

        return null;
    }

    /** Text und CDATA (eine Unterart von Text). */
    private static function isText(DOMNode $node): bool {
        return $node instanceof DOMText;
    }

    /** Kleingeschriebener Name eines Elements; null für alles andere (Kommentare, Anweisungen). */
    private static function elementName(DOMNode $node): ?string {
        if ($node instanceof DOMElement) {
            return strtolower((string) $node->localName);
        }

        return null;
    }

    /** Sichtbarer Text: nicht nur Leerraum, geschützte Leerzeichen oder unsichtbare Trenner. */
    private static function hasVisibleText(string $text): bool {
        return preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', $text) !== 0;
    }

    /** Serialisiert wie HTML5 (`innerHTML`), damit beide Parser dasselbe Ergebnis schreiben. */
    private static function serialize(DOMNode $node): string {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $html .= strtr($child->data, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "\u{00A0}" => '&nbsp;']);

                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $html .= '<' . $child->tagName;
            foreach ($child->attributes as $attribute) {
                $html .= ' ' . $attribute->nodeName . '="' . strtr((string) $attribute->nodeValue, ['&' => '&amp;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;', "\u{00A0}" => '&nbsp;']) . '"';
            }
            $html .= '>';
            if ($child->tagName !== 'br') {
                $html .= self::serialize($child) . '</' . $child->tagName . '>';
            }
        }

        return $html;
    }
}
