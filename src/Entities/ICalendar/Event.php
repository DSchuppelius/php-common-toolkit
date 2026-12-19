<?php
/*
 * Created on   : Mon Sep 28 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Event.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Entities\ICalendar;

use DateTimeImmutable;
use DateTimeZone;

/**
 * VEVENT of an iCalendar document. The properties it shares with VTODO and
 * the date handling (TZID with IANA and Windows names, UTC, VALUE=DATE,
 * floating times in the given default zone) live in {@see Component}.
 */
final class Event extends Component {
    /** DTEND, otherwise DTSTART + DURATION; null without either. */
    public function getEnd(DateTimeZone $default): ?DateTimeImmutable {
        $end = self::dateOf($this->getProperty('DTEND'), $default);
        if ($end !== null) {
            return $end;
        }
        $start = $this->getStart($default);
        $duration = $this->getDuration();

        return $start !== null && $duration !== null ? $start->add($duration) : null;
    }

    /** DTEND carries a time part (not VALUE=DATE). */
    public function endHasTime(): bool {
        $end = $this->getProperty('DTEND');

        return $end !== null && !self::isDateValue($end);
    }

    public function isTransparent(): bool {
        return strtoupper($this->getText('TRANSP') ?? '') === 'TRANSPARENT';
    }
}
