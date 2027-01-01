<?php

declare(strict_types=1);

use Raasaad\Resilience\PublicAddressPolicy;

function publicAddressPolicyTests(): void
{
    foreach (['8.8.8.8','1.1.1.1','93.184.216.34','2001:4860:4860::8888','2606:4700:4700::1111'] as $address) {
        if (!PublicAddressPolicy::isPublicIp($address)) {
            throw new RuntimeException('known globally routable address was rejected: ' . $address);
        }
    }

    foreach ([
        '0.0.0.0','10.1.2.3','100.64.0.1','127.0.0.1','169.254.169.254',
        '172.16.0.1','192.0.0.8','192.0.2.1','192.168.1.1','198.18.0.1',
        '198.51.100.2','203.0.113.9','224.0.0.1','255.255.255.255',
        '::','::1','fc00::1','fe80::1','ff02::1','2001:db8::1',
        '2001:20::1','2002::1','3fff::1','::ffff:8.8.8.8',
        '127.0.0.1%lo','not-an-ip',
    ] as $address) {
        if (PublicAddressPolicy::isPublicIp($address)) {
            throw new RuntimeException('non-public or special-purpose address was accepted: ' . $address);
        }
    }

    if (!PublicAddressPolicy::allPublic(['8.8.8.8','2001:4860:4860::8888'])) {
        throw new RuntimeException('all-public DNS answer set should be accepted');
    }
    if (PublicAddressPolicy::allPublic(['8.8.8.8','127.0.0.1'])) {
        throw new RuntimeException('mixed public/private DNS answer must be rejected');
    }
    if (PublicAddressPolicy::allPublic([]) || PublicAddressPolicy::allPublic(array_fill(0,33,'8.8.8.8'))) {
        throw new RuntimeException('empty and oversized DNS answer sets must be rejected');
    }
}
