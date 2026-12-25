<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLDepthLimiterTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\HTML\{HTMLDepthLimiter, HTMLParserGuard};
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

final class HTMLDepthLimiterTest extends BaseTestCase {
    /** @return iterable<string, array{string, int, string}> */
    public static function rewritten(): iterable {
        yield 'das innerste Element macht Platz, sein Endtag entfällt' => ['<b><i><u><s>x</s></u></i></b>y', 3, '<b><i><u></u><s>x</s></i></b>y'];
        yield 'das Endtag eines geschlossenen Elements schließt, was darin offen ist' => ['<b><i><u>x</i>y</b>', 2, '<b><i></i><u>x</u>y</b>'];
        yield 'Endtags wirken nicht über eine Tabelle hinweg' => ['<b><table><i>x</b>y</table>z</b>', 2, '<b><table></table><i>xy</i>z</b>'];
        yield 'Listenpunkte schließen einander' => ['<ul><li>a<li>b<li>c<li>d</ul>', 2, '<ul><li>a<li>b<li>c<li>d</ul>'];
        yield 'Absätze schließen einander samt Formaten' => ['<p><b>a<p><b>b<p><b>c<p><b>d', 2, '<p><b>a<p><b>b<p><b>c<p><b>d'];
        yield 'leere Elemente zählen nicht' => ['<b><br><i/><img src="a"><hr/><i>x</i></b>', 2, '<b><br><i/><img src="a"><hr/><i>x</i></b>'];
        yield 'Kommentare und Skripte zählen nicht' => ['<b><!-- <i><i><i> --><script><i><i></script><i>x</i></b>', 2, '<b><!-- <i><i><i> --><script><i><i></script><i>x</i></b>'];
        yield 'Endtags ohne Anfang bleiben stehen' => ['</u></u><b></u><i>x</i></b>', 2, '</u></u><b></u><i>x</i></b>'];
        yield 'in ganzen Elementen entfallen die Starttags' => ['<b><svg><i><u>x</u></i></svg>y</b>', 2, '<b><svg>x</svg>y</b>'];
        yield 'ein ganzes Element in einem ganzen bleibt' => ['<svg><i><object>x</object></i>y</svg><i>z</i>', 2, '<svg><i></i><object>x</object>y</svg><i>z</i>'];
    }

    #[DataProvider('rewritten')]
    public function test_start_tags_beyond_the_limit(string $html, int $limit, string $expected): void {
        $this->assertSame($expected, HTMLDepthLimiter::limit($html, $limit, ['svg', 'object']));
    }

    public function test_sloppy_but_flat_html_is_left_alone(): void {
        $html = str_repeat('<p><font>x</p><ul><li>a<li><b>b</ul><table><tr><td>c<td><span>d<tr><td>e</table>', 200);

        $this->assertSame($html, HTMLDepthLimiter::limit($html, 6));
    }

    /** @return iterable<string, array{string}> */
    public static function nested(): iterable {
        yield 'Formate' => ['<b>'];
        yield 'Listen' => ['<ul><li>'];
        yield 'Absätze dazwischen' => ['<p><span>'];
        yield 'Tabellen' => ['<table><tr><td></div>'];
        yield 'leere Elemente mit Endtag des Absatzes' => ['</p><b><p><b/><dt>'];
        yield 'Rahmen' => ['</frame><p><b><frame><menu></optgroup>'];
        yield 'leere Rohtext-Elemente' => ['<title/><b></title>'];
        yield 'Endtag von plaintext' => ['</plaintext><b>'];
    }

    /** Ohne PARSEHUGE hört jede Fassung von libxml2 bei Tiefe 256 auf. */
    #[DataProvider('nested')]
    public function test_the_parser_reaches_the_end(string $tags): void {
        $html = str_repeat($tags . 'x', 1_000) . 'Ende';

        $this->assertNull($this->textOf($html), 'Ohne Begrenzung fehlt der Rest');
        $text = $this->textOf(HTMLDepthLimiter::limit($html, 200));
        $this->assertNotNull($text);
        $this->assertSame(str_repeat('x', 1_000) . 'Ende', preg_replace('/\s+/', '', $text));
    }

    /** Vor 2.14 blieb `<wbr>` für libxml2 offen: Viele in einem Absatz verschachtelten sich. */
    public function test_empty_elements_do_not_exhaust_the_depth(): void {
        $html = '<p>' . str_repeat('x<wbr>', 1_000) . '</p>Ende';

        $this->assertSame(str_repeat('x', 1_000) . 'Ende', $this->textOf(HTMLDepthLimiter::limit($html, 200)));
    }

    /** Text des Dokuments; `null`, wenn libxml2 aufgegeben hat. */
    private function textOf(string $html): ?string {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document->loadHTML($html);

            return HTMLParserGuard::aborted() ? null : $document->textContent;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
