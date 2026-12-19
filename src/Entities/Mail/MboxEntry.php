<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MboxEntry.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\Mail;

use DateTimeImmutable;

/**
 * Eine Nachricht aus einer mbox-Datei, wie sie {@see \CommonToolkit\Parsers\MboxReader}
 * liefert: laufende Nummer, Position, Angaben der Trennzeile und der Rohtext
 * (RFC 5322, ohne Trennzeile, mit zurückgenommenem ">From "-Quoting) für
 * {@see \CommonToolkit\Parsers\EmlMessageParser::fromString()}.
 *
 * Eine Nachricht über der Größengrenze kommt ohne Rohtext
 * ({@see isSkipped()}); Nummer, Position und Größe genügen für die Meldung.
 *
 * SENSIBLE WERTE: Rohtext und Absender sind personenbezogen; die Klasse
 * implementiert deshalb weder `Stringable` noch `JsonSerializable`.
 */
final class MboxEntry {
    public function __construct(
        private readonly int $number,
        private readonly int $offset,
        private readonly int $size,
        private readonly ?string $envelopeSender,
        private readonly ?DateTimeImmutable $envelopeDate,
        private readonly ?string $raw,
    ) {}

    /** Laufende Nummer ab 1; übersprungene Nachrichten zählen mit. */
    public function getNumber(): int {
        return $this->number;
    }

    /** Byte-Position der Trennzeile in der Eingabe, ab 0. */
    public function getOffset(): int {
        return $this->offset;
    }

    /** Größe des Rohtexts in Byte; bei übersprungenen Nachrichten die gezählte Größe. */
    public function getSize(): int {
        return $this->size;
    }

    /**
     * Absender der Trennzeile, wie geschrieben; keine geprüfte Adresse (Gmail
     * schreibt eine interne Kennung, Thunderbird "-", das hier null ergibt).
     */
    public function getEnvelopeSender(): ?string {
        return $this->envelopeSender;
    }

    /** Zeitpunkt der Trennzeile in UTC; ohne Zonenangabe als UTC gelesen. Null, wenn nicht lesbar. */
    public function getEnvelopeDate(): ?DateTimeImmutable {
        return $this->envelopeDate;
    }

    /** Die Nachricht war größer als die Grenze des Lesers; es gibt keinen Rohtext. */
    public function isSkipped(): bool {
        return $this->raw === null;
    }

    /** Rohtext der Nachricht; null bei übersprungenen Nachrichten. */
    public function getRaw(): ?string {
        return $this->raw;
    }
}
