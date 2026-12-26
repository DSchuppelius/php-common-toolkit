<?php

namespace Tests\Helper;

use CommonToolkit\Helper\Data\CryptoHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class CryptoHelperTest extends BaseTestCase {
    private string $testData = 'This is a test message for encryption';
    private string $testKey;
    private string $testSalt;

    protected function setUp(): void {
        parent::setUp();
        $this->testKey = CryptoHelper::generateKey(32, false);
        $this->testSalt = random_bytes(32);
    }

    public function test_generate_key(): void {
        $key = CryptoHelper::generateKey();

        $this->assertEquals(32, strlen($key)); // Default 32 bytes binary

        $base64Key = CryptoHelper::generateKey(32, true);
        $this->assertGreaterThan(40, strlen($base64Key)); // Base64 encoded is longer

        $shortKey = CryptoHelper::generateKey(16);
        $this->assertEquals(16, strlen($shortKey));
    }

    public function test_generate_key_invalid_length(): void {
        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::generateKey(15); // Too short

        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::generateKey(300); // Too long
    }

    public function test_encrypt_decrypt(): void {
        $encrypted = CryptoHelper::encrypt($this->testData, $this->testKey);

        $this->assertArrayHasKey('ciphertext', $encrypted);
        $this->assertArrayHasKey('iv', $encrypted);
        $this->assertArrayHasKey('tag', $encrypted);
        $this->assertArrayHasKey('algorithm', $encrypted);
        $this->assertEquals('aes-256-gcm', $encrypted['algorithm']);
        $this->assertNotEmpty($encrypted['ciphertext']);
        $this->assertNotEmpty($encrypted['iv']);
        $this->assertNotEmpty($encrypted['tag']);

        $decrypted = CryptoHelper::decrypt($encrypted, $this->testKey);
        $this->assertEquals($this->testData, $decrypted);
    }

    public function test_encrypt_empty_data(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Plaintext darf nicht leer sein');

        CryptoHelper::encrypt('', $this->testKey);
    }

    public function test_encrypt_invalid_cipher(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Nicht unterstützter Verschlüsselungsalgorithmus');

        CryptoHelper::encrypt($this->testData, $this->testKey, 'invalid-cipher');
    }

    public function test_encrypt_invalid_key_length(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key muss 32 Bytes lang sein');

        $shortKey = 'too_short_key';
        CryptoHelper::encrypt($this->testData, $shortKey);
    }

    public function test_decrypt_missing_key(): void {
        $encryptedData = [
            'ciphertext' => 'some_data',
            'iv' => 'some_iv',
            // Missing 'algorithm' key
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Fehlender Key in verschlüsselten Daten: algorithm');

        CryptoHelper::decrypt($encryptedData, $this->testKey);
    }

    public function test_decrypt_invalid_base64(): void {
        $encryptedData = [
            'ciphertext' => 'invalid_base64!@#',
            'iv' => 'valid_base64',
            'tag' => 'valid_base64',
            'algorithm' => 'aes-256-gcm',
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ungültige Base64-Kodierung');

        CryptoHelper::decrypt($encryptedData, $this->testKey);
    }

    public function test_encrypt_decrypt_with_cbc(): void {
        $encrypted = CryptoHelper::encrypt($this->testData, $this->testKey, 'aes-256-cbc');

        $this->assertEquals('aes-256-cbc', $encrypted['algorithm']);
        // CBC is now authenticated via Encrypt-then-MAC, so a tag is present.
        $this->assertNotEmpty($encrypted['tag']);

        $decrypted = CryptoHelper::decrypt($encrypted, $this->testKey);
        $this->assertEquals($this->testData, $decrypted);
    }

    public function test_cbc_rejects_tampered_ciphertext(): void {
        $encrypted = CryptoHelper::encrypt($this->testData, $this->testKey, 'aes-256-cbc');

        // Flip a byte in the ciphertext — Encrypt-then-MAC must reject it
        // instead of running the CBC decrypt (padding-oracle surface).
        $raw = base64_decode($encrypted['ciphertext'], true);
        if ($raw === false) {
            self::fail('ciphertext ist kein gültiges Base64');
        }
        $raw[0] = $raw[0] ^ "\x01";
        $encrypted['ciphertext'] = base64_encode($raw);

        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::decrypt($encrypted, $this->testKey);
    }

    /**
     * Mit einer früheren Fassung erzeugte Chiffrate: Gespeicherte Daten müssen lesbar bleiben.
     *
     * @return array<string, array{string, int, string, string, string}>
     */
    public static function storedCiphertexts(): array {
        return [
            'aes-256-gcm' => ['aes-256-gcm', 32, 'J9OhisUkCiWVnqDj9edwG3RdQubJAZK70YL5yR3J8XPQ+rnCZF/5', 'ZKYWqgn/TJWTXZHN', '06l3pIsjUiXfvJyHonUtoA=='],
            'aes-192-gcm' => ['aes-192-gcm', 24, '2iI9nOEQzYiptlPhpTVrdZ0i9C13DYGps72fjsvt5huqjtUlKYjK', 'qQ3yWswhTuFlgTG/', 'GjZD0O/0WCHAN825S3Qozg=='],
            'aes-128-gcm' => ['aes-128-gcm', 16, 'ISWnz816IN/H+OLZHDeJK00PaVa0uY1+HkPhyH94fGkIxNvaOlfO', 'awnHNXCxnSCFZnJc', 'g4PA33TTZh0BlW1kO4+Tpg=='],
            'aes-256-cbc' => ['aes-256-cbc', 32, 'GCKCDxAUMCHV7+8r3hRacwjIzLbke3Tr0XGwGNIyiaYaHwvCAjght0RWyv8xgcYW', 'fS9S3J6XgeExX1v4MnNurQ==', '0wweYOoZWuzRVPi4x0odb4ujJNMRqiIgELPuJalL+NM='],
        ];
    }

    #[DataProvider('storedCiphertexts')]
    public function test_stored_ciphertexts_stay_readable(string $algorithm, int $keyLength, string $ciphertext, string $iv, string $tag): void {
        $key = substr('fester-Testschluessel-0123456789abcdef', 0, $keyLength);

        $this->assertSame(
            'Altbestand: Grüße, 100,00 EUR|Zeile 2',
            CryptoHelper::decrypt(['ciphertext' => $ciphertext, 'iv' => $iv, 'tag' => $tag, 'algorithm' => $algorithm], $key),
        );
    }

    /**
     * Endet der erste Block auf das Trennzeichen der MAC-Eingabe, ließe er sich in das
     * IV-Feld verschieben: gleiche Prüfsumme, aber ein vorn gekürzter Klartext.
     */
    public function test_cbc_rejects_ciphertext_moved_into_the_iv(): void {
        do {
            $encrypted = CryptoHelper::encrypt('Empfänger A;Betrag 100,00;Verwendungszweck', $this->testKey, 'aes-256-cbc');
            $ciphertext = (string) base64_decode($encrypted['ciphertext'], true);
        } while ($ciphertext[15] !== '|');

        $forged = $encrypted;
        $forged['iv'] = base64_encode(base64_decode($encrypted['iv'], true) . '|' . substr($ciphertext, 0, 15));
        $forged['ciphertext'] = base64_encode(substr($ciphertext, 16));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('IV');
        CryptoHelper::decrypt($forged, $this->testKey);
    }

    /** "0" ist ein Wert, kein fehlender Text. */
    public function test_zero_is_not_empty(): void {
        $this->assertSame('0', CryptoHelper::decrypt(CryptoHelper::encrypt('0', $this->testKey), $this->testKey));
        $this->assertTrue(CryptoHelper::verifyHash('0', CryptoHelper::secureHash('0')));
        $this->assertTrue(CryptoHelper::verifyHash('Daten', CryptoHelper::secureHash('Daten', '0')));
        $this->assertSame(CryptoHelper::secureHash('Daten', '0'), CryptoHelper::secureHash('Daten', '0'));
        $this->assertSame(base64_encode(hash_hmac('sha256', '0', '0', true)), CryptoHelper::createHmac('0', '0'));

        $pair = CryptoHelper::generateRsaKeyPair();
        $this->assertSame('0', CryptoHelper::rsaDecrypt(CryptoHelper::rsaEncrypt('0', $pair['public_key']), $pair['private_key']));
        $this->assertTrue(CryptoHelper::rsaVerify('0', CryptoHelper::rsaSign('0', $pair['private_key']), $pair['public_key']));
    }

    public function test_empty_values_are_still_refused(): void {
        $attempts = [
            fn () => CryptoHelper::encrypt('', $this->testKey),
            static fn () => CryptoHelper::secureHash(''),
            static fn () => CryptoHelper::createHmac('', 'k'),
            static fn () => CryptoHelper::createHmac('d', ''),
            static fn () => CryptoHelper::rsaEncrypt('', 'k'),
            static fn () => CryptoHelper::rsaSign('', 'k'),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('InvalidArgumentException erwartet.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('leer', $e->getMessage());
            }
        }
    }

    public function test_gcm_rejects_downgrade_to_cbc(): void {
        $encrypted = CryptoHelper::encrypt($this->testData, $this->testKey, 'aes-256-gcm');

        // Attacker flips the stored algorithm to the non-AEAD path; the MAC
        // check (and IV/tag mismatch) must reject it rather than decrypt.
        $encrypted['algorithm'] = 'aes-256-cbc';

        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::decrypt($encrypted, $this->testKey);
    }

    public function test_gcm_rejects_truncated_tag(): void {
        $encrypted = CryptoHelper::encrypt($this->testData, $this->testKey, 'aes-256-gcm');

        $tag = base64_decode($encrypted['tag'], true);
        if ($tag === false) {
            self::fail('tag ist kein gültiges Base64');
        }
        $encrypted['tag'] = base64_encode(substr($tag, 0, 4)); // truncate 16 -> 4 bytes

        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::decrypt($encrypted, $this->testKey);
    }

    public function test_derive_key(): void {
        $password = 'test_password';
        $derivedKey = CryptoHelper::deriveKey($password, base64_encode($this->testSalt));

        $this->assertNotEmpty($derivedKey);
        $this->assertEquals(44, strlen($derivedKey)); // Base64 encoded 32 bytes

        // Same inputs should produce same key
        $derivedKey2 = CryptoHelper::deriveKey($password, base64_encode($this->testSalt));
        $this->assertEquals($derivedKey, $derivedKey2);

        // Different password should produce different key
        $derivedKey3 = CryptoHelper::deriveKey('different_password', base64_encode($this->testSalt));
        $this->assertNotEquals($derivedKey, $derivedKey3);
    }

    public function test_derive_key_invalid_parameters(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Password darf nicht leer sein');
        CryptoHelper::deriveKey('', base64_encode($this->testSalt));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Salt muss mindestens 16 Bytes lang sein');
        CryptoHelper::deriveKey('password', 'short_salt');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Mindestens 10000 Iterationen erforderlich');
        CryptoHelper::deriveKey('password', base64_encode($this->testSalt), 5000);
    }

    public function test_secure_hash_and_verify(): void {
        $hashData = CryptoHelper::secureHash($this->testData);

        $this->assertArrayHasKey('hash', $hashData);
        $this->assertArrayHasKey('salt', $hashData);
        $this->assertArrayHasKey('algorithm', $hashData);
        $this->assertEquals('sha256', $hashData['algorithm']);

        $this->assertTrue(CryptoHelper::verifyHash($this->testData, $hashData));
        $this->assertFalse(CryptoHelper::verifyHash('different_data', $hashData));

        // Test with custom salt
        $customSalt = base64_encode($this->testSalt);
        $hashData2 = CryptoHelper::secureHash($this->testData, $customSalt);
        $this->assertEquals($customSalt, $hashData2['salt']);
    }

    public function test_secure_hash_empty_data(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zu hashende Daten dürfen nicht leer sein');

        CryptoHelper::secureHash('');
    }

    public function test_secure_hash_invalid_algorithm(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Nicht unterstützter Hash-Algorithmus');

        CryptoHelper::secureHash($this->testData, '', 'md5');
    }

    public function test_verify_hash_missing_keys(): void {
        $invalidHashData = ['hash' => 'some_hash']; // Missing salt and algorithm

        $this->assertFalse(CryptoHelper::verifyHash($this->testData, $invalidHashData));
    }

    public function test_create_and_verify_hmac(): void {
        $key = 'secret_hmac_key';
        $hmac = CryptoHelper::createHmac($this->testData, $key);

        $this->assertNotEmpty($hmac);
        $this->assertGreaterThan(40, strlen($hmac)); // Base64 encoded SHA256

        $this->assertTrue(CryptoHelper::verifyHmac($this->testData, $hmac, $key));
        $this->assertFalse(CryptoHelper::verifyHmac('different_data', $hmac, $key));
        $this->assertFalse(CryptoHelper::verifyHmac($this->testData, $hmac, 'wrong_key'));
    }

    public function test_create_hmac_invalid_parameters(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zu signierende Daten dürfen nicht leer sein');
        CryptoHelper::createHmac('', 'key');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('HMAC-Schlüssel darf nicht leer sein');
        CryptoHelper::createHmac($this->testData, '');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Nicht unterstützter Hash-Algorithmus');
        CryptoHelper::createHmac($this->testData, 'key', 'md5');
    }

    public function test_generate_rsa_key_pair(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $this->assertArrayHasKey('private_key', $keyPair);
        $this->assertArrayHasKey('public_key', $keyPair);
        $this->assertStringContainsString('BEGIN PRIVATE KEY', $keyPair['private_key']);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $keyPair['public_key']);
    }

    public function test_generate_rsa_key_pair_invalid_size(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RSA-Schlüsselgröße muss 2048, 3072 oder 4096 Bits sein');

        CryptoHelper::generateRsaKeyPair(1024);
    }

    public function test_rsa_encrypt_decrypt(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);
        $shortData = 'Short message for RSA'; // RSA can't encrypt large data

        $encrypted = CryptoHelper::rsaEncrypt($shortData, $keyPair['public_key']);
        $this->assertNotEmpty($encrypted);

        $decrypted = CryptoHelper::rsaDecrypt($encrypted, $keyPair['private_key']);
        $this->assertEquals($shortData, $decrypted);
    }

    public function test_rsa_encrypt_empty_data(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zu verschlüsselnde Daten dürfen nicht leer sein');

        CryptoHelper::rsaEncrypt('', $keyPair['public_key']);
    }

    public function test_rsa_decrypt_invalid_data(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ungültige Base64-kodierte Daten');

        CryptoHelper::rsaDecrypt('invalid_base64!@#', $keyPair['private_key']);
    }

    public function test_rsa_sign_verify(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $signature = CryptoHelper::rsaSign($this->testData, $keyPair['private_key']);
        $this->assertNotEmpty($signature);

        $this->assertTrue(CryptoHelper::rsaVerify($this->testData, $signature, $keyPair['public_key']));
        $this->assertFalse(CryptoHelper::rsaVerify('different_data', $signature, $keyPair['public_key']));
    }

    public function test_rsa_sign_empty_data(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zu signierende Daten dürfen nicht leer sein');

        CryptoHelper::rsaSign('', $keyPair['private_key']);
    }

    public function test_rsa_verify_invalid_signature(): void {
        $keyPair = CryptoHelper::generateRsaKeyPair(2048);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ungültige Base64-kodierte Signatur');

        CryptoHelper::rsaVerify($this->testData, 'invalid_signature!@#', $keyPair['public_key']);
    }

    public function test_base64_url_encoding(): void {
        $data = 'Hello World with special chars: +/=';

        $encoded = CryptoHelper::base64UrlEncode($data);
        $this->assertNotEmpty($encoded);
        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
        $this->assertStringNotContainsString('=', $encoded);

        $decoded = CryptoHelper::base64UrlDecode($encoded);
        $this->assertEquals($data, $decoded);
    }

    public function test_base64_url_decode_invalid(): void {
        $result = CryptoHelper::base64UrlDecode('invalid_base64!@#');
        $this->assertFalse($result);
    }

    public function test_base64_url_decode_pads_unpadded_input(): void {
        // Länge % 4 == 2 ("a" → "YQ") und == 3 ("ab" → "YWI").
        $this->assertSame('a', CryptoHelper::base64UrlDecode('YQ'));
        $this->assertSame('ab', CryptoHelper::base64UrlDecode('YWI'));
        $this->assertSame('abc', CryptoHelper::base64UrlDecode('YWJj'));
        // URL-sichere Zeichen mit ungepolstertem Ende: 0xFB 0xFF → "-_8".
        $this->assertSame("\xFB\xFF", CryptoHelper::base64UrlDecode('-_8'));
        $this->assertSame("\xFB\xFF\xBF", CryptoHelper::base64UrlDecode('-_-_'));
        // Bereits gepolsterte Eingaben bleiben gültig.
        $this->assertSame('a', CryptoHelper::base64UrlDecode('YQ=='));
        $this->assertSame('ab', CryptoHelper::base64UrlDecode('YWI='));
        $this->assertSame('', CryptoHelper::base64UrlDecode(''));
        // Länge % 4 == 1 ist nie gültig.
        $this->assertFalse(CryptoHelper::base64UrlDecode('Y'));
        $this->assertFalse(CryptoHelper::base64UrlDecode('YWJjZ'));
    }

    public function test_base64_url_round_trip_all_lengths(): void {
        for ($length = 0; $length <= 16; $length++) {
            $data = $length === 0 ? '' : random_bytes($length);
            $encoded = CryptoHelper::base64UrlEncode($data);
            $this->assertStringNotContainsString('=', $encoded);
            $this->assertSame($data, CryptoHelper::base64UrlDecode($encoded), "Länge $length");
        }
    }

    public function test_bin_hex_conversion(): void {
        $binaryData = random_bytes(32);

        $hex = CryptoHelper::binToHex($binaryData);
        $this->assertEquals(64, strlen($hex)); // 32 bytes = 64 hex chars
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $hex);

        $convertedBack = CryptoHelper::hexToBin($hex);
        $this->assertEquals($binaryData, $convertedBack);
    }

    public function test_hex_to_bin_invalid(): void {
        $result = CryptoHelper::hexToBin('invalid_hex_zz');
        $this->assertFalse($result);
    }

    public function test_secure_random_int(): void {
        $random = CryptoHelper::secureRandomInt(1, 100);
        $this->assertGreaterThanOrEqual(1, $random);
        $this->assertLessThanOrEqual(100, $random);

        $random2 = CryptoHelper::secureRandomInt(1, 100);

        // Very unlikely to be the same (but theoretically possible)
        // Just test that we get integers in range
        for ($i = 0; $i < 10; $i++) {
            $r = CryptoHelper::secureRandomInt(50, 60);
            $this->assertGreaterThanOrEqual(50, $r);
            $this->assertLessThanOrEqual(60, $r);
        }
    }

    public function test_secure_random_int_invalid_range(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Min-Wert muss kleiner als Max-Wert sein');

        CryptoHelper::secureRandomInt(100, 50);
    }

    public function test_get_open_ssl_status(): void {
        $status = CryptoHelper::getOpenSslStatus();

        $this->assertArrayHasKey('available', $status);
        $this->assertArrayHasKey('version', $status);
        $this->assertArrayHasKey('ciphers', $status);
        $this->assertArrayHasKey('hashes', $status);

        if ($status['available']) {
            $this->assertNotEmpty($status['version']);
            // Should have at least some supported ciphers and hashes
            $this->assertGreaterThan(0, count($status['ciphers']));
            $this->assertGreaterThan(0, count($status['hashes']));
        }
    }

    public function test_different_hash_algorithms(): void {
        $algorithms = ['sha256', 'sha384', 'sha512'];

        foreach ($algorithms as $algo) {
            $hashData = CryptoHelper::secureHash($this->testData, '', $algo);
            $this->assertEquals($algo, $hashData['algorithm']);
            $this->assertTrue(CryptoHelper::verifyHash($this->testData, $hashData));

            $hmac = CryptoHelper::createHmac($this->testData, 'key', $algo);
            $this->assertTrue(CryptoHelper::verifyHmac($this->testData, $hmac, 'key', $algo));
        }
    }

    public function test_hmac_returns_hex_or_raw_and_accepts_empty_data(): void {
        $this->assertSame(hash_hmac('sha256', 'payload', 'secret'), CryptoHelper::hmac('payload', 'secret'));
        $this->assertSame(hash_hmac('sha256', 'payload', 'secret', true), CryptoHelper::hmac('payload', 'secret', binary: true));
        $this->assertSame(hash_hmac('sha512', '', 'secret'), CryptoHelper::hmac('', 'secret', \CommonToolkit\Enums\HashAlgorithm::SHA512));
    }

    public function test_hmac_rejects_an_empty_key(): void {
        $this->expectException(\InvalidArgumentException::class);
        CryptoHelper::hmac('payload', '');
    }
}
