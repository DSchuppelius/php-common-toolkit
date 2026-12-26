<?php
/*
 * Created on   : Mon Sep 28 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RecurrenceRule.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\ICalendar;

use CommonToolkit\Helper\Data\StringHelper;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * RRULE (RFC 5545 §3.3.10) for the frequencies DAILY, WEEKLY, MONTHLY and
 * YEARLY with INTERVAL, COUNT, UNTIL, BYDAY (with ordinals), BYMONTHDAY,
 * BYMONTH, BYSETPOS and WKST, and with one time of day (BYHOUR, BYMINUTE,
 * BYSECOND). Occurrences keep the wall-clock time of DTSTART across
 * daylight-saving changes.
 *
 * Everything else would give wrong dates and is rejected: sub-daily
 * frequencies, BYWEEKNO, BYYEARDAY, several times a day, other calendars
 * (RSCALE), unknown parts and values that cannot be read. Only parts named
 * `X-…` are skipped.
 */
final class RecurrenceRule {
    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    /** Known parts and the values each entry may have; an unknown one is rejected. */
    private const PARTS = [
        'FREQ' => 'DAILY|WEEKLY|MONTHLY|YEARLY',
        'INTERVAL' => '\d+',
        'COUNT' => '\d+',
        'UNTIL' => '\d{8}(?:T\d{6}Z?)?',
        'BYDAY' => '(?:[+-]?\d{1,2})?(?:MO|TU|WE|TH|FR|SA|SU)',
        'BYMONTHDAY' => '[+-]?\d{1,2}',
        'BYMONTH' => '\d{1,2}',
        'BYSETPOS' => '[+-]?\d+',
        'BYHOUR' => '[01]?\d|2[0-3]',
        'BYMINUTE' => '[0-5]?\d',
        'BYSECOND' => '[0-5]?\d',
        'WKST' => 'MO|TU|WE|TH|FR|SA|SU',
        // RFC 7529: the defaults, written out.
        'RSCALE' => 'GREGORIAN',
        'SKIP' => 'OMIT',
    ];

    private const LISTS = ['BYDAY', 'BYMONTHDAY', 'BYMONTH', 'BYSETPOS'];

    /**
     * Zeiträume ohne Termin je Aufruf, als Schutz vor Regeln, die nie treffen.
     * Reicht bei „jeden Sonntag“ als Tagesregel für über 125 Jahre ab DTSTART.
     */
    private const MAX_EMPTY_PERIODS = 40000;

    /** Distinct values read per BY list; every period evaluates all of them. */
    private const MAX_LIST = 400;

    /** Larger intervals reach beyond any calendar and overflow the date arithmetic. */
    private const MAX_INTERVAL = 100000;

    /**
     * @param list<array{0: int, 1: int}> $byDay       [ordinal (0 = every), ISO weekday]
     * @param list<int>                   $byMonthDay
     * @param list<int>                   $byMonth
     * @param list<int>                   $bySetPos
     * @param array{0: ?int, 1: ?int, 2: ?int} $time hour, minute, second; null = as in DTSTART
     */
    private function __construct(
        private readonly string $frequency,
        private readonly int $interval,
        private readonly ?int $count,
        private readonly ?DateTimeImmutable $until,
        private readonly bool $untilIsLocal,
        private readonly array $byDay,
        private readonly array $byMonthDay,
        private readonly array $byMonth,
        private readonly array $bySetPos,
        private readonly array $time,
        private readonly int $weekStart,
        private readonly string $raw,
    ) {}

    /** @throws InvalidArgumentException for rules that cannot be resolved (see class) */
    public static function fromString(string $rule): self {
        $parts = [];
        foreach (explode(';', trim(preg_replace('/^RRULE:/i', '', trim($rule)) ?? '')) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($key !== '') {
                $parts[strtoupper(trim($key))] = strtoupper(trim($value));
            }
        }
        self::check(isset($parts['FREQ']), 'FREQ is missing');
        $lists = [];
        foreach ($parts as $key => $value) {
            if (str_starts_with($key, 'X-')) {
                continue;
            }
            $pattern = self::PARTS[$key] ?? null;
            $lists[$key] = self::list($value);
            self::check($pattern !== null && preg_grep("/^(?:{$pattern})$/D", $lists[$key], PREG_GREP_INVERT) === [], "{$key}={$value}");
            self::check(count($lists[$key]) === 1 || in_array($key, self::LISTS, true), "{$key}={$value}");
        }
        // RFC 5545 forbids the pair, and no reading of it is obvious.
        self::check($parts['FREQ'] !== 'WEEKLY' || ($lists['BYMONTHDAY'] ?? []) === [], 'FREQ=WEEKLY with BYMONTHDAY');

        $byDay = [];
        foreach ($lists['BYDAY'] ?? [] as $day) {
            $byDay[] = [(int) substr($day, 0, -2), self::WEEKDAYS[substr($day, -2)]];
        }

        return new self(
            frequency: $parts['FREQ'],
            interval: min(self::MAX_INTERVAL, max(1, (int) ($parts['INTERVAL'] ?? 1))),
            count: isset($parts['COUNT']) ? max(0, (int) $parts['COUNT']) : null,
            until: self::until($parts['UNTIL'] ?? ''),
            untilIsLocal: !str_ends_with($parts['UNTIL'] ?? '', 'Z'),
            byDay: $byDay,
            byMonthDay: self::integers($lists['BYMONTHDAY'] ?? []),
            byMonth: self::integers($lists['BYMONTH'] ?? []),
            bySetPos: self::integers($lists['BYSETPOS'] ?? []),
            time: array_map(static fn (string $key): ?int => isset($lists[$key]) ? (int) $lists[$key][0] : null, ['BYHOUR', 'BYMINUTE', 'BYSECOND']),
            weekStart: self::WEEKDAYS[$parts['WKST'] ?? 'MO'] ?? 1,
            raw: trim($rule),
        );
    }

    /** @throws InvalidArgumentException */
    private static function check(bool $supported, string $part): void {
        if (!$supported) {
            throw new InvalidArgumentException('Unsupported recurrence rule: ' . StringHelper::truncate($part, 60));
        }
    }

    /** A date alone lasts until its end; an impossible one would move into the next month. */
    private static function until(string $value): ?DateTimeImmutable {
        if ($value === '') {
            return null;
        }
        $until = date_create_immutable(rtrim($value, 'Z') . (strlen($value) === 8 ? 'T235959' : ''), new DateTimeZone('UTC'));
        self::check($until !== false && checkdate((int) substr($value, 4, 2), (int) substr($value, 6, 2), (int) substr($value, 0, 4)), "UNTIL={$value}");

        return $until ?: null;
    }

    public function getFrequency(): string {
        return $this->frequency;
    }

    public function getCount(): ?int {
        return $this->count;
    }

    /** End of the series; without `Z` the wall-clock time of DTSTART, given as UTC. */
    public function getUntil(): ?DateTimeImmutable {
        return $this->until;
    }

    /** UNTIL ohne `Z` ist Ortszeit in der Zone von DTSTART (RFC 5545 §3.3.10). */
    private function untilFor(DateTimeImmutable $start): ?DateTimeImmutable {
        return $this->until !== null && $this->untilIsLocal
            ? new DateTimeImmutable($this->until->format('Y-m-d H:i:s'), $start->getTimezone())
            : $this->until;
    }

    public function __toString(): string {
        return $this->raw;
    }

    /**
     * Occurrence starts from DTSTART (inclusive, counted even if it does not
     * match the rule) up to and including $until of the window.
     *
     * With $windowStart, occurrences between DTSTART and that moment may be
     * left out: a rule without COUNT then starts right before the window, so
     * a daily series is found however long ago it began.
     *
     * @return list<DateTimeImmutable>
     */
    public function occurrences(DateTimeImmutable $start, DateTimeImmutable $windowEnd, int $max = 1000, ?DateTimeImmutable $windowStart = null): array {
        $out = [$start];
        $generated = 1;
        $periodStart = $this->periodStart($start);
        $until = $this->untilFor($start);
        $first = $windowStart !== null && $this->count === null ? $this->periodBefore($periodStart, $windowStart) : 0;
        $empty = 0;
        for ($period = $first; $empty < self::MAX_EMPTY_PERIODS && count($out) < $max; $period++) {
            $from = $this->advance($periodStart, $period);
            if ($from > $windowEnd || ($until !== null && $from > $until)) {
                return $out;
            }
            $found = $generated;
            $candidates = $this->candidates($from, $start);
            foreach ($candidates as $candidate) {
                if ($candidate <= $start) {
                    continue;
                }
                if (($until !== null && $candidate > $until) || $candidate > $windowEnd
                    || ($this->count !== null && $generated >= $this->count)) {
                    return $out;
                }
                $out[] = $candidate;
                $generated++;
                if (count($out) >= $max) {
                    return $out;
                }
            }
            if ($generated === $found) {
                $empty++;
            }
        }

        return $out;
    }

    /** First day of the period that contains DTSTART. */
    private function periodStart(DateTimeImmutable $start): DateTimeImmutable {
        $day = $start->setTime(0, 0);

        return match ($this->frequency) {
            'DAILY' => $day,
            'WEEKLY' => $day->modify('-' . (((int) $day->format('N') - $this->weekStart + 7) % 7) . ' days'),
            'MONTHLY' => $day->modify('first day of this month'),
            default => $day->setDate((int) $day->format('Y'), 1, 1),
        };
    }

    /** Index of a period that ends before $moment, at most two periods earlier than necessary. */
    private function periodBefore(DateTimeImmutable $periodStart, DateTimeImmutable $moment): int {
        $moment = $moment->setTimezone($periodStart->getTimezone());
        $months = ((int) $moment->format('Y') - (int) $periodStart->format('Y')) * 12 + (int) $moment->format('n') - (int) $periodStart->format('n');
        $days = intdiv($moment->getTimestamp() - $periodStart->getTimestamp(), 86400);
        $steps = match ($this->frequency) {
            'DAILY' => $days,
            'WEEKLY' => intdiv($days, 7),
            'MONTHLY' => $months,
            default => intdiv($months, 12),
        };

        return max(0, intdiv($steps, $this->interval) - 2);
    }

    private function advance(DateTimeImmutable $periodStart, int $period): DateTimeImmutable {
        $steps = $period * $this->interval;

        return match ($this->frequency) {
            'DAILY' => $periodStart->modify("+{$steps} days"),
            'WEEKLY' => $periodStart->modify('+' . ($steps * 7) . ' days'),
            'MONTHLY' => $periodStart->modify("+{$steps} months"),
            default => $periodStart->modify("+{$steps} years"),
        };
    }

    /** @return list<DateTimeImmutable> sorted candidates of one period with the time of the rule or of DTSTART */
    private function candidates(DateTimeImmutable $period, DateTimeImmutable $start): array {
        $days = match ($this->frequency) {
            'DAILY' => [$period],
            'WEEKLY' => $this->weekDays($period, $start),
            'MONTHLY' => $this->monthDays($period, $start),
            default => $this->yearDays($period, $start),
        };
        // Keyed by date: `BYDAY=FR,-1FR` names the last Friday twice, but it is one occurrence.
        $unique = [];
        foreach ($days as $day) {
            if ($this->matchesFilters($day)) {
                $unique[$day->format('Y-m-d')] = $day;
            }
        }
        $days = array_values($unique);
        usort($days, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);
        $days = $this->applySetPos($days);
        $time = [$this->time[0] ?? (int) $start->format('H'), $this->time[1] ?? (int) $start->format('i'), $this->time[2] ?? (int) $start->format('s')];

        return array_map(static fn (DateTimeImmutable $d): DateTimeImmutable => $d->setTime(...$time), $days);
    }

    /** @return list<DateTimeImmutable> */
    private function weekDays(DateTimeImmutable $weekStart, DateTimeImmutable $start): array {
        $weekdays = $this->byDay === [] ? [(int) $start->format('N')] : array_map(static fn (array $d): int => $d[1], $this->byDay);
        $days = [];
        foreach ($weekdays as $weekday) {
            $days[] = $weekStart->modify('+' . (($weekday - $this->weekStart + 7) % 7) . ' days');
        }

        return $days;
    }

    /** @return list<DateTimeImmutable> */
    private function monthDays(DateTimeImmutable $month, DateTimeImmutable $start): array {
        if ($this->byMonthDay !== [] || $this->byDay !== []) {
            return $this->daysInRange($month, $month->modify('last day of this month'));
        }
        $length = (int) $month->format('t');
        $day = (int) $start->format('j');

        return $day <= $length ? [$month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)] : [];
    }

    /** @return list<DateTimeImmutable> */
    private function yearDays(DateTimeImmutable $year, DateTimeImmutable $start): array {
        if ($this->byMonth === [] && ($this->byMonthDay !== [] || $this->byDay !== [])) {
            return $this->daysInRange($year, $year->setDate((int) $year->format('Y'), 12, 31));
        }
        $months = $this->byMonth !== [] ? $this->byMonth : [(int) $start->format('n')];
        $days = [];
        foreach ($months as $month) {
            $first = $year->setDate((int) $year->format('Y'), $month, 1);
            array_push($days, ...$this->monthDays($first, $start));
        }

        return $days;
    }

    /**
     * Days that BYMONTHDAY and BYDAY select between the first day of a month
     * and the last day of the same or a later month. With both, a day has to
     * meet both ("Friday the 13th").
     *
     * @return list<DateTimeImmutable>
     */
    private function daysInRange(DateTimeImmutable $from, DateTimeImmutable $to): array {
        $weekdays = $this->weekdaysInRange($from, $to);
        if ($this->byMonthDay === []) {
            return $weekdays;
        }
        $allowed = [];
        foreach ($weekdays as $day) {
            $allowed[$day->format('Y-m-d')] = true;
        }
        $days = [];
        for ($month = $from; $month <= $to; $month = $month->modify('+1 month')) {
            $length = (int) $month->format('t');
            foreach ($this->byMonthDay as $number) {
                $number = $number < 0 ? $length + $number + 1 : $number;
                if ($number < 1 || $number > $length) {
                    continue;
                }
                $day = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $number);
                if ($this->byDay === [] || isset($allowed[$day->format('Y-m-d')])) {
                    $days[] = $day;
                }
            }
        }

        return $days;
    }

    /**
     * Weekdays of BYDAY between two dates; an ordinal selects the n-th (or
     * n-th last) match within the range.
     *
     * @return list<DateTimeImmutable>
     */
    private function weekdaysInRange(DateTimeImmutable $from, DateTimeImmutable $to): array {
        $days = [];
        $found = [];
        foreach ($this->byDay as [$ordinal, $weekday]) {
            // Once per weekday: the list may name hundreds of ordinals.
            if (!isset($found[$weekday])) {
                $found[$weekday] = [];
                for ($day = $from->modify('+' . (($weekday - (int) $from->format('N') + 7) % 7) . ' days'); $day <= $to; $day = $day->modify('+7 days')) {
                    $found[$weekday][] = $day;
                }
            }
            $matches = $found[$weekday];
            if ($ordinal === 0) {
                array_push($days, ...$matches);
            } else {
                $index = $ordinal > 0 ? $ordinal - 1 : count($matches) + $ordinal;
                if (isset($matches[$index])) {
                    $days[] = $matches[$index];
                }
            }
        }

        return $days;
    }

    private function matchesFilters(DateTimeImmutable $day): bool {
        if ($this->byMonth !== [] && !in_array((int) $day->format('n'), $this->byMonth, true)) {
            return false;
        }
        if ($this->frequency === 'DAILY' && $this->byDay !== [] && !in_array((int) $day->format('N'), array_map(static fn (array $d): int => $d[1], $this->byDay), true)) {
            return false;
        }
        if ($this->frequency === 'DAILY' && $this->byMonthDay !== []) {
            $length = (int) $day->format('t');
            $monthDays = array_map(static fn (int $d): int => $d < 0 ? $length + $d + 1 : $d, $this->byMonthDay);
            if (!in_array((int) $day->format('j'), $monthDays, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<DateTimeImmutable> $days
     * @return list<DateTimeImmutable>
     */
    private function applySetPos(array $days): array {
        if ($this->bySetPos === [] || $days === []) {
            return $days;
        }
        $selected = [];
        foreach ($this->bySetPos as $position) {
            $index = $position > 0 ? $position - 1 : count($days) + $position;
            if (isset($days[$index])) {
                $selected[] = $days[$index];
            }
        }
        usort($selected, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        return array_values(array_unique($selected, SORT_REGULAR));
    }

    /**
     * @param list<string> $values
     * @return list<int>
     */
    private static function integers(array $values): array {
        return array_values(array_unique(array_map('intval', $values)));
    }

    /** @return list<string> */
    private static function list(string $value): array {
        $values = array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== '');

        return array_slice(array_values(array_unique($values)), 0, self::MAX_LIST);
    }
}
