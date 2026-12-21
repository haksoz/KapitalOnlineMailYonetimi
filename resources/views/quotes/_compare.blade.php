<p class="mb-4 text-sm leading-relaxed text-gray-700">{{ \App\Automation\QuotePlaceholders::optionalDocumentIntro() }}</p>

<table class="quote-compare">
    <thead>
        <tr>
            <th></th>
            @foreach (\App\Models\Quote::COMMITMENTS as $tip)
                <th>{{ \App\Models\Quote::commitmentLabel($tip) }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($quote->items as $item)
            <tr>
                <th scope="row">{{ $item->product_name }}</th>
                @foreach (\App\Models\Quote::COMMITMENTS as $tip)
                    @php $option = $item->options->firstWhere('taahhut_tipi', $tip); @endphp
                    <td>{{ $option ? $quote->formatMoney($option->birim_satis) : '—' }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>

<p class="mt-3 text-sm text-gray-700">Birim fiyatlara KDV dahil değildir.</p>
