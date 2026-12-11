<?php

namespace Tests\Feature;

use App\Models\AccessEvent;
use App\Models\Terminal;
use App\Models\TerminalEventSync;
use App\Models\User;
use App\Services\EventImportService;
use App\Services\TerminalEventSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Shaykhnazar\HikvisionIsapi\Client\DeviceManager;
use Shaykhnazar\HikvisionIsapi\Client\HikvisionClient;
use Tests\TestCase;

class TerminalEventSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function terminal(): Terminal
    {
        return Terminal::create(['name' => 'Entrance', 'phase' => 'Phase 1', 'ip' => '192.0.2.1', 'username' => 'admin', 'password' => 'device-secret']);
    }

    public function test_import_pages_by_actual_count_reuses_search_id_and_deduplicates(): void
    {
        $terminal = $this->terminal();
        $client = Mockery::mock(HikvisionClient::class);
        $manager = Mockery::mock(DeviceManager::class);
        $manager->shouldReceive('device')->with('Entrance')->andReturn($client);
        $searches = [];
        $positions = [];
        $client->shouldReceive('post')->times(4)->andReturnUsing(function ($url, $payload) use (&$searches, &$positions) {
            $condition = $payload['AcsEventCond'];
            $searches[] = $condition['searchID'];
            $positions[] = $condition['searchResultPosition'];
            $position = $condition['searchResultPosition'];

            return ['AcsEvent' => ['responseStatusStrg' => $position === 0 ? 'MORE' : 'OK', 'InfoList' => [[
                'employeeNoString' => '0007', 'name' => 'Prince', 'major' => 5, 'minor' => 38,
                'time' => $position === 0 ? '2026-10-28T08:00:00+02:00' : '2026-10-28T09:00:00+02:00',
            ]]]];
        });
        $importer = new EventImportService($manager);
        $from = Carbon::parse('2026-10-28T00:00:00+02:00');
        $to = $from->copy()->endOfDay();
        $this->assertSame(2, $importer->import($terminal, $from, $to, [])['imported']);
        $this->assertSame(0, $importer->import($terminal, $from, $to, [])['imported']);
        $this->assertDatabaseCount('access_events', 2);
        $this->assertSame([0, 1, 0, 1], $positions);
        $this->assertSame($searches[0], $searches[1]);
        $this->assertNotSame($searches[0], $searches[2]);
        $this->assertSame('2026-10-28 06:00:00', AccessEvent::first()->occurred_at->format('Y-m-d H:i:s'));
    }

    public function test_unrecognized_device_response_cannot_be_marked_complete(): void
    {
        $terminal = $this->terminal();
        $client = Mockery::mock(HikvisionClient::class);
        $manager = Mockery::mock(DeviceManager::class);
        $manager->shouldReceive('device')->andReturn($client);
        $client->shouldReceive('post')->once()->andReturn(['statusString' => 'Invalid Operation']);
        $this->travelTo(Carbon::parse('2026-10-28T12:00:00Z'));
        (new TerminalEventSyncService(new EventImportService($manager)))->sync($terminal);
        $state = TerminalEventSync::firstOrFail();
        $this->assertNull($state->through_at);
        $this->assertNotNull($state->last_error);
    }

    public function test_failed_window_keeps_checkpoint_and_next_run_retries_with_overlap(): void
    {
        $this->travelTo(Carbon::parse('2026-10-28T12:00:00Z'));
        $terminal = $this->terminal();
        $state = TerminalEventSync::create(['terminal_id' => $terminal->id, 'started_at' => '2026-10-27 22:00:00', 'through_at' => '2026-10-28 11:55:00']);
        $importer = Mockery::mock(EventImportService::class);
        $importer->shouldReceive('import')->once()->andThrow(new \RuntimeException('cURL error 7'));
        (new TerminalEventSyncService($importer))->sync($terminal);
        $this->assertSame('2026-10-28 11:55:00', $state->fresh()->through_at->toDateTimeString());
        $this->assertNotNull($state->fresh()->last_error);
        $retry = Mockery::mock(EventImportService::class);
        $retry->shouldReceive('import')->once()->withArgs(function ($device, $from, $to) {
            return $from->toDateTimeString() === '2026-10-28 11:53:00' && $to->toDateTimeString() === '2026-10-28 11:59:50';
        })->andReturn(['imported' => 1, 'updated' => 1, 'truncated' => false]);
        (new TerminalEventSyncService($retry))->sync($terminal);
        $this->assertSame('2026-10-28 11:59:50', $state->fresh()->through_at->toDateTimeString());
        $this->assertNull($state->fresh()->last_error);
    }

    public function test_truncated_window_does_not_advance_checkpoint(): void
    {
        $this->travelTo(Carbon::parse('2026-10-28T12:00:00Z'));
        $terminal = $this->terminal();
        $importer = Mockery::mock(EventImportService::class);
        $importer->shouldReceive('import')->times(12)->andReturn(['imported' => 5000, 'updated' => 0, 'truncated' => true]);
        (new TerminalEventSyncService($importer))->sync($terminal);
        $this->assertNull(TerminalEventSync::first()->through_at);
        $this->assertNotNull(TerminalEventSync::first()->last_error);
    }

    public function test_monitoring_shows_sync_status_and_prince_example(): void
    {
        $this->terminal();
        $this->actingAs(User::factory()->create())->get('/events')
            ->assertOk()->assertSee('Waiting for first collection')->assertSee('Prince');
    }

    public function test_import_resolves_unknown_device_user_name_from_terminal(): void
    {
        $terminal = $this->terminal();
        $client = Mockery::mock(HikvisionClient::class);
        $client->shouldReceive('post')->once()
            ->with('/ISAPI/AccessControl/AcsEvent', Mockery::any())
            ->andReturn(['AcsEvent' => [
                'responseStatusStrg' => 'OK',
                'InfoList' => [[
                    'major' => 5,
                    'minor' => 38,
                    'time' => '2026-12-11T10:10:33+02:00',
                    'employeeNoString' => '181',
                    'currentVerifyMode' => 'fingerPrint',
                ]],
            ]]);
        $client->shouldReceive('post')->once()
            ->with('/ISAPI/AccessControl/UserInfo/Search?format=json', Mockery::on(function (array $payload): bool {
                return ($payload['UserInfoSearchCond']['EmployeeNoList'][0]['employeeNo'] ?? null) === '181';
            }))
            ->andReturn(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'UserInfo' => [['employeeNo' => '181', 'name' => 'Moila']],
            ]]);

        $manager = Mockery::mock(DeviceManager::class);
        $manager->shouldReceive('device')->with('Entrance')->andReturn($client);

        $result = (new EventImportService($manager))->import(
            $terminal,
            Carbon::parse('2026-12-11 08:00:00Z'),
            Carbon::parse('2026-12-11 09:00:00Z'),
            [],
        );

        $this->assertSame(1, $result['imported']);
        $event = AccessEvent::first();
        $this->assertSame('181', $event->employee_no);
        $this->assertSame('Moila', $event->person_name);
        $this->assertSame('Moila', $event->displayName());
    }

    public function test_remote_unlock_minor_27_displays_remote_unlock_instead_of_unknown_person(): void
    {
        $terminal = $this->terminal();
        $event = AccessEvent::create([
            'terminal_id' => $terminal->id,
            'event_key' => 'remote-unlock-test',
            'employee_no' => '',
            'person_name' => null,
            'occurred_at' => now(),
            'major' => 5,
            'minor' => 27,
            'verify_mode' => '0',
            'event_type' => null,
            'raw_payload' => ['major' => 5, 'minor' => 27],
        ]);

        $this->assertSame('Remote Unlock', $event->displayName());
        $this->assertSame('Remote Unlock', $event->methodLabel());
        $this->assertSame('Granted', $event->outcomeLabel());
    }

    public function test_resolve_names_command_backfills_from_device(): void
    {
        $terminal = $this->terminal();
        $event = AccessEvent::create([
            'terminal_id' => $terminal->id,
            'event_key' => 'backfill-181',
            'employee_no' => '181',
            'person_name' => null,
            'occurred_at' => now(),
            'major' => 5,
            'minor' => 38,
            'verify_mode' => 'fingerPrint',
            'event_type' => null,
            'raw_payload' => ['major' => 5, 'minor' => 38, 'employeeNoString' => '181'],
        ]);

        $client = Mockery::mock(HikvisionClient::class);
        $client->shouldReceive('post')->once()
            ->with('/ISAPI/AccessControl/UserInfo/Search?format=json', Mockery::any())
            ->andReturn(['UserInfoSearch' => [
                'responseStatusStrg' => 'OK',
                'UserInfo' => [['employeeNo' => '181', 'name' => 'Moila']],
            ]]);

        $manager = Mockery::mock(DeviceManager::class);
        $manager->shouldReceive('device')->with('Entrance')->andReturn($client);
        $this->app->instance(DeviceManager::class, $manager);

        $this->artisan('events:resolve-names')
            ->assertExitCode(0);

        $this->assertSame('Moila', $event->fresh()->person_name);
        $this->assertSame('Moila', $event->fresh()->displayName());
    }
}
