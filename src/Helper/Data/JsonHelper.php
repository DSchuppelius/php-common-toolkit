<?php
/*
 * Created on   : Sun Dec 29 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : JsonHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use JsonException;

/**
 * Helper-Klasse für JSON-Verarbeitung und Validierung.
 *
 * Bietet Funktionen für:
 * - JSON-Validierung und -Parsing
 * - Schema-Validierung (JSON Schema Draft 7)
 * - Pretty-Print und Minify
 * - JSONPath-ähnliche Pfad-Extraktion
 * - Sichere JSON-Dekodierung mit Fehlererkennung
 */
class JsonHelper extends HelperAbstract {
    use ErrorLog;

    /**
     * Validiert einen JSON-String auf syntaktische Korrektheit.
     *
     * @param string $json Der zu validierende JSON-String
     * @return bool True wenn gültig, false andernfalls
     */
    public static function isValid(string $json): bool {
        try {
            self::decode($json);
            return true;
        } catch (InvalidArgumentException $e) {
            return self::logErrorAndReturn(false, "JSON-Validierung fehlgeschlagen: " . $e->getMessage());
        }
    }

    /**
     * Dekodiert JSON sicher mit ausführlicher Fehlerbehandlung.
     *
     * @param string $json Der JSON-String
     * @param bool $associative Ob Objekte als assoziative Arrays zurückgegeben werden sollen
     * @param int $depth Maximale Verschachtelungstiefe
     * @return mixed Die dekodierte JSON-Struktur
     * @throws InvalidArgumentException Bei ungültigem JSON
     */
    public static function decode(string $json, bool $associative = true, int $depth = 512): mixed {
        try {
            return json_decode($json, $associative, max(1, $depth), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            self::logErrorAndThrow(InvalidArgumentException::class, "JSON-Dekodierung fehlgeschlagen: " . $e->getMessage(), previous: $e);
        }
    }

    /**
     * Dekodiert Text, der kein gültiges JSON sein muss (Datenbankspalte,
     * Zustandsdatei, Antwort eines fremden Dienstes): null statt Ausnahme und
     * ohne Protokolleintrag. Auch der JSON-Text `null` ergibt null; ob und welcher
     * Fehler vorlag, sagt danach json_last_error().
     *
     * @param string $json Der Text
     * @param bool $associative Ob Objekte als assoziative Arrays zurückgegeben werden sollen
     * @param int $depth Maximale Verschachtelungstiefe
     * @return mixed Die dekodierte JSON-Struktur oder null, wenn der Text kein JSON ist
     */
    public static function tryDecode(string $json, bool $associative = true, int $depth = 512): mixed {
        return json_decode($json, $associative, max(1, $depth));
    }

    /**
     * Kodiert Daten zu JSON mit sicherer Fehlerbehandlung.
     *
     * @param mixed $data Die zu kodierenden Daten
     * @param int $flags JSON-Encoding-Flags
     * @param int $depth Maximale Verschachtelungstiefe
     * @return string Der JSON-String
     * @throws InvalidArgumentException Bei Encoding-Fehlern
     */
    public static function encode(mixed $data, int $flags = 0, int $depth = 512): string {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | $flags, max(1, $depth));
        } catch (JsonException $e) {
            self::logErrorAndThrow(InvalidArgumentException::class, "JSON-Kodierung fehlgeschlagen: " . $e->getMessage(), previous: $e);
        }
    }

    /**
     * Kodiert Daten, die sich nicht kodieren lassen müssen (fremder Text ohne
     * gültiges UTF-8, INF, zu tiefe Verschachtelung): null statt Ausnahme und
     * ohne Protokolleintrag. Den Grund nennt danach json_last_error().
     *
     * @param mixed $data Die zu kodierenden Daten
     * @param int $flags JSON-Encoding-Flags
     * @param int $depth Maximale Verschachtelungstiefe
     * @return string|null Der JSON-String oder null, wenn sich die Daten nicht kodieren lassen
     */
    public static function tryEncode(mixed $data, int $flags = 0, int $depth = 512): ?string {
        $json = json_encode($data, $flags & ~JSON_THROW_ON_ERROR, max(1, $depth));

        // Mit JSON_PARTIAL_OUTPUT_ON_ERROR ist ein Teilergebnis gewollt.
        return $json === false ? null : $json;
    }

    /**
     * Formatiert JSON für bessere Lesbarkeit (Pretty-Print).
     *
     * @param string $json Der JSON-String
     * @return string Der formatierte JSON-String
     * @throws InvalidArgumentException Bei ungültigem JSON
     */
    public static function prettyPrint(string $json): string {
        $data = self::decode($json);
        return self::encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Minimiert JSON durch Entfernen überflüssiger Leerzeichen.
     *
     * @param string $json Der JSON-String
     * @return string Der minimierte JSON-String
     * @throws InvalidArgumentException Bei ungültigem JSON
     */
    public static function minify(string $json): string {
        $data = self::decode($json);
        return self::encode($data, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Extrahiert einen Wert aus JSON anhand eines Pfades (vereinfachtes JSONPath).
     *
     * @param string|array<array-key, mixed> $json JSON-String oder bereits dekodierte Daten
     * @param string $path Pfad im Format 'data.transactions[0].amount'
     * @return mixed Der extrahierte Wert oder null wenn nicht gefunden
     */
    public static function extractPath(string|array $json, string $path): mixed {
        if (is_string($json)) {
            try {
                $data = self::decode($json);
            } catch (InvalidArgumentException) {
                return null;
            }
        } else {
            $data = $json;
        }

        $parts = self::parsePath($path);
        $current = $data;

        foreach ($parts as $part) {
            if (is_array($current)) {
                if ($part['type'] === 'property' && array_key_exists($part['key'], $current)) {
                    $current = $current[$part['key']];
                } elseif ($part['type'] === 'index' && isset($current[$part['index']])) {
                    $current = $current[$part['index']];
                } else {
                    return null;
                }
            } elseif (is_object($current) && $part['type'] === 'property' && property_exists($current, $part['key'])) {
                $current = $current->{$part['key']};
            } else {
                return null;
            }
        }

        return $current;
    }

    /**
     * Parst einen JSONPath-ähnlichen Pfad in einzelne Komponenten.
     *
     * @param string $path Der zu parsende Pfad
     * @return list<array{type: 'property', key: string}|array{type: 'index', index: int}> Array von Pfad-Komponenten
     */
    private static function parsePath(string $path): array {
        $parts = [];
        $segments = explode('.', $path);

        foreach ($segments as $segment) {
            if (preg_match('/^(.+)\[(\d+)\]$/', $segment, $matches)) {
                // Property mit Array-Index: "transactions[0]"
                if (!empty($matches[1])) {
                    $parts[] = ['type' => 'property', 'key' => $matches[1]];
                }
                $parts[] = ['type' => 'index', 'index' => (int) $matches[2]];
            } else {
                // Einfache Property: "data"
                $parts[] = ['type' => 'property', 'key' => $segment];
            }
        }

        return $parts;
    }

    /**
     * Validiert JSON gegen ein JSON Schema (vereinfachte Implementierung).
     *
     * @param string $json Der zu validierende JSON-String
     * @param array<string, mixed> $schema Das JSON Schema als Array
     * @return array{valid: bool, errors: list<string>} Validierungsergebnis
     */
    public static function validateSchema(string $json, array $schema): array {
        try {
            $data = self::decode($json);
        } catch (InvalidArgumentException $e) {
            return [
                'valid' => false,
                'errors' => ['Ungültiger JSON: ' . $e->getMessage()],
            ];
        }

        $errors = [];
        self::validateValue($data, $schema, '', $errors);

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Validiert einen Wert rekursiv gegen ein Schema.
     *
     * @param mixed $value Der zu validierende Wert
     * @param array<string, mixed> $schema Das Schema
     * @param string $path Der aktuelle Pfad für Fehlermeldungen
     * @param list<string> &$errors Array für gesammelte Fehler
     */
    private static function validateValue(mixed $value, array $schema, string $path, array &$errors): void {
        // Type-Validierung
        $expectedType = $schema['type'] ?? null;
        if ($expectedType !== null) {
            $actualType = self::getJsonType($value);

            if ($actualType !== $expectedType) {
                $errors[] = "Pfad '{$path}': Erwartet '{$expectedType}', erhalten '{$actualType}'";
                return;
            }
        }

        // Required Properties (für Objects)
        if ($expectedType === 'object' && isset($schema['required'])) {
            foreach ($schema['required'] as $requiredField) {
                if (!is_array($value) || !array_key_exists($requiredField, $value)) {
                    $errors[] = "Pfad '{$path}': Pflichtfeld '{$requiredField}' fehlt";
                }
            }
        }

        // Properties Validation (für Objects)
        if ($expectedType === 'object' && isset($schema['properties']) && is_array($value)) {
            foreach ($schema['properties'] as $prop => $propSchema) {
                if (array_key_exists($prop, $value)) {
                    $propPath = $path ? "{$path}.{$prop}" : $prop;
                    self::validateValue($value[$prop], $propSchema, $propPath, $errors);
                }
            }
        }

        // Items Validation (für Arrays)
        if ($expectedType === 'array' && isset($schema['items']) && is_array($value)) {
            foreach ($value as $index => $item) {
                $itemPath = "{$path}[{$index}]";
                self::validateValue($item, $schema['items'], $itemPath, $errors);
            }
        }
    }

    /**
     * Ermittelt den JSON-Typ eines PHP-Wertes.
     *
     * @param mixed $value Der Wert
     * @return string Der JSON-Typ
     */
    private static function getJsonType(mixed $value): string {
        return match (true) {
            is_null($value) => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && array_is_list($value) => 'array',
            is_array($value) => 'object',
            is_object($value) => 'object',
            default => 'unknown'
        };
    }

    /**
     * Merged zwei JSON-Objekte rekursiv.
     *
     * @param string $json1 Erstes JSON-Objekt
     * @param string $json2 Zweites JSON-Objekt
     * @return string Das gemergete JSON-Objekt
     * @throws InvalidArgumentException Bei ungültigem JSON
     */
    public static function merge(string $json1, string $json2): string {
        $data1 = self::decode($json1);
        $data2 = self::decode($json2);

        if (!is_array($data1) || !is_array($data2)) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Beide JSON-Strings müssen Objekte repräsentieren');
        }

        $merged = array_replace_recursive($data1, $data2);
        return self::encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Schlüssel, die ohne eigene Angabe maskiert werden (Groß-/Kleinschreibung egal).
     *
     * @var list<string>
     */
    public const SENSITIVE_FIELDS = [
        'password', 'passwort', 'pin', 'cvv', 'cvc', 'secret', 'authorization',
        'token', 'access_token', 'accesstoken', 'refresh_token', 'refreshtoken', 'id_token', 'idtoken',
        'api_key', 'apikey', 'x-api-key', 'client_secret', 'clientsecret', 'private_key', 'privatekey',
    ];

    /**
     * Filtert sensible Daten aus JSON für Logging/Debug-Zwecke.
     *
     * Ungültiges JSON (z.B. eine gekürzte Nutzlast) lässt sich nicht feldweise
     * maskieren; dann steht nur $mask als JSON-String da.
     *
     * @param string $json Der JSON-String
     * @param list<string> $sensitiveFields Array von Feldnamen die maskiert werden sollen
     * @param string $mask Der Maskierungsstring
     * @return string JSON mit maskierten sensitiven Feldern
     * @see maskSensitiveArray() Für bereits dekodierte Arrays.
     */
    public static function maskSensitiveData(string $json, array $sensitiveFields = self::SENSITIVE_FIELDS, string $mask = '***'): string {
        try {
            $data = self::decode($json);
            if (is_array($data)) {
                $data = self::maskSensitiveArray($data, $sensitiveFields, $mask);
            }
            return self::encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $e) {
            return self::logErrorAndReturn(self::encode($mask), "Fehler beim Maskieren sensitiver Daten: " . $e->getMessage());
        }
    }

    /**
     * Maskiert sensible Felder eines Arrays (z.B. Payload/Snapshot vor Log/Audit).
     *
     * Der Schlüsselvergleich ist exakt, aber ohne Beachtung der Groß-/Kleinschreibung
     * ("Password" trifft "password", "password_hint" jedoch nicht). Der Wert eines
     * Treffers wird – auch wenn er selbst ein Array oder null ist – komplett durch
     * $mask ersetzt; fehlende Schlüssel werden nicht angelegt.
     *
     * @param array<array-key, mixed> $data Die Daten
     * @param list<string> $fields Zu maskierende Schlüssel
     * @param string $mask Der Maskierungsstring
     * @param bool $recursive Auch verschachtelte Arrays durchsuchen (Standard: true)
     * @return array<array-key, mixed> Die Daten mit maskierten Feldern
     */
    public static function maskSensitiveArray(array $data, array $fields = self::SENSITIVE_FIELDS, string $mask = '***', bool $recursive = true): array {
        $lowerFields = array_map('mb_strtolower', $fields);
        self::maskRecursive($data, $lowerFields, $mask, $recursive);

        return $data;
    }

    /**
     * Maskiert sensitive Felder (optional rekursiv).
     *
     * @param array<array-key, mixed> &$data Die Daten (by reference)
     * @param list<string> $lowerFields Kleingeschriebene Feldnamen
     * @param string $mask Der Maskierungsstring
     * @param bool $recursive Verschachtelte Arrays durchsuchen
     */
    private static function maskRecursive(array &$data, array $lowerFields, string $mask, bool $recursive): void {
        foreach ($data as $key => &$value) {
            if (in_array(mb_strtolower((string) $key), $lowerFields, true)) {
                $value = $mask;
            } elseif ($recursive && is_array($value)) {
                self::maskRecursive($value, $lowerFields, $mask, true);
            }
        }
        unset($value);
    }
}
