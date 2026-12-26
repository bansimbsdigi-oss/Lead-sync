<?php

namespace App\Notifications;

use App\Models\Client;
use App\Models\Lead;
use App\Models\SyncAttempt;
use Illuminate\Support\Collection;

/**
 * One summary per client: leads that failed after every try, plus submissions
 * that couldn't be used (no email or phone). The team version adds a hint
 * about where it most likely broke; the client version leaves internals out.
 */
class LeadsFailedNotification extends AlertNotification
{
    /**
     * @param  Collection<int, Lead>  $failed  with landingPage + syncAttempts loaded
     * @param  Collection<int, Lead>  $invalid  with landingPage loaded
     * @param  bool  $engageflowSilent  no EngageFlow webhook for this client lately
     */
    public function __construct(
        public Client $client,
        public Collection $failed,
        public Collection $invalid,
        public bool $engageflowSilent = false,
        public bool $forClient = false,
    ) {}

    public function subject(): string
    {
        $parts = array_filter([
            $this->failed->isNotEmpty() ? $this->failed->count().' failed' : null,
            $this->invalid->isNotEmpty() ? $this->invalid->count().' unusable' : null,
        ]);

        return "{$this->client->name}: ".implode(', ', $parts).' lead(s)';
    }

    public function lines(): array
    {
        return [
            ...$this->failedLines(),
            ...$this->invalidLines(),
        ];
    }

    private function failedLines(): array
    {
        if ($this->failed->isEmpty()) {
            return [];
        }

        $lines = [
            sprintf('%d lead(s) did not reach EngageFlow after %d tries (%s).',
                $this->failed->count(), config('leadsync.max_attempts'), $this->countByPage($this->failed)),
        ];

        if (! $this->forClient) {
            $lines[] = $this->hint();

            if ($this->engageflowSilent) {
                $lines[] = sprintf('Also: no EngageFlow webhook has arrived for this client in the last %d hours. '
                    .'EngageFlow\'s webhook may be switched off, so some of these leads may be in EngageFlow without us hearing about it.',
                    config('leadsync.alerts.engageflow_silent_hours'));
            }
        }

        return [...$lines, ...$this->listed($this->failed, fn (Lead $lead) => $this->failedLeadLine($lead))];
    }

    private function invalidLines(): array
    {
        if ($this->invalid->isEmpty()) {
            return [];
        }

        return [
            sprintf('%d submission(s) had no valid email or phone, so they could not be synced (%s).',
                $this->invalid->count(), $this->countByPage($this->invalid)),
            ...$this->listed($this->invalid, fn (Lead $lead) => sprintf('• %s | %s | submitted %s',
                $this->leadName($lead), $this->pageName($lead), $this->time($lead->created_at))),
        ];
    }

    /** Where it most likely broke, judged from Pabbly's answer to each lead's last try. */
    private function hint(): string
    {
        $last = $this->failed->map(fn (Lead $lead) => $this->lastAttempt($lead))->filter();
        $accepted = $last->filter(fn (SyncAttempt $a) => $a->error === null)->count();

        return match (true) {
            $last->isNotEmpty() && $accepted === $last->count() => 'Where to look: Pabbly accepted every send, but EngageFlow never confirmed these leads. '
                .'Check the Pabbly workflow\'s task history: is it switched on, out of tasks, or is its EngageFlow step failing?',
            $accepted === 0 => 'Where to look: Pabbly did not accept these sends (rejected or unreachable). '
                .'Check the Pabbly webhook URL in the client or landing page settings, and Pabbly\'s status.',
            default => 'Where to look: Pabbly accepted some sends and not others. '
                .'Check the Pabbly task history and the webhook URL.',
        };
    }

    private function failedLeadLine(Lead $lead): string
    {
        $line = sprintf('• %s | %s | %s | %s | submitted %s',
            $this->leadName($lead), $lead->email ?? '-', $lead->phone ?? '-',
            $this->pageName($lead), $this->time($lead->created_at));

        if ($this->forClient) {
            return $line;
        }

        $attempt = $this->lastAttempt($lead);

        return $line.($attempt
            ? sprintf(' | last try %s: %s', $this->time($attempt->sent_at), $attempt->error !== null ? self::safeError($attempt->error, 300) : "Pabbly accepted it (HTTP {$attempt->status_code}).")
            : ' | never sent');
    }

    /** A name typed into a public form may hold a bare domain, which mail apps turn into a link. */
    private function leadName(Lead $lead): string
    {
        return self::neutraliseLinks($lead->name ?? '(no name)');
    }

    /** Automatic pages are named after the address a form posted, so the same applies. */
    private function pageName(Lead $lead): string
    {
        return self::neutraliseLinks($lead->landingPage?->name ?? '(page deleted)');
    }

    /** The newest by time: a manual Retry starts the try numbers again at 1. */
    private function lastAttempt(Lead $lead): ?SyncAttempt
    {
        return $lead->syncAttempts->sortBy([['sent_at', 'desc'], ['id', 'desc']])->first();
    }

    /** "Free Webinar – 3, Masterclass – 1" */
    private function countByPage(Collection $leads): string
    {
        return $leads->groupBy(fn (Lead $lead) => $this->pageName($lead))
            ->map(fn (Collection $group, string $page) => "{$page} – {$group->count()}")
            ->implode(', ');
    }

    private function listed(Collection $leads, callable $format): array
    {
        $max = (int) config('leadsync.alerts.max_leads_listed');
        $lines = $leads->take($max)->map($format)->all();

        if ($leads->count() > $max) {
            $lines[] = '…and '.($leads->count() - $max).' more.';
        }

        return $lines;
    }
}
