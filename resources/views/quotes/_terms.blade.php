<div class="mt-6 border-t border-gray-200 pt-4 text-sm text-gray-700 space-y-3">
    @if (filled($quote->notes))
        <p class="whitespace-pre-line">{{ $quote->notes }}</p>
    @endif
    <ol class="list-none space-y-1">
        @include('quotes._term-items')
    </ol>
</div>
