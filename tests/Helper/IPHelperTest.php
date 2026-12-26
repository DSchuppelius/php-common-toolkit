<?php
/*
 * Created on   : Sun Jan 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : IPHelperTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Data\IPHelper;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

class IPHelperTest extends BaseTestCase {
    // ===== IPv4 Validierung =====

    public function test_is_i_pv4_with_valid_addresses(): void {
        $this->assertTrue(IPHelper::isIPv4('192.168.1.1'));
        $this->assertTrue(IPHelper::isIPv4('10.0.0.1'));
        $this->assertTrue(IPHelper::isIPv4('172.16.0.1'));
        $this->assertTrue(IPHelper::isIPv4('8.8.8.8'));
        $this->assertTrue(IPHelper::isIPv4('0.0.0.0'));
        $this->assertTrue(IPHelper::isIPv4('255.255.255.255'));
    }

    public function test_is_i_pv4_with_invalid_addresses(): void {
        $this->assertFalse(IPHelper::isIPv4('256.0.0.1'));
        $this->assertFalse(IPHelper::isIPv4('192.168.1'));
        $this->assertFalse(IPHelper::isIPv4('192.168.1.1.1'));
        $this->assertFalse(IPHelper::isIPv4('::1'));
        $this->assertFalse(IPHelper::isIPv4(''));
        $this->assertFalse(IPHelper::isIPv4(null));
        $this->assertFalse(IPHelper::isIPv4('abc.def.ghi.jkl'));
    }

    // ===== IPv6 Validierung =====

    public function test_is_i_pv6_with_valid_addresses(): void {
        $this->assertTrue(IPHelper::isIPv6('::1'));
        $this->assertTrue(IPHelper::isIPv6('::'));
        $this->assertTrue(IPHelper::isIPv6('2001:db8::1'));
        $this->assertTrue(IPHelper::isIPv6('fe80::1'));
        $this->assertTrue(IPHelper::isIPv6('2001:0db8:0000:0000:0000:0000:0000:0001'));
        $this->assertTrue(IPHelper::isIPv6('::ffff:192.168.1.1')); // IPv4-mapped
    }

    public function test_is_i_pv6_with_invalid_addresses(): void {
        $this->assertFalse(IPHelper::isIPv6('192.168.1.1'));
        $this->assertFalse(IPHelper::isIPv6(''));
        $this->assertFalse(IPHelper::isIPv6(null));
        $this->assertFalse(IPHelper::isIPv6('gggg::1'));
        $this->assertFalse(IPHelper::isIPv6('2001:db8:::1'));
    }

    // ===== isValidIP =====

    public function test_is_valid_ip(): void {
        $this->assertTrue(IPHelper::isValidIP('192.168.1.1'));
        $this->assertTrue(IPHelper::isValidIP('::1'));
        $this->assertFalse(IPHelper::isValidIP('invalid'));
        $this->assertFalse(IPHelper::isValidIP(null));
    }

    // ===== Private IP =====

    public function test_is_private_ip(): void {
        // Private IPv4
        $this->assertTrue(IPHelper::isPrivateIP('10.0.0.1'));
        $this->assertTrue(IPHelper::isPrivateIP('10.255.255.255'));
        $this->assertTrue(IPHelper::isPrivateIP('172.16.0.1'));
        $this->assertTrue(IPHelper::isPrivateIP('172.31.255.255'));
        $this->assertTrue(IPHelper::isPrivateIP('192.168.0.1'));
        $this->assertTrue(IPHelper::isPrivateIP('192.168.255.255'));

        // Öffentliche IPv4
        $this->assertFalse(IPHelper::isPrivateIP('8.8.8.8'));
        $this->assertFalse(IPHelper::isPrivateIP('1.1.1.1'));

        // Private IPv6 (Unique Local)
        $this->assertTrue(IPHelper::isPrivateIP('fd00::1'));
        $this->assertTrue(IPHelper::isPrivateIP('fc00::1'));

        // Ungültig
        $this->assertFalse(IPHelper::isPrivateIP('invalid'));
    }

    // ===== Loopback =====

    public function test_is_loopback(): void {
        // IPv4
        $this->assertTrue(IPHelper::isLoopback('127.0.0.1'));
        $this->assertTrue(IPHelper::isLoopback('127.255.255.255'));
        $this->assertFalse(IPHelper::isLoopback('128.0.0.1'));

        // IPv6
        $this->assertTrue(IPHelper::isLoopback('::1'));
        $this->assertFalse(IPHelper::isLoopback('::2'));
        $this->assertFalse(IPHelper::isLoopback('2001:db8::1'));
    }

    // ===== Link-Local =====

    public function test_is_link_local(): void {
        // IPv4
        $this->assertTrue(IPHelper::isLinkLocal('169.254.0.1'));
        $this->assertTrue(IPHelper::isLinkLocal('169.254.255.255'));
        $this->assertFalse(IPHelper::isLinkLocal('169.253.0.1'));

        // IPv6
        $this->assertTrue(IPHelper::isLinkLocal('fe80::1'));
        $this->assertTrue(IPHelper::isLinkLocal('fe80::ffff:ffff:ffff:ffff'));
        $this->assertFalse(IPHelper::isLinkLocal('fe00::1'));
    }

    // ===== Multicast =====

    public function test_is_multicast(): void {
        // IPv4
        $this->assertTrue(IPHelper::isMulticast('224.0.0.1'));
        $this->assertTrue(IPHelper::isMulticast('239.255.255.255'));
        $this->assertFalse(IPHelper::isMulticast('223.255.255.255'));
        $this->assertFalse(IPHelper::isMulticast('240.0.0.1'));

        // IPv6
        $this->assertTrue(IPHelper::isMulticast('ff02::1'));
        $this->assertTrue(IPHelper::isMulticast('ff00::'));
        $this->assertFalse(IPHelper::isMulticast('fe80::1'));
    }

    // ===== Public IP =====

    public function test_is_public_ip(): void {
        $this->assertTrue(IPHelper::isPublicIP('8.8.8.8'));
        $this->assertTrue(IPHelper::isPublicIP('1.1.1.1'));
        $this->assertTrue(IPHelper::isPublicIP('93.184.216.34'));

        $this->assertFalse(IPHelper::isPublicIP('10.0.0.1'));
        $this->assertFalse(IPHelper::isPublicIP('192.168.1.1'));
        $this->assertFalse(IPHelper::isPublicIP('127.0.0.1'));
    }

    public function test_is_global_ip_also_excludes_provider_networks(): void {
        $this->assertTrue(IPHelper::isGlobalIP('8.8.8.8'));
        $this->assertTrue(IPHelper::isGlobalIP('2606:4700:4700::1111'));

        foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '192.0.2.1', '::1', 'fd00::1', '', null, 'kein-ip'] as $address) {
            $this->assertFalse(IPHelper::isGlobalIP($address), (string) $address);
        }
        $this->assertTrue(IPHelper::isPublicIP('100.64.0.1'), 'der Unterschied zu isPublicIP()');
    }

    /** @return array<string, array{string}> */
    public static function specialPurposeAddresses(): array {
        return [
            'Multicast IPv4' => ['224.0.0.1'],
            'Multicast IPv4, letzte' => ['239.255.255.255'],
            '6to4-Relay' => ['192.88.99.1'],
            'Multicast IPv6' => ['ff02::1'],
            'site-local' => ['fec0::1'],
            'NAT64 auf Metadatendienst' => ['64:ff9b::a9fe:a9fe'],
            'NAT64 auf privates Netz' => ['64:ff9b::10.0.0.1'],
            'NAT64 im eigenen Netz' => ['64:ff9b:1::808:808'],
            '6to4 auf Metadatendienst' => ['2002:a9fe:a9fe::1'],
            'Teredo' => ['2001::1'],
            'Dokumentation' => ['3fff::1'],
            'SRv6' => ['5f00::1'],
            'nicht vergeben' => ['4000::1'],
            'IPv4 in IPv6' => ['::ffff:10.0.0.1'],
        ];
    }

    #[DataProvider('specialPurposeAddresses')]
    public function test_special_purpose_addresses_are_not_global(string $address): void {
        $this->assertFalse(IPHelper::isGlobalIP($address));
    }

    public function test_addresses_next_to_special_ranges_stay_global(): void {
        foreach (['223.255.255.255', '192.88.98.1', '2001:4860:4860::8888', '2003::1', '64:ff9b::8.8.8.8'] as $address) {
            $this->assertTrue(IPHelper::isGlobalIP($address), $address);
        }
    }

    // ===== isInRange =====

    public function test_is_in_range_i_pv4(): void {
        $this->assertTrue(IPHelper::isInRange('192.168.1.1', '192.168.1.0/24'));
        $this->assertTrue(IPHelper::isInRange('192.168.1.255', '192.168.1.0/24'));
        $this->assertFalse(IPHelper::isInRange('192.168.2.1', '192.168.1.0/24'));

        $this->assertTrue(IPHelper::isInRange('10.0.0.1', '10.0.0.0/8'));
        $this->assertTrue(IPHelper::isInRange('10.255.255.255', '10.0.0.0/8'));
        $this->assertFalse(IPHelper::isInRange('11.0.0.1', '10.0.0.0/8'));

        // Einzelne IP
        $this->assertTrue(IPHelper::isInRange('192.168.1.1', '192.168.1.1'));
        $this->assertFalse(IPHelper::isInRange('192.168.1.2', '192.168.1.1'));
    }

    public function test_is_in_range_i_pv6(): void {
        $this->assertTrue(IPHelper::isInRange('2001:db8::1', '2001:db8::/32'));
        $this->assertTrue(IPHelper::isInRange('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', '2001:db8::/32'));
        $this->assertFalse(IPHelper::isInRange('2001:db9::1', '2001:db8::/32'));
    }

    public function test_is_in_range_mixed_versions(): void {
        // IPv4 in IPv6-Range sollte false sein
        $this->assertFalse(IPHelper::isInRange('192.168.1.1', '2001:db8::/32'));
        $this->assertFalse(IPHelper::isInRange('::1', '192.168.1.0/24'));
    }

    /** @return array<string, array{string, string}> */
    public static function rangesWithInvalidPrefix(): array {
        return [
            'leer' => ['8.8.8.8', '10.0.0.0/'],
            'Text' => ['8.8.8.8', '10.0.0.0/x'],
            'Ziffer mit Text' => ['10.0.0.1', '10.0.0.0/8x'],
            'Netzmaske' => ['10.0.0.1', '10.0.0.0/255.0.0.0'],
            'Vorzeichen' => ['10.0.0.1', '10.0.0.0/-1'],
            'zu lang' => ['10.0.0.1', '10.0.0.0/33'],
            'IPv6 leer' => ['2001:db8::1', 'fd00::/'],
            'IPv6 Text' => ['2001:db8::1', 'fd00::/zz'],
            'IPv6 zu lang' => ['fd00::1', 'fd00::/129'],
        ];
    }

    #[DataProvider('rangesWithInvalidPrefix')]
    public function test_an_invalid_prefix_matches_no_address(string $ip, string $cidr): void {
        $this->assertFalse(IPHelper::isInRange($ip, $cidr));
    }

    #[DataProvider('rangesWithInvalidPrefix')]
    public function test_an_invalid_prefix_has_no_range(string $ip, string $cidr): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::getCIDRRange($cidr);
    }

    public function test_prefix_zero_matches_every_address(): void {
        $this->assertTrue(IPHelper::isInRange('8.8.8.8', '0.0.0.0/0'));
        $this->assertTrue(IPHelper::isInRange('2001:db8::1', '::/0'));
    }

    // ===== ipToLong / longToIp =====

    public function test_ip_to_long(): void {
        $this->assertEquals(3232235777, IPHelper::ipToLong('192.168.1.1'));
        $this->assertEquals(0, IPHelper::ipToLong('0.0.0.0'));
        $this->assertEquals(4294967295, IPHelper::ipToLong('255.255.255.255'));
        $this->assertEquals(2130706433, IPHelper::ipToLong('127.0.0.1'));
    }

    public function test_ip_to_long_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::ipToLong('::1');
    }

    public function test_long_to_ip(): void {
        $this->assertEquals('192.168.1.1', IPHelper::longToIp(3232235777));
        $this->assertEquals('0.0.0.0', IPHelper::longToIp(0));
        $this->assertEquals('255.255.255.255', IPHelper::longToIp(4294967295));
    }

    public function test_long_to_ip_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::longToIp(-1);
    }

    // ===== expandIPv6 / compressIPv6 =====

    public function test_expand_i_pv6(): void {
        $this->assertEquals('0000:0000:0000:0000:0000:0000:0000:0001', IPHelper::expandIPv6('::1'));
        $this->assertEquals('0000:0000:0000:0000:0000:0000:0000:0000', IPHelper::expandIPv6('::'));
        $this->assertEquals('2001:0db8:0000:0000:0000:0000:0000:0001', IPHelper::expandIPv6('2001:db8::1'));
    }

    public function test_expand_i_pv6_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::expandIPv6('192.168.1.1');
    }

    public function test_compress_i_pv6(): void {
        $this->assertEquals('::1', IPHelper::compressIPv6('0000:0000:0000:0000:0000:0000:0000:0001'));
        $this->assertEquals('::', IPHelper::compressIPv6('0000:0000:0000:0000:0000:0000:0000:0000'));
        $this->assertEquals('2001:db8::1', IPHelper::compressIPv6('2001:0db8:0000:0000:0000:0000:0000:0001'));
    }

    // ===== Network Address =====

    public function test_get_network_address_i_pv4(): void {
        $this->assertEquals('192.168.1.0', IPHelper::getNetworkAddress('192.168.1.100', 24));
        $this->assertEquals('10.0.0.0', IPHelper::getNetworkAddress('10.255.255.255', 8));
        $this->assertEquals('172.16.0.0', IPHelper::getNetworkAddress('172.16.5.10', 16));
        $this->assertEquals('192.168.1.128', IPHelper::getNetworkAddress('192.168.1.200', 25));
    }

    public function test_get_network_address_i_pv6(): void {
        $this->assertEquals('2001:db8::', IPHelper::getNetworkAddress('2001:db8::1', 32));
        $this->assertEquals('2001:db8:85a3::', IPHelper::getNetworkAddress('2001:db8:85a3::8a2e:370:7334', 48));
    }

    // ===== Broadcast Address =====

    public function test_get_broadcast_address(): void {
        $this->assertEquals('192.168.1.255', IPHelper::getBroadcastAddress('192.168.1.100', 24));
        $this->assertEquals('10.255.255.255', IPHelper::getBroadcastAddress('10.0.0.1', 8));
        $this->assertEquals('172.16.255.255', IPHelper::getBroadcastAddress('172.16.5.10', 16));
    }

    public function test_get_broadcast_address_i_pv6_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::getBroadcastAddress('2001:db8::1', 64);
    }

    // ===== CIDR Range =====

    public function test_get_cidr_range_i_pv4(): void {
        $range = IPHelper::getCIDRRange('192.168.1.0/24');

        $this->assertEquals('192.168.1.0', $range['start']);
        $this->assertEquals('192.168.1.255', $range['end']);
        $this->assertEquals('192.168.1.0', $range['network']);
        $this->assertEquals('192.168.1.255', $range['broadcast'] ?? '');
        $this->assertEquals(24, $range['prefix']);
        $this->assertEquals('256', $range['count']);
    }

    public function test_get_cidr_range_i_pv6(): void {
        $range = IPHelper::getCIDRRange('2001:db8::/32');

        $this->assertEquals('2001:db8::', $range['start']);
        $this->assertEquals('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', $range['end']);
        $this->assertEquals(32, $range['prefix']);
    }

    // ===== Mask Conversion =====

    public function test_mask_to_prefix(): void {
        $this->assertEquals(24, IPHelper::maskToPrefix('255.255.255.0'));
        $this->assertEquals(16, IPHelper::maskToPrefix('255.255.0.0'));
        $this->assertEquals(8, IPHelper::maskToPrefix('255.0.0.0'));
        $this->assertEquals(32, IPHelper::maskToPrefix('255.255.255.255'));
        $this->assertEquals(0, IPHelper::maskToPrefix('0.0.0.0'));
        $this->assertEquals(25, IPHelper::maskToPrefix('255.255.255.128'));
    }

    public function test_mask_to_prefix_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::maskToPrefix('255.255.255.1'); // Nicht kontiguierlich
    }

    public function test_prefix_to_mask(): void {
        $this->assertEquals('255.255.255.0', IPHelper::prefixToMask(24));
        $this->assertEquals('255.255.0.0', IPHelper::prefixToMask(16));
        $this->assertEquals('255.0.0.0', IPHelper::prefixToMask(8));
        $this->assertEquals('255.255.255.255', IPHelper::prefixToMask(32));
        $this->assertEquals('0.0.0.0', IPHelper::prefixToMask(0));
    }

    public function test_prefix_to_mask_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::prefixToMask(33);
    }

    // ===== IP Version =====

    public function test_get_ip_version(): void {
        $this->assertEquals('IPv4', IPHelper::getIPVersion('192.168.1.1'));
        $this->assertEquals('IPv6', IPHelper::getIPVersion('::1'));
        $this->assertNull(IPHelper::getIPVersion('invalid'));
        $this->assertNull(IPHelper::getIPVersion(null));
    }

    // ===== Normalize =====

    public function test_normalize(): void {
        // IPv4 mit führenden Nullen
        $this->assertEquals('192.168.1.1', IPHelper::normalize('192.168.001.001'));

        // IPv6 komprimieren
        $this->assertEquals('::1', IPHelper::normalize('0000:0000:0000:0000:0000:0000:0000:0001'));
        $this->assertEquals('2001:db8::1', IPHelper::normalize('2001:0db8:0000:0000:0000:0000:0000:0001'));
    }

    // ===== Compare =====

    public function test_compare(): void {
        $this->assertEquals(0, IPHelper::compare('192.168.1.1', '192.168.1.1'));
        $this->assertEquals(-1, IPHelper::compare('192.168.1.1', '192.168.1.2'));
        $this->assertEquals(1, IPHelper::compare('192.168.1.2', '192.168.1.1'));

        // IPv6
        $this->assertEquals(0, IPHelper::compare('::1', '::1'));
        $this->assertEquals(-1, IPHelper::compare('::1', '::2'));
        $this->assertEquals(1, IPHelper::compare('::2', '::1'));

        // IPv4 vs IPv6 (IPv4 ist "kleiner" wegen kürzerer Packed-Länge)
        $this->assertEquals(-1, IPHelper::compare('192.168.1.1', '::1'));
    }

    public function test_compare_invalid_throws(): void {
        $this->expectException(InvalidArgumentException::class);
        IPHelper::compare('invalid', '192.168.1.1');
    }
}
