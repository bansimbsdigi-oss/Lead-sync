<?php

namespace App\Notifications;

/** "Alerts are working": sent on demand, or daily if switched on. */
class AlertCheckNotification extends AlertNotification
{
    public function __construct(public string $channelName) {}

    public function subject(): string
    {
        return 'Alerts are working';
    }

    public function lines(): array
    {
        return [
            "This is a test from Lead Sync by {$this->channelName}. Nothing is wrong.",
            'If the daily check is on and this message stops arriving, alerts about failed leads are not reaching you either.',
        ];
    }
}
