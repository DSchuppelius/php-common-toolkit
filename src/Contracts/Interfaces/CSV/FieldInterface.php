<?php
/*
 * Created on   : Wed Oct 29 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FieldInterface.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace CommonToolkit\Contracts\Interfaces\CSV;

interface FieldInterface {
    public const DEFAULT_ENCLOSURE = '"';

    /** Wert des Feldmodells: verdoppelte Enclosures bleiben verdoppelt, Zahlen folgen der Typerkennung. */
    public function getValue(): string;
    /** Inhalt der Zelle, wie er in der Datei steht (nach RFC 4180 dekodiert). */
    public function getDecodedValue(): string;
    public function getTypedValue(): mixed;
    public function getRaw(): ?string;

    public function setValue(string $value): void;
    public function withValue(string $newValue): static;
    public function withTypedValue(mixed $newValue): static;
    public function withQuoted(bool $quoted): static;

    public function isQuoted(): bool;
    public function isEmpty(): bool;
    public function isNull(): bool;
    public function isBlank(): bool;
    public function getEnclosureRepeat(): int;
    public function setEnclosureRepeat(int $count): void;
    public function toString(?string $enclosure = null): string;

    // Type-Detection Methoden
    public function isInt(): bool;
    public function isFloat(): bool;
    public function isBool(): bool;
    public function isDateTime(?string $format = null): bool;
    public function isString(): bool;
}
