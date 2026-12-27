<?php
/*
 * Created on   : Sun Dec 29 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlHelper.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Helper\Data;

use CommonToolkit\Contracts\Abstracts\HelperAbstract;
use CommonToolkit\Entities\XML\XsdValidationResult;
use CommonToolkit\Exceptions\Parsers\MalformedDocumentException;
use CommonToolkit\Helper\FileSystem\File;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use RuntimeException;

/**
 * Helper-Klasse für XML-Verarbeitung und Validierung.
 *
 * Bietet Funktionen für:
 * - XML-Validierung gegen XSD-Schemas
 * - Pretty-Print Formatierung
 * - Namespace-Extraktion
 * - XML zu Array Konvertierung
 * - XPath-Abfragen
 * - SEPA/CAMT/PAIN XML spezifische Funktionen
 */
class XmlHelper extends HelperAbstract {
    use ErrorLog;

    /** Flags, die Entities auflösen oder eine DTD nachladen; hinter {@see loadUntrusted()} nie erlaubt. */
    private const DTD_FLAGS = LIBXML_NOENT | LIBXML_DTDLOAD | LIBXML_DTDATTR | LIBXML_DTDVALID | LIBXML_XINCLUDE;

    /**
     * Lädt fremdes XML - die eine Stelle für alle Leser, deren Eingabe von
     * außen kommt.
     *
     * Abgewiesen wird jede DOCTYPE, mit $allowDoctype nur eine mit
     * Entity-Deklarationen: Eine Datei von 100 KB kann ein internes Entity
     * tausendfach verwenden und den Text beim Lesen der Knoten auf Gigabyte
     * vervielfachen, ohne dass libxml eingreift. Eine DOCTYPE ohne Entities
     * (RSS 0.91, Property-Listen, GDPdU, BMEcat, XHTML) ist harmlos. Geprüft
     * wird am geparsten Dokument, also in jeder Kodierung.
     *
     * Netzwerkzugriffe sind aus; Flags, die Entities auflösen oder eine DTD
     * laden, wirken nicht. Der libxml-Zustand des Aufrufers (interne Fehler an
     * oder aus) bleibt, wie er war; ins Protokoll schreibt die Methode nichts.
     *
     * @param DOMDocument $document Ziel, auch eine Unterklasse; nach einer Ausnahme ist sein Inhalt unbestimmt.
     * @param string $xml Der XML-Text
     * @param int $additionalFlags Zusätzliche LIBXML_*-Flags (z.B. LIBXML_NOBLANKS)
     * @param bool $allowDoctype DOCTYPE ohne Entity-Deklarationen zulassen
     * @return list<string> Meldungen, die das Laden nicht verhindert haben (etwa ein nicht deklarierter Präfix)
     * @throws MalformedDocumentException Kein wohlgeformtes XML, unerlaubte DOCTYPE oder Entity-Deklarationen
     */
    public static function loadUntrusted(DOMDocument $document, string $xml, int $additionalFlags = 0, bool $allowDoctype = false): array {
        if (trim($xml) === '') {
            throw new MalformedDocumentException('Ungültiges XML-Dokument: kein Inhalt');
        }

        $document->substituteEntities = false;
        $document->resolveExternals = false;
        $document->validateOnParse = false;
        $flags = ($additionalFlags & ~(self::DTD_FLAGS | LIBXML_NOERROR | LIBXML_NOWARNING)) | LIBXML_NONET;
        // PARSEHUGE schaltet auch die Bremse gegen verschachtelte Entities ab, die schon beim Parsen wirken.
        if (($flags & LIBXML_PARSEHUGE) !== 0 && self::mayHaveDoctype($xml)) {
            $flags &= ~LIBXML_PARSEHUGE;
        }

        $useInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadXML($xml, $flags);
            $errors = self::getLibXmlErrors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useInternalErrors);
        }

        // Neuere Fassungen von libxml2 brechen bei vielen Entities schon das Laden ab; der Grund bleibt die DOCTYPE.
        if ($loaded ? self::declaresEntities($document) : self::hasDoctype($xml, true)) {
            throw new MalformedDocumentException('XML-Dokument mit Entity-Deklarationen in der DOCTYPE wird nicht gelesen');
        }
        if (!$allowDoctype && ($loaded ? $document->doctype !== null : self::hasDoctype($xml))) {
            throw new MalformedDocumentException('XML-Dokument mit DOCTYPE wird nicht gelesen');
        }
        if (!$loaded) {
            throw new MalformedDocumentException('Ungültiges XML-Dokument: ' . ($errors[0] ?? 'Unbekannter Fehler'));
        }

        return $errors;
    }

    /**
     * Steht vor dem Wurzelelement eine DOCTYPE? Eine Textsuche im Vorspann, um
     * einen gescheiterten Ladeversuch zu begründen; als Schutz taugt sie nicht,
     * weil sie nicht jede Kodierung liest ({@see loadUntrusted()}).
     *
     * @param string $xml Der XML-Text; sein Anfang genügt
     * @param bool $withEntities Nur eine DOCTYPE mit Entity-Deklarationen zählt
     */
    public static function hasDoctype(string $xml, bool $withEntities = false): bool {
        $start = str_replace("\0", '', substr($xml, 0, 1 << 20));
        $misc = '<\?(?:.*?\?>|.*+\z)|<!--(?:.*?-->|.*+\z)';
        $literal = '"[^"]*+"|\'[^\']*+\'';
        $doctype = "(?:[^\\[>\"']++|$literal)*+(?:\\[(?:[^\\]\"'<]++|$literal|$misc|<)*+)?+";

        return preg_match("~^(?:\\xEF\\xBB\\xBF|\\xFF\\xFE|\\xFE\\xFF)?+(?:\\s++|$misc)*+<!DOCTYPE$doctype~s", $start, $match) === 1
            && (!$withEntities || str_contains($match[0], '<!ENTITY'));
    }

    /** Deklariert die DOCTYPE eines geladenen Dokuments Entities (auch Parameter-Entities)? */
    public static function declaresEntities(DOMDocument $document): bool {
        $doctype = $document->doctype;

        return $doctype !== null
            && ($doctype->entities->length > 0 || stripos((string) $doctype->internalSubset, '<!ENTITY') !== false);
    }

    /**
     * Kann der Text eine DOCTYPE enthalten? Im Zweifel ja: In Kodierungen, die
     * "<" anders schreiben (UTF-7, EBCDIC), sieht die Textsuche nichts.
     */
    private static function mayHaveDoctype(string $xml): bool {
        if (str_contains(substr($xml, 0, 4), "\0")) {
            $xml = str_replace("\0", '', $xml);
        }
        if (stripos($xml, '<!DOCTYPE') !== false || preg_match('/^(?:\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)?\s*</', $xml) !== 1) {
            return true;
        }

        return preg_match('/^[^>]*\sencoding\s*=\s*["\'](?!(?:utf-?8|utf-?16(?:le|be)?|us-ascii|iso-8859-\d+|windows-125\d)["\'])/i', $xml) === 1;
    }

    /**
     * Validiert ein XML-Dokument auf syntaktische Korrektheit. Entity-
     * Deklarationen gelten als ungültig ({@see loadUntrusted()}).
     *
     * @param string $xml Der XML-String
     * @return bool True wenn gültig, false andernfalls
     */
    public static function isValid(string $xml): bool {
        try {
            $errors = self::loadUntrusted(new DOMDocument, $xml, 0, true);
        } catch (MalformedDocumentException $e) {
            $errors = [$e->getMessage()];
        }
        foreach ($errors as $error) {
            self::logError('XML-Validierung: ' . $error);
        }

        return $errors === [];
    }

    /**
     * Lädt einen XML-String sicher als SimpleXMLElement (XXE-geschützt).
     *
     * Deaktiviert externe Entities und Netzwerkzugriffe, um XXE-Angriffe,
     * SSRF und Billion-Laughs-DoS zu verhindern. Ein Dokument mit
     * Entity-Deklarationen ergibt false, eine DOCTYPE ohne Entities ist
     * erlaubt ({@see loadUntrusted()}).
     *
     * @param string $xml Der XML-String
     * @param int $additionalFlags Zusätzliche LIBXML_*-Flags (z.B. LIBXML_NOCDATA)
     * @return \SimpleXMLElement|false SimpleXMLElement oder false bei Fehler
     */
    public static function safeLoadString(string $xml, int $additionalFlags = 0): \SimpleXMLElement|false {
        $doc = new DOMDocument;
        try {
            self::loadUntrusted($doc, $xml, $additionalFlags, true);
        } catch (MalformedDocumentException) {
            return false;
        }

        return simplexml_import_dom($doc) ?? false;
    }

    /**
     * Lädt einen XML-String sicher als DOMDocument (XXE-geschützt).
     *
     * Für Fälle, die DOM brauchen (XPath über Namensräume hinweg, Knoten-
     * Text in Dokumentreihenfolge, etwa die Teile einer DOCX-Datei). Dokumente
     * mit DOCTYPE oder Entity-Deklaration werden abgewiesen — ohne DTD kann
     * kein externes Entity und keine Entity-Expansion (Billion Laughs) greifen.
     * Fehler bleiben intern (keine PHP-Warnung), Netzwerkzugriffe sind aus.
     *
     * @param string $xml Der XML-String
     * @param int $additionalFlags Zusätzliche LIBXML_*-Flags (z.B. LIBXML_NOCDATA)
     * @return DOMDocument|null Das Dokument oder null bei ungültigem XML bzw. DTD
     */
    public static function safeLoadDom(string $xml, int $additionalFlags = 0): ?DOMDocument {
        $doc = new DOMDocument;

        return self::safeLoadInto($doc, $xml, $additionalFlags) ? $doc : null;
    }

    /**
     * Wie {@see safeLoadDom()}, lädt aber in ein vorhandenes Dokument — etwa eine
     * Unterklasse von DOMDocument, die eine Bibliothek als Antworttyp verlangt.
     *
     * @param DOMDocument $document Ziel; bei false ist sein Inhalt unbestimmt.
     * @param string $xml Der XML-String
     * @param int $additionalFlags Zusätzliche LIBXML_*-Flags
     * @return bool false bei ungültigem XML bzw. DTD
     */
    public static function safeLoadInto(DOMDocument $document, string $xml, int $additionalFlags = 0): bool {
        try {
            self::loadUntrusted($document, $xml, $additionalFlags);
        } catch (MalformedDocumentException) {
            return false;
        }

        return true;
    }

    /**
     * Maskiert Text für XML-Inhalt und -Attribute (&, <, >, ", ').
     *
     * Anders als HTML-Entities erzeugt das nur die fünf in XML vordefinierten
     * Entities; ungültiges UTF-8 wird ersetzt statt den Wert zu leeren.
     */
    public static function escape(string $value): string {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Validiert XML gegen ein XSD-Schema.
     *
     * @param string $xml Der XML-String
     * @param string $xsdFile Pfad zur XSD-Schema-Datei
     * @return array{valid: bool, errors: string[]} Validierungsergebnis
     */
    public static function validateAgainstXsd(string $xml, string $xsdFile): array {
        if (!File::exists($xsdFile)) {
            $error = "XSD-Schema-Datei nicht gefunden: {$xsdFile}";
            return self::logErrorAndReturn(['valid' => false, 'errors' => [$error]], $error);
        }

        $doc = new DOMDocument;
        try {
            self::loadUntrusted($doc, $xml, 0, true);
        } catch (MalformedDocumentException $e) {
            return ['valid' => false, 'errors' => [$e->getMessage()]];
        }

        return self::validateSchema($doc, $xsdFile);
    }

    /**
     * Prüft ein geladenes Dokument gegen ein Schema und sammelt die Meldungen,
     * ohne den libxml-Zustand des Aufrufers zu verändern.
     *
     * @return array{valid: bool, errors: string[]}
     */
    public static function validateSchema(DOMDocument $document, string $xsdFile): array {
        $useInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $valid = $document->schemaValidate($xsdFile);

            return ['valid' => $valid, 'errors' => $valid ? [] : self::getLibXmlErrors()];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($useInternalErrors);
        }
    }

    /**
     * Validiert XML gegen ein XSD-Schema und gibt ein typisiertes Ergebnis zurück.
     *
     * @param string $xml Der XML-String
     * @param string $xsdFile Pfad zur XSD-Schema-Datei
     * @return XsdValidationResult Typisiertes Validierungsergebnis
     */
    public static function validateAgainstXsdTyped(string $xml, string $xsdFile): XsdValidationResult {
        $result = self::validateAgainstXsd($xml, $xsdFile);

        return new XsdValidationResult(
            valid: $result['valid'],
            errors: $result['errors'],
            xsdFile: $xsdFile
        );
    }

    /**
     * Sammelt LibXML-Fehler und formatiert sie als String-Array.
     *
     * @return list<string> Array von Fehlermeldungen
     */
    public static function getLibXmlErrors(): array {
        $errors = [];
        foreach (libxml_get_errors() as $error) {
            $level = match ($error->level) {
                LIBXML_ERR_WARNING => 'Warning',
                LIBXML_ERR_ERROR => 'Error',
                LIBXML_ERR_FATAL => 'Fatal Error',
                default => 'Unknown'
            };

            $errors[] = "{$level}: " . trim($error->message) . " (Zeile {$error->line}, Spalte {$error->column})";
        }
        libxml_clear_errors();

        return $errors;
    }

    /**
     * Formatiert XML für bessere Lesbarkeit (Pretty-Print).
     *
     * @param string $xml Der XML-String
     * @return string Der formatierte XML-String
     * @throws InvalidArgumentException Bei ungültigem XML
     */
    public static function prettyFormat(string $xml): string {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;
        self::loadOrThrow($doc, $xml);

        $formatted = $doc->saveXML();
        if ($formatted === false) {
            self::logErrorAndThrow(RuntimeException::class, 'XML-Formatierung fehlgeschlagen');
        }

        return $formatted;
    }

    /**
     * Extrahiert alle Namespaces aus einem XML-Dokument.
     *
     * @param string $xml Der XML-String
     * @return array<string, string|null> Array von Namespace-Prefix zu URI Mappings
     */
    public static function extractNamespaces(string $xml): array {
        $doc = new DOMDocument;
        try {
            self::loadUntrusted($doc, $xml, 0, true);
        } catch (MalformedDocumentException $e) {
            return self::logErrorAndReturn([], 'Fehler beim Laden des XML für Namespace-Extraktion: ' . $e->getMessage());
        }

        $xpath = new DOMXPath($doc);
        $namespaces = [];

        // Root-Element Namespaces
        $root = $doc->documentElement;
        $rootNamespaces = $root !== null ? $xpath->query('namespace::*', $root) : false;
        if ($rootNamespaces !== false) {
            foreach ($rootNamespaces as $namespace) {
                $prefix = $namespace->localName === 'xmlns' ? '' : $namespace->localName;
                $namespaces[$prefix] = $namespace->nodeValue;
            }
        }

        return $namespaces;
    }

    /**
     * Konvertiert XML zu einem assoziativen Array.
     *
     * Text neben Attributen oder Unterelementen steht unter `_value`, ebenso der Text
     * eines Wurzelelements, das sonst nichts enthält. Bei Mischinhalt sind die Textstücke
     * mit einem Leerzeichen verbunden; ihre Stellung zwischen den Elementen geht verloren.
     *
     * @param string $xml Der XML-String
     * @param bool $preserveAttributes Ob Attribute beibehalten werden sollen
     * @return array<string, mixed> Das konvertierte Array
     * @throws InvalidArgumentException Bei ungültigem XML
     */
    public static function xmlToArray(string $xml, bool $preserveAttributes = true): array {
        $doc = new DOMDocument;
        self::loadOrThrow($doc, $xml);

        $result = self::nodeToArray($doc->documentElement, $preserveAttributes);

        return is_array($result) ? $result : ['_value' => $result];
    }

    /**
     * Lädt XML für die Methoden, die ein ungültiges Dokument als InvalidArgumentException melden.
     *
     * @throws InvalidArgumentException
     */
    private static function loadOrThrow(DOMDocument $document, string $xml): void {
        try {
            self::loadUntrusted($document, $xml, 0, true);
        } catch (MalformedDocumentException $e) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Ungültiger XML-String: ' . $e->getMessage(), [], $e);
        }
    }

    /**
     * Konvertiert einen DOM-Knoten rekursiv zu einem Array.
     *
     * @param \DOMNode|null $node Der DOM-Knoten
     * @param bool $preserveAttributes Ob Attribute beibehalten werden sollen
     * @return mixed Das konvertierte Array oder der Wert
     */
    private static function nodeToArray(?\DOMNode $node, bool $preserveAttributes): mixed {
        if ($node === null) {
            return null;
        }

        $result = [];

        // Attribute hinzufügen
        if ($preserveAttributes && $node instanceof DOMElement && $node->hasAttributes()) {
            foreach ($node->attributes as $attribute) {
                $result['@' . $attribute->nodeName] = $attribute->nodeValue;
            }
        }

        if ($node->hasChildNodes()) {
            $children = [];
            $texts = [''];

            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                    // Text und CDATA nebeneinander sind ein Stück
                    $texts[array_key_last($texts)] .= $child->textContent;
                } elseif ($child->nodeType === XML_ELEMENT_NODE) {
                    $children[$child->nodeName][] = self::nodeToArray($child, $preserveAttributes);
                    $texts[] = '';
                }
            }

            $text = implode(' ', array_filter(array_map(trim(...), $texts), static fn (string $part): bool => $part !== ''));
            if ($text !== '') {
                if ($result === [] && $children === []) {
                    return $text;
                }
                $result['_value'] = $text;
            }

            foreach ($children as $name => $values) {
                $result[$name] = count($values) === 1 ? $values[0] : $values;
            }
        }

        return $result;
    }

    /**
     * Führt eine XPath-Abfrage auf XML aus.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck
     * @param array<string, string> $namespaces Namespace-Registrierungen (prefix => uri)
     * @return list<string|null> Array von gefundenen Werten
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpath(string $xml, string $xpath, array $namespaces = []): array {
        $doc = new DOMDocument;
        self::loadOrThrow($doc, $xml);

        $xpathObj = new DOMXPath($doc);

        // Namespaces registrieren
        foreach ($namespaces as $prefix => $uri) {
            $xpathObj->registerNamespace($prefix, $uri);
        }

        $nodes = $xpathObj->query($xpath);
        if ($nodes === false) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Ungültiger XPath-Ausdruck');
        }

        $results = [];
        foreach ($nodes as $node) {
            $results[] = $node->nodeValue;
        }

        return $results;
    }

    /**
     * Führt eine XPath-Abfrage aus und gibt die DOM-Nodes zurück.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck
     * @param array<string, string> $namespaces Namespace-Registrierungen (prefix => uri)
     * @return DOMElement[] Array von gefundenen DOM-Elementen
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpathNodes(string $xml, string $xpath, array $namespaces = []): array {
        $doc = new DOMDocument;
        self::loadOrThrow($doc, $xml);

        $xpathObj = new DOMXPath($doc);

        foreach ($namespaces as $prefix => $uri) {
            $xpathObj->registerNamespace($prefix, $uri);
        }

        $nodeList = $xpathObj->query($xpath);
        if ($nodeList === false) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Ungültiger XPath-Ausdruck');
        }

        $results = [];
        foreach ($nodeList as $node) {
            if ($node instanceof DOMElement) {
                $results[] = $node;
            }
        }

        return $results;
    }

    /**
     * Führt eine XPath-Abfrage mit automatischer Namespace-Erkennung aus und gibt DOM-Nodes zurück.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck (mit 'ns:' Prefix für Namespace-Elemente)
     * @return DOMElement[] Array von gefundenen DOM-Elementen
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpathAutoNodes(string $xml, string $xpath): array {
        $namespaces = self::extractNamespaces($xml);
        $defaultNs = $namespaces[''] ?? null;

        $nsMapping = [];
        if ($defaultNs !== null) {
            $nsMapping['ns'] = $defaultNs;
        }

        foreach ($namespaces as $prefix => $uri) {
            if ($prefix !== '' && $prefix !== 'xml' && $uri !== null) {
                $nsMapping[$prefix] = $uri;
            }
        }

        return self::xpathNodes($xml, $xpath, $nsMapping);
    }

    /**
     * Führt eine XPath-Abfrage aus und gibt das erste Ergebnis zurück.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck
     * @param array<string, string> $namespaces Namespace-Registrierungen (prefix => uri)
     * @return string|null Das erste Ergebnis oder null wenn nicht gefunden
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpathFirst(string $xml, string $xpath, array $namespaces = []): ?string {
        $results = self::xpath($xml, $xpath, $namespaces);
        return $results[0] ?? null;
    }

    /**
     * Führt eine XPath-Abfrage mit automatischer Namespace-Erkennung aus.
     *
     * Erkennt den Default-Namespace aus dem XML und registriert ihn als 'ns'.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck (mit 'ns:' Prefix für Namespace-Elemente)
     * @return list<string|null> Array von gefundenen Werten
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpathAuto(string $xml, string $xpath): array {
        $namespaces = self::extractNamespaces($xml);
        $defaultNs = $namespaces[''] ?? null;

        $nsMapping = [];
        if ($defaultNs !== null) {
            $nsMapping['ns'] = $defaultNs;
        }

        // Alle anderen Namespaces auch registrieren
        foreach ($namespaces as $prefix => $uri) {
            if ($prefix !== '' && $prefix !== 'xml' && $uri !== null) {
                $nsMapping[$prefix] = $uri;
            }
        }

        return self::xpath($xml, $xpath, $nsMapping);
    }

    /**
     * Führt eine XPath-Abfrage mit automatischer Namespace-Erkennung aus und gibt das erste Ergebnis zurück.
     *
     * @param string $xml Der XML-String
     * @param string $xpath Der XPath-Ausdruck (mit 'ns:' Prefix für Namespace-Elemente)
     * @return string|null Das erste Ergebnis oder null wenn nicht gefunden
     * @throws InvalidArgumentException Bei ungültigem XML oder XPath
     */
    public static function xpathAutoFirst(string $xml, string $xpath): ?string {
        $results = self::xpathAuto($xml, $xpath);
        return $results[0] ?? null;
    }

    /**
     * Extrahiert SEPA Message ID aus CAMT oder PAIN XML.
     *
     * Unterstützt alle gängigen ISO 20022 Formate:
     * - CAMT.052 (Intraday Report) - Versionen 001.02 bis 001.12
     * - CAMT.053 (Statement) - Versionen 001.02 bis 001.12
     * - CAMT.054 (Debit/Credit Notification) - Versionen 001.02 bis 001.12
     * - PAIN.001 (Customer Credit Transfer) - Versionen 001.03 bis 001.12
     * - PAIN.002 (Payment Status Report) - Versionen 001.03 bis 001.14
     * - PAIN.008 (Customer Direct Debit) - Versionen 001.02 bis 001.11
     *
     * @param string $xml Das SEPA XML-Dokument
     * @return string|null Die Message ID oder null wenn nicht gefunden
     */
    public static function extractSepaMessageId(string $xml): ?string {
        try {
            // Versuche zuerst mit automatischer Namespace-Erkennung
            $result = self::xpathAutoFirst($xml, '//ns:GrpHdr/ns:MsgId');
            if ($result !== null) {
                return $result;
            }

            // Fallback: Ohne Namespace (für ältere Formate)
            $result = self::xpathFirst($xml, '//GrpHdr/MsgId');
            if ($result !== null) {
                return $result;
            }

            return null;
        } catch (InvalidArgumentException $e) {
            return self::logErrorAndReturn(null, "Fehler bei SEPA Message ID Extraktion: " . $e->getMessage());
        }
    }

    /**
     * Validiert SEPA XML gegen die entsprechenden XSD-Schemas.
     *
     * Erkennt automatisch das Schema aus dem Namespace des Dokuments.
     * Unterstützt CAMT.052, CAMT.053, CAMT.054, PAIN.001, PAIN.002, PAIN.008.
     *
     * @param string $xml Das SEPA XML-Dokument
     * @param string $schemaDir Verzeichnis mit XSD-Schema-Dateien
     * @return array{valid: bool, errors: string[], messageType: string|null, schemaVersion: string|null}
     */
    public static function validateSepaXml(string $xml, string $schemaDir): array {
        $doc = new DOMDocument;
        try {
            self::loadUntrusted($doc, $xml);
        } catch (MalformedDocumentException $e) {
            return ['valid' => false, 'errors' => ['Ungültiger XML', $e->getMessage()], 'messageType' => null, 'schemaVersion' => null];
        }

        $root = $doc->documentElement;
        $messageType = $root?->localName;

        if ($messageType === null) {
            return ['valid' => false, 'errors' => ['Kein Root-Element gefunden'], 'messageType' => null, 'schemaVersion' => null];
        }

        // Namespace aus Root-Element extrahieren
        $namespace = $root->namespaceURI ?? $root->getAttribute('xmlns');

        // Schema-Version aus Namespace extrahieren (z.B. camt.053.001.08 aus urn:iso:std:iso:20022:tech:xsd:camt.053.001.08)
        $schemaVersion = null;
        if (preg_match('/:(camt|pain)\.\d{3}\.\d{3}\.\d{2}$/', $namespace, $matches)) {
            $schemaVersion = substr($namespace, strrpos($namespace, ':') + 1);
        }

        // Message-Type zu Schema-Prefix Mapping
        $messageTypeMap = [
            // CAMT-Formate
            'BkToCstmrStmt' => 'camt.053',       // Bank to Customer Statement
            'BkToCstmrAcctRpt' => 'camt.052',    // Bank to Customer Account Report
            'BkToCstmrDbtCdtNtfctn' => 'camt.054', // Debit/Credit Notification
            // PAIN-Formate
            'CstmrCdtTrfInitn' => 'pain.001',    // Customer Credit Transfer Initiation
            'CstmrPmtStsRpt' => 'pain.002',      // Customer Payment Status Report
            'CstmrDrctDbtInitn' => 'pain.008',   // Customer Direct Debit Initiation
            // Document-Wrapper
            'Document' => null,                  // Benötigt Schema-Version aus Namespace
        ];

        $schemaPrefix = $messageTypeMap[$messageType] ?? null;

        // Wenn Document-Wrapper, Prefix aus Schema-Version extrahieren
        if ($messageType === 'Document' && $schemaVersion !== null) {
            $schemaPrefix = substr($schemaVersion, 0, 8); // z.B. "camt.053"
        }

        if ($schemaPrefix === null && $schemaVersion === null) {
            return [
                'valid' => false,
                'errors' => ["Unbekannter SEPA Message-Type: {$messageType}"],
                'messageType' => $messageType,
                'schemaVersion' => null,
            ];
        }

        // Schema-Datei bestimmen
        $schemaFile = $schemaVersion !== null
            ? "{$schemaVersion}.xsd"
            : null;

        // Fallback: Versuche Schema-Datei im Verzeichnis zu finden
        if ($schemaFile === null) {
            $schemaDir = rtrim($schemaDir, '/\\');
            $pattern = $schemaDir . DIRECTORY_SEPARATOR . "{$schemaPrefix}.001.*.xsd";
            $files = glob($pattern);

            if (!empty($files)) {
                // Neueste Version verwenden
                rsort($files);
                $schemaFile = basename($files[0]);
            }
        }

        if ($schemaFile === null) {
            return [
                'valid' => false,
                'errors' => ["Kein passendes XSD-Schema gefunden für: {$messageType}"],
                'messageType' => $messageType,
                'schemaVersion' => $schemaVersion,
            ];
        }

        $schemaPath = rtrim($schemaDir, '/\\') . DIRECTORY_SEPARATOR . $schemaFile;
        $result = self::validateAgainstXsd($xml, $schemaPath);
        $result['messageType'] = $messageType;
        $result['schemaVersion'] = $schemaVersion;

        return $result;
    }

    /**
     * Konvertiert ein Array zu XML.
     *
     * @param array<string, mixed> $array Das zu konvertierende Array
     * @param string $rootElement Name des Root-Elements
     * @param string $encoding XML-Encoding
     * @param string|null $namespaceUri Optionale Namespace-URI für das Root-Element
     * @param string|null $namespacePrefix Optionaler Namespace-Prefix
     * @return string Der XML-String
     */
    public static function arrayToXml(
        array $array,
        string $rootElement = 'root',
        string $encoding = 'UTF-8',
        ?string $namespaceUri = null,
        ?string $namespacePrefix = null
    ): string {
        $doc = new DOMDocument('1.0', $encoding);
        $doc->formatOutput = true;

        // Root-Element mit optionalem Namespace erstellen
        if ($namespaceUri !== null) {
            $qualifiedName = $namespacePrefix !== null
                ? "{$namespacePrefix}:{$rootElement}"
                : $rootElement;
            $root = $doc->createElementNS($namespaceUri, $qualifiedName);
        } else {
            $root = $doc->createElement($rootElement);
        }
        $doc->appendChild($root);

        self::arrayToXmlRecursive($array, $doc, $root);

        $xml = $doc->saveXML();
        if ($xml === false) {
            self::logErrorAndThrow(RuntimeException::class, 'XML-Generierung fehlgeschlagen');
        }

        return $xml;
    }

    /**
     * Rekursive Helper-Funktion für Array zu XML Konvertierung.
     *
     * Unterstützt Attribute via '@'-Prefix und Textinhalt via '_value'.
     * Beispiel: ['element' => ['@id' => '123', '_value' => 'text']]
     *        => <element id="123">text</element>
     *
     * @param array<array-key, mixed> $array Das Array
     * @param DOMDocument $doc Das DOM-Dokument
     * @param DOMElement $parent Das Parent-Element
     */
    private static function arrayToXmlRecursive(array $array, DOMDocument $doc, DOMElement $parent): void {
        foreach ($array as $key => $value) {
            $keyStr = (string) $key;

            // Attribute (mit @ Prefix) direkt am Parent setzen
            if (str_starts_with($keyStr, '@')) {
                $attrName = substr($keyStr, 1);
                $parent->setAttribute($attrName, (string) $value);
                continue;
            }

            // Textinhalt (_value) direkt als Text-Node hinzufügen
            if ($keyStr === '_value') {
                $parent->appendChild($doc->createTextNode((string) $value));
                continue;
            }

            if (is_array($value)) {
                // Prüfe ob es ein numerisches Array ist (mehrere gleichnamige Elemente)
                if (array_is_list($value)) {
                    foreach ($value as $item) {
                        $element = $doc->createElement($keyStr);
                        $parent->appendChild($element);
                        if (is_array($item)) {
                            self::arrayToXmlRecursive($item, $doc, $element);
                        } else {
                            $element->appendChild($doc->createTextNode((string) $item));
                        }
                    }
                } else {
                    $element = $doc->createElement($keyStr);
                    $parent->appendChild($element);
                    self::arrayToXmlRecursive($value, $doc, $element);
                }
            } else {
                $element = $doc->createElement($keyStr);
                $element->appendChild($doc->createTextNode((string) $value));
                $parent->appendChild($element);
            }
        }
    }

    /**
     * Entfernt XML-Kommentare aus einem XML-String.
     *
     * @param string $xml Der XML-String
     * @return string XML ohne Kommentare
     */
    public static function removeComments(string $xml): string {
        return preg_replace('/<!--.*?-->/s', '', $xml) ?? $xml;
    }

    /**
     * Komprimiert XML durch Entfernen überflüssiger Leerzeichen.
     *
     * @param string $xml Der XML-String
     * @return string Komprimiertes XML
     */
    public static function minify(string $xml): string {
        $doc = new DOMDocument;
        try {
            self::loadUntrusted($doc, $xml, 0, true);
        } catch (MalformedDocumentException $e) {
            return self::logErrorAndReturn($xml, 'Fehler beim XML-Minify: ' . $e->getMessage());
        }

        $doc->preserveWhiteSpace = false;
        $minified = $doc->saveXML();

        if ($minified === false) {
            return self::logErrorAndReturn($xml, 'Fehler beim XML-Minify: Speichern fehlgeschlagen');
        }

        // Zusätzlich Zeilenumbrüche zwischen Elementen entfernen
        return preg_replace('/>\s+</', '><', $minified) ?? $minified;
    }
}
