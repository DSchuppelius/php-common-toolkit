<?php
/*
 * Created on   : Wed Dec 23 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AddressHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\AddressHelper;
use Tests\Contracts\BaseTestCase;

/** Anschriften im Text; alle Namen und Anschriften sind erfunden. */
class AddressHelperTest extends BaseTestCase {
    /** Rechnungswörter, die eine Anwendung als „kein Ort“ mitgibt. */
    private const INVOICE_WORDS = ['Stk', 'Stück', 'Std', 'Stunde', 'Stunden', 'Euro', 'EUR', 'Tag', 'Tage', 'Tagen', 'Monat', 'Monate', 'Monaten', 'Lizenzen', 'Pauschal', 'Positionen', 'Seite', 'Seiten', 'Kunden', 'Artikel'];

    private const RECIPIENT = "Musterfirma GmbH\nHauptstraße 1\n10115 Berlin";

    public function test_sender_line_and_recipient_block(): void {
        $text = "Beispiel Bürotechnik GmbH · Lindenweg 4 · 34117 Kassel\n\n" . self::RECIPIENT . "\n\nRechnung\n1 2 Stk. Toner schwarz 50,00 100,00\nGesamtbetrag 476,00 EUR";

        $this->assertSame([
            ['name' => 'Beispiel Bürotechnik GmbH', 'street' => 'Lindenweg 4', 'zip' => '34117', 'city' => 'Kassel', 'country' => null, 'inline' => true],
            ['name' => 'Musterfirma GmbH', 'street' => 'Hauptstraße 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => null, 'inline' => false],
        ], AddressHelper::extractBlocks($text, self::INVOICE_WORDS));
    }

    public function test_lines_as_array(): void {
        $this->assertSame(
            [['name' => 'Musterfirma GmbH', 'street' => 'Hauptstraße 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => null, 'inline' => false]],
            AddressHelper::extractBlocks(explode("\n", self::RECIPIENT))
        );
    }

    public function test_country_prefix_and_country_line(): void {
        $austria = AddressHelper::extractBlocks('Beispiel Software GmbH · Ringstraße 5 · A-1010 Wien');
        $this->assertSame(['1010', 'Wien', 'AT', 'Ringstraße 5'], [$austria[0]['zip'], $austria[0]['city'], $austria[0]['country'], $austria[0]['street']]);

        $netherlands = AddressHelper::extractBlocks("Beispiel Werkzeug B.V. · Kerkstraat 8 · 1012 Amsterdam\nNiederlande");
        $this->assertSame(['1012', 'Amsterdam', 'NL'], [$netherlands[0]['zip'], $netherlands[0]['city'], $netherlands[0]['country']]);

        $withLetters = AddressHelper::extractBlocks("Beispiel B.V.\nKerkstraat 8\n1012 AB Amsterdam\nNiederlande");
        $this->assertSame(['1012 AB', 'Amsterdam', 'NL', 'Beispiel B.V.'], [$withLetters[0]['zip'], $withLetters[0]['city'], $withLetters[0]['country'], $withLetters[0]['name']]);

        $germany = AddressHelper::extractBlocks("Max Mustermann\nNebenweg 8\n10115 Berlin\nDeutschland");
        $this->assertSame('DE', $germany[0]['country']);

        $afterCity = AddressHelper::extractBlocks('Beispiel AG · Seestrasse 3 · 8000 Zürich · Schweiz');
        $this->assertSame(['8000', 'CH'], [$afterCity[0]['zip'], $afterCity[0]['country']]);
    }

    public function test_postal_code_must_fit_the_country(): void {
        // Vierstellig ohne Hinweis aufs Ausland ist keine PLZ, fünfstellig in Österreich auch nicht
        $this->assertSame([], AddressHelper::extractBlocks("Muster GmbH\nHauptstraße 1\n1010 Wien"));
        $this->assertSame([], AddressHelper::extractBlocks("Muster GmbH\nHauptstraße 1\n10115 Wien\nÖsterreich"));
        $poland = AddressHelper::extractBlocks("Beispiel Sp. z o.o.\nul. Długa 5\nPL-00-950 Warszawa");
        $this->assertSame(['00-950', 'Warszawa', 'PL'], [$poland[0]['zip'], $poland[0]['city'], $poland[0]['country']]);
    }

    public function test_invoice_words_are_no_city(): void {
        $text = "12345 Stück Schrauben\n2026 Musterstadt\n10000 Euro Vorschuss";

        $this->assertSame([], AddressHelper::extractBlocks($text, self::INVOICE_WORDS));
        $this->assertCount(2, AddressHelper::extractBlocks($text), 'ohne Wortliste gelten sie als Ort');
    }

    public function test_salutation_and_attention_lines_are_no_name(): void {
        $attention = AddressHelper::extractBlocks("Muster GmbH\nz. Hd. Herrn Müller\nHauptstraße 1\n10115 Berlin");
        $this->assertSame('Muster GmbH', $attention[0]['name']);

        $salutation = AddressHelper::extractBlocks("Max Mustermann\nHerrn Dr.\nNebenweg 8\n10115 Berlin");
        $this->assertSame('Max Mustermann', $salutation[0]['name']);

        $person = AddressHelper::extractBlocks("Herrn\nMax Mustermann\nNebenweg 8\n10115 Berlin");
        $this->assertSame('Max Mustermann', $person[0]['name']);

        $label = AddressHelper::extractBlocks("Rechnungsempfänger:\nHauptstraße 1\n10115 Berlin");
        $this->assertNull($label[0]['name']);
    }

    public function test_street_on_the_postal_line(): void {
        $blocks = AddressHelper::extractBlocks("Muster GmbH\nHauptstraße 1, 10115 Berlin");

        $this->assertSame(['Muster GmbH', 'Hauptstraße 1', false], [$blocks[0]['name'], $blocks[0]['street'], $blocks[0]['inline']]);
    }

    public function test_street_word_must_end_the_word(): void {
        $blocks = AddressHelper::extractBlocks("Ahorn Holding\nWegener Bau GmbH\n10115 Berlin");

        $this->assertSame(['Wegener Bau GmbH', null], [$blocks[0]['name'], $blocks[0]['street']]);
    }

    public function test_duplicates_and_columns(): void {
        $text = "Musterfirma GmbH                 Rechnungsdatum: 15.12.2026\nHauptstraße 1                    Kunde: 4711\n10115 Berlin                     Seite 1\n\nMusterfirma GmbH\nHauptstraße 1\n10115 Berlin";

        $this->assertSame(
            [['name' => 'Musterfirma GmbH', 'street' => 'Hauptstraße 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => null, 'inline' => false]],
            AddressHelper::extractBlocks($text, self::INVOICE_WORDS)
        );
    }

    public function test_empty_and_broken_input(): void {
        $this->assertSame([], AddressHelper::extractBlocks(''));
        $this->assertSame([], AddressHelper::extractBlocks([]));
        $this->assertSame('10115', AddressHelper::extractBlocks("Ung\xFCltig GmbH\nHauptstraße 1\n10115 Berlin")[0]['zip']);
    }
}
