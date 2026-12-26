<?php
/*
 * Created on   : Wed Jan 01 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Element.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\XML;

use CommonToolkit\Contracts\Interfaces\XML\{XmlAttributeInterface, XmlElementInterface};
use DOMDocument;
use DOMElement;
use DOMEntityReference;
use DOMNode;
use DOMText;

/**
 * Repräsentiert ein XML-Element.
 *
 * Flexibles Value Object für XML-Elemente mit Namespace-Unterstützung,
 * Attributen und Kind-Elementen. Text zwischen Kind-Elementen
 * („Text <b>fett</b> Rest“) steht in {@see getNodes()} und in der Ausgabe an
 * seiner Stelle; Leerraum, der nur einrückt, wird nicht übernommen.
 */
class Element implements XmlElementInterface {
    private string $name;
    private ?string $value;
    private ?string $namespaceUri;
    private ?string $prefix;

    /** @var XmlAttributeInterface[] */
    private array $attributes = [];

    /** @var XmlElementInterface[] */
    private array $children = [];

    /** @var list<XmlElementInterface|string>|null Mischinhalt in Dokumentreihenfolge; `null`, wenn Wert und Kind-Elemente alles sagen */
    private ?array $nodes = null;

    /**
     * @param string $name Element-Name
     * @param string|null $value Textinhalt (optional)
     * @param string|null $namespaceUri Namespace-URI (optional)
     * @param string|null $prefix Namespace-Prefix (optional)
     * @param XmlAttributeInterface[] $attributes Attribute (optional)
     * @param XmlElementInterface[] $children Kind-Elemente (optional)
     */
    public function __construct(
        string $name,
        ?string $value = null,
        ?string $namespaceUri = null,
        ?string $prefix = null,
        array $attributes = [],
        array $children = []
    ) {
        $this->name = $name;
        $this->value = $value;
        $this->namespaceUri = $namespaceUri;
        $this->prefix = $prefix;
        $this->attributes = $attributes;
        $this->children = $children;
    }

    public function getName(): string {
        return $this->name;
    }

    public function getValue(): ?string {
        return $this->value;
    }

    public function getNamespaceUri(): ?string {
        return $this->namespaceUri;
    }

    public function getPrefix(): ?string {
        return $this->prefix;
    }

    /**
     * Gibt den vollqualifizierten Namen zurück (prefix:name oder name).
     */
    public function getQualifiedName(): string {
        return $this->prefix !== null ? "{$this->prefix}:{$this->name}" : $this->name;
    }

    /**
     * @return XmlAttributeInterface[]
     */
    public function getAttributes(): array {
        return $this->attributes;
    }

    public function getAttribute(string $name): ?XmlAttributeInterface {
        foreach ($this->attributes as $attr) {
            if ($attr->getName() === $name) {
                return $attr;
            }
        }
        return null;
    }

    /**
     * Gibt den Wert eines Attributs zurück.
     */
    public function getAttributeValue(string $name, ?string $default = null): ?string {
        $attr = $this->getAttribute($name);
        return $attr?->getValue() ?? $default;
    }

    /**
     * Prüft ob ein Attribut existiert.
     */
    public function hasAttribute(string $name): bool {
        return $this->getAttribute($name) !== null;
    }

    /**
     * @return XmlElementInterface[]
     */
    public function getChildren(): array {
        return $this->children;
    }

    /**
     * Texte und Kind-Elemente in Dokumentreihenfolge; ein eigener Wert steht vor den Kind-Elementen.
     *
     * @return list<XmlElementInterface|string>
     */
    public function getNodes(): array {
        return $this->nodes ?? [...($this->value !== null && $this->value !== '' ? [$this->value] : []), ...array_values($this->children)];
    }

    /**
     * @return XmlElementInterface[]
     */
    public function getChildrenByName(string $name): array {
        return array_values(array_filter(
            $this->children,
            fn (XmlElementInterface $child) => $child->getName() === $name
        ));
    }

    public function getFirstChildByName(string $name): ?XmlElementInterface {
        foreach ($this->children as $child) {
            if ($child->getName() === $name) {
                return $child;
            }
        }
        return null;
    }

    public function hasChild(string $name): bool {
        return $this->getFirstChildByName($name) !== null;
    }

    /**
     * Gibt den Textinhalt eines Kind-Elements zurück.
     */
    public function getChildValue(string $name, ?string $default = null): ?string {
        $child = $this->getFirstChildByName($name);
        return $child?->getValue() ?? $default;
    }

    /**
     * Zählt die Kind-Elemente.
     */
    public function countChildren(): int {
        return count($this->children);
    }

    /**
     * Zählt Kind-Elemente mit einem bestimmten Namen.
     */
    public function countChildrenByName(string $name): int {
        return count($this->getChildrenByName($name));
    }

    public function toDomNode(DOMDocument $doc): DOMNode {
        if ($this->namespaceUri !== null) {
            $element = $doc->createElementNS($this->namespaceUri, $this->getQualifiedName());
        } else {
            $element = $doc->createElement($this->name);
        }

        // Attribute hinzufügen
        foreach ($this->attributes as $attr) {
            if ($attr->getNamespaceUri() !== null) {
                $element->setAttributeNS(
                    $attr->getNamespaceUri(),
                    $attr instanceof Attribute ? $attr->getQualifiedName() : $attr->getName(),
                    $attr->getValue()
                );
            } else {
                $element->setAttribute($attr->getName(), $attr->getValue());
            }
        }

        // Textinhalt hinzufügen
        if ($this->value !== null && empty($this->children) && $this->nodes === null) {
            $element->textContent = $this->value;
            return $element;
        }

        // Kind-Elemente und Text zwischen ihnen hinzufügen
        foreach ($this->getNodes() as $node) {
            $element->appendChild(is_string($node) ? $doc->createTextNode($node) : $node->toDomNode($doc));
        }

        return $element;
    }

    public function toString(): string {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->appendChild($this->toDomNode($doc));
        $doc->formatOutput = true;

        return $doc->saveXML($doc->documentElement) ?: '';
    }

    // ===== Builder-Methoden (Fluent API für immutable Objekte) =====

    /**
     * Erstellt eine Kopie mit neuem Wert.
     *
     * Er ersetzt allen eigenen Text, auch den zwischen Kind-Elementen, und steht vor ihnen.
     */
    public function withValue(?string $value): self {
        return new self(
            $this->name,
            $value,
            $this->namespaceUri,
            $this->prefix,
            $this->attributes,
            $this->children
        );
    }

    /**
     * Erstellt eine Kopie mit zusätzlichem Attribut.
     */
    public function withAttribute(XmlAttributeInterface $attribute): self {
        $clone = clone $this;
        $clone->attributes[] = $attribute;
        return $clone;
    }

    /**
     * Erstellt eine Kopie mit zusätzlichem Kind-Element.
     */
    public function withChild(XmlElementInterface $child): self {
        return $this->withChildren([$child]);
    }

    /**
     * Erstellt eine Kopie mit mehreren Kind-Elementen.
     *
     * @param XmlElementInterface[] $children
     */
    public function withChildren(array $children): self {
        $clone = clone $this;
        $clone->children = array_merge($this->children, $children);
        if ($this->nodes !== null) {
            $clone->nodes = array_merge($this->nodes, array_values($children));
        }
        return $clone;
    }

    /**
     * Erstellt eine Kopie mit Namespace.
     */
    public function withNamespace(string $namespaceUri, ?string $prefix = null): self {
        $clone = clone $this;
        $clone->namespaceUri = $namespaceUri;
        $clone->prefix = $prefix;
        return $clone;
    }

    // ===== Factory-Methoden =====

    /**
     * Erstellt ein Element aus einem DOMElement.
     */
    public static function fromDomElement(DOMElement $domElement): self {
        return self::fromDom($domElement, false);
    }

    /** @param bool $mixed In Mischinhalt zählt jeder Leerraum, auch der in Kind-Elementen */
    private static function fromDom(DOMElement $domElement, bool $mixed): self {
        $attributes = [];
        if ($domElement->hasAttributes()) {
            foreach ($domElement->attributes as $attr) {
                $attributes[] = Attribute::fromDomAttr($attr);
            }
        }

        $hasChildElements = $domElement->firstElementChild !== null;
        foreach ($domElement->childNodes as $childNode) {
            $mixed = $mixed || ($hasChildElements && self::isText($childNode) && trim($childNode->textContent) !== '');
        }

        $nodes = [];
        foreach ($domElement->childNodes as $childNode) {
            if ($childNode instanceof DOMElement) {
                $nodes[] = self::fromDom($childNode, $mixed);
            } elseif ($mixed && self::isText($childNode)) {
                $nodes[] = $childNode->textContent;
            }
        }

        // Nur direkten Textinhalt nehmen, wenn keine Kind-Elemente vorhanden
        $text = $hasChildElements ? '' : trim($domElement->textContent);

        $element = new self(
            $domElement->localName ?? '',
            $text !== '' ? $text : null,
            $domElement->namespaceURI ?: null,
            $domElement->prefix ?: null,
            $attributes,
            self::elementsOf($nodes)
        );
        $element->nodes = $mixed ? $nodes : null;

        return $element;
    }

    private static function isText(DOMNode $node): bool {
        return $node instanceof DOMText || $node instanceof DOMEntityReference;
    }

    /**
     * @param list<XmlElementInterface|string> $nodes
     * @return list<XmlElementInterface>
     */
    private static function elementsOf(array $nodes): array {
        return array_values(array_filter($nodes, static fn (XmlElementInterface|string $node): bool => $node instanceof XmlElementInterface));
    }

    /**
     * Erstellt ein Element mit Mischinhalt: Texte und Kind-Elemente in Dokumentreihenfolge.
     *
     * @param list<XmlElementInterface|string> $nodes
     * @param XmlAttributeInterface[] $attributes
     */
    public static function withNodes(string $name, array $nodes, ?string $namespaceUri = null, ?string $prefix = null, array $attributes = []): self {
        $element = new self($name, null, $namespaceUri, $prefix, $attributes, self::elementsOf($nodes));
        $element->nodes = $nodes;

        return $element;
    }

    /**
     * Erstellt ein einfaches Element mit Textinhalt.
     */
    public static function simple(string $name, ?string $value = null, ?string $namespaceUri = null, ?string $prefix = null): self {
        return new self($name, $value, $namespaceUri, $prefix);
    }

    /**
     * Erstellt ein Element mit Kind-Elementen.
     *
     * @param XmlElementInterface[] $children
     */
    public static function withChildElements(string $name, array $children, ?string $namespaceUri = null, ?string $prefix = null): self {
        return new self($name, null, $namespaceUri, $prefix, [], $children);
    }

    /**
     * Prüft ob das Element einen bestimmten Namen hat.
     */
    public function hasName(string $name): bool {
        return $this->name === $name;
    }

    /**
     * Gibt alle Kind-Element-Namen zurück.
     *
     * @return string[]
     */
    public function getChildNames(): array {
        $names = [];
        foreach ($this->children as $child) {
            $name = $child->getName();
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Gibt den Text des Elements und aller Kind-Elemente konkateniert zurück.
     */
    public function getTextContent(): string {
        return empty($this->children) ? $this->value ?? $this->fullText() : $this->fullText();
    }

    /** Wie {@see getTextContent()}, mit dem Leerraum am Rand, der in Mischinhalt Wörter trennt. */
    private function fullText(): string {
        $text = '';
        foreach ($this->getNodes() as $node) {
            $text .= match (true) {
                is_string($node) => $node,
                $node instanceof self => $node->fullText(),
                default => $node->getTextContent(),
            };
        }
        return $text;
    }

    /**
     * Sucht rekursiv nach Kind-Elementen mit einem bestimmten Namen.
     *
     * @return Element[]
     */
    public function findDescendants(string $name): array {
        $result = [];

        foreach ($this->children as $child) {
            if (!$child instanceof self) {
                continue;
            }
            if ($child->getName() === $name) {
                $result[] = $child;
            }
            $result = array_merge($result, $child->findDescendants($name));
        }

        return $result;
    }

    /**
     * Sucht rekursiv nach dem ersten Kind-Element mit einem bestimmten Namen.
     */
    public function findFirstDescendant(string $name): ?Element {
        foreach ($this->children as $child) {
            if ($child->getName() === $name) {
                return $child instanceof self ? $child : null;
            }
            if ($child instanceof self) {
                $found = $child->findFirstDescendant($name);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Prüft ob das Element leer ist (kein Wert und keine Kinder).
     */
    public function isEmpty(): bool {
        return ($this->value === null || $this->value === '') && empty($this->children);
    }
}
