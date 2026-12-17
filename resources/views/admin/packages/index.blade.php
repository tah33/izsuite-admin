@extends('layouts.admin')
@section('title', __('Packages'))

@section('content')
    <div class="flex flex-wrap items-center gap-3 mb-4">
        <p class="text-sm flex-1 min-w-[240px] text-[var(--text-secondary)]">
            {{ __('The plans a business can be on. Which apps each plan includes is set in Package Access, plan by plan; a business turns them on itself, in the Apps Center.') }}
        </p>
        <a href="{{ route('admin.package-access.index') }}" class="btn btn-primary">
            <i data-lucide="grid-3x3" class="w-4 h-4"></i> {{ __('Package Access') }}
        </a>
    </div>

    <div class="card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>{{ __('Rank') }}</th>
                        <th>{{ __('Plan') }}</th>
                        <th>{{ __('Key') }}</th>
                        <th>{{ __('Price') }}</th>
                        <th>{{ __('Apps') }}</th>
                        <th>{{ __('Storage') }}</th>
                        <th>{{ __('Limits') }}</th>
                        <th>{{ __('Businesses') }}</th>
                        <th>{{ __('Offered') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($packages as $package)
                        <tr>
                            <td class="text-sm text-[var(--text-muted)]">{{ $package->rank }}</td>
                            <td class="min-w-[220px]">
                                <span class="font-semibold text-[var(--text-primary)]">{{ $package->name }}</span>
                                @if($package->description)
                                    <span class="block text-xs text-[var(--text-muted)] max-w-md">{{ $package->description }}</span>
                                @endif
                            </td>
                            <td><code class="text-xs">{{ $package->key }}</code></td>
                            <td class="text-sm whitespace-nowrap">
                                @if($package->isFree())
                                    {{ __('Free') }}
                                @elseif($package->prices->isEmpty())
                                    <span class="text-[var(--text-muted)]">{{ __('Not announced') }}</span>
                                @else
                                    {{-- The prices in force today, each currency's (Doc 15 Phase C3a). --}}
                                    @foreach($package->prices as $price)
                                        <span class="block">{{ $price->currency }} {{ $price->amount }} {{ $price->cycle === 'yearly' ? __('a year') : __('a month') }}</span>
                                    @endforeach
                                @endif
                            </td>
                            <td class="text-sm">{{ $package->apps_count }}</td>
                            <td class="text-sm">
                                @if($package->storage_limit_mb === null)
                                    <span class="text-[var(--text-muted)]">{{ __('No limit') }}</span>
                                @else
                                    {{ \App\Support\Bytes::format($package->storage_limit_mb * 1024 * 1024) }}
                                @endif
                            </td>
                            <td class="text-sm whitespace-nowrap">
                                @php
                                    $limits = array_filter([
                                        $package->business_limit !== null ? trans_choice(':count business per account|:count businesses per account', $package->business_limit) : null,
                                        $package->user_limit !== null ? trans_choice(':count user|:count users', $package->user_limit) : null,
                                        $package->location_limit !== null ? trans_choice(':count location|:count locations', $package->location_limit) : null,
                                        $package->storefront_limit !== null ? trans_choice(':count storefront|:count storefronts', $package->storefront_limit) : null,
                                        $package->storefront_page_limit !== null ? trans_choice(':count page per storefront|:count pages per storefront', $package->storefront_page_limit) : null,
                                        $package->marketing_email_limit !== null ? trans_choice(':count campaign e-mail a month|:count campaign e-mails a month', $package->marketing_email_limit, ['count' => number_format($package->marketing_email_limit)]) : null,
                                    ]);
                                @endphp
                                @if($limits)
                                    @foreach($limits as $limit)
                                        <span class="block">{{ $limit }}</span>
                                    @endforeach
                                @else
                                    <span class="text-[var(--text-muted)]">{{ __('No limits') }}</span>
                                @endif
                            </td>
                            <td class="text-sm">{{ $package->workspaces_count }}</td>
                            <td>
                                @if($package->is_active)
                                    <span class="badge badge-success">{{ __('Yes') }}</span>
                                @else
                                    <span class="badge badge-inactive">{{ __('No') }}</span>
                                @endif
                                {{-- On one cycle only, or in some countries only (Doc 15 Phase E3a). --}}
                                @unless($package->isFree())
                                    @if(count($package->cycles()) === 1)
                                        <span class="block text-xs mt-1 text-[var(--text-muted)]">{{ $package->offersCycle('yearly') ? __('Yearly only') : __('Monthly only') }}</span>
                                    @endif
                                    @if($package->countries)
                                        <span class="block text-xs mt-1 text-[var(--text-muted)]">{{ trans_choice('In :count country|In :count countries', count($package->countries)) }}</span>
                                    @endif
                                @endunless
                            </td>
                            <td class="text-end">
                                <a href="{{ route('admin.packages.edit', $package->id) }}" class="btn btn-xs btn-secondary">
                                    <i data-lucide="edit-2" class="w-3.5 h-3.5"></i> {{ __('Edit') }}
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
