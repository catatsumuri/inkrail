<?php

namespace Tests;

use App\Models\ArticleImage;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A developer's .env may point alerts at a real mailbox or Slack
        // channel. Tests must not depend on, or deliver to, those destinations.
        config([
            'services.alerts.mail_to' => null,
            'services.alerts.slack_webhook_url' => null,
        ]);

        // Seeders store sample images, and tests must not write into the developer's storage.
        Storage::fake(ArticleImage::disk());
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
