@props(['feeHistory', 'subscription' => null])

<section class="mt-4 overflow-hidden rounded-xl bg-white shadow-sm">
    <h2 class="px-4 py-3 font-semibold text-gray-900">Satış farkı geçmişi</h2>
    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50 text-left text-gray-600">
                <tr>
                    <th scope="col" class="px-4 py-3">Tarih</th>
                    <th scope="col" class="px-4 py-3">İşlem</th>
                    <th scope="col" class="px-4 py-3">Kaynak / Hedef</th>
                    <th scope="col" class="px-4 py-3">Tutarlar</th>
                    <th scope="col" class="px-4 py-3">Fatura</th>
                    <th scope="col" class="px-4 py-3">Açıklama</th>
                    <th scope="col" class="px-4 py-3">Kullanıcı</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @foreach ($feeHistory as $movement)
                    @php
                        $isTransfer = $movement->kind === \App\Models\SubscriptionFeeMovement::TRANSFER;
                        if ($isTransfer) {
                            $activeApplications = $movement->applicationHistory->filter(fn ($application) => $application->invoice && ! $application->reverted_at);
                            [$issued, $drafts] = $activeApplications->partition(fn ($application) => filled($application->invoice->our_invoice_number));
                            $issuedCents = $issued->sum('amount_cents');
                            $draftCents = $drafts->sum('amount_cents');
                            $remainingCents = $movement->amount_cents - $issuedCents;
                        }
                    @endphp
                    <tr>
                        <td class="whitespace-nowrap px-4 py-3">{{ $movement->created_at->format('d.m.Y H:i') }}</td>
                        <td class="px-4 py-3">
                            {{ match ($movement->kind) {
                                'transfer' => 'Aboneliğe devredildi',
                                'invoice' => 'Ayrı fiyat farkı faturası',
                                'waiver' => 'Yansıtmadan kapatıldı',
                            } }}
                            @if ($movement->reverted_at)
                                <span class="block text-xs text-gray-600">Geri alındı · {{ $movement->reverted_at->format('d.m.Y H:i') }}</span>
                            @elseif ($movement->kind === \App\Models\SubscriptionFeeMovement::WAIVER && auth()->user()->isAdmin())
                                <form method="POST"
                                      action="{{ route('caris.fees.reopen-waiver', ['cari' => $movement->cari_id, 'movement' => $movement] + ($subscription ? ['from_subscription' => 1] : request()->only(['search', 'page', 'fee_page']))) }}"
                                      onsubmit="return confirm('Kapatma geri alınsın ve tutar açık satış farkına dönsün mü?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="mt-1 text-xs font-medium text-slate-700 underline">Kapatmayı geri al</button>
                                </form>
                            @endif
                            @if ($isTransfer && ! $movement->reverted_at)
                                <span class="block text-xs text-gray-600">{{ match (true) {
                                    $remainingCents === 0 => 'Faturaya yansıtıldı',
                                    $issuedCents !== 0 => 'Kısmen yansıtıldı',
                                    $draftCents !== 0 => 'Fatura taslağına alındı',
                                    default => 'Faturaya yansıtılmayı bekliyor',
                                } }}</span>
                            @endif
                            @if (auth()->user()->isAdmin() && $movement->canCancelTransfer())
                                <form method="POST"
                                      action="{{ route('caris.fees.cancel-transfer', ['cari' => $movement->cari_id, 'movement' => $movement] + ($subscription ? ['from_subscription_id' => $subscription->id] : request()->only(['search', 'page', 'fee_page']))) }}"
                                      onsubmit="return confirm('Devir geri alınsın ve fark kaynak abonelikte yeniden işleme açılsın mı?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="mt-1 text-xs font-medium text-slate-700 underline">Devri geri al</button>
                                </form>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <div>{{ $movement->source_contract ?? '—' }}</div>
                            @if ($movement->target_contract)
                                <div class="text-xs text-gray-600"><span aria-hidden="true">↳</span><span class="sr-only">Hedef</span> {{ $movement->target_contract }}</div>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 text-xs leading-tight tabular-nums">
                            <dl class="space-y-0.5">
                                <div class="flex justify-between gap-2">
                                    <dt class="text-gray-600">{{ $isTransfer ? 'Devredilen' : 'Tutar' }}</dt>
                                    <dd class="font-semibold">{{ number_format($movement->amount_cents / 100, 2, ',', '.') }} TL</dd>
                                </div>
                                @if ($isTransfer)
                                    <div class="flex justify-between gap-2">
                                        <dt class="text-gray-600">Yansıyan</dt>
                                        <dd>{{ number_format($issuedCents / 100, 2, ',', '.') }} TL</dd>
                                    </div>
                                    <div class="flex justify-between gap-2">
                                        <dt class="text-gray-600">Kalan</dt>
                                        <dd>{{ $movement->reverted_at ? '—' : number_format($remainingCents / 100, 2, ',', '.').' TL' }}</dd>
                                    </div>
                                @endif
                            </dl>
                            @if ($isTransfer && ! $movement->reverted_at && $draftCents !== 0)
                                <span class="mt-1 block text-xs text-gray-600">Taslağa ayrılan {{ number_format($draftCents / 100, 2, ',', '.') }} TL</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            @if ($isTransfer && $movement->applicationHistory->isNotEmpty())
                                <div x-data>
                                    <button type="button" aria-haspopup="dialog" @click="$refs.invoices.showModal()"
                                            class="font-medium text-slate-700 underline">Fatura detayları</button>
                                    <dialog x-ref="invoices" aria-labelledby="fee-invoices-{{ $movement->id }}"
                                            class="m-auto w-11/12 max-w-lg whitespace-normal rounded-xl bg-white p-5 shadow-xl backdrop:bg-slate-900/50">
                                        <h3 id="fee-invoices-{{ $movement->id }}" class="font-semibold text-gray-900">Fatura detayları</h3>
                                    <ul class="mt-3 divide-y divide-gray-200">
                                        @foreach ($movement->applicationHistory->groupBy(fn ($application) => $application->invoice ? 'invoice-'.$application->invoice->id : 'movement-'.$application->id) as $applications)
                                            @php
                                                $application = $applications->first();
                                            @endphp
                                            <li class="py-2 text-sm text-gray-700">
                                                <x-sales-invoice-reference :invoice="$application->invoice" :reference="$application->invoice_reference" />
                                                <span class="block">{{ number_format($applications->sum('amount_cents') / 100, 2, ',', '.') }} TL</span>
                                                @if ($application->reverted_at)
                                                    <span class="block text-gray-600">Geri alındı</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                        <form method="dialog" class="mt-4 flex justify-end">
                                            <button type="submit" autofocus class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-slate-700">
                                                Kapat
                                            </button>
                                        </form>
                                    </dialog>
                                </div>
                            @else
                                <x-sales-invoice-reference :invoice="$movement->invoice" :reference="$movement->invoice_reference" />
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $movement->note ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $movement->author?->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($feeHistory->hasPages())
        <div class="px-4 py-3">{{ $feeHistory->links() }}</div>
    @endif
</section>
