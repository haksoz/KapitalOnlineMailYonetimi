<details>
    <summary class="cursor-pointer font-medium text-slate-700">İşlem seç</summary>
    <form method="POST" action="{{ route('caris.fees.store', ['cari' => $cari, 'subscription' => $subscription] + $listFilters) }}"
          x-data="{ action: '' }" class="mt-2 w-64 space-y-2">
        @csrf
        <input type="hidden" name="amount_cents" value="{{ $row['availableFeeCents'] }}">
        <p class="text-xs text-gray-600">Kullanılabilir fark {{ number_format($row['availableFeeCents'] / 100, 2, ',', '.') }} TL</p>
        <select name="action" x-model="action" required aria-label="Satış farkı işlemi" class="w-full rounded-md border-gray-300 text-sm">
            <option value="">İşlem seçin</option>
            @if ($transferTargets->isNotEmpty())
                <option value="transfer">Başka aboneliğe devret</option>
            @endif
            @if ($row['availableFeeCents'] > 0)
                <option value="invoice">Ayrı fiyat farkı faturası hazırla</option>
            @endif
            <option value="waiver">Farkı yansıtmadan kapat</option>
        </select>
        <label x-show="action === 'transfer'" x-cloak class="block text-xs text-gray-600">
            Hedef abonelik
            <select name="target_subscription_id" :required="action === 'transfer'" :disabled="action !== 'transfer'"
                    class="mt-1 w-full rounded-md border-gray-300 text-sm">
                <option value="">Abonelik seçin</option>
                @foreach ($transferTargets as $target)
                    <option value="{{ $target->id }}">{{ $target->sozlesme_no ?: '#'.$target->id }} · {{ $target->product?->name ?? '—' }}</option>
                @endforeach
            </select>
        </label>
        <label x-show="action === 'waiver'" x-cloak class="block text-xs text-gray-600">
            Kapatma gerekçesi
            <textarea name="note" maxlength="300" rows="2" :required="action === 'waiver'"
                      :disabled="action !== 'waiver'"
                      class="mt-1 w-full rounded-md border-gray-300 text-sm"></textarea>
        </label>
        <x-primary-button x-bind:disabled="!action">Uygula</x-primary-button>
    </form>
</details>
