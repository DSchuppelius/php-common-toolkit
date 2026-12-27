<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Component.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\ICalendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use IntlTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Gemeinsamer Teil von VEVENT ({@see Event}) und VTODO ({@see Todo}): die
 * Eigenschaften, die RFC 5545 beiden Komponenten erlaubt, und die eine
 * Datumslogik. Datumswerte beachten TZID (IANA- und Windows-Namen), UTC ("Z")
 * und VALUE=DATE; schwebende und nicht auflösbare Zeiten gelten in der
 * übergebenen Vorgabezone.
 */
abstract class Component {
    /** @param list<Property> $properties */
    public function __construct(private readonly array $properties) {}

    /** @return list<Property> */
    public function getProperties(string $name): array {
        $name = strtoupper($name);

        return array_values(array_filter($this->properties, static fn (Property $p): bool => $p->getName() === $name));
    }

    public function getProperty(string $name): ?Property {
        return $this->getProperties($name)[0] ?? null;
    }

    public function has(string $name): bool {
        return $this->getProperty($name) !== null;
    }

    public function getText(string $name): ?string {
        $property = $this->getProperty($name);

        return $property === null ? null : trim($property->getText());
    }

    public function getUid(): string {
        return $this->getText('UID') ?? '';
    }

    /** Revision (SEQUENCE); 0, wenn sie fehlt oder keine nichtnegative Ganzzahl ist. */
    public function getSequence(): int {
        $value = $this->getText('SEQUENCE') ?? '';

        return ctype_digit($value) ? (int) $value : 0;
    }

    public function getSummary(): string {
        return $this->getText('SUMMARY') ?? '';
    }

    public function getDescription(): string {
        return $this->getText('DESCRIPTION') ?? '';
    }

    public function getLocation(): ?string {
        $location = $this->getText('LOCATION');

        return $location === '' ? null : $location;
    }

    /**
     * STATUS in Großschreibung, null ohne Angabe. VEVENT: TENTATIVE, CONFIRMED,
     * CANCELLED; VTODO: NEEDS-ACTION, IN-PROCESS, COMPLETED, CANCELLED.
     */
    public function getStatus(): ?string {
        $status = strtoupper($this->getText('STATUS') ?? '');

        return $status === '' ? null : $status;
    }

    /** PRIORITY 1 (höchste) bis 9 (niedrigste); 0 = nicht festgelegt, auch bei fehlendem oder ungültigem Wert. */
    public function getPriority(): int {
        $value = $this->getText('PRIORITY') ?? '';

        return ctype_digit($value) && (int) $value <= 9 ? (int) $value : 0;
    }

    /**
     * CLASS in Großschreibung (PUBLIC, PRIVATE, CONFIDENTIAL oder ein eigener
     * Wert); null ohne Angabe, was RFC 5545 als PUBLIC liest.
     */
    public function getClassification(): ?string {
        $class = strtoupper($this->getText('CLASS') ?? '');

        return $class === '' ? null : $class;
    }

    /** @return list<string> */
    public function getCategories(): array {
        $categories = [];
        foreach ($this->getProperties('CATEGORIES') as $property) {
            array_push($categories, ...$property->getParts());
        }

        return array_values(array_unique($categories));
    }

    /**
     * UIDs aus RELATED-TO mit der genannten Beziehung; ohne RELTYPE gilt PARENT
     * (RFC 5545 §3.2.15).
     *
     * @return list<string>
     */
    public function getRelatedTo(string $relationType = 'PARENT'): array {
        $relationType = strtoupper($relationType);
        $uids = [];
        foreach ($this->getProperties('RELATED-TO') as $property) {
            $uid = trim($property->getText());
            if ($uid !== '' && strtoupper($property->getParameter('RELTYPE') ?? 'PARENT') === $relationType) {
                $uids[] = $uid;
            }
        }

        return $uids;
    }

    /** Organisator ohne "mailto:". */
    public function getOrganizer(): ?string {
        $value = $this->getProperty('ORGANIZER')?->getValue();

        return $value === null ? null : self::stripMailto($value);
    }

    /** @return list<string> Adressen der Teilnehmer ohne "mailto:" */
    public function getAttendees(): array {
        return array_map(static fn (Property $p): string => self::stripMailto($p->getValue()), $this->getProperties('ATTENDEE'));
    }

    /** DTSTART ohne Uhrzeit (VALUE=DATE). */
    public function isAllDay(): bool {
        $start = $this->getProperty('DTSTART');

        return $start !== null && self::isDateValue($start);
    }

    public function getStart(DateTimeZone $default): ?DateTimeImmutable {
        return self::dateOf($this->getProperty('DTSTART'), $default);
    }

    public function getDuration(): ?DateInterval {
        $value = $this->getText('DURATION');

        return $value === null || $value === '' ? null : self::parseDuration($value);
    }

    private static function parseDuration(string $value): ?DateInterval {
        $negative = str_starts_with($value, '-');
        try {
            $interval = new DateInterval(ltrim($value, '+-'));
        } catch (Throwable) {
            return null;
        }
        $interval->invert = $negative ? 1 : 0;

        return $interval;
    }

    /** @throws InvalidArgumentException for a rule {@see RecurrenceRule} cannot resolve */
    public function getRecurrenceRule(): ?RecurrenceRule {
        $value = $this->getProperty('RRULE')?->getValue() ?? '';
        $start = $this->getProperty('DTSTART');
        if ($start !== null && self::isDateValue($start)) {
            // RFC 5545 §3.3.10: Ohne Uhrzeit in DTSTART sind diese Teile zu übergehen.
            $value = preg_replace('/(?<![^:;])BY(?:HOUR|MINUTE|SECOND)=[^;]*/i', '', $value) ?? $value;
        }

        return trim($value) === '' ? null : RecurrenceRule::fromString($value);
    }

    public function getRecurrenceId(DateTimeZone $default): ?DateTimeImmutable {
        return self::dateOf($this->getProperty('RECURRENCE-ID'), $default);
    }

    /** @return list<DateTimeImmutable> */
    public function getExceptionDates(DateTimeZone $default): array {
        $dates = [];
        foreach ($this->getProperties('EXDATE') as $property) {
            foreach ($property->getParts() as $part) {
                $date = self::parseDate($part, $property, $default);
                if ($date !== null) {
                    $dates[] = $date;
                }
            }
        }

        return $dates;
    }

    /**
     * Zusätzliche Termine einer Serie (RDATE). Nur ein Wert als Zeitraum (VALUE=PERIOD)
     * nennt ein eigenes Ende; sonst gilt die Dauer der Serie.
     *
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable|null}>
     */
    public function getRecurrenceDates(DateTimeZone $default): array {
        $dates = [];
        foreach ($this->getProperties('RDATE') as $property) {
            foreach ($property->getParts() as $part) {
                [$from, $to] = explode('/', $part, 2) + [1 => ''];
                $start = self::parseDate($from, $property, $default);
                if ($start === null) {
                    continue;
                }
                $end = null;
                if ($to !== '') {
                    $duration = self::parseDuration($to);
                    $end = $duration !== null ? $start->add($duration) : self::parseDate($to, $property, $default);
                }
                $dates[] = ['start' => $start, 'end' => $end];
            }
        }

        return $dates;
    }

    /** CREATED; RFC 5545 verlangt UTC, eine Angabe ohne Zone gilt deshalb als UTC. */
    public function getCreated(): ?DateTimeImmutable {
        return self::dateOf($this->getProperty('CREATED'), new DateTimeZone('UTC'));
    }

    /** LAST-MODIFIED, sonst DTSTAMP; ohne Zone als UTC gelesen. */
    public function getLastModified(): ?DateTimeImmutable {
        return self::dateOf($this->getProperty('LAST-MODIFIED') ?? $this->getProperty('DTSTAMP'), new DateTimeZone('UTC'));
    }

    /** IANA-Name, eine pfadartige Variante ("/mozilla.org/.../Europe/Berlin") oder ein Windows-Name ("W. Europe Standard Time"). */
    public static function zoneOf(?string $tzid): ?DateTimeZone {
        $tzid = trim((string) $tzid, " \"");
        if ($tzid === '') {
            return null;
        }
        $candidates = [$tzid, ltrim($tzid, '/')];
        $segments = explode('/', trim($tzid, '/'));
        if (count($segments) >= 2) {
            $candidates[] = implode('/', array_slice($segments, -2));
        }
        if (class_exists(IntlTimeZone::class)) {
            $windows = IntlTimeZone::getIDForWindowsID($tzid);
            if ($windows) {
                $candidates[] = $windows;
            }
        }
        foreach ($candidates as $candidate) {
            try {
                return new DateTimeZone($candidate);
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    protected static function isDateValue(Property $property): bool {
        return strtoupper((string) $property->getParameter('VALUE')) === 'DATE' || preg_match('/^\d{8}$/', trim($property->getValue())) === 1;
    }

    protected static function dateOf(?Property $property, DateTimeZone $default): ?DateTimeImmutable {
        return $property === null ? null : self::parseDate(trim($property->getValue()), $property, $default);
    }

    private static function parseDate(string $value, Property $property, DateTimeZone $default): ?DateTimeImmutable {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})(Z)?)?$/', trim($value), $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $zone = ($m[7] ?? '') === 'Z' ? new DateTimeZone('UTC') : (self::zoneOf($property->getParameter('TZID')) ?? $default);
        $time = ($m[4] ?? '') !== '' ? sprintf('%s:%s:%s', $m[4], $m[5] ?? '00', $m[6] ?? '00') : '00:00:00';
        try {
            return new DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]} {$time}", $zone);
        } catch (Throwable) {
            return null;
        }
    }

    private static function stripMailto(string $value): string {
        $value = trim($value);

        return stripos($value, 'mailto:') === 0 ? trim(substr($value, 7)) : $value;
    }
}
