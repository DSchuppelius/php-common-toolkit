<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLSanitizerPolicyTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\HTML\HTMLSanitizerPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class HTMLSanitizerPolicyTest extends BaseTestCase {
    public function test_rich_text_preset_is_the_schema_of_the_editor(): void {
        $policy = HTMLSanitizerPolicy::richText();

        $this->assertSame([], $policy->blocks);
        $this->assertSame(['ul', 'ol'], $policy->lists);
        $this->assertSame([], $policy->containers);
        $this->assertSame(['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'u' => 'u'], $policy->inline);
        $this->assertTrue($policy->lineBreaks);
        $this->assertSame(['https', 'mailto'], $policy->linkSchemes);
        $this->assertSame([], $policy->attributes);
        $this->assertSame(1024 * 1024, $policy->maxBytes);
        $this->assertSame(50000, $policy->maxTags);
        $this->assertSame(40, $policy->maxDepth);
        $this->assertSame(2048, $policy->maxAttributeLength);
        $this->assertEquals(new HTMLSanitizerPolicy, $policy);
    }

    public function test_with_returns_a_changed_copy(): void {
        $policy = HTMLSanitizerPolicy::richText();
        $changed = $policy->with(linkSchemes: ['https'], maxDepth: 10);

        $this->assertNotSame($policy, $changed);
        $this->assertSame(['https', 'mailto'], $policy->linkSchemes);
        $this->assertSame(40, $policy->maxDepth);
        $this->assertSame(['https'], $changed->linkSchemes);
        $this->assertSame(10, $changed->maxDepth);
        $this->assertSame($policy->inline, $changed->inline);
    }

    public function test_with_rejects_unknown_rules(): void {
        $this->expectException(InvalidArgumentException::class);
        HTMLSanitizerPolicy::richText()->with(maxElements: 3);
    }

    public function test_with_validates_like_the_constructor(): void {
        $this->expectException(InvalidArgumentException::class);
        HTMLSanitizerPolicy::richText()->with(linkSchemes: ['javascript']);
    }

    /** @return iterable<string, array{\Closure(): HTMLSanitizerPolicy}> */
    public static function invalidPolicies(): iterable {
        yield 'Schema javascript' => [static fn () => new HTMLSanitizerPolicy(linkSchemes: ['https', 'javascript'])];
        yield 'Schema data' => [static fn () => new HTMLSanitizerPolicy(linkSchemes: ['data'])];
        yield 'Schema mit Doppelpunkt' => [static fn () => new HTMLSanitizerPolicy(linkSchemes: ['https:'])];
        yield 'Schema groß' => [static fn () => new HTMLSanitizerPolicy(linkSchemes: ['HTTPS'])];
        yield 'Format wird script' => [static fn () => new HTMLSanitizerPolicy(inline: ['b' => 'script'])];
        yield 'Block iframe' => [static fn () => new HTMLSanitizerPolicy(blocks: ['iframe'])];
        yield 'Container img' => [static fn () => new HTMLSanitizerPolicy(containers: ['img'])];
        yield 'Block a' => [static fn () => new HTMLSanitizerPolicy(blocks: ['a'])];
        yield 'Liste dl' => [static fn () => new HTMLSanitizerPolicy(lists: ['dl'])];
        yield 'Name groß' => [static fn () => new HTMLSanitizerPolicy(blocks: ['H2'])];
        yield 'Name mit Sonderzeichen' => [static fn () => new HTMLSanitizerPolicy(dropped: ['x-y'])];
        yield 'erlaubt und verworfen' => [static fn () => new HTMLSanitizerPolicy(dropped: ['b'])];
        yield 'Absatz verworfen' => [static fn () => new HTMLSanitizerPolicy(dropped: ['p'])];
        yield 'Ereignis-Attribut' => [static fn () => new HTMLSanitizerPolicy(attributes: ['p' => ['onclick' => HTMLSanitizerPolicy::TEXT]])];
        yield 'style' => [static fn () => new HTMLSanitizerPolicy(attributes: ['p' => ['style' => HTMLSanitizerPolicy::TEXT]])];
        yield 'href am Link' => [static fn () => new HTMLSanitizerPolicy(attributes: ['a' => ['href' => HTMLSanitizerPolicy::URL]])];
        yield 'unbekannte Regel' => [static fn () => new HTMLSanitizerPolicy(attributes: ['p' => ['title' => 'irgendwas']])];
        yield 'leere Werteliste' => [static fn () => new HTMLSanitizerPolicy(attributes: ['p' => ['dir' => []]])];
        yield 'Byte-Grenze 0' => [static fn () => new HTMLSanitizerPolicy(maxBytes: 0)];
        yield 'Tiefe 0' => [static fn () => new HTMLSanitizerPolicy(maxDepth: 0)];
    }

    /** @param \Closure(): HTMLSanitizerPolicy $create */
    #[DataProvider('invalidPolicies')]
    public function test_invalid_policies_are_refused(\Closure $create): void {
        $this->expectException(InvalidArgumentException::class);
        $create();
    }

    public function test_attribute_values_are_checked_per_rule(): void {
        $policy = new HTMLSanitizerPolicy(attributes: [
            'p' => ['title' => HTMLSanitizerPolicy::TEXT, 'dir' => ['ltr', 'rtl'], 'lang' => static fn (string $value): bool => $value === 'de'],
            'blockquote' => ['cite' => HTMLSanitizerPolicy::URL],
        ], maxAttributeLength: 30);

        $this->assertSame('Hinweis', $policy->attributeValue('p', 'title', 'Hinweis'));
        $this->assertNull($policy->attributeValue('p', 'title', "mit\tTab"));
        $this->assertNull($policy->attributeValue('p', 'title', str_repeat('x', 31)));
        $this->assertSame('rtl', $policy->attributeValue('p', 'dir', ' RTL '));
        $this->assertNull($policy->attributeValue('p', 'dir', 'auto'));
        $this->assertSame('de', $policy->attributeValue('p', 'lang', 'de'));
        $this->assertNull($policy->attributeValue('p', 'lang', 'en'));
        $this->assertSame('https://example.test/q', $policy->attributeValue('blockquote', 'cite', ' https://example.test/q '));
        $this->assertNull($policy->attributeValue('blockquote', 'cite', 'javascript:alert(1)'));
        $this->assertNull($policy->attributeValue('p', 'class', 'x'), 'nicht in der Positivliste');
    }

    public function test_allows_link_follows_the_schemes(): void {
        $this->assertTrue(HTMLSanitizerPolicy::richText()->allowsLink('mailto:info@example.test'));
        $this->assertFalse(HTMLSanitizerPolicy::richText()->allowsLink('http://example.test'));
        $this->assertTrue(HTMLSanitizerPolicy::richText()->with(linkSchemes: ['http'])->allowsLink('http://example.test'));
        $this->assertFalse(HTMLSanitizerPolicy::richText()->with(linkSchemes: [])->allowsLink('https://example.test'));
    }
}
