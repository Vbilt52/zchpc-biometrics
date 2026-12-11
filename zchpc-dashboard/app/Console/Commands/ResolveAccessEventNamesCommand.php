<?php

namespace App\Console\Commands;

use App\Models\AccessEvent;
use App\Models\Personnel;
use App\Models\Terminal;
use App\Services\EventImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResolveAccessEventNamesCommand extends Command
{
    protected $signature = 'events:resolve-names {--terminal= : Limit resolution to a specific terminal ID}';

    protected $description = 'Backfill missing person_name values on access_events from system personnel and terminal UserInfo.';

    public function handle(EventImportService $importer): int
    {
        $terminalFilter = $this->option('terminal');

        $baseQuery = AccessEvent::query()
            ->whereNotNull('employee_no')
            ->where('employee_no', '!=', '')
            ->where(function ($query): void {
                $query->whereNull('person_name')->orWhere('person_name', '');
            });

        if ($terminalFilter !== null && $terminalFilter !== '') {
            $baseQuery->where('terminal_id', (int) $terminalFilter);
        }

        $pairs = (clone $baseQuery)
            ->select('terminal_id', 'employee_no')
            ->distinct()
            ->get();

        if ($pairs->isEmpty()) {
            $this->info('No access events with missing names found.');

            return self::SUCCESS;
        }

        $personnelNames = Personnel::withTrashed()->pluck('name', 'employee_no')->all();
        $aliasNames = DB::table('personnel_device_aliases as aliases')
            ->join('personnel', 'personnel.id', '=', 'aliases.personnel_id')
            ->select('aliases.terminal_id', 'aliases.employee_no', 'personnel.name')
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->terminal_id}:{$row->employee_no}" => $row->name])
            ->all();

        $updatedCount = 0;
        $byTerminal = [];

        foreach ($pairs as $pair) {
            $tid = (int) $pair->terminal_id;
            $empNo = (string) $pair->employee_no;

            $name = $personnelNames[$empNo]
                ?? $aliasNames["{$tid}:{$empNo}"]
                ?? null;

            if ($name !== null && trim($name) !== '') {
                $updatedCount += AccessEvent::query()
                    ->where('terminal_id', $tid)
                    ->where('employee_no', $empNo)
                    ->where(function ($query): void {
                        $query->whereNull('person_name')->orWhere('person_name', '');
                    })
                    ->update(['person_name' => $name]);

                continue;
            }

            $rawEmpNo = $this->extractRawEmployeeNo($empNo);
            if ($rawEmpNo !== '') {
                $byTerminal[$tid][$empNo] = $rawEmpNo;
            }
        }

        foreach ($byTerminal as $tid => $empMap) {
            $terminal = Terminal::find($tid);
            if (! $terminal || ! $terminal->supports('personnel_sync')) {
                continue;
            }

            $deviceNames = $importer->lookupDeviceUserNames($terminal, array_values($empMap));
            foreach ($empMap as $storedEmpNo => $rawEmpNo) {
                $name = $deviceNames[$rawEmpNo] ?? null;
                if ($name === null || trim($name) === '') {
                    continue;
                }

                $updatedCount += AccessEvent::query()
                    ->where('terminal_id', $tid)
                    ->where('employee_no', $storedEmpNo)
                    ->where(function ($query): void {
                        $query->whereNull('person_name')->orWhere('person_name', '');
                    })
                    ->update(['person_name' => $name]);
            }
        }

        $this->info("Resolved person_name on {$updatedCount} access event(s).");

        return self::SUCCESS;
    }

    private function extractRawEmployeeNo(string $employeeNo): string
    {
        if (str_starts_with($employeeNo, 'unresolved:')) {
            $parts = explode(':', $employeeNo, 3);

            return trim((string) ($parts[2] ?? ''));
        }

        return trim($employeeNo);
    }
}
