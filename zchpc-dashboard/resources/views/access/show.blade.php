@extends('layouts.app')

@section('title', $personnel->name . ' - Users & Access')
@section('header', 'User profile')

@section('content')
<div class="hint">Job title: {{ $personnel->job_title ?: 'Not specified' }}</div>
@include('access.partials.alerts')

@php
    $tz = config('attendance.timezone');
    $fingerprints = $personnel->confirmedFingerprints();
    $observedFingerprints = $personnel->fingerprintInventories->sortBy('terminal_id')->values();
    $observedSlotCount = $observedFingerprints->sum(fn ($inventory) => count($inventory->slotNumbers()));
    $uniqueObservedSlots = $observedFingerprints->flatMap(fn ($inventory) => $inventory->slotNumbers())->unique()->sort()->values();
    $duplicateProfiles = $duplicateProfiles ?? collect();
    $fingerprintSyncsByTerminal = $fingerprintSyncsByTerminal ?? collect();
    $pending = $personnel->pendingSyncs;
    $canManage = auth()->user()->can('access.manage');
@endphp

<div class="table-card" style="padding:1.5rem;margin-bottom:1.25rem;">
    <div style="display:flex;gap:1.25rem;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;">
        <div style="display:flex;gap:1rem;align-items:flex-start;">
            @if($personnel->photo_path)
                <img src="{{ $personnel->photoUrl() }}?v={{ $personnel->updated_at?->timestamp }}" alt="Photo of {{ $personnel->name }}"
                     style="width:76px;height:76px;border-radius:50%;object-fit:cover;border:1px solid var(--zchpc-border);">
            @else
                <span style="width:76px;height:76px;border-radius:50%;display:grid;place-items:center;background:rgba(0,74,134,.1);color:var(--zchpc-primary);font-weight:700;font-size:1.4rem;">
                    {{ $personnel->initials() }}
                </span>
            @endif
            <div>
                <h2 style="margin:0;">{{ $personnel->name }}</h2>
                <div class="hint" style="margin-top:.2rem;"><code>{{ $personnel->employee_id }}</code> · {{ $personnel->accessGroup?->name ?? $personnel->department ?? 'No department' }}</div>
                <div style="display:flex;gap:.4rem;flex-wrap:wrap;margin-top:.5rem;">
                    <span class="badge badge-{{ $personnel->accessStateTone() === 'muted' ? 'muted' : $personnel->accessStateTone() }}">{{ $personnel->accessStateLabel() }}</span>
                    <span class="badge {{ $personnel->roleBadgeClass() }}">{{ $personnel->roleLabel() }}</span>
                    @if($observedSlotCount > 0)
                        <span class="badge badge-success"><i class="fa-solid fa-fingerprint"></i> {{ $uniqueObservedSlots->count() }} unique ({{ $observedSlotCount }} across devices)</span>
                    @else
                        <span class="badge badge-muted">No fingerprint</span>
                    @endif
                    @if($duplicateProfiles->isNotEmpty())
                        <span class="badge badge-warning"><i class="fa-solid fa-clone"></i> {{ $duplicateProfiles->count() }} duplicate profile(s)</span>
                    @endif
                </div>
            </div>
        </div>

        <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
            <a href="{{ route('access.index') }}" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> All users</a>
            @if($canManage)
                @if($personnel->isDraft())
                    <form method="POST" action="{{ route('access.users.resume', $personnel) }}" style="margin:0;">
                        @csrf
                        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-play"></i> Resume onboarding</button>
                    </form>
                    <form method="POST" action="{{ route('access.users.discard', $personnel) }}" style="margin:0;"
                          onsubmit="return confirm('Discard this draft and queue removal of its device identities? Offline devices will be retried automatically.')">
                        @csrf @method('DELETE')
                        <input type="hidden" name="confirm" value="1">
                        <button class="btn btn-outline" type="submit" style="color:var(--danger);">Discard draft</button>
                    </form>
                @else
                    <a href="{{ route('access.users.edit', $personnel) }}" class="btn btn-outline"><i class="fa-solid fa-pen"></i> Edit details</a>
                    <a href="{{ route('access.users.enroll', $personnel) }}" class="btn btn-primary"><i class="fa-solid fa-fingerprint"></i> Enroll fingerprint</a>
                @endif
            @endif
        </div>
    </div>

    <div class="form-grid" style="margin-top:1.25rem;">
        <div>
            <div class="hint">Access window</div>
            <div style="font-size:.86rem;">
                {{ $personnel->begin_time?->timezone($tz)->format('d M Y H:i') ?? '—' }}
                to {{ $personnel->end_time?->timezone($tz)->format('d M Y H:i') ?? '—' }}
            </div>
        </div>
        <div>
            <div class="hint">Phone</div>
            <div style="font-size:.86rem;">{{ $personnel->phone_number ?: '—' }}</div>
        </div>
        <div>
            <div class="hint">Email</div>
            <div style="font-size:.86rem;">{{ $personnel->email ?: '—' }}</div>
        </div>
        <div>
            <div class="hint">Added</div>
            <div style="font-size:.86rem;">{{ $personnel->added_at?->format('d M Y') ?? '—' }}</div>
        </div>
    </div>

    @if($personnel->notes)
        <div style="margin-top:1rem;padding-top:.85rem;border-top:1px solid var(--zchpc-border);">
            <div class="hint">Notes</div>
            <div style="font-size:.86rem;white-space:pre-line;">{{ $personnel->notes }}</div>
        </div>
    @endif
</div>

@if($personnel->isDraft())
    <div class="notice notice-warning">
        <i class="fa-solid fa-circle-half-stroke" style="margin-top:.1rem;"></i>
        <div>
            <strong>Onboarding is not finished.</strong>
            This person has no door access. Resume the setup to choose a device, capture a fingerprint and grant doors.
        </div>
    </div>
@elseif($personnel->isSuspended())
    <div class="notice notice-warning">
        <i class="fa-solid fa-circle-pause" style="margin-top:.1rem;"></i>
        <div>
            <strong>Access is suspended.</strong>
            Every controller is asked to block this person. Door grants and fingerprint credentials are retained so a
            controlled reactivation can restore only the doors still listed below.
        </div>
    </div>
@endif

@if($pending->isNotEmpty())
    <div class="notice notice-warning">
        <i class="fa-solid fa-rotate" style="margin-top:.1rem;"></i>
        <div>
            <strong>{{ $pending->count() }} controller write(s) pending.</strong>
            Until a controller confirms, it may still enforce its previously stored permissions.
            <a href="{{ route('access.sync.index') }}" style="font-weight:600;color:inherit;text-decoration:underline;">Open synchronization</a>.
        </div>
    </div>
@endif

<div class="access-layout" style="margin-bottom:1.25rem;">
    <div class="table-card" style="padding:1.25rem;">
        <div style="display:flex;justify-content:space-between;gap:.75rem;flex-wrap:wrap;align-items:center;margin-bottom:.6rem;">
            <h3 style="margin:0;font-size:.95rem;">Biometric enrollment</h3>
            <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
                @if($canManage && ! $personnel->isDraft())
                    <form method="POST" action="{{ route('access.users.fingerprints.refresh', $personnel) }}" style="margin:0;">
                        @csrf
                        <button type="submit" class="btn btn-outline" style="padding:.3rem .6rem;font-size:.75rem;">
                            <i class="fa-solid fa-rotate"></i> Refresh live
                        </button>
                    </form>
                @endif
                <a href="{{ route('access.users.enroll', $personnel) }}" class="btn btn-outline" style="padding:.3rem .6rem;font-size:.75rem;">Manage</a>
            </div>
        </div>

        @if($duplicateProfiles->isNotEmpty())
            <div class="notice notice-warning" style="margin-bottom:.75rem;padding:.65rem .85rem;">
                <i class="fa-solid fa-triangle-exclamation" style="margin-top:.1rem;"></i>
                <div style="font-size:.8rem;">
                    <strong>Duplicate profile(s) with the same name:</strong>
                    @foreach($duplicateProfiles as $dup)
                        <a href="{{ route('access.users.show', $dup) }}" style="font-weight:600;color:inherit;text-decoration:underline;">
                            {{ $dup->employee_id }} ({{ $dup->fingerprintInventories->sum(fn ($i) => count($i->slotNumbers())) }} print(s))
                        </a>@if(! $loop->last), @endif
                    @endforeach
                </div>
            </div>
        @endif

        @forelse($observedFingerprints as $inventory)
            @php
                $fpSync = $fingerprintSyncsByTerminal->get($inventory->terminal_id);
                $conflictingDeviceId = null;
                if ($fpSync && preg_match('/device ID ([A-Za-z0-9._-]{1,32})/', (string) $fpSync->message, $m)) {
                    $conflictingDeviceId = $m[1];
                }
            @endphp
            <div style="border-bottom:1px solid var(--zchpc-border);padding:.55rem 0;">
                <div style="display:flex;justify-content:space-between;gap:.5rem;align-items:center;flex-wrap:wrap;">
                    <span style="font-size:.86rem;"><i class="fa-solid fa-server" style="color:var(--zchpc-primary);"></i> {{ $inventory->terminal?->name ?? 'Terminal' }}</span>
                    <div style="display:flex;gap:.35rem;align-items:center;flex-wrap:wrap;">
                        @if($inventory->slotNumbers() !== [])
                            <span class="badge badge-success">{{ count($inventory->slotNumbers()) }} enrolled</span>
                        @else
                            @if($canManage && ! $personnel->isDraft() && $observedSlotCount > 0 && $inventory->terminal)
                                <form method="POST" action="{{ route('access.users.fingerprints.push', [$personnel, $inventory->terminal]) }}" style="margin:0;">
                                    @csrf
                                    <button type="submit" class="btn btn-outline" style="padding:.2rem .5rem;font-size:.72rem;">
                                        <i class="fa-solid fa-fingerprint"></i> Push recorded print
                                    </button>
                                </form>
                                @if($conflictingDeviceId)
                                    <form method="POST" action="{{ route('access.users.fingerprints.link', [$personnel, $inventory->terminal]) }}" style="margin:0;"
                                          onsubmit="return confirm('Confirm that device ID {{ addslashes($conflictingDeviceId) }} on {{ addslashes($inventory->terminal->name) }} belongs to {{ addslashes($personnel->name) }}? This will link it and grant door access.')">
                                        @csrf
                                        <input type="hidden" name="device_employee_no" value="{{ $conflictingDeviceId }}">
                                        <button type="submit" class="btn btn-primary" style="padding:.2rem .55rem;font-size:.72rem;">
                                            Link ID {{ $conflictingDeviceId }} &amp; grant
                                        </button>
                                    </form>
                                @endif
                            @endif
                            <span class="badge badge-muted">None enrolled</span>
                        @endif
                    </div>
                </div>
                <div class="hint">Slots: {{ $inventory->slotNumbers() !== [] ? '#'.implode(', #', $inventory->slotNumbers()) : '—' }} · Checked {{ $inventory->checked_at?->timezone($tz)->format('d M Y H:i') ?? '—' }}</div>
            </div>
        @empty
            <p class="hint">Fingerprint status has not been checked on an online terminal yet.</p>
        @endforelse

        <p class="hint" style="margin-top:.75rem;">
            Fingerprint templates stay on the terminal. This application stores only verified slot numbers and check times.
            Door access remains independent of fingerprint enrollment.
        </p>
    </div>

    <div class="table-card">
        <div class="table-header" style="padding-bottom:.5rem;">
            <h3 style="margin:0;font-size:.95rem;">Controller deployment</h3>
            @if($canManage && ! $personnel->isDraft())
                <form method="POST" action="{{ route('access.users.sync', $personnel) }}" style="margin:0;">
                    @csrf
                    <button class="btn btn-outline" style="padding:.3rem .6rem;font-size:.75rem;" type="submit">
                        <i class="fa-solid fa-rotate"></i> Sync now
                    </button>
                </form>
            @endif
        </div>
        @include('access.partials.controller-states', ['controllerStates' => $controllerStates])
    </div>
</div>

<div class="table-card" style="margin-bottom:1.25rem;">
    <div class="table-header">
        <h3 style="margin:0;font-size:.95rem;">Door permissions</h3>
        <span class="hint">{{ $grantedDoors->count() }} granted · {{ $grantedDoors->where('is_active', true)->count() }} in service</span>
    </div>

    @if($grantedDoors->isEmpty())
        <div style="padding:1rem 1.25rem;">
            <p class="hint" style="margin:0;">No door access has been granted yet. Select doors below and save to grant access.</p>
        </div>
    @else
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Door</th>
                        <th>Area</th>
                        <th>Controller</th>
                        <th>Granted</th>
                        <th>Expires</th>
                        <th>State</th>
                        @if($canManage && ! $personnel->isDraft())
                            <th style="width:95px;">Action</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                @foreach($grantedDoors as $door)
                    <tr>
                        <td style="font-weight:600;">{{ $door->name }}</td>
                        <td>{{ $door->areaLabel() }}</td>
                        <td>{{ $door->controllerLabel() }}</td>
                        <td class="hint">{{ $door->pivot->granted_at ? \Illuminate\Support\Carbon::parse($door->pivot->granted_at)->format('d M Y') : '—' }}</td>
                        <td class="hint">{{ $door->pivot->expires_at ? \Illuminate\Support\Carbon::parse($door->pivot->expires_at)->format('d M Y') : 'Permanent' }}</td>
                        <td>
                            @if($door->pivot->expires_at && \Illuminate\Support\Carbon::parse($door->pivot->expires_at)->isPast())
                                <span class="badge badge-danger">Expired</span>
                            @elseif($door->is_active)
                                <span class="badge badge-success">Configured</span>
                            @else
                                <span class="badge badge-muted">Door out of service</span>
                            @endif
                        </td>
                        @if($canManage && ! $personnel->isDraft())
                            <td>
                                <form method="POST" action="{{ route('access.users.doors.revoke', $personnel) }}" style="margin:0;"
                                      onsubmit="return confirm('Remove access to {{ addslashes($door->name) }}? Other doors stay granted.')">
                                    @csrf
                                    <input type="hidden" name="door_ids[]" value="{{ $door->id }}">
                                    <input type="hidden" name="confirm" value="1">
                                    <button class="btn btn-outline" type="submit" style="padding:.25rem .55rem;font-size:.74rem;color:var(--danger);border-color:rgba(239,68,68,.35);">
                                        <i class="fa-solid fa-xmark"></i> Remove
                                    </button>
                                </form>
                            </td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($canManage && ! $personnel->isDraft())
        <div style="padding:1rem 1.25rem 1.25rem;border-top:1px solid var(--zchpc-border);">
            <form method="POST" action="{{ route('access.users.doors.sync', $personnel) }}" id="manage-doors-form">
                @csrf
                @method('PUT')

                <div style="display:flex;justify-content:space-between;gap:.75rem;flex-wrap:wrap;align-items:center;margin-bottom:.65rem;">
                    <div>
                        <div class="form-label" style="margin-bottom:.15rem;">Add or remove door permissions</div>
                        <p class="hint" style="margin:0;">Check doors to grant access or uncheck doors to remove access. Changes sync to the door controllers immediately.</p>
                    </div>
                    <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
                        <button type="button" class="btn btn-outline" id="select-all-doors" style="padding:.3rem .65rem;font-size:.75rem;">Select all</button>
                        <button type="button" class="btn btn-outline" id="clear-all-doors" style="padding:.3rem .65rem;font-size:.75rem;">Clear all</button>
                    </div>
                </div>

                @if($accessGroups->isNotEmpty())
                    <div style="margin-bottom:.75rem;">
                        <span class="form-label">Add doors from a predefined access group</span>
                        <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
                            @foreach($accessGroups as $group)
                                @if($group->doors->isNotEmpty())
                                    <button type="button" class="btn btn-outline js-apply-group"
                                            data-door-ids="{{ $group->doors->pluck('id')->toJson() }}"
                                            style="padding:.3rem .6rem;font-size:.75rem;">
                                        {{ $group->name }} ({{ $group->doors->count() }})
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endif

                @include('access.partials.door-tree', ['doors' => $availableDoors, 'selectedDoorIds' => $grantedDoorIds ?? $grantedDoors->pluck('id')->map(fn ($id): int => (int) $id)->all()])
                @error('door_ids')<p class="form-error">{{ $message }}</p>@enderror

                <div class="form-grid" style="margin-top:.75rem;">
                    <div class="form-field">
                        <label class="form-label" for="expires_at">Expires for newly added doors (optional)</label>
                        <input class="form-input" id="expires_at" type="datetime-local" name="expires_at">
                        <p class="hint">Leave empty for permanent access within the person's access window.</p>
                    </div>
                </div>

                <div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;margin-top:.75rem;">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-door-closed"></i> Save &amp; sync door permissions</button>
                </div>
            </form>
        </div>
    @endif
</div>

<div class="access-layout">
    <div class="table-card">
        <div class="table-header"><h3 style="margin:0;font-size:.95rem;">Recent access history</h3><span class="hint">Last 15 events</span></div>
        <div class="table-wrapper">
            <table>
                <thead><tr><th>Time</th><th>Door / terminal</th><th>Result</th><th>Method</th></tr></thead>
                <tbody>
                @forelse($history as $event)
                    <tr>
                        <td class="hint">{{ $event->occurred_at?->format('d M Y H:i:s') }}</td>
                        <td>{{ $event->terminal?->name ?? 'Unknown terminal' }}</td>
                        <td><span class="badge badge-{{ $event->isFailedAttempt() ? 'danger' : 'success' }}">{{ $event->outcomeLabel() }}</span></td>
                        <td class="hint">{{ $event->methodLabel() }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="hint" style="text-align:center;padding:1.25rem;">No access events recorded for this employee ID.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div>
        @if($canManage && $audits->isNotEmpty())
            <div class="table-card" style="margin-bottom:1.25rem;">
                <div class="table-header"><h3 style="margin:0;font-size:.95rem;">Access audit trail</h3><a href="{{ route('access.audit.index', ['search' => $personnel->name]) }}" class="hint">Full log</a></div>
                <div style="padding:.75rem 1.25rem;">
                    @foreach($audits as $entry)
                        <div style="border-bottom:1px solid var(--zchpc-border);padding:.45rem 0;">
                            <div style="display:flex;justify-content:space-between;gap:.5rem;">
                                <span style="font-size:.8rem;font-weight:600;">{{ $entry->actionLabel() }}</span>
                                <span class="badge badge-{{ $entry->tone() === 'muted' ? 'muted' : $entry->tone() }}">{{ $entry->outcome }}</span>
                            </div>
                            <div class="hint">{{ $entry->description }}</div>
                            <div class="hint">{{ $entry->user_name }} · {{ $entry->created_at?->format('d M Y H:i') }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        @if($canManage && ! $personnel->isDraft())
            <div class="table-card" style="padding:1.25rem;border-color:rgba(239,68,68,.25);">
                <h3 style="margin:0 0 .5rem;font-size:.95rem;color:#b91c1c;">Sensitive actions</h3>

                @if($personnel->isSuspended())
                    <form method="POST" action="{{ route('access.users.reactivate', $personnel) }}" onsubmit="return confirm('Reactivate this person? Only doors still granted will be restored.')">
                        @csrf
                        <input type="hidden" name="confirm" value="1">
                        <button class="btn btn-primary" type="submit">Reactivate access</button>
                    </form>
                    <p class="hint">Restores only the doors and access window currently on record.</p>
                @else
                    <form method="POST" action="{{ route('access.users.suspend', $personnel) }}" onsubmit="return confirm('Suspend all access for this person? Door grants are retained.')">
                        @csrf
                        <input type="hidden" name="confirm" value="1">
                        <button class="btn btn-outline" type="submit" style="color:#b45309;border-color:#b45309;">Suspend access</button>
                    </form>
                    <p class="hint">Blocks the person on every controller while keeping their profile and door grants.</p>
                @endif

                <hr style="border:0;border-top:1px solid var(--zchpc-border);margin:1rem 0;">

                <details>
                    <summary style="cursor:pointer;font-size:.82rem;font-weight:600;color:#b91c1c;">Delete this person</summary>
                    <p class="hint" style="margin-top:.4rem;">
                        The profile is removed locally immediately. Device removals are retried automatically. If a controller is offline,
                        its access may remain until it reconnects and confirms removal. Audit history is retained.
                    </p>
                    <form method="POST" action="{{ route('access.users.destroy', $personnel) }}" onsubmit="return confirm('Remove this person locally and queue deletion on their devices? Offline devices may retain access until they reconnect.')">
                        @csrf @method('DELETE')
                        <div class="form-field">
                            <label class="form-label" for="confirm_employee_no">Type <code>{{ $personnel->employee_id }}</code> to confirm</label>
                            <input class="form-input" id="confirm_employee_no" name="confirm_employee_no" required autocomplete="off">
                        </div>
                        <label style="display:flex;gap:.5rem;align-items:flex-start;font-size:.8rem;margin-bottom:.5rem;">
                            <input type="checkbox" name="confirm" value="1" required style="margin-top:.15rem;">
                            I understand offline devices may retain access until removal is confirmed.
                        </label>
                        <button class="btn btn-outline" type="submit" style="color:var(--danger);border-color:var(--danger);">Delete person</button>
                    </form>
                </details>
            </div>
        @endif
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('manage-doors-form');
    if (!form) return;

    document.getElementById('select-all-doors')?.addEventListener('click', () => {
        form.querySelectorAll('input[name="door_ids[]"]').forEach((box) => { box.checked = true; });
    });

    document.getElementById('clear-all-doors')?.addEventListener('click', () => {
        form.querySelectorAll('input[name="door_ids[]"]').forEach((box) => { box.checked = false; });
    });

    form.querySelectorAll('.js-apply-group').forEach((button) => {
        button.addEventListener('click', () => {
            const ids = JSON.parse(button.dataset.doorIds || '[]');
            ids.forEach((id) => {
                const box = form.querySelector('input[name="door_ids[]"][value="' + id + '"]');
                if (box) box.checked = true;
            });
        });
    });
})();
</script>
@endpush
