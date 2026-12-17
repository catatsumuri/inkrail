<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_timezone_does_not_change_stored_timestamps(): void
    {
        config(['app.business_timezone' => 'Asia/Tokyo']);
        $this->travelTo(CarbonImmutable::parse('2026-12-17T04:28:59Z'));

        $user = User::factory()->create()->refresh();

        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertSame('2026-12-17 04:28:59', $user->getRawOriginal('created_at'));
        $this->assertSame('2026-12-17T04:28:59.000000Z', $user->toArray()['created_at']);
        $this->assertSame(
            '2026-12-17 13:28:59 +09:00',
            $user->created_at->setTimezone(config('app.business_timezone'))->format('Y-m-d H:i:s P'),
        );
    }

    public function test_database_connections_use_utc_for_timestamp_conversion(): void
    {
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
        $this->assertSame('+00:00', config('database.connections.mariadb.timezone'));
        $this->assertSame('UTC', config('database.connections.pgsql.timezone'));
    }
}
