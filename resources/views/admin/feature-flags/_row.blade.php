{{-- One feature in the list (Doc 15 section 15.12): what stops while it is off, where it stands now, and its flag's audience, days and responsible admin, with the switch. Expects $row, $flag, $state, $badges and $may. --}}
@php
    $audience = $flag === null ? [] : array_filter([
        $flag->businesses ? trans_choice(':count business named|:count businesses named', count($flag->businesses)) : null,
        $flag->percentage > 0 ? __(':percent% of businesses', ['percent' => $flag->percentage]).($flag->packages ? ' '.__('on :plans', ['plans' => implode(', ', array_map('ucfirst', $flag->packages))]) : '').($flag->countries ? ' '.__('in :countries', ['countries' => implode(', ', $flag->countries)]) : '') : null,
    ]);
    $on       = $flag ? $flag->status === 'on' : $state === 'everyone';
    $released = \App\Support\FeatureCatalog::isReleased($row['key']);
@endphp
<tr>
    <td class="min-w-[260px]">
        <span class="font-semibold text-[var(--text-primary)]">{{ $row['name'] }}</span>
        @if($row['part'])
            <span class="text-xs text-[var(--text-muted)]">{{ $row['part'] }}</span>
        @endif
        <code class="block text-xs text-[var(--text-muted)]">{{ $row['key'] }}</code>
        <span class="block text-xs mt-1 text-[var(--text-secondary)]">{{ $row['off'] ? __('Off: :what', ['what' => $row['off']]) : __('Nothing in the app asks about it: this flag can be deleted.') }}</span>
        @if($flag?->description)
            <span class="block text-xs mt-1 text-[var(--text-muted)]">{{ $flag->description }}</span>
        @endif
    </td>
    <td class="whitespace-nowrap"><span class="badge {{ $badges[$state] }}">{{ __(\App\Models\Admin\FeatureFlag::STATES[$state]) }}</span></td>
    @if($flag)
        <td class="text-xs text-[var(--text-secondary)]">{{ $audience ? implode(' · ', $audience) : __('Nobody yet') }}</td>
        <td class="text-xs whitespace-nowrap">
            {{ $flag->starts_at ? __('From :day', ['day' => $flag->starts_at->format('M d, Y H:i')]) : __('From when switched on') }}
            <span class="block">{{ $flag->ends_at ? __('Until :day', ['day' => $flag->ends_at->format('M d, Y H:i')]) : __('No end') }}</span>
        </td>
        <td class="text-sm">{{ $flag->responsible?->name ?? '-' }}</td>
    @else
        <td colspan="3" class="text-xs text-[var(--text-muted)]">{{ $state === 'everyone' ? __('Every business. It has no flag.') : __('Nobody, until a flag opens it.') }}</td>
    @endif
    <td class="text-end whitespace-nowrap">
        @if($may('admin.feature-flags.switch'))
            <form action="{{ route('admin.feature-flags.switch', $row['key']) }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="on" value="{{ $on ? 0 : 1 }}">
                <button type="submit" class="btn btn-xs {{ $on ? 'bg-[var(--danger-light)] text-[var(--danger)]' : 'btn-secondary' }}">
                    <i data-lucide="{{ $on ? 'power-off' : 'power' }}" class="w-3.5 h-3.5"></i>{{ $on ? __('Switch Off') : __('Switch On') }}
                </button>
            </form>
        @endif
        @if(! $flag && $may('admin.feature-flags.create'))
            <a href="{{ route('admin.feature-flags.create', ['feature' => $row['key']]) }}" class="btn btn-xs btn-secondary"><i data-lucide="flag" class="w-3.5 h-3.5"></i>{{ __('Choose Who Has It') }}</a>
        @endif
        @if($flag && $may('admin.feature-flags.edit'))
            <a href="{{ route('admin.feature-flags.edit', $flag->id) }}" class="btn btn-xs btn-secondary" title="{{ __('Edit') }}"><i data-lucide="edit-2" class="w-3.5 h-3.5"></i></a>
        @endif
        @if($flag && ($flag->status === 'off' || $released) && $may('admin.feature-flags.destroy'))
            <button type="button" class="btn btn-xs bg-[var(--danger-light)] text-[var(--danger)]" title="{{ __('Remove the flag') }}" onclick="openConfirmModal('delete-flag-{{ $flag->id }}')"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i></button>
            <x-confirm-modal
                id="delete-flag-{{ $flag->id }}"
                :title="__('Remove This Flag?')"
                :message="$released ? __(':name is on for every business once its flag is gone.', ['name' => $row['name']]) : __(':name stays off once its flag is gone. Nothing made while it was on is removed.', ['name' => $row['name']])"
                :action="route('admin.feature-flags.destroy', $flag->id)"
                method="DELETE"
                :confirm-text="__('Remove')"
                confirm-class="btn-danger"
                icon="trash-2"
            />
        @endif
    </td>
</tr>
