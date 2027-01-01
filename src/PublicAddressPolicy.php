<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

final class PublicAddressPolicy
{
    private const IPV4_DENY = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    private const IPV6_GLOBAL = '2000::/3';

    private const IPV6_DENY = [
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        '5f00::/16',
    ];

    public static function isPublicIp(string $address): bool
    {
        if ($address === '' || strlen($address) > 45 || trim($address) !== $address || str_contains($address, '%')) {
            return false;
        }
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        $length = strlen($packed);
        if ($length === 4) {
            foreach (self::IPV4_DENY as $cidr) {
                if (self::matchesCidr($packed, $cidr)) {
                    return false;
                }
            }
            return true;
        }
        if ($length !== 16 || !self::matchesCidr($packed, self::IPV6_GLOBAL)) {
            return false;
        }
        foreach (self::IPV6_DENY as $cidr) {
            if (self::matchesCidr($packed, $cidr)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A DNS answer is safe only when every returned address is public.
     * Reject mixed public/private answers to prevent resolver-order bypasses.
     *
     * @param list<string> $addresses
     */
    public static function allPublic(array $addresses): bool
    {
        if ($addresses === [] || count($addresses) > 32) {
            return false;
        }
        foreach ($addresses as $address) {
            if (!is_string($address) || !self::isPublicIp($address)) {
                return false;
            }
        }
        return true;
    }

    private static function matchesCidr(string $packedAddress, string $cidr): bool
    {
        [$network, $prefixText] = explode('/', $cidr, 2);
        $packedNetwork = inet_pton($network);
        if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedAddress)) {
            return false;
        }
        $prefix = (int) $prefixText;
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if ($fullBytes > 0 && substr($packedAddress, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        return (ord($packedAddress[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }
}
