<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/** One thing that happened to a lead, as listed on "Sync history". */
enum LeadEventType: string implements HasColor, HasIcon, HasLabel
{
    case Received = 'received';

    /** Received, but with no usable email or phone. */
    case Invalid = 'invalid';

    /** Pabbly accepted the lead. */
    case Sent = 'sent';

    /** Pabbly refused it, was not reached, or the send crashed. */
    case SendFailed = 'send_failed';

    /** Confirmed by EngageFlow. */
    case Synced = 'synced';

    /** Given up after the last try. */
    case Failed = 'failed';

    case Retried = 'retried';

    case Deleted = 'deleted';

    public function getLabel(): string
    {
        return match ($this) {
            self::Sent => 'Sent to Pabbly',
            self::SendFailed => 'Send failed',
            default => ucfirst($this->value),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Received, self::Deleted => 'gray',
            self::Sent => 'info',
            self::Synced => 'success',
            self::SendFailed, self::Failed => 'danger',
            self::Invalid, self::Retried => 'warning',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::Received => Heroicon::OutlinedInboxArrowDown,
            self::Invalid => Heroicon::OutlinedExclamationTriangle,
            self::Sent => Heroicon::OutlinedPaperAirplane,
            self::SendFailed => Heroicon::OutlinedExclamationCircle,
            self::Synced => Heroicon::OutlinedCheckCircle,
            self::Failed => Heroicon::OutlinedXCircle,
            self::Retried => Heroicon::OutlinedArrowPath,
            self::Deleted => Heroicon::OutlinedTrash,
        };
    }
}
