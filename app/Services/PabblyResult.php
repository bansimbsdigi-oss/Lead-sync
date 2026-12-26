<?php

namespace App\Services;

/** What happened when we sent one lead to Pabbly. */
final readonly class PabblyResult
{
    public ?string $body;

    public ?string $error;

    public function __construct(
        public ?string $url,
        public array $payload,
        public ?int $statusCode = null,
        ?string $body = null,
        ?string $error = null,
    ) {
        $this->body = $body === null ? null : self::redact($body, $url);
        $this->error = $error === null ? null : self::redact($error, $url);
    }

    /**
     * Pabbly webhook URLs are secrets: cuts every URL in a text (and $secretUrl,
     * however it is written) down to its host. Use it on any error text that may
     * be stored, logged or sent.
     */
    public static function redact(string $text, ?string $secretUrl = null): string
    {
        $host = fn (string $url): string => parse_url($url, PHP_URL_HOST) ?: '[address hidden]';

        if ($secretUrl) {
            $text = str_replace($secretUrl, $host($secretUrl), $text);
        }

        return preg_replace_callback('~https?://[^\s"\'<>]+~i', fn (array $m) => $host($m[0]), $text) ?? '[text hidden]';
    }

    /** Events carrying a result are queued: the URL is stored as its host only. */
    public function __serialize(): array
    {
        return [...get_object_vars($this), 'url' => $this->url === null ? null : self::redact($this->url, $this->url)];
    }

    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /** Pabbly took the lead (2xx). Not proof it reached EngageFlow. */
    public function accepted(): bool
    {
        return $this->statusCode !== null && $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * The webhook itself looks broken (missing URL, a redirect, or 4xx other than 429):
     * retrying the same URL won't help, so someone should look right away.
     */
    public function urlLooksBroken(): bool
    {
        return $this->url === null
            || $this->redirected()
            || ($this->statusCode !== null && $this->statusCode >= 400 && $this->statusCode < 500 && $this->statusCode !== 429);
    }

    /** Redirects are not followed: the lead data would be lost on the way. */
    private function redirected(): bool
    {
        return $this->statusCode !== null && $this->statusCode >= 300 && $this->statusCode < 400;
    }

    public function summary(): string
    {
        return match (true) {
            $this->url === null => 'No Pabbly webhook URL is set for this client or landing page.',
            $this->error !== null => 'Could not reach Pabbly: '.$this->error,
            $this->accepted() => "Pabbly accepted it (HTTP {$this->statusCode}).",
            $this->redirected() => "Pabbly did not take it: the webhook URL redirects (HTTP {$this->statusCode}). Check the URL.",
            default => "Pabbly rejected it (HTTP {$this->statusCode}).",
        };
    }
}
