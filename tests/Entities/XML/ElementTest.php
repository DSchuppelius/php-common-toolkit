<?php
/*
 * Created on   : Wed Jan 01 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ElementTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Entities\XML;

use CommonToolkit\Contracts\Interfaces\XML\XmlElementInterface;
use CommonToolkit\Entities\XML\{Attribute, Element};
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ElementTest extends TestCase {
    public function test_simple_element(): void {
        $element = Element::simple('name', 'value');

        $this->assertSame('name', $element->getName());
        $this->assertSame('value', $element->getValue());
        $this->assertNull($element->getNamespaceUri());
        $this->assertNull($element->getPrefix());
        $this->assertEmpty($element->getAttributes());
        $this->assertEmpty($element->getChildren());
    }

    public function test_element_with_namespace(): void {
        $element = Element::simple('name', 'value', 'http://example.com', 'ex');

        $this->assertSame('http://example.com', $element->getNamespaceUri());
        $this->assertSame('ex', $element->getPrefix());
        $this->assertSame('ex:name', $element->getQualifiedName());
    }

    public function test_element_with_attributes(): void {
        $attr = new Attribute('id', '123');
        $element = new Element('item', null, null, null, [$attr]);

        $this->assertCount(1, $element->getAttributes());
        $this->assertSame('123', $element->getAttributeValue('id'));
        $this->assertTrue($element->hasAttribute('id'));
        $this->assertFalse($element->hasAttribute('unknown'));
    }

    public function test_element_with_children(): void {
        $child1 = Element::simple('child1', 'value1');
        $child2 = Element::simple('child2', 'value2');
        $child3 = Element::simple('child1', 'value3');

        $parent = Element::withChildElements('parent', [$child1, $child2, $child3]);

        $this->assertCount(3, $parent->getChildren());
        $this->assertTrue($parent->hasChild('child1'));
        $this->assertTrue($parent->hasChild('child2'));
        $this->assertFalse($parent->hasChild('unknown'));

        // Erste Kinder nach Name
        $first = $parent->getFirstChildByName('child1');
        $this->assertNotNull($first);
        $this->assertSame('value1', $first->getValue());

        // Alle Kinder mit gleichem Namen
        $children = $parent->getChildrenByName('child1');
        $this->assertCount(2, $children);
    }

    public function test_get_child_value(): void {
        $child = Element::simple('name', 'John');
        $parent = Element::withChildElements('person', [$child]);

        $this->assertSame('John', $parent->getChildValue('name'));
        $this->assertNull($parent->getChildValue('unknown'));
        $this->assertSame('default', $parent->getChildValue('unknown', 'default'));
    }

    public function test_with_methods(): void {
        $element = Element::simple('name', 'value');

        // withValue
        $newElement = $element->withValue('newValue');
        $this->assertSame('value', $element->getValue()); // Original unverändert
        $this->assertSame('newValue', $newElement->getValue());

        // withAttribute
        $attr = new Attribute('id', '1');
        $withAttr = $element->withAttribute($attr);
        $this->assertEmpty($element->getAttributes());
        $this->assertCount(1, $withAttr->getAttributes());

        // withChild
        $child = Element::simple('child', 'test');
        $withChild = $element->withChild($child);
        $this->assertEmpty($element->getChildren());
        $this->assertCount(1, $withChild->getChildren());

        // withNamespace
        $withNs = $element->withNamespace('http://example.com', 'ex');
        $this->assertNull($element->getNamespaceUri());
        $this->assertSame('http://example.com', $withNs->getNamespaceUri());
    }

    public function test_to_string(): void {
        $element = Element::simple('greeting', 'Hello');
        $xml = $element->toString();

        $this->assertStringContainsString('<greeting>', $xml);
        $this->assertStringContainsString('Hello', $xml);
        $this->assertStringContainsString('</greeting>', $xml);
    }

    public function test_to_string_with_namespace(): void {
        $element = Element::simple('greeting', 'Hello', 'http://example.com', 'ex');
        $xml = $element->toString();

        $this->assertStringContainsString('ex:greeting', $xml);
        $this->assertStringContainsString('xmlns:ex="http://example.com"', $xml);
    }

    public function test_from_dom_element(): void {
        $doc = new \DOMDocument;
        $doc->loadXML('<root attr="value"><child>text</child></root>');

        $root = $doc->documentElement;
        if ($root === null) {
            self::fail('documentElement fehlt');
        }
        $element = Element::fromDomElement($root);

        $this->assertSame('root', $element->getName());
        $this->assertCount(1, $element->getAttributes());
        $this->assertSame('value', $element->getAttributeValue('attr'));
        $this->assertCount(1, $element->getChildren());

        $child = $element->getFirstChildByName('child');
        $this->assertNotNull($child);
        $this->assertSame('text', $child->getValue());
    }

    public function test_count_methods(): void {
        $children = [
            Element::simple('item', 'a'),
            Element::simple('item', 'b'),
            Element::simple('other', 'c'),
        ];
        $parent = Element::withChildElements('list', $children);

        $this->assertSame(3, $parent->countChildren());
        $this->assertSame(2, $parent->countChildrenByName('item'));
        $this->assertSame(1, $parent->countChildrenByName('other'));
        $this->assertSame(0, $parent->countChildrenByName('unknown'));
    }

    /** @return array<string, array{string}> */
    public static function mixedContent(): array {
        return [
            'Text um ein Element' => ['<p>Text <b>fett</b> Rest</p>'],
            'Leerraum am Rand der Kind-Elemente' => ['<p>Das <b>ist </b>wichtig<i> </i>und <b> neu</b></p>'],
            'verschachtelt' => ['<p>a <s><b>b</b> <i>c</i></s> d</p>'],
            'maskierte Zeichen' => ['<p>1 &lt; 2 <b>&amp;</b> 3</p>'],
            'mit Namensraum' => ['<x:p xmlns:x="urn:test">a<x:b n="1">b</x:b>c</x:p>'],
        ];
    }

    #[DataProvider('mixedContent')]
    public function test_mixed_content_survives(string $xml): void {
        $this->assertSame($xml, self::parse($xml)->toString());
    }

    public function test_mixed_content_is_readable(): void {
        $element = self::parse("<p>Text <b> fett </b><![CDATA[<Rest>]]>\n</p>");

        $this->assertNull($element->getValue());
        $this->assertSame("Text  fett <Rest>\n", $element->getTextContent());
        $this->assertSame(['Text ', 'b', '<Rest>', "\n"], array_map(static fn (XmlElementInterface|string $node): string => is_string($node) ? $node : $node->getName(), $element->getNodes()));
        $child = $element->getFirstChildByName('b');
        $this->assertSame('fett', $child?->getValue());
        $this->assertSame('fett', $child->getTextContent());
    }

    public function test_changing_a_mixed_element_keeps_its_text(): void {
        $element = self::parse('<p>a<b>b</b>c</p>');
        $changed = $element->withAttribute(new Attribute('id', '1'))->withChild(Element::simple('i', 'd'))->withChildren([Element::simple('u', 'e')]);

        $this->assertSame('<p id="1">a<b>b</b>c<i>d</i><u>e</u></p>', $changed->toString());
        $this->assertSame('abcde', $changed->getTextContent());
        $this->assertSame('<p>neu<b>b</b></p>', $element->withValue('neu')->toString());
        $this->assertSame('<p>vor<b/></p>', Element::simple('p', 'vor')->withChild(Element::simple('b'))->toString());
        $this->assertSame('<p>a<b/>c</p>', Element::withNodes('p', ['a', Element::simple('b'), 'c'])->toString());
    }

    public function test_elements_without_mixed_content_stay_the_same(): void {
        $element = self::parse("<a>\n  <b> x </b>\n  <c/>\n</a>");

        $this->assertNull($element->getValue());
        $this->assertSame('x', $element->getTextContent());
        $this->assertSame("<a>\n  <b>x</b>\n  <c/>\n</a>", $element->toString());
    }

    private static function parse(string $xml): Element {
        $document = new DOMDocument;
        $document->loadXML($xml);

        return Element::fromDomElement($document->documentElement ?? self::fail('kein XML'));
    }
}
