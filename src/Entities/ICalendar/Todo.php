<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Todo.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\ICalendar;

use DateTimeImmutable;
use DateTimeZone;

/**
 * VTODO eines iCalendar-Dokuments (RFC 5545 §3.6.2). Gemeinsame Eigenschaften
 * und die Datumslogik stehen in {@see Component}; hier kommen Fälligkeit,
 * Erledigung und Fortschritt dazu.
 *
 * Outlook selbst schreibt kein VTODO (MS-STANOICAL V0055, Outlook 2007 bis
 * 2024 und das neue Outlook). Aufgaben aus Outlook kommen über Werkzeuge wie
 * Outlook CalDav Synchronizer in eine .ics-Datei: DTSTART als Datum, DUE um
 * 23:59:59 mit dem Windows-Zonennamen als TZID, COMPLETED in UTC, PRIORITY
 * 1/5/9 für hoch/normal/niedrig.
 */
final class Todo extends Component {
    /** DUE, sonst DTSTART + DURATION; null ohne beides. */
    public function getDue(DateTimeZone $default): ?DateTimeImmutable {
        $due = self::dateOf($this->getProperty('DUE'), $default);
        if ($due !== null) {
            return $due;
        }
        $start = $this->getStart($default);
        $duration = $this->getDuration();

        return $start !== null && $duration !== null ? $start->add($duration) : null;
    }

    /** DUE trägt eine Uhrzeit (nicht VALUE=DATE); false ohne DUE, wie {@see Event::endHasTime()}. */
    public function dueHasTime(): bool {
        $due = $this->getProperty('DUE');

        return $due !== null && !self::isDateValue($due);
    }

    /** COMPLETED; RFC 5545 verlangt UTC, eine Angabe ohne Zone gilt deshalb als UTC. */
    public function getCompleted(): ?DateTimeImmutable {
        return self::dateOf($this->getProperty('COMPLETED'), new DateTimeZone('UTC'));
    }

    /**
     * Erledigt nach STATUS:COMPLETED; ohne STATUS genügt ein COMPLETED-Zeitpunkt.
     * Ein anderer STATUS gewinnt gegen einen liegengebliebenen COMPLETED-Wert.
     */
    public function isCompleted(): bool {
        $status = $this->getStatus();

        return $status === 'COMPLETED' || ($status === null && $this->has('COMPLETED'));
    }

    /** PERCENT-COMPLETE 0 bis 100; null ohne Angabe oder bei ungültigem Wert. */
    public function getPercentComplete(): ?int {
        $value = $this->getText('PERCENT-COMPLETE') ?? '';

        return ctype_digit($value) && (int) $value <= 100 ? (int) $value : null;
    }
}
