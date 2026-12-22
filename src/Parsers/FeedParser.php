<?php
/*
 * Created on   : Mon Dec 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FeedParser.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Parsers;

use CommonToolkit\Entities\Feed\{Feed, FeedItem};
use CommonToolkit\Exceptions\Parsers\{DocumentLimitExceededException, MalformedDocumentException};
use CommonToolkit\Helper\Data\{StringHelper, XmlHelper};
use DateTimeImmutable;
use DateTimeZone;
use ERRORToolkit\Traits\ErrorLog;
use Exception;
use SimpleXMLElement;

/**
 * Liest RSS 0.9x/2.0, RSS 1.0 (RDF) und Atom 1.0 in {@see Feed} und
 * {@see FeedItem}. Titel, Zusammenfassung und Kategorien werden Klartext;
 * Links bleiben, wie der Feed sie nennt — ob ein Link erreichbar oder
 * unbedenklich ist, prüft der Aufrufer.
 *
 * Schutz für fremde Eingaben: Größengrenze vor dem Parsen, kein Netzzugriff
 * beim Parsen (`LIBXML_NONET`), Dokumente mit Entity-Deklarationen werden
 * abgewiesen (Entity-Expansion), höchstens `$maxItems` Beiträge.
 */
final class FeedParser {
    use ErrorLog;

    public const DEFAULT_MAX_BYTES = 2_097_152;

    public const DEFAULT_MAX_ITEMS = 200;

    /** Höchstlänge der Zusammenfassung je Beitrag in Zeichen. */
    public const MAX_SUMMARY_LENGTH = 4000;

    private const MAX_TITLE_LENGTH = 500;

    private const MAX_CATEGORIES = 20;

    private const NS_ATOM = 'http://www.w3.org/2005/Atom';

    private const NS_RSS1 = 'http://purl.org/rss/1.0/';

    private const NS_RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    private const NS_DC = 'http://purl.org/dc/elements/1.1/';

    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    /**
     * @throws MalformedDocumentException     Kein XML, Entity-Deklarationen oder weder RSS noch Atom.
     * @throws DocumentLimitExceededException Größer als `$maxBytes`.
     */
    public static function fromString(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxItems = self::DEFAULT_MAX_ITEMS): Feed {
        try {
            if (strlen($xml) > $maxBytes) {
                throw new DocumentLimitExceededException("Feed größer als {$maxBytes} Byte.", DocumentLimitExceededException::KIND_BYTES, $maxBytes, strlen($xml));
            }
            if (preg_match('/<!ENTITY/i', $xml) === 1) {
                throw new MalformedDocumentException('Feed mit Entity-Deklarationen wird nicht gelesen.');
            }
            $root = XmlHelper::safeLoadString($xml, LIBXML_NOCDATA | LIBXML_COMPACT);
            if (!$root instanceof SimpleXMLElement) {
                throw new MalformedDocumentException('Feed ist kein gültiges XML-Dokument.');
            }
            // Die Textsuche oben sieht nur ASCII-kompatible Kodierungen; ein Feed in UTF-16 zeigt seine Entities erst geparst.
            $doctype = dom_import_simplexml($root)->ownerDocument?->doctype;
            if ($doctype !== null && ($doctype->entities->length > 0 || stripos((string) $doctype->internalSubset, '<!ENTITY') !== false)) {
                throw new MalformedDocumentException('Feed mit Entity-Deklarationen wird nicht gelesen.');
            }

            $maxItems = max(1, $maxItems);

            return match (strtolower($root->getName())) {
                'rss' => self::rss($root, $maxItems),
                'feed' => self::atom($root, $maxItems),
                'rdf' => self::rdf($root, $maxItems),
                default => throw new MalformedDocumentException('Feed ist weder RSS noch Atom (Wurzel <' . $root->getName() . '>).'),
            };
        } catch (MalformedDocumentException|DocumentLimitExceededException $exception) {
            self::logError($exception->getMessage());

            throw $exception;
        }
    }

    /** Wie {@see fromString()}, liefert aber null statt einer Ausnahme. */
    public static function tryFromString(string $xml, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxItems = self::DEFAULT_MAX_ITEMS): ?Feed {
        try {
            return self::fromString($xml, $maxBytes, $maxItems);
        } catch (MalformedDocumentException|DocumentLimitExceededException) {
            return null;
        }
    }

    private static function rss(SimpleXMLElement $root, int $maxItems): Feed {
        $channel = $root->channel;
        $items = [];
        $truncated = false;
        foreach ($channel->item as $item) {
            if (count($items) >= $maxItems) {
                $truncated = true;
                break;
            }
            $dc = $item->children(self::NS_DC);
            $body = (string) $item->children(self::NS_CONTENT)->encoded;
            $categories = [];
            foreach ($item->category as $category) {
                $categories[] = (string) $category;
            }
            foreach ($dc->subject as $subject) {
                $categories[] = (string) $subject;
            }
            $items[] = new FeedItem(
                self::text((string) $item->title, self::MAX_TITLE_LENGTH),
                self::link((string) $item->link),
                self::link((string) $item->guid),
                self::text((string) $item->description !== '' ? (string) $item->description : $body, self::MAX_SUMMARY_LENGTH),
                self::date((string) $item->pubDate) ?? self::date((string) $dc->date),
                null,
                self::categories($categories),
            );
        }

        return new Feed(Feed::FORMAT_RSS, self::text((string) $channel->title, self::MAX_TITLE_LENGTH), self::link((string) $channel->link), $items, $truncated);
    }

    private static function atom(SimpleXMLElement $root, int $maxItems): Feed {
        // Atom ohne Namensraum kommt vor; dann gelten die Elemente ohne Präfix.
        $namespace = in_array(self::NS_ATOM, $root->getNamespaces(), true) ? self::NS_ATOM : null;
        $feed = $root->children($namespace);
        $items = [];
        $truncated = false;
        foreach ($feed->entry as $entry) {
            if (count($items) >= $maxItems) {
                $truncated = true;
                break;
            }
            $fields = $entry->children($namespace);
            $categories = [];
            foreach ($fields->category as $category) {
                $attributes = $category->attributes();
                $categories[] = (string) ($attributes['label'] ?? $attributes['term'] ?? '');
            }
            $summary = (string) $fields->summary !== '' ? (string) $fields->summary : (string) $fields->content;
            $items[] = new FeedItem(
                self::text((string) $fields->title, self::MAX_TITLE_LENGTH),
                self::atomLink($fields),
                self::link((string) $fields->id),
                self::text($summary, self::MAX_SUMMARY_LENGTH),
                self::date((string) $fields->published),
                self::date((string) $fields->updated),
                self::categories($categories),
            );
        }

        return new Feed(Feed::FORMAT_ATOM, self::text((string) $feed->title, self::MAX_TITLE_LENGTH), self::atomLink($feed), $items, $truncated);
    }

    private static function rdf(SimpleXMLElement $root, int $maxItems): Feed {
        $rss = $root->children(self::NS_RSS1);
        $items = [];
        $truncated = false;
        foreach ($rss->item as $item) {
            if (count($items) >= $maxItems) {
                $truncated = true;
                break;
            }
            $fields = $item->children(self::NS_RSS1);
            $dc = $item->children(self::NS_DC);
            $categories = [];
            foreach ($dc->subject as $subject) {
                $categories[] = (string) $subject;
            }
            $items[] = new FeedItem(
                self::text((string) $fields->title, self::MAX_TITLE_LENGTH),
                self::link((string) $fields->link),
                self::link((string) ($item->attributes(self::NS_RDF)['about'] ?? '')),
                self::text((string) $fields->description, self::MAX_SUMMARY_LENGTH),
                self::date((string) $dc->date),
                null,
                self::categories($categories),
            );
        }
        $channel = $rss->channel->children(self::NS_RSS1);

        return new Feed(Feed::FORMAT_RDF, self::text((string) $channel->title, self::MAX_TITLE_LENGTH), self::link((string) $channel->link), $items, $truncated);
    }

    /** Link mit `rel="alternate"` oder ohne `rel`. */
    private static function atomLink(SimpleXMLElement $fields): ?string {
        foreach ($fields->link as $link) {
            $attributes = $link->attributes();
            $rel = strtolower(trim((string) ($attributes['rel'] ?? 'alternate')));
            $href = self::link((string) ($attributes['href'] ?? ''));
            if ($href !== null && in_array($rel, ['', 'alternate'], true)) {
                return $href;
            }
        }

        return null;
    }

    private static function link(string $value): ?string {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /** HTML-Tags weg (Skripte und Stile samt Inhalt), Entities aufgelöst, eine Zeile, gekürzt. */
    private static function text(string $value, int $max): string {
        $text = StringHelper::normalizeWhitespace(StringHelper::htmlToText($value), true);

        return mb_substr($text, 0, $max);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function categories(array $values): array {
        $categories = [];
        foreach ($values as $value) {
            $text = self::text($value, 100);
            if ($text !== '' && !in_array($text, $categories, true)) {
                $categories[] = $text;
            }
        }

        return array_slice($categories, 0, self::MAX_CATEGORIES);
    }

    /** RFC 2822 (RSS) oder ISO 8601 (Atom, Dublin Core) in UTC; ohne Jahreszahl oder unlesbar null. */
    private static function date(string $value): ?DateTimeImmutable {
        $value = trim($value);
        if (preg_match('/\d{4}/', $value) !== 1) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
    }
}
