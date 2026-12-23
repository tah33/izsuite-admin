@extends('layouts.admin')
@section('title', __('Feature Flags'))

{{-- Doc 15 section 15.12: the features the app asks about, each on for everyone or for those its flag reaches, with an emergency off switch. --}}
@php
    $role   = auth()->user()->role;
    $may    = fn (string $route) => (bool) $role?->hasPermission($route);
    $badges = ['off' => 'badge-inactive', 'scheduled' => 'badge-warning', 'live' => 'badge-success', 'ended' => 'badge-inactive', 'everyone' => 'badge-success', 'unreleased' => 'badge-inactive'];
@endphp

@section('content')
    <div class="mb-4">
        <h1 class="page-title">{{ __('Feature Flags') }}</h1>
        <p class="page-subtitle">{{ __('The features izSuite can hold back. Each is on for every business until its flag says who has it: the businesses you name, and a share of those in the countries and plans you choose, between its days. A change counts at once, and nothing made with a feature is removed.') }}</p>
    </div>

    <form action="{{ route('admin.feature-flags.index') }}" method="GET" class="flex flex-wrap items-center gap-2 mb-4">
        <div class="search-input-wrapper flex-1 min-w-[220px]">
            <i data-lucide="search" class="search-icon"></i>
            <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('Feature, app or key...') }}" class="form-input search-input w-full">
        </div>
        <div class="w-44 shrink-0">
            <select name="flag" class="form-select" aria-label="{{ __('Flag') }}">
                <option value="">{{ __('With or without a flag') }}</option>
                <option value="with" @selected(request('flag') === 'with')>{{ __('With a flag') }}</option>
                <option value="without" @selected(request('flag') === 'without')>{{ __('Without one') }}</option>
            </select>
        </div>
        <button type="submit" class="btn btn-secondary"><i data-lucide="search" class="w-4 h-4"></i>{{ __('Filter') }}</button>
        <a href="{{ route('admin.feature-flags.index') }}" class="btn btn-secondary self-stretch" title="{{ __('Reset') }}"><i data-lucide="x" class="w-4 h-4"></i></a>
    </form>

    @error('flag')
        <div class="p-3 rounded-xl mb-4 text-sm font-medium bg-[var(--danger-light)] text-[var(--danger)]">{{ $message }}</div>
    @enderror

    <div class="card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>{{ __('Feature') }}</th>
                        <th>{{ __('State') }}</th>
                        <th>{{ __('Who Has It') }}</th>
                        <th>{{ __('Days') }}</th>
                        <th>{{ __('Responsible') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @include('admin.feature-flags._row', ['flag' => $row['flag'], 'state' => $row['state']])
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-8 text-[var(--text-muted)]">
                                <i data-lucide="flag" class="w-8 h-8 mx-auto mb-2 opacity-40"></i>
                                <p>{{ __('No feature matches.') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
