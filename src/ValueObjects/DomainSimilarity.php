<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainSimilarity.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\ValueObjects;

use CommonToolkit\Enums\DomainSimilarityReason;

/**
 * Ergebnis von {@see \CommonToolkit\Helper\Data\DomainSimilarityIndex}: ob
 * eine Domain einer bekannten ähnelt, welcher, aus welchen Gründen und wie
 * weit entfernt.
 *
 * Der Abstand ist die Bearbeitungsdistanz (Damerau, eingeschränkt) zwischen
 * den Verwechslungsskeletten der Hauptlabels: 0 heißt, das Label sieht gleich
 * aus (Verwechslungszeichen, nur anderes Suffix, eingebettete Domain), 1 und 2
 * heißen sichtbar abweichende Zeichen. Gleiche Domains sind nicht ähnlich
 * ({@see isKnown()}).
 */
final class DomainSimilarity {
    /**
     * @param list<DomainSimilarityReason> $reasons
     */
    public function __construct(
        private readonly ?string $domain,
        private readonly ?string $knownDomain = null,
        private readonly array $reasons = [],
        private readonly ?int $distance = null,
        private readonly bool $known = false,
    ) {}

    /** Ähnelt einer bekannten Domain, ohne ihr zu gleichen. */
    public function isSimilar(): bool {
        return $this->reasons !== [];
    }

    /** Geprüfte Domain in ASCII-Form; null, wenn sie keine gültige Domain ist. */
    public function getDomain(): ?string {
        return $this->domain;
    }

    /** Die bekannte Domain, wie sie dem Verzeichnis übergeben wurde; null ohne Ähnlichkeit. */
    public function getKnownDomain(): ?string {
        return $this->knownDomain;
    }

    /** @return list<DomainSimilarityReason> in der Reihenfolge des Enums */
    public function getReasons(): array {
        return $this->reasons;
    }

    public function hasReason(DomainSimilarityReason $reason): bool {
        return in_array($reason, $this->reasons, true);
    }

    /** 0 = Hauptlabel sieht gleich aus; null ohne Ähnlichkeit. */
    public function getDistance(): ?int {
        return $this->distance;
    }

    /** Die registrierbare Domain ist selbst bekannt; dann ist sie keiner anderen ähnlich. */
    public function isKnown(): bool {
        return $this->known;
    }
}
