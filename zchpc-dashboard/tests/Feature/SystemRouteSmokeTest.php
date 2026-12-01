<?php

namespace Tests\Feature;

use App\Models\AccessAuditLog;
use App\Models\AccessEvent;
use App\Models\AccessGroup;
use App\Models\DeviceAlert;
use App\Models\DeviceSyncEvent;
use App\Models\Door;
use App\Models\FingerprintEnrollment;
use App\Models\FingerprintInventory;
use App\Models\FingerprintSync;
use App\Models\PendingTerminalSync;
use App\Models\Personnel;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemRouteSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_authenticated_get_pages_and_exports_render_without_500_errors(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $group = AccessGroup::firstOrFail();

        $terminal = Terminal::create([
            'name' => 'Main Entrance',
            'phase' => 'Phase 1',
            'ip' => '192.0.2.50',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'protocol' => 'http',
            'timeout' => 5,
            'verify_ssl' => false,
            'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(),
            'last_seen_at' => now(),
        ]);

        $secondTerminal = Terminal::create([
            'name' => 'Server Room',
            'phase' => 'Phase 1',
            'ip' => '192.0.2.51',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'protocol' => 'http',
            'timeout' => 5,
            'verify_ssl' => false,
            'status' => Terminal::STATUS_OFFLINE,
        ]);

        $door = Door::create([
            'name' => 'Main Door',
            'code' => 'D-MAIN-01',
            'building' => 'HQ',
            'floor' => 'Ground',
            'zone' => 'Lobby',
            'terminal_id' => $terminal->id,
            'door_no' => 1,
            'plan_template_no' => '1',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $person = Personnel::create([
            'employee_no' => 'HPC900',
            'name' => 'Smoke Test User',
            'job_title' => 'Engineer',
            'user_type' => 'normal',
            'valid_enabled' => true,
            'begin_time' => now()->subDay(),
            'end_time' => now()->addYear(),
            'door_right' => '1',
            'right_plan' => [['doorNo' => 1, 'planTemplateNo' => '1']],
            'access_group_id' => $group->id,
            'department' => $group->name,
            'status' => Personnel::STATUS_ACTIVE,
            'added_at' => now(),
        ]);

        $person->doors()->attach($door->id, [
            'plan_template_no' => '1',
            'granted_by' => $admin->id,
            'granted_by_name' => $admin->name,
            'granted_at' => now(),
        ]);
        $person->terminals()->attach($terminal->id, ['access_allowed' => true, 'sync_status' => 'confirmed', 'synced_at' => now()]);
        $person->terminals()->attach($secondTerminal->id, ['access_allowed' => true, 'sync_status' => 'pending']);

        PendingTerminalSync::create([
            'personnel_id' => $person->id,
            'terminal_id' => $secondTerminal->id,
            'operation' => 'upsert',
            'attempts' => 1,
            'last_error' => 'Offline',
            'next_attempt_at' => now()->addMinute(),
        ]);

        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $terminal->id,
            'device_employee_no' => 'HPC900',
            'slots' => [1],
            'checked_at' => now(),
        ]);

        FingerprintSync::create([
            'personnel_id' => $person->id,
            'terminal_id' => $secondTerminal->id,
            'source_terminal_id' => $terminal->id,
            'source_employee_no' => 'HPC900',
            'target_employee_no' => 'HPC900',
            'status' => 'pending',
            'attempts' => 0,
            'message' => 'Waiting',
            'next_attempt_at' => now(),
        ]);

        FingerprintEnrollment::create([
            'personnel_id' => $person->id,
            'terminal_id' => $terminal->id,
            'terminal_name' => $terminal->name,
            'employee_no' => 'HPC900',
            'person_name' => 'Smoke Test User',
            'finger_id' => 1,
            'status' => FingerprintEnrollment::STATUS_CONFIRMED,
            'confirmed_at' => now(),
        ]);

        AccessEvent::create([
            'event_key' => 'EVT-SMOKE-1',
            'terminal_id' => $terminal->id,
            'employee_no' => 'HPC900',
            'person_name' => 'Smoke Test User',
            'occurred_at' => now(),
            'major' => 5,
            'minor' => 38,
            'raw_payload' => ['doorNo' => 1],
        ]);

        AccessAuditLog::create([
            'action' => 'permission_granted',
            'outcome' => 'success',
            'description' => 'Smoke test audit',
            'subject_type' => 'personnel',
            'subject_id' => $person->id,
            'user_id' => $admin->id,
            'user_name' => $admin->name,
        ]);

        DeviceAlert::create([
            'terminal_id' => $secondTerminal->id,
            'type' => 'offline',
            'severity' => 'warning',
            'title' => 'Server Room offline',
            'message' => 'Device unreachable',
            'occurrences' => 1,
            'first_occurred_at' => now(),
            'last_occurred_at' => now(),
        ]);

        DeviceSyncEvent::create([
            'personnel_id' => $person->id,
            'terminal_id' => $terminal->id,
            'operation' => 'grant',
            'status' => DeviceSyncEvent::STATUS_SUCCESS,
            'message' => 'Confirmed',
        ]);

        $routes = [
            route('dashboard'),
            route('dashboard.live-data'),
            route('dashboard.executive'),
            route('dashboard.hr'),
            route('dashboard.audit'),
            route('personnel.index'),
            route('personnel.create'),
            route('personnel.show', $person),
            route('personnel.edit', $person),
            route('personnel.export'),
            route('personnel.export.word'),
            route('access.index'),
            route('access.users.create'),
            route('access.users.show', $person),
            route('access.users.edit', $person),
            route('access.users.enroll', $person),
            route('access.users.deployed', $person),
            route('access.users.export.csv'),
            route('access.users.export.pdf'),
            route('access.users.export.word'),
            route('access.doors.index'),
            route('access.matrix.index'),
            route('access.matrix.export'),
            route('access.sync.index'),
            route('access.audit.index'),
            route('access.audit.download'),
            route('access-groups.index'),
            route('access-groups.create'),
            route('access-groups.edit', $group),
            route('devices.index'),
            route('devices.statuses'),
            route('devices.alerts.index'),
            route('devices.activity.index'),
            route('devices.activity.export'),
            route('terminals.index'),
            route('terminals.create'),
            route('terminals.edit', $terminal),
            route('events.index'),
            route('events.failed'),
            route('events.export.pdf'),
            route('events.export.word'),
            route('attendance.index'),
            route('attendance.export.csv'),
            route('attendance.export.pdf'),
            route('super-fingerprints.index'),
            route('admin.users.index'),
            route('admin.users.create'),
            route('admin.users.edit', $admin),
            route('account.password.edit'),
            route('search.live', ['q' => 'Smoke']),
        ];

        foreach ($routes as $url) {
            $response = $this->actingAs($admin)->get($url);
            $this->assertTrue(
                $response->isSuccessful(),
                sprintf('Route [%s] returned status %d instead of 2xx.', $url, $response->getStatusCode())
            );
        }
    }
}
