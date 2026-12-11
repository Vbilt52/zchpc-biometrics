<?php

namespace App\Services;

use App\Models\AccessEvent;
use App\Models\Terminal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Shaykhnazar\HikvisionIsapi\Client\DeviceManager;

class EventImportService
{
    private const MAX_EVENTS_PER_IMPORT = 5000;

    public function __construct(private readonly DeviceManager $deviceManager) {}

    public function import(Terminal $terminal, Carbon $from, Carbon $to, array $namesByEmployeeNo): array
    {
        if (! $terminal->supports('event_import')) {
            throw new \RuntimeException("{$terminal->name} does not provide an event-log import API.");
        }

        $imported = 0;
        $updated = 0;
        $processed = 0;
        $truncated = false;
        $this->resolvedClient = null;
        $identities = PersonnelDeviceIdentity::map($terminal);
        $records = [];
        $missingDeviceIds = [];

        foreach ($this->events($terminal, $from, $to) as $event) {
            if ($processed >= self::MAX_EVENTS_PER_IMPORT) {
                $truncated = true;
                break;
            }

            $processed++;
            $rawEmployeeNo = $this->eventValue($event, ['employeeNoString', 'employeeNo']);
            $employeeNo = $rawEmployeeNo !== null ? ($identities[$rawEmployeeNo] ?? $rawEmployeeNo) : null;
            $major = $this->eventInteger($event, 'major');
            $minor = $this->eventInteger($event, 'minor');
            $eventType = $this->eventValue($event, ['eventType']);

            if (! $this->shouldStoreEvent($employeeNo, $major, $minor, $eventType)) {
                continue;
            }

            $personName = $this->eventValue($event, ['name', 'employeeName'])
                ?? ($employeeNo !== null ? ($namesByEmployeeNo[$employeeNo] ?? null) : null)
                ?? ($rawEmployeeNo !== null ? ($namesByEmployeeNo[$rawEmployeeNo] ?? null) : null);

            if ($personName === null && $rawEmployeeNo !== null && trim($rawEmployeeNo) !== '') {
                $missingDeviceIds[$rawEmployeeNo] = $rawEmployeeNo;
            }

            $records[] = [
                'event_key' => $this->eventKey($terminal, $event),
                'raw_employee_no' => $rawEmployeeNo,
                'employee_no' => $employeeNo,
                'person_name' => $personName,
                'occurred_at' => $this->eventTime($event),
                'major' => $major,
                'minor' => $minor,
                'verify_mode' => $this->eventValue($event, ['currentVerifyMode', 'verifyMode', 'type']),
                'event_type' => $eventType,
                'raw_payload' => $event,
            ];
        }

        $deviceNames = $missingDeviceIds === []
            ? []
            : $this->lookupDeviceUserNames($terminal, array_values($missingDeviceIds), $this->resolvedClient);

        foreach ($records as $record) {
            $personName = $record['person_name'];
            if ($personName === null && $record['raw_employee_no'] !== null) {
                $personName = $deviceNames[$record['raw_employee_no']] ?? null;
            }

            $stored = AccessEvent::updateOrCreate(
                ['event_key' => $record['event_key']],
                [
                    'terminal_id' => $terminal->id,
                    'employee_no' => $record['employee_no'],
                    'person_name' => $personName,
                    'occurred_at' => $record['occurred_at'],
                    'major' => $record['major'],
                    'minor' => $record['minor'],
                    'verify_mode' => $record['verify_mode'],
                    'event_type' => $record['event_type'],
                    'raw_payload' => $record['raw_payload'],
                ],
            );

            $stored->wasRecentlyCreated ? $imported++ : $updated++;
        }

        return compact('imported', 'updated', 'truncated');
    }

    /**
     * Resolve unknown device employee numbers against the terminal's UserInfo table
     * so events from device-only enrollments still display the person's name.
     *
     * @param  list<string>  $employeeNos
     * @return array<string, string>
     */
    private ?object $resolvedClient = null;

    public function lookupDeviceUserNames(Terminal $terminal, array $employeeNos, ?object $client = null): array
    {
        $resolved = [];
        $uncached = [];

        foreach (array_values(array_unique(array_filter($employeeNos, fn ($id) => trim((string) $id) !== ''))) as $employeeNo) {
            $cached = Cache::get($this->deviceUserNameCacheKey($terminal, $employeeNo));
            if (is_string($cached) && trim($cached) !== '') {
                $resolved[$employeeNo] = $cached;
            } else {
                $uncached[] = $employeeNo;
            }
        }

        if ($uncached === [] || ! $terminal->supports('personnel_sync')) {
            return $resolved;
        }

        try {
            $client ??= $this->deviceManager->device($terminal->name);
        } catch (\Throwable) {
            return $resolved;
        }

        foreach (array_chunk($uncached, 30) as $chunk) {
            try {
                $response = $client->post('/ISAPI/AccessControl/UserInfo/Search?format=json', [
                    'UserInfoSearchCond' => [
                        'searchID' => bin2hex(random_bytes(8)),
                        'searchResultPosition' => 0,
                        'maxResults' => count($chunk),
                        'EmployeeNoList' => array_map(
                            static fn (string $id): array => ['employeeNo' => $id],
                            $chunk,
                        ),
                    ],
                ]);

                $users = $response['UserInfoSearch']['UserInfo'] ?? [];
                if (! is_array($users)) {
                    continue;
                }
                $users = array_is_list($users) ? $users : [$users];

                foreach ($users as $user) {
                    if (! is_array($user)) {
                        continue;
                    }
                    $empNo = isset($user['employeeNo']) ? trim((string) $user['employeeNo']) : '';
                    $name = isset($user['name']) ? trim((string) $user['name']) : '';
                    if ($empNo !== '' && $name !== '') {
                        $name = Str::limit($name, 128, '');
                        $resolved[$empNo] = $name;
                        Cache::put($this->deviceUserNameCacheKey($terminal, $empNo), $name, now()->addMinutes(15));
                    }
                }
            } catch (\Throwable) {
                // Keep event import resilient if the terminal is temporarily busy or locked.
            }
        }

        return $resolved;
    }

    private function deviceUserNameCacheKey(Terminal $terminal, string $employeeNo): string
    {
        return "terminal-user-name:{$terminal->id}:{$employeeNo}";
    }

    /** Skip anonymous door-sensor and system noise; keep person events, exits, grants, and denials. */
    private function shouldStoreEvent(?string $employeeNo, ?int $major, ?int $minor, ?string $eventType): bool
    {
        if ($employeeNo !== null && trim($employeeNo) !== '') {
            return true;
        }

        if (in_array($eventType, ['AccessGranted', 'AccessDenied'], true)) {
            return true;
        }

        if ($major === 5 && $minor !== null) {
            return in_array($minor, [1, 25, 26, 27, 28, 38, 65, 75, ...AccessEvent::DENIED_MINOR_CODES], true);
        }

        return false;
    }

    /** @param array<string, mixed> $event */
    private function eventKey(Terminal $terminal, array $event): string
    {
        return hash('sha256', $terminal->id.'|'.json_encode($this->sortEvent($event), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $event */
    private function eventTime(array $event): ?Carbon
    {
        $time = $this->eventValue($event, ['time', 'Time']);

        if ($time === null) {
            return null;
        }

        try {
            return Carbon::parse($time, config('attendance.device_timezone'))->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $event @param list<string> $keys */
    private function eventValue(array $event, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($event[$key]) && $event[$key] !== '') {
                return Str::limit((string) $event[$key], 128, '');
            }
        }

        return null;
    }

    /** @param array<string, mixed> $event */
    private function eventInteger(array $event, string $key): ?int
    {
        return isset($event[$key]) && is_numeric($event[$key]) ? (int) $event[$key] : null;
    }

    /** @param array<mixed> $value @return array<mixed> */
    private function sortEvent(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortEvent($item);
            }
        }

        return $value;
    }

    protected function events(Terminal $terminal, Carbon $from, Carbon $to): \Generator
    {
        $client = $this->deviceManager->device($terminal->name);
        $this->resolvedClient = $client;
        $searchId = bin2hex(random_bytes(8));
        $position = 0;
        do {
            $response = $client->post('/ISAPI/AccessControl/AcsEvent', ['AcsEventCond' => [
                'searchID' => $searchId,
                'searchResultPosition' => $position,
                'maxResults' => 100,
                'major' => 0,
                'minor' => 0,
                'startTime' => $from->copy()->setTimezone(config('attendance.device_timezone'))->toAtomString(),
                'endTime' => $to->copy()->setTimezone(config('attendance.device_timezone'))->toAtomString(),
            ]]);
            $block = $response['AcsEvent'] ?? null;
            $status = is_array($block) ? ($block['responseStatusStrg'] ?? null) : null;
            if (! in_array($status, ['OK', 'MORE', 'NO MATCH'], true)) {
                throw new \RuntimeException('Unrecognized event search response.');
            }
            $items = $block['InfoList'] ?? [];
            if (! is_array($items)) {
                throw new \RuntimeException('Invalid event list.');
            }
            $items = array_is_list($items) ? $items : [$items];
            if (($status === 'MORE' && $items === []) || ($status === 'NO MATCH' && $items !== [])) {
                throw new \RuntimeException('Incomplete event search response.');
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw new \RuntimeException('Invalid event record.');
                }
                yield $item;
            }
            $position += count($items);
        } while ($status === 'MORE');
    }
}
