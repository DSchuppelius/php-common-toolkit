<?php
/*
 * Created on   : Mon Dec 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FeedParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\Feed\Feed;
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Parsers\FeedParser;
use Tests\Contracts\BaseTestCase;

class FeedParserTest extends BaseTestCase {
    private const RSS = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/">
  <channel>
    <title>Steuer &amp; Recht</title>
    <link>https://beispiel.test/</link>
    <item>
      <title><![CDATA[Neue <b>Frist</b> für die Erklärung]]></title>
      <link>https://beispiel.test/frist</link>
      <guid isPermaLink="false">frist-2026</guid>
      <description><![CDATA[<p>Die Frist   verschiebt sich&nbsp;auf den <a href="https://beispiel.test">31.&nbsp;Juli</a>.</p><script>alert(1)</script>]]></description>
      <pubDate>Mon, 21 Dec 2026 09:30:00 +0100</pubDate>
      <category>Fristen</category>
      <category>Fristen</category>
      <dc:subject>Einkommensteuer</dc:subject>
    </item>
    <item>
      <title>Nur Inhalt</title>
      <content:encoded><![CDATA[<p>Langer Text</p>]]></content:encoded>
      <dc:date>2026-12-20T10:00:00Z</dc:date>
    </item>
  </channel>
</rss>
XML;

    private const ATOM = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>Wissen</title>
  <link rel="self" href="https://beispiel.test/feed.atom"/>
  <link rel="alternate" href="https://beispiel.test/"/>
  <entry>
    <title type="html">Urteil &lt;i&gt;zur&lt;/i&gt; Umsatzsteuer</title>
    <link rel="enclosure" href="https://beispiel.test/urteil.pdf"/>
    <link href="https://beispiel.test/urteil"/>
    <id>urn:uuid:1225c695-cfb8-4ebb-aaaa-80da344efa6a</id>
    <updated>2026-12-19T08:00:00+01:00</updated>
    <summary>Kurzfassung</summary>
    <category term="ust" label="Umsatzsteuer"/>
    <category term="urteile"/>
  </entry>
</feed>
XML;

    private const RDF = <<<'XML'
<?xml version="1.0"?>
<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns="http://purl.org/rss/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/">
  <channel rdf:about="https://beispiel.test/">
    <title>Altes Format</title>
    <link>https://beispiel.test/</link>
  </channel>
  <item rdf:about="https://beispiel.test/eins">
    <title>Eins</title>
    <link>https://beispiel.test/eins</link>
    <description>Erster Beitrag</description>
    <dc:date>2026-12-01</dc:date>
    <dc:subject>Lohn</dc:subject>
  </item>
</rdf:RDF>
XML;

    public function test_rss_items_are_plain_text_with_utc_dates(): void {
        $feed = FeedParser::fromString(self::RSS);

        $this->assertSame(Feed::FORMAT_RSS, $feed->getFormat());
        $this->assertSame('Steuer & Recht', $feed->getTitle());
        $this->assertSame('https://beispiel.test/', $feed->getLink());
        $this->assertFalse($feed->isTruncated());
        $this->assertCount(2, $feed->getItems());

        $first = $feed->getItems()[0];
        $this->assertSame('Neue Frist für die Erklärung', $first->getTitle());
        $this->assertSame('https://beispiel.test/frist', $first->getLink());
        $this->assertSame('frist-2026', $first->getId());
        $this->assertSame('frist-2026', $first->getKey());
        $this->assertStringNotContainsString('alert', $first->getSummary());
        $this->assertStringStartsWith('Die Frist verschiebt sich', $first->getSummary());
        $this->assertStringContainsString('31.', $first->getSummary());
        $this->assertSame('2026-12-21T08:30:00+00:00', $first->getPublished()?->format(DATE_ATOM));
        $this->assertSame(['Fristen', 'Einkommensteuer'], $first->getCategories());

        $second = $feed->getItems()[1];
        $this->assertSame('Langer Text', $second->getSummary());
        $this->assertNull($second->getLink());
        $this->assertSame('Nur Inhalt', $second->getKey());
        $this->assertSame('2026-12-20T10:00:00+00:00', $second->getDate()?->format(DATE_ATOM));
    }

    public function test_atom_takes_the_alternate_link_and_category_labels(): void {
        $feed = FeedParser::fromString(self::ATOM);

        $this->assertSame(Feed::FORMAT_ATOM, $feed->getFormat());
        $this->assertSame('https://beispiel.test/', $feed->getLink());
        $item = $feed->getItems()[0];
        $this->assertSame('Urteil zur Umsatzsteuer', $item->getTitle());
        $this->assertSame('https://beispiel.test/urteil', $item->getLink());
        $this->assertSame('urn:uuid:1225c695-cfb8-4ebb-aaaa-80da344efa6a', $item->getKey());
        $this->assertNull($item->getPublished());
        $this->assertSame('2026-12-19T07:00:00+00:00', $item->getDate()?->format(DATE_ATOM));
        $this->assertSame(['Umsatzsteuer', 'urteile'], $item->getCategories());
    }

    public function test_atom_without_namespace_is_read(): void {
        $feed = FeedParser::fromString('<feed><title>Ohne</title><entry><title>A</title><link href="https://beispiel.test/a"/></entry></feed>');

        $this->assertSame('Ohne', $feed->getTitle());
        $this->assertSame('https://beispiel.test/a', $feed->getItems()[0]->getLink());
    }

    public function test_rdf_reads_items_beside_the_channel(): void {
        $feed = FeedParser::fromString(self::RDF);

        $this->assertSame(Feed::FORMAT_RDF, $feed->getFormat());
        $this->assertSame('Altes Format', $feed->getTitle());
        $item = $feed->getItems()[0];
        $this->assertSame('https://beispiel.test/eins', $item->getId());
        $this->assertSame('Erster Beitrag', $item->getSummary());
        $this->assertSame('2026-12-01', $item->getPublished()?->format('Y-m-d'));
        $this->assertSame(['Lohn'], $item->getCategories());
    }

    public function test_items_beyond_the_limit_are_cut_and_flagged(): void {
        $items = str_repeat('<item><title>x</title></item>', 5);
        $feed = FeedParser::fromString('<rss><channel><title>t</title>' . $items . '</channel></rss>', maxItems: 3);

        $this->assertCount(3, $feed->getItems());
        $this->assertTrue($feed->isTruncated());
    }

    public function test_unreadable_dates_and_long_texts(): void {
        $long = str_repeat('a', FeedParser::MAX_SUMMARY_LENGTH + 50);
        $feed = FeedParser::fromString('<rss><channel><item><title>t</title><description>' . $long . '</description><pubDate>gestern</pubDate></item></channel></rss>');

        $item = $feed->getItems()[0];
        $this->assertNull($item->getPublished());
        $this->assertSame(FeedParser::MAX_SUMMARY_LENGTH, mb_strlen($item->getSummary()));
    }

    public function test_oversized_input_is_refused_before_parsing(): void {
        try {
            FeedParser::fromString(self::RSS, maxBytes: 100);
            $this->fail('Grenze nicht geprüft.');
        } catch (DocumentLimitExceededException $exception) {
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $exception->getKind());
        }
    }

    public function test_entity_declarations_are_refused(): void {
        $this->expectException(MalformedDocumentException::class);

        FeedParser::fromString('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;">]><rss><channel><title>&b;</title></channel></rss>');
    }

    public function test_entity_declarations_in_utf16_are_refused_after_parsing(): void {
        $utf16 = static fn (string $xml): string => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');

        $this->assertNull(FeedParser::tryFromString($utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE rss [<!ENTITY t "Expandiert">]><rss><channel><title>&t;</title></channel></rss>')));
        $feed = FeedParser::tryFromString($utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE rss PUBLIC "-//Netscape Communications//DTD RSS 0.91//EN" "http://my.netscape.com/publish/formats/rss-0.91.dtd"><rss><channel><title>Beispiel</title></channel></rss>'));
        $this->assertInstanceOf(Feed::class, $feed, 'Eine DOCTYPE ohne Entities bleibt lesbar.');
    }

    public function test_other_documents_are_refused(): void {
        $this->assertNull(FeedParser::tryFromString('<html><body>kein Feed</body></html>'));
        $this->assertNull(FeedParser::tryFromString('kein XML'));
        $this->assertNull(FeedParser::tryFromString(''));
        $this->assertInstanceOf(Feed::class, FeedParser::tryFromString(self::RSS));
    }
}
