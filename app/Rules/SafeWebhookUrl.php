<?php

namespace App\Rules;

use App\Support\HostResolver;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A webhook address lead details may be posted to: https on port 443, on a
 * public host. The name is looked up when saved (skipped if that fails); a
 * DNS record changed afterwards is not caught.
 */
class SafeWebhookUrl implements ValidationRule
{
    /** @param  ?string  $saved  The address already stored: keeping it is allowed, so other fields stay editable. */
    public function __construct(private readonly ?string $saved = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->saved !== null && $value === $this->saved) {
            return;
        }

        $parts = is_string($value) && ! str_contains($value, '\\') ? parse_url($value) : false;

        if (! $parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            $fail('The webhook address must start with https://.');

            return;
        }

        if (($parts['port'] ?? 443) !== 443) {
            $fail('The webhook address cannot use a custom port.');

            return;
        }

        if (! $this->isPublicHost($parts['host'])) {
            $fail('The webhook address cannot point to this server or a private network.');
        }
    }

    private function isPublicHost(string $host): bool
    {
        $host = rtrim(strtolower(rawurldecode($host)), '.');
        $ip = trim($host, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($ip);
        }

        // A public name has a dot and does not end in a number (127.1, 0x7f.0.0.1).
        if (preg_match('/\.(?!(?:\d+|0x[0-9a-f]*)$)[^.]+$/', $host) !== 1
            || preg_match('/\.(localhost|local|internal)$/', $host) === 1) {
            return false;
        }

        // Public-looking names (127.0.0.1.nip.io) may point inside.
        foreach (app(HostResolver::class)->resolve($host) as $address) {
            if (! $this->isPublicIp($address)) {
                return false;
            }
        }

        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $bytes = inet_pton($ip);

        if (strlen($bytes) === 4) {
            return ord($bytes[0]) < 224; // 224+ is multicast and reserved
        }

        // IPv6 forms that carry an IPv4 address: judge that address.
        $prefix = substr($bytes, 0, 12);

        if (in_array($prefix, [str_repeat("\0", 10)."\xff\xff", "\x00\x64\xff\x9b".str_repeat("\0", 8), str_repeat("\0", 12)], true)) {
            return $this->isPublicIp(inet_ntop(substr($bytes, 12)));
        }

        if (str_starts_with($bytes, "\x20\x02")) { // 6to4
            return $this->isPublicIp(inet_ntop(substr($bytes, 2, 4)));
        }

        // Multicast, and the local-use NAT64 range.
        return $bytes[0] !== "\xff" && ! str_starts_with($bytes, "\x00\x64\xff\x9b\x00\x01");
    }
}
