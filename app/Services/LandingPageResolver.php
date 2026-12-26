<?php

namespace App\Services;

use App\Models\Client;
use App\Models\LandingPage;
use App\Support\Utf8;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Throwable;

/**
 * One webhook per client: which of the client's landing pages did this lead
 * come from? Found by the page's address (see config leadsync.page_url_keys).
 *   1. A page with exactly that address (host/path).
 *   2. Only the site is known, from a browser's Origin or Referer header: the
 *      one page someone set up on that site, else the only page on it. A
 *      submitted home page address is a page of its own.
 *   3. A new address: the page is created automatically, ready to have its
 *      list, tag and field mapping filled in.
 *   4. No address, or too many new ones today: the client's "Unknown page".
 *      Also if finding the page fails: the lead must still be saved.
 */
class LandingPageResolver
{
    /** The longest page address saved (the admin form allows 2000). */
    private const MAX_URL_LENGTH = 2048;

    public function resolve(Client $client, array $payload, Request $request): LandingPage
    {
        try {
            return $this->find($client, $payload, $request);
        } catch (Throwable $e) {
            report($e);

            return $this->unknownPage($client);
        }
    }

    private function find(Client $client, array $payload, Request $request): LandingPage
    {
        [$url, $fromBrowser] = $this->pageUrl($client, $payload, $request);
        $key = LandingPage::urlKey($url);

        if ($key === null) {
            return $this->unknownPage($client);
        }

        $siteOnly = $fromBrowser && ! str_contains($key, '/');

        // Pages someone set up count before ones made automatically (such as a
        // home page created by one submitted "https://site.com/").
        if ($siteOnly) {
            $manual = $this->sitePages($client, $key)->where('auto_created', false)->limit(2)->get();

            if ($manual->count() === 1) {
                return $manual->first();
            }
        }

        if ($page = $client->landingPages()->where('url_key', $key)->first()) {
            return $page;
        }

        if ($siteOnly) {
            $onSite = $this->sitePages($client, $key)->limit(2)->get();

            if ($onSite->count() === 1) {
                return $onSite->first();
            }
        }

        return $this->createPage($client, $key, $url) ?? $this->unknownPage($client);
    }

    /**
     * The submitted page address: a known field in the form data, else the
     * browser's headers. Vaguely named fields ("url", "referrer") only count
     * when they point to one of the client's own sites, or to the site the
     * browser says it posted from (Referer / Origin).
     *
     * @return array{?string, bool} the address, and whether it came from a browser header
     */
    private function pageUrl(Client $client, array $payload, Request $request): array
    {
        foreach (config('leadsync.page_url_keys', []) as $field) {
            if ($url = $this->address($this->field($payload, $field))) {
                return [$url, false];
            }
        }

        $referer = $this->address($request->headers->get('referer'));
        $origin = $this->address($request->headers->get('origin'));
        $browserHosts = array_map($this->host(...), array_filter([$referer, $origin]));

        // A Referer with a path names the page itself.
        if ($referer && str_contains(LandingPage::urlKey($referer), '/')) {
            return [$referer, true];
        }

        foreach (config('leadsync.weak_page_url_keys', []) as $field) {
            $url = $this->address($this->field($payload, $field));

            if ($url && (in_array($this->host($url), $browserHosts, true) || $this->isClientSite($client, $this->host($url)))) {
                return [$url, false];
            }
        }

        return [$referer ?? $origin, true];
    }

    /** A form field by name, also as an Elementor "Advanced Data" field or a {value: ...} object. */
    private function field(array $payload, string $field): mixed
    {
        $value = data_get($payload, $field);

        if ($value === null) {
            $wanted = FieldMapper::normalizeKey($field);

            foreach (FieldMapper::advancedFields($payload) as $entry) {
                if (in_array($wanted, array_map(FieldMapper::normalizeKey(...), $entry['names']), true)) {
                    return $entry['value'];
                }
            }
        }

        return is_array($value) ? ($value['value'] ?? null) : $value;
    }

    /** Only http(s) addresses count; anything else is the same as none. */
    private function address(mixed $value): ?string
    {
        return is_string($value) && LandingPage::urlKey($value) !== null ? trim($value) : null;
    }

    /** The site of an address, as in url_key (no "www."). */
    private function host(string $url): string
    {
        return explode('/', LandingPage::urlKey($url))[0];
    }

    private function isClientSite(Client $client, string $host): bool
    {
        return $this->sitePages($client, $host)->exists();
    }

    /** The client's pages on a site: its home page and everything under it. */
    private function sitePages(Client $client, string $host): HasMany
    {
        return $client->landingPages()
            ->where(fn ($q) => $q->where('url_key', $host)->orWhere('url_key', 'like', $this->escapeLike($host).'/%'));
    }

    private function createPage(Client $client, string $key, string $url): ?LandingPage
    {
        $createdToday = $client->landingPages()
            ->where('auto_created', true)
            ->where('url_key', '!=', LandingPage::UNKNOWN_KEY)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($createdToday >= (int) config('leadsync.auto_pages_per_day')) {
            return null;
        }

        $parts = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) ? $url : 'https://'.$url);

        try {
            return $client->landingPages()->create([
                'name' => $key,
                'url' => mb_substr(Utf8::string(
                    strtolower($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').($parts['path'] ?? '')
                ), 0, self::MAX_URL_LENGTH),
                'url_key' => $key,
                'auto_created' => true,
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same new page arrived twice at once: use the one just made.
            return $client->landingPages()->where('url_key', $key)->first();
        }
    }

    private function unknownPage(Client $client): LandingPage
    {
        try {
            return $client->landingPages()->firstOrCreate(
                ['url_key' => LandingPage::UNKNOWN_KEY],
                ['name' => 'Unknown page (no page address sent)', 'auto_created' => true, 'is_active' => true],
            );
        } catch (UniqueConstraintViolationException) {
            return $client->landingPages()->where('url_key', LandingPage::UNKNOWN_KEY)->firstOrFail();
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
