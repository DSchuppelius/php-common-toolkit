<?php
/*
 * Created on   : Mon Sep 28 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ICalendarParserTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\ICalendar\{Document, Occurrence, RecurrenceRule};
use CommonToolkit\Exceptions\Parsers\DocumentLimitExceededException;
use CommonToolkit\Parsers\ICalendarParser;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

class ICalendarParserTest extends BaseTestCase {
    private DateTimeZone $berlin;

    protected function setUp(): void {
        parent::setUp();
        $this->berlin = new DateTimeZone('Europe/Berlin');
    }

    private function ics(string $events): string {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//DE\r\n{$events}END:VCALENDAR\r\n";
    }

    /**
     * @param list<Occurrence> $occurrences
     * @return list<string>
     */
    private function starts(array $occurrences): array {
        return array_map(static fn (Occurrence $o): string => $o->getStart()->format('Y-m-d H:i'), $occurrences);
    }

    public function test_reads_properties_with_unfolding_escapes_and_parameters(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VEVENT\r\nUID:a-1\r\nSUMMARY:Baustelle\\, Nord\r\nDESCRIPTION:Zeile 1\\nZeile\r\n  2\r\n"
            . "DTSTART;TZID=\"W. Europe Standard Time\":20260915T080000\r\nDURATION:PT2H30M\r\n"
            . "ORGANIZER;CN=\"Chef: Anna\":mailto:anna@example.org\r\nATTENDEE;CN=Bob:MAILTO:bob@example.org\r\n"
            . "CATEGORIES:Arbeit,Kunde A\r\nCATEGORIES:Arbeit\r\nTRANSP:TRANSPARENT\r\nLOCATION:Köln\r\n"
            . "DIES IST KEINE GUELTIGE ZEILE\r\nBEGIN:VALARM\r\nSUMMARY:Erinnerung\r\nEND:VALARM\r\nEND:VEVENT\r\n"
        ));
        $event = $document->getEvents()[0];

        $this->assertSame('Baustelle, Nord', $event->getSummary());
        $this->assertSame("Zeile 1\nZeile 2", $event->getDescription());
        $this->assertSame('2026-09-15 08:00 Europe/Berlin', $event->getStart($this->berlin)?->format('Y-m-d H:i e'));
        $this->assertSame('10:30', $event->getEnd($this->berlin)?->format('H:i'));
        $this->assertSame('anna@example.org', $event->getOrganizer());
        $this->assertSame(['bob@example.org'], $event->getAttendees());
        $this->assertSame(['Arbeit', 'Kunde A'], $event->getCategories());
        $this->assertTrue($event->isTransparent());
        $this->assertFalse($event->isAllDay());
        $this->assertSame('Köln', $event->getLocation());
    }

    public function test_utc_floating_and_all_day_values(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VEVENT\nUID:u\nDTSTART:20260915T060000Z\nDTEND:20260915T070000Z\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:f\nDTSTART:20260915T080000\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:d\nDTSTART;VALUE=DATE:20260915\nDTEND;VALUE=DATE:20260916\nEND:VEVENT\n"
        ));
        [$utc, $floating, $allDay] = $document->getEvents();

        $this->assertSame('08:00', $utc->getStart($this->berlin)?->setTimezone($this->berlin)->format('H:i'));
        $this->assertSame('08:00 Europe/Berlin', $floating->getStart($this->berlin)?->format('H:i e'));
        $this->assertTrue($allDay->isAllDay());
        $this->assertFalse($allDay->endHasTime());
        $this->assertSame('2026-09-15', $allDay->getStart($this->berlin)?->format('Y-m-d'));
    }

    public function test_weekly_series_with_exdate_and_override_keeps_wall_clock_over_dst(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VEVENT\nUID:s\nSUMMARY:Jour fixe\nDTSTART;TZID=Europe/Berlin:20261014T090000\nDTEND;TZID=Europe/Berlin:20261014T100000\n"
            . "RRULE:FREQ=WEEKLY;BYDAY=WE;COUNT=5\nEXDATE;TZID=Europe/Berlin:20261021T090000\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:s\nSUMMARY:Jour fixe (verschoben)\nRECURRENCE-ID;TZID=Europe/Berlin:20261028T090000\n"
            . "DTSTART;TZID=Europe/Berlin:20261029T140000\nDTEND;TZID=Europe/Berlin:20261029T150000\nEND:VEVENT\n"
        ));
        $series = $document->getSeries();
        $this->assertCount(1, $series);

        $occurrences = Document::expand($series[0], new DateTimeImmutable('2026-10-01', $this->berlin), new DateTimeImmutable('2026-12-31', $this->berlin), $this->berlin);

        $this->assertSame(['2026-10-14 09:00', '2026-10-29 14:00', '2026-11-04 09:00', '2026-11-11 09:00'], $this->starts($occurrences));
        $this->assertSame('Jour fixe (verschoben)', $occurrences[1]->getEvent()->getSummary());
        $this->assertSame('2026-10-28 09:00', $occurrences[1]->getRecurrenceStart()->format('Y-m-d H:i'));
        $this->assertSame('10:00', $occurrences[2]->getEnd()?->format('H:i'));
        $this->assertSame('+01:00', $occurrences[2]->getStart()->format('P'));
    }

    public function test_window_limits_the_expansion(): void {
        $document = ICalendarParser::fromString($this->ics("BEGIN:VEVENT\nUID:d\nDTSTART:20260901T070000\nRRULE:FREQ=DAILY;INTERVAL=2\nEND:VEVENT\n"));
        $occurrences = Document::expand($document->getSeries()[0], new DateTimeImmutable('2026-09-05', $this->berlin), new DateTimeImmutable('2026-09-10', $this->berlin), $this->berlin);

        $this->assertSame(['2026-09-05 07:00', '2026-09-07 07:00', '2026-09-09 07:00'], $this->starts($occurrences));
    }

    public function test_monthly_and_yearly_rules(): void {
        $start = new DateTimeImmutable('2026-01-30 10:00', $this->berlin);
        $end = new DateTimeImmutable('2026-12-31', $this->berlin);
        $fmt = static fn (array $dates): array => array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d'), $dates);

        $this->assertSame(['2026-01-30', '2026-02-27', '2026-03-27'], $fmt(RecurrenceRule::fromString('FREQ=MONTHLY;BYDAY=-1FR;COUNT=3')->occurrences($start, $end)));
        $this->assertSame(['2026-01-30', '2026-02-27', '2026-03-31'], $fmt(RecurrenceRule::fromString('FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1;COUNT=3')->occurrences($start, $end)));
        $this->assertSame(['2026-01-30', '2026-03-30', '2026-04-30'], $fmt(RecurrenceRule::fromString('FREQ=MONTHLY;BYMONTHDAY=30;UNTIL=20260501T000000Z')->occurrences($start, $end)));
        $this->assertSame(['2026-01-30', '2026-05-10'], $fmt(RecurrenceRule::fromString('FREQ=YEARLY;BYMONTH=5;BYDAY=2SU')->occurrences($start, $end)));
        $this->assertSame(['2026-01-30', '2026-02-02', '2026-02-04'], $fmt(RecurrenceRule::fromString('FREQ=WEEKLY;BYDAY=MO,WE;COUNT=3')->occurrences($start, $end)));
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function combinedRules(): array {
        return [
            'Freitag der 13.' => ['2026-02-13', 'FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13;COUNT=4', ['2026-02-13', '2026-03-13', '2026-11-13', '2027-08-13']],
            'erster Samstag ab dem 7.' => ['2026-01-10', 'FREQ=MONTHLY;BYDAY=SA;BYMONTHDAY=7,8,9,10,11,12,13;COUNT=3', ['2026-01-10', '2026-02-07', '2026-03-07']],
            'US-Wahltag' => ['2024-11-05', 'FREQ=YEARLY;INTERVAL=4;BYMONTH=11;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8;COUNT=3', ['2024-11-05', '2028-11-07', '2032-11-02']],
            'Freitag der 13., jährlich' => ['2026-02-13', 'FREQ=YEARLY;BYDAY=FR;BYMONTHDAY=13;COUNT=4', ['2026-02-13', '2026-03-13', '2026-11-13', '2027-08-13']],
            '20. Montag im Jahr' => ['2026-05-18', 'FREQ=YEARLY;BYDAY=20MO;COUNT=3', ['2026-05-18', '2027-05-17', '2028-05-15']],
            'letzter Sonntag im Jahr' => ['2026-12-27', 'FREQ=YEARLY;BYDAY=-1SU;COUNT=2', ['2026-12-27', '2027-12-26']],
            'jeder Donnerstag im Jahr' => ['2026-12-17', 'FREQ=YEARLY;BYDAY=TH;COUNT=4', ['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07']],
            'Monatsletzter, jährlich' => ['2026-11-30', 'FREQ=YEARLY;BYMONTHDAY=-1;COUNT=3', ['2026-11-30', '2026-12-31', '2027-01-31']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('combinedRules')]
    public function test_combined_parts_follow_the_standard(string $start, string $rule, array $expected): void {
        $dates = RecurrenceRule::fromString($rule)->occurrences(new DateTimeImmutable($start . ' 09:00', $this->berlin), new DateTimeImmutable('2040-01-01', $this->berlin));

        $this->assertSame($expected, array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d'), $dates));
    }

    /** @return array<string, array{string}> */
    public static function unsupportedRules(): array {
        return [
            'Kalenderwoche' => ['FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO'],
            'Tag im Jahr' => ['FREQ=YEARLY;BYYEARDAY=100'],
            'mehrere Uhrzeiten' => ['FREQ=DAILY;BYHOUR=9,15'],
            'unbekannter Teil' => ['FREQ=DAILY;BYEASTER=0'],
            'Monatstag in Wochenregel' => ['FREQ=WEEKLY;BYMONTHDAY=13'],
            'unlesbarer Wochentag' => ['FREQ=WEEKLY;BYDAY=MO,DI'],
            'unlesbarer Monatstag' => ['FREQ=MONTHLY;BYMONTHDAY=erster'],
            'unlesbares Ende' => ['FREQ=DAILY;UNTIL=2026-12-31'],
            'leeres Ende' => ['FREQ=DAILY;UNTIL='],
            'ohne Frequenz' => ['BYDAY=MO'],
            'untertägig' => ['FREQ=HOURLY'],
            'unmögliches Ende' => ['FREQ=DAILY;UNTIL=20260230'],
            'unmögliche Uhrzeit des Endes' => ['FREQ=DAILY;UNTIL=20260228T250000Z'],
            'unlesbare Anzahl' => ['FREQ=DAILY;COUNT=drei'],
            'anderer Kalender' => ['FREQ=YEARLY;RSCALE=CHINESE'],
            'Schaltmonat' => ['FREQ=YEARLY;BYMONTH=5L'],
        ];
    }

    #[DataProvider('unsupportedRules')]
    public function test_rules_that_cannot_be_resolved_are_rejected(string $rule): void {
        $this->expectException(InvalidArgumentException::class);
        RecurrenceRule::fromString($rule);
    }

    public function test_parts_without_effect_are_accepted(): void {
        $start = new DateTimeImmutable('2026-06-01 09:00', $this->berlin);
        $rule = RecurrenceRule::fromString('RRULE:FREQ=DAILY;RSCALE=GREGORIAN;SKIP=OMIT;WKST=SU;BYDAY=;X-HINWEIS=1;BYHOUR=9;BYMINUTE=30;BYSECOND=0;COUNT=2;');

        // DTSTART zählt mit, auch wenn die Regel eine andere Uhrzeit nennt.
        $this->assertSame(['2026-06-01 09:00', '2026-06-01 09:30'], array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d H:i'), $rule->occurrences($start, $start->modify('+1 year'))));
    }

    /** Ganztägige Termine haben keine Uhrzeit: BYHOUR ist dort zu übergehen (RFC 5545 §3.3.10). */
    public function test_times_in_the_rule_of_an_all_day_event_are_ignored(): void {
        $event = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;VALUE=DATE:20260601\r\nRRULE:FREQ=DAILY;BYHOUR=9,15;BYMINUTE=0;COUNT=2\r\nEND:VEVENT\r\n";

        $this->assertSame(['2026-06-01 00:00', '2026-06-02 00:00'], $this->expand($event, '2026-05-01', '2026-07-01'));
    }

    public function test_a_rejected_rule_leaves_the_dates_the_file_names(): void {
        $series = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:20260511T090000\r\nRRULE:FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO\r\nEND:VEVENT\r\n";
        $override = "BEGIN:VEVENT\r\nUID:a\r\nRECURRENCE-ID;TZID=Europe/Berlin:20270517T090000\r\nDTSTART;TZID=Europe/Berlin:20270518T100000\r\nEND:VEVENT\r\n";

        $this->assertSame(['2026-05-11 09:00', '2027-05-18 10:00'], $this->expand($series . $override, '2026-01-01', '2028-01-01'));
    }

    public function test_impossible_dates_do_not_roll_over(): void {
        $event = ICalendarParser::fromString($this->ics("BEGIN:VEVENT\r\nUID:a\r\nDTSTART;VALUE=DATE:20260230\r\nDTEND:20260231T100000Z\r\nEXDATE:20260229T100000Z,20280229T100000Z\r\nEND:VEVENT\r\n"))->getEvents()[0];

        $this->assertNull($event->getStart($this->berlin));
        $this->assertNull($event->getEnd($this->berlin));
        $this->assertSame(['2028-02-29'], array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d'), $event->getExceptionDates($this->berlin)));
    }

    /** @return list<string> */
    private function expand(string $events, string $from, string $until): array {
        $group = ICalendarParser::fromString($this->ics($events))->getSeries()[0];

        return $this->starts(Document::expand($group, new DateTimeImmutable($from, $this->berlin), new DateTimeImmutable($until, $this->berlin), $this->berlin));
    }

    /** Eine tägliche Serie endete früher 10.000 Tage nach DTSTART. */
    public function test_old_series_reach_any_window(): void {
        $daily = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:19810101T090000\r\n";

        $this->assertSame(['2026-12-21 09:00', '2026-12-22 09:00'], $this->expand($daily . "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n", '2026-12-21', '2026-12-23'));
        // Jeder dritte Tag bleibt im Takt von DTSTART, UNTIL gilt weiter.
        $expected = [];
        for ($day = new DateTimeImmutable('1981-01-01 09:00', $this->berlin); $day < new DateTimeImmutable('2026-12-15', $this->berlin); $day = $day->modify('+3 days')) {
            if ($day >= new DateTimeImmutable('2026-12-01', $this->berlin)) {
                $expected[] = $day->format('Y-m-d H:i');
            }
        }
        $this->assertSame($expected, $this->expand($daily . "RRULE:FREQ=DAILY;INTERVAL=3;UNTIL=20261214T225959Z\r\nEND:VEVENT\r\n", '2026-12-01', '2026-12-31'));
        $this->assertSame(['2026-12-21 09:00'], $this->expand($daily . "RRULE:FREQ=DAILY;BYMONTH=12;BYDAY=MO\r\nEND:VEVENT\r\n", '2026-12-15', '2026-12-28'));
    }

    /** Mit COUNT zählt die Serie ab DTSTART und muss das Fenster trotzdem erreichen. */
    public function test_old_counted_series_reach_any_window(): void {
        $daily = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:%s\r\nRRULE:%s\r\nEND:VEVENT\r\n";

        $this->assertSame(['2026-12-21 09:00', '2026-12-22 09:00'], $this->expand(sprintf($daily, '19950101T090000', 'FREQ=DAILY;COUNT=20000'), '2026-12-21', '2026-12-23'));
        $this->assertSame(['2026-12-18 09:00', '2026-12-21 09:00'], $this->expand(sprintf($daily, '19950102T090000', 'FREQ=DAILY;BYDAY=MO,TU,WE,TH,FR;COUNT=9000'), '2026-12-18', '2026-12-22'));
        $this->assertSame(['2026-12-20 09:00'], $this->expand(sprintf($daily, '19500101T090000', 'FREQ=DAILY;BYDAY=SU;COUNT=5000'), '2026-12-15', '2026-12-26'));
        // Der 10.000. Termin nach dem 01.01.1995 ist der 18.05.2022.
        $this->assertSame(['2022-05-18 09:00'], $this->expand(sprintf($daily, '19950101T090000', 'FREQ=DAILY;COUNT=10000'), '2022-05-18', '2022-05-25'));
    }

    public function test_occurrences_are_complete_without_a_window_start(): void {
        $start = new DateTimeImmutable('1995-01-01 09:00', $this->berlin);
        $dates = RecurrenceRule::fromString('FREQ=DAILY')->occurrences($start, new DateTimeImmutable('2026-12-31 23:59', $this->berlin), 20000);

        $this->assertCount(11688, $dates);
        $this->assertSame('2026-12-31 09:00', $dates[11687]->format('Y-m-d H:i'));
    }

    /** Eine Regel ohne möglichen Tag darf nicht bis zum Fensterende suchen. */
    public function test_a_rule_that_never_matches_ends(): void {
        $started = microtime(true);
        $dates = RecurrenceRule::fromString('FREQ=DAILY;BYMONTH=13')->occurrences(new DateTimeImmutable('1000-01-01', $this->berlin), new DateTimeImmutable('9999-12-31', $this->berlin));

        $this->assertCount(1, $dates);
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function untilValues(): array {
        return [
            'ganztägig bis Datum' => ['DTSTART;VALUE=DATE:20260601', '20260603', ['2026-06-01 00:00', '2026-06-02 00:00', '2026-06-03 00:00']],
            'kurz nach Mitternacht bis Datum' => ['DTSTART;TZID=Europe/Berlin:20260601T003000', '20260603', ['2026-06-01 00:30', '2026-06-02 00:30', '2026-06-03 00:30']],
            'spät am Abend bis Datum' => ['DTSTART;TZID=America/New_York:20260601T230000', '20260602', ['2026-06-01 23:00', '2026-06-02 23:00']],
            'Ortszeit vor dem Termin' => ['DTSTART;TZID=Europe/Berlin:20260601T100000', '20260603T090000', ['2026-06-01 10:00', '2026-06-02 10:00']],
            'Ortszeit des Termins' => ['DTSTART;TZID=America/New_York:20260601T100000', '20260602T100000', ['2026-06-01 10:00', '2026-06-02 10:00']],
            'UTC' => ['DTSTART;TZID=Europe/Berlin:20260601T100000', '20260602T080000Z', ['2026-06-01 10:00', '2026-06-02 10:00']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('untilValues')]
    public function test_until_is_read_in_the_zone_of_the_start(string $start, string $until, array $expected): void {
        $event = "BEGIN:VEVENT\r\nUID:a\r\n{$start}\r\nRRULE:FREQ=DAILY;UNTIL={$until}\r\nEND:VEVENT\r\n";

        $this->assertSame($expected, $this->expand($event, '2026-05-01', '2026-07-01'));
    }

    public function test_long_events_and_moved_instances_reach_into_the_window(): void {
        // Zehn Tage lang: Der Termin vom 28.11. ragt in das Fenster.
        $long = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:19901128T090000\r\nDTEND;TZID=Europe/Berlin:19901208T090000\r\nRRULE:FREQ=YEARLY\r\nEND:VEVENT\r\n";
        $this->assertSame(['2026-11-28 09:00'], $this->expand($long, '2026-12-05', '2026-12-07'));

        $series = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:19990104T090000\r\nRRULE:FREQ=WEEKLY\r\nEND:VEVENT\r\n";
        $override = "BEGIN:VEVENT\r\nUID:a\r\nRECURRENCE-ID;TZID=Europe/Berlin:%s\r\nDTSTART;TZID=Europe/Berlin:20261223T100000\r\nEND:VEVENT\r\n";
        // Aus dem Jahr 2010 in das Fenster verschoben; der Dienstag gehört nicht zur Serie.
        $this->assertSame(['2026-12-23 10:00', '2026-12-21 09:00'], $this->expand($series . sprintf($override, '20100104T090000'), '2026-12-20', '2026-12-27'));
        $this->assertSame(['2026-12-21 09:00'], $this->expand($series . sprintf($override, '20100105T090000'), '2026-12-20', '2026-12-27'));
    }

    public function test_a_day_named_twice_is_one_occurrence(): void {
        $event = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:20261204T090000\r\nRRULE:FREQ=MONTHLY;BYDAY=FR,-1FR;COUNT=5\r\nEND:VEVENT\r\n";

        $this->assertSame(['2026-12-04 09:00', '2026-12-11 09:00', '2026-12-18 09:00', '2026-12-25 09:00', '2027-01-01 09:00'], $this->expand($event, '2026-12-01', '2027-02-01'));
    }

    public function test_many_exceptions_and_values_cost_linear_time(): void {
        $event = static function (int $n): string {
            $dates = array_map(static fn (int $i): string => gmdate('Ymd\THis\Z', 946_720_800 + $i * 3600), range(0, $n - 1));

            return "BEGIN:VEVENT\r\nUID:a\r\nDTSTART:20000101T100000Z\r\nEXDATE:" . implode(',', $dates) . "\r\nRRULE:FREQ=DAILY;COUNT=9000\r\nEND:VEVENT\r\n";
        };
        $values = static fn (int $n): string => "BEGIN:VEVENT\r\nUID:a\r\nDTSTART:20000101T100000Z\r\nRRULE:FREQ=MONTHLY;INTERVAL=99999999999999999999;BYDAY=99MO;BYSETPOS=" . implode(',', range(1, $n)) . "\r\nEND:VEVENT\r\n";
        $expand = fn (string $input): array => $this->expand($input, '2022-01-01', '2022-02-01');

        $this->assertCount(31, self::assertLinearTime(100_000, $event, $expand));
        $this->assertSame([], self::assertLinearTime(100_000, $values, $expand));
    }

    public function test_size_limit(): void {
        $ics = $this->ics("BEGIN:VEVENT\r\nUID:a\r\nEND:VEVENT\r\n");

        $this->assertCount(1, ICalendarParser::fromString($ics, strlen($ics))->getEvents());
        try {
            ICalendarParser::fromString($ics, strlen($ics) - 1);
            $this->fail('DocumentLimitExceededException erwartet.');
        } catch (DocumentLimitExceededException $e) {
            $this->assertSame(DocumentLimitExceededException::KIND_BYTES, $e->getKind());
        }
    }

    public function test_reads_itip_method_and_sequence(): void {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//DE\r\nMETHOD:cancel\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nTZNAME:CET\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VEVENT\r\nUID:meeting-1\r\nSEQUENCE:3\r\nSTATUS:CANCELLED\r\nORGANIZER;CN=Erika Muster:mailto:erika@example.test\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED;ROLE=OPT-PARTICIPANT:mailto:max@example.test\r\nDTSTART:20270510T080000Z\r\n"
            . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nSEQUENCE:9\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $document = ICalendarParser::fromString($ics);
        $event = $document->getEvents()[0];

        $this->assertSame('CANCEL', $document->getMethod());
        $this->assertSame('-//Test//DE', $document->getCalendarProperty('prodid')?->getValue());
        // Eigenschaften verschachtelter Komponenten gehören weder zum Kalender noch zum Termin.
        $this->assertNull($document->getCalendarProperty('TZNAME'));
        $this->assertSame(3, $event->getSequence());
        $this->assertSame('erika@example.test', $event->getOrganizer());
        $this->assertSame('ACCEPTED', $event->getProperty('ATTENDEE')?->getParameter('PARTSTAT'));
    }

    public function test_plain_calendar_has_no_method_and_sequence_defaults_to_zero(): void {
        $document = ICalendarParser::fromString($this->ics("BEGIN:VEVENT\r\nUID:a\r\nSEQUENCE:x1\r\nDTSTART:20270510T080000Z\r\nEND:VEVENT\r\n"));

        $this->assertNull($document->getMethod());
        $this->assertSame(0, $document->getEvents()[0]->getSequence());
        $this->assertNull((new Document([]))->getMethod());
    }

    public function test_rejects_data_without_calendar(): void {
        $this->expectException(RuntimeException::class);
        ICalendarParser::fromString("BEGIN:VEVENT\nUID:x\nEND:VEVENT\n");
    }

    /** @return list<Occurrence> */
    private function june(string $lines): array {
        $series = ICalendarParser::fromString($this->ics($lines))->getSeries();
        $this->assertCount(1, $series);

        return Document::expand($series[0], new DateTimeImmutable('2026-06-01', $this->berlin), new DateTimeImmutable('2026-07-01', $this->berlin), $this->berlin);
    }

    public function test_additional_dates_join_the_series(): void {
        $occurrences = $this->june(
            "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Berlin:20260601T090000\r\nDURATION:PT1H\r\nRRULE:FREQ=WEEKLY;COUNT=2\r\n"
            // Zusatztermin in UTC, einer doppelt zur Regel, einer ausgenommen, einer vor dem Fenster
            . "RDATE:20260603T120000Z\r\nRDATE;TZID=Europe/Berlin:20260608T090000,20260620T090000,20260515T090000\r\n"
            . "EXDATE;TZID=Europe/Berlin:20260620T090000\r\nEND:VEVENT\r\n"
        );

        $this->assertSame(['2026-06-01 09:00', '2026-06-03 14:00', '2026-06-08 09:00'], $this->starts($occurrences));
        $this->assertSame('2026-06-03 15:00 Europe/Berlin', $occurrences[1]->getEnd()?->format('Y-m-d H:i e'));
    }

    public function test_additional_dates_without_a_rule_and_with_an_override(): void {
        $occurrences = $this->june(
            "BEGIN:VEVENT\r\nUID:a\r\nSUMMARY:Serie\r\nDTSTART;TZID=Europe/Berlin:20260601T090000\r\nDURATION:PT1H\r\n"
            . "RDATE;TZID=Europe/Berlin:20260603T090000,20260605T090000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:a\r\nSUMMARY:Verlegt\r\nRECURRENCE-ID;TZID=Europe/Berlin:20260605T090000\r\nDTSTART;TZID=Europe/Berlin:20260606T110000\r\nEND:VEVENT\r\n"
        );

        $this->assertSame(['2026-06-01 09:00', '2026-06-03 09:00', '2026-06-06 11:00'], $this->starts($occurrences));
        $this->assertSame('Verlegt', $occurrences[2]->getEvent()->getSummary());
    }

    public function test_a_period_brings_its_own_end(): void {
        $occurrences = $this->june(
            "BEGIN:VEVENT\r\nUID:a\r\nDTSTART:20260601T090000Z\r\nDURATION:PT1H\r\n"
            . "RDATE;VALUE=PERIOD:20260602T090000Z/PT3H,20260603T090000Z/20260603T093000Z\r\nEND:VEVENT\r\n"
        );

        $this->assertSame(['10:00', '12:00', '09:30'], array_map(static fn (Occurrence $o): ?string => $o->getEnd()?->format('H:i'), $occurrences));
    }

    public function test_additional_days_of_an_all_day_series(): void {
        $occurrences = $this->june("BEGIN:VEVENT\r\nUID:a\r\nDTSTART;VALUE=DATE:20260601\r\nDTEND;VALUE=DATE:20260602\r\nRDATE;VALUE=DATE:20260610,20260612\r\nEND:VEVENT\r\n");

        $this->assertSame(['2026-06-01 00:00', '2026-06-10 00:00', '2026-06-12 00:00'], $this->starts($occurrences));
    }
}
