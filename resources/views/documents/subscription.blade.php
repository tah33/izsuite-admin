{{-- A subscription's confirmation (Doc 20 section 20.29 - Phase H3), drawn
     with the invoice's template and the business as it is now: its customer
     and facts - where it stands, how and when it is billed, its term - each
     line and add-on with how it is priced and what it comes to, and what each
     period comes to before tax - and, while it is billed, that taxes are
     added to each invoice. One that has ended says so across it
     (DocumentRenderer, CustomerSubscriptionSheet). --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('documents.partials.styles')
</head>
<body>
    <main class="sheet">
        @include('documents.partials.header')
        @include('documents.partials.parties')

        <table class="lines">
            <thead>
                <tr>
                    <th>{{ __('Item', [], $lang) }}</th>
                    <th>{{ __('Pricing', [], $lang) }}</th>
                    <th class="num">{{ __('Amount', [], $lang) }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($groups as [$caption, $rows])
                    @if ($caption)
                        <tr>
                            <td colspan="3"><strong>{{ __($caption, [], $lang) }}</strong></td>
                        </tr>
                    @endif
                    @foreach ($rows as $row)
                        <tr>
                            <td><div class="line-name">{{ $row['name'] }}</div></td>
                            <td>{{ $row['detail'] }}</td>
                            <td class="num">{{ $row['amount'] }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>

        @include('documents.partials.closing')
    </main>
</body>
</html>
