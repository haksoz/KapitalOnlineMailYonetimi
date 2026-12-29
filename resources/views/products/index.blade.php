<x-app-layout>
    <x-flash-messages />

    <x-page-toolbar title="Ürünler">
        <x-slot name="right">
            <a href="{{ route('products.create') }}" class="inline-flex items-center justify-center min-h-[44px] px-4 py-2.5 bg-slate-800 border border-transparent rounded-lg font-semibold text-xs text-white uppercase tracking-widest hover:bg-slate-700 focus:outline-none focus:ring-2 focus:ring-slate-500 focus:ring-offset-2 transition w-full sm:w-auto touch-manipulation">
                Yeni Ürün
            </a>
        </x-slot>
    </x-page-toolbar>

    <form method="GET" action="{{ route('products.index') }}" class="mb-4 flex flex-wrap items-end gap-3">
        @if ($sort)
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="direction" value="{{ $direction }}">
        @endif
        <div class="min-w-[220px] flex-1">
            <x-input-label for="search" value="Ara" />
            <x-text-input id="search" name="search" type="text" class="mt-1 block w-full" :value="request('search')" placeholder="Ürün adı veya stok kodu" />
        </div>
        <div class="min-w-[140px]">
            <x-input-label for="currency" value="Para birimi" />
            <select id="currency" name="currency" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-slate-500 focus:ring-slate-500">
                <option value="">— Tümü —</option>
                <option value="USD" @selected(request('currency') === 'USD')>USD</option>
                <option value="TRY" @selected(request('currency') === 'TRY')>TL</option>
            </select>
        </div>
        <div class="pb-1">
            <x-primary-button type="submit">Filtrele</x-primary-button>
        </div>
    </form>

    @php
        $sortUrl = fn ($column, $defaultDirection = 'asc') => route('products.index', array_merge(
            request()->only('search', 'currency'),
            ['sort' => $column, 'direction' => $sort === $column ? ($direction === 'asc' ? 'desc' : 'asc') : $defaultDirection],
        ));
        $sortAria = fn ($column) => $sort === $column ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none';
        $sortIcon = fn ($column) => $sort === $column ? ($direction === 'asc' ? '↑' : '↓') : '↕';
    @endphp

    <div class="bg-white rounded-xl shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th scope="col" aria-sort="{{ $sortAria('name') }}" class="px-3 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            <a href="{{ $sortUrl('name') }}" class="whitespace-nowrap hover:underline">
                                Ürün Adı <span aria-hidden="true">{{ $sortIcon('name') }}</span>
                            </a>
                        </th>
                        <th scope="col" aria-sort="{{ $sortAria('stock_code') }}" class="px-3 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            <a href="{{ $sortUrl('stock_code') }}" class="whitespace-nowrap hover:underline">
                                Stok Kodu <span aria-hidden="true">{{ $sortIcon('stock_code') }}</span>
                            </a>
                        </th>
                        <th scope="col" class="px-2 py-3 text-center text-xs font-medium text-blue-600 uppercase tracking-wider border-l border-gray-200">Aylık Taahhütlü</th>
                        <th scope="col" class="px-2 py-3 text-center text-xs font-medium text-gray-600 uppercase tracking-wider border-l border-gray-200">Aylık Taahhütsüz</th>
                        <th scope="col" class="px-2 py-3 text-center text-xs font-medium text-emerald-600 uppercase tracking-wider border-l border-gray-200">Yıllık Taahhütlü</th>
                        <th scope="col" aria-sort="{{ $sortAria('latest_price_change_at') }}" class="px-3 py-3 text-center text-xs font-medium text-gray-500 uppercase tracking-wider border-l border-gray-200">
                            <a href="{{ $sortUrl('latest_price_change_at', 'desc') }}" class="whitespace-nowrap hover:underline">
                                Güncelleme Tarihi <span aria-hidden="true">{{ $sortIcon('latest_price_change_at') }}</span>
                            </a>
                        </th>
                        <th scope="col" class="px-3 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider border-l border-gray-200">İşlem</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    @forelse ($products as $product)
                        <tr class="hover:bg-gray-50">
                            {{-- Ürün (Ad + Servis Sağlayıcı) --}}
                            <td class="px-3 py-3">
                                <a href="{{ route('products.show', $product) }}" class="text-sm font-medium text-blue-600 hover:text-blue-800 hover:underline block">{{ $product->name }}</a>
                                <span class="text-xs text-gray-500">{{ $product->serviceProvider?->name ?? '—' }}</span>
                                <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold {{ $product->isTry() ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800' }}">{{ $product->currencyLabel() }}</span>
                            </td>
                            {{-- Stok Kodu --}}
                            <td class="px-3 py-3 whitespace-nowrap text-xs text-gray-500">{{ $product->stock_code ?? '—' }}</td>
                            {{-- Aylık Taahhütlü --}}
                            <td class="px-2 py-3 text-right text-xs border-l border-gray-100">
                                <div class="space-y-1">
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">A:</span>
                                        <span class="text-gray-600">{{ $product->alis_usd_monthly_commitment ? number_format($product->alis_usd_monthly_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">S:</span>
                                        <span class="font-semibold text-blue-700">{{ $product->satis_usd_monthly_commitment ? number_format($product->satis_usd_monthly_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end">
                                        @if($product->profit_percentage_monthly_commitment !== null)
                                            <span class="text-[10px] px-1.5 py-0.5 rounded {{ $product->profit_percentage_monthly_commitment > 0 ? 'bg-green-100 text-green-700' : ($product->profit_percentage_monthly_commitment < 0 ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600') }}">
                                                {{ $product->profit_percentage_monthly_commitment > 0 ? '+' : '' }}{{ number_format($product->profit_percentage_monthly_commitment, 0) }}%
                                            </span>
                                        @else
                                            <span class="text-[10px] text-gray-400">—</span>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            {{-- Aylık Taahhütsüz --}}
                            <td class="px-2 py-3 text-right text-xs border-l border-gray-100">
                                <div class="space-y-1">
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">A:</span>
                                        <span class="text-gray-600">{{ $product->alis_usd_monthly_no_commitment ? number_format($product->alis_usd_monthly_no_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">S:</span>
                                        <span class="font-semibold text-gray-700">{{ $product->satis_usd_monthly_no_commitment ? number_format($product->satis_usd_monthly_no_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end">
                                        @if($product->profit_percentage_monthly_no_commitment !== null)
                                            <span class="text-[10px] px-1.5 py-0.5 rounded {{ $product->profit_percentage_monthly_no_commitment > 0 ? 'bg-green-100 text-green-700' : ($product->profit_percentage_monthly_no_commitment < 0 ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600') }}">
                                                {{ $product->profit_percentage_monthly_no_commitment > 0 ? '+' : '' }}{{ number_format($product->profit_percentage_monthly_no_commitment, 0) }}%
                                            </span>
                                        @else
                                            <span class="text-[10px] text-gray-400">—</span>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            {{-- Yıllık Taahhütlü --}}
                            <td class="px-2 py-3 text-right text-xs border-l border-gray-100">
                                <div class="space-y-1">
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">A:</span>
                                        <span class="text-gray-600">{{ $product->alis_usd_yearly_commitment ? number_format($product->alis_usd_yearly_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end items-center gap-1">
                                        <span class="text-gray-500">S:</span>
                                        <span class="font-semibold text-emerald-700">{{ $product->satis_usd_yearly_commitment ? number_format($product->satis_usd_yearly_commitment, 2) : '—' }}</span>
                                    </div>
                                    <div class="flex justify-end">
                                        @if($product->profit_percentage_yearly_commitment !== null)
                                            <span class="text-[10px] px-1.5 py-0.5 rounded {{ $product->profit_percentage_yearly_commitment > 0 ? 'bg-green-100 text-green-700' : ($product->profit_percentage_yearly_commitment < 0 ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600') }}">
                                                {{ $product->profit_percentage_yearly_commitment > 0 ? '+' : '' }}{{ number_format($product->profit_percentage_yearly_commitment, 0) }}%
                                            </span>
                                        @else
                                            <span class="text-[10px] text-gray-400">—</span>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap text-center text-xs text-gray-600 border-l border-gray-100">
                                {{ $product->latest_price_change_at?->format('d.m.Y') ?? '—' }}
                            </td>
                            {{-- İşlem --}}
                            <td class="px-3 py-3 whitespace-nowrap text-right text-xs border-l border-gray-100">
                                <a href="{{ route('products.show', $product) }}" class="text-blue-600 hover:text-blue-800 font-medium">Detay</a>
                                <a href="{{ route('products.edit', $product) }}" class="text-slate-600 hover:text-slate-900 font-medium ml-2">Düzenle</a>
                                <form action="{{ route('products.destroy', $product) }}" method="POST" class="inline-block ml-2" onsubmit="return confirm('Bu ürünü silmek istediğinize emin misiniz?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-red-600 hover:text-red-800 font-medium">Sil</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-8 text-center text-sm text-gray-500">Henüz ürün eklenmemiş.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($products->hasPages())
            <div class="px-4 py-3 border-t border-gray-200 bg-gray-50">
                {{ $products->links() }}
            </div>
        @endif
    </div>
</x-app-layout>
