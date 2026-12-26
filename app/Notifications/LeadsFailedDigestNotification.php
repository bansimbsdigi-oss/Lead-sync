<?php

namespace App\Notifications;

/**
 * Many clients failing at once usually has one cause (Pabbly or EngageFlow
 * down). One team alert for all of them, instead of one per client, keeps
 * the email send limit for the alerts that matter.
 */
class LeadsFailedDigestNotification extends AlertNotification
{
    /** @param list<array{client: string, failed: int, invalid: int, engageflow_silent: bool}> $rows */
    public function __construct(public array $rows) {}

    public function subject(): string
    {
        $leads = array_sum(array_column($this->rows, 'failed')) + array_sum(array_column($this->rows, 'invalid'));

        return "{$leads} failed or unusable lead(s) across ".count($this->rows).' clients';
    }

    public function lines(): array
    {
        $lines = ['Several clients have new failed leads at once: most likely one shared cause, such as Pabbly '
            .'or EngageFlow being down. Check the newest attempts on the Leads page.'];

        foreach ($this->rows as $row) {
            $parts = array_filter([
                $row['failed'] ? "{$row['failed']} failed" : null,
                $row['invalid'] ? "{$row['invalid']} unusable" : null,
                $row['engageflow_silent'] ? 'no EngageFlow webhook lately' : null,
            ]);
            $lines[] = "• {$row['client']}: ".implode(', ', $parts);
        }

        $lines[] = 'Failed leads can be retried from the Leads page once the cause is fixed.';

        return $lines;
    }
}
