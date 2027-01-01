<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum LeadStatus: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    /** Received from a landing page, waiting for the grace period. */
    case Pending = 'pending';

    /** Sent (or tried: see its tries) to Pabbly, waiting for EngageFlow to confirm it. */
    case Sent = 'sent';

    /** Seen in EngageFlow. Done. */
    case Synced = 'synced';

    /** Not confirmed by EngageFlow after the last try. */
    case Failed = 'failed';

    /** Can't be matched (no email and no phone). */
    case Invalid = 'invalid';

    /** Leads the reconcile job still has to look at. */
    public static function open(): array
    {
        return [self::Pending, self::Sent];
    }

    /** Leads an incoming EngageFlow webhook may still confirm (late arrivals included). */
    public static function matchable(): array
    {
        return [self::Pending, self::Sent, self::Failed];
    }

    public function isClosed(): bool
    {
        return ! in_array($this, self::open(), true);
    }

    public function getLabel(): string
    {
        // "Waiting" everywhere in the UI; the stored value stays "pending".
        return $this === self::Pending ? 'Waiting' : ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Sent => 'info',
            self::Synced => 'success',
            self::Failed => 'danger',
            self::Invalid => 'warning',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::Sent => Heroicon::OutlinedPaperAirplane,
            self::Synced => Heroicon::OutlinedCheckCircle,
            self::Failed => Heroicon::OutlinedXCircle,
            self::Invalid => Heroicon::OutlinedExclamationTriangle,
        };
    }

    /** What the status means, in plain words. */
    public function getDescription(): string
    {
        return match ($this) {
            self::Pending => 'Waiting to be checked against EngageFlow, and sent to Pabbly if it is not there.',
            self::Sent => 'Sent (or tried) to Pabbly, waiting for EngageFlow to confirm it.',
            self::Synced => 'Confirmed by EngageFlow. Done.',
            self::Failed => 'EngageFlow did not confirm it after the last try.',
            self::Invalid => 'No usable email or phone, so it is never sent.',
        };
    }
}
