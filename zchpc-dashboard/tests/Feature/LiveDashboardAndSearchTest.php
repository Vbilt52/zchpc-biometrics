<?php

namespace Tests\Feature;

use App\Models\AccessEvent;
use App\Models\Door;
use App\Models\Personnel;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveDashboardAndSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_search_returns_categorized_results(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $person = Personnel::create([
            'employee_no' => 'EMP-001',
            'name' => 'John Chimuti',
            'department' => 'Engineering',
            'status' => 'active',
        ]);

        $terminal = Terminal::create([
            'name' => 'Main Gate Reader',
            'ip' => '192.168.60.40',
            'port' => 80,
            'username' => 'admin',
            'password' => '12345',
            'status' => 'online',
        ]);

        AccessEvent::create([
            'event_key' => 'EVT-TEST-001',
            'terminal_id' => $terminal->id,
            'occurred_at' => now(),
            'person_name' => 'John Chimuti',
            'employee_no' => 'EMP-001',
            'major' => 1,
            'minor' => 1,
            'raw_payload' => ['doorNo' => 1],
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('search.live', ['q' => 'Chimuti']));

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('personnel.0.title', 'John Chimuti')
            ->assertJsonPath('events.0.title', 'John Chimuti');

        $deviceResponse = $this->actingAs($admin)
            ->getJson(route('search.live', ['q' => 'Main Gate']));

        $deviceResponse->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('devices.0.title', 'Main Gate Reader');
    }

    public function test_dashboard_live_data_returns_expected_kpis_and_chart(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.live-data'));

        $response->assertOk()
            ->assertJsonStructure([
                'totalTerminals',
                'onlineTerminals',
                'offlineTerminals',
                'controlledDoors',
                'totalPersons',
                'eventsTodayCount',
                'recentEvents',
                'chartDays',
                'chartMax',
                'formattedDateTime',
                'terminalProgress',
                'healthPercent',
                'healthTitle',
                'healthSubtitle',
            ]);
    }

    public function test_executive_dashboard_resolves_high_security_zones_dynamically(): void
    {
        $director = User::factory()->create(['role' => User::ROLE_DIRECTOR]);

        // Create terminals with IDs that do not match the old hardcoded 2/3 assumption.
        $other = Terminal::create([
            'name' => 'Lobby', 'ip' => '192.0.2.10', 'port' => 80,
            'username' => 'admin', 'password' => 'secret', 'status' => 'online',
        ]);
        $serverTerminal = Terminal::create([
            'name' => 'Core Server Room', 'ip' => '192.0.2.11', 'port' => 80,
            'username' => 'admin', 'password' => 'secret', 'status' => 'online',
        ]);
        $upsDoor = Door::create([
            'name' => 'UPS Room Door', 'code' => 'D-UPS', 'terminal_id' => $other->id,
            'door_no' => 4, 'plan_template_no' => '1', 'is_active' => true,
        ]);

        AccessEvent::create([
            'event_key' => 'EVT-SRV-1', 'terminal_id' => $serverTerminal->id,
            'occurred_at' => now(), 'person_name' => 'Admin', 'employee_no' => 'EMP-1',
            'major' => 5, 'minor' => 38, 'raw_payload' => ['doorNo' => 1],
        ]);
        AccessEvent::create([
            'event_key' => 'EVT-UPS-1', 'terminal_id' => $other->id,
            'occurred_at' => now(), 'person_name' => 'Admin', 'employee_no' => 'EMP-1',
            'major' => 5, 'minor' => 38, 'raw_payload' => ['doorNo' => $upsDoor->door_no],
        ]);

        $this->actingAs($director)
            ->get(route('dashboard.executive'))
            ->assertOk()
            ->assertViewHas('serverRoomEntries', 1)
            ->assertViewHas('upsRoomEntries', 1);
    }

    public function test_recent_events_exclude_door_sensor_noise_and_label_fingerprint_and_sensor_accurately(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $terminal = Terminal::create([
            'name' => 'Main Entrance', 'ip' => '192.0.2.90', 'port' => 80,
            'username' => 'admin', 'password' => 'secret', 'status' => 'online',
        ]);
        $person = Personnel::create([
            'employee_no' => 'HPC855', 'name' => 'Prince Sikwehle', 'status' => 'active',
        ]);

        // Door sensor unlock/lock events (minor 21, 22) must not be labeled PIN or Denied.
        $unlock = AccessEvent::create([
            'event_key' => 'EVT-LOCK-21', 'terminal_id' => $terminal->id,
            'occurred_at' => now(), 'major' => 5, 'minor' => 21,
            'raw_payload' => ['doorNo' => 1],
        ]);
        $lock = AccessEvent::create([
            'event_key' => 'EVT-LOCK-22', 'terminal_id' => $terminal->id,
            'occurred_at' => now(), 'major' => 5, 'minor' => 22,
            'raw_payload' => ['doorNo' => 1],
        ]);
        $fp = AccessEvent::create([
            'event_key' => 'EVT-FP-38', 'terminal_id' => $terminal->id,
            'employee_no' => 'HPC855', 'person_name' => 'Prince Sikwehle',
            'occurred_at' => now()->subSecond(), 'major' => 5, 'minor' => 38,
            'raw_payload' => ['doorNo' => 1, 'currentVerifyMode' => 'fingerPrint'],
        ]);

        $this->assertSame('Door Sensor', $unlock->methodLabel());
        $this->assertSame('Info', $unlock->outcomeLabel());
        $this->assertSame('Door Sensor', $lock->methodLabel());
        $this->assertSame('Info', $lock->outcomeLabel());
        $this->assertFalse($lock->isFailedAttempt());

        $this->assertSame('Fingerprint', $fp->methodLabel());
        $this->assertSame('Granted', $fp->outcomeLabel());

        $this->actingAs($admin)
            ->getJson(route('dashboard.live-data'))
            ->assertOk()
            ->assertJsonCount(1, 'recentEvents')
            ->assertJsonPath('recentEvents.0.name', 'Prince Sikwehle')
            ->assertJsonPath('recentEvents.0.method', 'Fingerprint')
            ->assertJsonPath('recentEvents.0.outcome', 'Granted');
    }
}
