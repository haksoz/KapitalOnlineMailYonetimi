@props(['invoice' => null, 'reference' => null])

@if ($invoice)
    <a href="{{ route('sales-invoices.show', $invoice) }}" class="text-slate-700 underline">
        {{ $invoice->our_invoice_number ?: ($invoice->order_number ?: '#'.$invoice->id) }}
    </a>
    @if (blank($invoice->our_invoice_number))
        <span class="block text-xs text-gray-500">Taslak</span>
    @endif
@else
    {{ $reference ?? '—' }}
@endif
