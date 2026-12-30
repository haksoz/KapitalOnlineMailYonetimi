<x-app-layout>
    <x-flash-messages />

    <x-page-toolbar :title="$cari->short_name ?: $cari->name">
        <x-slot name="left">
            <a href="{{ route('caris.index', $listFilters) }}" class="inline-flex items-center justify-center w-10 h-10 bg-white border border-gray-300 rounded-lg shadow-sm" aria-label="Cari listesine dön">
                <span aria-hidden="true">&larr;</span>
            </a>
        </x-slot>
    </x-page-toolbar>

    @php
        $detailsParameters = ['cari' => $cari] + $listFilters;
        $editing = request()->boolean('edit');
        $cariType = match ($cari->cari_type) {
            'customer' => 'Müşteri',
            'supplier' => 'Tedarikçi',
            'both' => 'Müşteri + Tedarikçi',
            default => '—',
        };
    @endphp

    <section class="mb-4 rounded-xl bg-white p-4 shadow-sm sm:p-6">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h2 class="font-semibold text-gray-900">Cari Bilgileri</h2>
            @unless ($editing)
                <a href="{{ route('caris.show', $detailsParameters + ['edit' => 1]) }}"
                   class="inline-flex items-center rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Düzenle
                </a>
            @endunless
        </div>

        @if ($editing)
            <div class="max-w-xl">
                @include('caris.edit-form', [
                    'updateParameters' => $detailsParameters + ['from_details' => 1],
                    'cancelUrl' => route('caris.show', $detailsParameters),
                ])
            </div>
        @else
            <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    'Ad / Ünvan' => $cari->name,
                    'Kısa Ad / Ünvan' => $cari->short_name,
                    'E-posta adresleri' => $cari->email,
                    'Bildirim' => $cari->canReceiveNotifications() ? 'Açık' : 'Kapalı',
                    'Vade' => $cari->hasPaymentTerm() ? $cari->odeme_vadesi_gun.' gün' : 'Peşin',
                    'Ülke Kodu' => $cari->country_code ?? 'TR',
                    'Vergi / Kimlik No' => $cari->tax_number,
                    'Cari Tipi' => $cariType,
                ] as $label => $value)
                    <div class="min-w-0">
                        <dt class="text-gray-600">{{ $label }}</dt>
                        <dd class="mt-1 break-words font-medium text-gray-900">{{ filled($value) ? $value : '—' }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>

    <section class="mb-4 rounded-xl bg-white p-4 shadow-sm sm:p-6">
        <h2 class="mb-4 font-semibold text-gray-900">Biten aboneliklerde satış farkı</h2>
        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                'Toplam satış farkı' => $endedTotal + $invoicedFees + $waivedFees,
                'Açık satış farkı' => $endedTotal,
                'Faturaya yansıtılan' => $invoicedFees,
                'Yansıtmadan kapatılan' => $waivedFees,
            ] as $label => $amount)
                <div>
                    <dt class="text-sm text-gray-600">{{ $label }}</dt>
                    <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ number_format($amount, 2, ',', '.') }} TL</dd>
                    @if ($label === 'Açık satış farkı' && $draftFees != 0)
                        <dd class="mt-1 text-xs text-gray-600">Fatura taslağına ayrılan {{ number_format($draftFees, 2, ',', '.') }} TL dahil</dd>
                    @endif
                </div>
            @endforeach
        </dl>
    </section>

    <section class="overflow-hidden rounded-xl bg-white shadow-sm">
        <h2 class="px-4 py-3 font-semibold text-gray-900">Abonelikler</h2>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-3">Sözleşme No</th>
                        <th scope="col" class="px-4 py-3">Ürün</th>
                        <th scope="col" class="px-4 py-3">Durum</th>
                        <th scope="col" class="px-4 py-3">Otomatik yenileme</th>
                        <th scope="col" class="px-4 py-3">Başlangıç</th>
                        <th scope="col" class="px-4 py-3">Dönem bitişi</th>
                        <th scope="col" class="px-4 py-3 text-right">Açık satış farkı</th>
                        <th scope="col" class="px-4 py-3">Fark işlemi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @forelse ($subscriptions as $row)
                        @php($subscription = $row['subscription'])
                        <tr class="hover:bg-slate-50 focus-within:bg-slate-50">
                            <td class="whitespace-nowrap px-4 py-3">
                                <a class="font-medium text-slate-700 underline underline-offset-2"
                                   href="{{ route('subscriptions.show', $subscription) }}">
                                    {{ $subscription->sozlesme_no ?: '#'.$subscription->id }}
                                </a>
                            </td>
                            <td class="px-4 py-3">{{ $subscription->product?->name ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $row['status'] }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $subscription->auto_renew ? 'Açık' : 'Kapalı' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $subscription->baslangic_tarihi?->format('d.m.Y') ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $subscription->bitis_tarihi?->format('d.m.Y') ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ number_format($row['openSalesDifference'], 2, ',', '.') }} TL</td>
                            <td class="min-w-[12rem] px-4 py-3">
                                @if ($transfer = $transfers->get($subscription->id))
                                    <span class="text-gray-700">Devredildi → {{ $transfer->target_contract }}</span>
                                @elseif ($row['ended'] && $row['availableFeeCents'] !== 0)
                                    @include('caris.fee-actions')
                                @elseif ($row['openSalesDifference'] != 0 && $row['availableFeeCents'] === 0)
                                    <span class="text-gray-500">Fatura taslağına alındı</span>
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-gray-500">Bu cariye ait abonelik bulunamadı.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($feeHistory->isNotEmpty())
        <x-subscription-fee-history :fee-history="$feeHistory" />
    @endif

    @if ($canDelete && ! $editing)
        <form action="{{ route('caris.destroy', $detailsParameters) }}" method="POST" class="mt-4"
              onsubmit="return confirm('Bu cariyi kalıcı olarak silmek istediğinize emin misiniz?');">
            @csrf
            @method('DELETE')
            <button type="submit" class="rounded-md border border-red-200 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">
                Cariyi sil
            </button>
        </form>
    @endif
</x-app-layout>
