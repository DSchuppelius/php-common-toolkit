<?php
/*
 * Created on   : Mon Sep 28 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Document.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\ICalendar;

use DateTimeImmutable;
use DateTimeZone;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;

/**
 * Parsed iCalendar document: its VEVENTs, grouped into series by UID, the
 * expansion of a series within a window, its VTODOs, and the properties of the
 * VCALENDAR itself (such as the iTIP METHOD).
 */
final class Document {
    use ErrorLog;

    /** Instances computed per series before the window is applied. */
    private const MAX_INSTANCES = 100000;

    /**
     * @param list<Event> $events
     * @param list<Property> $calendarProperties properties of the VCALENDAR component itself
     * @param list<Todo> $todos
     */
    public function __construct(private readonly array $events, private readonly array $calendarProperties = [], private readonly array $todos = []) {}

    /** @return list<Property> */
    public function getCalendarProperties(string $name): array {
        $name = strtoupper($name);

        return array_values(array_filter($this->calendarProperties, static fn (Property $p): bool => $p->getName() === $name));
    }

    public function getCalendarProperty(string $name): ?Property {
        return $this->getCalendarProperties($name)[0] ?? null;
    }

    /**
     * iTIP method (RFC 5546) in upper case, e.g. REQUEST, REPLY or CANCEL;
     * null for a plain calendar without scheduling semantics.
     */
    public function getMethod(): ?string {
        $method = strtoupper(trim($this->getCalendarProperty('METHOD')?->getValue() ?? ''));

        return $method === '' ? null : $method;
    }

    /** @return list<Event> */
    public function getEvents(): array {
        return $this->events;
    }

    /** @return list<Todo> Aufgaben (VTODO) in der Reihenfolge der Datei */
    public function getTodos(): array {
        return $this->todos;
    }

    /**
     * Events grouped by UID (a series and its overrides); events without UID
     * form groups of their own.
     *
     * @return list<list<Event>>
     */
    public function getSeries(): array {
        $groups = [];
        foreach ($this->events as $index => $event) {
            $uid = $event->getUid();
            $groups[$uid !== '' ? 'u:' . $uid : 'i:' . $index][] = $event;
        }

        return array_values($groups);
    }

    /**
     * Instances of a series that overlap the window: ending after $from (or,
     * without end, starting after it) and starting before $until. RDATEs are
     * added, EXDATEs removed, overrides (RECURRENCE-ID) replace their instance;
     * a group without RRULE and RDATE yields its events as they are.
     *
     * Of a series whose rule {@see RecurrenceRule} rejects, only the dates the
     * file itself names remain: DTSTART, RDATEs and the overrides. A warning is logged;
     * to tell the user, check {@see Component::getRecurrenceRule()} beforehand.
     *
     * @param list<Event> $group
     * @return list<Occurrence>
     */
    public static function expand(array $group, DateTimeImmutable $from, DateTimeImmutable $until, DateTimeZone $zone, int $max = 1000): array {
        $master = null;
        $overrides = [];
        foreach ($group as $event) {
            $recurrenceId = $event->getRecurrenceId($zone);
            if ($recurrenceId !== null) {
                $overrides[$recurrenceId->getTimestamp()] = $event;
            } elseif ($event->has('RRULE') || $event->has('RDATE')) {
                $master = $event;
            }
        }

        $out = [];
        if ($master === null) {
            foreach ($group as $event) {
                $start = $event->getStart($zone);
                $end = $event->getEnd($zone);
                if ($start !== null && self::overlaps($start, $end, $from, $until)) {
                    $out[] = new Occurrence($event, $start, $end, $event->getRecurrenceId($zone) ?? $start);
                }
            }

            return $out;
        }

        $start = $master->getStart($zone);
        if ($start === null) {
            return [];
        }
        try {
            $rule = $master->getRecurrenceRule();
        } catch (InvalidArgumentException $e) {
            $rule = null;
            self::logWarning('iCalendar series reduced to the dates in the file. ' . $e->getMessage());
        }
        $masterEnd = $master->getEnd($zone);
        $length = $masterEnd !== null ? $masterEnd->getTimestamp() - $start->getTimestamp() : null;
        $excluded = [];
        foreach ($master->getExceptionDates($zone) as $date) {
            $excluded[$date->getTimestamp()] = true;
        }

        $starts = $rule === null ? self::namedStarts($start, $overrides) : self::instances($rule, $start, $length ?? 0, $overrides, $from, $until, $zone);
        $periodEnds = [];
        $additional = $master->getRecurrenceDates($zone);
        if ($additional !== []) {
            $byTimestamp = [];
            foreach ($starts as $instance) {
                $byTimestamp[$instance->getTimestamp()] = $instance;
            }
            foreach ($additional as $date) {
                $key = $date['start']->getTimestamp();
                $byTimestamp[$key] ??= $start->setTimestamp($key);
                if ($date['end'] !== null) {
                    $periodEnds[$key] = $date['end']->setTimezone($start->getTimezone());
                }
            }
            ksort($byTimestamp);
            $starts = array_values($byTimestamp);
        }
        foreach ($starts as $instance) {
            if (count($out) >= $max) {
                break;
            }
            $key = $instance->getTimestamp();
            if (isset($excluded[$key])) {
                continue;
            }
            $event = $overrides[$key] ?? $master;
            $instanceStart = isset($overrides[$key]) ? ($event->getStart($zone) ?? $instance) : $instance;
            $instanceEnd = isset($overrides[$key])
                ? $event->getEnd($zone)
                : ($periodEnds[$key] ?? ($length !== null ? $instance->setTimestamp($instance->getTimestamp() + $length) : null));
            if (!self::overlaps($instanceStart, $instanceEnd, $from, $until)) {
                continue;
            }
            $out[] = new Occurrence($event, $instanceStart, $instanceEnd, $instance);
        }

        return $out;
    }

    /**
     * @param array<int, Event> $overrides
     * @return list<DateTimeImmutable>
     */
    private static function namedStarts(DateTimeImmutable $start, array $overrides): array {
        $timestamps = array_unique([$start->getTimestamp(), ...array_keys($overrides)]);
        sort($timestamps);

        return array_map(static fn (int $timestamp): DateTimeImmutable => $start->setTimestamp($timestamp), $timestamps);
    }

    /**
     * Instances of the rule that can touch the window. Those long before it
     * are not computed, except where an override moves one into the window.
     *
     * @param array<int, Event> $overrides Timestamp of the replaced instance -> override
     * @return list<DateTimeImmutable>
     */
    private static function instances(RecurrenceRule $rule, DateTimeImmutable $start, int $length, array $overrides, DateTimeImmutable $from, DateTimeImmutable $until, DateTimeZone $zone): array {
        $windowStart = $from->setTimestamp($from->getTimestamp() - max(0, $length));
        $instances = [];
        // With COUNT the rule is evaluated from DTSTART and yields those as well.
        foreach ($rule->getCount() === null ? $overrides : [] as $timestamp => $event) {
            $moved = $event->getStart($zone);
            if ($timestamp < $windowStart->getTimestamp() && $moved !== null && self::overlaps($moved, $event->getEnd($zone), $from, $until)) {
                $replaced = $start->setTimestamp($timestamp);
                foreach ($rule->occurrences($start, $replaced, self::MAX_INSTANCES, $replaced) as $instance) {
                    if ($instance->getTimestamp() === $timestamp) {
                        $instances[$timestamp] = $instance;
                    }
                }
            }
        }
        foreach ($rule->occurrences($start, $until, self::MAX_INSTANCES, $windowStart) as $instance) {
            $instances[$instance->getTimestamp()] = $instance;
        }
        ksort($instances);

        return array_values($instances);
    }

    private static function overlaps(DateTimeImmutable $start, ?DateTimeImmutable $end, DateTimeImmutable $from, DateTimeImmutable $until): bool {
        return ($end ?? $start) > $from && $start < $until;
    }
}
