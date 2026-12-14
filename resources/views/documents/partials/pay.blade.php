{{-- Under a subscription's invoice its secure link opens, while it has
     something to pay (Doc 20 Phase G3a - CustomerSubscriptionPaymentLink::
     screen): what is due, how to pay it - the accounts its PDF prints - and
     the customer's word that they did, until the business answers it. A
     plain form, posted back to the link. Shown on screen only; its styles
     are respond-styles. --}}
<section class="respond" id="pay" aria-label="Pay">
    @if (session('reported'))
        <p class="respond__note respond__note--done" role="status">{{ session('reported') }}</p>
    @endif

    @if ($errors->payment->any())
        <p class="respond__note respond__note--error" role="alert">{{ $errors->payment->first() }}</p>
    @endif

    <div class="respond__box">
        <h2>Pay This Invoice</h2>
        <p class="respond__lead">Invoice {{ $pay['number'] }}{{ $pay['due'] ? ', '.$pay['due'] : '' }}.</p>
        <p class="respond__due">{{ $pay['balance'] }} to pay</p>

        @forelse ($pay['accounts'] as $account)
            <div class="respond__account">
                <strong>{{ $account['name'] }}</strong>
                @foreach ($account['details'] as $detail)
                    <p>{{ $detail[0] }}: {{ $detail[1] }}</p>
                @endforeach
                @if ($account['instructions'])
                    <p>{{ $account['instructions'] }}</p>
                @endif
            </div>
        @empty
            <p class="respond__lead">Ask {{ $pay['business'] }} how to pay it.</p>
        @endforelse
    </div>

    @if ($pay['report'])
        <p class="respond__note">
            You told us you paid {{ $pay['report']['amount'] }} on {{ $pay['report']['paid_on'] }}, into {{ $pay['report']['into'] }}{{ $pay['report']['reference'] ? ', reference '.$pay['report']['reference'] : '' }}: we will confirm it once it reaches us.
        </p>
    @else
        @php($chosen = (string) old('payment_account_id', $pay['accounts'][0]['id'] ?? ''))

        <div class="respond__box">
            <h2>Tell Us You've Paid</h2>
            <p class="respond__lead">Once you have paid, tell {{ $pay['business'] }} here: they confirm it once it reaches them.</p>

            <form method="post" action="{{ $pay['url'] }}">
                @csrf
                <div class="respond__pair">
                    <label>Amount Paid <input name="amount" inputmode="decimal" required value="{{ old('amount', $pay['amount']) }}"></label>
                    <label>Paid On <input type="date" name="paid_on" required max="{{ $pay['today'] }}" value="{{ old('paid_on', $pay['today']) }}"></label>
                </div>
                <label>Paid Into
                    <select name="payment_account_id">
                        @foreach ($pay['accounts'] as $account)
                            <option value="{{ $account['id'] }}" @selected($chosen === (string) $account['id'])>{{ $account['name'] }}</option>
                        @endforeach
                        <option value="" @selected($chosen === '')>Another Way</option>
                    </select>
                </label>
                <div class="respond__pair">
                    <label>Reference <input name="reference" maxlength="100" value="{{ old('reference') }}"></label>
                    <label>Your Name <input name="name" maxlength="100" autocomplete="name" value="{{ old('name') }}"></label>
                </div>
                <label>Note <textarea name="note" maxlength="1000">{{ old('note') }}</textarea></label>
                <button type="submit">Tell Us You've Paid</button>
            </form>
        </div>
    @endif
</section>
