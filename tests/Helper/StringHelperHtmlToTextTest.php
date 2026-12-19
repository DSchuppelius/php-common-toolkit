<?php
/*
 * Created on   : Mon Oct 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StringHelperHtmlToTextTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\StringHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class StringHelperHtmlToTextTest extends BaseTestCase {
    public function test_empty_and_null_give_empty_string(): void {
        $this->assertSame('', StringHelper::htmlToText(null));
        $this->assertSame('', StringHelper::htmlToText(''));
        $this->assertSame('', StringHelper::htmlToText('<p>&nbsp;</p>'));
    }

    public function test_outlook_mail_keeps_lines_and_decodes_entities(): void {
        $html = "<html><head><style>p{margin:0}</style></head><body lang=DE>\r\n"
            . "<p class=MsoNormal>Hallo Simone,<o:p></o:p></p>\r\n"
            . "<p class=MsoNormal><o:p>&nbsp;</o:p></p>\r\n"
            . "<p class=MsoNormal>sorry,&nbsp;war durchgerutscht &amp; ist &uuml;berwiesen.</p>\r\n"
            . "<p class=MsoNormal>Gru&szlig; Ralph</p>\r\n</body></html>";

        $this->assertSame("Hallo Simone,\n\nsorry, war durchgerutscht & ist überwiesen.\nGruß Ralph", StringHelper::htmlToText($html));
    }

    public function test_gmail_divs_breaks_and_rules_become_lines(): void {
        $html = '<div dir="ltr">Hallo<div><br></div><div>Zeile 2<br>Zeile 3</div><hr>Fuß</div>';

        $this->assertSame("Hallo\n\nZeile 2\nZeile 3\n\nFuß", StringHelper::htmlToText($html));
    }

    public function test_lists_get_dashes_and_table_cells_a_space(): void {
        $html = '<p>Beton &amp; Stahl</p><ul><li>Decke</li><li>Wände</li></ul>'
            . '<table><tr><td>Tel.</td><td>+49 30 1</td></tr><tr><th>Fax</th><td>+49 30 2</td></tr></table>';

        $this->assertSame("Beton & Stahl\n\n- Decke\n- Wände\nTel. +49 30 1\nFax +49 30 2", StringHelper::htmlToText($html));
    }

    public function test_invisible_blocks_and_comments_disappear(): void {
        $html = '<head><title>x</title></head><!-- intern --><p>Sichtbar</p><script>alert(1)</script><style>.a{}</style><template><p>nie</p></template>';

        $this->assertSame('Sichtbar', StringHelper::htmlToText($html));
    }

    public function test_source_line_breaks_are_whitespace_like_in_a_browser(): void {
        $this->assertSame('Zeile eins zwei', StringHelper::htmlToText("<p>Zeile\n  eins\r\n\tzwei</p>"));
        $this->assertSame('ohne Tags', StringHelper::htmlToText("ohne\nTags"));
    }

    public function test_tags_are_stripped_before_entities_are_decoded(): void {
        $this->assertSame('Code: <b>fett</b> & "zitiert"', StringHelper::htmlToText('<p>Code: &lt;b&gt;fett&lt;/b&gt; &amp; &quot;zitiert&quot;</p>'));
    }

    public function test_more_than_one_blank_line_collapses(): void {
        $this->assertSame("a\n\nb", StringHelper::htmlToText('<p>a</p><p>&nbsp;</p><p>&nbsp;</p><br><br><p>b</p>'));
        $this->assertSame("a\nb", StringHelper::htmlToText("<div>a</div>\n<div>b</div>"));
    }

    public function test_unicode_spaces_collapse_within_a_line(): void {
        $this->assertSame('ein zwei drei', StringHelper::htmlToText("<p>ein\u{00A0}\u{00A0}zwei\u{202F} drei</p>"));
    }

    // ------------------------------------------------------------------
    // Linkziele und Absätze als Leerzeile (2.21.0)
    // ------------------------------------------------------------------

    public function test_without_options_links_and_paragraphs_stay_as_before(): void {
        $html = '<p>Siehe <a href="https://example.test/x">Seite</a></p><p>Zwei</p>';

        $this->assertSame("Siehe Seite\nZwei", StringHelper::htmlToText($html));
    }

    public function test_link_targets_follow_the_link_text(): void {
        $html = '<p>Siehe <a href="https://example.test/x?a=1&amp;b=2" title="t">Seite</a> oder <a href="mailto:info@example.test">Mail</a>.</p>';

        $this->assertSame('Siehe Seite (https://example.test/x?a=1&b=2) oder Mail (info@example.test).', StringHelper::htmlToText($html, linkTargets: true));
    }

    public function test_empty_link_text_shows_only_the_target(): void {
        $this->assertSame('Logo: https://example.test/', StringHelper::htmlToText('Logo: <a href="https://example.test/"><img src="x.png"></a>', true));
        $this->assertSame('info@example.test', StringHelper::htmlToText('<a href="mailto:info@example.test"> </a>', true));
    }

    public function test_link_text_equal_to_target_or_href_stands_once(): void {
        $this->assertSame('https://example.test/x', StringHelper::htmlToText('<a href="https://example.test/x">https://example.test/x</a>', true));
        $this->assertSame('info@example.test', StringHelper::htmlToText('<a href="mailto:info@example.test">info@example.test</a>', true));
        $this->assertSame('mailto:info@example.test', StringHelper::htmlToText('<a href="mailto:info@example.test">mailto:info@example.test</a>', true));
        $this->assertSame('https://example.test/a b', StringHelper::htmlToText('<a href="https://example.test/a b">https://example.test/a b</a>', true), 'Ungültiges Ziel: nur der Text');
    }

    public function test_mailto_targets_lose_their_scheme_and_are_percent_decoded(): void {
        $html = '<a href="MAILTO:max.muster%40example.test?subject=Hallo%20Welt">schreiben</a>';

        $this->assertSame('schreiben (max.muster@example.test?subject=Hallo Welt)', StringHelper::htmlToText($html, true));
    }

    /** @return array<string, array{string}> */
    public static function linkTargetsNeverShownProvider(): array {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript groß mit Tab-Entity' => ['JAVA&#x09;SCRIPT:alert(1)'],
            'javascript benannt' => ['javascript&colon;alert(1)'],
            'data' => ['data:text/html;base64,PHNjcmlwdD4='],
            'vbscript' => ['vbscript:msgbox(1)'],
            'ftp' => ['ftp://example.test/datei'],
            'tel' => ['tel:+4930123'],
            'relativ' => ['/intern'],
            'Anker' => ['#oben'],
            'https ohne Host' => ['https:///pfad'],
            'mailto ohne Adresse' => ['mailto:?subject=x'],
        ];
    }

    #[DataProvider('linkTargetsNeverShownProvider')]
    public function test_only_http_https_and_mailto_targets_are_shown(string $href): void {
        $this->assertSame('vor Text nach', StringHelper::htmlToText('<p>vor <a href="' . $href . '">Text</a> nach</p>', true));
    }

    public function test_http_targets_are_shown_and_whitespace_in_the_target_is_dropped_like_in_a_browser(): void {
        $this->assertSame('Seite (http://example.test/)', StringHelper::htmlToText('<a href="http://example.test/">Seite</a>', true));
        $this->assertSame('Seite (https://example.test/lang)', StringHelper::htmlToText("<a href=\" https://example.test/la\nng \">Seite</a>", true));
    }

    public function test_link_markup_variants(): void {
        $this->assertSame('Seite (https://example.test/)', StringHelper::htmlToText("<A HREF='https://example.test/'>Seite</A >", true));
        $this->assertSame('Seite (https://example.test/)', StringHelper::htmlToText('<a href=https://example.test/ class=x>Seite</a>', true));
        $this->assertSame('Seite (https://example.test/)', StringHelper::htmlToText('<a title="a > b" href="https://example.test/">Seite</a>', true));
        $this->assertSame('Seite', StringHelper::htmlToText('<a data-href="https://example.test/">Seite</a>', true));
        $this->assertSame('kurz Seite (https://example.test/)', StringHelper::htmlToText('<abbr title="x">kurz</abbr> <a href="https://example.test/">Seite</a>', true));
        $this->assertSame('ohne Ende (https://example.test/)', StringHelper::htmlToText('<a href="https://example.test/">ohne Ende', true));
        // Links schachteln nicht: der zweite beendet den ersten.
        $this->assertSame('a (https://eins.example.test/)b (https://zwei.example.test/)c', StringHelper::htmlToText('<a href="https://eins.example.test/">a<a href="https://zwei.example.test/">b</a>c</a>', true));
    }

    public function test_link_target_with_markup_characters_stays_text(): void {
        $this->assertSame('x (https://example.test/?q=<b>&lt;)', StringHelper::htmlToText('<a href="https://example.test/?q=&lt;b&gt;&amp;lt;">x</a>', true));
    }

    public function test_paragraphs_are_separated_by_a_blank_line(): void {
        $html = '<p>Hallo,</p><p>zweiter Absatz<br>mit Umbruch.</p><div>Gruß</div>';

        $this->assertSame("Hallo,\n\nzweiter Absatz\nmit Umbruch.\n\nGruß", StringHelper::htmlToText($html, blankLineBetweenParagraphs: true));
    }

    public function test_paragraphs_inside_list_items_separate_only_lines(): void {
        $html = '<p>Intro</p><ul><li><p>a</p></li><li><p>b1</p> <p>b2</p></li><li><p>c</p><ol><li><p>c1</p></li></ol>c2</li></ul><p>Ende</p>';

        $this->assertSame("Intro\n\n- a\n- b1\nb2\n- c\n- c1\nc2\nEnde", StringHelper::htmlToText($html, false, true));
    }

    public function test_list_items_without_end_tags_still_count_as_items(): void {
        $this->assertSame("- a\n- b\nnach", StringHelper::htmlToText('<ul><li><p>a</p><li><p>b</p></ul><p>nach</p>', false, true));
    }

    public function test_text_part_of_rich_text_keeps_lists_and_link_targets(): void {
        $html = '<p>Intro</p><ul><li><p>a</p></li><li><p>b</p></li></ul><p>Siehe <a href="https://example.test/x">Seite</a> oder <a href="mailto:info@example.test">Mail</a></p>';

        $text = StringHelper::htmlToText($html, true, true);

        $this->assertSame("Intro\n\n- a\n- b\nSiehe Seite (https://example.test/x) oder Mail (info@example.test)", $text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adversarialLinkProvider(): array {
        return [
            '<a ohne >' => ['<a '],
            '<a> ohne Ende' => ['<a>'],
            'Link ohne </a>' => ['<a href="https://example.test/">'],
            'Anführungszeichen ohne Ende' => ['<a href="'],
            '</abbr> statt </a>' => ['<a href=https://example.test/>x</abbr>'],
            'Absätze im Listenpunkt' => ['<li><p>x</p>'],
            'Listen ohne Ende' => ['<ul><li>'],
        ];
    }

    /**
     * Mit beiden Optionen bleibt die Laufzeit linear; quadratisch bräuchte
     * 1 MB hier Minuten. Die Grenze lässt Xdebug und langsamen Maschinen Luft.
     */
    #[DataProvider('adversarialLinkProvider')]
    public function test_runtime_stays_linear_with_link_targets_and_blank_lines(string $unit): void {
        $html = str_repeat($unit, intdiv(1_000_000, strlen($unit)));
        $start = microtime(true);
        StringHelper::htmlToText($html, true, true);
        $seconds = microtime(true) - $start;

        $this->assertLessThan(8.0, $seconds, sprintf('%d Byte brauchten %.2f s', strlen($html), $seconds));
    }

    // ------------------------------------------------------------------
    // Nicht geschlossene Blöcke: Ergebnis wie bisher, Laufzeit linear (2.17.1)
    // ------------------------------------------------------------------

    public function test_unclosed_blocks_keep_their_previous_result(): void {
        // Ohne Endtag bleibt der Block stehen (wie der frühere reguläre Ausdruck); nur das Tag fällt weg.
        $this->assertSame("Hallo\nbody{}", StringHelper::htmlToText('<p>Hallo</p><style>body{}'));
        $this->assertSame('b', StringHelper::htmlToText('<style>a</style><style>b'));
        // Ein geschlossener Block hinter einem offenen wird trotzdem entfernt.
        $this->assertSame('x z', StringHelper::htmlToText('<style>x <script>y</script> z'));
        $this->assertSame('Text', StringHelper::htmlToText('<STYLE type="text/css">p{}</Style  >Text'));
        $this->assertSame("Kopf\nText", StringHelper::htmlToText('<header>Kopf</header> Text'), '<header> ist kein <head>, bleibt also stehen');
        $this->assertSame('a b', StringHelper::htmlToText('a <!-- weg --> b'));
        $this->assertSame("a\n- b", StringHelper::htmlToText('a<ul><li class="x">b</li></ul>'));
        $this->assertSame("a\nb", StringHelper::htmlToText('a<br class="x"/>b'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adversarialProvider(): array {
        return [
            '<style> ohne Endtag, wiederholt' => ['<style>a'],
            '<script> ohne Endtag, wiederholt' => ['<script>'],
            '<style ohne >' => ['<style '],
            'Kommentar ohne Ende' => ['<!--'],
            '<li ohne >' => ['<li '],
        ];
    }

    /**
     * Bis 2.17.0 quadratisch: 125 KB wiederholter <style> ohne Endtag brauchten
     * 1,1 s, 1 MB in der App rund 80 s. Linear sind es hier Bruchteile davon;
     * die Grenzen lassen langsamen CI-Maschinen viel Luft.
     */
    #[DataProvider('adversarialProvider')]
    public function test_runtime_stays_linear_for_unclosed_constructs(string $unit): void {
        foreach ([1_000_000 => 3.0, 4_000_000 => 10.0] as $bytes => $limit) {
            $html = str_repeat($unit, intdiv($bytes, strlen($unit)));
            $start = microtime(true);
            StringHelper::htmlToText($html);
            $seconds = microtime(true) - $start;

            $this->assertLessThan($limit, $seconds, sprintf('%d Byte brauchten %.2f s', strlen($html), $seconds));
        }
    }
}
