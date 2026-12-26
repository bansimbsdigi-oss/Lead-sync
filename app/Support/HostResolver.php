<?php

namespace App\Support;

use Throwable;

/** Looks up a host name's IP addresses. A class of its own so tests can fake it. */
class HostResolver
{
    /** @return list<string> empty if it can't be looked up */
    public function resolve(string $host): array
    {
        if (app()->runningUnitTests()) {
            return []; // no real network in tests
        }

        try {
            $v4 = @gethostbynamel($host) ?: [];
            $v6 = function_exists('dns_get_record') ? (@dns_get_record($host, DNS_AAAA) ?: []) : [];

            return array_values(array_merge($v4, array_filter(array_column($v6, 'ipv6'))));
        } catch (Throwable) {
            return [];
        }
    }
}
