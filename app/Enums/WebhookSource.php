<?php

namespace App\Enums;

use App\Models\WebhookLog;
use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * How a webhook log's source is shown. For display only: the model keeps the
 * plain strings (WebhookLog::SOURCE_*), which other code compares.
 */
enum WebhookSource: string implements HasColor, HasIcon, HasLabel
{
    case Lp = WebhookLog::SOURCE_LP;

    case Engageflow = WebhookLog::SOURCE_ENGAGEFLOW;

    public function getLabel(): string
    {
        return match ($this) {
            self::Lp => 'Landing page',
            self::Engageflow => 'EngageFlow',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Lp => 'info',
            self::Engageflow => 'success',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::Lp => Heroicon::OutlinedGlobeAlt,
            self::Engageflow => Heroicon::OutlinedArrowsRightLeft,
        };
    }
}
