<?php

namespace Tests\Unit;

use App\Enums\LeadStatus;
use App\Enums\WebhookSource;
use App\Models\WebhookLog;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class UiLeadsEnumsTest extends TestCase
{
    #[Test]
    public function every_status_has_a_label_colour_icon_and_meaning(): void
    {
        $expected = [
            'pending' => ['Waiting', 'gray'],
            'sent' => ['Sent', 'info'],
            'synced' => ['Synced', 'success'],
            'failed' => ['Failed', 'danger'],
            'invalid' => ['Invalid', 'warning'],
        ];

        $this->assertSame(array_keys($expected), array_column(LeadStatus::cases(), 'value'));

        foreach (LeadStatus::cases() as $status) {
            $this->assertInstanceOf(HasIcon::class, $status);
            $this->assertInstanceOf(HasDescription::class, $status);
            $this->assertSame($expected[$status->value], [$status->getLabel(), $status->getColor()]);
            $this->assertNotNull($status->getIcon());
            $this->assertNotEmpty($status->getDescription());
            $this->assertStringNotContainsString("\n", $status->getDescription());
        }
    }

    #[Test]
    public function webhook_sources_match_the_model_strings(): void
    {
        $this->assertSame([WebhookLog::SOURCE_LP, WebhookLog::SOURCE_ENGAGEFLOW], array_column(WebhookSource::cases(), 'value'));
        $this->assertSame(['Landing page', 'info'], [WebhookSource::Lp->getLabel(), WebhookSource::Lp->getColor()]);
        $this->assertSame(['EngageFlow', 'success'], [WebhookSource::Engageflow->getLabel(), WebhookSource::Engageflow->getColor()]);
        $this->assertNotNull(WebhookSource::Lp->getIcon());
        $this->assertNotNull(WebhookSource::Engageflow->getIcon());
        $this->assertNull(WebhookSource::tryFrom('something else'));
    }
}
