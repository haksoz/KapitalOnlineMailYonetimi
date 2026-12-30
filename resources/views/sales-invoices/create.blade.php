<x-app-layout>
    <x-flash-messages />

    <x-page-toolbar title="Yeni Faturalandırma">
        <x-slot name="left">
            @if ($fromSelection ?? false)
                <a href="{{ route('pending-billings.index', ['status' => 'pending']) }}" class="inline-flex items-center gap-2 px-4 h-10 bg-white border border-gray-300 rounded-lg shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-slate-500 focus:ring-offset-2 touch-manipulation text-sm font-medium text-gray-700" aria-label="Siparişlere geri dön">
                    <span aria-hidden="true">&larr;</span>
                    Siparişlere geri dön
                </a>
            @else
                <a href="{{ route('sales-invoices.index') }}" class="inline-flex items-center justify-center w-10 h-10 bg-white border border-gray-300 rounded-lg shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-slate-500 focus:ring-offset-2 touch-manipulation" aria-label="Geri">
                    <span aria-hidden="true">&larr;</span>
                </a>
            @endif
        </x-slot>
    </x-page-toolbar>

    <div class="bg-white rounded-xl shadow-sm p-6 max-w-5xl">
        @if (!($fromSelection ?? false))
            <form action="{{ route('sales-invoices.create') }}" method="GET" class="mb-6">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[200px]">
                        <x-input-label for="customer_cari_id" value="Müşteri (Cari) *" />
                        <select id="customer_cari_id" name="customer_cari_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500" required>
                            <option value="">— Seçin —</option>
                            @foreach ($customerCaris as $c)
                                <option value="{{ $c->id }}" @selected((string) $customerCariId === (string) $c->id)>{{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 bg-slate-600 text-white rounded-lg font-semibold text-sm hover:bg-slate-700">
                        Siparişleri getir
                    </button>
                </div>
            </form>
        @else
            <p class="mb-4 text-sm text-gray-700">
                <span class="font-medium text-gray-900">Müşteri:</span>
                {{ $pendingBillings->first()?->subscription?->customerCari?->name ?? '—' }}
                <a href="{{ route('pending-billings.index', ['status' => 'pending']) }}" class="ml-2 text-slate-600 hover:text-slate-800 text-sm">← Siparişlere dön</a>
            </p>
        @endif

        @if ($customerCariId && $pendingBillings->isEmpty())
            <p class="text-sm text-gray-600">
                Bu müşteri için bekleyen (henüz faturalanmamış) sipariş kaydı yok.
            </p>
        @endif

        @if ($pendingBillings->isNotEmpty())
            <form action="{{ route('sales-invoices.store') }}" method="POST" id="sales-invoice-create-form">
                @csrf
                <input type="hidden" name="customer_cari_id" value="{{ $customerCariId }}">
                @if ($fromSelection ?? false)
                    @foreach ($pendingBillings as $pb)
                        <input type="hidden" name="pending_billing_ids[]" value="{{ $pb->id }}">
                    @endforeach
                @endif
                <div class="overflow-x-auto border border-gray-200 rounded-lg">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                @if (!($fromSelection ?? false))
                                <th scope="col" class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Seç</th>
                                @endif
                                <th scope="col" class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Açıklama</th>
                                <th scope="col" class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Dönem</th>
                                <th scope="col" class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">Adet</th>
                                <th scope="col" class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">KDV hariç birim</th>
                                <th scope="col" class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">KDV hariç toplam</th>
                                <th scope="col" class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">Önceki dönemler farkı</th>
                                <th scope="col" class="px-4 py-2 text-center text-xs font-medium text-gray-500 uppercase">Farkı ekle</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @foreach ($pendingBillings as $pb)
                                @php
                                    $amount = $saleAmounts[$pb->id];
                                    $quantity = $pb->quantityForPeriod();
                                    $vatRate = (float) ($pb->subscription->vat_rate ?? 20);
                                    $accFark = $accumulatedFarkBySubscription[$pb->subscription_id ?? 0] ?? 0;
                                    $feePool = $feePools[$pb->subscription_id] ?? [];
                                    $showFarkCheckbox = $feePool !== [];
                                @endphp
                                <tr class="hover:bg-gray-50" data-subscription-id="{{ $pb->subscription_id }}">
                                    @if (!($fromSelection ?? false))
                                    <td class="px-4 py-2">
                                        <input type="checkbox" name="pending_billing_ids[]" value="{{ $pb->id }}" class="rounded border-gray-300 text-slate-600 focus:ring-slate-500" @checked(collect(old('pending_billing_ids', []))->contains($pb->id))>
                                    </td>
                                    @endif
                                    <td class="px-4 py-2 text-sm">
                                        <span class="font-medium text-gray-900">{{ $pb->subscription->sozlesme_no }}</span>
                                        @if ($pb->subscription->product)
                                            <br><span class="text-gray-500">{{ $pb->subscription->product->name }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-sm text-gray-600">
                                        {{ $pb->period_start?->locale('tr')->translatedFormat('F Y') }}
                                    </td>
                                    <td class="px-4 py-2 text-sm text-right tabular-nums">{{ $quantity }}</td>
                                    <td class="min-w-[8rem] px-4 py-2 text-sm text-right whitespace-nowrap tabular-nums" data-net-unit>—</td>
                                    <td class="px-4 py-2 text-sm text-right">
                                        @php
                                            $suggestedAmount = $amount !== null ? number_format($amount, 2, '.', '') : '';
                                            $defaultAmount = old('line_amounts.'.$pb->id, $suggestedAmount);
                                        @endphp
                                        <input
                                            type="number"
                                            name="line_amounts[{{ $pb->id }}]"
                                            value="{{ $defaultAmount }}"
                                            step="0.01"
                                            min="0"
                                            required
                                            class="line-amount-input w-32 ml-auto block rounded-md border-gray-300 text-right text-sm shadow-sm focus:border-slate-500 focus:ring-slate-500"
                                            data-suggested-amount="{{ $suggestedAmount }}"
                                            data-expected-amount="{{ $pb->expectedAmountsNeedQuantityCorrection() ? $suggestedAmount : ($pb->expected_satis_tl ?? $suggestedAmount) }}"
                                            data-fark-amount="{{ $showFarkCheckbox ? $accFark : 0 }}"
                                            data-quantity="{{ $quantity }}"
                                            data-vat-rate="{{ $vatRate }}"
                                        >
                                        <p class="mt-1 w-44 ml-auto truncate text-xs text-gray-600 tabular-nums invisible" data-net-with-fark-wrap aria-hidden="true">
                                            Fark dahil net <span class="font-medium" data-net-with-fark></span>
                                        </p>
                                        <p class="mt-1 w-44 ml-auto truncate text-xs text-gray-600 tabular-nums">
                                            KDV dahil <span class="font-medium" data-gross-total>—</span>
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-sm text-right" data-fark-amount-cell>
                                        @if ($showFarkCheckbox)
                                            <span class="{{ $accFark > 0 ? 'text-amber-700' : 'text-slate-600' }} font-medium" data-fark-amount-value>{{ number_format($accFark, 2, ',', '.') }} ₺</span>
                                            @foreach ($feePool as $part)
                                                @if ($part['transfer'])
                                                    <p class="mt-1 text-xs text-gray-600">{{ $part['transfer']->source_contract }} devri · {{ number_format($part['amount'] / 100, 2, ',', '.') }} TL</p>
                                                @endif
                                            @endforeach
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                        <p class="mt-1 text-xs text-gray-600" data-balance-after-invoice hidden>
                                            Fatura sonrası devir <span class="whitespace-nowrap font-medium tabular-nums" data-balance-after-invoice-value></span>
                                        </p>
                                    </td>
                                    <td class="px-4 py-2 text-center" data-fark-action-cell>
                                        @if ($showFarkCheckbox)
                                            <div class="grid min-w-[8rem] place-items-center">
                                                <label class="col-start-1 row-start-1 inline-flex items-center gap-1" data-fark-checkbox-wrap>
                                                    <input
                                                        type="checkbox"
                                                        name="add_fark[]"
                                                        value="{{ $pb->id }}"
                                                        class="add-fark-checkbox rounded border-gray-300 text-slate-600 focus:ring-slate-500"
                                                        data-subscription-id="{{ $pb->subscription_id }}"
                                                        @checked(collect(old('add_fark', []))->contains($pb->id))
                                                    >
                                                    <span class="text-xs text-gray-600">Bu satıra ekle</span>
                                                </label>
                                                <span class="col-start-1 row-start-1 text-gray-400 text-xs invisible" data-fark-taken-note>Başka satıra eklendi</span>
                                            </div>
                                        @else
                                            <span class="text-gray-400 text-xs">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('pending_billing_ids')
                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                @enderror
                @error('line_amounts')
                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                @enderror
                @error('line_amounts.*')
                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                @enderror
                <div class="mt-4 flex gap-3">
                    <x-primary-button type="submit">Seçilenleri faturalandır</x-primary-button>
                    <a href="{{ route('sales-invoices.index') }}" class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">İptal</a>
                </div>
            </form>
            <script>
                (function () {
                    const form = document.getElementById('sales-invoice-create-form');
                    if (!form) return;

                    function formatTl(n) {
                        return n.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺';
                    }

                    function toCents(amount) {
                        return Math.round(Number(amount) * 100);
                    }

                    function orderIsSelected(row) {
                        const choice = row.querySelector('input[name="pending_billing_ids[]"]');
                        return choice === null || choice.checked;
                    }

                    function updateLinePrices(row, farkInCents = 0) {
                        const input = row.querySelector('.line-amount-input');
                        const quantity = Number(input.dataset.quantity);
                        const net = Math.max(0, toCents(input.value) + farkInCents);
                        const gross = net + Math.round(net * Number(input.dataset.vatRate) / 100);
                        const hasAmount = input.value !== '' && Number(input.value) >= 0;

                        row.querySelector('[data-net-unit]').textContent = hasAmount && quantity > 0
                            ? formatTl(net / quantity / 100)
                            : '—';
                        const netPreview = row.querySelector('[data-net-with-fark-wrap]');
                        const hideNetPreview = !hasAmount || farkInCents === 0;
                        netPreview.classList.toggle('invisible', hideNetPreview);
                        netPreview.setAttribute('aria-hidden', String(hideNetPreview));
                        row.querySelector('[data-net-with-fark]').textContent = formatTl(net / 100);
                        row.querySelector('[data-gross-total]').textContent = hasAmount ? formatTl(gross / 100) : '—';
                        return net;
                    }

                    function syncFarkForSubscription(subscriptionId) {
                        const rows = Array.from(form.querySelectorAll('tr[data-subscription-id="' + subscriptionId + '"]'));
                        const balance = toCents(rows[0].querySelector('.line-amount-input').dataset.farkAmount);
                        const offsets = balance === 0 && rows[0].querySelector('.add-fark-checkbox') !== null;
                        const direction = Math.sign(balance);
                        let manualShare = 0;
                        let selected = null;

                        rows.forEach(function (row) {
                            if (!orderIsSelected(row)) return;

                            const input = row.querySelector('.line-amount-input');
                            if (input.value !== '' && input.dataset.suggestedAmount !== '') {
                                const difference = toCents(input.value) - toCents(input.dataset.suggestedAmount);
                                manualShare += Math.max(0, direction * difference);
                            }
                            const checkbox = row.querySelector('.add-fark-checkbox');
                            if (selected === null && checkbox?.checked) selected = checkbox;
                        });

                        const remaining = direction * Math.max(0, Math.abs(balance) - manualShare);
                        let balanceAfterInvoice = balance;
                        rows.forEach(function (row) {
                            const checkbox = row.querySelector('.add-fark-checkbox');
                            const orderSelected = orderIsSelected(row);
                            if (checkbox) {
                                const available = remaining !== 0 || offsets;
                                const takenElsewhere = available && selected !== null && checkbox !== selected;
                                row.querySelector('[data-fark-amount-value]').textContent = formatTl(remaining / 100);
                                row.querySelector('[data-fark-checkbox-wrap]').classList.toggle('invisible', takenElsewhere || !available);
                                row.querySelector('[data-fark-taken-note]').classList.toggle('invisible', !takenElsewhere);
                                checkbox.disabled = !orderSelected || !available || takenElsewhere;
                            }

                            const applied = checkbox && checkbox === selected && !checkbox.disabled
                                ? Math.max(-toCents(row.querySelector('.line-amount-input').value), remaining) : 0;
                            const net = updateLinePrices(row, applied);
                            const input = row.querySelector('.line-amount-input');
                            if (orderSelected && input.value !== '' && input.validity.valid) {
                                if (input.dataset.expectedAmount !== '') {
                                    balanceAfterInvoice += toCents(input.dataset.expectedAmount) - net;
                                } else {
                                    balanceAfterInvoice -= net - toCents(input.value);
                                }
                            }
                        });

                        rows.forEach(function (row) {
                            const preview = row.querySelector('[data-balance-after-invoice]');
                            preview.hidden = !orderIsSelected(row) || balanceAfterInvoice === balance;
                            const sign = balanceAfterInvoice > 0 ? '+' : '';
                            row.querySelector('[data-balance-after-invoice-value]').textContent = sign + formatTl(balanceAfterInvoice / 100);
                        });
                    }

                    const rows = Array.from(form.querySelectorAll('tr[data-subscription-id]'));
                    const subscriptions = new Set(rows.map(row => row.dataset.subscriptionId));

                    form.addEventListener('input', function (event) {
                        if (event.target.matches('.line-amount-input')) {
                            syncFarkForSubscription(event.target.closest('tr').dataset.subscriptionId);
                        }
                    });

                    form.addEventListener('change', function (event) {
                        if (!event.target.matches('.add-fark-checkbox, input[type="checkbox"][name="pending_billing_ids[]"]')) return;

                        const subscriptionId = event.target.closest('tr').dataset.subscriptionId;
                        if (event.target.matches('.add-fark-checkbox:checked')) {
                            form.querySelectorAll('.add-fark-checkbox[data-subscription-id="' + subscriptionId + '"]').forEach(function (checkbox) {
                                if (checkbox !== event.target) checkbox.checked = false;
                            });
                        }
                        syncFarkForSubscription(subscriptionId);
                    });

                    subscriptions.forEach(syncFarkForSubscription);
                })();
            </script>
        @endif
    </div>
</x-app-layout>
