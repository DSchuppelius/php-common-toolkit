<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainSimilarityIndex.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Enums\DomainSimilarityReason as Reason;
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\ValueObjects\DomainSimilarity;
use Countable;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;

/**
 * Findet Domains, die einer bekannten täuschend ähneln, ohne ihr zu gleichen:
 * gleiches Verwechslungsskelett des Hauptlabels (Unicode TS #39, ergänzt um
 * Kleinschreibung und `w` => `vv`), nur Bindestriche anders, kleine
 * Bearbeitungsdistanz, anderes öffentliches Suffix oder die bekannte Domain
 * als Subdomain einer fremden.
 *
 * Verglichen wird die registrierbare Domain nach der Public Suffix List
 * ({@see DomainHelper::registrableDomain()}): `mail.firma.de` gleicht
 * `firma.de`. Hauptlabel ist das Label vor dem öffentlichen Suffix.
 *
 * Skelette der bekannten Domains entstehen einmal im Konstruktor und liegen in
 * Hash-Tabellen; Skelett, Bindestrich und Einbettung sind Nachschläge, die
 * Bearbeitungsdistanz prüft nur bekannte Labels ähnlicher Länge.
 *
 * Erlaubte Distanz je Länge des bekannten Hauptlabels (Skelett): bis drei
 * Zeichen 0, bis acht Zeichen 1, darüber 2, höchstens `$maxDistance`.
 *
 * @example
 * ```php
 * $index = new DomainSimilarityIndex(['firma.de', 'kunde.example']);
 * $result = $index->check('flrma.de');
 * $result->isSimilar();      // true
 * $result->getKnownDomain(); // "firma.de"
 * $result->getReasons();     // [DomainSimilarityReason::EditDistance]
 * $result->getDistance();    // 1
 * ```
 *
 * @phpstan-type Parts array{ascii: string, registrable: string, suffix: string, label: string, sub: list<string>}
 */
final class DomainSimilarityIndex implements Countable {
    use ErrorLog;

    /** Mehr bekannte Domains nimmt das Verzeichnis nicht auf. */
    public const MAX_KNOWN_DOMAINS = 100000;

    // Je bekannter Domain eine Stelle in parallelen Listen; Tabellen halten eine ID oder bei Kollision eine Liste.

    /** @var list<string> */
    private array $known = [];

    /** @var list<string> */
    private array $suffixes = [];

    /** @var list<string> */
    private array $labels = [];

    /** @var list<string> */
    private array $skeletons = [];

    /** @var array<string, int|list<int>> */
    private array $byRegistrable = [];

    /** @var array<string, int|list<int>> */
    private array $bySkeleton = [];

    /** @var array<string, int|list<int>> */
    private array $byHyphenless = [];

    /** @var array<int, list<int>> Länge des Skeletts in Codepunkten => IDs */
    private array $byLength = [];

    /**
     * @param iterable<string> $knownDomains Eigene Domains, Kunden, Lieferanten; ungültige werden übersprungen.
     * @param int              $maxDistance  Obergrenze der Bearbeitungsdistanz (0–2); 0 schaltet sie ab.
     * @throws InvalidArgumentException       Bei einer Obergrenze außerhalb 0–2.
     * @throws DocumentLimitExceededException Bei mehr als MAX_KNOWN_DOMAINS gültigen Domains.
     */
    public function __construct(iterable $knownDomains, private readonly int $maxDistance = 2) {
        if ($maxDistance < 0 || $maxDistance > 2) {
            self::logErrorAndThrow(InvalidArgumentException::class, "maxDistance muss zwischen 0 und 2 liegen ({$maxDistance}).");
        }

        $seen = [];
        $skipped = 0;
        foreach ($knownDomains as $known) {
            if (isset($seen[$known])) {
                continue;
            }
            $seen[$known] = true;
            $parts = self::parts($known);
            if ($parts === null) {
                $skipped++;

                continue;
            }
            // `mail.firma.de` und `Firma.de` sind dieselbe registrierbare Domain; die erste Schreibweise bleibt.
            if (isset($this->byRegistrable[$parts['registrable']])) {
                continue;
            }
            $id = count($this->known);
            if ($id >= self::MAX_KNOWN_DOMAINS) {
                $message = 'DomainSimilarityIndex: mehr als ' . self::MAX_KNOWN_DOMAINS . ' bekannte Domains.';
                self::logError($message);

                throw new DocumentLimitExceededException($message, DocumentLimitExceededException::KIND_ENTRIES, self::MAX_KNOWN_DOMAINS);
            }

            $skeleton = self::labelSkeleton($parts['label']);
            $this->known[] = $known;
            $this->suffixes[] = $parts['suffix'];
            $this->labels[] = $parts['label'];
            $this->skeletons[] = $skeleton;
            self::add($this->byRegistrable, $parts['registrable'], $id);
            self::add($this->bySkeleton, $skeleton, $id);
            self::add($this->byHyphenless, str_replace('-', '', $skeleton), $id);
            $this->byLength[mb_strlen($skeleton, 'UTF-8')][] = $id;
        }
        if ($skipped > 0) {
            self::logWarning("DomainSimilarityIndex: {$skipped} bekannte Domains ungültig oder ohne registrierbaren Teil, übersprungen.");
        }
    }

    /** Anzahl der aufgenommenen bekannten Domains. */
    public function count(): int {
        return count($this->known);
    }

    /**
     * Ähnlichste bekannte Domain (kleinster Abstand). Ohne Treffer, bei einer
     * selbst bekannten oder einer ungültigen Domain ist das Ergebnis nicht
     * ähnlich.
     */
    public function check(string $domain): DomainSimilarity {
        $parts = self::parts($domain);
        if ($parts === null) {
            return new DomainSimilarity(null);
        }
        if (isset($this->byRegistrable[$parts['registrable']])) {
            return new DomainSimilarity($parts['ascii'], known: true);
        }

        return $this->find($parts)[0] ?? new DomainSimilarity($parts['ascii']);
    }

    /**
     * Alle ähnlichen bekannten Domains, die ähnlichste zuerst (kleinster
     * Abstand, dann gleiches Suffix); leer, wenn die Domain selbst bekannt
     * oder ungültig ist.
     *
     * @return list<DomainSimilarity>
     */
    public function matches(string $domain): array {
        $parts = self::parts($domain);
        if ($parts === null || isset($this->byRegistrable[$parts['registrable']])) {
            return [];
        }

        return $this->find($parts);
    }

    // ========================================================================
    // Suche
    // ========================================================================

    /**
     * @param Parts $candidate
     * @return list<DomainSimilarity>
     */
    private function find(array $candidate): array {
        $skeleton = self::labelSkeleton($candidate['label']);
        $length = mb_strlen($skeleton, 'UTF-8');
        $ascii = self::isAscii($candidate['label']);
        /** @var array<int, array{0: array<string, Reason>, 1: int}> $found */
        $found = [];

        foreach (self::ids($this->bySkeleton[$skeleton] ?? null) as $id) {
            $found[$id] = [self::lookalike($candidate['label'], $this->labels[$id], $ascii), 0];
        }

        foreach (self::ids($this->byHyphenless[str_replace('-', '', $skeleton)] ?? null) as $id) {
            if (isset($found[$id])) {
                continue;
            }
            $reasons = self::lookalike(str_replace('-', '', $candidate['label']), str_replace('-', '', $this->labels[$id]), $ascii);
            $reasons[Reason::Hyphenation->value] = Reason::Hyphenation;
            $found[$id] = [$reasons, self::distance($skeleton, $this->skeletons[$id], max($length, strlen($this->skeletons[$id])))];
        }

        for ($other = max(1, $length - $this->maxDistance); $other <= $length + $this->maxDistance; $other++) {
            $allowed = min($this->maxDistance, $other <= 3 ? 0 : ($other <= 8 ? 1 : 2));
            if ($allowed === 0 || abs($other - $length) > $allowed) {
                continue;
            }
            foreach ($this->byLength[$other] ?? [] as $id) {
                if (isset($found[$id])) {
                    continue;
                }
                $distance = self::distance($skeleton, $this->skeletons[$id], $allowed);
                if ($distance <= $allowed) {
                    $found[$id] = [[Reason::EditDistance->value => Reason::EditDistance], $distance];
                }
            }
        }

        foreach (array_keys($found) as $id) {
            if ($this->suffixes[$id] !== $candidate['suffix']) {
                $found[$id][0][Reason::OtherSuffix->value] = Reason::OtherSuffix;
            }
        }

        // Bekannte Domain als Folge von Subdomain-Labels: firma.de.example.net
        $sub = $candidate['sub'];
        $count = count($sub);
        for ($start = 0; $start < $count; $start++) {
            $joined = $sub[$start];
            for ($end = $start + 1; $end < $count; $end++) {
                $joined .= '.' . $sub[$end];
                foreach (self::ids($this->byRegistrable[$joined] ?? null) as $id) {
                    $found[$id] ??= [[], 0];
                    $found[$id][0][Reason::EmbeddedDomain->value] = Reason::EmbeddedDomain;
                    $found[$id][1] = 0;
                }
            }
        }

        if ($found === []) {
            return [];
        }
        $mixed = DomainHelper::isMixedScript($candidate['ascii']);

        $results = [];
        foreach ($found as $id => [$reasons, $distance]) {
            if ($reasons === []) {
                continue;
            }
            if ($mixed) {
                $reasons[Reason::MixedScript->value] = Reason::MixedScript;
            }
            $ordered = array_values(array_filter(Reason::cases(), static fn (Reason $reason): bool => isset($reasons[$reason->value])));
            $results[] = new DomainSimilarity($candidate['ascii'], $this->known[$id], $ordered, $distance);
        }
        usort($results, static fn (DomainSimilarity $a, DomainSimilarity $b): int => [$a->getDistance(), $a->hasReason(Reason::OtherSuffix), $a->getKnownDomain()]
            <=> [$b->getDistance(), $b->hasReason(Reason::OtherSuffix), $b->getKnownDomain()]);

        return $results;
    }

    /**
     * Grund für verschiedene Labels mit gleichem Skelett; gleiche Labels haben keinen.
     *
     * @return array<string, Reason>
     */
    private static function lookalike(string $candidate, string $known, bool $candidateAscii): array {
        if ($candidate === $known) {
            return [];
        }
        $reason = $candidateAscii && self::isAscii($known) ? Reason::AsciiLookalike : Reason::Confusable;

        return [$reason->value => $reason];
    }

    // ========================================================================
    // Bausteine
    // ========================================================================

    /** @param array<string, int|list<int>> $map */
    private static function add(array &$map, string $key, int $id): void {
        if (!isset($map[$key])) {
            $map[$key] = $id;
        } elseif (is_int($map[$key])) {
            $map[$key] = [$map[$key], $id];
        } else {
            $map[$key][] = $id;
        }
    }

    /**
     * @param int|list<int>|null $slot
     * @return list<int>
     */
    private static function ids(int|array|null $slot): array {
        return $slot === null ? [] : (is_int($slot) ? [$slot] : $slot);
    }

    /** @return Parts|null */
    private static function parts(string $domain): ?array {
        $ascii = DomainHelper::normalize($domain);
        $registrable = $ascii === null ? null : DomainHelper::registrableDomain($ascii);
        if ($ascii === null || $registrable === null) {
            return null;
        }
        [$mainLabel, $suffix] = explode('.', $registrable, 2);
        $unicode = DomainHelper::toUnicode($registrable);

        return [
            'ascii' => $ascii,
            'registrable' => $registrable,
            'suffix' => $suffix,
            'label' => $unicode === null ? $mainLabel : explode('.', $unicode, 2)[0],
            'sub' => $ascii === $registrable ? [] : explode('.', substr($ascii, 0, -strlen($registrable) - 1)),
        ];
    }

    /**
     * Skelett für Domains: zweimal Skelett mit Kleinschreibung (Domains kennen
     * keine Großbuchstaben, `0` => `O` => `o`), dazu `w` => `vv`, das UTS #39
     * nicht kennt (`m` => `rn` steht dort schon).
     */
    private static function labelSkeleton(string $label): string {
        $skeleton = mb_strtolower(DomainHelper::skeleton($label), 'UTF-8');
        $skeleton = mb_strtolower(DomainHelper::skeleton($skeleton), 'UTF-8');

        return str_replace('w', 'vv', $skeleton);
    }

    private static function isAscii(string $text): bool {
        return preg_match('/[^\x00-\x7F]/', $text) !== 1;
    }

    /**
     * Damerau-Levenshtein mit eingeschränkter Vertauschung (OSA) über
     * Codepunkte. Über `$max` liefert sie `$max + 1`; bei ASCII grenzt
     * levenshtein() vorher ab, weil eine Vertauschung dort zwei kostet.
     */
    private static function distance(string $a, string $b, int $max): int {
        if ($a === $b) {
            return 0;
        }
        if (self::isAscii($a . $b) && levenshtein($a, $b) > 2 * $max) {
            return $max + 1;
        }

        $x = mb_str_split($a, 1, 'UTF-8');
        $y = mb_str_split($b, 1, 'UTF-8');
        $rows = count($x);
        $columns = count($y);
        $before = [];
        $previous = range(0, $columns);
        for ($i = 1; $i <= $rows; $i++) {
            $current = [$i];
            $rowMinimum = $i;
            for ($j = 1; $j <= $columns; $j++) {
                $cost = $x[$i - 1] === $y[$j - 1] ? 0 : 1;
                $value = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $value = min($value, $before[$j - 2] + 1);
                }
                $current[$j] = $value;
                $rowMinimum = min($rowMinimum, $value);
            }
            if ($rowMinimum > $max) {
                return $max + 1;
            }
            $before = $previous;
            $previous = $current;
        }

        return min($previous[$columns], $max + 1);
    }
}
