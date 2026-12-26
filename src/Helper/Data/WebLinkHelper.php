<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : WebLinkHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use ERRORToolkit\Traits\ErrorLog;

/**
 * Helper-Klasse für die Validierung und Verarbeitung von URLs/Weblinks.
 *
 * Unterstützt:
 * - URL-Validierung (Schema, Host, Format)
 * - URL-Parsing und Komponenten-Extraktion
 * - URL-Normalisierung
 * - Query-String-Verarbeitung
 * - Domain-Extraktion
 */
class WebLinkHelper {
    use ErrorLog;

    /**
     * Erlaubte URL-Schemas.
     *
     * @var array<string>
     */
    private const ALLOWED_SCHEMES = [
        'http',
        'https',
        'ftp',
        'ftps',
        'mailto',
        'tel',
        // 'file' bewusst entfernt: file://-URLs erlauben lokalen Datei-Zugriff
        // und haben in einer URL-Validierung für Web-Links nichts zu suchen.
    ];

    /**
     * Prüft, ob eine URL ein gültiges Format hat.
     *
     * @param string|null $url Die zu prüfende URL.
     * @return bool True, wenn das Format gültig ist.
     */
    public static function isUrl(?string $url): bool {
        if ($url === null || $url === '') {
            return false;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Prüft, ob eine URL ein gültiges HTTP(S)-Format hat.
     *
     * @param string|null $url Die zu prüfende URL.
     * @return bool True, wenn die URL eine gültige HTTP(S)-URL ist.
     */
    public static function isHttpUrl(?string $url): bool {
        if (!self::isUrl($url)) {
            return false;
        }

        // Schemata sind groß/klein-unabhängig (RFC 3986, 3.1).
        $scheme = strtolower((string) self::getScheme($url));
        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * Prüft, ob eine URL HTTPS verwendet.
     *
     * @param string|null $url Die zu prüfende URL.
     * @return bool True, wenn die URL HTTPS verwendet.
     */
    public static function isSecure(?string $url): bool {
        if (!self::isUrl($url)) {
            return false;
        }

        return strtolower((string) self::getScheme($url)) === 'https';
    }

    /**
     * Validiert eine URL mit erweiterten Prüfungen.
     *
     * @param string|null $url Die zu validierende URL.
     * @param bool $checkDns Bei true wird geprüft, ob der Host existiert.
     * @param array<string>|null $allowedSchemes Erlaubte Schemas (null = alle Standardschemas).
     * @return bool True, wenn die URL gültig ist.
     */
    public static function validateUrl(?string $url, bool $checkDns = false, ?array $allowedSchemes = null): bool {
        if (!self::isUrl($url)) {
            return false;
        }

        $scheme = strtolower((string) self::getScheme($url));
        $allowedSchemes = array_map(strtolower(...), $allowedSchemes ?? self::ALLOWED_SCHEMES);

        if (!in_array($scheme, $allowedSchemes, true)) {
            return self::logDebugAndReturn(false, "URL-Schema '$scheme' ist nicht erlaubt.");
        }

        $host = self::getHost($url);

        // mailto: und tel: haben keinen Host
        if (in_array($scheme, ['mailto', 'tel'], true)) {
            return true;
        }

        if ($host === null || $host === '') {
            return self::logDebugAndReturn(false, "URL hat keinen gültigen Host: $url");
        }

        if ($checkDns && function_exists('checkdnsrr')) {
            if (!@checkdnsrr($host, 'A') && !@checkdnsrr($host, 'AAAA')) {
                return self::logDebugAndReturn(false, "DNS-Lookup für Host '$host' fehlgeschlagen.");
            }
        }

        return true;
    }

    /**
     * Normalisiert eine URL.
     *
     * - Konvertiert Schema und Host zu Kleinbuchstaben
     * - Entfernt Standard-Ports (80 für HTTP, 443 für HTTPS)
     * - Entfernt trailing slashes (außer bei Root-Pfad)
     * - Sortiert Query-Parameter alphabetisch; Schreibweise und Wiederholungen bleiben
     *
     * Gedacht zum Vergleichen: Viele Server unterscheiden `/pfad` und `/pfad/`, zum
     * Abrufen gehört deshalb die ursprüngliche URL. `mailto:`-Adressen behalten alles
     * hinter dem Schema.
     *
     * @param string|null $url Die zu normalisierende URL.
     * @return string|null Die normalisierte URL oder null bei ungültiger URL.
     */
    public static function normalize(?string $url): ?string {
        if ($url === null || $url === '' || !self::isUrl($url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        // Schema und Host zu Kleinbuchstaben
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'http';
        if (!isset($parts['host'])) {
            return $scheme . substr($url, strlen($scheme));
        }
        $host = strtolower($parts['host']);

        // Port nur wenn nicht Standard
        $port = '';
        if (isset($parts['port'])) {
            $standardPorts = ['http' => 80, 'https' => 443, 'ftp' => 21];
            if (!isset($standardPorts[$scheme]) || $parts['port'] !== $standardPorts[$scheme]) {
                $port = ':' . $parts['port'];
            }
        }

        // User/Pass
        $userInfo = '';
        if (isset($parts['user'])) {
            $userInfo = $parts['user'];
            if (isset($parts['pass'])) {
                $userInfo .= ':' . $parts['pass'];
            }
            $userInfo .= '@';
        }

        // Pfad normalisieren
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        // Trailing slash entfernen (außer bei Root)
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        // Die Sortierung ist stabil, gleichnamige Parameter behalten ihre Folge.
        [, $query, $fragment] = self::splitReference($url);
        $pairs = self::queryPairs($query);
        usort($pairs, static fn (string $a, string $b): int => strcmp(self::queryPairName($a), self::queryPairName($b)));

        return self::withQueryPairs($scheme . '://' . $userInfo . $host . $port . $path, $pairs, $fragment);
    }

    /**
     * Extrahiert das Schema einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Das Schema (z.B. 'https') oder null.
     */
    public static function getScheme(?string $url): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return $parts['scheme'] ?? null;
    }

    /**
     * Extrahiert den Host einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Der Host oder null.
     */
    public static function getHost(?string $url): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return $parts['host'] ?? null;
    }

    /**
     * Extrahiert die registrierbare Domain (ohne Subdomain) einer URL nach der
     * Public Suffix List ({@see DomainHelper::registrableDomain()}): `firma.co.at` für
     * `www.firma.co.at`. Auch Plattformen wie `github.io` zählen dort als Suffix.
     *
     * Hosts ohne registrierbare Domain (`localhost`, IP-Adressen, `co.uk`) kommen
     * unverändert zurück; die Schreibweise des Hosts bleibt.
     *
     * @param string|null $url Die URL.
     * @return string|null Die Domain oder null.
     */
    public static function getDomain(?string $url): ?string {
        $host = self::getHost($url);
        if ($host === null) {
            return null;
        }

        // Unterstriche kommen in Subdomains vor, als Domainname sind sie ungültig.
        $registrable = DomainHelper::registrableDomain(strtr($host, '_', 'x'));
        if ($registrable === null) {
            return $host;
        }

        return implode('.', array_slice(explode('.', rtrim($host, '.')), -substr_count($registrable, '.') - 1));
    }

    /**
     * Extrahiert die Subdomain einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Die Subdomain oder null.
     */
    public static function getSubdomain(?string $url): ?string {
        $domain = self::getDomain($url);
        if ($domain === null) {
            return null;
        }

        $subdomain = substr(rtrim((string) self::getHost($url), '.'), 0, -strlen($domain) - 1);

        return $subdomain !== '' ? $subdomain : null;
    }

    /**
     * Extrahiert den Port einer URL.
     *
     * @param string|null $url Die URL.
     * @return int|null Der Port oder null (bei Standard-Port).
     */
    public static function getPort(?string $url): ?int {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return isset($parts['port']) ? (int) $parts['port'] : null;
    }

    /**
     * Extrahiert den Pfad einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Der Pfad oder null.
     */
    public static function getPath(?string $url): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return $parts['path'] ?? null;
    }

    /**
     * Extrahiert den Query-String einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Der Query-String (ohne '?') oder null.
     */
    public static function getQueryString(?string $url): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return $parts['query'] ?? null;
    }

    /**
     * Extrahiert die Query-Parameter als Array.
     *
     * @param string|null $url Die URL.
     * @return array<array-key, string|array<mixed>> Die Query-Parameter.
     */
    public static function getQueryParams(?string $url): array {
        $query = self::getQueryString($url);
        if ($query === null) {
            return [];
        }

        parse_str($query, $params);
        return $params;
    }

    /**
     * Extrahiert einen einzelnen Query-Parameter.
     *
     * @param string|null $url Die URL.
     * @param string $key Der Parameter-Name.
     * @return string|array<string>|null Der Wert oder null.
     */
    public static function getQueryParam(?string $url, string $key): string|array|null {
        $params = self::getQueryParams($url);
        return $params[$key] ?? null;
    }

    /**
     * Extrahiert das Fragment (Anker) einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Das Fragment (ohne '#') oder null.
     */
    public static function getFragment(?string $url): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        return $parts['fragment'] ?? null;
    }

    /**
     * Fügt Query-Parameter zu einer URL hinzu oder ersetzt sie.
     *
     * Alle anderen Parameter bleiben Zeichen für Zeichen, wie sie sind. Ersetzte
     * behalten ihre Stelle, neue kommen ans Ende der Query. Ein Name umfasst auch
     * seine Feldform (`filter` auch `filter[x]`), null entfernt den Parameter.
     *
     * @param string $url Die Basis-URL.
     * @param array<string, string|int|float|bool|null> $params Die hinzuzufügenden Parameter.
     * @param bool $replace Bei true werden existierende Parameter überschrieben.
     * @return string|null Die URL mit den neuen Parametern oder null bei ungültiger URL.
     */
    public static function addQueryParams(string $url, array $params, bool $replace = true): ?string {
        if ($url === '' || !self::isUrl($url)) {
            return null;
        }

        [$base, $query, $fragment] = self::splitReference($url);
        $pairs = self::queryPairs($query);

        foreach ($params as $key => $value) {
            $rest = self::withoutParameter($pairs, (string) $key);
            $replaced = array_diff_key($pairs, $rest);
            if ($replaced !== [] && !$replace) {
                continue;
            }

            $new = http_build_query([$key => $value], '', '&');
            if ($new !== '') {
                $rest[array_key_first($replaced) ?? count($pairs)] = $new;
                ksort($rest);
            }
            $pairs = array_values($rest);
        }

        return self::withQueryPairs($base, $pairs, $fragment);
    }

    /**
     * Entfernt Query-Parameter aus einer URL; die übrigen bleiben unverändert.
     *
     * @param string $url Die URL.
     * @param array<string> $keys Die zu entfernenden Parameter-Namen.
     * @return string|null Die URL ohne die angegebenen Parameter oder null bei ungültiger URL.
     */
    public static function removeQueryParams(string $url, array $keys): ?string {
        if ($url === '' || !self::isUrl($url)) {
            return null;
        }

        [$base, $query, $fragment] = self::splitReference($url);
        $pairs = self::queryPairs($query);

        foreach ($keys as $key) {
            $pairs = self::withoutParameter($pairs, (string) $key);
        }

        return self::withQueryPairs($base, $pairs, $fragment);
    }

    /**
     * Trennt eine Adresse in den Teil vor der Query, die Query ohne `?` (null, wenn
     * keine da ist) und das Fragment samt `#`.
     *
     * @return array{string, string|null, string}
     */
    private static function splitReference(string $reference): array {
        $fragment = (string) strstr($reference, '#');
        $parts = explode('?', substr($reference, 0, strlen($reference) - strlen($fragment)), 2);

        return [$parts[0], $parts[1] ?? null, $fragment];
    }

    /**
     * Rohe `name=wert`-Paare. `parse_str()` benennt Punkte und Leerzeichen um und
     * behält von wiederholten Parametern nur den letzten.
     *
     * @return list<string>
     */
    private static function queryPairs(?string $query): array {
        return $query === null || $query === '' ? [] : explode('&', $query);
    }

    private static function queryPairName(string $pair): string {
        return urldecode(explode('=', $pair, 2)[0]);
    }

    /**
     * @param array<int, string> $pairs
     * @return array<int, string>
     */
    private static function withoutParameter(array $pairs, string $name): array {
        return array_filter($pairs, static function (string $pair) use ($name): bool {
            $pairName = self::queryPairName($pair);

            return $pairName !== $name && !str_starts_with($pairName, $name . '[');
        });
    }

    /** @param array<int, string> $pairs */
    private static function withQueryPairs(string $base, array $pairs, string $fragment): string {
        return $base . ($pairs === [] ? '' : '?' . implode('&', $pairs)) . $fragment;
    }

    /**
     * Löst einen Verweis gegen eine Basis-URL auf (RFC 3986, Abschnitt 5.2).
     *
     * Verweise mit eigenem Schema und Host kommen unverändert zurück. Die Auflösung
     * prüft das Ziel nicht; vor einem Abruf gehört die Prüfung des Aufrufers.
     *
     * @param string $baseUrl Die Basis-URL.
     * @param string $relativePath Der Verweis: Pfad, `?query`, `#fragment`, `//host/pfad` oder URL.
     * @return string|null Die kombinierte URL oder null bei ungültiger Basis-URL.
     */
    public static function resolveRelative(string $baseUrl, string $relativePath): ?string {
        if (!self::isUrl($baseUrl)) {
            return null;
        }

        // isUrl() allein lehnte Umlaute ab, das Ziel geriete als Pfad an die Basis.
        if (self::isUrl($relativePath) || preg_match('~^[a-z][a-z0-9+.-]*://~i', $relativePath) === 1) {
            return $relativePath;
        }

        $parts = parse_url($baseUrl);
        if ($parts === false) {
            return null;
        }

        $scheme = $parts['scheme'] ?? 'http';

        // Protocol-relative URL (//example.com/path)
        if (str_starts_with($relativePath, '//')) {
            return $scheme . ':' . $relativePath;
        }

        $userInfo = isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $basePath = $parts['path'] ?? '/';

        // Punkte in Query und Fragment sind keine Pfadsegmente.
        [$path, $query, $fragment] = self::splitReference($relativePath);
        if ($path === '') {
            $path = $basePath;
            $query ??= $parts['query'] ?? null;
        } else {
            $directory = str_starts_with($path, '/') ? '' : substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $path = self::removeDotSegments($directory . $path);
        }

        return $scheme . '://' . $userInfo . ($parts['host'] ?? '') . $port . $path . ($query === null ? '' : '?' . $query) . $fragment;
    }

    /** Löst `.` und `..` in einem Pfad auf, der mit `/` beginnt (RFC 3986, 5.2.4). */
    private static function removeDotSegments(string $path): string {
        $resolved = [];
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                // Das leere erste Segment steht für den Schrägstrich am Anfang.
                if (count($resolved) > 1) {
                    array_pop($resolved);
                }
            } elseif ($segment !== '.') {
                $resolved[] = $segment;
            }
        }
        if (in_array(end($segments), ['.', '..'], true)) {
            $resolved[] = '';
        }

        return implode('/', $resolved);
    }

    /**
     * Extrahiert alle URLs aus einem Text. Satzzeichen am Ende gehören nicht dazu, eine
     * schließende Klammer nur, wenn die URL sie auch öffnet (`…/Foo_(Bar)`).
     *
     * @param string $text Der Text, in dem nach URLs gesucht wird.
     * @param bool $unique Bei true werden nur eindeutige URLs zurückgegeben.
     * @return array<string> Die gefundenen URLs.
     */
    public static function extractUrls(string $text, bool $unique = true): array {
        $pattern = '/\b(?:https?|ftp):\/\/[^\s<>\[\]{}|\\^`"\']+/i';

        if (preg_match_all($pattern, $text, $matches)) {
            $urls = $matches[0];

            $urls = array_map(self::withoutTrailingPunctuation(...), $urls);

            return $unique ? array_unique($urls) : $urls;
        }

        return [];
    }

    private static function withoutTrailingPunctuation(string $url): string {
        $unopened = substr_count($url, ')') - substr_count($url, '(');
        $end = strlen($url);
        while ($end > 0) {
            $isUnopened = $url[$end - 1] === ')' && $unopened > 0;
            if (!$isUnopened && !str_contains('.,;:!?', $url[$end - 1])) {
                break;
            }
            $unopened -= $isUnopened ? 1 : 0;
            $end--;
        }

        return substr($url, 0, $end);
    }

    /**
     * Prüft, ob eine URL zu einer bestimmten Domain gehört.
     *
     * Verglichen wird nur der Name: Unter einem öffentlichen Suffix (`co.uk`) gehört
     * jede dort registrierte Domain dazu. Wer aus fremden Angaben vergleicht, bildet
     * die Domain mit {@see self::getDomain()}.
     *
     * @param string|null $url Die zu prüfende URL.
     * @param string $domain Die erwartete Domain.
     * @param bool $includeSubdomains Bei true werden auch Subdomains akzeptiert.
     * @return bool True, wenn die URL zur Domain gehört.
     */
    public static function belongsToDomain(?string $url, string $domain, bool $includeSubdomains = true): bool {
        $host = self::getHost($url);
        if ($host === null) {
            return false;
        }

        $host = strtolower($host);
        $domain = strtolower($domain);

        if ($host === $domain) {
            return true;
        }

        if ($includeSubdomains) {
            return str_ends_with($host, '.' . $domain);
        }

        return false;
    }

    /**
     * Kodiert Zugangsdaten, Pfad und Fragment einer URL; die Query bleibt, wie sie ist.
     *
     * Vorhandene `%XX`-Folgen bleiben erhalten, ein zweiter Aufruf ändert also nichts.
     * In Adressen ohne Host (`mailto:`, `tel:`) bleiben auch `@`, `+` und die übrigen
     * dort erlaubten Trennzeichen stehen.
     *
     * @param string $url Die zu kodierende URL.
     * @return string|null Die kodierte URL oder null bei ungültiger URL.
     */
    public static function encode(string $url): ?string {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        $result = '';

        $isOpaque = false;
        if (isset($parts['scheme'])) {
            $isOpaque = !str_starts_with(substr($url, strlen($parts['scheme'])), '://');
            $result .= $parts['scheme'] . ($isOpaque ? ':' : '://');
        }

        if (isset($parts['user'])) {
            $result .= self::encodePart($parts['user']);
            if (isset($parts['pass'])) {
                $result .= ':' . self::encodePart($parts['pass']);
            }
            $result .= '@';
        }

        if (isset($parts['host'])) {
            $result .= $parts['host'];
        }

        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }

        if (isset($parts['path'])) {
            $result .= self::encodePart($parts['path'], $isOpaque ? "/:@!$&'()*+,;=" : '/');
        }

        if (isset($parts['query'])) {
            $result .= '?' . $parts['query'];
        }

        if (isset($parts['fragment'])) {
            $result .= '#' . self::encodePart($parts['fragment']);
        }

        return $result;
    }

    /** Wie `rawurlencode()`, lässt aber vorhandene `%XX`-Folgen und die genannten Zeichen stehen. */
    private static function encodePart(string $part, string $allowed = ''): string {
        return (string) preg_replace_callback(
            '~%(?![0-9A-Fa-f]{2})|[^%A-Za-z0-9._\~' . preg_quote($allowed, '~') . '-]~',
            static fn (array $match): string => rawurlencode($match[0]),
            $part,
        );
    }

    /**
     * Dekodiert eine URL.
     *
     * @param string $url Die zu dekodierende URL.
     * @return string Die dekodierte URL.
     */
    public static function decode(string $url): string {
        return rawurldecode($url);
    }

    /**
     * Prüft, ob eine URL erreichbar ist (HTTP HEAD Request).
     *
     * Interne Ziele werden nicht angefragt (siehe {@see checkedAddresses()}),
     * Weiterleitungen nicht verfolgt.
     *
     * @param string $url Die zu prüfende URL.
     * @param int $timeout Timeout in Sekunden, für alle Adressen des Hosts zusammen.
     * @return bool True, wenn die URL erreichbar ist.
     */
    public static function isReachable(string $url, int $timeout = 5): bool {
        if (!self::isHttpUrl($url)) {
            return false;
        }

        $addresses = self::checkedAddresses($url);
        if ($addresses === []) {
            return self::logWarningAndReturn(false, "isReachable: Ziel blockiert (SSRF-Schutz): {$url}");
        }

        $deadline = microtime(true) + $timeout;
        foreach ($addresses as $ip) {
            $status = static::requestStatus($url, $ip, max(0.0, $deadline - microtime(true)));
            if ($status !== null) {
                return $status >= 200 && $status < 400;
            }
        }

        return false;
    }

    /**
     * SSRF-Schutz: Adressen (A und AAAA), auf die der Host einer URL zeigt. Leer,
     * wenn er sich nicht auflösen lässt oder auch nur eine Adresse nicht weltweit
     * erreichbar ist (z. B. 127.0.0.1, 10.0.0.0/8, 169.254.169.254, ::1).
     *
     * Verbunden wird zu diesen Adressen, nicht zum Namen: Eine zweite Auflösung
     * könnte ein anderes, internes Ziel liefern (DNS-Rebinding).
     *
     * @return list<string>
     */
    private static function checkedAddresses(?string $url): array {
        $host = trim((string) self::getHost($url), '[]'); // IPv6-Literale entklammern
        if ($host === '') {
            return [];
        }

        $addresses = IPHelper::isValidIP($host) ? [$host] : static::resolveHost($host);
        foreach ($addresses as $ip) {
            if (!IPHelper::isGlobalIP($ip)) {
                return [];
            }
        }

        return $addresses;
    }

    /**
     * Löst einen Namen in seine IPv4- und IPv6-Adressen auf.
     *
     * @return list<string>
     */
    protected static function resolveHost(string $host): array {
        $addresses = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    /**
     * Fragt eine URL per HEAD an der genannten Adresse ab. Host-Header und
     * Zertifikatsprüfung behalten den Namen aus der URL.
     *
     * @return int|null Der HTTP-Status oder null ohne Antwort.
     */
    protected static function requestStatus(string $url, string $ip, float $timeout): ?int {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $userInfo = isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $target = $parts['scheme'] . '://' . $userInfo . self::bracketed($ip) . $port . ($parts['path'] ?? '/') . $query;

        $headers = @get_headers($target, context: stream_context_create([
            'http' => [
                'method' => 'HEAD',
                'header' => 'Host: ' . $parts['host'] . $port,
                'timeout' => $timeout,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'peer_name' => trim($parts['host'], '[]'),
            ],
        ]));

        if ($headers === false || preg_match('/HTTP\/\d+\.?\d*\s+(\d{3})/', $headers[0] ?? '', $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Prüft, ob an der Adresse ein Dienst Verbindungen annimmt.
     */
    protected static function canConnect(string $ip, int $port, float $timeout): bool {
        $socket = @fsockopen(self::bracketed($ip), $port, $errno, $errstr, $timeout);
        if ($socket === false) {
            return self::logDebugAndReturn(false, "Socket-Verbindung zu $ip:$port fehlgeschlagen: $errstr ($errno)");
        }

        fclose($socket);
        return true;
    }

    /** In URL und Socket-Ziel steht eine IPv6-Adresse in eckigen Klammern. */
    private static function bracketed(string $ip): string {
        return IPHelper::isIPv6($ip) ? "[$ip]" : $ip;
    }

    /**
     * Prüft, ob der Host einer URL online ist.
     *
     * Verwendet DNS-Lookup und optional einen Socket-Verbindungstest.
     * Im Gegensatz zu isReachable() wird nur geprüft, ob der Server erreichbar ist,
     * nicht ob die spezifische URL antwortet. Interne Ziele gelten als nicht online.
     *
     * @param string|null $url Die zu prüfende URL.
     * @param int $timeout Timeout in Sekunden für den Socket-Test, für alle Adressen des Hosts zusammen.
     * @param bool $checkSocket Bei true wird zusätzlich ein Socket-Verbindungstest durchgeführt.
     * @return bool True, wenn der Host online ist.
     */
    public static function isOnline(?string $url, int $timeout = 3, bool $checkSocket = true): bool {
        $host = self::getHost($url);
        if ($host === null || $host === '') {
            return false;
        }

        $addresses = self::checkedAddresses($url);
        if ($addresses === []) {
            return self::logWarningAndReturn(false, "isOnline: Ziel blockiert (SSRF-Schutz): {$host}");
        }

        if (!$checkSocket) {
            return true;
        }

        // Socket-Verbindungstest
        $port = self::getPort($url);
        if ($port === null) {
            $scheme = self::getScheme($url);
            $port = match ($scheme) {
                'https' => 443,
                'http' => 80,
                'ftp' => 21,
                'ftps' => 990,
                default => 80,
            };
        }

        $deadline = microtime(true) + $timeout;
        foreach ($addresses as $ip) {
            if (static::canConnect($ip, $port, max(0.0, $deadline - microtime(true)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prüft, ob ein Host gültige DNS-Einträge hat.
     *
     * @param string $host Der zu prüfende Hostname.
     * @return bool True, wenn DNS-Einträge vorhanden sind.
     */
    public static function hasValidDns(string $host): bool {
        // IP-Adressen sind immer "gültig" für DNS-Zwecke
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }

        // Prüfe auf A oder AAAA Records
        if (function_exists('checkdnsrr')) {
            return @checkdnsrr($host, 'A') || @checkdnsrr($host, 'AAAA');
        }

        // Fallback: gethostbyname
        $ip = @gethostbyname($host);
        return $ip !== $host;
    }

    /**
     * Generiert eine Slug-URL aus einem Text.
     *
     * @param string $text Der Text.
     * @param string $separator Das Trennzeichen (Standard: '-').
     * @return string Die Slug-URL.
     */
    public static function slugify(string $text, string $separator = '-'): string {
        // Transliteration für Umlaute
        $transliterations = [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
            'Ä' => 'Ae',
            'Ö' => 'Oe',
            'Ü' => 'Ue',
            'é' => 'e',
            'è' => 'e',
            'ê' => 'e',
            'ë' => 'e',
            'á' => 'a',
            'à' => 'a',
            'â' => 'a',
            'ã' => 'a',
            'í' => 'i',
            'ì' => 'i',
            'î' => 'i',
            'ï' => 'i',
            'ó' => 'o',
            'ò' => 'o',
            'ô' => 'o',
            'õ' => 'o',
            'ú' => 'u',
            'ù' => 'u',
            'û' => 'u',
            'ñ' => 'n',
            'ç' => 'c',
        ];

        $text = strtr($text, $transliterations);
        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9\s-]/', '', $text) ?? '';
        $text = preg_replace('/[\s-]+/', $separator, $text) ?? '';
        $text = trim($text, $separator);

        return $text;
    }

    /**
     * Extrahiert die Dateierweiterung aus einer URL.
     *
     * @param string|null $url Die URL.
     * @return string|null Die Dateierweiterung (ohne Punkt) oder null.
     */
    public static function getFileExtension(?string $url): ?string {
        $path = self::getPath($url);
        if ($path === null) {
            return null;
        }

        $filename = basename($path);
        $pos = strrpos($filename, '.');

        if ($pos === false || $pos === 0) {
            return null;
        }

        return strtolower(substr($filename, $pos + 1));
    }

    /**
     * Extrahiert den Dateinamen aus einer URL.
     *
     * @param string|null $url Die URL.
     * @param bool $withExtension Bei true wird die Erweiterung beibehalten.
     * @return string|null Der Dateiname oder null.
     */
    public static function getFilename(?string $url, bool $withExtension = true): ?string {
        $path = self::getPath($url);
        if ($path === null) {
            return null;
        }

        $filename = basename($path);

        if (!$withExtension) {
            $pos = strrpos($filename, '.');
            if ($pos !== false && $pos !== 0) {
                $filename = substr($filename, 0, $pos);
            }
        }

        return $filename !== '' ? $filename : null;
    }

    /**
     * Prüft, ob ein String eine absolute IRI nach RFC 3987 ist: Schema, Doppelpunkt
     * und ein nicht leerer Rest ohne Leer-, Steuer- und in IRIs verbotene Zeichen.
     *
     * Anders als {@see self::isUrl()} gelten auch `urn:`, `tag:` und `mailto:` sowie
     * Nicht-ASCII-Zeichen. Das Schema selbst wird nicht inhaltlich geprüft.
     */
    public static function isAbsoluteIri(?string $iri): bool {
        if ($iri === null || $iri === '') {
            return false;
        }

        return preg_match('/^[a-z][a-z0-9+.\-]*:[^\s\x00-\x1f\x7f<>"{}|\\\\^`]+$/iuD', $iri) === 1;
    }

    /**
     * Ursprung (`scheme://host[:port]`) einer URL — oder `null`, wenn keiner sicher
     * bestimmbar ist.
     *
     * Der Host wird streng geprüft, weil ein Ursprung typischerweise in einen
     * HTTP-Header wandert (CSP, CORS, `postMessage`-Prüfung). `parse_url()` akzeptiert
     * im Host-Teil auch Semikolons, Leerzeichen und Anführungszeichen — ein Semikolon
     * beendet eine CSP-Direktive und startet eine neue (in workDiary Befund S-05 des
     * Sicherheitsscans 2026-08-23). Zugelassen sind Hostnamen und IP-Literale in
     * eckigen Klammern; der Port muss eine gültige Portnummer sein.
     *
     * Schema und Host werden kleingeschrieben (RFC 6454, Abschnitt 4) – bei
     * IPv6-Literalen betrifft das nur die Hex-Ziffern ("[FE80::1]" -> "[fe80::1]").
     *
     * @param list<string> $schemes Erlaubte Schemata, kleingeschrieben.
     */
    public static function origin(?string $url, array $schemes = ['http', 'https']): ?string {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, $schemes, true)) {
            return null;
        }

        $host = (string) $parts['host'];
        $literal = trim($host, '[]');

        $isHostname = filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        $isIpLiteral = $literal !== $host && filter_var($literal, FILTER_VALIDATE_IP) !== false;

        if (!$isHostname && !$isIpLiteral) {
            return null;
        }

        $origin = $scheme . '://' . strtolower($host);

        if (!empty($parts['port'])) {
            $port = (string) $parts['port'];
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                return null;
            }
            $origin .= ':' . $port;
        }

        return $origin;
    }
}
