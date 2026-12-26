<?php
/*
 * Created on   : Sun Mar 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GeocodingHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Geo;

use CommonToolkit\Helper\Data\JsonHelper;
use CommonToolkit\Helper\FileSystem\File;
use ERRORToolkit\Traits\ErrorLog;

/**
 * Reverse Geocoding Helper für Koordinaten -> Ortsnamen.
 * Nutzt Nominatim (OpenStreetMap) – konfigurierbar für eigenen Server.
 *
 * Standardmäßig wird das öffentliche Nominatim mit Rate-Limiting verwendet.
 * Eigene Server / abweichende Optionen werden zur Laufzeit injiziert:
 *
 *     GeocodingHelper::configure([
 *         'url' => 'http://nominatim.intern:8080/reverse',
 *         'rate_limit' => false,
 *         'user_agent' => 'MyApp/1.0 (+https://example.org)',
 *     ]);
 *
 * Erkannte Schlüssel: url, rate_limit, rate_limit_interval, user_agent, timeout, language,
 * cache_file.
 *
 * Aufgelöste Koordinaten merkt sich der Prozess. Über Prozesse hinweg geschieht das nur
 * mit `cache_file`: Die Datei enthält Standortdaten und bestimmt, welche Orte die Klasse
 * nennt. Sie gehört deshalb in ein Verzeichnis, in das nur der eigene Nutzer schreibt,
 * nicht in das gemeinsame Temp-Verzeichnis; geschrieben wird sie mit den Rechten 0600.
 */
final class GeocodingHelper {
    use ErrorLog;

    /**
     * Cache für bereits aufgelöste Koordinaten
     *
     * @var array<array-key, array<string, string>>
     */
    private static array $cache = [];

    /** Zeitpunkt des letzten Requests (Rate-Limiting) */
    private static float $lastRequestTime = 0;

    /**
     * Aufgelöste Konfiguration (Defaults + Overrides), lazy
     *
     * @var array<string, mixed>|null
     */
    private static ?array $config = null;

    /**
     * Laufzeit-Overrides via configure()
     *
     * @var array<string, mixed>
     */
    private static array $overrides = [];

    /** Cache-Datei dieser Konfiguration schon gelesen? */
    private static bool $cacheLoaded = false;

    /** Felder einer Adresse, aus denen {@see formatPlace()} den Ort bildet; mehr wird nicht aufbewahrt. */
    private const ADDRESS_FIELDS = ['city', 'town', 'village', 'municipality', 'suburb', 'county', 'state', 'road', 'house_number'];

    /** Default-Werte (öffentliches Nominatim) */
    private const DEFAULTS = [
        'url' => 'https://nominatim.openstreetmap.org/reverse',
        'rate_limit' => true,
        'rate_limit_interval' => 1.1,
        'user_agent' => 'php-common-toolkit/1.0 (+https://github.com/Daniel-Jorg-Schuppelius/php-common-toolkit)',
        'timeout' => 5,
        'language' => 'de',
        'cache_file' => null,
    ];

    /**
     * Injiziert Konfigurations-Overrides (z.B. aus einer App-Config gelesen).
     * Nur bekannte Schlüssel werden übernommen; unbekannte werden ignoriert.
     *
     * @param array<string, mixed> $overrides Teilmenge von url/rate_limit/rate_limit_interval/user_agent/timeout/language/cache_file
     */
    public static function configure(array $overrides): void {
        $filtered = [];
        foreach (self::DEFAULTS as $key => $_) {
            if (array_key_exists($key, $overrides) && $overrides[$key] !== null) {
                $filtered[$key] = $overrides[$key];
            }
        }
        self::$overrides = $filtered;
        self::$config = null; // Neuauflösung erzwingen
        self::$cacheLoaded = false;

        if (isset($filtered['url']) && $filtered['url'] !== self::DEFAULTS['url']) {
            self::logDebug('Nominatim: Eigener Server konfiguriert', ['url' => $filtered['url']]);
        }
    }

    /**
     * Liefert die aktuelle Konfiguration (Defaults überschrieben durch configure()).
     *
     * @return array<string, mixed>
     */
    private static function loadConfig(): array {
        if (self::$config !== null) {
            return self::$config;
        }

        self::$config = array_merge(self::DEFAULTS, self::$overrides);
        return self::$config;
    }

    /**
     * Löst Koordinaten in einen lesbaren Ortsnamen auf.
     *
     * @param float $lat Latitude (Breitengrad)
     * @param float $lng Longitude (Längengrad)
     * @param bool $shortFormat Kurzes Format (Stadt) oder lang (Straße, Stadt)
     * @return string|null Ortsname oder null bei Fehler
     */
    public static function reverseGeocode(float $lat, float $lng, bool $shortFormat = true): ?string {
        $config = self::loadConfig();

        // Runde auf 5 Dezimalstellen für Cache-Effizienz (~1m Genauigkeit)
        $lat = round($lat, 5);
        $lng = round($lng, 5);
        $cacheKey = "{$lat},{$lng}";

        // Cache prüfen
        if (isset(self::$cache[$cacheKey])) {
            return self::formatPlace(self::$cache[$cacheKey], $shortFormat);
        }

        // Persistenten Cache laden (einmalig)
        self::loadPersistentCache();
        if (isset(self::$cache[$cacheKey])) {
            return self::formatPlace(self::$cache[$cacheKey], $shortFormat);
        }

        // Rate-Limiting (nur wenn aktiviert - bei eigenem Server deaktivieren!)
        if ($config['rate_limit']) {
            $now = microtime(true);
            $elapsed = $now - self::$lastRequestTime;
            $interval = (float) $config['rate_limit_interval'];
            if ($elapsed < $interval) {
                usleep((int) (($interval - $elapsed) * 1_000_000));
            }
        }

        // Nominatim Request
        $url = $config['url'] . '?' . http_build_query([
            'lat' => $lat,
            'lon' => $lng,
            'format' => 'json',
            'addressdetails' => 1,
            'zoom' => 16,
            'accept-language' => $config['language'],
        ]);

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => 'User-Agent: ' . $config['user_agent'],
                'timeout' => (int) $config['timeout'],
            ],
        ]);

        self::$lastRequestTime = microtime(true);

        try {
            $response = @file_get_contents($url, false, $context);
            if ($response === false) {
                self::logDebug('Nominatim request failed', ['lat' => $lat, 'lng' => $lng, 'url' => $config['url']]);
                return null;
            }

            $data = JsonHelper::decode($response, true);
            $address = is_array($data) ? self::addressFields($data['address'] ?? null) : null;
            if ($address === null) {
                return null;
            }

            // In Cache speichern
            self::$cache[$cacheKey] = $address;
            self::savePersistentCache();

            return self::formatPlace($address, $shortFormat);
        } catch (\Throwable $e) {
            self::logDebug('Geocoding error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Batch-Geocoding für mehrere Koordinaten.
     * Nutzt Cache effizient und respektiert Rate-Limits.
     *
     * @param array<int, array{lat: float, lng: float}> $coordinates
     * @return array<int, string|null> Ortsnamen (gleiche Indizes wie Input)
     */
    public static function batchReverseGeocode(array $coordinates, bool $shortFormat = true): array {
        $results = [];
        foreach ($coordinates as $idx => $coord) {
            $results[$idx] = self::reverseGeocode($coord['lat'], $coord['lng'], $shortFormat);
        }
        return $results;
    }

    /**
     * Übernimmt aus fremden Daten (Antwort des Servers, Cache-Datei) nur die benötigten
     * Felder mit Textwert. Null, wenn keine Adresse da ist oder keines ihrer Felder Text enthält.
     *
     * @return array<string, string>|null
     */
    private static function addressFields(mixed $address): ?array {
        if (!is_array($address)) {
            return null;
        }

        $texts = array_filter($address, is_string(...));

        return $texts === [] && $address !== [] ? null : array_intersect_key($texts, array_flip(self::ADDRESS_FIELDS));
    }

    /**
     * Formatiert Adress-Daten als lesbaren String.
     *
     * @param array<string, string> $address
     */
    private static function formatPlace(array $address, bool $shortFormat): string {
        if ($shortFormat) {
            // Kurzes Format: Stadt/Ort
            return $address['city']
                ?? $address['town']
                ?? $address['village']
                ?? $address['municipality']
                ?? $address['suburb']
                ?? $address['county']
                ?? $address['state']
                ?? 'Unbekannt';
        }

        // Langes Format: Straße, Stadt
        $parts = [];

        // Straße + Hausnummer
        if (isset($address['road'])) {
            $road = $address['road'];
            if (isset($address['house_number'])) {
                $road .= ' ' . $address['house_number'];
            }
            $parts[] = $road;
        }

        // Stadtteil (optional)
        if (isset($address['suburb'])) {
            $parts[] = $address['suburb'];
        }

        // Stadt
        $city = $address['city']
            ?? $address['town']
            ?? $address['village']
            ?? $address['municipality']
            ?? null;

        if ($city) {
            $parts[] = $city;
        }

        return $parts ? implode(', ', $parts) : 'Unbekannt';
    }

    /** Pfad der Cache-Datei oder null, wenn keine konfiguriert ist. */
    private static function cacheFile(): ?string {
        $file = self::loadConfig()['cache_file'];

        return is_string($file) && $file !== '' ? $file : null;
    }

    /**
     * Lädt persistenten Cache aus Datei.
     */
    private static function loadPersistentCache(): void {
        $file = self::cacheFile();
        if (self::$cacheLoaded || $file === null) {
            return;
        }
        self::$cacheLoaded = true;

        if (!file_exists($file)) {
            return;
        }

        try {
            $data = JsonHelper::decode(File::read($file), true);
        } catch (\Throwable) {
            self::logDebug('Geocache konnte nicht geladen werden');

            return;
        }

        foreach (is_array($data) ? $data : [] as $key => $address) {
            $address = self::addressFields($address);
            if ($address !== null) {
                self::$cache[$key] ??= $address;
            }
        }
        self::logDebug('Geocache loaded', ['entries' => count(self::$cache)]);
    }

    /**
     * Speichert Cache persistent.
     */
    private static function savePersistentCache(): void {
        // Begrenze Cache-Größe (max 10.000 Einträge)
        if (count(self::$cache) > 10000) {
            self::$cache = array_slice(self::$cache, -5000, null, true);
        }

        $file = self::cacheFile();
        if ($file === null) {
            return;
        }

        try {
            File::write($file, JsonHelper::encode(self::$cache, JSON_UNESCAPED_UNICODE), 0600, atomic: true);
        } catch (\Throwable) {
            self::logDebug('Geocache konnte nicht gespeichert werden');
        }
    }

    /**
     * Leert den Cache und löscht die konfigurierte Cache-Datei.
     */
    public static function clearCache(): void {
        self::$cache = [];
        self::$cacheLoaded = false;

        $file = self::cacheFile();
        if ($file !== null && file_exists($file)) {
            try {
                File::delete($file);
            } catch (\Throwable) {
                // Ignorieren – Cache-Datei ist nicht kritisch
            }
        }
    }

    /**
     * Setzt Config & Overrides zurück (für Tests).
     */
    public static function resetConfig(): void {
        self::$config = null;
        self::$overrides = [];
        self::$cacheLoaded = false;
    }

    /**
     * Gibt die konfigurierte Nominatim-URL zurück.
     */
    public static function getConfiguredUrl(): string {
        $config = self::loadConfig();
        return $config['url'];
    }

    /**
     * Prüft ob Rate-Limiting aktiviert ist.
     */
    public static function isRateLimitEnabled(): bool {
        $config = self::loadConfig();
        return (bool) $config['rate_limit'];
    }

    /**
     * Prüft ob Geocoding verfügbar ist (Server erreichbar).
     */
    public static function isAvailable(): bool {
        $config = self::loadConfig();

        // Status-URL ableiten (bei /reverse -> /status probieren)
        $baseUrl = preg_replace('#/reverse$#', '', $config['url']);
        $statusUrl = $baseUrl . '/status';

        $context = stream_context_create([
            'http' => [
                'method' => 'HEAD',
                'header' => 'User-Agent: ' . $config['user_agent'],
                'timeout' => 2,
            ],
        ]);

        $headers = @get_headers($statusUrl, context: $context);
        return $headers !== false;
    }
}
