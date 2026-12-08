<?php

declare(strict_types=1);

namespace Tests\Unit;

use Nabilet\Modules\OAuth\Support\CimdNetworkPolicy;
use PHPUnit\Framework\TestCase;

final class CimdNetworkPolicyTest extends TestCase
{
    public function test_private_reserved_and_mapped_addresses_are_rejected(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '100.64.0.1', '192.0.2.1', '0.0.0.0', '224.0.0.1', 'ff02::1', '64:ff9b::7f00:1', '2002:7f00:1::1', '::1', '::', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1', '2001:db8::1'] as $address) {
            self::assertFalse(CimdNetworkPolicy::publicAddress($address), $address);
        }
        self::assertTrue(CimdNetworkPolicy::publicAddress('8.8.8.8'));
        self::assertTrue(CimdNetworkPolicy::publicAddress('2606:4700:4700::1111'));
    }
}
