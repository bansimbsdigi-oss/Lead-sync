<?php

namespace App\Models;

use App\Support\Utf8;
use Database\Factories\LandingPageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LandingPage extends Model
{
    /** @use HasFactory<LandingPageFactory> */
    use HasFactory;

    protected $fillable = [
        'client_id',
        'name',
        'url',
        'lp_key',
        'field_mapping',
        'pabbly_webhook_url',
        'list',
        'tag',
        'campaign',
        'is_active',
        'url_key',
        'auto_created',
    ];

    protected $hidden = [
        'pabbly_webhook_url',
    ];

    protected function casts(): array
    {
        return [
            'field_mapping' => 'array',
            'pabbly_webhook_url' => 'encrypted',
            'is_active' => 'boolean',
            'auto_created' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (LandingPage $page) {
            $page->lp_key ??= Str::random(40);
        });

        // Keep the comparable address in step with the URL typed in the panel.
        static::saving(function (LandingPage $page) {
            // A key set along with the URL wins: it may come from a longer address than the stored one.
            if (($page->isDirty('url') && ! ($page->url_key && $page->isDirty('url_key'))) || ($page->url && ! $page->url_key)) {
                $page->url_key = self::urlKey($page->url) ?? ($page->url_key === self::UNKNOWN_KEY ? self::UNKNOWN_KEY : null);
            }
        });
    }

    /** url_key of the page that collects a client's leads sent without any page address. */
    public const UNKNOWN_KEY = 'unknown';

    /**
     * A page address in comparable form: lowercase host without "www.", plus
     * the path without a trailing slash. Query strings (?utm_source=...) and
     * #fragments are ignored, as is http vs https.
     *   "https://www.Coach.com/webinar/?utm=fb" → "coach.com/webinar"
     * Null if it isn't a web address.
     */
    public static function urlKey(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || str_starts_with($url, '/')) {
            return null; // empty, or a path without a host
        }

        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://'.$url;
        } elseif (! preg_match('#^https?://#i', $url)) {
            return null; // javascript://, data://, ftp://...
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! str_contains($host, '.') && $host !== 'localhost') {
            return null;
        }

        $host = preg_replace('/^www\./', '', $host);
        $path = rtrim(strtolower(rawurldecode((string) ($parts['path'] ?? ''))), '/');

        // A bad percent code ("%E9") decodes to a byte the database would refuse.
        return self::fitKey(Utf8::string($host.$path));
    }

    /** The column holds 191. A longer key is cut and gets a hash, so long addresses stay different. */
    private static function fitKey(string $key): string
    {
        if (mb_strwidth($key, 'UTF-8') <= 191) {
            return $key;
        }

        return rtrim(mb_strimwidth($key, 0, 182, '', 'UTF-8')).'~'.substr(sha1($key), 0, 8);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** The Pabbly URL for this page: its own, otherwise the client's. */
    public function pabblyUrl(): ?string
    {
        return $this->pabbly_webhook_url ?: $this->client?->pabbly_webhook_url;
    }
}
