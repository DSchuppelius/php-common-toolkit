<?php
/*
 * Created on   : Mon Dec 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FeedItem.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\Feed;

use DateTimeImmutable;

/**
 * Ein Beitrag eines RSS- oder Atom-Feeds, wie ihn {@see \CommonToolkit\Parsers\FeedParser}
 * liefert. Titel und Zusammenfassung sind Klartext (ohne HTML, Entities
 * aufgelöst, Leerraum zusammengefasst). Der Link steht so, wie der Feed ihn
 * nennt: Ob er erreichbar oder unbedenklich ist, prüft der Aufrufer.
 */
final class FeedItem {
    /**
     * @param list<string> $categories
     */
    public function __construct(
        private readonly string $title,
        private readonly ?string $link,
        private readonly ?string $id,
        private readonly string $summary,
        private readonly ?DateTimeImmutable $published,
        private readonly ?DateTimeImmutable $updated,
        private readonly array $categories,
    ) {}

    public function getTitle(): string {
        return $this->title;
    }

    /** Link zum Beitrag (RSS `link`, Atom `link` mit `rel="alternate"` oder ohne `rel`); null ohne. */
    public function getLink(): ?string {
        return $this->link;
    }

    /** Kennung des Beitrags (RSS `guid`, Atom `id`, RDF `rdf:about`); null ohne. */
    public function getId(): ?string {
        return $this->id;
    }

    /** Kennung, sonst Link, sonst Titel: zum Wiedererkennen eines Beitrags über mehrere Abrufe. */
    public function getKey(): string {
        return $this->id ?? $this->link ?? $this->title;
    }

    /** Zusammenfassung bzw. Inhalt als Klartext, gekürzt auf die Grenze des Parsers; leer ohne. */
    public function getSummary(): string {
        return $this->summary;
    }

    /** Veröffentlicht (RSS `pubDate`, `dc:date`, Atom `published`), in UTC; null, wenn fehlend oder unlesbar. */
    public function getPublished(): ?DateTimeImmutable {
        return $this->published;
    }

    /** Zuletzt geändert (Atom `updated`), in UTC; null ohne. */
    public function getUpdated(): ?DateTimeImmutable {
        return $this->updated;
    }

    /** Veröffentlicht, sonst geändert. */
    public function getDate(): ?DateTimeImmutable {
        return $this->published ?? $this->updated;
    }

    /** @return list<string> Kategorien bzw. Schlagworte des Beitrags (RSS `category`, Atom `category@term`, `dc:subject`). */
    public function getCategories(): array {
        return $this->categories;
    }
}
