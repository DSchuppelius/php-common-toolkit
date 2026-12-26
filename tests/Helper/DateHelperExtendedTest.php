<?php
/*
 * Created on   : Wed Jan 08 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DateHelperExtendedTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\DateHelper;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class DateHelperExtendedTest extends BaseTestCase {
    public function test_get_age(): void {
        $birthDate = new DateTimeImmutable('2000-01-01');
        $referenceDate = new DateTimeImmutable('2025-06-15');

        $age = DateHelper::getAge($birthDate, $referenceDate);
        $this->assertEquals(25, $age);
    }

    /**
     * Referenzwerte des Excel-1900-Datumssystems (inkl. Lotus-1-2-3-Schaltjahr-Bug):
     * Serial 1 = 01.01.1900, Serial 59 = 28.02.1900, Serial 60 = fiktiver
     * 29.02.1900 (existiert real nicht), Serial 61 = 01.03.1900.
     */
    public function test_from_excel_serial_reference_values(): void {
        $this->assertSame('1900-01-01', DateHelper::fromExcelSerial(1)?->format('Y-m-d'));
        $this->assertSame('1900-02-28', DateHelper::fromExcelSerial(59)?->format('Y-m-d'));
        $this->assertSame('1900-03-01', DateHelper::fromExcelSerial(61)?->format('Y-m-d'));
        $this->assertSame('2026-07-01', DateHelper::fromExcelSerial(46204)?->format('Y-m-d'));

        // Nachkommastellen sind der Tagesbruchteil (Uhrzeit)
        $this->assertSame('2026-07-01 12:00:00', DateHelper::fromExcelSerial(46204.5)?->format('Y-m-d H:i:s'));

        // 1904-System (Mac): Serial 0 = 01.01.1904, kein Lotus-Bug
        $this->assertSame('1904-01-01', DateHelper::fromExcelSerial(0, true)?->format('Y-m-d'));
        $this->assertSame('1904-01-02', DateHelper::fromExcelSerial(1, true)?->format('Y-m-d'));
    }

    public function test_clamp_day_to_month(): void {
        // Überlaufende Tage werden auf den Monatsletzten geklemmt
        $this->assertSame('28.02.2023', DateHelper::clampDayToMonth('30.02.2023'));
        $this->assertSame('29.02.2024', DateHelper::clampDayToMonth('30.02.2024')); // Schaltjahr
        $this->assertSame('30.04.2024', DateHelper::clampDayToMonth('31.04.2024'));
        $this->assertSame('28.02.2023', DateHelper::clampDayToMonth('29.02.2023')); // kein Schaltjahr
        $this->assertSame('2023-02-28', DateHelper::clampDayToMonth('2023-02-30')); // ISO-Reihenfolge
        $this->assertSame('30-04-2024', DateHelper::clampDayToMonth('31-04-2024')); // Bindestrich
        $this->assertSame('30/04/2024', DateHelper::clampDayToMonth('31/04/2024')); // Slash

        // Zweistelliges Jahr (via expandYear) und angehängte Uhrzeit
        $this->assertSame('28.02.23', DateHelper::clampDayToMonth('30.02.23'));
        $this->assertSame('28.02.2023 14:30', DateHelper::clampDayToMonth('30.02.2023 14:30'));

        // Gültige Daten bleiben unverändert (idempotent)
        $this->assertSame('15.06.2025', DateHelper::clampDayToMonth('15.06.2025'));
        $this->assertSame('28.02.2023', DateHelper::clampDayToMonth('28.02.2023'));
        $this->assertSame('2024-02-29', DateHelper::clampDayToMonth('2024-02-29'));

        // Unbekannte/ungültige Eingaben unverändert
        $this->assertSame('kein datum', DateHelper::clampDayToMonth('kein datum'));
        $this->assertSame('20230230', DateHelper::clampDayToMonth('20230230')); // kompakt ohne Trenner
        $this->assertSame('30.13.2023', DateHelper::clampDayToMonth('30.13.2023')); // Monat ungültig
        $this->assertSame('', DateHelper::clampDayToMonth(''));
    }

    public function test_get_quarter(): void {
        $this->assertEquals(1, DateHelper::getQuarter(new DateTimeImmutable('2025-01-15')));
        $this->assertEquals(1, DateHelper::getQuarter(new DateTimeImmutable('2025-03-31')));
        $this->assertEquals(2, DateHelper::getQuarter(new DateTimeImmutable('2025-04-01')));
        $this->assertEquals(3, DateHelper::getQuarter(new DateTimeImmutable('2025-07-15')));
        $this->assertEquals(4, DateHelper::getQuarter(new DateTimeImmutable('2025-12-31')));
    }

    public function test_start_of_month(): void {
        $date = new DateTimeImmutable('2025-03-15 14:30:00');
        $start = DateHelper::startOfMonth($date);

        $this->assertEquals('2025-03-01', $start->format('Y-m-d'));
        $this->assertEquals('00:00:00', $start->format('H:i:s'));
    }

    public function test_end_of_month(): void {
        $date = new DateTimeImmutable('2025-03-15');
        $end = DateHelper::endOfMonth($date);

        $this->assertEquals('2025-03-31', $end->format('Y-m-d'));
        $this->assertEquals('23:59:59', $end->format('H:i:s'));
    }

    public function test_start_of_week(): void {
        // Mittwoch, 15.01.2025
        $date = new DateTimeImmutable('2025-01-15');
        $start = DateHelper::startOfWeek($date);

        $this->assertEquals('2025-01-13', $start->format('Y-m-d')); // Montag
        $this->assertEquals('1', $start->format('N')); // Tag 1 = Montag
    }

    public function test_end_of_week(): void {
        // Mittwoch, 15.01.2025
        $date = new DateTimeImmutable('2025-01-15');
        $end = DateHelper::endOfWeek($date);

        $this->assertEquals('2025-01-19', $end->format('Y-m-d')); // Sonntag
        $this->assertEquals('7', $end->format('N')); // Tag 7 = Sonntag
    }

    public function test_start_of_year(): void {
        $date = new DateTimeImmutable('2025-06-15');
        $start = DateHelper::startOfYear($date);

        $this->assertEquals('2025-01-01', $start->format('Y-m-d'));
    }

    public function test_end_of_year(): void {
        $date = new DateTimeImmutable('2025-06-15');
        $end = DateHelper::endOfYear($date);

        $this->assertEquals('2025-12-31', $end->format('Y-m-d'));
    }

    public function test_start_of_quarter(): void {
        $this->assertEquals('2025-01-01', DateHelper::startOfQuarter(new DateTimeImmutable('2025-02-15'))->format('Y-m-d'));
        $this->assertEquals('2025-04-01', DateHelper::startOfQuarter(new DateTimeImmutable('2025-05-15'))->format('Y-m-d'));
        $this->assertEquals('2025-07-01', DateHelper::startOfQuarter(new DateTimeImmutable('2025-08-15'))->format('Y-m-d'));
        $this->assertEquals('2025-10-01', DateHelper::startOfQuarter(new DateTimeImmutable('2025-11-15'))->format('Y-m-d'));
    }

    public function test_end_of_quarter(): void {
        $this->assertEquals('2025-03-31', DateHelper::endOfQuarter(new DateTimeImmutable('2025-02-15'))->format('Y-m-d'));
        $this->assertEquals('2025-06-30', DateHelper::endOfQuarter(new DateTimeImmutable('2025-05-15'))->format('Y-m-d'));
        $this->assertEquals('2025-09-30', DateHelper::endOfQuarter(new DateTimeImmutable('2025-08-15'))->format('Y-m-d'));
        $this->assertEquals('2025-12-31', DateHelper::endOfQuarter(new DateTimeImmutable('2025-11-15'))->format('Y-m-d'));
    }

    public function test_get_working_days(): void {
        // Eine normale Woche: Mo-Fr = 5 Arbeitstage
        $start = new DateTimeImmutable('2025-01-06'); // Montag
        $end = new DateTimeImmutable('2025-01-10'); // Freitag

        $this->assertEquals(5, DateHelper::getWorkingDays($start, $end));

        // Mit Wochenende: Mo-So = 5 Arbeitstage
        $end2 = new DateTimeImmutable('2025-01-12'); // Sonntag
        $this->assertEquals(5, DateHelper::getWorkingDays($start, $end2));

        // Mit Feiertag
        $holidays = ['2025-01-08'];
        $this->assertEquals(4, DateHelper::getWorkingDays($start, $end, $holidays));
    }

    public function test_get_easter_date(): void {
        // Bekannte Osterdaten
        $this->assertEquals('2024-03-31', DateHelper::getEasterDate(2024)->format('Y-m-d'));
        $this->assertEquals('2025-04-20', DateHelper::getEasterDate(2025)->format('Y-m-d'));
        $this->assertEquals('2026-04-05', DateHelper::getEasterDate(2026)->format('Y-m-d'));
    }

    public function test_get_german_holidays(): void {
        $holidays = DateHelper::getGermanHolidays(2025);

        $this->assertArrayHasKey('Neujahr', $holidays);
        $this->assertArrayHasKey('Karfreitag', $holidays);
        $this->assertArrayHasKey('Ostersonntag', $holidays);
        $this->assertArrayHasKey('Tag der Deutschen Einheit', $holidays);
        $this->assertArrayHasKey('Erster Weihnachtstag', $holidays);

        $this->assertEquals('2025-01-01', $holidays['Neujahr']->format('Y-m-d'));
        $this->assertEquals('2025-10-03', $holidays['Tag der Deutschen Einheit']->format('Y-m-d'));
    }

    public function test_is_german_holiday(): void {
        $this->assertTrue(DateHelper::isGermanHoliday(new DateTimeImmutable('2025-01-01')));
        $this->assertTrue(DateHelper::isGermanHoliday(new DateTimeImmutable('2025-12-25')));
        $this->assertFalse(DateHelper::isGermanHoliday(new DateTimeImmutable('2025-01-02')));
    }

    public function test_get_week_number(): void {
        $this->assertEquals(1, DateHelper::getWeekNumber(new DateTimeImmutable('2025-01-01')));
        $this->assertEquals(1, DateHelper::getWeekNumber(new DateTimeImmutable('2024-12-30'))); // Gehört zu KW 1 von 2025!
        $this->assertEquals(52, DateHelper::getWeekNumber(new DateTimeImmutable('2024-12-28'))); // KW 52 von 2024
    }

    public function test_get_day_of_year(): void {
        $this->assertEquals(1, DateHelper::getDayOfYear(new DateTimeImmutable('2025-01-01')));
        $this->assertEquals(365, DateHelper::getDayOfYear(new DateTimeImmutable('2025-12-31')));
        $this->assertEquals(366, DateHelper::getDayOfYear(new DateTimeImmutable('2024-12-31'))); // Schaltjahr
    }

    public function test_get_days_in_year(): void {
        $this->assertEquals(365, DateHelper::getDaysInYear(2025));
        $this->assertEquals(366, DateHelper::getDaysInYear(2024));
    }

    public function test_add_working_days(): void {
        $start = new DateTimeImmutable('2025-01-06'); // Montag
        $result = DateHelper::addWorkingDays($start, 5);

        $this->assertEquals('2025-01-13', $result->format('Y-m-d')); // Montag nächste Woche
    }

    public function test_is_working_day(): void {
        $this->assertTrue(DateHelper::isWorkingDay(new DateTimeImmutable('2025-01-06'))); // Montag
        $this->assertFalse(DateHelper::isWorkingDay(new DateTimeImmutable('2025-01-04'))); // Samstag
        $this->assertFalse(DateHelper::isWorkingDay(new DateTimeImmutable('2025-01-05'))); // Sonntag
    }

    public function test_get_next_working_day(): void {
        // Von Freitag zum Montag
        $friday = new DateTimeImmutable('2025-01-10');
        $next = DateHelper::getNextWorkingDay($friday);
        $this->assertEquals('2025-01-13', $next->format('Y-m-d'));

        // Von Montag zum Dienstag
        $monday = new DateTimeImmutable('2025-01-06');
        $next = DateHelper::getNextWorkingDay($monday);
        $this->assertEquals('2025-01-07', $next->format('Y-m-d'));
    }

    public function test_get_previous_working_day(): void {
        // Von Montag zum Freitag
        $monday = new DateTimeImmutable('2025-01-13');
        $prev = DateHelper::getPreviousWorkingDay($monday);
        $this->assertEquals('2025-01-10', $prev->format('Y-m-d'));
    }

    public function test_diff_in(): void {
        $start = new DateTimeImmutable('2025-01-01');
        $end = new DateTimeImmutable('2025-01-08');

        $this->assertEquals(7, DateHelper::diffIn($start, $end, 'days'));
        $this->assertEquals(1, DateHelper::diffIn($start, $end, 'weeks'));

        $start2 = new DateTimeImmutable('2024-01-01');
        $end2 = new DateTimeImmutable('2025-01-01');
        $this->assertEquals(1, DateHelper::diffIn($start2, $end2, 'years'));
        $this->assertEquals(12, DateHelper::diffIn($start2, $end2, 'months'));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function monthsBetweenInclusiveProvider(): array {
        return [
            'ganzes Jahr' => ['2025-01-01', '2025-12-31', 12],
            'Jahreswechsel mitten im Monat' => ['2025-12-15', '2026-12-14', 12],
            'ein Monat' => ['2025-01-01', '2025-01-31', 1],
            'Monatsende Januar bis Monatsende Februar' => ['2025-01-31', '2025-02-28', 1],
            'Schaltjahr Februar' => ['2024-02-01', '2024-02-29', 1],
            'halber Monat rundet ab' => ['2025-01-01', '2025-01-15', 0],
            'zwanzig Tage runden auf' => ['2025-01-01', '2025-01-20', 1],
            'ein Tag' => ['2025-01-01', '2025-01-01', 0],
            'zwei Jahre über Jahreswechsel' => ['2024-07-01', '2026-06-30', 24],
            'Monatsmitte bis Monatsmitte' => ['2025-01-16', '2025-02-15', 1],
            'Quartal über Jahreswechsel' => ['2025-11-01', '2026-01-31', 3],
        ];
    }

    #[DataProvider('monthsBetweenInclusiveProvider')]
    public function test_months_between_inclusive(string $from, string $to, int $expected): void {
        $this->assertSame($expected, DateHelper::monthsBetweenInclusive(new DateTimeImmutable($from), new DateTimeImmutable($to)));
    }

    public function test_months_between_inclusive_ignores_time_and_timezone(): void {
        $from = new DateTimeImmutable('2025-01-01 23:59:59', new DateTimeZone('Europe/Berlin'));
        $to = new DateTimeImmutable('2025-12-31 00:00:00', new DateTimeZone('America/New_York'));

        $this->assertSame(12, DateHelper::monthsBetweenInclusive($from, $to));
        // Auch ein veränderliches DateTime wird akzeptiert
        $this->assertSame(1, DateHelper::monthsBetweenInclusive(new DateTime('2025-03-01'), new DateTime('2025-03-31')));
    }

    public function test_months_between_inclusive_throws_when_end_before_start(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Das Ende (2025-01-01) darf nicht vor dem Beginn (2025-01-02) liegen.');

        DateHelper::monthsBetweenInclusive(new DateTimeImmutable('2025-01-02'), new DateTimeImmutable('2025-01-01'));
    }

    public function test_human_diff(): void {
        $now = new DateTimeImmutable('2025-01-08 12:00:00');
        $twoHoursAgo = new DateTimeImmutable('2025-01-08 10:00:00');
        $inTwoDays = new DateTimeImmutable('2025-01-10 12:00:00');

        $this->assertEquals('vor 2 Stunden', DateHelper::humanDiff($twoHoursAgo, $now, 'de'));
        $this->assertEquals('in 2 Tagen', DateHelper::humanDiff($inTwoDays, $now, 'de'));
        $this->assertEquals('2 hours ago', DateHelper::humanDiff($twoHoursAgo, $now, 'en'));
    }

    /** @return array<string, array{string, string, string, int}> */
    public static function backwardDifferences(): array {
        return [
            'Minuten über einen Tag' => ['2026-01-02 10:00:00', '2026-01-01 07:30:00', 'minutes', -1590],
            'Sekunden über einen Tag' => ['2026-01-02 10:00:00', '2026-01-01 07:30:00', 'seconds', -95400],
            'Minuten am selben Tag' => ['2026-01-02 10:00:00', '2026-01-02 07:30:10', 'minutes', -149],
            'Sekunden am selben Tag' => ['2026-01-02 10:00:00', '2026-01-02 07:30:10', 'seconds', -8990],
            'Stunden' => ['2026-01-02 10:00:00', '2026-01-01 07:30:00', 'hours', -26],
            'angebrochene Woche' => ['2026-01-11 00:00:00', '2026-01-01 00:00:00', 'weeks', -1],
        ];
    }

    #[DataProvider('backwardDifferences')]
    public function test_diff_in_mirrors_a_backward_difference(string $start, string $end, string $unit, int $expected): void {
        $this->assertSame($expected, DateHelper::diffIn(new DateTimeImmutable($start), new DateTimeImmutable($end), $unit));
        $this->assertSame(-$expected, DateHelper::diffIn(new DateTimeImmutable($end), new DateTimeImmutable($start), $unit));
    }

    /** @return array<string, array{string, int, int, int, string}> */
    public static function monthEndSteps(): array {
        return [
            'Monat endet früher' => ['2024-01-31', 0, 1, 0, '2024-02-29'],
            'rückwärts' => ['2024-03-31', 0, -1, 0, '2024-02-29'],
            'über den Jahreswechsel' => ['2024-12-31', 0, 2, 0, '2025-02-28'],
            'Schalttag plus ein Jahr' => ['2024-02-29', 0, 0, 1, '2025-02-28'],
            'Tage kommen nach dem Monatsschritt' => ['2024-01-31', 1, 1, 0, '2024-03-01'],
            'Laufzeitende am Letzten' => ['2024-01-31', -1, 1, 0, '2024-02-29'],
            'Laufzeitende in einem Monat mit 30 Tagen' => ['2024-03-31', -1, 1, 0, '2024-04-30'],
            'Laufzeitende bei Beginn am Ersten' => ['2024-02-01', -1, 1, 0, '2024-02-29'],
            'Uhrzeit bleibt' => ['2024-01-31 08:15:30', 0, 1, 0, '2024-02-29 08:15:30'],
            'nur Tage' => ['2024-01-31', 1, 0, 0, '2024-02-01'],
        ];
    }

    #[DataProvider('monthEndSteps')]
    public function test_add_to_date_stays_in_the_target_month(string $date, int $days, int $months, int $years, string $expected): void {
        $this->assertSame($expected, DateHelper::addToDate($date, $days, $months, $years));
    }

    public function test_period_bounds_keep_the_time_zone_of_the_date(): void {
        $date = new DateTimeImmutable('2024-05-31 22:00:00.5', new DateTimeZone('America/New_York'));

        $this->assertSame('2024-05-01T00:00:00.000-04:00', DateHelper::startOfMonth($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2024-05-31T23:59:59.000-04:00', DateHelper::endOfMonth($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2024-04-01T00:00:00.000-04:00', DateHelper::startOfQuarter($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2024-06-30T23:59:59.000-04:00', DateHelper::endOfQuarter($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2024-01-01T00:00:00.000-05:00', DateHelper::startOfYear($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('2024-12-31T23:59:59.000-05:00', DateHelper::endOfYear($date)->format('Y-m-d\TH:i:s.vP'));
        $this->assertSame('America/New_York', DateHelper::startOfMonth($date)->getTimezone()->getName());
    }

    public function test_corpus_christi_is_no_nationwide_holiday(): void {
        $this->assertArrayNotHasKey('Fronleichnam', DateHelper::getGermanHolidays(2026));
        $this->assertFalse(DateHelper::isGermanHoliday(new DateTimeImmutable('2026-06-04')));
        $this->assertSame(5, DateHelper::getWorkingDays(
            new DateTimeImmutable('2026-06-01'),
            new DateTimeImmutable('2026-06-05'),
            DateHelper::getGermanHolidays(2026)
        ));
        $this->assertSame('2026-06-04', DateHelper::getGermanMovableHolidays(2026)['Fronleichnam']->format('Y-m-d'));
    }

    public function test_holidays_start_at_midnight(): void {
        foreach (DateHelper::getGermanHolidays(2026) as $name => $holiday) {
            $this->assertSame('00:00:00.000', $holiday->format('H:i:s.v'), $name);
        }
        $this->assertEquals(new DateTimeImmutable('2019-04-21'), DateHelper::getEasterDate(2019));
    }

    #[DataProvider('textsAroundDigits')]
    public function test_is_date_does_not_strip_foreign_characters(string $value): void {
        $this->assertFalse(DateHelper::isDate($value));
        $this->assertNull(DateHelper::normalizeToIso($value));
    }

    /** @return array<string, array{string}> */
    public static function textsAroundDigits(): array {
        return [
            'Buchstaben' => ['abc20240115xyz'],
            'Kennzeichen vor der Nummer' => ['RE-2024-0115'],
            'Währung' => ['20240115 EUR'],
            'Zeilenumbruch' => ["2024-01-15\n"],
        ];
    }

    #[DataProvider('separatedDates')]
    public function test_is_date_accepts_the_usual_separators(string $value): void {
        $this->assertTrue(DateHelper::isDate($value));
    }

    /** @return array<string, array{string}> */
    public static function separatedDates(): array {
        return [
            'ohne Trenner' => ['20240115'],
            'Punkte' => ['2024.01.15'],
            'Schrägstriche' => ['2024/01/15'],
            'mit Uhrzeit' => ['2024-01-15 10:30'],
            'mit T' => ['2024-01-15T10:30:00'],
            'kompakt mit T' => ['20240115T103000'],
        ];
    }
}
