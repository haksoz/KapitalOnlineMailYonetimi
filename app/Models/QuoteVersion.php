<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuoteVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['number', 'snapshot', 'recipients', 'created_by'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'recipients' => 'array'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function documentNumber(): string
    {
        return $this->snapshot['quote']['quote_number'];
    }

    public function document(): Quote
    {
        $data = $this->snapshot;
        $quote = (new Quote)->newFromBuilder($data['quote']);
        $customer = $data['customer'] ? (new Cari)->newFromBuilder($data['customer']) : null;
        $items = collect($data['items'])->map(function (array $data) {
            $item = (new QuoteItem)->newFromBuilder($data['item']);
            $item->setRelation('options', QuoteItemOption::hydrate($data['options']));

            return $item;
        });
        $quote->setRelation('customerCari', $customer);
        $quote->setRelation('items', new \Illuminate\Database\Eloquent\Collection($items));

        return $quote;
    }
}
