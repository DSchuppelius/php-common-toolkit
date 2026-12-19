<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ICalendarTodoTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Entities\ICalendar\{Document, Todo};
use CommonToolkit\Parsers\ICalendarParser;
use DateTimeZone;
use Tests\Contracts\BaseTestCase;

/**
 * Aufgaben (VTODO) lesen — nur erfundene Daten.
 */
class ICalendarTodoTest extends BaseTestCase {
    /**
     * Outlook schreibt selbst kein VTODO (MS-STANOICAL V0055); Aufgaben aus
     * Outlook kommen über Outlook CalDav Synchronizer in diese Form: DTSTART
     * als Datum, DUE um 23:59:59, beide mit dem Windows-Zonennamen, COMPLETED
     * in UTC, PRIORITY 1/5/9, CLASS immer, VALARM mit Standardtext.
     */
    private const OUTLOOK_TASKS = "BEGIN:VCALENDAR\r\n"
        . "VERSION:2.0\r\n"
        . "PRODID:-//Beispiel//Aufgabenexport//DE\r\n"
        . "BEGIN:VTIMEZONE\r\n"
        . "TZID:W. Europe Standard Time\r\n"
        . "BEGIN:STANDARD\r\n"
        . "DTSTART:16011028T030000\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\r\n"
        . "TZOFFSETFROM:+0200\r\n"
        . "TZOFFSETTO:+0100\r\n"
        . "END:STANDARD\r\n"
        . "END:VTIMEZONE\r\n"
        . "BEGIN:VTODO\r\n"
        . "UID:00000000-aufgabe-0001\r\n"
        . "DTSTAMP:20270104T081500Z\r\n"
        . "CREATED:20270103T170000Z\r\n"
        . "LAST-MODIFIED:20270104T081500Z\r\n"
        . "SEQUENCE:2\r\n"
        . "SUMMARY:Angebot Musterbau\\, Halle 3 nachfassen\r\n"
        . "DESCRIPTION:Rückruf bei Frau Beispiel\\nTermin vorschlagen\r\n"
        . "DTSTART;TZID=W. Europe Standard Time;VALUE=DATE:20270104\r\n"
        . "DUE;TZID=W. Europe Standard Time:20270108T235959\r\n"
        . "STATUS:IN-PROCESS\r\n"
        . "PERCENT-COMPLETE:25\r\n"
        . "PRIORITY:1\r\n"
        . "CLASS:PRIVATE\r\n"
        . "CATEGORIES:Vertrieb,Kunde Nord\r\n"
        . "RRULE:FREQ=WEEKLY;COUNT=4;INTERVAL=1;BYDAY=FR\r\n"
        . "BEGIN:VALARM\r\n"
        . "DESCRIPTION:This is a task reminder\r\n"
        . "ACTION:DISPLAY\r\n"
        . "TRIGGER;RELATED=START;VALUE=DURATION:PT9H\r\n"
        . "END:VALARM\r\n"
        . "END:VTODO\r\n"
        . "BEGIN:VTODO\r\n"
        . "UID:00000000-aufgabe-0002\r\n"
        . "DTSTAMP:20270106T120000Z\r\n"
        . "SUMMARY:Unterlagen ablegen\r\n"
        . "DUE;TZID=W. Europe Standard Time:20270105T235959\r\n"
        . "COMPLETED:20270105T143000Z\r\n"
        . "STATUS:COMPLETED\r\n"
        . "PERCENT-COMPLETE:100\r\n"
        . "PRIORITY:9\r\n"
        . "CLASS:PUBLIC\r\n"
        . "END:VTODO\r\n"
        . "END:VCALENDAR\r\n";

    private DateTimeZone $berlin;

    protected function setUp(): void {
        parent::setUp();
        $this->berlin = new DateTimeZone('Europe/Berlin');
    }

    private function ics(string $components): string {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//DE\r\n{$components}END:VCALENDAR\r\n";
    }

    public function test_reads_outlook_tasks_in_synchronizer_form(): void {
        $document = ICalendarParser::fromString(self::OUTLOOK_TASKS);

        $this->assertSame([], $document->getEvents());
        $this->assertCount(2, $document->getTodos());
        [$open, $done] = $document->getTodos();

        $this->assertSame('00000000-aufgabe-0001', $open->getUid());
        $this->assertSame(2, $open->getSequence());
        $this->assertSame('Angebot Musterbau, Halle 3 nachfassen', $open->getSummary());
        $this->assertSame("Rückruf bei Frau Beispiel\nTermin vorschlagen", $open->getDescription());
        $this->assertTrue($open->isAllDay());
        $this->assertSame('2027-01-04 00:00 Europe/Berlin', $open->getStart(new DateTimeZone('UTC'))?->format('Y-m-d H:i e'));
        $this->assertTrue($open->dueHasTime());
        $this->assertSame('2027-01-08 23:59:59 +01:00', $open->getDue(new DateTimeZone('UTC'))?->format('Y-m-d H:i:s P'));
        $this->assertSame('IN-PROCESS', $open->getStatus());
        $this->assertFalse($open->isCompleted());
        $this->assertNull($open->getCompleted());
        $this->assertSame(25, $open->getPercentComplete());
        $this->assertSame(1, $open->getPriority());
        $this->assertSame('PRIVATE', $open->getClassification());
        $this->assertSame(['Vertrieb', 'Kunde Nord'], $open->getCategories());
        $this->assertSame('WEEKLY', $open->getRecurrenceRule()?->getFrequency());
        $this->assertSame(4, $open->getRecurrenceRule()->getCount());
        $this->assertSame('2027-01-03 17:00:00', $open->getCreated()?->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-04 08:15:00', $open->getLastModified()?->format('Y-m-d H:i:s'));
        // Eigenschaften des VALARM gehören nicht zur Aufgabe.
        $this->assertFalse($open->has('TRIGGER'));
        $this->assertCount(1, $open->getProperties('DESCRIPTION'));

        $this->assertTrue($done->isCompleted());
        $this->assertSame('2027-01-05 14:30:00 UTC', $done->getCompleted()?->format('Y-m-d H:i:s T'));
        $this->assertSame(100, $done->getPercentComplete());
        $this->assertSame(9, $done->getPriority());
        $this->assertSame('PUBLIC', $done->getClassification());
        $this->assertNull($done->getStart($this->berlin));
        $this->assertFalse($done->isAllDay());
    }

    public function test_due_dates_follow_the_event_date_rules(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VTODO\nUID:d\nDUE;VALUE=DATE:20270201\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:u\nDUE:20270201T070000Z\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:f\nDUE:20270201T090000\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:s\nDTSTART;TZID=Europe/Berlin:20270201T080000\nDURATION:P1DT2H\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:n\nSUMMARY:Ohne Termin\nEND:VTODO\n"
        ));
        [$date, $utc, $floating, $duration, $none] = $document->getTodos();

        $this->assertFalse($date->dueHasTime());
        $this->assertSame('2027-02-01 00:00 Europe/Berlin', $date->getDue($this->berlin)?->format('Y-m-d H:i e'));
        $this->assertSame('08:00', $utc->getDue($this->berlin)?->setTimezone($this->berlin)->format('H:i'));
        $this->assertSame('09:00 Europe/Berlin', $floating->getDue($this->berlin)?->format('H:i e'));
        $this->assertFalse($duration->dueHasTime());
        $this->assertSame('2027-02-02 10:00', $duration->getDue($this->berlin)?->format('Y-m-d H:i'));
        $this->assertNull($none->getDue($this->berlin));
        $this->assertNull($none->getPercentComplete());
        $this->assertSame(0, $none->getPriority());
        $this->assertNull($none->getStatus());
        $this->assertNull($none->getClassification());
    }

    public function test_completion_and_invalid_values(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VTODO\nUID:a\nCOMPLETED:20270105T143000Z\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:b\nSTATUS:needs-action\nCOMPLETED:20270105T143000Z\nPERCENT-COMPLETE:150\nPRIORITY:12\nEND:VTODO\n"
            . "BEGIN:VTODO\nUID:c\nSTATUS:CANCELLED\nPERCENT-COMPLETE:-5\nPRIORITY:hoch\nEND:VTODO\n"
        ));
        [$completedOnly, $reopened, $cancelled] = $document->getTodos();

        $this->assertTrue($completedOnly->isCompleted());
        $this->assertFalse($reopened->isCompleted());
        $this->assertSame('NEEDS-ACTION', $reopened->getStatus());
        $this->assertNull($reopened->getPercentComplete());
        $this->assertSame(0, $reopened->getPriority());
        $this->assertFalse($cancelled->isCompleted());
        $this->assertNull($cancelled->getPercentComplete());
        $this->assertSame(0, $cancelled->getPriority());
    }

    public function test_related_to_defaults_to_parent(): void {
        $todo = ICalendarParser::fromString($this->ics(
            "BEGIN:VTODO\nUID:kind\nRELATED-TO:eltern-1\nRELATED-TO;RELTYPE=CHILD:enkel-1\nRELATED-TO;RELTYPE=sibling:geschwister-1\nEND:VTODO\n"
        ))->getTodos()[0];

        $this->assertSame(['eltern-1'], $todo->getRelatedTo());
        $this->assertSame(['enkel-1'], $todo->getRelatedTo('child'));
        $this->assertSame(['geschwister-1'], $todo->getRelatedTo('SIBLING'));
    }

    public function test_events_stay_as_before_next_to_todos(): void {
        $document = ICalendarParser::fromString($this->ics(
            "BEGIN:VTODO\nUID:t1\nSUMMARY:Aufgabe\nEND:VTODO\n"
            . "BEGIN:VEVENT\nUID:e1\nSUMMARY:Termin\nDTSTART:20270201T080000Z\nSTATUS:CANCELLED\n"
            // Ungültig verschachtelt: die Aufgabe im Termin wird nicht gelesen und berührt den Termin nicht.
            . "BEGIN:VTODO\nUID:t-falsch\nSUMMARY:Verirrt\nEND:VTODO\nLOCATION:Halle 3\nEND:VEVENT\n"
            . "BEGIN:VTODO\nUID:t2\nSUMMARY:Zweite Aufgabe\nEND:VTODO\n"
        ));

        $this->assertCount(1, $document->getEvents());
        $event = $document->getEvents()[0];
        $this->assertSame('e1', $event->getUid());
        $this->assertSame('Termin', $event->getSummary());
        $this->assertSame('Halle 3', $event->getLocation());
        $this->assertSame('CANCELLED', $event->getStatus());
        $this->assertSame(['t1', 't2'], array_map(static fn (Todo $t): string => $t->getUid(), $document->getTodos()));
        $this->assertCount(1, $document->getSeries());
        $this->assertSame([], (new Document([]))->getTodos());
    }
}
