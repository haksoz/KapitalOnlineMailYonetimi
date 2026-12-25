@php
    use Carbon\Carbon;
@endphp

<x-app-layout>
    <x-flash-messages />

    <x-page-toolbar title="Abone Takip" />

    <p class="mt-0.5 text-sm text-gray-500">
        Seçilen hizmet ayı için carilerin abonelik, sipariş ve fatura durumunu tek ekranda izleyin. Başka bir ayda kesilen faturalar da bağlı oldukları hizmet dönemlerinde tamamlanmış sayılır.
    </p>

    <form method="GET" action="{{ route('subscription-monitor.index') }}" class="mb-4 flex flex-wrap items-end gap-3">
        @php
            $currentYear = (int) now()->year;
            $years = range($currentYear - 2, $currentYear + 2);
        @endphp
        <div class="min-w-[140px]">
            <x-input-label for="month" value="Ay" />
            <select id="month" name="month" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
                @for ($m = 1; $m <= 12; $m++)
                    <option value="{{ $m }}" @selected($m === (int) $month)>{{ Carbon::create(null, $m, 1)->locale('tr')->translatedFormat('F') }}</option>
                @endfor
            </select>
        </div>
        <div class="min-w-[100px]">
            <x-input-label for="year" value="Yıl" />
            <select id="year" name="year" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
                @foreach ($years as $y)
                    <option value="{{ $y }}" @selected($y === (int) $year)>{{ $y }}</option>
                @endforeach
            </select>
        </div>
        <div class="min-w-[200px]">
            <x-input-label for="status" value="Durum" />
            <select id="status" name="status" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
                <option value="" @selected(($statusFilter ?? '') === '')>— Tümü —</option>
                <option value="tamamlandi" @selected(($statusFilter ?? '') === 'tamamlandi')>Tamamlandı</option>
                <option value="eksik" @selected(($statusFilter ?? '') === 'eksik')>Eksik sipariş var</option>
                <option value="faturalanmamis" @selected(($statusFilter ?? '') === 'faturalanmamis')>Faturalandırılmamış siparişler var</option>
            </select>
        </div>
        <label class="flex items-center gap-2 pb-2 text-sm font-medium text-gray-700">
            <input type="checkbox" name="alis_eksik" value="1" @checked($purchaseMissingOnly) class="rounded border-gray-300 text-slate-600 focus:ring-slate-500">
            Alış faturası eksik
        </label>
        <div class="min-w-[250px]">
            <x-input-label for="search" value="Cari Ara" />
            <input id="search" name="search" type="search" value="{{ $search }}" placeholder="Cari kısa adı veya ünvanı" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
        </div>
        <div class="min-w-[200px]">
            <x-input-label for="sozlesme_no" value="Sözleşme numarası" />
            <input id="sozlesme_no" name="sozlesme_no" type="search" value="{{ $contractNumber }}" maxlength="255" placeholder="Sözleşme numarasıyla ara" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
        </div>
        <div class="pb-1">
            <x-primary-button type="submit">Ara</x-primary-button>
        </div>
    </form>

    <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-gray-200 flex items-center justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-gray-900">
                        Cari Bazında Durum
                    </h3>
                    <p class="mt-0.5 text-xs text-gray-500">
                        {{ $monthStart->locale('tr')->translatedFormat('F Y') }} için özet.
                    </p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="w-10 px-2 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider"></th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Cari</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Abonelik</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Sipariş</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider" title="Alış faturası atanmış sipariş sayısı">Alış fat.</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Satış Fat.</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">E-Fatura / Gider</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Durum</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">İşlem</th>
                        </tr>
                    </thead>
                    @forelse ($customerSummaries as $row)
                        <tbody x-data="{ open: false }" class="bg-white divide-y divide-gray-100 border-b border-gray-200">
                            <tr @click="open = !open" class="cursor-pointer hover:bg-gray-50 transition-colors">
                                <td class="w-10 px-2 py-2 whitespace-nowrap align-middle">
                                    <span class="inline-flex text-gray-500 transition-transform" :class="{ 'rotate-90': open }">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </span>
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap">
                                    <span class="font-medium text-gray-900">
                                        {{ $row['customer']?->short_name ?: $row['customer']?->name ?? '—' }}
                                    </span>
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-900">
                                    {{ $row['subscription_count'] }}
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-900">
                                    {{ $row['pending_count'] }}
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-900">
                                    {{ $row['supplier_invoiced_count'] }}
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-900">
                                    {{ $row['billed_count'] }}
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-900">
                                    {{ $row['invoiced_count'] }}
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap">
                                    @php
                                        $status = $row['status'];
                                        $classes = match ($status) {
                                            'Eksik sipariş var' => 'bg-amber-100 text-amber-800 ring-amber-200',
                                            'Faturalandırılmamış siparişler var' => 'bg-indigo-100 text-indigo-800 ring-indigo-200',
                                            default => 'bg-emerald-100 text-emerald-800 ring-emerald-200',
                                        };
                                    @endphp
                                    <div class="flex flex-col gap-1">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ring-1 ring-inset {{ $classes }}">
                                            {{ $status }}
                                        </span>
                                        @if ($row['purchase_missing'])
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-200">
                                                Alış Eksik
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-2 whitespace-nowrap" @click.stop>
                                    @if ($row['status'] === 'Eksik sipariş var' && $row['customer']?->id && $contractNumber === '')
                                        <form action="{{ route('subscription-monitor.enqueue-missing-for-cari') }}" method="POST" class="inline" onsubmit="return confirm('Seçilen ay ({{ $monthStart->locale('tr')->translatedFormat('F Y') }}) için bu carinin eksik dönem siparişleri oluşturulacak ve gerekiyorsa ilgili aboneliklerin bitiş tarihleri bu ay sonuna kadar güncellenecek. Devam etmek istiyor musunuz?');">
                                            @csrf
                                            <input type="hidden" name="customer_cari_id" value="{{ $row['customer']->id }}">
                                            <input type="hidden" name="year" value="{{ $year }}">
                                            <input type="hidden" name="month" value="{{ $month }}">
                                            @if (!empty($statusFilter))
                                                <input type="hidden" name="status" value="{{ $statusFilter }}">
                                            @endif
                                            @if ($purchaseMissingOnly)
                                                <input type="hidden" name="alis_eksik" value="1">
                                            @endif
                                            <button type="submit" class="inline-flex items-center px-2.5 py-1.5 text-xs font-medium rounded-md text-white bg-slate-600 hover:bg-slate-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-slate-500">
                                                Bu ay için siparişleri oluştur
                                            </button>
                                        </form>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                            </tr>
                            <tr x-show="open" class="bg-gray-50/80">
                                <td colspan="9" class="px-4 py-3">
                                    <div class="text-xs font-semibold text-gray-600 uppercase tracking-wider mb-2">
                                        {{ $monthStart->locale('tr')->translatedFormat('F Y') }} — Abonelik / dönem durumları
                                    </div>
                                    <table class="min-w-full text-sm border border-gray-200 rounded-lg overflow-hidden bg-white">
                                        <thead class="bg-gray-100">
                                            <tr>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Abonelik</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Adet</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Satış</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Sipariş</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Bitiş tarihi</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Alış fat.</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">Satış fat.</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-600">E-Fatura / Gider</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($row['details'] ?? [] as $d)
                                                @php
                                                    $sub = $d['subscription'];
                                                    $pb = $d['pending_billing'];
                                                    $productLabel = $sub->product?->name ?? 'Abonelik #' . $sub->id;
                                                    $qty = (int) $sub->quantity;
                                                    $usdBirim = $sub->usd_birim_satis ? (float) $sub->usd_birim_satis : 0;
                                                    $expectedUsd = $qty * $usdBirim;
                                                    $kesinlesenTl = $pb && $pb->actual_satis_tl !== null ? (float) $pb->actual_satis_tl : null;
                                                @endphp
                                                <tr class="border-t border-gray-100">
                                                    <td class="px-3 py-2 text-gray-900">
                                                        <a href="{{ route('subscriptions.show', $sub) }}" class="text-slate-700 hover:underline">#{{ $sub->id }} — {{ $productLabel }}</a>
                                                        <div class="mt-1 text-xs text-gray-500">Sözleşme: {{ $sub->sozlesme_no }}</div>
                                                    </td>
                                                    <td class="px-3 py-2 text-gray-900">{{ $qty }}</td>
                                                    <td class="px-3 py-2 text-gray-900">
                                                        <span>{{ number_format($expectedUsd, 2, ',', '.') }} {{ $sub->currencyLabel() }}</span>
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        @if ($pb)
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-emerald-100 text-emerald-800">Var</span>
                                                        @else
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">Yok</span>
                                                            @if ($sub->durum === \App\Models\Subscription::DURUM_ACTIVE)
                                                                <form action="{{ route('subscription-monitor.enqueue-missing-for-subscription', $sub) }}" method="POST" class="mt-2" onsubmit="return confirm('#{{ $sub->id }} aboneliği için {{ $monthStart->locale('tr')->translatedFormat('F Y') }} siparişi oluşturulacak. Gerekiyorsa bu aboneliğin bitiş tarihi ilgili dönemi kapsayacak şekilde uzatılacak. Devam edilsin mi?');">
                                                                    @csrf
                                                                    <input type="hidden" name="year" value="{{ $year }}">
                                                                    <input type="hidden" name="month" value="{{ $month }}">
                                                                    @foreach (request()->only(['status', 'alis_eksik', 'search', 'sozlesme_no', 'per_page', 'page']) as $filterName => $filterValue)
                                                                        <input type="hidden" name="{{ $filterName }}" value="{{ $filterValue }}">
                                                                    @endforeach
                                                                    <button type="submit" class="inline-flex items-center px-2.5 py-1.5 text-xs font-medium rounded-md text-white bg-slate-600 hover:bg-slate-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-slate-500" aria-label="#{{ $sub->id }} aboneliğinin seçilen ay siparişini oluştur">
                                                                        Bu ayın siparişini oluştur
                                                                    </button>
                                                                </form>
                                                            @endif
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-2 text-gray-600">
                                                        @if ($sub->bitis_tarihi)
                                                            {{ $sub->bitis_tarihi->locale('tr')->translatedFormat('d M Y') }}
                                                        @else
                                                            <span class="text-gray-400">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        @if ($d['supplier_invoiced'])
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-emerald-100 text-emerald-800">Evet</span>
                                                        @else
                                                            <span class="text-gray-500">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        @if ($d['sales_fat_invoiced'] ?? false)
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-emerald-100 text-emerald-800">Evet</span>
                                                        @elseif ($d['expensed'] ?? false)
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">Gider</span>
                                                        @else
                                                            <span class="text-gray-500">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        @if ($d['sales_invoiced'])
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-emerald-100 text-emerald-800">Evet</span>
                                                            @php($salesInvoice = $pb?->salesInvoiceLine?->salesInvoice)
                                                            @if ($salesInvoice)
                                                                <a href="{{ route('sales-invoices.show', $salesInvoice) }}" class="block mt-1 text-xs text-slate-700 hover:underline">{{ $salesInvoice->our_invoice_number }}</a>
                                                                <span class="block text-xs text-gray-500">{{ $salesInvoice->our_invoice_date?->format('d.m.Y') }}</span>
                                                            @endif
                                                        @elseif ($d['expensed'] ?? false)
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800" title="{{ $d['gider_number'] ?? '' }}">
                                                                {{ $d['gider_number'] ?? 'Giderleştirildi' }}
                                                            </span>
                                                        @else
                                                            <span class="text-gray-500">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                        </tbody>
                    @empty
                        <tbody>
                            <tr>
                                <td colspan="9" class="px-4 py-6 text-center text-sm text-gray-500">
                                    Seçilen ay için aktif aboneliği olan cari bulunamadı.
                                </td>
                            </tr>
                        </tbody>
                    @endforelse
                </table>
            </div>
            @if ($customerSummaries->hasPages())
                <div class="px-4 py-3 border-t border-gray-200 bg-gray-50">
                    {{ $customerSummaries->withQueryString()->links() }}
                </div>
            @endif
    </div>

    <div class="mt-6">
        <h3 class="text-sm font-semibold text-gray-900 mb-3">Özet</h3>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4">
                <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Cari Sayısı</div>
                <div class="mt-1 text-2xl font-semibold text-gray-900">{{ $totals['customer_count'] }}</div>
            </div>
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4">
                <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Abonelik Sayısı</div>
                <div class="mt-1 text-2xl font-semibold text-gray-900">{{ $totals['subscription_count'] }}</div>
            </div>
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4">
                <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Oluşan / Alış fat. gelen</div>
                <div class="mt-1 text-2xl font-semibold text-gray-900">
                    {{ $totals['pending_count'] }} <span class="text-sm font-normal text-gray-500">/ {{ $totals['supplier_invoiced_count'] }}</span>
                </div>
            </div>
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4">
                <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Satış Faturaya Bağlı</div>
                <div class="mt-1 text-2xl font-semibold text-gray-900">{{ $totals['invoiced_count'] }}</div>
            </div>
        </div>
    </div>
</x-app-layout>

