<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HTMLSanitizerPolicy.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data\HTML;

use Closure;
use InvalidArgumentException;

/**
 * Unveränderliche Regeln für {@see HTMLSanitizer}: welche Elemente und
 * Attribute im Ergebnis stehen dürfen, welche samt Inhalt wegfallen, welche
 * Linkschemata gelten und wo die Grenzen liegen.
 *
 * Der Absatz `p` ist immer erlaubt; in ihm sammelt sich loser Inline-Inhalt.
 * Elementnamen werden klein geschrieben angegeben. Eingestellt wird über
 * benannte Argumente des Konstruktors bzw. {@see with()}, ohne Unterklassen:
 *
 * ```php
 * $policy = HTMLSanitizerPolicy::richText()->with(linkSchemes: ['https', 'http', 'mailto'], blocks: ['h2', 'h3']);
 * ```
 *
 * Attributregeln je Element (`attributes`): {@see self::URL} prüft wie ein
 * Linkziel, {@see self::TEXT} lässt Text ohne Steuerzeichen bis
 * `maxAttributeLength` Byte zu, eine Liste nennt die erlaubten Werte
 * (ohne Groß-/Kleinschreibung, ausgegeben klein), eine Closure entscheidet
 * selbst. `href` am Link regeln allein die `linkSchemes`.
 */
final class HTMLSanitizerPolicy {
    /** Attributregel: Wert ist ein erlaubtes Linkziel (Schemata der Policy). */
    public const URL = 'url';

    /** Attributregel: beliebiger Text ohne Steuerzeichen. */
    public const TEXT = 'text';

    /** Fallen samt Inhalt weg: Ausführung, Nachladen, Eingabe, Medien. */
    public const DEFAULT_DROPPED = [
        'script', 'style', 'template', 'noscript', 'noembed', 'noframes', 'iframe', 'frame', 'frameset', 'object',
        'embed', 'applet', 'head', 'title', 'meta', 'link', 'base', 'svg', 'math', 'img', 'picture', 'video',
        'audio', 'source', 'track', 'canvas', 'map', 'area', 'form', 'input', 'button', 'select', 'option',
        'optgroup', 'textarea', 'datalist', 'output', 'dialog',
    ];

    /** Blockelemente außerhalb des Schemas: Ihr Inhalt bleibt, aber als eigener Absatz. */
    public const DEFAULT_FLATTENED = [
        'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'address', 'blockquote', 'pre',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figure', 'figcaption', 'table', 'caption', 'thead', 'tbody', 'tfoot',
        'tr', 'td', 'th', 'dl', 'dt', 'dd', 'hr', 'fieldset', 'legend', 'details', 'summary', 'center', 'li',
    ];

    /** Inline-Formate und ihr Zielelement. */
    public const DEFAULT_INLINE = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'u' => 'u'];

    /** Schemata, die keine Policy freigeben kann. */
    public const FORBIDDEN_SCHEMES = ['javascript', 'vbscript', 'data', 'file', 'blob'];

    /** Elemente, die keine Policy ins Ergebnis bringen kann; `a`, `br` und `li` entstehen nur über ihre eigenen Regeln. */
    private const FORBIDDEN_OUTPUT = [
        'a', 'br', 'li', 'html', 'body', 'script', 'style', 'template', 'noscript', 'noembed', 'noframes', 'iframe',
        'frame', 'frameset', 'object', 'embed', 'applet', 'param', 'head', 'title', 'meta', 'link', 'base', 'svg',
        'math', 'img', 'image', 'picture', 'video', 'audio', 'source', 'track', 'canvas', 'map', 'area', 'form',
        'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'datalist', 'output', 'dialog', 'portal',
        'slot', 'xmp', 'plaintext', 'listing',
    ];

    /**
     * @param list<string> $blocks Weitere Textblöcke neben `p`, Inhalt inline (etwa `h2`, `pre`).
     * @param list<string> $lists Listen (`ul`, `ol`); ihre Punkte werden `li` mit Absätzen.
     * @param list<string> $containers Blöcke mit Blockinhalt (etwa `blockquote`).
     * @param array<string, string> $inline Inline-Formate: Quellelement => Zielelement.
     * @param bool $lineBreaks `br` erlaubt; sonst wird ein Umbruch zum Leerzeichen.
     * @param list<string> $linkSchemes Erlaubte Linkschemata; leer = keine Links.
     * @param array<string, array<string, string|list<string>|Closure(string): bool>> $attributes Zielelement => Attribut => Regel.
     * @param list<string> $dropped Elemente, die samt Inhalt wegfallen.
     * @param list<string> $flattened Blockelemente, deren Inhalt als eigener Absatz weitergeht.
     * @param int $maxBytes Größte Eingabe in Byte.
     * @param int $maxTags Größte Zahl von `<` in der Eingabe.
     * @param int $maxDepth Tiefer verschachtelter Inhalt geht nur noch als Text weiter.
     * @param int $maxAttributeLength Längstes Linkziel bzw. Attribut in Byte.
     * @throws InvalidArgumentException Bei ungültigen Namen, Regeln, Schemata oder Grenzen.
     */
    public function __construct(
        public readonly array $blocks = [],
        public readonly array $lists = ['ul', 'ol'],
        public readonly array $containers = [],
        public readonly array $inline = self::DEFAULT_INLINE,
        public readonly bool $lineBreaks = true,
        public readonly array $linkSchemes = ['https', 'mailto'],
        public readonly array $attributes = [],
        public readonly array $dropped = self::DEFAULT_DROPPED,
        public readonly array $flattened = self::DEFAULT_FLATTENED,
        public readonly int $maxBytes = 1024 * 1024,
        public readonly int $maxTags = 50_000,
        public readonly int $maxDepth = 40,
        public readonly int $maxAttributeLength = 2048,
    ) {
        foreach (['maxBytes' => $maxBytes, 'maxTags' => $maxTags, 'maxDepth' => $maxDepth, 'maxAttributeLength' => $maxAttributeLength] as $name => $limit) {
            if ($limit < 1) {
                throw new InvalidArgumentException("$name muss mindestens 1 sein: $limit");
            }
        }

        $kept = ['p'];
        foreach ([$blocks, $lists, $containers, array_values($inline), array_keys($inline), $dropped, $flattened] as $names) {
            foreach ($names as $name) {
                self::assertName($name, 'Elementname');
            }
        }
        foreach ([...$blocks, ...$lists, ...$containers, ...array_values($inline)] as $name) {
            if (in_array($name, self::FORBIDDEN_OUTPUT, true)) {
                throw new InvalidArgumentException("Element '$name' kann nicht freigegeben werden.");
            }
        }
        foreach ($lists as $name) {
            if ($name !== 'ul' && $name !== 'ol') {
                throw new InvalidArgumentException("Nur 'ul' und 'ol' sind Listen: '$name'");
            }
        }
        array_push($kept, ...$blocks, ...$lists, ...$containers, ...array_keys($inline));
        if ($linkSchemes !== []) {
            $kept[] = 'a';
        }
        if ($lineBreaks) {
            $kept[] = 'br';
        }
        foreach ($kept as $name) {
            if (in_array($name, $dropped, true)) {
                throw new InvalidArgumentException("Element '$name' ist zugleich erlaubt und verworfen.");
            }
        }

        foreach ($linkSchemes as $scheme) {
            if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1) {
                throw new InvalidArgumentException("Ungültiges Linkschema (klein, ohne Doppelpunkt): '$scheme'");
            }
            if (in_array($scheme, self::FORBIDDEN_SCHEMES, true)) {
                throw new InvalidArgumentException("Linkschema '$scheme' kann nicht freigegeben werden.");
            }
        }

        foreach ($attributes as $element => $rules) {
            self::assertName($element, 'Elementname');
            foreach ($rules as $attribute => $rule) {
                if (preg_match('/^[a-z][a-z0-9-]*$/', $attribute) !== 1) {
                    throw new InvalidArgumentException("Ungültiger Attributname an '$element': '$attribute'");
                }
                // Ereignisse und Stile lassen sich mit keiner dieser Regeln sicher prüfen.
                if (str_starts_with($attribute, 'on') || in_array($attribute, ['style', 'srcdoc', 'formaction', 'xmlns'], true)) {
                    throw new InvalidArgumentException("Attribut '$attribute' kann nicht freigegeben werden.");
                }
                if ($element === 'a' && $attribute === 'href') {
                    throw new InvalidArgumentException("'href' am Link regeln die linkSchemes.");
                }
                if (!self::isRule($rule)) {
                    throw new InvalidArgumentException("Ungültige Regel für '$element.$attribute': erwartet 'url', 'text', eine Werteliste oder eine Closure.");
                }
            }
        }
    }

    /**
     * Schema eines einfachen Editors: Absätze, Zeilenumbruch, Fett, Kursiv,
     * Unterstrichen, Listen und Links auf `https:` (mit Host) oder `mailto:`
     * (mit Adresse); alle anderen Attribute fallen weg.
     */
    public static function richText(): self {
        return new self;
    }

    /**
     * Kopie mit geänderten Regeln; Argumente heißen wie die des Konstruktors.
     *
     * @throws InvalidArgumentException Bei unbekannten Namen oder ungültigen Regeln.
     */
    public function with(mixed ...$changes): self {
        $current = get_object_vars($this);
        foreach (array_keys($changes) as $name) {
            if (!is_string($name) || !array_key_exists($name, $current)) {
                throw new InvalidArgumentException('Unbekannte Regel: ' . $name);
            }
        }

        return new self(...array_merge($current, $changes));
    }

    /** Ob das Linkziel nach dieser Policy erlaubt ist. */
    public function allowsLink(?string $href): bool {
        return $this->linkSchemes !== [] && HTMLSanitizer::allowsHref($href, $this->linkSchemes, $this->maxAttributeLength);
    }

    /**
     * Geprüfter Attributwert für das Zielelement; null, wenn das Attribut wegfällt.
     */
    public function attributeValue(string $element, string $attribute, string $value): ?string {
        $rule = $this->attributes[$element][$attribute] ?? null;
        if ($rule === null || strlen($value) > $this->maxAttributeLength) {
            return null;
        }
        if ($rule === self::URL) {
            $value = trim($value);

            return HTMLSanitizer::allowsHref($value, $this->linkSchemes, $this->maxAttributeLength) ? $value : null;
        }
        if ($rule === self::TEXT) {
            return preg_match('/[\x00-\x1F\x7F]/', $value) === 1 ? null : $value;
        }
        if (is_array($rule)) {
            $value = strtolower(trim($value));

            return in_array($value, array_map('strtolower', $rule), true) ? $value : null;
        }

        return $rule instanceof Closure && $rule($value) === true ? $value : null;
    }

    private static function assertName(mixed $name, string $what): void {
        if (!is_string($name) || preg_match('/^[a-z][a-z0-9]*$/', $name) !== 1) {
            throw new InvalidArgumentException("Ungültiger $what (klein, nur a-z und 0-9): " . (is_string($name) ? "'$name'" : get_debug_type($name)));
        }
    }

    private static function isRule(mixed $rule): bool {
        if ($rule === self::URL || $rule === self::TEXT || $rule instanceof Closure) {
            return true;
        }
        if (!is_array($rule) || $rule === [] || !array_is_list($rule)) {
            return false;
        }
        foreach ($rule as $value) {
            if (!is_string($value)) {
                return false;
            }
        }

        return true;
    }
}
