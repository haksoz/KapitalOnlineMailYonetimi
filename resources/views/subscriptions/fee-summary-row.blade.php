@php
    $issued = filled($movement->invoice?->our_invoice_number) && $movement->invoice?->our_invoice_date;
    $amount = $movement->amount_cents / 100;
    $rowDate = $issued ? $movement->invoice->our_invoice_date : $movement->created_at;
@endphp
<tr class="bg-gray-50/50 hover:bg-gray-50">
    <td class="whitespace-nowrap px-4 py-3 text-sm font-medium text-gray-900">{{ $rowDate->format('d.m.Y') }}</td>
    <td class="px-4 py-3 text-sm text-gray-700">
        <span class="font-medium">Fiyat farkı faturası</span>
        @unless ($issued)
            <span class="block whitespace-nowrap text-xs text-gray-600">{{ number_format($amount, 2, ',', '.') }} TL</span>
        @endunless
        @if ($movement->note)
            <span class="block text-xs text-gray-600">{{ $movement->note }}</span>
        @endif
    </td>
    <td class="px-4 py-3 text-right text-gray-500">—</td>
    <td class="px-4 py-3 text-gray-500">—</td>
    <td class="whitespace-nowrap px-4 py-3 text-sm">
        <x-sales-invoice-reference :invoice="$movement->invoice" :reference="$movement->invoice_reference" />
    </td>
    <td class="px-4 py-3 text-right text-gray-500">—</td>
    <td class="whitespace-nowrap px-4 py-3 text-right text-sm text-gray-700">{{ $issued ? number_format($amount, 2, ',', '.') : '—' }}</td>
    <td class="whitespace-nowrap px-4 py-3 text-right text-sm text-gray-700">{{ $issued ? number_format(-$amount, 2, ',', '.') : '—' }}</td>
</tr>
