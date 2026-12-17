<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('database-session-timezone')]
class DatabaseSessionTimezoneTest extends TestCase
{
    public function test_laravel_connection_sets_its_session_timezone_to_utc(): void
    {
        $connection = getenv('DB_TIMEZONE_TEST_CONNECTION');

        if ($connection === false || $connection === '') {
            $this->markTestSkipped('Set DB_TIMEZONE_TEST_CONNECTION to run against a live database.');
        }

        [$query, $expected] = match ($connection) {
            'pgsql' => ["SELECT current_setting('TimeZone') AS tz", 'UTC'],
            'mysql', 'mariadb' => ['SELECT @@session.time_zone AS tz', '+00:00'],
            default => $this->fail('DB_TIMEZONE_TEST_CONNECTION must be pgsql, mysql, or mariadb.'),
        };

        $this->assertSame($expected, DB::connection($connection)->selectOne($query)->tz);
    }

    public function test_postgresql_timestamps_tz_represent_the_same_instant_in_both_sessions(): void
    {
        if (getenv('DB_TIMEZONE_TEST_CONNECTION') !== 'pgsql') {
            $this->markTestSkipped('Set DB_TIMEZONE_TEST_CONNECTION=pgsql to test timestampsTz().');
        }

        $connection = DB::connection('pgsql');

        $connection->transaction(function () use ($connection): void {
            $connection->getSchemaBuilder()->create('timezone_test_events', function (Blueprint $table): void {
                $table->temporary();
                $table->timestampsTz();
            });

            $connection->table('timezone_test_events')->insert([
                'created_at' => '2026-12-17 13:28:59+09:00',
            ]);

            $utc = $connection->selectOne('
                SELECT created_at,
                    pg_typeof(created_at)::text AS created_type,
                    pg_typeof(updated_at)::text AS updated_type
                FROM timezone_test_events
            ');

            $this->assertSame('timestamp with time zone', $utc->created_type);
            $this->assertSame('timestamp with time zone', $utc->updated_type);
            $this->assertSame('2026-12-17 04:28:59+00', $utc->created_at);

            $connection->statement("SET LOCAL TIME ZONE 'Asia/Tokyo'");

            $tokyo = $connection->table('timezone_test_events')->value('created_at');

            $this->assertSame('2026-12-17 13:28:59+09', $tokyo);
        });
    }
}
