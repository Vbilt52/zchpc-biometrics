<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccessSyncJob;
use App\Models\AccessAuditLog;
use App\Models\AccessEvent;
use App\Models\AccessGroup;
use App\Models\DeviceSyncEvent;
use App\Models\Door;
use App\Models\FingerprintInventory;
use App\Models\FingerprintSync;
use App\Models\PendingTerminalSync;
use App\Models\Personnel;
use App\Models\Terminal;
use App\Models\User;
use App\Services\DeviceClientFactory;
use App\Services\DeviceHealthService;
use App\Services\DoorAccessService;
use App\Services\FingerprintEnrollmentService;
use App\Services\FingerprintInventoryService;
use App\Services\FingerprintSyncService;
use App\Services\NetworkReachability;
use App\Services\PendingTerminalSyncService;
use App\Services\TerminalPersonImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Shaykhnazar\HikvisionIsapi\Client\DeviceManager;
use Shaykhnazar\HikvisionIsapi\Client\HikvisionClient;
use Tests\TestCase;

class AccessDoorPermissionTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, array<string, mixed>>> */
    private array $deviceRecords = [];

    /** @var list<array{terminal: int, data: array<string, mixed>}> */
    private array $writes = [];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function terminal(string $name, string $status = 'online'): Terminal
    {
        return Terminal::create([
            'name' => $name, 'phase' => 'Phase 1', 'ip' => '192.0.2.'.random_int(10, 250),
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => $status,
        ]);
    }

    private function person(array $overrides = []): Personnel
    {
        return Personnel::create(array_merge([
            'employee_no' => 'EMP-01', 'name' => 'Prince', 'user_type' => 'normal',
            'valid_enabled' => true, 'begin_time' => now()->subDay(), 'end_time' => now()->addYear(),
            'door_right' => '1', 'right_plan' => [['doorNo' => 1, 'planTemplateNo' => '1']],
            'access_group_id' => AccessGroup::first()->id, 'status' => Personnel::STATUS_ACTIVE,
        ], $overrides));
    }

    private function door(Terminal $terminal, int $channel, string $name): Door
    {
        return Door::create([
            'name' => $name, 'code' => 'D-'.strtoupper(substr(md5($name.$terminal->id.$channel), 0, 6)),
            'building' => 'HQ', 'floor' => 'Ground floor', 'zone' => 'Test zone',
            'terminal_id' => $terminal->id, 'door_no' => $channel, 'plan_template_no' => '1',
            'is_active' => true, 'sort_order' => 1,
        ]);
    }

    /** @param list<Terminal> $online @param list<Terminal> $offline */
    private function connect(array $online, array $offline = []): void
    {
        $manager = Mockery::mock(DeviceManager::class);

        foreach ($offline as $terminal) {
            $manager->shouldReceive('device')->with($terminal->name)->andThrow(new \RuntimeException('Connection refused'));
        }

        foreach ($online as $terminal) {
            $client = Mockery::mock(HikvisionClient::class);

            $client->shouldReceive('post')
                ->with('/ISAPI/AccessControl/UserInfo/Search', Mockery::type('array'))
                ->andReturnUsing(function (string $path, array $payload) use ($terminal): array {
                    $cond = $payload['UserInfoSearchCond'] ?? [];
                    if (isset($cond['EmployeeNoList'][0]['employeeNo'])) {
                        $id = $cond['EmployeeNoList'][0]['employeeNo'];
                        $record = $this->deviceRecords[$terminal->id][$id] ?? null;

                        return ['UserInfoSearch' => [
                            'responseStatusStrg' => $record ? 'OK' : 'NO MATCH',
                            'totalMatches' => $record ? 1 : 0,
                            'UserInfo' => $record ? [$record] : [],
                        ]];
                    }

                    $all = array_values($this->deviceRecords[$terminal->id] ?? []);

                    return ['UserInfoSearch' => [
                        'responseStatusStrg' => $all !== [] ? 'OK' : 'NO MATCH',
                        'totalMatches' => count($all),
                        'UserInfo' => $all,
                    ]];
                });

            $client->shouldReceive('post')
                ->with('/ISAPI/AccessControl/UserInfo/Record', Mockery::type('array'))
                ->andReturnUsing(fn (string $path, array $payload): array => $this->write($terminal, $payload));

            $client->shouldReceive('put')
                ->with('/ISAPI/AccessControl/UserInfo/Modify', Mockery::type('array'))
                ->andReturnUsing(fn (string $path, array $payload): array => $this->write($terminal, $payload));

            $manager->shouldReceive('device')->with($terminal->name)->andReturn($client);
        }

        $this->app->instance(DeviceManager::class, $manager);
        $this->app->forgetInstance(PendingTerminalSyncService::class);
        $this->app->forgetInstance(DoorAccessService::class);
        $this->app->forgetInstance(TerminalPersonImportService::class);
    }

    private function write(Terminal $terminal, array $payload): array
    {
        $data = $payload['UserInfo'];
        $this->writes[] = ['terminal' => $terminal->id, 'data' => $data];
        $existing = $this->deviceRecords[$terminal->id][$data['employeeNo']] ?? [];
        $this->deviceRecords[$terminal->id][$data['employeeNo']] = array_merge($existing, $data);

        return ['statusCode' => 1, 'statusString' => 'OK'];
    }

    /** @return list<array<string, mixed>> */
    private function writesFor(Terminal $terminal): array
    {
        return array_values(array_map(
            fn (array $write): array => $write['data'],
            array_filter($this->writes, fn (array $write): bool => $write['terminal'] === $terminal->id),
        ));
    }

    public function test_granting_a_door_writes_only_its_controller_and_updates_its_plan(): void
    {
        $admin = User::factory()->create();
        $main = $this->terminal('Main Entrance');
        $server = $this->terminal('Server Room');
        $person = $this->person();
        $mainDoor = $this->door($main, 1, 'Main Entrance');
        $serverDoorA = $this->door($server, 1, 'Server Room');
        $serverDoorB = $this->door($server, 2, 'Server Cage');

        $this->connect([$main, $server]);
        $access = $this->app->make(DoorAccessService::class);

        $result = $access->grant($person, [$mainDoor->id], $admin);
        $this->assertSame(1, $result['synced']);
        $this->assertSame(0, $result['pending']);
        $mainWrites = $this->writesFor($main);
        $this->assertCount(1, $mainWrites);
        $this->assertSame('1', $mainWrites[0]['doorRight']);
        $this->assertSame([['doorNo' => 1, 'planTemplateNo' => '1']], $mainWrites[0]['RightPlan']);

        // A door on another controller must not cause a write to the first one.
        $access->grant($person, [$serverDoorA->id], $admin);
        $this->assertCount(1, $this->writesFor($main));
        $this->assertCount(1, $this->writesFor($server));

        $access->grant($person, [$serverDoorB->id], $admin);
        $this->assertCount(1, $this->writesFor($main));
        $serverWrites = $this->writesFor($server);
        $this->assertCount(2, $serverWrites);
        $this->assertSame('1,2', $serverWrites[1]['doorRight']);
        $this->assertSame([1, 2], array_column($serverWrites[1]['RightPlan'], 'doorNo'));
        $this->assertSame(3, $person->doors()->count());
        $this->assertTrue((bool) $person->terminals()->whereKey($server->id)->first()->pivot->access_allowed);
    }

    public function test_revoking_one_door_keeps_the_other_and_the_last_door_revokes_the_controller(): void
    {
        $admin = User::factory()->create();
        $terminal = $this->terminal('Server Room');
        $person = $this->person();
        $doorA = $this->door($terminal, 1, 'Server Room');
        $doorB = $this->door($terminal, 2, 'Server Cage');

        $this->connect([$terminal]);
        $access = $this->app->make(DoorAccessService::class);
        $access->grant($person, [$doorA->id, $doorB->id], $admin);

        $access->revoke($person, [$doorA->id], $admin);
        $writes = $this->writesFor($terminal);
        $afterFirstRevoke = $writes[count($writes) - 1];
        $this->assertSame('2', $afterFirstRevoke['doorRight']);
        $this->assertSame([2], array_column($afterFirstRevoke['RightPlan'], 'doorNo'));
        $this->assertTrue((bool) $person->terminals()->whereKey($terminal->id)->first()->pivot->access_allowed);
        $this->assertSame(1, $person->doors()->count());

        $access->revoke($person, [$doorB->id], $admin);
        $writes = $this->writesFor($terminal);
        $afterLastRevoke = $writes[count($writes) - 1];
        $this->assertSame('blackList', $afterLastRevoke['userType']);
        $this->assertArrayNotHasKey('RightPlan', $afterLastRevoke);
        $this->assertFalse((bool) $person->terminals()->whereKey($terminal->id)->first()->pivot->access_allowed);
        $this->assertSame(0, $person->doors()->count());
    }

    public function test_an_offline_controller_stays_pending_and_is_confirmed_after_retry(): void
    {
        $admin = User::factory()->create();
        $terminal = $this->terminal('Server Room', 'offline');
        $person = $this->person();
        $door = $this->door($terminal, 1, 'Server Room');

        $this->connect([], [$terminal]);
        $result = $this->app->make(DoorAccessService::class)->grant($person, [$door->id], $admin);

        $this->assertSame(0, $result['synced']);
        $this->assertSame(1, $result['pending']);
        $this->assertDatabaseHas('pending_terminal_syncs', ['personnel_id' => $person->id, 'terminal_id' => $terminal->id]);
        $this->assertSame('pending', $person->terminals()->whereKey($terminal->id)->first()->pivot->sync_status);
        $this->assertSame(1, $person->doors()->count());

        $states = $this->app->make(DoorAccessService::class)->controllerStates($person);
        $this->assertSame('Pending synchronization', $states[0]['label']);
        $this->assertDatabaseHas('device_sync_events', [
            'personnel_id' => $person->id, 'terminal_id' => $terminal->id, 'status' => DeviceSyncEvent::STATUS_FAILED,
        ]);

        // The controller comes back: a manual sync confirms the queued grant.
        $this->connect([$terminal]);
        $retry = $this->app->make(DoorAccessService::class)->syncPersonnel($person, $admin);

        $this->assertSame(1, $retry['synced']);
        $this->assertSame(0, $retry['pending']);
        $this->assertDatabaseMissing('pending_terminal_syncs', ['personnel_id' => $person->id, 'terminal_id' => $terminal->id]);
        $this->assertSame('confirmed', $person->terminals()->whereKey($terminal->id)->first()->pivot->sync_status);
        $this->assertSame('normal', $this->deviceRecords[$terminal->id]['EMP-01']['userType']);
        $this->assertDatabaseHas('device_sync_events', [
            'personnel_id' => $person->id, 'terminal_id' => $terminal->id, 'status' => DeviceSyncEvent::STATUS_SUCCESS,
        ]);
    }

    public function test_suspending_and_reactivating_preserves_door_grants(): void
    {
        $admin = User::factory()->create();
        $terminal = $this->terminal('Main Entrance');
        $person = $this->person();
        $door = $this->door($terminal, 1, 'Main Entrance');

        $this->connect([$terminal]);
        $access = $this->app->make(DoorAccessService::class);
        $access->grant($person, [$door->id], $admin);

        $access->suspend($person, $admin);
        $writes = $this->writesFor($terminal);
        $this->assertSame('blackList', $writes[count($writes) - 1]['userType']);
        $this->assertSame(Personnel::STATUS_SUSPENDED, $person->fresh()->status);
        $this->assertSame(1, $person->doors()->count(), 'Suspension must retain the door grant for reactivation.');
        $this->assertFalse((bool) $person->terminals()->whereKey($terminal->id)->first()->pivot->access_allowed);

        $access->reactivate($person, $admin);
        $writes = $this->writesFor($terminal);
        $last = $writes[count($writes) - 1];
        $this->assertSame('normal', $last['userType']);
        $this->assertSame('1', $last['doorRight']);
        $this->assertSame(Personnel::STATUS_ACTIVE, $person->fresh()->status);
        $this->assertSame(1, $person->doors()->count());
        $this->assertTrue((bool) $person->terminals()->whereKey($terminal->id)->first()->pivot->access_allowed);
    }

    public function test_operators_can_view_but_cannot_change_permissions(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $terminal = $this->terminal('Main Entrance');
        $person = $this->person();
        $door = $this->door($terminal, 1, 'Main Entrance');

        $this->actingAs($operator)->get(route('access.index'))->assertOk();
        $this->actingAs($operator)->get(route('access.matrix.index'))->assertOk();
        $this->actingAs($operator)->get(route('access.users.show', $person))->assertOk();
        $this->actingAs($operator)->get(route('access.audit.index'))->assertForbidden();

        $this->actingAs($operator)->post(route('access.users.doors.grant', $person), [
            'door_ids' => [$door->id], 'confirm' => 1,
        ])->assertForbidden();

        $this->actingAs($operator)->post(route('access.users.suspend', $person), ['confirm' => 1])->assertForbidden();
        $this->assertSame(0, $person->doors()->count());

        auth()->logout();
        $this->get(route('access.index'))->assertRedirect(route('login'));
    }

    public function test_imported_terminal_person_receives_door_grant_and_can_add_or_remove_other_doors(): void
    {
        $admin = User::factory()->create();
        $main = $this->terminal('Main Entrance');
        $server = $this->terminal('Server Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');
        $serverDoor = $this->door($server, 1, 'Server Room');

        // Person added directly on Main Entrance without validity dates (Valid.enable = false).
        $this->deviceRecords[$main->id]['EMP-900'] = [
            'employeeNo' => 'EMP-900',
            'name' => 'Terminal Added User',
            'userType' => 'normal',
            'Valid' => ['enable' => false],
            'doorRight' => '1',
            'RightPlan' => [['doorNo' => 1, 'planTemplateNo' => '1']],
        ];

        $this->connect([$main, $server]);

        // Import from Main Entrance via the Access module redirect.
        $this->actingAs($admin)
            ->post(route('personnel.import', $main), ['redirect_to' => 'access'])
            ->assertRedirect(route('access.index'))
            ->assertSessionHas('success');

        $person = Personnel::where('employee_no', 'EMP-900')->firstOrFail();
        $this->assertNotNull($person->begin_time);
        $this->assertNotNull($person->end_time);
        $this->assertSame([$mainDoor->id], $person->doors()->pluck('doors.id')->all());

        $this->actingAs($admin)->get(route('access.index'))->assertOk()->assertSee('Import from Device');
        $this->actingAs($admin)->get(route('access.users.show', $person))->assertOk()->assertSee('Save &amp; sync door permissions', false);
        $this->actingAs($admin)->get(route('personnel.show', $person))->assertOk()->assertSee('Add / Remove Door Permissions');

        // Add Server Room while keeping Main Entrance, via unified sync endpoint.
        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), [
                'door_ids' => [$mainDoor->id, $serverDoor->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertEqualsCanonicalizing([$mainDoor->id, $serverDoor->id], $person->doors()->pluck('doors.id')->all());
        $this->assertSame('normal', $this->deviceRecords[$server->id]['EMP-900']['userType']);
        $this->assertSame('1', $this->deviceRecords[$server->id]['EMP-900']['doorRight']);
        $this->assertSame('confirmed', $person->terminals()->whereKey($server->id)->first()->pivot->sync_status);

        // Remove Main Entrance while keeping Server Room.
        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), [
                'door_ids' => [$serverDoor->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame([$serverDoor->id], $person->doors()->pluck('doors.id')->all());
        $this->assertSame('blackList', $this->deviceRecords[$main->id]['EMP-900']['userType']);
        $this->assertFalse((bool) $person->terminals()->whereKey($main->id)->first()->pivot->access_allowed);
        $this->assertTrue((bool) $person->terminals()->whereKey($server->id)->first()->pivot->access_allowed);
    }

    public function test_editing_devices_in_personnel_module_syncs_door_grants_and_controllers(): void
    {
        $admin = User::factory()->create();
        $main = $this->terminal('Main Entrance');
        $server = $this->terminal('Server Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');
        $serverDoor = $this->door($server, 1, 'Server Room');

        $person = $this->person(['access_group_id' => AccessGroup::first()->id]);
        $person->doors()->attach($mainDoor->id, ['granted_at' => now()]);
        $person->terminals()->attach($main->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);
        $this->deviceRecords[$main->id]['EMP-01'] = ['employeeNo' => 'EMP-01', 'name' => 'Prince', 'userType' => 'normal'];

        $this->connect([$main, $server]);

        // Uncheck Main Entrance and check Server Room via PersonnelController::update.
        $this->actingAs($admin)->put(route('personnel.update', $person), [
            'employee_no' => $person->employee_no,
            'name' => 'Prince',
            'user_type' => 'normal',
            'valid_enabled' => '1',
            'begin_time' => '2026-10-01T08:00',
            'end_time' => '2027-10-01T18:00',
            'access_group_id' => $person->access_group_id,
            'door_right' => '1',
            'terminal_ids' => [$server->id],
        ])->assertRedirect(route('personnel.index'))->assertSessionHasNoErrors();

        $this->assertSame([$serverDoor->id], $person->doors()->pluck('doors.id')->all());
        $this->assertSame('normal', $this->deviceRecords[$server->id]['EMP-01']['userType']);
        $this->assertSame('1', $this->deviceRecords[$server->id]['EMP-01']['doorRight']);
        $this->assertSame('blackList', $this->deviceRecords[$main->id]['EMP-01']['userType']);
        $this->assertDatabaseCount('pending_terminal_syncs', 0);
    }

    public function test_access_sync_controller_retries_pending_and_selected_users_immediately(): void
    {
        $admin = User::factory()->create();
        $terminal = $this->terminal('Server Room');
        $door = $this->door($terminal, 1, 'Server Room');
        $person = $this->person();

        $this->connect([], [$terminal]);
        $this->app->make(DoorAccessService::class)->grant($person, [$door->id], $admin);
        $this->assertDatabaseCount('pending_terminal_syncs', 1);

        // Controller comes back online; retrying pending from AccessSyncController confirms immediately.
        $this->connect([$terminal]);
        $this->actingAs($admin)
            ->post(route('access.sync.store'), ['scope' => 'pending'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('pending_terminal_syncs', 0);
        $this->assertSame('confirmed', $person->terminals()->whereKey($terminal->id)->first()->pivot->sync_status);
        $this->assertSame('normal', $this->deviceRecords[$terminal->id]['EMP-01']['userType']);
    }

    /**
     * Full E2E: grant → device write → read-back confirms RightPlan, doorRight, userType, and validity.
     * This exercises the complete verification path in writeCurrentAssignment().
     */
    public function test_grant_writes_and_device_read_back_confirms_all_access_fields(): void
    {
        $admin = User::factory()->create();
        $terminal = $this->terminal('Main Entrance');
        $doorA = $this->door($terminal, 1, 'Reception');
        $doorB = $this->door($terminal, 2, 'Side Gate');
        $person = $this->person(['employee_no' => 'EMP-999']);

        $this->connect([$terminal]);
        $access = $this->app->make(DoorAccessService::class);

        // Grant the first door and confirm device received the correct payload.
        $result = $access->grant($person, [$doorA->id], $admin);
        $this->assertSame(1, $result['synced']);
        $this->assertSame(0, $result['pending']);

        $record = $this->deviceRecords[$terminal->id]['EMP-999'];
        $this->assertSame('normal', $record['userType'], 'Device must confirm userType=normal after grant.');
        $this->assertSame('1', $record['doorRight'], 'Device must echo back the correct doorRight channel.');
        $this->assertSame([['doorNo' => 1, 'planTemplateNo' => '1']], $record['RightPlan'],
            'Device must echo back the correct RightPlan entry.');
        $this->assertTrue($record['Valid']['enable'], 'Device must echo Valid.enable=true after grant.');
        $this->assertSame('confirmed', $person->terminals()->whereKey($terminal->id)->first()->pivot->sync_status,
            'personnel_terminals.sync_status must be confirmed after successful write+read-back.');

        // Grant the second door: device must now show both channels.
        $access->grant($person, [$doorB->id], $admin);
        $record = $this->deviceRecords[$terminal->id]['EMP-999'];
        $this->assertSame('1,2', $record['doorRight'], 'Both door channels must be echoed after second grant.');
        $this->assertEqualsCanonicalizing([1, 2], array_column($record['RightPlan'], 'doorNo'),
            'RightPlan must list both door numbers.');

        // Revoke door A: device must show only door B remaining.
        $access->revoke($person, [$doorA->id], $admin);
        $record = $this->deviceRecords[$terminal->id]['EMP-999'];
        $this->assertSame('2', $record['doorRight'], 'Only remaining door channel should be echoed after partial revoke.');
        $this->assertSame([2], array_column($record['RightPlan'], 'doorNo'));

        // Revoke all: device user must be blacklisted, controller row access_allowed=false.
        $access->revoke($person, [$doorB->id], $admin);
        $record = $this->deviceRecords[$terminal->id]['EMP-999'];
        $this->assertSame('blackList', $record['userType'], 'Full revoke must set userType=blackList on device.');
        $this->assertFalse((bool) $person->terminals()->whereKey($terminal->id)->first()->pivot->access_allowed,
            'access_allowed must be false after all doors revoked.');
        $this->assertSame(0, $person->doors()->count(), 'No door grants must remain after full revoke.');
    }

    /**
     * syncDoors (PUT /access/users/{person}/doors): adding and removing doors in a single call
     * must write exactly the reconciled set to the device and confirm sync_status=confirmed.
     */
    public function test_sync_doors_reconciles_adds_and_removes_in_one_call(): void
    {
        $admin = User::factory()->create();
        $main = $this->terminal('Main Entrance');
        $server = $this->terminal('Server Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');
        $serverDoor = $this->door($server, 1, 'Server Room');
        $person = $this->person(['employee_no' => 'EMP-500']);

        $this->connect([$main, $server]);
        $access = $this->app->make(DoorAccessService::class);

        // Start with Main Entrance only.
        $access->grant($person, [$mainDoor->id], $admin);
        $this->assertSame('confirmed', $person->terminals()->whereKey($main->id)->first()->pivot->sync_status);

        // Via syncDoors: swap to Server Room only (removes Main, adds Server).
        // Both affected controllers (Main revoke + Server grant) must be confirmed in-line.
        $result = $access->syncDoors($person, [$serverDoor->id], $admin);
        $this->assertSame(2, $result['synced'], 'Both controllers (revoke Main + grant Server) must be confirmed immediately.');
        $this->assertSame(0, $result['pending']);

        // Server Room device record confirmed with correct access.
        $serverRecord = $this->deviceRecords[$server->id]['EMP-500'];
        $this->assertSame('normal', $serverRecord['userType']);
        $this->assertSame('1', $serverRecord['doorRight']);
        $this->assertSame([['doorNo' => 1, 'planTemplateNo' => '1']], $serverRecord['RightPlan']);
        $this->assertSame('confirmed', $person->terminals()->whereKey($server->id)->first()->pivot->sync_status);

        // Main Entrance must have been revoked on the device (blackList).
        $mainRecord = $this->deviceRecords[$main->id]['EMP-500'];
        $this->assertSame('blackList', $mainRecord['userType'], 'Main Entrance must be revoked on device after syncDoors removes it.');
        $this->assertFalse((bool) $person->terminals()->whereKey($main->id)->first()->pivot->access_allowed);

        // Door grants reconciled correctly.
        $this->assertSame([$serverDoor->id], $person->doors()->pluck('doors.id')->all());
    }

    public function test_pending_sync_automatically_dispatches_and_confirms_when_terminal_comes_online(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();

        $admin = User::factory()->create();
        $terminal = $this->terminal('Server Room', 'offline');
        $door = $this->door($terminal, 1, 'Server Room');
        $person = $this->person(['employee_no' => 'EMP-777']);

        $this->connect([], [$terminal]);
        $result = $this->app->make(DoorAccessService::class)->grant($person, [$door->id], $admin);

        $this->assertSame(0, $result['synced']);
        $this->assertSame(1, $result['pending']);
        Queue::assertPushed(ProcessAccessSyncJob::class);

        // Simulate exponential backoff pushing next_attempt_at into the future.
        PendingTerminalSync::query()->update(['next_attempt_at' => now()->addMinutes(10)]);

        // Terminal comes back online and health check detects the transition.
        $this->connect([$terminal]);
        $client = $this->app->make(DeviceManager::class)->device($terminal->name);
        $client->shouldReceive('get')
            ->with('/ISAPI/System/deviceInfo')
            ->andReturn(['DeviceInfo' => ['model' => 'DS-K1T341AMF']]);

        $reachability = Mockery::mock(NetworkReachability::class);
        $reachability->shouldReceive('probe')->andReturn(['reachable' => true, 'latency_ms' => 5, 'error' => null]);
        $this->app->instance(NetworkReachability::class, $reachability);

        $healthOutcome = $this->app->make(DeviceHealthService::class)->check($terminal, 'scheduled');
        $this->assertTrue($healthOutcome['ok']);

        // Pending syncs for that terminal are immediately due and a sync job is queued.
        $pending = PendingTerminalSync::where('terminal_id', $terminal->id)->firstOrFail();
        $this->assertTrue($pending->next_attempt_at->lte(now()));
        Queue::assertPushed(ProcessAccessSyncJob::class, 2);

        // Running the queued job confirms access on the controller automatically.
        (new ProcessAccessSyncJob)->handle($this->app->make(PendingTerminalSyncService::class));

        $this->assertDatabaseCount('pending_terminal_syncs', 0);
        $this->assertSame('confirmed', $person->terminals()->whereKey($terminal->id)->first()->pivot->sync_status);
        $this->assertSame('normal', $this->deviceRecords[$terminal->id]['EMP-777']['userType']);
        $this->assertSame('1', $this->deviceRecords[$terminal->id]['EMP-777']['doorRight']);
        $this->assertSame([['doorNo' => 1, 'planTemplateNo' => '1']], $this->deviceRecords[$terminal->id]['EMP-777']['RightPlan']);
    }

    public function test_granting_other_doors_queues_fingerprint_transfers_and_access_show_renders_with_full_history(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();

        $admin = User::factory()->create();
        $ups = $this->terminal('UPS Room');
        $main = $this->terminal('Main Entrance');
        $upsDoor = $this->door($ups, 1, 'UPS Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');

        $person = $this->person(['employee_no' => 'HPC855', 'name' => 'Prince Sikwehle']);
        $person->doors()->attach($upsDoor->id, ['granted_at' => now()]);
        $person->terminals()->attach($ups->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);

        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $ups->id,
            'device_employee_no' => 'HPC855',
            'slots' => [1],
            'checked_at' => now(),
        ]);

        AccessEvent::create([
            'event_key' => 'EVT-HPC855-1',
            'terminal_id' => $ups->id,
            'employee_no' => 'HPC855',
            'person_name' => 'Prince Sikwehle',
            'occurred_at' => now(),
            'major' => 5,
            'minor' => 38,
            'raw_payload' => ['doorNo' => 1],
        ]);

        AccessAuditLog::create([
            'action' => 'permission_granted',
            'outcome' => 'success',
            'description' => 'Granted UPS Room',
            'subject_type' => 'personnel',
            'subject_id' => $person->id,
            'user_id' => $admin->id,
            'user_name' => $admin->name,
        ]);

        $this->connect([$ups, $main]);

        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), [
                'door_ids' => [$upsDoor->id, $mainDoor->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('fingerprint_syncs', [
            'personnel_id' => $person->id,
            'terminal_id' => $main->id,
            'source_terminal_id' => $ups->id,
            'source_employee_no' => 'HPC855',
            'status' => 'pending',
        ]);
        Queue::assertPushed(ProcessAccessSyncJob::class);

        $this->actingAs($admin)
            ->get(route('access.users.show', $person))
            ->assertOk()
            ->assertSee('Prince Sikwehle')
            ->assertSee('Main Entrance')
            ->assertSee('UPS Room')
            ->assertSee('Fingerprint sync pending');
    }

    public function test_queue_all_missing_queues_fingerprint_transfers_for_existing_confirmed_users_and_surfaces_warning(): void
    {
        $ups = $this->terminal('UPS Room');
        $main = $this->terminal('Main Entrance');
        $upsDoor = $this->door($ups, 1, 'UPS Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');

        $person = $this->person(['employee_no' => 'HPC855', 'name' => 'Prince Sikwehle']);
        $person->doors()->attach([$upsDoor->id => ['granted_at' => now()], $mainDoor->id => ['granted_at' => now()]]);
        $person->terminals()->attach($ups->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);
        $person->terminals()->attach($main->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);

        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $ups->id,
            'device_employee_no' => 'HPC855',
            'slots' => [1],
            'checked_at' => now(),
        ]);
        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $main->id,
            'device_employee_no' => 'HPC855',
            'slots' => [],
            'checked_at' => now(),
        ]);

        // Before queuing, controllerStates must warn that Main Entrance has no fingerprint yet.
        $states = collect($this->app->make(DoorAccessService::class)->controllerStates($person))->keyBy(fn ($s) => $s['terminal']->id);
        $this->assertSame('Confirmed by controller', $states[$ups->id]['label']);
        $this->assertSame('Profile confirmed · no fingerprint', $states[$main->id]['label']);

        // Scheduled queueAllMissing() queues the missing transfer without manual click.
        $queued = $this->app->make(FingerprintSyncService::class)->queueAllMissing();
        $this->assertSame(1, $queued);

        // Calling queueAllMissing() again does not reset backoff or re-queue an already pending row.
        $future = now()->addMinutes(10)->startOfSecond();
        FingerprintSync::where('personnel_id', $person->id)->update(['next_attempt_at' => $future]);
        $this->assertSame(0, $this->app->make(FingerprintSyncService::class)->queueAllMissing());
        $this->assertSame($future->toDateTimeString(), FingerprintSync::first()->next_attempt_at->toDateTimeString());

        $states = collect($this->app->make(DoorAccessService::class)->controllerStates($person->refresh()))->keyBy(fn ($s) => $s['terminal']->id);
        $this->assertSame('Fingerprint sync pending', $states[$main->id]['label']);
    }

    public function test_granting_and_cancelling_access_pushes_fingerprint_immediately_and_cancels_pending_on_revoke(): void
    {
        $admin = User::factory()->create();
        $ups = Terminal::create([
            'name' => 'UPS Room', 'phase' => 'Phase 1', 'ip' => '192.0.2.60',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $main = Terminal::create([
            'name' => 'Main Entrance', 'phase' => 'Phase 1', 'ip' => '192.0.2.61',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $upsDoor = $this->door($ups, 1, 'UPS Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');

        $person = $this->person(['employee_no' => 'HPC855', 'name' => 'Prince Sikwehle']);
        $person->doors()->attach($upsDoor->id, ['granted_at' => now()]);
        $person->terminals()->attach($ups->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);

        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $ups->id,
            'device_employee_no' => 'HPC855',
            'slots' => [1],
            'checked_at' => now(),
        ]);

        $template = base64_encode('valid-fingerprint-template-bytes');
        $this->deviceRecords[$ups->id]['HPC855'] = [
            'employeeNo' => 'HPC855',
            'name' => 'Prince Sikwehle',
            'userType' => 'normal',
            'Valid' => ['enable' => true, 'timeType' => 'local', 'beginTime' => '2026-01-01T00:00:00', 'endTime' => '2037-12-31T23:59:59'],
            'doorRight' => '1',
            'RightPlan' => [['doorNo' => 1, 'planTemplateNo' => '1']],
            'phoneNumber' => '',
        ];

        $this->connect([$ups, $main]);

        $upsFpClient = Mockery::mock(HikvisionClient::class);
        $mainFpClient = Mockery::mock(HikvisionClient::class);
        $mainSlots = [];

        $upsFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/UserInfo/Search', Mockery::type('array'))
            ->andReturn(['UserInfoSearch' => ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'UserInfo' => [$this->deviceRecords[$ups->id]['HPC855']]]]);
        $upsFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturn(['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 1, 'fingerType' => 'normalFP', 'fingerData' => $template]]]]);

        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/UserInfo/Search', Mockery::type('array'))
            ->andReturnUsing(fn () => ['UserInfoSearch' => ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'UserInfo' => [$this->deviceRecords[$main->id]['HPC855']]]]);
        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturnUsing(function () use (&$mainSlots): array {
                $list = [];
                foreach ($mainSlots as $slot => $data) {
                    $list[] = ['fingerPrintID' => $slot, 'fingerType' => 'normalFP', 'fingerData' => $data];
                }

                return ['FingerPrintInfo' => $list === [] ? ['status' => 'NoFP'] : ['FingerPrintList' => $list]];
            });
        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrint/SetUp', Mockery::type('array'))
            ->andReturnUsing(function (string $path, array $payload) use (&$mainSlots): array {
                $cfg = $payload['FingerPrintCfg'];
                $mainSlots[(int) $cfg['fingerPrintID']] = $cfg['fingerData'];

                return ['FingerPrintStatus' => ['StatusList' => [['cardReaderRecvStatus' => 1]]]];
            });

        $factory = Mockery::mock(DeviceClientFactory::class);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $ups->id), Mockery::any())->andReturn($upsFpClient);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $main->id), Mockery::any())->andReturn($mainFpClient);
        $this->app->instance(DeviceClientFactory::class, $factory);
        $this->app->forgetInstance(FingerprintSyncService::class);

        // 1. Grant Main Entrance -> profile AND fingerprint template are pushed inline in the same request.
        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), [
                'door_ids' => [$upsDoor->id, $mainDoor->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('normal', $this->deviceRecords[$main->id]['HPC855']['userType']);
        $this->assertSame([1 => $template], $mainSlots);
        $this->assertDatabaseHas('fingerprint_syncs', [
            'personnel_id' => $person->id,
            'terminal_id' => $main->id,
            'status' => 'confirmed',
        ]);

        // 2. Cancel Main Entrance -> device is immediately blacklisted, and any pending sync is cancelled.
        FingerprintSync::where('personnel_id', $person->id)->where('terminal_id', $main->id)->update(['status' => 'pending']);

        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), [
                'door_ids' => [$upsDoor->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('blackList', $this->deviceRecords[$main->id]['HPC855']['userType']);
        $this->assertDatabaseHas('fingerprint_syncs', [
            'personnel_id' => $person->id,
            'terminal_id' => $main->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_fingerprint_inventory_updates_in_real_time_and_duplicate_profiles_are_surfaced(): void
    {
        $admin = User::factory()->create();
        $ups = Terminal::create([
            'name' => 'UPS Room', 'phase' => 'Phase 1', 'ip' => '192.0.2.70',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $main = Terminal::create([
            'name' => 'Main Entrance', 'phase' => 'Phase 1', 'ip' => '192.0.2.71',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $upsDoor = $this->door($ups, 1, 'UPS Room');
        $mainDoor = $this->door($main, 1, 'Main Entrance');

        $person = $this->person(['employee_no' => 'HPC855', 'name' => 'Prince Sikwehle']);
        $duplicate = $this->person(['employee_no' => 'HPC858', 'name' => 'Prince Sikwehle']);
        $person->doors()->attach($upsDoor->id, ['granted_at' => now()]);
        $person->terminals()->attach($ups->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);

        FingerprintInventory::create([
            'personnel_id' => $person->id,
            'terminal_id' => $ups->id,
            'device_employee_no' => 'HPC855',
            'slots' => [1],
            'checked_at' => now(),
        ]);

        $template = base64_encode('real-time-template-bytes');
        $this->deviceRecords[$ups->id]['HPC855'] = [
            'employeeNo' => 'HPC855', 'name' => 'Prince Sikwehle', 'userType' => 'normal',
            'Valid' => ['enable' => true, 'timeType' => 'local', 'beginTime' => '2026-01-01T00:00:00', 'endTime' => '2037-12-31T23:59:59'],
            'doorRight' => '1', 'RightPlan' => [['doorNo' => 1, 'planTemplateNo' => '1']], 'phoneNumber' => '',
        ];
        $this->connect([$ups, $main]);

        $upsFpClient = Mockery::mock(HikvisionClient::class);
        $mainFpClient = Mockery::mock(HikvisionClient::class);
        $mainSlots = [];

        $upsFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/UserInfo/Search', Mockery::type('array'))
            ->andReturn(['UserInfoSearch' => ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'UserInfo' => [$this->deviceRecords[$ups->id]['HPC855']]]]);
        $upsFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturn(['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 1, 'fingerType' => 'normalFP', 'fingerData' => $template]]]]);

        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/UserInfo/Search', Mockery::type('array'))
            ->andReturnUsing(fn () => ['UserInfoSearch' => ['responseStatusStrg' => 'OK', 'totalMatches' => 1, 'UserInfo' => [$this->deviceRecords[$main->id]['HPC855']]]]);
        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturnUsing(function () use (&$mainSlots): array {
                $list = [];
                foreach ($mainSlots as $slot => $data) {
                    $list[] = ['fingerPrintID' => $slot, 'fingerType' => 'normalFP', 'fingerData' => $data];
                }

                return ['FingerPrintInfo' => $list === [] ? ['status' => 'NoFP'] : ['FingerPrintList' => $list]];
            });
        $mainFpClient->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrint/SetUp', Mockery::type('array'))
            ->andReturnUsing(function (string $path, array $payload) use (&$mainSlots): array {
                $cfg = $payload['FingerPrintCfg'];
                $mainSlots[(int) $cfg['fingerPrintID']] = $cfg['fingerData'];

                return ['FingerPrintStatus' => ['StatusList' => [['cardReaderRecvStatus' => 1]]]];
            });

        $factory = Mockery::mock(DeviceClientFactory::class);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $ups->id), Mockery::any())->andReturn($upsFpClient);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $main->id), Mockery::any())->andReturn($mainFpClient);
        $this->app->instance(DeviceClientFactory::class, $factory);
        $this->app->forgetInstance(FingerprintSyncService::class);

        $this->actingAs($admin)
            ->put(route('access.users.doors.sync', $person), ['door_ids' => [$upsDoor->id, $mainDoor->id]])
            ->assertRedirect();

        // Inventory for Main Entrance must be updated immediately without waiting 6 hours.
        $this->assertSame([1], FingerprintInventory::where('personnel_id', $person->id)->where('terminal_id', $main->id)->firstOrFail()->slots);

        $this->actingAs($admin)
            ->get(route('access.users.show', $person))
            ->assertOk()
            ->assertSee('1 unique (2 across devices)')
            ->assertSee('1 duplicate profile(s)')
            ->assertSee($duplicate->fresh()->employee_id);
    }

    public function test_none_enrolled_terminal_shows_push_and_link_actions_and_links_existing_device_id(): void
    {
        $admin = User::factory()->create();
        $main = Terminal::create([
            'name' => 'Main Entrance', 'phase' => 'Phase 1', 'ip' => '192.0.2.80',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $server = Terminal::create([
            'name' => 'Server Room', 'phase' => 'Phase 1', 'ip' => '192.0.2.81',
            'port' => 80, 'username' => 'admin', 'password' => 'test', 'protocol' => 'http',
            'timeout' => 5, 'verify_ssl' => false, 'status' => Terminal::STATUS_ONLINE,
            'last_checked_at' => now(), 'last_seen_at' => now(),
        ]);
        $mainDoor = $this->door($main, 1, 'Main Entrance');
        $serverDoor = $this->door($server, 1, 'Server Room');

        $person = $this->person(['employee_no' => 'HPC867', 'name' => 'Denzel P Chikomo']);
        $person->doors()->attach([$mainDoor->id => ['granted_at' => now()], $serverDoor->id => ['granted_at' => now()]]);
        $person->terminals()->attach($main->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);
        $person->terminals()->attach($server->id, ['access_allowed' => true, 'sync_status' => 'confirmed']);

        FingerprintInventory::create([
            'personnel_id' => $person->id, 'terminal_id' => $main->id,
            'device_employee_no' => 'HPC867', 'slots' => [5], 'checked_at' => now(),
        ]);
        FingerprintInventory::create([
            'personnel_id' => $person->id, 'terminal_id' => $server->id,
            'device_employee_no' => 'HPC867', 'slots' => [], 'checked_at' => now(),
        ]);
        FingerprintSync::create([
            'personnel_id' => $person->id,
            'terminal_id' => $server->id,
            'source_terminal_id' => $main->id,
            'source_employee_no' => 'HPC867',
            'target_employee_no' => 'HPC867',
            'status' => 'pending',
            'attempts' => 1,
            'message' => 'This fingerprint already belongs to device ID 193. Review the existing enrollment; no identity was removed.',
            'next_attempt_at' => now()->addMinute(),
        ]);

        // Show page exposes both Push recorded print and Link ID 193 & grant.
        $this->actingAs($admin)
            ->get(route('access.users.show', $person))
            ->assertOk()
            ->assertSee('Push recorded print')
            ->assertSee('Link ID 193', false);

        // Device holds Denzel's old ID 193 with slot #5 on Server Room.
        $this->deviceRecords[$main->id]['HPC867'] = [
            'employeeNo' => 'HPC867', 'name' => 'Denzel P Chikomo', 'userType' => 'normal',
            'Valid' => ['enable' => true, 'timeType' => 'local', 'beginTime' => '2026-01-01T00:00:00', 'endTime' => '2037-12-31T23:59:59'],
            'doorRight' => '1', 'RightPlan' => [['doorNo' => 1, 'planTemplateNo' => '1']], 'phoneNumber' => '',
        ];
        $this->deviceRecords[$server->id]['HPC867'] = $this->deviceRecords[$main->id]['HPC867'];
        $this->deviceRecords[$server->id]['193'] = [
            'employeeNo' => '193', 'name' => 'Denzel P Chikomo', 'userType' => 'normal',
        ];
        $this->connect([$main, $server]);

        $fpClientMain = Mockery::mock(HikvisionClient::class);
        $fpClientMain->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrint/Search', Mockery::type('array'))
            ->andReturn(['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 5]]]]);
        $fpClientMain->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturn(['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 5]]]]);
        $fpClientServer = Mockery::mock(HikvisionClient::class);
        $fpClientServer->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrint/Search', Mockery::type('array'))
            ->andReturnUsing(function (string $path, array $payload): array {
                if (($payload['FingerPrintCond']['employeeNo'] ?? '') === '193') {
                    return ['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 5]]]];
                }

                return ['FingerPrintInfo' => ['status' => 'NoFP']];
            });
        $fpClientServer->shouldReceive('post')->with('/ISAPI/AccessControl/FingerPrintUpload', Mockery::type('array'))
            ->andReturnUsing(function (string $path, array $payload): array {
                if (($payload['FingerPrintCond']['employeeNo'] ?? '') === '193') {
                    return ['FingerPrintInfo' => ['FingerPrintList' => [['fingerPrintID' => 5]]]];
                }

                return ['FingerPrintInfo' => ['status' => 'NoFP']];
            });

        $factory = Mockery::mock(DeviceClientFactory::class);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $main->id), Mockery::any())->andReturn($fpClientMain);
        $factory->shouldReceive('forTerminal')->with(Mockery::on(fn ($t) => $t->id === $server->id), Mockery::any())->andReturn($fpClientServer);
        $this->app->instance(DeviceClientFactory::class, $factory);
        $this->app->forgetInstance(FingerprintEnrollmentService::class);
        $this->app->forgetInstance(FingerprintInventoryService::class);

        $this->actingAs($admin)
            ->post(route('access.users.fingerprints.link', [$person, $server]), ['device_employee_no' => '193'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('normal', $this->deviceRecords[$server->id]['193']['userType']);
        $this->assertSame('1', $this->deviceRecords[$server->id]['193']['doorRight']);
        $this->assertSame([5], FingerprintInventory::where('personnel_id', $person->id)->where('terminal_id', $server->id)->firstOrFail()->slots);
        $this->assertDatabaseHas('fingerprint_syncs', [
            'personnel_id' => $person->id,
            'terminal_id' => $server->id,
            'status' => 'confirmed',
        ]);
    }
}
