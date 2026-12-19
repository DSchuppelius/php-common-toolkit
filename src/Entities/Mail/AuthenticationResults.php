<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AuthenticationResults.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\Mail;

/**
 * Eine Kopfzeile `Authentication-Results` (RFC 8601) bzw.
 * `ARC-Authentication-Results` (RFC 8617), wie sie
 * {@see \CommonToolkit\Parsers\AuthenticationResultsParser} liefert: die
 * Kennung des prüfenden Dienstes (authserv-id) und die einzelnen Ergebnisse.
 *
 * Die authserv-id ist null, wenn der Kopf keine nennt (Microsoft 365). Bei
 * `none` oder ohne Ergebnisse ist {@see getResults()} leer.
 */
final class AuthenticationResults {
    /**
     * @param list<AuthenticationResult> $results
     */
    public function __construct(
        private readonly ?string $authservId,
        private readonly array $results,
        private readonly ?int $arcInstance = null,
    ) {}

    /** authserv-id wie geschrieben, ohne Anführungszeichen; null, wenn der Kopf keine nennt. */
    public function getAuthservId(): ?string {
        return $this->authservId;
    }

    /** Instanz `i=` (1–50) einer ARC-Kopfzeile; null bei `Authentication-Results`. */
    public function getArcInstance(): ?int {
        return $this->arcInstance;
    }

    /** Keine Prüfung gemeldet (`none` oder keine Ergebnisse). */
    public function isNone(): bool {
        return $this->results === [];
    }

    /**
     * Ergebnisse in der Reihenfolge des Kopfs, wahlweise nur einer Methode.
     *
     * @return list<AuthenticationResult>
     */
    public function getResults(?string $method = null): array {
        if ($method === null) {
            return $this->results;
        }
        $method = strtolower($method);

        return array_values(array_filter($this->results, static fn (AuthenticationResult $result): bool => $result->getMethod() === $method));
    }

    /** Erstes Ergebnis einer Methode, z. B. `getResult('dmarc')`; null, wenn keins da ist. */
    public function getResult(string $method): ?AuthenticationResult {
        return $this->getResults($method)[0] ?? null;
    }
}
