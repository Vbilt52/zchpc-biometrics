<?php

namespace App\Services;

use App\Models\Door;
use App\Models\PendingTerminalSync;
use App\Models\Personnel;
use App\Models\Terminal;
use Carbon\Carbon;
use Shaykhnazar\HikvisionIsapi\Client\DeviceManager;
use Shaykhnazar\HikvisionIsapi\DTOs\Person;
use Shaykhnazar\HikvisionIsapi\Enums\UserType;
use Shaykhnazar\HikvisionIsapi\Services\PersonService;

/**
 * Imports users created on a physical Hikvision terminal into the local
 * database and maps their terminal access to registered Door grants.
 *
 * Preserves local edits, pending writes, and revocations so an import never
 * restores access that an administrator explicitly removed.
 */
class TerminalPersonImportService
{
    public function __construct(
        private readonly DeviceManager $deviceManager,
    ) {}

    /**
     * Import all users from one API-managed terminal.
     *
     * @return array{imported: int, updated: int, errors: list<string>}
     */
    public function importFromTerminal(Terminal $terminal): array
    {
        $client = $this->deviceManager->device($terminal->name);
        $service = new PersonService($client);

        $imported = 0;
        $updated = 0;
        $errors = [];

        foreach ($service->all(pageSize: 30) as $person) {
            /** @var Person $person */
            try {
                if (PersonnelDeviceIdentity::excluded($terminal, $person->employeeNo)) {
                    continue;
                }
                $wasCreated = $this->importPerson($terminal, $person);
                if ($wasCreated === true) {
                    $imported++;
                } elseif ($wasCreated === false) {
                    $updated++;
                }
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        return ['imported' => $imported, 'updated' => $updated, 'errors' => $errors];
    }

    /**
     * Persist one imported terminal user and grant matching active doors on
     * that terminal when local state allows it.
     *
     * @return ?bool True when created, false when updated, null when skipped (e.g. trashed)
     */
    public function importPerson(Terminal $terminal, Person $person): ?bool
    {
        $existing = PersonnelDeviceIdentity::resolve($terminal, $person->employeeNo);
        if ($existing?->trashed()) {
            $existing->terminals()->syncWithoutDetaching([$terminal->id => ['access_allowed' => false, 'sync_status' => 'pending']]);
            app(PendingTerminalSyncService::class)->queue($existing, $terminal, 'Removed identity found during import.');

            return null;
        }
        $isBlocked = $person->userType === UserType::BLOCKLIST;
        $deviceTz = (string) config('attendance.device_timezone');

        $beginTime = $this->parseDeviceTime($person->beginTime, $deviceTz);
        $endTime = $this->parseDeviceTime($person->endTime, $deviceTz);

        // Terminals frequently create local users with Valid.enable = false ("permanent")
        // and omit explicit dates. Supply a valid window so the person can be synced to
        // other doors in the system immediately without hitting missing-date errors.
        if (! $isBlocked && ! $person->validEnabled && $beginTime === null && $endTime === null) {
            $beginTime = now()->startOfDay()->utc();
            $endTime = Carbon::create(2037, 12, 31, 23, 59, 59, $deviceTz)->utc();
        }

        $name = trim($person->name) !== '' ? trim($person->name) : 'Employee '.$person->employeeNo;

        if ($existing) {
            // Existing local edits and device restrictions remain authoritative.
            $record = $existing;
            $created = false;
        } else {
            $record = Personnel::create([
                'employee_no' => $person->employeeNo,
                'name' => $name,
                'user_type' => $isBlocked ? 'normal' : $person->userType->value,
                'valid_enabled' => true,
                'begin_time' => $beginTime,
                'end_time' => $endTime,
                'door_right' => $person->doorRight,
                'right_plan' => $person->rightPlan ?: null,
                'phone_number' => $person->phoneNumber,
                'added_at' => now(),
                'status' => Personnel::STATUS_ACTIVE,
            ]);
            $created = true;
        }

        $pivot = $record->terminals()->whereKey($terminal->id)->first();
        $hasPending = PendingTerminalSync::query()
            ->where('personnel_id', $record->id)
            ->where('terminal_id', $terminal->id)
            ->exists();

        if ($pivot === null) {
            $record->terminals()->syncWithoutDetaching([
                $terminal->id => [
                    'synced_at' => now(),
                    'access_allowed' => ! $isBlocked,
                    'sync_status' => 'imported',
                ],
            ]);
            $canGrantDoors = ! $isBlocked && ! $hasPending;
        } else {
            $isAllowed = (bool) $pivot->pivot->access_allowed;
            $isImported = (string) $pivot->pivot->sync_status === 'imported';
            $hasDoorsOnTerminal = $record->doors()->where('doors.terminal_id', $terminal->id)->exists();

            // Never restore revoked/pending assignments; only backfill missing door grants
            // for an active imported pivot that has no local door rows on this terminal yet.
            $canGrantDoors = ! $isBlocked
                && ! $hasPending
                && $isAllowed
                && $isImported
                && ! $hasDoorsOnTerminal;
        }

        if ($canGrantDoors) {
            $this->grantTerminalDoors($record, $terminal, $person);
        }

        return $created;
    }

    private function grantTerminalDoors(Personnel $record, Terminal $terminal, Person $person): void
    {
        $terminalDoors = Door::query()
            ->where('terminal_id', $terminal->id)
            ->where('is_active', true)
            ->orderBy('door_no')
            ->get();

        if ($terminalDoors->isEmpty()) {
            return;
        }

        $planMap = [];
        $channels = [];

        foreach ($person->rightPlan as $entry) {
            if (! is_array($entry) || ! isset($entry['doorNo'])) {
                continue;
            }
            $doorNo = (int) $entry['doorNo'];
            if ($doorNo >= 1 && $doorNo <= 64) {
                $channels[] = $doorNo;
                $planMap[$doorNo] = (string) ($entry['planTemplateNo'] ?? '1');
            }
        }

        if ($channels === [] && filled($person->doorRight)) {
            foreach (explode(',', (string) $person->doorRight) as $raw) {
                $doorNo = (int) trim($raw);
                if ($doorNo >= 1 && $doorNo <= 64) {
                    $channels[] = $doorNo;
                }
            }
        }

        $channels = array_values(array_unique($channels));
        $matching = $channels !== [] ? $terminalDoors->whereIn('door_no', $channels) : collect();

        if ($matching->isEmpty()) {
            $matching = $terminalDoors->where('door_no', 1);
        }
        if ($matching->isEmpty()) {
            $matching = $terminalDoors->take(1);
        }

        $attachments = [];
        foreach ($matching as $door) {
            $attachments[$door->id] = [
                'plan_template_no' => $planMap[$door->door_no] ?? $door->plan_template_no ?? '1',
                'granted_by' => null,
                'granted_by_name' => 'Terminal import',
                'granted_at' => now(),
                'expires_at' => null,
                'notes' => 'Imported from '.$terminal->name,
            ];
        }

        $record->doors()->syncWithoutDetaching($attachments);
    }

    private function parseDeviceTime(?string $raw, string $timezone): ?Carbon
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw, $timezone)->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
