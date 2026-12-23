<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class HorizonTest extends TestCase
{
    public function test_metrics_snapshot_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $snapshot = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'horizon:snapshot'));

        $this->assertNotNull($snapshot);
        $this->assertSame('*/5 * * * *', $snapshot->expression);
    }

    public function test_guests_cannot_open_the_dashboard_outside_local(): void
    {
        $this->get('/horizon')->assertForbidden();
    }
}
