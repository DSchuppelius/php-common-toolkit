<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use ERRORToolkit\Traits\ErrorLog;
use IntlChar;
use InvalidArgumentException;
use Normalizer;
use RuntimeException;
use Spoofchecker;

/**
 * Domainnamen normalisieren und zerlegen, ohne Netzwerk.
 *
 * - Normalisierung nach UTS #46 (nicht-transitional, STD3-Regeln, Bidi- und
 *   ContextJ-Prüfung): Kleinschreibung, abschließender Punkt entfällt, IDN als
 *   A-Label (`xn--…`) bzw. U-Label. Ungültige Namen, IP-Adressen und Eingaben
 *   über {@see MAX_INPUT_BYTES} ergeben null.
 * - Öffentliches Suffix und registrierbare Domain nach der Public Suffix List
 *   (data/public_suffix_list.dat, ICANN- und private Einträge, MPL 2.0),
 *   ergänzt um {@see SHARED_TENANT_SUFFIXES}.
 * - Verwechslungsskelett nach Unicode TS #39 aus data/unicode/confusables.txt
 *   (Unicode License V3). PHPs Spoofchecker bietet nur den paarweisen Vergleich
 *   `areConfusable()`, kein Skelett; ein Skelett lässt sich einmal berechnen
 *   und als Schlüssel ablegen.
 * - Gemischte Schriften über den Spoofchecker (Restriktionsstufe „Highly
 *   Restrictive“ je Label).
 *
 * Beide Datendateien werden beim ersten Gebrauch einmal je Prozess gelesen.
 * Ähnliche Domains findet {@see DomainSimilarityIndex}.
 */
class DomainHelper {
    use ErrorLog;

    /** Längere Eingaben werden nicht an ICU gegeben. */
    public const MAX_INPUT_BYTES = 1024;

    /**
     * Plattformen, unter denen jeder Kunde einen eigenen Tenant als Subdomain
     * führt und die die Public Suffix List nicht nennt. Sie gelten als private
     * Suffixe: `firma.onmicrosoft.com` ist registrierbar, nicht `onmicrosoft.com`
     * — sonst wäre jeder fremde Tenant dieselbe Domain.
     *
     * @var list<string>
     */
    public const SHARED_TENANT_SUFFIXES = [
        'onmicrosoft.com', 'mail.onmicrosoft.com', 'onmicrosoft.de', 'sharepoint.com',
        'zendesk.com', 'freshdesk.com', 'atlassian.net',
    ];

    private const IDNA_FLAGS = IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_NONTRANSITIONAL_TO_UNICODE;

    /** @var array{0: array<string, true>, 1: array<string, true>, 2: array<string, true>}|null Regeln, Platzhalter-Eltern, Ausnahmen */
    private static ?array $suffixRules = null;

    /** @var array<string, string>|null Zeichen => Prototyp */
    private static ?array $confusables = null;

    private static ?Spoofchecker $spoofchecker = null;

    /**
     * ASCII-Form (A-Labels), kleingeschrieben, ohne abschließenden Punkt.
     * `Bücher.Example.` => `xn--bcher-kva.example`; null bei ungültigem Namen.
     */
    public static function normalize(string $domain): ?string {
        return self::forms($domain)[0] ?? null;
    }

    /** Unicode-Form (U-Labels) zur Anzeige: `xn--bcher-kva.example` => `bücher.example`. */
    public static function toUnicode(string $domain): ?string {
        return self::forms($domain)[1] ?? null;
    }

    /**
     * Öffentliches Suffix in ASCII-Form: `co.uk` für `shop.firma.co.uk`. Ohne
     * passende Regel gilt das letzte Label als Suffix (Regel `*`).
     */
    public static function publicSuffix(string $domain): ?string {
        $forms = self::forms($domain);
        if ($forms === null) {
            return null;
        }
        $labels = explode('.', $forms[0]);

        return implode('.', array_slice($labels, -self::suffixLength(explode('.', $forms[1]))));
    }

    /**
     * Registrierbare Domain (Suffix plus ein Label) in ASCII-Form:
     * `firma.co.uk` für `shop.firma.co.uk`; null, wenn die Domain selbst ein
     * öffentliches Suffix ist oder ungültig.
     */
    public static function registrableDomain(string $domain): ?string {
        $forms = self::forms($domain);
        if ($forms === null) {
            return null;
        }
        $labels = explode('.', $forms[0]);
        $length = self::suffixLength(explode('.', $forms[1]));

        return count($labels) > $length ? implode('.', array_slice($labels, -$length - 1)) : null;
    }

    /**
     * Verwechslungsskelett nach UTS #39 (internalSkeleton): NFD, Zeichen mit
     * Default_Ignorable_Code_Point entfernen, jedes Zeichen durch seinen
     * Prototyp ersetzen, wieder NFD. Zwei Texte mit gleichem Skelett sind
     * verwechselbar. Groß-/Kleinschreibung bleibt (`0` => `O`); ohne
     * Bidi-Umordnung, also gleich dem UTS-#39-Skelett für Text in einer
     * Schreibrichtung.
     *
     * @throws InvalidArgumentException Bei ungültigem UTF-8.
     */
    public static function skeleton(string $text): string {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if ($decomposed === false) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'DomainHelper::skeleton() erwartet gültiges UTF-8.');
        }
        $map = self::confusables();
        $skeleton = '';
        foreach (mb_str_split($decomposed, 1, 'UTF-8') as $char) {
            if (IntlChar::hasBinaryProperty(mb_ord($char, 'UTF-8'), IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT)) {
                continue;
            }
            $skeleton .= $map[$char] ?? $char;
        }

        $normalized = Normalizer::normalize($skeleton, Normalizer::FORM_D);

        return $normalized === false ? $skeleton : $normalized;
    }

    /**
     * Mischt ein Label Schriften über die erlaubten Kombinationen hinaus
     * (UTS #39 „Highly Restrictive“: eine Schrift, oder Latein mit Han und
     * Kana, Han und Bopomofo bzw. Han und Hangul)? Lateinisch mit Kyrillisch
     * (`pаypal` mit kyrillischem а) ist gemischt, ein rein kyrillisches Label
     * nicht. Ungültige Domains ergeben false.
     */
    public static function isMixedScript(string $domain): bool {
        $forms = self::forms($domain);
        if ($forms === null) {
            return false;
        }
        foreach (explode('.', $forms[1]) as $label) {
            if (self::spoofchecker()->isSuspicious($label)) {
                return true;
            }
        }

        return false;
    }

    // ========================================================================
    // Intern
    // ========================================================================

    /** @return array{0: string, 1: string}|null ASCII- und Unicode-Form */
    private static function forms(string $domain): ?array {
        $domain = trim($domain);
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if ($domain === '' || strlen($domain) > self::MAX_INPUT_BYTES || !mb_check_encoding($domain, 'UTF-8')) {
            return null;
        }

        $info = [];
        $ascii = idn_to_ascii($domain, self::IDNA_FLAGS, INTL_IDNA_VARIANT_UTS46, $info);
        if ($ascii === false || $ascii === '' || ($info['errors'] ?? 1) !== 0 || strlen($ascii) > 253) {
            return null;
        }
        $labels = explode('.', $ascii);
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }
        }
        // Eine Domain endet nie auf ein rein numerisches Label; das wäre eine IPv4-Adresse.
        if (ctype_digit($labels[count($labels) - 1])) {
            return null;
        }

        $info = [];
        $unicode = idn_to_utf8($ascii, self::IDNA_FLAGS, INTL_IDNA_VARIANT_UTS46, $info);
        if ($unicode === false || ($info['errors'] ?? 1) !== 0) {
            return null;
        }

        // intl liefert Puffer fester Größe (idn_to_utf8 rund 1,3 KB); die Kopie belegt nur die Länge.
        return [substr($ascii . "\0", 0, -1), substr($unicode . "\0", 0, -1)];
    }

    /**
     * Anzahl der Labels des öffentlichen Suffixes nach dem Algorithmus der
     * Public Suffix List: Eine Ausnahme (`!www.ck`) gewinnt und zählt ein Label
     * weniger, sonst die längste Regel, ohne Treffer ein Label.
     *
     * @param list<string> $labels Unicode-Labels; die Liste steht in Unicode.
     */
    private static function suffixLength(array $labels): int {
        [$rules, $wildcards, $exceptions] = self::suffixRules();
        $count = count($labels);
        $suffixes = [];
        $suffix = '';
        for ($i = $count - 1; $i >= 0; $i--) {
            $suffix = $suffix === '' ? $labels[$i] : $labels[$i] . '.' . $suffix;
            $suffixes[$i] = $suffix;
        }

        $longest = null;
        for ($i = 0; $i < $count; $i++) {
            if (isset($exceptions[$suffixes[$i]])) {
                return $count - $i - 1;
            }
            if ($longest === null && (isset($rules[$suffixes[$i]]) || ($i + 1 < $count && isset($wildcards[$suffixes[$i + 1]])))) {
                $longest = $count - $i;
            }
        }

        return $longest ?? 1;
    }

    /** @return array{0: array<string, true>, 1: array<string, true>, 2: array<string, true>} */
    private static function suffixRules(): array {
        if (self::$suffixRules !== null) {
            return self::$suffixRules;
        }
        $rules = [];
        $wildcards = [];
        $exceptions = [];
        foreach (explode("\n", self::dataFile('public_suffix_list.dat')) as $line) {
            // Eine Regel reicht bis zum ersten Leerraum.
            $rule = strtok(trim($line), " \t");
            if ($rule === false || str_starts_with($rule, '//')) {
                continue;
            }
            if ($rule[0] === '!') {
                $exceptions[substr($rule, 1)] = true;
            } elseif (str_starts_with($rule, '*.')) {
                $wildcards[substr($rule, 2)] = true;
            } else {
                $rules[$rule] = true;
            }
        }
        foreach (self::SHARED_TENANT_SUFFIXES as $rule) {
            $rules[$rule] = true;
        }

        return self::$suffixRules = [$rules, $wildcards, $exceptions];
    }

    /** @return array<string, string> */
    private static function confusables(): array {
        if (self::$confusables !== null) {
            return self::$confusables;
        }
        preg_match_all('/^([0-9A-F]{4,6})\s*;\s*([0-9A-F]{4,6}(?: [0-9A-F]{4,6})*)\s*;\s*MA\b/m', self::dataFile('unicode/confusables.txt'), $matches, PREG_SET_ORDER);
        $map = [];
        foreach ($matches as [, $source, $target]) {
            $prototype = '';
            foreach (explode(' ', $target) as $codePoint) {
                $prototype .= mb_chr((int) hexdec($codePoint), 'UTF-8');
            }
            $map[mb_chr((int) hexdec($source), 'UTF-8')] = $prototype;
        }

        return self::$confusables = $map;
    }

    private static function spoofchecker(): Spoofchecker {
        if (self::$spoofchecker === null) {
            $checker = new Spoofchecker;
            // SINGLE_SCRIPT ist in ICU der Wert von USPOOF_RESTRICTION_LEVEL.
            $checker->setChecks(Spoofchecker::SINGLE_SCRIPT);
            $checker->setRestrictionLevel(Spoofchecker::HIGHLY_RESTRICTIVE);
            self::$spoofchecker = $checker;
        }

        return self::$spoofchecker;
    }

    private static function dataFile(string $name): string {
        $path = __DIR__ . '/../../../data/' . $name;
        $content = is_readable($path) ? file_get_contents($path) : false;
        if ($content === false || $content === '') {
            self::logErrorAndThrow(RuntimeException::class, "Datendatei data/{$name} fehlt oder ist nicht lesbar.");
        }

        return $content;
    }
}
