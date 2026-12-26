<?php
/*
 * Created on   : Sat Jan 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Element.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\HTML;

use InvalidArgumentException;

/**
 * Repräsentiert ein HTML-Element.
 *
 * Immutable Value Object für HTML-Elemente mit Attributen und Kind-Elementen.
 * Text zwischen Kind-Elementen („Login bei <b>Ihrer</b> Bank“) steht in
 * {@see getNodes()} und in der Ausgabe an seiner Stelle.
 */
class Element {
    /** @var string[] Self-closing Tags die kein </tag> benötigen */
    private const VOID_ELEMENTS = [
        'area',
        'base',
        'br',
        'col',
        'embed',
        'hr',
        'img',
        'input',
        'link',
        'meta',
        'param',
        'source',
        'track',
        'wbr',
    ];

    /** Browser lesen den Inhalt als Code: Entities bleiben darin wörtlich stehen. */
    private const RAW_TEXT_ELEMENTS = ['script', 'style'];

    /** Ohne ENT_SUBSTITUTE leert ein ungültiges Byte den ganzen Text. */
    private const ESCAPE_FLAGS = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

    private string $tag;
    private ?string $content;

    /** @var array<string, string|bool> */
    private array $attributes;

    /** @var Element[] */
    private array $children;

    private ?string $text;

    /** @var list<Element|string>|null Mischinhalt in Dokumentreihenfolge; `null`, wenn Inhalt oder Kind-Elemente alles sagen */
    private ?array $nodes = null;

    /** Texte des Elements sind fertiges HTML. */
    private bool $raw = false;

    /**
     * @param string $tag HTML-Tag-Name
     * @param string|null $content Textinhalt (optional)
     * @param array<string, string|bool> $attributes Attribute (optional)
     * @param Element[] $children Kind-Elemente (optional)
     * @param string|null $text Gesamttext samt Text zwischen den Kind-Elementen, wie ihn ein Parser kennt (optional)
     */
    public function __construct(
        string $tag,
        ?string $content = null,
        array $attributes = [],
        array $children = [],
        ?string $text = null
    ) {
        $this->tag = strtolower($tag);
        $this->content = $content;
        $this->attributes = $attributes;
        $this->children = $children;
        $this->text = $text;
    }

    /**
     * Erstellt ein einfaches Element mit optionalem Inhalt.
     */
    public static function create(string $tag, ?string $content = null): self {
        return new self($tag, $content);
    }

    /**
     * Erstellt ein Element mit Attributen.
     *
     * @param array<string, string|bool> $attributes
     */
    public static function withAttributes(string $tag, array $attributes, ?string $content = null): self {
        return new self($tag, $content, $attributes);
    }

    /**
     * Erstellt ein Element mit Kind-Elementen.
     *
     * @param Element[] $children
     */
    public static function withChildren(string $tag, array $children): self {
        return new self($tag, null, [], $children);
    }

    /**
     * Erstellt ein Element mit Mischinhalt: Texte und Kind-Elemente in Dokumentreihenfolge.
     *
     * @param list<Element|string> $nodes
     * @param array<string, string|bool> $attributes
     * @param string|null $text Gesamttext, falls er mehr Leerraum enthält als $nodes
     */
    public static function withNodes(string $tag, array $nodes, array $attributes = [], ?string $text = null): self {
        $element = new self($tag, null, $attributes, array_values(array_filter($nodes, static fn (Element|string $node): bool => $node instanceof self)), $text);
        $element->nodes = $nodes;

        return $element;
    }

    /**
     * Erstellt ein Element mit fertigem HTML als Inhalt.
     *
     * {@see render()} gibt $html unverändert aus: HTML aus fremder Quelle vorher
     * mit dem HTMLSanitizer bereinigen.
     *
     * @param array<string, string|bool> $attributes
     */
    public static function raw(string $tag, string $html, array $attributes = []): self {
        $element = new self($tag, $html, $attributes);
        $element->raw = true;

        return $element;
    }

    public function getTag(): string {
        return $this->tag;
    }

    public function getContent(): ?string {
        return $this->content;
    }

    /**
     * Text des Elements und aller Nachfahren in Dokumentreihenfolge.
     *
     * Hat das Element Kind-Elemente, ist {@see getContent()} null; der Text
     * zwischen ihnen („Login bei <b>Ihrer</b> Bank“) steht nur hier.
     */
    public function getText(): string {
        if ($this->text !== null) {
            return $this->text;
        }

        return implode('', array_map(static fn (Element|string $node): string => is_string($node) ? $node : $node->getText(), $this->getNodes()));
    }

    /**
     * Texte und Kind-Elemente in Dokumentreihenfolge.
     *
     * @return list<Element|string>
     */
    public function getNodes(): array {
        return $this->nodes ?? ($this->content !== null ? [$this->content] : array_values($this->children));
    }

    /**
     * @return array<string, string|bool>
     */
    public function getAttributes(): array {
        return $this->attributes;
    }

    public function getAttribute(string $name): string|bool|null {
        return $this->attributes[$name] ?? null;
    }

    public function hasAttribute(string $name): bool {
        return isset($this->attributes[$name]);
    }

    /**
     * @return Element[]
     */
    public function getChildren(): array {
        return $this->children;
    }

    public function hasChildren(): bool {
        return !empty($this->children);
    }

    /**
     * Prüft ob das Element ein Void-Element ist (self-closing).
     */
    public function isVoid(): bool {
        return in_array($this->tag, self::VOID_ELEMENTS, true);
    }

    /**
     * Gibt eine neue Instanz mit zusätzlichem Attribut zurück.
     */
    public function withAttribute(string $name, string|bool $value): self {
        $clone = clone $this;
        $clone->attributes[$name] = $value;
        return $clone;
    }

    /**
     * Gibt eine neue Instanz mit zusätzlichem Kind-Element zurück.
     */
    public function withChild(Element $child): self {
        return $this->appendChildren([$child]);
    }

    /**
     * Gibt eine neue Instanz mit zusätzlichen Kind-Elementen zurück.
     *
     * Sie stehen hinter dem vorhandenen Inhalt, auch hinter Text.
     *
     * @param Element[] $newChildren
     */
    public function appendChildren(array $newChildren): self {
        if ($newChildren === []) {
            return $this;
        }
        $clone = clone $this;
        $clone->children = array_merge($this->children, $newChildren);
        $clone->text = null;
        if ($this->nodes !== null || $this->content !== null) {
            $clone->nodes = array_merge($this->getNodes(), array_values($newChildren));
        }
        return $clone;
    }

    /**
     * Gibt eine neue Instanz mit geändertem Inhalt zurück.
     *
     * Der Inhalt ersetzt allen Text, auch den zwischen Kind-Elementen, und steht
     * in der Ausgabe an deren Stelle; mit `null` bleiben nur die Kind-Elemente.
     * Er ist immer Text, auch nach {@see raw()}.
     */
    public function withContent(?string $content): self {
        return new self($this->tag, $content, $this->attributes, $this->children);
    }

    /**
     * Gibt eine neue Instanz mit CSS-Klasse zurück.
     */
    public function withClass(string $class): self {
        $existingClass = $this->attributes['class'] ?? '';
        $newClass = trim($existingClass . ' ' . $class);
        return $this->withAttribute('class', $newClass);
    }

    /**
     * Gibt eine neue Instanz mit ID zurück.
     */
    public function withId(string $id): self {
        return $this->withAttribute('id', $id);
    }

    /**
     * Gibt eine neue Instanz mit Style zurück.
     */
    public function withStyle(string $style): self {
        $existingStyle = $this->attributes['style'] ?? '';
        if (!is_string($existingStyle)) {
            $existingStyle = '';
        }
        $newStyle = rtrim($existingStyle, '; ') . ($existingStyle ? '; ' : '') . $style;
        return $this->withAttribute('style', $newStyle);
    }

    /**
     * Rendert das Element als HTML-String.
     *
     * Text wird maskiert, außer in `script` und `style`: Dort kann er nur das
     * Element nicht beenden (`</script` wird zu `<\/script`). Mischinhalt steht
     * auch mit $pretty in einer Zeile, weil Einrückung darin sichtbar wäre.
     *
     * @throws InvalidArgumentException Bei einem Tag- oder Attributnamen, der aus seiner Stelle ausbricht
     */
    public function render(bool $pretty = false, int $indent = 0): string {
        return $this->renderNode($pretty, $indent, false);
    }

    /**
     * Rendert das Element als HTML-String mit Raw-Content (nicht escaped).
     *
     * @throws InvalidArgumentException Bei einem Tag- oder Attributnamen, der aus seiner Stelle ausbricht
     */
    public function renderRaw(bool $pretty = false, int $indent = 0): string {
        return $this->renderNode($pretty, $indent, true);
    }

    private function renderNode(bool $pretty, int $indent, bool $raw): string {
        // Der Name endet für Browser an Leerraum, `/` und `>`.
        if (preg_match('~^[a-z][^\s\x00-\x1F/>]*$~Diu', $this->tag) !== 1) {
            throw new InvalidArgumentException("Ungültiger Tag-Name: '{$this->tag}'");
        }
        $indentation = $pretty ? str_repeat('  ', $indent) : '';
        $newline = $pretty ? "\n" : '';

        $html = $indentation . '<' . $this->tag . self::renderAttributes($this->attributes);

        // Void-Elemente haben kein Closing-Tag
        if ($this->isVoid()) {
            return $html . '>' . $newline;
        }

        $html .= '>';

        if ($this->nodes === null && $this->content === null && $this->children !== []) {
            $html .= $newline;
            foreach ($this->children as $child) {
                $html .= $child->renderNode($pretty, $indent + 1, $raw);
            }
            $html .= $indentation;
        } else {
            foreach ($this->getNodes() as $node) {
                $html .= is_string($node) ? $this->renderText($node, $raw || $this->raw) : $node->renderNode(false, 0, $raw);
            }
        }

        return $html . '</' . $this->tag . '>' . $newline;
    }

    private function renderText(string $text, bool $raw): string {
        if (in_array($this->tag, self::RAW_TEXT_ELEMENTS, true)) {
            return preg_replace("~</(?={$this->tag})~i", '<\/', $text) ?? '';
        }

        return $raw ? $text : htmlspecialchars($text, self::ESCAPE_FLAGS);
    }

    /**
     * Attribute eines Start-Tags, jedes mit führendem Leerzeichen.
     *
     * @internal Auch für html und body des {@see Document}.
     *
     * @param array<string, string|bool> $attributes
     * @throws InvalidArgumentException Bei einem Namen, der aus dem Attribut ausbricht
     */
    public static function renderAttributes(array $attributes): string {
        $html = '';
        foreach ($attributes as $name => $value) {
            if ($value === false) {
                continue;
            }
            // Ein Name endet für Browser an Leerraum, `/`, `>` und `=`; dahinter begänne ein weiteres Attribut.
            if (preg_match('~^[^\s\x00-\x1F/>=]+$~Du', $name) !== 1) {
                throw new InvalidArgumentException("Ungültiger Attributname: '$name'");
            }
            $html .= ' ' . htmlspecialchars($name, self::ESCAPE_FLAGS) . ($value === true ? '' : '="' . htmlspecialchars((string) $value, self::ESCAPE_FLAGS) . '"');
        }

        return $html;
    }

    public function __toString(): string {
        return $this->render();
    }
}
