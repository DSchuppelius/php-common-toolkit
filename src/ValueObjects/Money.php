<?php
/*
 * Created on   : Sat Jul 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Money.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\ValueObjects;

use CommonToolkit\Enums\{CountryCode, CurrencyCode, RoundingMode};
use CommonToolkit\Helper\Data\NumberHelper;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use Stringable;

/**
 * Immutables Geldbetrag-Value-Object mit exakter (bcmath-basierter) Arithmetik.
 *
 * Löst das klassische „Geld als float"-Problem: Der Betrag wird intern als
 * {@see Decimal} mit genau {@see getScale()} Nachkommastellen gehalten; alle
 * Rechenoperationen laufen präzise über Decimal bzw. die
 * {@see NumberHelper}-Precise-Suite (bcmath, echte Rundung). Jede Operation
 * liefert eine NEUE Instanz — bestehende bleiben unverändert.
 *
 * Konstruktion bewusst OHNE float (Präzision an der Grenze erzwingen):
 * {@see of()} für Dezimal-Strings/Ganzzahlen, {@see ofMinor()} für Minor Units
 * (Cent). {@see ofFloat()} ist der explizite, dokumentierte Ausweg für Floats.
 *
 * Verhaltensgarantien:
 * - Nicht deutbare Beträge, Faktoren und Prozentsätze werfen und zählen nie als 0;
 *   für "nicht angegeben" gibt es {@see ofNullable()}.
 * - {@see plus()}/{@see minus()}/{@see compareTo()} arbeiten wie bisher auf
 *   der Skala des linken Operanden (nicht auf der größeren Skala). Bei gemischten
 *   Skalen hängt das Ergebnis also von der Seite ab: 1.00 gegen 1.004 ergibt 0,
 *   1.004 gegen 1.00 ergibt 1. Exakt vergleicht {@see getDecimal()}.
 *
 * @example
 * ```php
 * $a = Money::of('19.99', CurrencyCode::Euro);
 * $b = Money::of('5.00', CurrencyCode::Euro);
 * $sum = $a->plus($b);                 // 24.99 EUR
 * $a->equals(Money::ofMinor(1999, CurrencyCode::Euro)); // true
 * [$x, $y, $z] = Money::of('10.00', CurrencyCode::Euro)->allocate(1, 1, 1); // 3.34/3.33/3.33
 * ```
 */
final class Money implements JsonSerializable, Stringable {
    use ErrorLog;

    /** Betrag als exaktes Decimal mit genau {@see getScale()} Nachkommastellen. */
    private readonly Decimal $amount;

    private readonly CurrencyCode $currency;

    private function __construct(Decimal $amount, CurrencyCode $currency) {
        $this->amount = $amount;
        $this->currency = $currency;
    }

    // ========================================================================
    // Konstruktion
    // ========================================================================

    /**
     * Erzeugt einen Betrag aus einem Dezimal-String oder einer Ganzzahl.
     *
     * Akzeptiert deutsche/US-Formate ("1.234,56", "1,234.56", "1234.56") via
     * {@see NumberHelper::normalizeDecimalStringOrNull()}, anhaftende Symbole
     * ("12,34 €") und die eigene Textform aus {@see __toString()} ("12.34 EUR").
     * Gerundet wird auf die Nachkommastellen der Währung (bzw. $scale).
     *
     * Seit 2.0 streng: Leerstring und nicht deutbare Eingaben werfen, statt
     * still 0 zu ergeben — für "nicht angegeben" gibt es {@see ofNullable()}.
     *
     * @param string|int       $amount   Betrag (Dezimal-String oder Ganzzahl in Haupteinheiten).
     * @param int|null         $scale    Nachkommastellen (null = Währungs-Standard).
     * @param RoundingMode     $mode     Rundung, falls $amount mehr Stellen hat (Standard: HalfUp).
     * @param CountryCode|null $country  Land für eindeutige Tausendertrenner-Erkennung ("2.000" = 2000 statt 2,0).
     * @throws InvalidArgumentException Bei nicht deutbarem Betrag oder abweichendem Währungscode.
     */
    public static function of(string|int $amount, CurrencyCode $currency, ?int $scale = null, RoundingMode $mode = RoundingMode::HalfUp, ?CountryCode $country = null): self {
        $scale = self::assertScale($scale, $currency);

        $canonical = self::parseAmount($amount, $currency, $country);
        if ($canonical === null) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Kein deutbarer Geldbetrag: '{$amount}'");
        }

        return new self(Decimal::of($canonical, $scale, $mode), $currency);
    }

    /**
     * Wie {@see of()}, unterscheidet aber "nicht angegeben" von der echten Null:
     * `null`, Leerstring und nicht deutbare Eingaben ergeben `null` statt einer
     * Exception. Ein abweichender Währungscode ("12.34 USD" für EUR) wirft auch hier.
     *
     * Gedacht für Importe, Parser und nullable Datenbankspalten.
     */
    public static function ofNullable(string|int|null $amount, CurrencyCode $currency, ?int $scale = null, RoundingMode $mode = RoundingMode::HalfUp, ?CountryCode $country = null): ?self {
        if ($amount === null) {
            return null;
        }

        $canonical = self::parseAmount($amount, $currency, $country);

        return $canonical === null ? null : new self(Decimal::of($canonical, self::assertScale($scale, $currency), $mode), $currency);
    }

    /**
     * Erzeugt einen Betrag aus Minor Units (z.B. Cent): ofMinor(1234, EUR) = 12,34 €.
     *
     * @param int      $minorUnits Betrag in kleinster Einheit.
     * @param int|null $scale      Nachkommastellen (null = Währungs-Standard).
     */
    public static function ofMinor(int $minorUnits, CurrencyCode $currency, ?int $scale = null): self {
        $scale = self::assertScale($scale, $currency);

        $factor = bcpow('10', (string) $scale); // 10^scale als numeric-string, ohne Überlauf
        $amount = Decimal::of($minorUnits)->dividedBy(Decimal::of($factor), $scale, RoundingMode::Truncate);

        return new self($amount, $currency);
    }

    /**
     * Konstruiert aus einem float. NUR nutzen, wenn der Wert zwangsläufig als
     * float vorliegt — der float ist bereits vor dem Aufruf potenziell unpräzise.
     * Bevorzugt {@see of()} (String) oder {@see ofMinor()}.
     */
    public static function ofFloat(float $amount, CurrencyCode $currency, ?int $scale = null, RoundingMode $mode = RoundingMode::HalfUp): self {
        // Genügend Stellen einfangen, dann präzise auf die Zielskala runden.
        return self::of(sprintf('%.14F', $amount), $currency, $scale, $mode);
    }

    /**
     * Nullbetrag in der angegebenen Währung.
     */
    public static function zero(CurrencyCode $currency, ?int $scale = null): self {
        return self::of('0', $currency, $scale);
    }

    /**
     * Rekonstruiert einen Betrag aus seiner Array-Darstellung — Gegenstück zu
     * {@see jsonSerialize()}. Grundlage für JSON-/Datenbank-Grenzen (z.B.
     * Eloquent-Casts), die Betrag UND Währung gemeinsam ablegen.
     *
     * @param array{amount?: string|int|float|null, currency?: string|CurrencyCode|null, scale?: int|null} $data
     * @param CurrencyCode|null $fallbackCurrency Währung, falls im Array keine steht.
     */
    public static function fromArray(array $data, ?CurrencyCode $fallbackCurrency = null, ?int $scale = null): self {
        $rawCurrency = $data['currency'] ?? null;
        $currency = match (true) {
            $rawCurrency instanceof CurrencyCode => $rawCurrency,
            is_string($rawCurrency) && $rawCurrency !== '' => CurrencyCode::fromCode($rawCurrency),
            $fallbackCurrency !== null => $fallbackCurrency,
            default => self::logErrorAndThrow(InvalidArgumentException::class, "Array enthält keine Währung und es wurde keine Fallback-Währung übergeben."),
        };

        $amount = $data['amount'] ?? '0';

        return self::of(is_float($amount) ? self::numericString($amount) : (string) $amount, $currency, $scale ?? ($data['scale'] ?? null));
    }

    /**
     * Summiert Beträge exakt (eine Summierung statt Kette aus plus(), damit keine
     * Zwischenrundung auftritt). Alle Beträge müssen dieselbe Währung haben.
     *
     * @param iterable<self>    $monies   Zu summierende Beträge.
     * @param CurrencyCode|null $currency Währung für den leeren Fall (sonst aus dem ersten Betrag).
     * @param int|null          $scale    Zielskala (null = größte Skala der Beträge).
     */
    public static function sum(iterable $monies, ?CurrencyCode $currency = null, ?int $scale = null): self {
        $amounts = [];
        $itemScale = null;
        foreach ($monies as $money) {
            $currency ??= $money->currency;
            if ($money->currency !== $currency) {
                self::logErrorAndThrow(InvalidArgumentException::class, "Währungen unterscheiden sich: {$currency->value} vs. {$money->currency->value}");
            }
            $itemScale = $itemScale === null ? $money->getScale() : max($itemScale, $money->getScale());
            $amounts[] = $money->amount;
        }

        if ($currency === null) {
            self::logErrorAndThrow(InvalidArgumentException::class, "sum() benötigt bei leerer Liste eine Währung.");
        }

        $scale = self::assertScale($scale ?? $itemScale, $currency);

        return new self(Decimal::sum($amounts, $scale), $currency);
    }

    /**
     * Kleinster der übergebenen Beträge (gleiche Währung vorausgesetzt).
     */
    public static function min(self $first, self ...$rest): self {
        $result = $first;
        foreach ($rest as $money) {
            if ($money->lessThan($result)) {
                $result = $money;
            }
        }

        return $result;
    }

    /**
     * Größter der übergebenen Beträge (gleiche Währung vorausgesetzt).
     */
    public static function max(self $first, self ...$rest): self {
        $result = $first;
        foreach ($rest as $money) {
            if ($money->greaterThan($result)) {
                $result = $money;
            }
        }

        return $result;
    }

    // ========================================================================
    // Arithmetik (liefert stets eine neue Instanz)
    // ========================================================================

    public function plus(self $other): self {
        $this->assertSameCurrency($other);

        // Wie bisher: Ergebnis auf der Skala DIESES Betrags (exakte Summe,
        // überzählige Stellen des anderen Operanden werden abgeschnitten).
        return new self($this->amount->plus($other->amount)->withScale($this->getScale(), RoundingMode::Truncate), $this->currency);
    }

    public function minus(self $other): self {
        $this->assertSameCurrency($other);

        return new self($this->amount->minus($other->amount)->withScale($this->getScale(), RoundingMode::Truncate), $this->currency);
    }

    /**
     * Multipliziert mit einem Faktor (Skalar). Das Ergebnis wird auf die
     * Betragsskala gerundet.
     *
     * @param numeric-string|int|float $factor Multiplikator (z.B. Stückzahl oder Faktor "1.19").
     */
    public function times(string|int|float $factor, RoundingMode $mode = RoundingMode::HalfUp): self {
        return new self($this->amount->times(Decimal::of(self::numericString($factor)), $this->getScale(), $mode), $this->currency);
    }

    /**
     * Teilt durch einen Divisor (Skalar). Das Ergebnis wird auf die Betragsskala
     * gerundet. Für verlustfreie Aufteilung siehe {@see allocate()}.
     *
     * @param numeric-string|int|float $divisor Divisor (!= 0).
     */
    public function dividedBy(string|int|float $divisor, RoundingMode $mode = RoundingMode::HalfUp): self {
        return new self($this->amount->dividedBy(Decimal::of(self::numericString($divisor)), $this->getScale(), $mode), $this->currency);
    }

    /**
     * Prozentualer Anteil des Betrags — der Standardweg für Steuer-, Rabatt- und
     * Skonto-Rechnungen: `$net->percentage('19')` ergibt den Steuerbetrag.
     *
     * Delegiert an {@see NumberHelper::percentOfPrecise()} (Single Source of
     * Truth für die Arbeitsskala der Prozentrechnung).
     *
     * @param numeric-string|int|float $percent Prozentsatz (19 = 19 %).
     */
    public function percentage(string|int|float $percent, RoundingMode $mode = RoundingMode::HalfUp): self {
        $scale = $this->getScale();

        return new self(Decimal::of(NumberHelper::percentOfPrecise($this->amount->getValue(), self::numericString($percent), $scale, $mode), $scale), $this->currency);
    }

    /**
     * Betrag zuzüglich Prozentsatz (Netto -> Brutto): `$net->plusPercentage('19')`.
     *
     * @param numeric-string|int|float $percent Prozentsatz (19 = 19 %).
     */
    public function plusPercentage(string|int|float $percent, RoundingMode $mode = RoundingMode::HalfUp): self {
        return $this->plus($this->percentage($percent, $mode));
    }

    /**
     * Betrag abzüglich Prozentsatz (z.B. Rabatt/Skonto): `$gross->minusPercentage('3')`.
     *
     * @param numeric-string|int|float $percent Prozentsatz (3 = 3 %).
     */
    public function minusPercentage(string|int|float $percent, RoundingMode $mode = RoundingMode::HalfUp): self {
        return $this->minus($this->percentage($percent, $mode));
    }

    public function negated(): self {
        return new self($this->amount->negated(), $this->currency);
    }

    public function abs(): self {
        return $this->isNegative() ? $this->negated() : $this;
    }

    /**
     * Verteilt den Betrag verlustfrei nach ganzzahligen Verhältnissen.
     *
     * Arbeitet in Minor Units, sodass die Summe der Teile exakt dem Original
     * entspricht (keine verlorenen/erzeugten Cent). Restbeträge werden der Reihe
     * nach auf die ersten Anteile verteilt; ein Anteil mit Verhältnis 0 bleibt 0.
     *
     * @param int ...$ratios Verhältniszahlen >= 0 (mind. eine, Summe > 0).
     * @return list<self> Die Teilbeträge in Reihenfolge der Verhältnisse.
     */
    public function allocate(int ...$ratios): array {
        if ($ratios === []) {
            self::logErrorAndThrow(InvalidArgumentException::class, "allocate() benötigt mindestens ein Verhältnis.");
        }

        // In bcmath, weil Betrag × Verhältnis den Bereich von int überschreiten kann.
        $total = '0';
        foreach ($ratios as $ratio) {
            if ($ratio < 0) {
                self::logErrorAndThrow(InvalidArgumentException::class, "Verhältniszahlen dürfen nicht negativ sein.");
            }
            $total = bcadd($total, (string) $ratio, 0);
        }
        if (bccomp($total, '0', 0) <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Die Summe der Verhältniszahlen muss größer als 0 sein.");
        }

        $ratios = array_values($ratios);
        $minor = NumberHelper::absPrecise($this->minorUnits());
        $shares = array_map(static fn (int $ratio): string => bcdiv(bcmul($minor, (string) $ratio, 0), $total, 0), $ratios);

        // Restcent der Reihe nach verteilen (Summe bleibt exakt erhalten).
        $remainder = (int) bcsub($minor, NumberHelper::sumPrecise($shares), 0);
        foreach ($shares as $i => $share) {
            if ($remainder > 0 && $ratios[$i] > 0) {
                $shares[$i] = bcadd($share, '1', 0);
                $remainder--;
            }
        }

        $scale = $this->getScale();
        $divisor = bcpow('10', (string) $scale);
        if ($this->isNegative()) {
            $divisor = NumberHelper::negatePrecise($divisor);
        }

        return array_map(fn (string $share): self => new self(Decimal::of(bcdiv($share, $divisor, $scale), $scale), $this->currency), $shares);
    }

    /**
     * Verteilt den Betrag verlustfrei nach beliebigen (auch dezimalen) Gewichten.
     *
     * Anders als {@see allocate()} sind die Gewichte hier nicht auf Ganzzahlen
     * beschränkt — der typische Fall ist die Verteilung eines Belegrabatts auf
     * Steuersätze oder eines Frachtanteils auf Positionsnettos. Verwendet das
     * Largest-Remainder-Verfahren, die Summe der Teile entspricht exakt dem
     * Original. Array-Schlüssel bleiben erhalten.
     *
     * @param array<array-key, numeric-string|int|float> $weights Gewichte je Position (alle 0 -> gleichmäßig).
     * @return array<array-key, self>
     */
    public function allocateByWeights(array $weights): array {
        if ($weights === []) {
            return [];
        }

        $scale = $this->getScale();

        return array_map(
            fn (string $part): self => new self(Decimal::of($part, $scale), $this->currency),
            NumberHelper::allocate($this->amount->getValue(), $weights, $scale)
        );
    }

    /**
     * Teilt den Betrag verlustfrei in gleich große Teile (Restcent auf die ersten).
     *
     * @param int $parts Anzahl Teile (> 0).
     * @return list<self>
     */
    public function split(int $parts): array {
        if ($parts <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Anzahl Teile muss größer als 0 sein: $parts");
        }

        $scale = $this->getScale();

        return array_values(array_map(
            fn (string $part): self => new self(Decimal::of($part, $scale), $this->currency),
            NumberHelper::allocateEvenly($this->amount->getValue(), $parts, $scale)
        ));
    }

    // ========================================================================
    // Vergleich
    // ========================================================================

    /**
     * Vergleicht zwei Beträge derselben Währung (wie bisher auf der Skala
     * DIESES Betrags). Bei gemischten Skalen exakt vergleichen:
     * `$a->getDecimal()->compareTo($b->getDecimal())`.
     *
     * @return int -1, 0 oder 1.
     */
    public function compareTo(self $other): int {
        $this->assertSameCurrency($other);

        return NumberHelper::comparePrecise($this->amount->getValue(), $other->amount->getValue(), $this->getScale());
    }

    /**
     * Exakte Gleichheit (Währung UND Betrag). Unterschiedliche Währungen sind
     * nie gleich (kein Fehler).
     */
    public function equals(self $other): bool {
        return $this->currency === $other->currency && $this->amount->equals($other->amount);
    }

    public function greaterThan(self $other): bool {
        return $this->compareTo($other) > 0;
    }

    public function greaterThanOrEqual(self $other): bool {
        return $this->compareTo($other) >= 0;
    }

    public function lessThan(self $other): bool {
        return $this->compareTo($other) < 0;
    }

    public function lessThanOrEqual(self $other): bool {
        return $this->compareTo($other) <= 0;
    }

    public function isZero(): bool {
        return $this->amount->isZero();
    }

    public function isPositive(): bool {
        return $this->amount->isPositive();
    }

    public function isNegative(): bool {
        return $this->amount->isNegative();
    }

    /**
     * Gleiche Währung? (Vorprüfung, wo Arithmetik sonst eine Exception wirft.)
     */
    public function isSameCurrency(self $other): bool {
        return $this->currency === $other->currency;
    }

    // ========================================================================
    // Zugriff
    // ========================================================================

    /**
     * Kanonischer Betrag als numeric-string mit genau $scale Nachkommastellen (z.B. "12.34").
     *
     * @return numeric-string
     */
    public function getAmount(): string {
        return $this->amount->getValue();
    }

    /**
     * Betrag als exaktes {@see Decimal} — für Rechenketten außerhalb von Money
     * (z.B. Mengen- oder Faktorrechnung) ohne Umweg über Strings.
     */
    public function getDecimal(): Decimal {
        return $this->amount;
    }

    /**
     * Betrag in Minor Units (Cent). Exakt, da der Betrag genau $scale Stellen hat.
     *
     * @throws OverflowException Wenn der Betrag nicht in int passt; (int) lieferte still PHP_INT_MAX.
     */
    public function getMinorAmount(): int {
        $minor = $this->minorUnits();
        if (bccomp($minor, (string) PHP_INT_MAX, 0) > 0 || bccomp($minor, (string) PHP_INT_MIN, 0) < 0) {
            self::logErrorAndThrow(OverflowException::class, "Betrag passt nicht als Ganzzahl in Minor Units: {$this}");
        }

        return (int) $minor;
    }

    /**
     * @return numeric-string Betrag in Minor Units, ohne Grenze durch int.
     */
    private function minorUnits(): string {
        return bcmul($this->amount->getValue(), bcpow('10', (string) $this->getScale()), 0);
    }

    public function getCurrency(): CurrencyCode {
        return $this->currency;
    }

    public function getScale(): int {
        return $this->amount->getScale();
    }

    /**
     * Betrag als float — ausschließlich für Grenzen, die keinen exakten Typ
     * annehmen (Alt-APIs, Diagramm-/Statistikbibliotheken, JSON-Zahlen).
     * Innerhalb einer Rechenkette NIE verwenden: ab hier ist die Präzision weg.
     */
    public function toFloat(): float {
        return $this->amount->toFloat();
    }

    /**
     * Gleicher Betrag mit anderer Nachkommastellenzahl (z.B. 2 -> 3 Stellen für
     * Zwischenrechnungen oder 3 -> 2 für die Belegausgabe).
     */
    public function withScale(int $scale, RoundingMode $mode = RoundingMode::HalfUp): self {
        $scale = self::assertScale($scale, $this->currency);
        if ($scale === $this->getScale()) {
            return $this;
        }

        return new self($this->amount->withScale($scale, $mode), $this->currency);
    }

    /**
     * Rechnet mit einem Wechselkurs in eine andere Währung um. Der Kurs ist der
     * Faktor Zielwährung/Ausgangswährung (1 EUR = 0.92 CHF -> convertTo(CHF, '0.92')).
     * Die Zielskala folgt standardmäßig der Zielwährung (JPY 0, KWD 3 Stellen).
     *
     * @param numeric-string|int|float $rate Wechselkurs (> 0).
     */
    public function convertTo(CurrencyCode $target, string|int|float $rate, ?int $scale = null, RoundingMode $mode = RoundingMode::HalfUp): self {
        $rateString = self::numericString($rate);
        if (NumberHelper::signPrecise($rateString) <= 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Wechselkurs muss größer als 0 sein: $rateString");
        }

        $scale = self::assertScale($scale, $target);

        // Mit Reserve rechnen und erst am Ende auf die Zielskala runden.
        $work = NumberHelper::multiplyPrecise($this->amount->getValue(), $rateString, $scale + 6, RoundingMode::Truncate);

        return new self(Decimal::of(NumberHelper::roundPrecise($work, $scale, $mode), $scale), $target);
    }

    // ========================================================================
    // Formatierung / Serialisierung
    // ========================================================================

    /**
     * Formatiert den Betrag präzise (ohne float-Zwischenschritt), delegiert an
     * {@see Decimal::format()}.
     *
     * Symbolstellung (Minus steht immer ganz vorn, wie bei
     * {@see NumberHelper::formatCurrency()}):
     * - Standard:              "-1.234,50 €"
     * - $symbolBefore:         "-€ 1,234.50"
     * - $symbolBefore, '':     "-€1,234.50"
     *
     * @param bool $withSymbol             Währungssymbol ausgeben (Standard: true).
     * @param bool $withThousandsSeparator Tausendertrenner (Standard: true).
     * @param string $decimalSeparator     Dezimaltrenner (Standard: ',').
     * @param string $thousandsSeparator   Tausendertrenner-Zeichen (Standard: '.').
     * @param bool $symbolBefore           Symbol vor statt hinter den Betrag (Standard: false).
     * @param string $symbolSeparator      Zeichen zwischen Symbol und Betrag (Standard: ' ', z.B. '' oder "\u{00A0}").
     * @return string Der formatierte Betrag.
     */
    public function format(bool $withSymbol = true, bool $withThousandsSeparator = true, string $decimalSeparator = ',', string $thousandsSeparator = '.', bool $symbolBefore = false, string $symbolSeparator = ' '): string {
        $formatted = $this->amount->format($decimalSeparator, $withThousandsSeparator ? $thousandsSeparator : '');

        if (!$withSymbol) {
            return $formatted;
        }

        $symbol = $this->currency->getSymbol();
        if ($symbol === '') {
            $symbol = $this->currency->value;
        }

        if (!$symbolBefore) {
            return $formatted . $symbolSeparator . $symbol;
        }

        $sign = str_starts_with($formatted, '-') ? '-' : '';

        return $sign . $symbol . $symbolSeparator . substr($formatted, strlen($sign));
    }

    /**
     * Maschinenlesbare Darstellung: "12.34 EUR".
     */
    public function __toString(): string {
        return $this->amount->getValue() . ' ' . $this->currency->value;
    }

    /**
     * @return array{amount: numeric-string, currency: string}
     */
    public function jsonSerialize(): array {
        return [
            'amount' => $this->amount->getValue(),
            'currency' => $this->currency->value,
        ];
    }

    // ========================================================================
    // Intern
    // ========================================================================

    /**
     * Kanonischer Dezimal-String oder null (nicht deutbar). Neben Zahlformaten
     * wird die eigene Textform "12.34 EUR" gelesen; ein abweichender
     * Währungscode ist ein Fehler, keine stille Umdeutung.
     *
     * @return numeric-string|null
     */
    private static function parseAmount(string|int $amount, CurrencyCode $currency, ?CountryCode $country): ?string {
        if (is_int($amount)) {
            return (string) $amount;
        }

        $value = trim($amount);
        if (preg_match('/^(.*\S)\s+([A-Za-z]{3})$/', $value, $match) === 1) {
            $code = strtoupper($match[2]);
            if ($code !== $currency->value) {
                self::logErrorAndThrow(InvalidArgumentException::class, "Währungscode {$code} passt nicht zu {$currency->value}: '{$amount}'");
            }
            $value = $match[1];
        }

        return NumberHelper::normalizeDecimalStringOrNull($value, $country);
    }

    /**
     * Prüft die Skala und löst den Währungs-Standard auf (ISO-4217-Exponent).
     */
    private static function assertScale(?int $scale, CurrencyCode $currency): int {
        $scale ??= $currency->getDefaultFractionDigits();
        if ($scale < 0) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Scale darf nicht negativ sein: $scale");
        }

        return $scale;
    }

    /**
     * Skalare Eingabe (Faktor, Prozentsatz, Kurs) auf kanonischen numeric-string.
     * Floats werden mit voller Stellenzahl eingefangen, statt sie zu kürzen.
     *
     * @param numeric-string|int|float $value
     * @return numeric-string
     * @throws InvalidArgumentException Bei nicht deutbarem Wert ("19 %", ""), der sonst als 0 rechnete.
     */
    private static function numericString(string|int|float $value): string {
        $canonical = NumberHelper::normalizeDecimalStringOrNull(is_float($value) ? sprintf('%.14F', $value) : (string) $value, null, false);
        if ($canonical === null) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Kein deutbarer Zahlenwert: '{$value}'");
        }

        return $canonical;
    }

    private function assertSameCurrency(self $other): void {
        if ($this->currency !== $other->currency) {
            self::logErrorAndThrow(
                InvalidArgumentException::class,
                "Währungen unterscheiden sich: {$this->currency->value} vs. {$other->currency->value}"
            );
        }
    }
}
