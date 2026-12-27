<?php
/*
 * Created on   : Wed Oct 21 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlHelperDomTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\XmlHelper;
use Tests\Contracts\BaseTestCase;

class XmlHelperDomTest extends BaseTestCase {
    public function test_safe_load_dom_reads_plain_xml(): void {
        $doc = XmlHelper::safeLoadDom('<w:document xmlns:w="urn:w"><w:p>Hallo</w:p><w:p>Welt</w:p></w:document>');
        $this->assertNotNull($doc);
        $this->assertSame('HalloWelt', $doc->documentElement?->textContent);
    }

    public function test_safe_load_dom_rejects_dtds_and_broken_xml_without_warnings(): void {
        $this->assertNull(XmlHelper::safeLoadDom('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'));
        $this->assertNull(XmlHelper::safeLoadDom('<!doctype html><html></html>'));
        $this->assertNull(XmlHelper::safeLoadDom('<x><y></x>'));
        $this->assertNull(XmlHelper::safeLoadDom(''));
        $this->assertSame([], libxml_get_errors(), 'Fehler bleiben nicht im libxml-Puffer stehen.');
    }

    public function test_safe_load_into_fills_a_given_document_subclass(): void {
        $doc = new class extends \DOMDocument {};
        $this->assertTrue(XmlHelper::safeLoadInto($doc, '<ebics><ok>1</ok></ebics>'));
        $this->assertSame('ebics', $doc->documentElement?->nodeName);

        $this->assertFalse(XmlHelper::safeLoadInto(new \DOMDocument, '<!DOCTYPE x [<!ENTITY e "x">]><x>&e;</x>'));
        $this->assertFalse(XmlHelper::safeLoadInto(new \DOMDocument, '<x>'));
        $this->assertSame([], libxml_get_errors());
    }

    public function test_dtd_in_utf16_is_rejected_after_parsing(): void {
        $utf16 = static fn (string $xml): string => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');

        $this->assertNull(XmlHelper::safeLoadDom($utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY e "Expandiert">]><x>&e;</x>')));
        $this->assertNull(XmlHelper::safeLoadDom($utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x><x>1</x>')));
        $this->assertSame('1', XmlHelper::safeLoadDom($utf16('<?xml version="1.0" encoding="UTF-16"?><x>1</x>'))?->documentElement?->textContent);
    }

    public function test_escape_produces_xml_entities_only(): void {
        $this->assertSame('a &amp; b &lt;c&gt; &quot;d&quot; &apos;e&apos; ä', XmlHelper::escape('a & b <c> "d" \'e\' ä'));
    }

    public function test_xml_to_array_keeps_text_and_elements_of_mixed_content(): void {
        $this->assertSame(['_value' => 'Vor nach', 'b' => 'fett'], XmlHelper::xmlToArray('<p>Vor <b>fett</b> nach</p>'));
        $this->assertSame(['p' => ['@id' => '1', '_value' => 'nach', 'b' => 'fett']], XmlHelper::xmlToArray('<x><p id="1"><b>fett</b> nach</p></x>'));
    }

    public function test_xml_to_array_reads_text_of_the_root_and_cdata(): void {
        $this->assertSame(['_value' => 'abc'], XmlHelper::xmlToArray('<p>abc</p>'));
        $this->assertSame(['_value' => 'a<b>c'], XmlHelper::xmlToArray('<p>a<![CDATA[<b>]]>c</p>'));
        $this->assertSame([], XmlHelper::xmlToArray('<p/>'));
        $this->assertSame(['a' => ['1', '2'], 'b' => ['@c' => 'x', '_value' => '3']], XmlHelper::xmlToArray("<r>\n <a>1</a>\n <a>2</a>\n <b c=\"x\">3</b>\n</r>"));
    }
}
