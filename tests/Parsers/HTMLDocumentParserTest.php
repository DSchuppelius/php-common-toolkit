<?php
/*
 * Created on   : Sat Jan 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLDocumentParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\HTML\{Document, Element};
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Parsers\HTMLDocumentParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class HTMLDocumentParserTest extends BaseTestCase {
    private const SAMPLE_HTML = <<<'HTML'
<!DOCTYPE html>
<html lang="de">
<head>
    <meta name="description" content="Test description">
    <title>Test Page</title>
    <style>body { color: red; }</style>
</head>
<body class="main-body">
    <h1>Hello World</h1>
    <p>This is a paragraph.</p>
    <a href="https://example.com">Link</a>
    <img src="image.png" alt="Test">
</body>
</html>
HTML;

    public function test_parse_string_returns_document(): void {
        $doc = HTMLDocumentParser::parseString(self::SAMPLE_HTML);

        $this->assertInstanceOf(Document::class, $doc);
    }

    public function test_parse_string_extracts_title(): void {
        $doc = HTMLDocumentParser::parseString(self::SAMPLE_HTML);

        $this->assertEquals('Test Page', $doc->getTitle());
    }

    public function test_parse_string_extracts_lang(): void {
        $doc = HTMLDocumentParser::parseString(self::SAMPLE_HTML);

        $this->assertEquals('de', $doc->getLang());
    }

    public function test_parse_fragment(): void {
        $html = '<p>First</p><div>Second</div><span>Third</span>';
        $elements = HTMLDocumentParser::parseFragment($html);

        $this->assertCount(3, $elements);
        $this->assertEquals('p', $elements[0]->getTag());
        $this->assertEquals('div', $elements[1]->getTag());
        $this->assertEquals('span', $elements[2]->getTag());
    }

    public function test_parse_element(): void {
        $html = '<div class="container"><p>Content</p></div>';
        $element = HTMLDocumentParser::parseElement($html);

        $this->assertInstanceOf(Element::class, $element);
        $this->assertEquals('div', $element->getTag());
        $this->assertEquals('container', $element->getAttribute('class'));
        $this->assertCount(1, $element->getChildren());
    }

    public function test_extract_title(): void {
        $title = HTMLDocumentParser::extractTitle(self::SAMPLE_HTML);

        $this->assertEquals('Test Page', $title);
    }

    public function test_extract_title_returns_null_if_missing(): void {
        $html = '<html><body><p>No title</p></body></html>';
        $title = HTMLDocumentParser::extractTitle($html);

        $this->assertNull($title);
    }

    public function test_extract_meta(): void {
        $meta = HTMLDocumentParser::extractMeta(self::SAMPLE_HTML);

        $this->assertArrayHasKey('description', $meta);
        $this->assertEquals('Test description', $meta['description']);
    }

    public function test_extract_links(): void {
        $links = HTMLDocumentParser::extractLinks(self::SAMPLE_HTML);

        $this->assertCount(1, $links);
        $this->assertEquals('https://example.com', $links[0]);
    }

    public function test_extract_images(): void {
        $images = HTMLDocumentParser::extractImages(self::SAMPLE_HTML);

        $this->assertCount(1, $images);
        $this->assertEquals('image.png', $images[0]);
    }

    public function test_extract_text(): void {
        $html = '<div><p>Hello</p><span>World</span></div>';
        $text = HTMLDocumentParser::extractText($html);

        $this->assertStringContainsString('Hello', $text);
        $this->assertStringContainsString('World', $text);
    }

    public function test_query_selector_by_tag(): void {
        $elements = HTMLDocumentParser::querySelectorAll(self::SAMPLE_HTML, 'p');

        $this->assertCount(1, $elements);
        $this->assertEquals('p', $elements[0]->getTag());
    }

    public function test_query_selector_by_id(): void {
        $html = '<div id="test-id">Content</div>';
        $element = HTMLDocumentParser::querySelector($html, '#test-id');

        $this->assertNotNull($element);
        $this->assertEquals('div', $element->getTag());
    }

    public function test_query_selector_by_class(): void {
        $html = '<p class="highlight">Text</p><p>Normal</p>';
        $elements = HTMLDocumentParser::querySelectorAll($html, '.highlight');

        $this->assertCount(1, $elements);
    }

    public function test_query_selector_by_attribute(): void {
        $html = '<input type="text" name="email"><input type="password" name="pass">';
        $elements = HTMLDocumentParser::querySelectorAll($html, '[type="text"]');

        $this->assertCount(1, $elements);
        $this->assertEquals('email', $elements[0]->getAttribute('name'));
    }

    public function test_query_selector_returns_null_if_not_found(): void {
        $html = '<div>Content</div>';
        $element = HTMLDocumentParser::querySelector($html, '#nonexistent');

        $this->assertNull($element);
    }

    public function test_is_valid_with_valid_html(): void {
        $this->assertTrue(HTMLDocumentParser::isValid('<p>Valid HTML</p>'));
        $this->assertTrue(HTMLDocumentParser::isValid(self::SAMPLE_HTML));
    }

    public function test_nested_elements(): void {
        $html = '<div><ul><li>Item 1</li><li>Item 2</li></ul></div>';
        $element = HTMLDocumentParser::parseElement($html);
        if ($element === null) {
            self::fail('parseElement sollte ein Element liefern');
        }

        $this->assertEquals('div', $element->getTag());
        $this->assertCount(1, $element->getChildren());

        $ul = $element->getChildren()[0];
        $this->assertEquals('ul', $ul->getTag());
        $this->assertCount(2, $ul->getChildren());
    }

    public function test_parse_and_render_roundtrip(): void {
        $html = '<div class="test"><p>Content</p></div>';
        $element = HTMLDocumentParser::parseElement($html);
        if ($element === null) {
            self::fail('parseElement sollte ein Element liefern');
        }
        $rendered = $element->render();

        $this->assertStringContainsString('class="test"', $rendered);
        $this->assertStringContainsString('<p>Content</p>', $rendered);
    }

    public function test_multiple_meta_tags(): void {
        $html = <<<'HTML'
<html>
<head>
    <meta name="author" content="John">
    <meta name="keywords" content="test, php">
    <meta name="robots" content="index">
</head>
</html>
HTML;
        $meta = HTMLDocumentParser::extractMeta($html);

        $this->assertCount(3, $meta);
        $this->assertEquals('John', $meta['author']);
        $this->assertEquals('test, php', $meta['keywords']);
        $this->assertEquals('index', $meta['robots']);
    }

    public function test_multiple_links_and_images(): void {
        $html = <<<'HTML'
<html><body>
    <a href="link1.html">Link 1</a>
    <a href="link2.html">Link 2</a>
    <img src="img1.png">
    <img src="img2.jpg">
    <img src="img3.gif">
</body></html>
HTML;

        $links = HTMLDocumentParser::extractLinks($html);
        $images = HTMLDocumentParser::extractImages($html);

        $this->assertCount(2, $links);
        $this->assertCount(3, $images);
    }

    public function test_body_attributes(): void {
        $doc = HTMLDocumentParser::parseString(self::SAMPLE_HTML);
        $bodyAttrs = $doc->getBodyAttributes();

        $this->assertArrayHasKey('class', $bodyAttrs);
        $this->assertEquals('main-body', $bodyAttrs['class']);
    }

    public function test_empty_fragment(): void {
        $elements = HTMLDocumentParser::parseFragment('');

        $this->assertEmpty($elements);
    }

    public function test_text_only_fragment(): void {
        // Nur Text ohne Tags wird nicht als Element geparst
        $elements = HTMLDocumentParser::parseFragment('Just plain text');

        // Text-Nodes werden nicht als Elemente zurückgegeben
        $this->assertEmpty($elements);
    }

    /** Bei Tiefe 256 hört libxml2 auf zu lesen und meldet trotzdem Erfolg. */
    public function test_deep_nesting_hides_nothing(): void {
        $link = '<a href="https://beispiel.test/%s"><b>Text</b> %1$s</a>';
        $html = '<a name="offen">' . str_repeat('<div>', 3_000) . sprintf($link, 'innen') . str_repeat('</div>', 3_000) . sprintf($link, 'danach');

        $links = array_slice(HTMLDocumentParser::querySelectorAll($html, 'a'), 1);

        $this->assertSame(['Text innen', 'Text danach'], array_map(static fn (Element $element): string => $element->getText(), $links));
        $this->assertSame('https://beispiel.test/danach', $links[1]->getAttribute('href'));
        $this->assertStringEndsWith('danach', HTMLDocumentParser::extractText($html));
        $this->assertFalse(HTMLDocumentParser::isValid($html));
    }

    public function test_content_behind_the_end_of_the_document_is_read(): void {
        $script = 'document.write("</body></html>x");';
        $html = str_replace('</body>', "<script>$script</script></body>", self::SAMPLE_HTML);
        $this->assertEquals(HTMLDocumentParser::parseString($html), HTMLDocumentParser::parseString($html . "\n"));

        $links = HTMLDocumentParser::querySelectorAll($html . '<p><a href="https://beispiel.test/">Hinweis</a></p>', 'a');
        $this->assertSame(['Link', 'Hinweis'], array_map(static fn (Element $element): string => $element->getText(), $links));

        $body = HTMLDocumentParser::parseString($html . '<p>Hinweis</p>');
        $this->assertSame('main-body', HTMLDocumentParser::querySelector($html . '<p>Hinweis</p>', 'body')?->getAttribute('class'));
        $this->assertStringContainsString('<p>Hinweis</p>', $body->render());
        // Ältere Fassungen von libxml2 beenden das Skript am ersten Endtag.
        $this->assertStringContainsString(LIBXML_VERSION >= 21400 ? $script : 'x");</script>', $body->render());
    }

    /** Je nach Fassung von libxml2 endet das Skript an einem fremden Endtag; ein Teilergebnis gibt es nie. */
    public function test_an_incomplete_tree_is_never_returned(): void {
        $html = str_repeat('<noscript><legend><script></blockquote>', 3_000) . '</script><a href="https://beispiel.test/">danach</a>';

        try {
            $this->assertCount(1, HTMLDocumentParser::querySelectorAll($html, 'a'));
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_DEPTH, $e->getKind());
        }
    }

    public function test_error_handling_of_the_caller_is_kept(): void {
        $previous = libxml_use_internal_errors(true);
        try {
            HTMLDocumentParser::parseString(self::SAMPLE_HTML);
            HTMLDocumentParser::isValid(self::SAMPLE_HTML);
            $this->assertTrue(libxml_use_internal_errors(true));
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    public function test_get_text_keeps_text_between_child_elements(): void {
        $link = HTMLDocumentParser::querySelector('<p><a href="https://beispiel.test/login">Login bei <b>Ihrer</b> Bank: hier</a></p>', 'a');

        $this->assertNotNull($link);
        $this->assertNull($link->getContent());
        $this->assertSame('Login bei Ihrer Bank: hier', $link->getText());
        $this->assertSame('Ihrer', $link->getChildren()[0]->getText());
    }

    public function test_get_text_of_built_elements_comes_from_content_and_children(): void {
        $element = Element::withChildren('p', [Element::create('b', 'fett'), Element::create('i', 'kursiv')]);

        $this->assertSame('fettkursiv', $element->getText());
        $this->assertSame('neu', $element->withContent('neu')->getText());

        $parsed = HTMLDocumentParser::parseElement('<p>vorher <b>mitte</b> nachher</p>');
        $this->assertNotNull($parsed);
        $this->assertSame('vorher mitte nachher', $parsed->withClass('x')->getText());
        $this->assertSame('mitte', $parsed->withContent(null)->appendChildren([])->getText());
    }

    /** @return array<string, array{string}> */
    public static function mixedContent(): array {
        return [
            'Text um ein Element' => ['<p>Login bei <b>Ihrer</b> Bank</p>'],
            'Leerraum zwischen Inline-Elementen' => ['<p><b>Login</b> <i>hier</i></p>'],
            'Leerraum am Rand eines Inline-Elements' => ['<p>Guten<b> <i>Tag</i></b></p>'],
            'verschachtelt' => ['<div>a <span>b <i> c </i>d</span><br>e</div>'],
            'maskierte Zeichen' => ['<p>1 &lt; 2 &amp; <b>3 &gt; 2</b> &amp;lt;</p>'],
            'Skript unter einem Element' => ['<div>vor <script>if (a && b < c) x("&lt;");</script> nach</div>'],
            'Stil unter einem Element' => ['<div><style>a > b { content: "&"; }</style></div>'],
        ];
    }

    #[DataProvider('mixedContent')]
    public function test_rendering_keeps_mixed_content(string $html): void {
        $this->assertSame($html, HTMLDocumentParser::parseElement($html)?->render());
    }

    /** Einrückung im Mischinhalt wäre sichtbarer Leerraum. */
    public function test_mixed_content_is_not_indented(): void {
        $element = HTMLDocumentParser::parseElement('<div><p>Er<b>i</b><span><i>k</i></span>a</p></div>');

        $this->assertSame("<div>\n  <p>Er<b>i</b><span><i>k</i></span>a</p>\n</div>\n", $element?->render(true));
    }

    public function test_document_rendering_keeps_text_directly_in_the_body(): void {
        $document = HTMLDocumentParser::parseString('<html><body>Guten Tag, <b>Erika</b> &amp; Max<p>Text</p></body></html>');

        $this->assertStringContainsString('Guten Tag, <b>Erika</b> &amp; Max<p>Text</p>', $document->render(false));
        $this->assertStringContainsString('Guten Tag, <b>Erika</b> &amp; Max<p>Text</p>', $document->render());
        $this->assertSame(['b', 'p'], array_map(static fn (Element $element): string => $element->getTag(), $document->getBody()));
    }

    public function test_changing_a_mixed_element_keeps_its_text(): void {
        $element = HTMLDocumentParser::parseElement('<p>vorher <b>mitte</b> nachher</p>');
        $this->assertNotNull($element);

        $changed = $element->withClass('x')->withChild(Element::create('i', '!'))->appendChildren([Element::create('u', '?')]);
        $this->assertSame('<p class="x">vorher <b>mitte</b> nachher<i>!</i><u>?</u></p>', $changed->render());
        $this->assertSame('vorher mitte nachher!?', $changed->getText());
        $this->assertSame('<p>vorher <b>mitte</b> nachher</p>', $element->render());

        $built = Element::create('p', 'Text ')->withChild(Element::create('b', 'fett'));
        $this->assertSame('<p>Text <b>fett</b></p>', $built->render());
        $this->assertSame('Text fett', $built->getText());
        $this->assertSame('Text ', $built->getContent());

        $nodes = Element::withNodes('p', ['a ', Element::create('b', 'b'), ' <c>'], ['id' => 'x']);
        $this->assertSame('<p id="x">a <b>b</b> &lt;c&gt;</p>', $nodes->render());
        $this->assertSame(['a ', 'b', ' <c>'], array_map(static fn (Element|string $node): string => is_string($node) ? $node : $node->getText(), $nodes->getNodes()));
        $this->assertNull($nodes->getContent());
        $this->assertCount(1, $nodes->getChildren());
    }

    public function test_indentation_of_the_source_is_not_content(): void {
        $list = HTMLDocumentParser::parseElement("<ul>\n  <li>eins</li>\n  <li>zwei</li>\n</ul>");

        $this->assertNotNull($list);
        $this->assertSame('<ul><li>eins</li><li>zwei</li></ul>', $list->render());
        $this->assertSame("<ul>\n  <li>eins</li>\n  <li>zwei</li>\n</ul>\n", $list->render(true));
        $this->assertCount(2, $list->getNodes());
    }

    public function test_extract_text_leaves_out_code_and_separates_blocks(): void {
        $html = '<html><head><title>Titel</title><style>.x{}</style></head><body><p>Zahlüng</p><p>an <b>Er</b>ika</p>'
            . '<script>var a = 1;</script><template>Vorlage</template>eins<br>zwei<ul><li>a</li><li>b</li></ul></body></html>';

        $this->assertSame("Titel\nZahlüng\nan Erika\neins\nzwei\na\nb", HTMLDocumentParser::extractText($html));
    }
}
