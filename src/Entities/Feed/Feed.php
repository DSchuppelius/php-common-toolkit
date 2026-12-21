<?php
/*
 * Created on   : Mon Dec 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Feed.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\Feed;

/**
 * Ein gelesener RSS- oder Atom-Feed ({@see \CommonToolkit\Parsers\FeedParser}):
 * Format, Titel und Link der Quelle sowie die Beiträge in der Reihenfolge des
 * Feeds.
 */
final class Feed {
    public const FORMAT_RSS = 'rss';
    public const FORMAT_RDF = 'rdf';
    public const FORMAT_ATOM = 'atom';

    /**
     * @param list<FeedItem> $items
     */
    public function __construct(
        private readonly string $format,
        private readonly string $title,
        private readonly ?string $link,
        private readonly array $items,
        private readonly bool $truncated = false,
    ) {}

    /** {@see FORMAT_RSS} (RSS 0.9x/2.0), {@see FORMAT_RDF} (RSS 1.0) oder {@see FORMAT_ATOM}. */
    public function getFormat(): string {
        return $this->format;
    }

    /** Titel der Quelle als Klartext; leer ohne. */
    public function getTitle(): string {
        return $this->title;
    }

    /** Link zur Website der Quelle; null ohne. */
    public function getLink(): ?string {
        return $this->link;
    }

    /** @return list<FeedItem> */
    public function getItems(): array {
        return $this->items;
    }

    /** Der Feed hatte mehr Beiträge als die Grenze des Parsers; die übrigen fehlen. */
    public function isTruncated(): bool {
        return $this->truncated;
    }
}
