<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlHelperUntrustedTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use Closure;
use CommonToolkit\Contracts\Abstracts\XML\XmlParserAbstract;
use CommonToolkit\Entities\XML\Document;
use CommonToolkit\Exceptions\Parsers\MalformedDocumentException;
use CommonToolkit\Helper\Data\XmlHelper;
use CommonToolkit\Helper\FileSystem\FileTypes\XmlFile;
use CommonToolkit\Parsers\{ExtendedDOMDocumentParser, FeedParser};
use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;
use Throwable;

/**
 * Alle XML-Leser des Toolkits weisen Entity-Deklarationen über
 * XmlHelper::loadUntrusted() ab, in jeder Kodierung. Eine DOCTYPE ohne
 * Entities bleibt lesbar, wo sie es bisher war.
 */
class XmlHelperUntrustedTest extends BaseTestCase {
    /** 20 KB Eingabe, die beim Lesen der Knoten zu 20 MB Text würden. */
    private static function amplifier(): string {
        return '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY e "' . str_repeat('x', 10_000) . '">]><a><b>' . str_repeat('&e;', 2_000) . '</b></a>';
    }

    private static function utf16(string $xml): string {
        return "\xFF\xFE" . mb_convert_encoding(str_replace('version="1.0"', 'version="1.0" encoding="UTF-16"', $xml), 'UTF-16LE', 'UTF-8');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function documentsWithEntities(): array {
        $parameter = '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY % p "x">]><a><b>1</b></a>';
        $external = '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY e SYSTEM "file:///etc/hostname">]><a><b>&e;</b></a>';

        return [
            'internes Entity' => [self::amplifier()],
            'internes Entity in UTF-16' => [self::utf16(self::amplifier())],
            'Parameter-Entity' => [$parameter],
            'Parameter-Entity in UTF-16' => [self::utf16($parameter)],
            'externes Entity' => [$external],
        ];
    }

    #[DataProvider('documentsWithEntities')]
    public function test_every_reader_refuses_entity_declarations(string $xml): void {
        $file = self::tempFile($xml);
        $xsd = self::tempFile('<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"><xs:element name="a"/></xs:schema>');
        try {
            $this->assertFalse(XmlHelper::safeLoadString($xml));
            $this->assertNull(XmlHelper::safeLoadDom($xml));
            $this->assertFalse(XmlHelper::isValid($xml));
            $this->assertSame([], XmlHelper::extractNamespaces($xml));
            $this->assertSame($xml, XmlHelper::minify($xml));
            $this->assertFalse(XmlHelper::validateAgainstXsd($xml, $xsd)['valid']);
            $this->assertFalse(XmlHelper::validateSepaXml($xml, sys_get_temp_dir())['valid']);
            $this->assertFalse(ExtendedDOMDocumentParser::isWellFormed($xml)['valid']);
            $this->assertFalse(XmlFile::isWellFormed($file));

            $this->assertRefused(MalformedDocumentException::class, static fn () => XmlHelper::loadUntrusted(new DOMDocument, $xml, 0, true));
            $this->assertRefused(MalformedDocumentException::class, static fn () => ExtendedDOMDocumentParser::fromString($xml));
            $this->assertRefused(MalformedDocumentException::class, static fn () => new class($xml) extends XmlParserAbstract {});
            $this->assertRefused(MalformedDocumentException::class, static fn () => FeedParser::fromString($xml));
            $this->assertRefused(InvalidArgumentException::class, static fn () => Document::fromString($xml));
            $this->assertRefused(InvalidArgumentException::class, static fn () => XmlHelper::prettyFormat($xml));
            $this->assertRefused(InvalidArgumentException::class, static fn () => XmlHelper::xmlToArray($xml));
            $this->assertRefused(InvalidArgumentException::class, static fn () => XmlHelper::xpath($xml, '//b'));
            $this->assertRefused(InvalidArgumentException::class, static fn () => XmlHelper::xpathNodes($xml, '//b'));
            $this->assertRefused(\Exception::class, static fn () => XmlFile::getMetaData($file));
            $this->assertRefused(\Exception::class, static fn () => XmlFile::countRecords($file));
        } finally {
            unlink($file);
            unlink($xsd);
        }
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function reasons(): iterable {
        $entity = '<!DOCTYPE a [<!-- ]> --><!ELEMENT a (#PCDATA)><!ENTITY e "]>">]>';
        yield 'viele Entities' => [self::amplifier(), true, 'Entity-Deklarationen in der DOCTYPE'];
        yield 'viele Entities in UTF-16' => [self::utf16(self::amplifier()), true, 'Entity-Deklarationen in der DOCTYPE'];
        yield 'Entities, danach kaputt' => ["<?xml version=\"1.0\"?>\n<!-- a -->$entity<a>&e;", true, 'Entity-Deklarationen in der DOCTYPE'];
        yield 'Entities, danach kaputt, in UTF-16' => [self::utf16("<?xml version=\"1.0\"?>$entity<a>&e;"), false, 'Entity-Deklarationen in der DOCTYPE'];
        yield 'DOCTYPE, danach kaputt' => ['<!DOCTYPE a><a>', false, 'mit DOCTYPE'];
        yield 'erlaubte DOCTYPE, danach kaputt' => ['<!DOCTYPE a [<!ELEMENT a ANY>]><a>', true, 'Ungültiges XML-Dokument: '];
        yield 'DOCTYPE nur im Kommentar' => ['<!-- <!DOCTYPE a [<!ENTITY e "x">]> --><a>', false, 'Ungültiges XML-Dokument: '];
        yield 'DOCTYPE hinter dem Anfang' => ['<a><!DOCTYPE a [<!ENTITY e "x">]>', false, 'Ungültiges XML-Dokument: '];
    }

    /** Der Grund hängt nicht davon ab, ob libxml2 schon beim Laden abbricht. */
    #[DataProvider('reasons')]
    public function test_the_reason_names_the_doctype(string $xml, bool $allowDoctype, string $reason): void {
        try {
            XmlHelper::loadUntrusted(new DOMDocument, $xml, 0, $allowDoctype);
            $this->fail('nicht abgelehnt');
        } catch (MalformedDocumentException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
            $this->assertStringNotContainsString('xxxx', $e->getMessage());
        }
    }

    public function test_the_search_for_a_doctype_costs_linear_time(): void {
        foreach (['<!--', '<?a ', '<!DOCTYPE a [<!--', '<!DOCTYPE a [<?', '<!DOCTYPE a "', "<!DOCTYPE a ['"] as $start) {
            self::assertLinearTime(100_000, static fn (int $n): string => str_repeat($start, $n), static fn (string $xml): bool => XmlHelper::hasDoctype($xml, true));
        }
    }

    public function test_doctype_without_entities_stays_readable(): void {
        $documents = [
            '<?xml version="1.0"?><!DOCTYPE a PUBLIC "-//Beispiel//DTD A//DE" "http://dtd.example/a.dtd"><a><b>1</b></a>',
            '<?xml version="1.0"?><!DOCTYPE a [<!ELEMENT a (b)><!ELEMENT b (#PCDATA)>]><a><b>1</b></a>',
        ];
        foreach ([...$documents, ...array_map(self::utf16(...), $documents)] as $xml) {
            $this->assertSame('1', (string) (XmlHelper::safeLoadString($xml) ?: null)?->b);
            $this->assertTrue(XmlHelper::isValid($xml));
            $this->assertSame(['1'], XmlHelper::xpath($xml, '//b'));
            $this->assertSame('a', ExtendedDOMDocumentParser::fromString($xml)->documentElement?->nodeName);
            $this->assertSame('a', Document::fromString($xml)->getRootElement()->getName());

            // Ohne $allowDoctype gilt die strenge Vorgabe für Formate, die keine DOCTYPE kennen.
            $this->assertRefused(MalformedDocumentException::class, static fn () => XmlHelper::loadUntrusted(new DOMDocument, $xml));
            $this->assertNull(XmlHelper::safeLoadDom($xml));
        }
    }

    public function test_doctype_as_text_is_no_doctype(): void {
        $document = new DOMDocument;
        $this->assertSame([], XmlHelper::loadUntrusted($document, '<a><![CDATA[<!DOCTYPE html><!ENTITY e "x">]]></a>'));
        $this->assertSame('<!DOCTYPE html><!ENTITY e "x">', $document->documentElement?->textContent);
    }

    /** Mit PARSEHUGE bremst libxml verschachtelte Entities im Attribut nicht mehr. */
    public function test_parsehuge_does_not_lift_the_entity_guard(): void {
        $entities = '<!ENTITY e0 "xxxxxxxxxx">';
        for ($level = 1; $level <= 9; $level++) {
            $entities .= "<!ENTITY e$level \"" . str_repeat('&e' . ($level - 1) . ';', 10) . '">';
        }
        $bomb = "<?xml version=\"1.0\"?><!DOCTYPE a [$entities]><a b=\"&e9;\"/>";

        $start = self::cpuSeconds();
        foreach ([$bomb, self::utf16($bomb), '<!-- -->' . substr($bomb, 21)] as $xml) {
            $this->assertFalse(XmlHelper::safeLoadString($xml, LIBXML_PARSEHUGE));
        }
        $this->assertLessThan(5.0, self::cpuSeconds() - $start);

        // Ohne DOCTYPE wirkt das Flag: mehr als 256 Ebenen.
        $deep = '<?xml version="1.0" encoding="UTF-8"?>' . str_repeat('<a>', 1_000) . str_repeat('</a>', 1_000);
        $this->assertFalse(XmlHelper::safeLoadString($deep));
        $this->assertTrue(XmlHelper::safeLoadString($deep, LIBXML_PARSEHUGE) !== false);
    }

    public function test_flags_and_properties_cannot_resolve_entities(): void {
        $document = new DOMDocument;
        $document->substituteEntities = true;
        $document->resolveExternals = true;
        $document->validateOnParse = true;

        $this->assertSame([], XmlHelper::loadUntrusted($document, '<!DOCTYPE a [<!ATTLIST a b CDATA "vorgabe">]><a/>', LIBXML_DTDATTR | LIBXML_NOENT, true));
        $this->assertStringNotContainsString('<a b=', (string) $document->saveXML($document->documentElement));
    }

    public function test_libxml_state_of_the_caller_is_kept(): void {
        foreach ([false, true] as $internal) {
            $previous = libxml_use_internal_errors($internal);
            try {
                foreach (['<a/>', '<a>'] as $xml) {
                    XmlHelper::isValid($xml);
                    XmlHelper::safeLoadString($xml);
                    ExtendedDOMDocumentParser::isWellFormed($xml);
                    foreach ([ExtendedDOMDocumentParser::fromString(...), Document::fromString(...), static fn (string $xml) => new class($xml) extends XmlParserAbstract {}] as $reader) {
                        try {
                            $reader($xml);
                        } catch (RuntimeException|InvalidArgumentException) {
                        }
                    }
                }
                $this->assertSame([], libxml_get_errors());
            } finally {
                $kept = libxml_use_internal_errors($previous);
            }
            $this->assertSame($internal, $kept);
        }
    }

    public function test_harmless_messages_are_returned(): void {
        $messages = XmlHelper::loadUntrusted(new DOMDocument, '<x:a/>');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Zeile 1', $messages[0]);

        foreach (['', "  \n", '<a>', 'kein XML'] as $invalid) {
            $this->assertRefused(MalformedDocumentException::class, static fn () => XmlHelper::loadUntrusted(new DOMDocument, $invalid));
            $this->assertFalse(XmlHelper::isValid($invalid));
            $this->assertFalse(XmlHelper::safeLoadString($invalid));
        }
    }

    /**
     * @param class-string<Throwable> $expected
     */
    private function assertRefused(string $expected, Closure $reader): void {
        $thrown = null;
        try {
            $reader();
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf($expected, $thrown);
        $this->assertStringNotContainsString('xxxx', $thrown->getMessage());
    }

    private static function tempFile(string $content): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'xml');
        file_put_contents($file, $content);

        return $file;
    }
}
