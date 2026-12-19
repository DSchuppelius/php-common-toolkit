<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AuthenticationResult.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\Mail;

/**
 * Ein Ergebnis aus einer Kopfzeile `Authentication-Results` (RFC 8601
 * "resinfo"): Methode, Ergebnis, `reason` und Eigenschaften wie `header.from`,
 * `smtp.mailfrom` oder `header.d`.
 *
 * Methode, Ergebnis und Eigenschaftsnamen sind kleingeschrieben, Werte stehen
 * wie im Kopf (ohne Anführungszeichen). Unbekannte Methoden und Eigenschaften
 * ohne Typ (Microsoft: `compauth`, `action`) bleiben erhalten; welche davon
 * zählen, entscheidet der Aufrufer (RFC 8601 Abschnitt 4.1).
 *
 * SENSIBLE WERTE: Eigenschaften enthalten Adressen; die Klasse implementiert
 * deshalb weder `Stringable` noch `JsonSerializable`.
 */
final class AuthenticationResult {
    /**
     * @param array<string, string> $properties Name (`ptype.property`, kleingeschrieben) => Wert
     */
    public function __construct(
        private readonly string $method,
        private readonly int $methodVersion,
        private readonly string $result,
        private readonly ?string $reason,
        private readonly array $properties,
    ) {}

    /** z. B. "dkim", "spf", "dmarc", "compauth". */
    public function getMethod(): string {
        return $this->method;
    }

    /**
     * Version der Methode (`dkim/1=pass`); ohne Angabe 1. Ergebnisse einer
     * unbekannten Version soll der Aufrufer ignorieren (RFC 8601 Abschnitt 2.6).
     */
    public function getMethodVersion(): int {
        return $this->methodVersion;
    }

    /** z. B. "pass", "fail", "none", "bestguesspass". */
    public function getResult(): string {
        return $this->result;
    }

    /** Wert von `reason=`, sonst null; Kommentare in Klammern gehören nicht dazu. */
    public function getReason(): ?string {
        return $this->reason;
    }

    /**
     * Alle Eigenschaften; ein mehrfach genannter Name behält den ersten Wert.
     *
     * @return array<string, string>
     */
    public function getProperties(): array {
        return $this->properties;
    }

    /** Wert einer Eigenschaft, z. B. `getProperty('header.from')`; Groß-/Kleinschreibung egal. */
    public function getProperty(string $name): ?string {
        return $this->properties[strtolower($name)] ?? null;
    }
}
