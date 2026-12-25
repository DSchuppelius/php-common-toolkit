<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLSanitizerTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Helper\Data\HTML\{HTMLSanitizer, HTMLSanitizerPolicy};
use PHPUnit\Framework\Attributes\{DataProvider, RequiresPhp};
use Tests\Contracts\BaseTestCase;

/**
 * Was durchkommt, steht im Schema der Policy; Erwartungen ohne Markierung
 * gelten für beide Parser (libxml2 bis PHP 8.3, HTML5 ab 8.4).
 */
class HTMLSanitizerTest extends BaseTestCase {
    private HTMLSanitizer $sanitizer;

    protected function setUp(): void {
        parent::setUp();
        $this->sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText());
    }

    // ------------------------------------------------------------------
    // Schema des einfachen Editors
    // ------------------------------------------------------------------

    public function test_scripts_event_handlers_styles_and_foreign_images_are_removed(): void {
        $html = '<p onclick="alert(1)" style="color:red" class="x">Hallo <b>Welt</b><img src="https://tracker.example.test/p.gif" onerror="alert(2)"></p>'
            . '<script>alert(3)</script><style>p{display:none}</style><iframe src="https://example.test"></iframe>'
            . '<svg><a href="javascript:alert(4)">svg</a></svg><form action="https://example.test"><input name="x"></form>';

        $clean = $this->sanitizer->clean($html);

        $this->assertSame('<p>Hallo <strong>Welt</strong></p>', $clean);
        foreach (['script', 'onclick', 'onerror', 'style', 'img', 'iframe', 'svg', 'form', 'input', 'tracker', 'alert', 'class='] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $clean);
        }
    }

    public function test_formatting_lists_and_allowed_links_survive(): void {
        $clean = $this->sanitizer->clean('<p><em>kursiv</em> <i>auch</i> <u>unter</u> <strong>fett</strong></p>'
            . '<ul><li>eins</li><li>zwei<ol><li>a</li></ol></li></ul>'
            . '<p><a href="https://example.test/a?b=1&amp;c=2" target="_blank" onclick="x()">Link</a> <a href="mailto:info@example.test">Mail</a></p>');

        $this->assertStringContainsString('<em>kursiv</em> <em>auch</em> <u>unter</u> <strong>fett</strong>', $clean);
        $this->assertStringContainsString('<ul><li><p>eins</p></li><li><p>zwei</p><ol><li><p>a</p></li></ol></li></ul>', $clean);
        $this->assertStringContainsString('<a href="https://example.test/a?b=1&amp;c=2">Link</a>', $clean);
        $this->assertStringContainsString('<a href="mailto:info@example.test">Mail</a>', $clean);
        $this->assertStringNotContainsString('target', $clean);
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenLinks(): iterable {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript versteckt' => ["java\tscript:alert(1)"];
        yield 'javascript gemischt' => ['JaVaScRiPt:alert(1)'];
        yield 'javascript mit Leerzeichen davor' => [' javascript:alert(1)'];
        yield 'javascript mit Steuerzeichen davor' => ["\x01javascript:alert(1)"];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'data' => ['data:text/html;base64,PHNjcmlwdD4='];
        yield 'data groß' => ['DATA:text/html,<script>alert(1)</script>'];
        yield 'http ohne tls' => ['http://example.test/'];
        yield 'https ohne Host' => ['https:///pfad'];
        yield 'https ohne Schrägstriche' => ['https:example.test'];
        yield 'relativ' => ['/intern'];
        yield 'protokollrelativ' => ['//example.test/'];
        yield 'leeres mailto' => ['mailto:'];
        yield 'mailto ohne Adresse' => ['mailto:?subject=Hallo'];
        yield 'ohne Schema' => ['example.test'];
    }

    #[DataProvider('forbiddenLinks')]
    public function test_forbidden_link_targets_keep_only_their_text(string $href): void {
        $clean = $this->sanitizer->clean('<p>vor <a href="' . htmlspecialchars($href) . '">Text</a> nach</p>');

        $this->assertSame('<p>vor Text nach</p>', $clean);
        $this->assertFalse(HTMLSanitizer::allowsHref($href));
    }

    /** @return iterable<string, array{string}> */
    public static function encodedJavascript(): iterable {
        yield 'dezimal' => ['&#106;avascript:alert(1)'];
        yield 'hexadezimal' => ['&#x6A;avascript:alert(1)'];
        yield 'ohne Semikolon' => ['&#106avascript:alert(1)'];
        yield 'Tab als Entity' => ['java&#9;script:alert(1)'];
        yield 'Zeilenumbruch als Entity' => ['java&#10;script:alert(1)'];
        yield 'Doppelpunkt als Entity' => ['javascript&#58;alert(1)'];
        yield 'Doppelpunkt benannt' => ['javascript&colon;alert(1)'];
        yield 'führende Leerzeichen' => ['&#32;&#32;javascript:alert(1)'];
    }

    #[DataProvider('encodedJavascript')]
    public function test_javascript_hidden_behind_entities_is_no_link(string $href): void {
        $clean = $this->sanitizer->clean('<p><a href="' . $href . '">Text</a></p>');

        $this->assertSame('<p>Text</p>', $clean);
    }

    public function test_event_handler_attributes_never_survive(): void {
        $clean = $this->sanitizer->clean('<p ONCLICK="a()"><strong onmouseover="b()">fett</strong> <a href="https://example.test" onfocus="c()" autofocus>Link</a></p>'
            . '<ul onload="d()"><li onclick="e()">Punkt</li></ul>');

        $this->assertSame('<p><strong>fett</strong> <a href="https://example.test">Link</a></p><ul><li><p>Punkt</p></li></ul>', $clean);
    }

    public function test_nested_svg_and_math_are_dropped_with_their_content(): void {
        $html = '<svg><foreignObject><p><a href="https://example.test">innen</a></p></foreignObject></svg>'
            . '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)></style></mglyph></table></mtext></math>'
            . '<p>bleibt</p>';

        $this->assertSame('<p>bleibt</p>', $this->sanitizer->clean($html));
    }

    public function test_comments_never_produce_markup(): void {
        $clean = $this->sanitizer->clean('<p>a<!-- <script>alert(1)</script> -->b</p><!--><img src=x onerror=alert(2)>-->'
            . '<!-- --!><img src=x onerror=alert(3)>-->');

        $this->assertStringStartsWith('<p>ab</p>', $clean);
        $this->assertStringNotContainsString('<img', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertDoesNotMatchRegularExpression('/<(?!\/?(p|br|strong|em|u|ul|ol|li|a)[ >])/', $clean);
    }

    public function test_cdata_never_produces_markup(): void {
        $clean = $this->sanitizer->clean('<p>a<![CDATA[<script>alert(1)</script>]]>b</p>');

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringStartsWith('<p>a', $clean);
        $this->assertStringEndsWith('b</p>', $clean);
    }

    public function test_unclosed_tags_are_closed_or_dropped(): void {
        $this->assertSame('<p>offen <strong>fett</strong></p>', $this->sanitizer->clean('<p>offen <b>fett'));
        $this->assertSame('<p><a href="https://example.test">ohne Ende</a></p>', $this->sanitizer->clean('<a href="https://example.test">ohne Ende'));

        foreach (['<p>x</p><img src=x onerror=alert(1)', '<p>x</p><script>alert(1)', '<scr<script>ipt>alert(1)</script>', '<p>x<a href="javascript:alert(1)'] as $html) {
            $clean = $this->sanitizer->clean($html);
            $this->assertDoesNotMatchRegularExpression('/<(?!\/?(p|br|strong|em|u|ul|ol|li|a)[ >])/', $clean, $html);
            $this->assertStringNotContainsString('javascript', $clean, $html);
        }
    }

    public function test_links_never_nest(): void {
        $clean = $this->sanitizer->clean('<a href="https://aussen.example.test"><b>vor <a href="https://innen.example.test">innen</a> nach</b></a>');

        $this->assertDoesNotMatchRegularExpression('#<a [^>]*>(?:(?!</a>).)*<a #s', $clean);
        $this->assertStringContainsString('innen', $clean);
        $this->assertStringContainsString('nach', $clean);
    }

    public function test_output_is_escaped_and_rebuilt(): void {
        $clean = $this->sanitizer->clean('<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; "zitiert"</p><p><a href="https://example.test/?q=&quot;&gt;&lt;script&gt;">x</a></p>');

        $this->assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; "zitiert"</p><p><a href="https://example.test/?q=&quot;&gt;&lt;script&gt;">x</a></p>', $clean);
    }

    public function test_overlong_link_target_keeps_only_its_text(): void {
        $href = 'https://example.test/' . str_repeat('a', 2048);

        $this->assertSame('<p>Text</p>', $this->sanitizer->clean('<p><a href="' . $href . '">Text</a></p>'));
        $this->assertTrue(HTMLSanitizer::allowsHref(substr($href, 0, 2048)));
    }

    public function test_loose_text_and_headings_become_paragraphs(): void {
        $this->assertSame('<p>lose</p><p>Titel</p><p>Zeile<br>zwei</p>', $this->sanitizer->clean('lose<h1>Titel</h1><div>Zeile<br>zwei</div>'));
    }

    public function test_block_inside_inline_content_becomes_a_line(): void {
        $this->assertSame('<p>a<br>b<br>c<br>d</p>', $this->sanitizer->clean('<span>a<div>b</div><div>c</div>d</span>'));
    }

    public function test_loose_content_in_lists_becomes_items_and_nested_lists_join_the_previous_item(): void {
        $this->assertSame(
            '<ul><li><p>a</p></li><li><p> lose </p></li><li><p>b</p><ul><li><p>c</p></li></ul></li></ul>',
            $this->sanitizer->clean('<ul> <li>a</li> lose <li>b</li><ul><li>c</li></ul></ul>'),
        );
    }

    public function test_indentation_between_blocks_leaves_no_empty_paragraph(): void {
        $this->assertSame('<p>a</p><p>b</p>', $this->sanitizer->clean("\n  <div>a</div>\n  <span></span>\n  <p>b</p>\n"));
    }

    public function test_nothing_left_means_empty(): void {
        $this->assertSame('', $this->sanitizer->clean('<p> </p><img src="https://example.test/a.png"><script>x</script>'));
        $this->assertSame('', $this->sanitizer->clean('<p>&nbsp;</p><br><br>'));
        $this->assertSame('', $this->sanitizer->clean(null));
        $this->assertSame('', $this->sanitizer->clean("  \n "));
    }

    public function test_unicode_nbsp_nul_and_invalid_utf8(): void {
        $this->assertSame('<p>ä € 😀 a&nbsp;b</p>', $this->sanitizer->clean("<p>ä € 😀 a\u{00A0}b</p>"));
        $this->assertSame('<p>ab</p>', $this->sanitizer->clean("<p>a\0b</p>"));
        $this->assertSame("<p>x\u{FFFD}y</p>", $this->sanitizer->clean("<p>x\xFFy</p>"));
    }

    // ------------------------------------------------------------------
    // Grenzen
    // ------------------------------------------------------------------

    public function test_oversized_input_is_refused(): void {
        try {
            $this->sanitizer->clean(str_repeat('a', 1024 * 1024 + 1));
            $this->fail('Byte-Grenze muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $e->getKind());
            $this->assertSame(1024 * 1024, $e->getLimit());
            $this->assertSame(1024 * 1024 + 1, $e->getActual());
        }
    }

    public function test_too_many_tags_are_refused(): void {
        try {
            $this->sanitizer->clean(str_repeat('<b>x</b>', 60000));
            $this->fail('Tag-Grenze muss werfen');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_STRUCTURE, $e->getKind());
            $this->assertSame(50000, $e->getLimit());
        }
    }

    public function test_limits_come_from_the_policy(): void {
        $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(maxBytes: 20, maxTags: 4));

        $this->assertSame('<p><strong>x</strong></p>', $sanitizer->clean('<p><b>x</b></p>'));

        $this->expectException(DocumentLimitExceededException::class);
        $sanitizer->clean('<p><b>x</b></p><p>y</p>');
    }

    public function test_deep_nesting_continues_as_text_without_dropped_content(): void {
        $html = str_repeat('<b>', 300) . 'tief<script>geheim</script><i>er</i>' . str_repeat('</b>', 300) . '<p>danach</p>';

        $clean = $this->sanitizer->clean($html);

        $this->assertLessThanOrEqual(40, substr_count($clean, '<strong>'));
        $this->assertStringContainsString('tiefer', $clean);
        $this->assertStringNotContainsString('geheim', $clean);
        $this->assertStringEndsWith('<p>danach</p>', $clean, 'Inhalt hinter tiefer Verschachtelung geht nicht verloren');
    }

    /** Der erste Teil liest sich wie ein ganzes Dokument; dahinter hängen Mailprogramme Hinweise an. */
    public function test_text_behind_the_end_of_a_document_is_kept(): void {
        $html = '<html><body><p>Text</p></body></html><p>Hinweis</p></BODY ></html>Ende';

        $this->assertSame('<p>Text</p><p>Hinweis</p><p>Ende</p>', $this->sanitizer->clean($html));
        // Mit so vielen Tags liest libxml2 auch ab PHP 8.4.
        $this->assertSame('<p>Text</p><p>Hinweis</p><p>Ende</p>', $this->sanitizer->clean(str_repeat('<svg></svg>', 600) . $html));
    }

    /** libxml2 hört ab 2.14 trotz PARSEHUGE bei Tiefe 2048 auf zu lesen. */
    public function test_nothing_is_lost_behind_extreme_nesting(): void {
        foreach (['<b>' => '</b>', '<svg></svg><div>' => '</div>', '<ul><li>' => '</li></ul>'] as $open => $close) {
            $clean = $this->sanitizer->clean('<p>davor</p>' . str_repeat($open, 3_000) . 'tief<script>geheim</script>' . str_repeat($close, 3_000) . '<p>danach</p>');

            $this->assertStringStartsWith('<p>davor</p>', $clean, $open);
            $this->assertStringContainsString('tief', $clean, $open);
            $this->assertStringNotContainsString('geheim', $clean, $open);
            $this->assertStringEndsWith('<p>danach</p>', $clean, $open);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function deeplyNested(): iterable {
        yield 'Formate' => ['<b>', 49_000];
        yield 'Container' => ['<div>', 49_000];
        yield 'Tabellen' => ['<table><tr><td>', 16_000];
        yield 'Listen' => ['<ul><li>', 24_000];
        yield 'mit fremden Endtags' => ['<ul></x><li></x>', 6_000];
        yield 'mit Endtags außer Reichweite' => ['<div><table><tr><td></div>', 9_900];
    }

    #[DataProvider('deeplyNested')]
    public function test_deep_nesting_costs_linear_time(string $tags, int $times): void {
        $clean = self::assertLinearTime($times, static fn (int $n): string => str_repeat($tags, $n) . 'tief<script>geheim</script>', $this->sanitizer->clean(...));

        $this->assertStringContainsString('tief', $clean);
        $this->assertStringNotContainsString('geheim', $clean);
    }

    /** @return iterable<string, array{callable(int): string, int}> */
    public static function costlyForParsers(): iterable {
        $formats = implode('', array_map(static fn (int $i): string => "<b x=$i>", range(1, 900)));
        yield 'Formate, die jeder Absatz wieder öffnet' => [static fn (int $n): string => '<p>' . $formats . '</p>' . str_repeat('<p>x', $n), 4_000];
        yield 'Endtags außer Reichweite' => [static fn (int $n): string => str_repeat('<ul><li><object></li></ul></object>', $n), 8_000];
        yield 'Endtags im Kommentar' => [static fn (int $n): string => str_repeat('<ul><li><!--</li></ul>-->', $n), 9_000];
        yield 'Endtags in CDATA' => [static fn (int $n): string => str_repeat('<ul><li><svg><![CDATA[></svg></li></ul>]]>', $n), 6_000];
        yield 'viele Attribute' => [static fn (int $n): string => '<p' . implode('', array_map(static fn (int $i): string => " a$i", range(1, $n))) . '>x</p>', 60_000];
        yield 'Endtags ohne Ende' => [static fn (int $n): string => '<p>x' . str_repeat('</p', $n), 45_000];
        yield 'Dokumentende ohne Ende' => [static fn (int $n): string => str_repeat('<svg></svg>', 1_001) . str_repeat('</body ', $n), 45_000];
        yield 'Endtags, die eine Tabelle aufhält' => [static fn (int $n): string => '<b><table>' . str_repeat('<span>', $n) . str_repeat('</b>', $n), 24_000];
        yield 'Taganfänge in einem Namen' => [static fn (int $n): string => str_repeat('<abcdefghijklmnopqr', $n), 49_000];
        yield 'Taganfänge in einem Attribut' => [static fn (int $n): string => '<a b="' . str_repeat('<a b=\'>', $n), 49_000];
    }

    /** @param callable(int): string $html */
    #[DataProvider('costlyForParsers')]
    public function test_input_built_against_the_parsers_costs_linear_time(callable $html, int $times): void {
        self::assertLinearTime($times, $html, $this->sanitizer->clean(...));
    }

    public function test_many_attributes_keep_the_element_and_the_text(): void {
        $many = implode('', array_map(static fn (int $i): string => " data-a$i=\"v>$i\"", range(1, 190)));

        $this->assertSame('<p><a href="https://example.test/">Text</a> danach</p>', $this->sanitizer->clean("<p$many><a$many href=\"https://example.test/\">Text</a> danach</p>"));
        // Ein Vergleich im Skript sieht wie ein Taganfang aus; der Text dahinter bleibt.
        $this->assertSame('<p>davor</p><p>danach</p>', $this->sanitizer->clean('<p>davor</p><script>for (i = 0; i <n; i++) {' . str_repeat(' x = y ;', 400) . '}</script><p>danach</p>'));
        $this->assertSame('<p>davor</p><p>danach</p>', $this->sanitizer->clean('<p>davor</p><!-- a <b ' . str_repeat(' x-- y', 400) . ' --><p>danach</p>'));
    }

    /** Knapp an der Tiefengrenze lesen beide Parser denselben Text, in der Reihenfolge der Eingabe. */
    public function test_flattened_text_keeps_its_order(): void {
        foreach ([1, 2, 3, 40] as $maxDepth) {
            $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(maxDepth: $maxDepth));
            $html = str_repeat('<b>', $maxDepth) . 'a<i>b<u>c</u><!-- x --><em>d<svg>e</svg></em>f</i>g' . str_repeat('</b>', $maxDepth) . 'h';

            $this->assertSame('abcdfgh', strip_tags($sanitizer->clean($html)), "maxDepth $maxDepth");
        }
    }

    public function test_depth_limit_comes_from_the_policy(): void {
        $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(maxDepth: 3));

        $this->assertSame('<p><strong><em>abc</em></strong></p>', $sanitizer->clean('<p><b><i>a<u>b<b>c</b></u></i></b></p>'));
    }

    // ------------------------------------------------------------------
    // Eigene Policies
    // ------------------------------------------------------------------

    public function test_policy_can_allow_more_schemes_headings_and_quotes(): void {
        $policy = HTMLSanitizerPolicy::richText()->with(
            blocks: ['h2'],
            containers: ['blockquote'],
            linkSchemes: ['https', 'http', 'tel'],
            attributes: ['a' => ['title' => HTMLSanitizerPolicy::TEXT], 'blockquote' => ['cite' => HTMLSanitizerPolicy::URL]],
        );

        $clean = (new HTMLSanitizer($policy))->clean('<h2>Titel</h2><blockquote cite="http://example.test/q" class="x"><p>Zitat</p></blockquote>'
            . '<p><a href="http://example.test" title="Seite">http</a> <a href="tel:+4930123">Tel</a> <a href="mailto:x@example.test">Mail</a></p>');

        $this->assertSame('<h2>Titel</h2><blockquote cite="http://example.test/q"><p>Zitat</p></blockquote>'
            . '<p><a href="http://example.test" title="Seite">http</a> <a href="tel:+4930123">Tel</a> Mail</p>', $clean);
    }

    public function test_attribute_rules_check_each_value(): void {
        $policy = new HTMLSanitizerPolicy(attributes: [
            'p' => ['dir' => ['ltr', 'rtl'], 'title' => HTMLSanitizerPolicy::TEXT, 'lang' => static fn (string $value): bool => preg_match('/^[a-z]{2}$/', $value) === 1],
            'a' => ['rel' => ['nofollow']],
        ]);
        $sanitizer = new HTMLSanitizer($policy);

        $this->assertSame('<p dir="rtl" title="Hinweis" lang="de">a</p>', $sanitizer->clean('<p dir="RTL" title="Hinweis" lang="de" style="x">a</p>'));
        $this->assertSame('<p>a</p>', $sanitizer->clean("<p dir=\"down\" title=\"zwei\nZeilen\" lang=\"deu\">a</p>"));
        $this->assertSame('<p><a href="https://example.test">x</a></p>', $sanitizer->clean('<p><a href="https://example.test" rel="opener">x</a></p>'));
    }

    public function test_without_line_breaks_a_break_becomes_a_space(): void {
        $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(lineBreaks: false));

        $this->assertSame('<p>a b</p>', $sanitizer->clean('<p>a<br>b</p>'));
    }

    public function test_without_lists_items_become_lines(): void {
        $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(lists: []));

        $this->assertSame('<p>a<br>b</p>', $sanitizer->clean('<ul><li>a</li><li>b</li></ul>'));
    }

    public function test_without_link_schemes_links_keep_only_their_text(): void {
        $sanitizer = new HTMLSanitizer(HTMLSanitizerPolicy::richText()->with(linkSchemes: []));

        $this->assertSame('<p>Text</p>', $sanitizer->clean('<p><a href="https://example.test">Text</a></p>'));
    }

    public function test_default_sanitizer_uses_the_rich_text_policy(): void {
        $this->assertSame($this->sanitizer->clean('<p><b>x</b> <a href="https://example.test">y</a></p>'), (new HTMLSanitizer)->clean('<p><b>x</b> <a href="https://example.test">y</a></p>'));
    }

    // ------------------------------------------------------------------
    // Linkziel-Prüfung
    // ------------------------------------------------------------------

    public function test_allows_href_accepts_the_schema_of_the_editor(): void {
        $this->assertTrue(HTMLSanitizer::allowsHref('https://example.test'));
        $this->assertTrue(HTMLSanitizer::allowsHref('HTTPS://example.test/pfad?x=1#y'));
        $this->assertTrue(HTMLSanitizer::allowsHref('  https://example.test  '));
        $this->assertTrue(HTMLSanitizer::allowsHref('mailto:info@example.test?subject=Hallo%20Welt'));
        $this->assertFalse(HTMLSanitizer::allowsHref(null));
        $this->assertFalse(HTMLSanitizer::allowsHref('https://example.test/a b'));
        $this->assertFalse(HTMLSanitizer::allowsHref('https://example.test/', [], 2048));
        $this->assertFalse(HTMLSanitizer::allowsHref('https://example.test/', ['https'], 10));
    }

    public function test_allows_href_refuses_invisible_characters_and_user_info(): void {
        foreach (["\u{00A0}", "\u{2028}", "\u{3000}", "\u{200B}", "\u{202E}", "\u{FEFF}", "\u{0085}", "\xFF"] as $hidden) {
            $this->assertFalse(HTMLSanitizer::allowsHref("https://exa{$hidden}mple.test/"), bin2hex($hidden));
            $this->assertFalse(HTMLSanitizer::allowsHref("https://example.test/{$hidden}x"), bin2hex($hidden));
        }
        foreach (['https://user:pw@evil.test/', 'https://bank.test@evil.test', 'https://@evil.test/', 'http://a@b.test?x'] as $href) {
            $this->assertFalse(HTMLSanitizer::allowsHref($href, ['https', 'http']), $href);
        }

        // Kein Benutzer im Host, sondern ein Zeichen im Pfad, in der Abfrage oder im Anker.
        foreach (['https://example.test/@name', 'https://example.test?mail=a@b.test', 'https://example.test#a@b', 'https://example.test/größe/€'] as $href) {
            $this->assertTrue(HTMLSanitizer::allowsHref($href), $href);
        }
        $this->assertTrue(HTMLSanitizer::allowsHref('ftp://user@files.test/x', ['ftp']));
        $this->assertTrue(HTMLSanitizer::allowsHref('mailto:info@example.test'));
    }

    public function test_allows_href_never_allows_script_schemes_even_when_listed(): void {
        $this->assertFalse(HTMLSanitizer::allowsHref('javascript:alert(1)', ['javascript']));
        $this->assertFalse(HTMLSanitizer::allowsHref('data:text/plain,x', ['data']));
        $this->assertTrue(HTMLSanitizer::allowsHref('tel:+4930123', ['tel']));
        $this->assertTrue(HTMLSanitizer::allowsHref('http://example.test', ['HTTP']));
    }

    // ------------------------------------------------------------------
    // Parserunterschiede
    // ------------------------------------------------------------------

    #[RequiresPhp('>=8.4')]
    public function test_html5_parser_knows_all_named_entities_and_drops_cdata_as_comment(): void {
        $this->assertSame('<p>★ →</p>', $this->sanitizer->clean('<p>&bigstar; &rarr;</p>'));
        $this->assertSame('<p>ab</p>', $this->sanitizer->clean('<p>a<![CDATA[x]]>b</p>'));
        // Das verirrte </p> legt im HTML5-Baum einen leeren Absatz an; leere Absätze bleiben (Leerzeile im Editor).
        $this->assertSame('<p>a</p><p>b</p><p>c</p><p></p>', $this->sanitizer->clean('<p>a<div>b</div>c</p>'));
    }

    #[RequiresPhp('<8.4')]
    public function test_libxml2_reads_entities_and_cdata_by_its_tokenizer(): void {
        // Ab libxml2 2.14 liest der Tokenizer nach HTML5 (alle Entitäten, CDATA als Kommentar);
        // der Baumaufbau bleibt der alte.
        if (LIBXML_VERSION >= 21400) {
            $this->assertSame('<p>★ →</p>', $this->sanitizer->clean('<p>&bigstar; &rarr;</p>'));
            $this->assertSame('<p>ab</p>', $this->sanitizer->clean('<p>a<![CDATA[x]]>b</p>'));
        } else {
            $this->assertSame('<p>&amp;bigstar; →</p>', $this->sanitizer->clean('<p>&bigstar; &rarr;</p>'));
            $this->assertSame('<p>a&lt;![CDATA[x]]&gt;b</p>', $this->sanitizer->clean('<p>a<![CDATA[x]]>b</p>'));
        }
        $this->assertSame('<p>a</p><p>b</p><p>c</p>', $this->sanitizer->clean('<p>a<div>b</div>c</p>'));
    }
}
