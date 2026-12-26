<?php

namespace App\Services;

/**
 * Cleans lead fields so leads from landing pages and from EngageFlow
 * can be compared fairly.
 */
class LeadNormalizer
{
    /**
     * Country codes whose full international numbers are commonly 10 digits
     * starting 7, 8 or 9 (Maldives +960 and 7 digits, Lebanon +961 and 7), so
     * they aren't taken for Indian mobiles typed without 91.
     */
    private const TEN_DIGIT_CODES = ['960', '961'];

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $data
     * @return array{name: ?string, email: ?string, phone: ?string}
     */
    public function normalize(array $data): array
    {
        return [
            'name' => $this->name($data['name'] ?? null),
            'email' => $this->email($data['email'] ?? null),
            'phone' => $this->phone($data['phone'] ?? null),
        ];
    }

    /** Trimmed, lowercase; null if it isn't a valid email. */
    public function email(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $email = strtolower(trim((string) $value));

        // 254 is the longest valid address (and fits the 255 column on MySQL).
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * Digits only, always with a country code, e.g. "+91 98765-43210" => "919876543210".
     * Null if too short to be a phone number.
     */
    public function phone(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        // An extension isn't part of the number: "98765 43210 ext 12".
        $value = $this->withoutExtension((string) $value);

        // Typed with "+" or "00": the number already carries its country code.
        $international = $this->isInternational($value);

        if ($international) {
            $value = preg_replace('/\(\s*0\s*\)/', '', $value); // "+44 (0)7911..."
        }

        $digits = preg_replace('/\D+/', '', $value);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2); // 00 prefix = international
        }

        $countryCode = (string) $this->setting('default_country_code', '91');
        $localLength = (int) $this->setting('local_phone_length', 10);

        // Another country's code: keep it as given, never add ours in front.
        $foreign = $international && ! str_starts_with($digits, $countryCode)
            && ! $this->isIndianMobileWithoutCode($digits, $countryCode, $localLength);

        if (! $foreign && strlen($digits) === $localLength + 1 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1); // trunk prefix, e.g. 09876543210
        }

        $withCode = strlen($countryCode) + $localLength;

        // "+91 +91 98765 43210": the code typed twice.
        if (strlen($digits) === $withCode + strlen($countryCode) && str_starts_with($digits, $countryCode.$countryCode)) {
            $digits = substr($digits, strlen($countryCode));
        }

        if (strlen($digits) === $withCode + 1 && str_starts_with($digits, $countryCode.'0')) {
            $digits = $countryCode.substr($digits, strlen($countryCode) + 1); // +91 09876543210
        } elseif (strlen($digits) === $withCode + 1 && str_starts_with($digits, '0'.$countryCode)) {
            $digits = substr($digits, 1); // 0919876543210
        }

        if (! $foreign && strlen($digits) === $localLength) {
            $digits = $countryCode.$digits;
        }

        if (strlen($digits) < 8 || strlen($digits) > 15 || $this->isJunk($digits, $countryCode)) {
            return null;
        }

        return $digits;
    }

    private function isInternational(string $value): bool
    {
        return preg_match('/^[^\d+]*(?:\+|00)\D*[1-9]/', $value) === 1;
    }

    /**
     * Drops "ext 12" or "x99", but only when what comes before is a whole number
     * on its own: "98765 x 43210" is one number.
     */
    private function withoutExtension(string $value): string
    {
        if (! preg_match('/(?<=\d)[\s,;\-]*(?:ext(?:n|ension)?\.?|x)\s*[:.]?\s*\d{1,6}\s*$/i', $value, $match, PREG_OFFSET_CAPTURE)) {
            return $value;
        }

        $number = substr($value, 0, $match[0][1]);
        $digits = preg_replace('/\D+/', '', $number);
        $countryCode = (string) $this->setting('default_country_code', '91');
        $minimum = max(8, (int) $this->setting('local_phone_length', 10));

        if ($this->isInternational($number)) {
            $digits = preg_replace('/^00/', '', $digits);

            // Another country's numbers can be shorter than ours.
            $minimum = str_starts_with($digits, $countryCode) ? $minimum + strlen($countryCode) : 8;
        }

        return strlen($digits) >= $minimum ? $number : $value;
    }

    /** "+98765 43210": an Indian mobile typed with "+" or "00" but without 91. */
    private function isIndianMobileWithoutCode(string $digits, string $countryCode, int $localLength): bool
    {
        return $countryCode === '91'
            && strlen($digits) === $localLength
            && preg_match('/^[789]/', $digits) === 1
            && ! in_array(substr($digits, 0, 3), self::TEN_DIGIT_CODES, true);
    }

    /** config/leadsync.php, or the default where no app is running (plain unit tests). */
    private function setting(string $key, mixed $default): mixed
    {
        return app()->bound('config') ? config('leadsync.'.$key, $default) : $default;
    }

    /** 9999999999, 0000000000, 1234567890...: typed to get past the form. */
    private function isJunk(string $digits, string $countryCode): bool
    {
        $local = str_starts_with($digits, $countryCode) ? substr($digits, strlen($countryCode)) : $digits;

        return count(array_unique(str_split($local))) === 1
            || in_array($local, array_map('strval', $this->setting('junk_phones', [])), true);
    }

    /** Trimmed, single spaces; null if empty. */
    public function name(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $name = trim(preg_replace('/\s+/u', ' ', (string) $value));

        // MySQL (strict) rejects longer values, which would crash the whole webhook.
        return $name === '' ? null : rtrim(mb_substr($name, 0, 255));
    }
}
