<?php
/*
 * Created on   : Sat Dec 28 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EmailHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests\Helper;

use CommonToolkit\Helper\Data\EmailHelper;
use Tests\Contracts\BaseTestCase;

class EmailHelperTest extends BaseTestCase {
    // ========================================
    // Format-Tests
    // ========================================

    public function test_is_email_with_valid_formats(): void {
        $this->assertTrue(EmailHelper::isEmail('user@example.com'));
        $this->assertTrue(EmailHelper::isEmail('user.name@example.com'));
        $this->assertTrue(EmailHelper::isEmail('user+tag@example.com'));
        $this->assertTrue(EmailHelper::isEmail('user@subdomain.example.com'));
        $this->assertTrue(EmailHelper::isEmail('USER@EXAMPLE.COM'));
    }

    public function test_is_email_with_invalid_formats(): void {
        $this->assertFalse(EmailHelper::isEmail(null));
        $this->assertFalse(EmailHelper::isEmail(''));
        $this->assertFalse(EmailHelper::isEmail('user'));
        $this->assertFalse(EmailHelper::isEmail('@example.com'));
        $this->assertFalse(EmailHelper::isEmail('user@'));
        $this->assertFalse(EmailHelper::isEmail('user@.com'));
    }

    // ========================================
    // Validierungs-Tests
    // ========================================

    public function test_validate_email_with_valid_addresses(): void {
        $this->assertTrue(EmailHelper::validateEmail('user@example.com'));
        $this->assertTrue(EmailHelper::validateEmail('test.user@example.org'));
    }

    public function test_validate_email_with_invalid_addresses(): void {
        $this->assertFalse(EmailHelper::validateEmail('.user@example.com')); // Beginnt mit Punkt
        $this->assertFalse(EmailHelper::validateEmail('user.@example.com')); // Endet mit Punkt
        $this->assertFalse(EmailHelper::validateEmail('user..name@example.com')); // Doppelte Punkte
    }

    // ========================================
    // Normalisierungs-Tests
    // ========================================

    public function test_normalize(): void {
        $this->assertEquals('user@example.com', EmailHelper::normalize('USER@EXAMPLE.COM'));
        $this->assertEquals('user@example.com', EmailHelper::normalize('  user@example.com  '));
    }

    public function test_normalize_lowercases_unicode_local_part(): void {
        $this->assertSame('äöü@example.com', EmailHelper::normalize('ÄÖÜ@Example.COM'));
        $this->assertSame('jürgen.müller@bücher.de', EmailHelper::normalize(' Jürgen.Müller@BÜCHER.de '));
        $this->assertSame('jürgenmüller@bücher.de', EmailHelper::normalize('Jürgen.Müller@Bücher.DE', true));
        $this->assertSame('', EmailHelper::normalize('   '));
    }

    public function test_normalize_keeps_invalid_utf8_bytes(): void {
        // Ungültiges UTF-8 (Latin-1-"Ä") nicht durch "?" ersetzen, nur ASCII kleinschreiben.
        $this->assertSame("\xC4bc@example.com", EmailHelper::normalize("\xC4BC@Example.com"));
    }

    public function test_normalize_with_dot_removal(): void {
        $this->assertEquals('username@gmail.com', EmailHelper::normalize('user.name@gmail.com', true));
    }

    // ========================================
    // Extraktions-Tests
    // ========================================

    public function test_extract_local_part(): void {
        $this->assertEquals('user', EmailHelper::extractLocalPart('user@example.com'));
        $this->assertEquals('user.name', EmailHelper::extractLocalPart('user.name@example.com'));
    }

    public function test_extract_local_part_with_invalid(): void {
        $this->assertNull(EmailHelper::extractLocalPart('invalid'));
    }

    public function test_extract_domain(): void {
        $this->assertEquals('example.com', EmailHelper::extractDomain('user@example.com'));
        $this->assertEquals('sub.example.com', EmailHelper::extractDomain('user@sub.example.com'));
    }

    public function test_extract_domain_with_invalid(): void {
        $this->assertNull(EmailHelper::extractDomain('invalid'));
    }

    // ========================================
    // Wegwerf-E-Mail Tests
    // ========================================

    public function test_is_disposable_email(): void {
        $this->assertTrue(EmailHelper::isDisposableEmail('test@mailinator.com'));
        $this->assertTrue(EmailHelper::isDisposableEmail('test@tempmail.com'));
        $this->assertFalse(EmailHelper::isDisposableEmail('test@gmail.com'));
        $this->assertFalse(EmailHelper::isDisposableEmail('test@example.com'));
    }

    // ========================================
    // Kostenlose Provider Tests
    // ========================================

    public function test_is_free_email_provider(): void {
        $this->assertTrue(EmailHelper::isFreeEmailProvider('test@gmail.com'));
        $this->assertTrue(EmailHelper::isFreeEmailProvider('test@web.de'));
        $this->assertTrue(EmailHelper::isFreeEmailProvider('test@gmx.de'));
        $this->assertTrue(EmailHelper::isFreeEmailProvider('test@t-online.de'));
        $this->assertFalse(EmailHelper::isFreeEmailProvider('test@company.com'));
    }

    // ========================================
    // Maskierungs-Tests
    // ========================================

    public function test_mask(): void {
        $this->assertEquals('jo*****th@example.com', EmailHelper::mask('johnsmith@example.com', 2));
        $this->assertEquals('joh***ith@example.com', EmailHelper::mask('johnsmith@example.com', 3));
    }

    public function test_mask_with_short_local_part(): void {
        // Bei kurzen lokalen Teilen wird nur der erste Buchstabe gezeigt
        $this->assertEquals('u***@example.com', EmailHelper::mask('user@example.com', 2));
        $this->assertEquals('a**@example.com', EmailHelper::mask('abc@example.com', 2));
    }

    // ========================================
    // Mailto-Link Tests
    // ========================================

    public function test_create_mailto_link(): void {
        $this->assertEquals('mailto:user%40example.com', EmailHelper::createMailtoLink('user@example.com'));
    }

    public function test_create_mailto_link_with_subject(): void {
        $link = EmailHelper::createMailtoLink('user@example.com', 'Hello World');
        $this->assertStringContainsString('subject=Hello%20World', $link);
    }

    public function test_create_mailto_link_with_body(): void {
        $link = EmailHelper::createMailtoLink('user@example.com', null, 'Test message');
        $this->assertStringContainsString('body=Test%20message', $link);
    }

    public function test_create_mailto_link_with_invalid_email(): void {
        $this->assertEquals('', EmailHelper::createMailtoLink('invalid'));
    }

    // ========================================
    // Vergleichs-Tests
    // ========================================

    public function test_equals(): void {
        $this->assertTrue(EmailHelper::equals('user@example.com', 'USER@EXAMPLE.COM'));
        $this->assertTrue(EmailHelper::equals('user@example.com', 'user@example.com'));
        $this->assertFalse(EmailHelper::equals('user1@example.com', 'user2@example.com'));
    }

    public function test_equals_with_gmail_normalization(): void {
        $this->assertTrue(EmailHelper::equals('user.name@gmail.com', 'username@gmail.com', true));
        $this->assertTrue(EmailHelper::equals('u.s.e.r@gmail.com', 'user@gmail.com', true));
    }

    // ========================================
    // Gmail-Tests
    // ========================================

    public function test_is_gmail_address(): void {
        $this->assertTrue(EmailHelper::isGmailAddress('user@gmail.com'));
        $this->assertTrue(EmailHelper::isGmailAddress('user@googlemail.com'));
        $this->assertFalse(EmailHelper::isGmailAddress('user@yahoo.com'));
        $this->assertFalse(EmailHelper::isGmailAddress('user@example.com'));
    }

    public function test_normalize_removes_subaddress_on_request(): void {
        $this->assertSame('name+zusatz@example.com', EmailHelper::normalize('Name+Zusatz@Example.com'));
        $this->assertSame('name@example.com', EmailHelper::normalize('Name+Zusatz@Example.com', removeSubaddress: true));
        $this->assertSame('name@example.com', EmailHelper::normalize('name+a+b@example.com', removeSubaddress: true));
        $this->assertSame('vorname@gmail.com', EmailHelper::normalize('Vor.Name+shop@gmail.com', true, true));
        $this->assertSame('+nur@example.com', EmailHelper::normalize('+nur@example.com', removeSubaddress: true));
        $this->assertSame('kein-at', EmailHelper::normalize('kein-at', removeSubaddress: true));
    }

    public function test_free_provider_list_covers_country_and_alias_domains(): void {
        foreach (['gmx.com', 'posteo.net', 'magenta.de', 'aol.de', 'tuta.com', 'pm.me', 'yahoo.fr', 'outlook.at', 'hotmail.co.uk', 'online.de', 'zoho.com', 'zohomail.com'] as $domain) {
            $this->assertTrue(EmailHelper::isFreeEmailProvider('person@' . $domain), $domain);
        }
        $this->assertTrue(EmailHelper::isFreeEmailProvider('person@GMX.COM'));
        $this->assertFalse(EmailHelper::isFreeEmailProvider('person@beispiel-gmbh.de'));
    }

    // ========================================
    // Umlaut-Domains
    // ========================================

    public function test_international_domains_are_valid(): void {
        foreach (['info@müller-elektro.example', 'Info@MÜLLER.example', 'info@xn--mller-kva.example', 'info@пример.рф'] as $email) {
            $this->assertTrue(EmailHelper::isEmail($email), $email);
            $this->assertTrue(EmailHelper::validateEmail($email), $email);
        }
        $this->assertSame('müller.example', EmailHelper::extractDomain('info@müller.example'));
    }

    public function test_domains_that_only_look_international_are_rejected(): void {
        $emails = [
            'vollbreite Zeichen' => 'info@ｅxample.com',
            'unsichtbares Zeichen' => "info@exa\u{200B}mple.com",
            'weiches Trennzeichen' => "info@exa\u{00AD}mple.com",
            'Ideografischer Punkt' => 'info@example。com',
            'Leerzeichen' => 'info@mü ller.de',
            'Zeilenumbruch' => "info@müller.de\n",
            'ungültiges UTF-8' => "info@m\xFCller.de",
            'Bindestrich am Rand' => 'info@-müller.de',
            'Umlaut vor dem @' => 'jürgen@example.com',
        ];
        foreach ($emails as $name => $email) {
            $this->assertFalse(EmailHelper::isEmail($email), $name);
            $this->assertFalse(EmailHelper::validateEmail($email), $name);
        }
    }

    public function test_mask_without_visible_characters(): void {
        $this->assertSame('*****@example.com', EmailHelper::mask('abcde@example.com', 0));
        $this->assertSame('*****@example.com', EmailHelper::mask('abcde@example.com', -1));
    }
}
