<?php
/*
 * Created on   : Sat Jan 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLDocumentParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Entities\HTML\{Document, Element};
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\Data\HTML\{HTMLDepthLimiter, HTMLParserGuard, HTMLSanitizerPolicy};
use CommonToolkit\Helper\FileSystem\File;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Parser für HTML-Dokumente.
 *
 * Konvertiert HTML-Strings oder -Dateien in Document/Element-Objekte.
 * Unterstützt sowohl vollständige HTML-Dokumente als auch HTML-Fragmente.
 *
 * Text zwischen Kind-Elementen steht in getNodes(). Nicht übernommen werden
 * Kommentare und Leerraum, der nur den Quelltext einrückt.
 *
 * Beispiel:
 * ```php
 * // HTML-String parsen
 * $doc = HTMLDocumentParser::parseString('<html><body><h1>Test</h1></body></html>');
 *
 * // Datei parsen
 * $doc = HTMLDocumentParser::parseFile('/path/to/file.html');
 *
 * // Fragment parsen (nur Elemente)
 * $elements = HTMLDocumentParser::parseFragment('<p>Text</p><div>Content</div>');
 * ```
 */
class HTMLDocumentParser {
    /** So tief bleibt die Schachtelung stehen, wenn libxml2 an ihr scheitert. */
    private const MAX_DEPTH = 200;

    /** Elemente, die eine Zeile beenden oder selbst nicht zu sehen sind: Leerraum neben ihnen ist nur Einrückung. */
    private const BLOCKS = [
        ...HTMLSanitizerPolicy::DEFAULT_FLATTENED,
        'p', 'ul', 'ol', 'menu', 'form', 'br', 'select', 'optgroup', 'option', 'colgroup', 'col',
        'html', 'head', 'body', 'title', 'meta', 'link', 'base', 'script', 'style', 'template',
    ];

    /**
     * Parst einen HTML-String zu einem Document-Objekt.
     */
    public static function parseString(string $html): Document {
        $dom = self::createDOMDocument($html);
        return self::domToDocument($dom);
    }

    /**
     * Parst eine HTML-Datei zu einem Document-Objekt.
     */
    public static function parseFile(string $path): Document {
        $html = File::read($path);
        return self::parseString($html);
    }

    /**
     * Parst ein HTML-Fragment zu einem Array von Element-Objekten.
     *
     * Text außerhalb von Elementen ist nicht dabei; mit einem Element darum
     * (`parseElement("<div>$html</div>")`) steht er in getNodes().
     *
     * @return Element[]
     */
    public static function parseFragment(string $html): array {
        $dom = self::createDOMDocument("<html><body>{$html}</body></html>");
        $body = $dom->getElementsByTagName('body')->item(0);

        if ($body === null) {
            return [];
        }

        $elements = [];
        foreach ($body->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = self::domElementToElement($node);
            }
        }

        return $elements;
    }

    /**
     * Parst ein einzelnes HTML-Element.
     */
    public static function parseElement(string $html): ?Element {
        $elements = self::parseFragment($html);
        return $elements[0] ?? null;
    }

    /**
     * Extrahiert den Titel aus einem HTML-String.
     */
    public static function extractTitle(string $html): ?string {
        $dom = self::createDOMDocument($html);
        $titles = $dom->getElementsByTagName('title');

        if ($titles->length > 0) {
            return $titles->item(0)->textContent ?? '';
        }

        return null;
    }

    /**
     * Extrahiert alle Meta-Tags aus einem HTML-String.
     *
     * @return array<string, string> Assoziatives Array [name => content]
     */
    public static function extractMeta(string $html): array {
        $dom = self::createDOMDocument($html);
        $metas = $dom->getElementsByTagName('meta');
        $result = [];

        foreach ($metas as $meta) {
            $name = $meta->getAttribute('name');
            $content = $meta->getAttribute('content');
            if ($name !== '' && $content !== '') {
                $result[$name] = $content;
            }
        }

        return $result;
    }

    /**
     * Extrahiert alle Links (href) aus einem HTML-String.
     *
     * @return string[]
     */
    public static function extractLinks(string $html): array {
        $dom = self::createDOMDocument($html);
        $anchors = $dom->getElementsByTagName('a');
        $links = [];

        foreach ($anchors as $anchor) {
            $href = $anchor->getAttribute('href');
            if ($href !== '') {
                $links[] = $href;
            }
        }

        return $links;
    }

    /**
     * Extrahiert alle Bilder (src) aus einem HTML-String.
     *
     * @return string[]
     */
    public static function extractImages(string $html): array {
        $dom = self::createDOMDocument($html);
        $images = $dom->getElementsByTagName('img');
        $srcs = [];

        foreach ($images as $img) {
            $src = $img->getAttribute('src');
            if ($src !== '') {
                $srcs[] = $src;
            }
        }

        return $srcs;
    }

    /**
     * Extrahiert den Text-Inhalt (ohne HTML-Tags) aus einem HTML-String.
     *
     * Ohne den Inhalt von `script`, `style` und `template`; an Blockgrenzen steht
     * ein Zeilenumbruch, sonst bleibt der Leerraum des Quelltexts. Lesbar
     * aufbereitet (Listenpunkte, zusammengefasster Leerraum): StringHelper::htmlToText().
     */
    public static function extractText(string $html): string {
        $text = '';
        self::appendText(self::createDOMDocument($html), $text);
        return trim($text);
    }

    private static function appendText(DOMNode $parent, string &$text): void {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $text .= $node->data;
            } elseif ($node instanceof DOMElement && !in_array($node->tagName, ['script', 'style', 'template'], true)) {
                $separator = in_array($node->tagName, self::BLOCKS, true) ? "\n" : '';
                $text .= ctype_space(substr($text, -1)) ? '' : $separator;
                self::appendText($node, $text);
                $text .= ctype_space(substr($text, -1)) ? '' : $separator;
            }
        }
    }

    /**
     * Findet Elemente per CSS-Selektor (einfache Unterstützung).
     *
     * Unterstützte Selektoren:
     * - Tag-Name: 'div', 'p', 'h1'
     * - Klasse: '.class-name'
     * - ID: '#element-id'
     * - Attribut: '[name="value"]'
     *
     * @return Element[]
     */
    public static function querySelectorAll(string $html, string $selector): array {
        $dom = self::createDOMDocument($html);
        $xpath = new DOMXPath($dom);

        $xpathQuery = self::cssToXPath($selector);
        $nodes = $xpath->query($xpathQuery);

        if ($nodes === false) {
            return [];
        }

        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = self::domElementToElement($node);
            }
        }

        return $elements;
    }

    /**
     * Findet das erste Element per CSS-Selektor.
     */
    public static function querySelector(string $html, string $selector): ?Element {
        $elements = self::querySelectorAll($html, $selector);
        return $elements[0] ?? null;
    }

    /**
     * Prüft, ob der HTML-String valide ist.
     */
    public static function isValid(string $html): bool {
        // Ignoriere Warnungen, nur echte Fehler zählen
        return self::load(new DOMDocument, $html);
    }

    /** Lädt ohne Ausgabe von Fehlern; `false`, wenn libxml2 vor dem Ende aufgibt und im Baum ein Teil fehlt. */
    private static function load(DOMDocument $dom, string $html): bool {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

            return !HTMLParserGuard::aborted();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Erstellt ein DOMDocument aus HTML-String.
     *
     * Bei Tiefe 256 hört libxml2 auf zu lesen. Der Text wird dann mit weniger
     * Schachtelung gelesen, Links behalten ihren Text; die Grenze selbst
     * bleibt, weil Tiefe beim Umbau in Elemente quadratisch kostet.
     *
     * @throws DocumentLimitExceededException (`depth`) statt eines Teilergebnisses.
     */
    private static function createDOMDocument(string $html): DOMDocument {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;

        $html = HTMLParserGuard::openDocumentEnd($html);

        // HTML5-kompatibles Laden mit UTF-8 Unterstützung
        // Füge Meta-Charset hinzu, falls nicht vorhanden, um UTF-8 korrekt zu handhaben
        if (stripos($html, '<meta') === false || stripos($html, 'charset') === false) {
            $html = '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">' . $html;
        }
        if (!self::load($dom, $html) && !self::load($dom, HTMLDepthLimiter::limit($html, self::MAX_DEPTH, ['a']))) {
            throw new DocumentLimitExceededException('HTML ist zu tief verschachtelt und wird nicht gelesen.', DocumentLimitExceededException::KIND_DEPTH, self::MAX_DEPTH);
        }

        return $dom;
    }

    /**
     * Konvertiert ein DOMDocument zu einem Document-Objekt.
     */
    private static function domToDocument(DOMDocument $dom): Document {
        $title = null;
        $lang = 'de';
        $metas = [];
        $links = [];
        $styles = [];
        $headScripts = [];
        $bodyScripts = [];
        $bodyNodes = [];
        $htmlAttributes = [];
        $bodyAttributes = [];

        // HTML-Element Attribute
        $htmlElements = $dom->getElementsByTagName('html');
        if ($htmlElements->length > 0) {
            $htmlElement = $htmlElements->item(0);
            if ($htmlElement instanceof DOMElement) {
                $lang = $htmlElement->getAttribute('lang') ?: 'de';
                foreach ($htmlElement->attributes as $attr) {
                    if ($attr->name !== 'lang') {
                        $htmlAttributes[$attr->name] = $attr->value;
                    }
                }
            }
        }

        // Head-Elemente
        $heads = $dom->getElementsByTagName('head');
        if ($heads->length > 0) {
            $head = $heads->item(0);
            foreach (($head->childNodes ?? []) as $node) {
                if (!($node instanceof DOMElement)) {
                    continue;
                }

                match ($node->tagName) {
                    'title' => $title = $node->textContent,
                    'meta' => $metas[] = self::domElementToElement($node),
                    'link' => $links[] = self::domElementToElement($node),
                    'style' => $styles[] = self::domElementToElement($node),
                    'script' => $headScripts[] = self::domElementToElement($node),
                    default => null,
                };
            }
        }

        // Body-Elemente
        $bodies = $dom->getElementsByTagName('body');
        if ($bodies->length > 0) {
            $body = $bodies->item(0);
            if ($body instanceof DOMElement) {
                foreach ($body->attributes as $attr) {
                    $bodyAttributes[$attr->name] = $attr->value;
                }

                foreach (self::nodes($body) as $node) {
                    if ($node instanceof Element && $node->getTag() === 'script') {
                        $bodyScripts[] = $node;
                    } else {
                        $bodyNodes[] = $node;
                    }
                }
            }
        }

        $doc = new Document($title, $lang);

        foreach ($metas as $meta) {
            $doc = $doc->withMeta($meta);
        }
        foreach ($links as $link) {
            $doc = $doc->withLink($link);
        }
        foreach ($styles as $style) {
            $doc = $doc->withStyle($style);
        }
        foreach ($headScripts as $script) {
            $doc = $doc->withHeadScript($script);
        }
        foreach ($bodyScripts as $script) {
            $doc = $doc->withBodyScript($script);
        }
        foreach ($htmlAttributes as $name => $value) {
            $doc = $doc->withHtmlAttribute($name, $value);
        }
        foreach ($bodyAttributes as $name => $value) {
            $doc = $doc->withBodyAttribute($name, $value);
        }

        return $doc->withBodyNodes($bodyNodes);
    }

    /**
     * Konvertiert ein DOMElement zu einem Element-Objekt.
     */
    private static function domElementToElement(DOMElement $domElement): Element {
        $attributes = [];
        foreach ($domElement->attributes as $attr) {
            $attributes[$attr->name] = $attr->value;
        }

        $text = $domElement->textContent;
        if ($domElement->firstElementChild === null) {
            return new Element($domElement->tagName, $text !== '' ? $text : null, $attributes, [], $text);
        }

        $nodes = self::nodes($domElement);
        if (array_filter($nodes, is_string(...)) !== []) {
            return Element::withNodes($domElement->tagName, $nodes, $attributes, $text);
        }

        return new Element($domElement->tagName, null, $attributes, array_filter($nodes, static fn (Element|string $node): bool => $node instanceof Element), $text);
    }

    /**
     * Kind-Elemente und der Text zwischen ihnen, ohne reine Einrückung.
     *
     * @return list<Element|string>
     */
    private static function nodes(DOMElement $parent): array {
        $children = iterator_to_array($parent->childNodes, false);
        $hasText = array_filter($children, static fn (DOMNode $node): bool => $node instanceof DOMText && trim($node->data) !== '') !== [];

        $nodes = [];
        foreach ($children as $node) {
            if ($node instanceof DOMElement) {
                $nodes[] = self::domElementToElement($node);
            } elseif ($node instanceof DOMText && ($hasText || (self::isInline($node->previousElementSibling ?? $parent) && self::isInline($node->nextElementSibling ?? $parent)))) {
                $nodes[] = $node->data;
            }
        }

        return $nodes;
    }

    private static function isInline(DOMElement $element): bool {
        return !in_array($element->tagName, self::BLOCKS, true);
    }

    /**
     * Konvertiert einfache CSS-Selektoren zu XPath.
     */
    private static function cssToXPath(string $selector): string {
        $selector = trim($selector);

        // ID-Selektor: #id
        if (str_starts_with($selector, '#')) {
            $id = substr($selector, 1);
            return "//*[@id='{$id}']";
        }

        // Klassen-Selektor: .class
        if (str_starts_with($selector, '.')) {
            $class = substr($selector, 1);
            return "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]";
        }

        // Attribut-Selektor: [attr="value"]
        if (preg_match('/^\[(\w+)=["\']([^"\']+)["\']\]$/', $selector, $matches)) {
            return "//*[@{$matches[1]}='{$matches[2]}']";
        }

        // Attribut-Existenz: [attr]
        if (preg_match('/^\[(\w+)\]$/', $selector, $matches)) {
            return "//*[@{$matches[1]}]";
        }

        // Tag-Selektor
        return "//{$selector}";
    }
}
