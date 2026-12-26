<?php

namespace App\Notifications;

use App\Services\AlertRecipients;
use DateTimeZone;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * Base for all Lead Sync alerts: a subject plus plain lines, sent by email
 * and/or Slack depending on the recipient's routes.
 *
 * Lines can carry text from public forms, so everything is shown as plain
 * text: no Markdown or HTML in email, no mentions or disguised links in Slack,
 * and only links to this app stay clickable.
 */
abstract class AlertNotification extends Notification
{
    /**
     * What mail apps turn into a link: a scheme, "www.", or a dot followed by
     * what could be a domain ending (any word of two letters or more, all in
     * one case or not Latin). "K.Raman" and "Dr.Sharma" stay as typed, except
     * for the best known endings, which count in any case.
     */
    private const LINK_LIKE = '~://|(?<![\p{L}\p{N}])(?i:www)\.|[\p{L}\p{M}\p{N}_-]\.(?:(?i:com|net|org|xyz|xn--[a-z0-9-]+)'
        .'|[a-z]{2,}|[A-Z]{2,}|(?:(?![A-Za-z])[\p{L}\p{M}]){2,})(?![\p{L}\p{M}\p{N}_-])~u';

    /** @var array<string, true> bad timezones already logged */
    private static array $loggedTimezones = [];

    abstract public function subject(): string;

    /** @return list<string> */
    abstract public function lines(): array;

    public function via(object $notifiable): array
    {
        return AlertRecipients::channelsFor($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject('[Lead Sync] '.$this->oneLine($this->subject()))
            ->greeting($this->mailText($this->subject()));

        foreach ($this->lines() as $line) {
            $mail->line($this->mailText($line));
        }

        return $mail;
    }

    public function toSlackWebhook(object $notifiable): string
    {
        return '*'.$this->slackText($this->subject())."*\n".implode("\n", array_map($this->slackText(...), $this->lines()));
    }

    /**
     * Error text made safe to send: no query values, URLs cut to their host
     * (a Pabbly URL's path is its secret) and no email addresses.
     */
    public static function safeError(string $error, int $limit = 200): string
    {
        $error = mb_scrub($error);
        $database = str_contains($error, 'SQLSTATE');

        // Laravel appends "(Connection: ..., SQL: ...)" with the values filled in.
        $error = preg_split('/\s*\((?:Connection|SQL):/i', $error, 2)[0];
        $error = preg_replace('/(Duplicate entry|value:)\s*\'.*?\'(?= |$)/is', "$1 '...'", $error);
        $error = preg_replace_callback('~\b[a-z][a-z0-9+.-]*://[^\s"\'<>()]+~i',
            fn (array $m) => parse_url($m[0], PHP_URL_HOST) ?: '[url]', $error);
        $error = preg_replace('~\b((?:[a-z0-9-]+\.)+[a-z]{2,})/[^\s"\'<>()]+~i', '$1', $error);
        $error = preg_replace('/[^\s@"\'<>(),;:=\[\]]+@[^\s@"\'<>(),;:=\[\]]+/', '[email]', $error);

        if ($database) {
            $error = preg_replace('/\d{7,}/', '[number]', $error);
        }

        return Str::limit($error, $limit);
    }

    /** The alert timezone, or the app's if LEADSYNC_ALERT_TIMEZONE is not a real one. */
    public static function timezone(): string
    {
        $timezone = (string) config('leadsync.alerts.timezone');

        try {
            new DateTimeZone($timezone);

            return $timezone;
        } catch (Throwable) {
            $fallback = (string) config('app.timezone');

            // Once per process: this runs for every time shown.
            if ($timezone !== '' && ! isset(self::$loggedTimezones[$timezone])) {
                self::$loggedTimezones[$timezone] = true;
                Log::warning("Lead Sync: LEADSYNC_ALERT_TIMEZONE \"{$timezone}\" is not a timezone; using {$fallback}.");
            }

            return $fallback;
        }
    }

    /** For text an outsider can choose (a lead's or page's name): break anything that would become a link. */
    public static function neutraliseLinks(string $text): string
    {
        return preg_replace_callback('~\S+~u', fn (array $m) => preg_match(self::LINK_LIKE, $m[0])
            ? str_replace('.', '[.]', $m[0])
            : $m[0], mb_scrub($text));
    }

    protected function time(?Carbon $time): string
    {
        return $time ? $time->copy()->setTimezone(self::timezone())->format('d M H:i') : '-';
    }

    private function oneLine(string $text): string
    {
        return trim(preg_replace('/[\x00-\x20\x7F]+/', ' ', mb_scrub($text)));
    }

    /** Break links to anywhere but this app, so mail and Slack don't make them clickable. */
    private function defang(string $text): string
    {
        $app = rtrim((string) config('app.url'), '/');

        $text = preg_replace_callback('~(?:https?|ftp)://[^\s<>"\'()\[\]|]+~i', function (array $m) use ($app) {
            if ($app !== '' && ($m[0] === $app || str_starts_with($m[0], $app.'/'))) {
                return $m[0];
            }

            return str_replace('.', '[.]', preg_replace(['/^http/i', '/^ftp/i'], ['hxxp', 'fxp'], $m[0]));
        }, $text);

        return preg_replace('~(?<![/\w.])www\.~i', 'www[.]', $text);
    }

    /** Entities are shown as the character itself, but are never read as Markdown or HTML. */
    private function mailText(string $text): HtmlString
    {
        $entities = ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;'];

        foreach (str_split("'[]()!*_`\\#+-=|~.:") as $char) {
            $entities[$char] = '&#'.ord($char).';';
        }

        return new HtmlString(strtr($this->defang($this->oneLine($text)), $entities));
    }

    private function slackText(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $this->defang($this->oneLine($text)));
    }
}
