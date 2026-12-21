<?php

namespace App\Http\Controllers;

use App\Automation\DomainEvents;
use App\Models\Cari;
use App\Models\Product;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\QuoteVersion;
use App\Models\Subscription;
use App\Models\WorkTask;
use App\Services\QuoteMath;
use App\Services\QuotePdf;
use App\Services\QuoteService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\LaravelPdf\Exceptions\CouldNotGeneratePdf;
use Symfony\Component\HttpFoundation\Response;

class QuoteController extends Controller
{
    public function __construct(
        private QuoteService $quotes,
        private DomainEvents $events,
        private QuotePdf $pdfs,
    ) {}

    public function index(Request $request): View
    {
        $quotes = Quote::query()
            ->with(['customerCari:id,name,short_name'])
            ->withCount('items')
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->string('search')->toString();
                $query->where(function ($inner) use ($search): void {
                    $inner->where('quote_number', 'like', "%{$search}%")
                        ->orWhereHas('customerCari', function ($cari) use ($search): void {
                            $cari->where('name', 'like', "%{$search}%")
                                ->orWhere('short_name', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('quotes.index', compact('quotes'));
    }

    public function create(Request $request): View|RedirectResponse
    {
        $type = old('type', $request->query('type', Quote::TYPE_OPTIONAL));
        if (! in_array($type, [Quote::TYPE_OPTIONAL, Quote::TYPE_FIRM], true)) {
            $type = Quote::TYPE_OPTIONAL;
        }

        $request->validate(['work_task_ids' => ['nullable', 'array', 'max:50'], 'work_task_ids.*' => ['integer', 'exists:work_tasks,id']]);
        $taskId = old('work_task_id', $request->query('work_task_id'));
        $task = $taskId ? WorkTask::findOrFail($taskId) : null;
        if ($task?->hasBlockingQuote()) {
            return redirect()->route('work-tasks.show', $task)->with('error', 'Bu işe bağlı devam eden bir teklif var. Mevcut teklifi kullanın.');
        }
        if ($task && (! $task->isOpen() || ! $task->cost_checked_at)) {
            return redirect()->route('work-tasks.show', $task)->with('error', 'Teklif oluşturmadan önce güncel alış fiyatını doğrulayın. İş açık olmalıdır.');
        }
        $ids = old('work_task_ids', $request->query('work_task_ids', $task ? [$task->id] : []));
        $tasks = app(\App\Services\QuoteWorkTaskService::class)->selected((array) $ids);
        $items = $this->oldItems($request);
        if ($tasks->isNotEmpty() && $items === null) {
            $items = [];
            foreach ($tasks as $task) {
                $snapshot = $task->snapshot;
                $product = Product::findOrFail($snapshot['product_id']);
                $options = [];
                foreach (Quote::COMMITMENTS as $tip) {
                    $sale = $tip === $snapshot['commitment'] ? $task->proposed_sale : $product->pricesForCommitment($tip)['satis'];
                    $options[$tip] = ['enabled' => $sale !== null && $sale !== '' ? '1' : '0', 'birim_satis' => $sale];
                }
                $items[] = ['work_task_id' => $task->id, 'product_id' => $product->id, 'quantity' => $snapshot['quantity'], 'taahhut_tipi' => $snapshot['commitment'], 'birim_satis' => $task->proposed_sale, 'options' => $options];
            }
        }

        return view('quotes.create', $this->formViewData($type, $items, null, $tasks));
    }

    public function store(Request $request): RedirectResponse
    {
        $type = $request->validate([
            'type' => ['required', 'in:'.Quote::TYPE_OPTIONAL.','.Quote::TYPE_FIRM],
        ], $this->messages())['type'];

        $data = $this->validated($request, $type);
        $quote = $this->quotes->create($data, (int) $request->user()->id);

        return redirect()->route('quotes.show', $quote)->with('success', 'Teklif oluşturuldu.');
    }

    public function show(Quote $quote): View
    {
        $quote->load([
            'customerCari',
            'items.options',
            'items.subscriptionRecord.subscription',
            'workTasks', 'items.workTask',
            'items.product:id,name',
            'sourceQuote:id,quote_number,type',
            'sourceQuoteVersion:id,quote_id,snapshot',
            'derivedQuote:id,quote_number,type,status',
            'creator:id,name',
            'approver:id,name',
        ]);

        $versions = $quote->versions()->with('creator:id,name')->latest('number')->get(['id', 'quote_id', 'number', 'snapshot', 'created_by', 'recipients', 'created_at']);

        return view('quotes.show', compact('quote', 'versions'));
    }

    public function edit(Quote $quote): View|RedirectResponse
    {
        if (! $quote->canRevise()) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Yalnızca taslak veya reddedilen teklif düzenlenebilir.');
        }

        $quote->load('items.options');

        return view('quotes.edit', $this->formViewData($quote->type, $this->oldItems(request()), $quote));
    }

    public function update(Request $request, Quote $quote): RedirectResponse
    {
        $revision = $request->boolean('revision');
        if (! ($revision ? $quote->canStartRevision() : $quote->canRevise())) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Yalnızca taslak veya reddedilen teklif düzenlenebilir.');
        }

        $data = $this->validated($request, $quote->type);
        $this->quotes->update($quote, $data, $revision);

        return redirect()->route('quotes.show', $quote)->with('success', $revision ? 'Revizyon taslağı kaydedildi.' : 'Teklif güncellendi.');
    }

    public function destroy(Quote $quote): RedirectResponse
    {
        if (! $quote->isDraft() || $quote->sent_at || $quote->versions()->exists()) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Yalnızca gönderim geçmişi olmayan taslak teklif silinebilir.');
        }

        if ($quote->derivedQuote()->exists()) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Kesin teklife dönüştürülmüş kayıt silinemez.');
        }

        DB::transaction(function () use ($quote): void {
            if ($quote->source_quote_id) {
                $source = $quote->sourceQuote;
                if ($source && $source->status === Quote::STATUS_CONVERTED) {
                    $source->status = $source->sent_at ? Quote::STATUS_SENT : Quote::STATUS_DRAFT;
                    $source->save();
                }
            }

            $quote->delete();
        });

        return redirect()->route('quotes.index')->with('success', 'Teklif silindi.');
    }

    public function customer(Quote $quote): View
    {
        $quote->load(['customerCari', 'items.options']);

        return view('quotes.customer', compact('quote'));
    }

    public function version(Quote $quote, QuoteVersion $version): View
    {
        return view('quotes.customer', ['quote' => $version->document(), 'version' => $version]);
    }

    public function versionPdf(Quote $quote, QuoteVersion $version): Response|RedirectResponse
    {
        return $this->downloadPdf($version->document(), $version);
    }

    public function revisionForm(Quote $quote): View|RedirectResponse
    {
        if (! $quote->canStartRevision()) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Bu teklif için revizyon açılamaz.');
        }

        $quote->load('items.options');

        return view('quotes.edit', $this->formViewData($quote->type, $this->oldItems(request()), $quote) + ['revision' => true]);
    }

    public function customerPdf(Quote $quote): Response|RedirectResponse
    {
        return $this->downloadPdf($quote);
    }

    private function downloadPdf(Quote $quote, ?QuoteVersion $version = null): Response|RedirectResponse
    {
        $quote->loadMissing(['customerCari', 'items.options']);

        try {
            $file = $this->pdfs->write($quote);

            return response()->file($file['path'], [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            ])->deleteFileAfterSend();
        } catch (ConnectionException|CouldNotGeneratePdf $exception) {
            report($exception);

            return redirect()
                ->route($version ? 'quotes.versions.show' : 'quotes.customer', $version ? [$quote, $version] : $quote)
                ->with('error', 'PDF oluşturulamadı. Gotenberg servisine ulaşılamadı.');
        }
    }

    public function convertForm(Quote $quote): View|RedirectResponse
    {
        if (! $quote->canConvert()) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Bu teklif kesin teklife dönüştürülemez.');
        }

        $quote->load(['customerCari', 'items.options']);

        return view('quotes.convert', compact('quote'));
    }

    public function convertStore(Request $request, Quote $quote): RedirectResponse
    {
        $data = $request->validate([
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'valid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.include' => ['nullable'],
            'lines.*.quote_item_id' => ['required', 'integer'],
            'lines.*.taahhut_tipi' => ['nullable', 'string', 'in:'.implode(',', Quote::COMMITMENTS)],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1'],
            'lines.*.birim_satis' => ['nullable', 'numeric', 'min:0'],
        ], $this->messages());

        $firm = $this->quotes->convert($quote, $data, (int) $request->user()->id);

        return redirect()->route('quotes.show', $firm)->with('success', 'Kesin teklif oluşturuldu.');
    }

    public function send(Request $request, Quote $quote): RedirectResponse
    {
        $quote->load('customerCari');
        $cari = $quote->customerCari;
        if (is_array($request->input('recipients'))) {
            $request->merge(['recipients' => array_map(fn ($email) => is_string($email) ? trim($email) : $email, $request->input('recipients'))]);
        }
        $data = $request->validate([
            'recipients' => ['required', 'array', 'min:1', 'max:50'],
            'recipients.*' => ['required', 'string', 'email', 'max:254'],
        ], [
            'recipients.required' => 'En az bir e-posta adresi seçin.',
            'recipients.min' => 'En az bir e-posta adresi seçin.',
            'recipients.*.email' => 'Geçerli bir e-posta adresi girin.',
        ]);
        $recipients = collect($data['recipients'])->unique(fn ($email) => strtolower($email))->values()->all();

        [$version, $resend] = DB::transaction(function () use ($quote, $recipients, $request) {
            $current = Quote::query()->lockForUpdate()->findOrFail($quote->id);
            if (! $current->canSendEmail()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Bu teklif e-posta ile gönderilemez.']);
            }
            $resend = $current->sent_at !== null;
            if ($current->canRevise()) {
                $this->quotes->transition($current, Quote::STATUS_SENT);
            }

            return [$this->quotes->recordVersion($current, $recipients, $request->user()->id), $resend];
        });
        $mail = $this->events->quoteSent($version->document(), $recipients, $version->id);
        if ($mail !== 'sent') {
            foreach ($quote->workTasks()->open()->get() as $task) {
                $task->record($quote->quote_number.' için e-posta henüz iletilmedi; müşteri bildirimi bekleniyor.', $request->user()->id);
            }
        }
        $message = match ($mail) {
            'sent' => $resend ? 'Teklif e-postası tekrar gönderildi.' : 'Teklif gönderildi. Fiyatlar kilitlendi ve e-posta iletildi.',
            'disabled' => 'E-posta kuralı kapalı olduğu için teklif e-postası gönderilemedi.',
            default => 'Teklif e-postası iletilemedi.',
        };

        return redirect()->route('quotes.show', $quote)->with($mail === 'sent' ? 'success' : 'error', $message);
    }

    public function approve(Request $request, Quote $quote): RedirectResponse
    {
        $this->quotes->transition($quote, Quote::STATUS_APPROVED, (int) $request->user()->id);

        return redirect()->route('quotes.show', $quote)->with('success', 'Kesin teklif onaylandı.');
    }

    public function respondItem(Request $request, Quote $quote, QuoteItem $item): RedirectResponse
    {
        abort_unless((int) $item->quote_id === (int) $quote->id, 404);
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected'], 'note' => ['nullable', 'string', 'max:5000']]);
        app(\App\Services\QuoteResponseService::class)->save($quote, $item->id, $data['decision'], $data['note'] ?? null, $request->user()->id);

        return back()->with('success', 'Kalem için müşteri yanıtı kaydedildi.');
    }

    public function reject(Quote $quote): RedirectResponse
    {
        $this->quotes->transition($quote, Quote::STATUS_REJECTED);

        return redirect()->route('quotes.show', $quote)->with('success', 'Teklif reddedildi.');
    }

    public function cancel(Quote $quote): RedirectResponse
    {
        $this->quotes->transition($quote, Quote::STATUS_CANCELLED);

        return redirect()->route('quotes.show', $quote)->with('success', 'Teklif iptal edildi.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function oldItems(Request $request): ?array
    {
        $items = $request->old('items');

        return is_array($items) ? $items : null;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $oldItems
     * @return array<string, mixed>
     */
    private function formViewData(string $type, ?array $oldItems, ?Quote $quote, WorkTask|\Illuminate\Support\Collection|null $workTask = null): array
    {
        $products = Product::query()->orderBy('name')->get([
            'id',
            'name',
            'stock_code',
            'currency',
            'alis_usd_monthly_commitment',
            'satis_usd_monthly_commitment',
            'alis_usd_monthly_no_commitment',
            'satis_usd_monthly_no_commitment',
            'alis_usd_yearly_commitment',
            'satis_usd_yearly_commitment',
        ]);

        $lines = $oldItems !== null
            ? $this->linesFromOld($oldItems)
            : ($quote ? $this->linesFromQuote($quote) : [$this->blankLine()]);

        $workTasks = $workTask instanceof WorkTask ? collect([$workTask]) : ($workTask ?? $quote?->workTasks ?? collect());
        $workTask = $workTasks->first();
        $vatRate = old('vat_rate', $quote?->vat_rate ?? ($type === Quote::TYPE_FIRM ? ($workTask ? app(\App\Services\QuoteWorkTaskService::class)->vat($workTask) : '20') : ''));
        foreach ($lines as &$line) {
            $linked = $workTasks->firstWhere('id', (int) ($line['work_task_id'] ?? 0));
            if ($linked) {
                $line['verified_cost'] = $linked->verified_cost;
                $line['source_commitment'] = $linked->snapshot['commitment'];
                $line['task_label'] = 'İş #'.$linked->id.' · Bitiş: '.$linked->snapshot['end_date'];
            }
        }
        unset($line);
        $productOptions = $this->productOptions($products);
        if ($workTask) {
            foreach ($productOptions as &$productOption) {
                if ((int) $productOption['id'] === (int) $workTask->snapshot['product_id']) {
                    $productOption['prices'][$workTask->snapshot['commitment']]['alis'] = $workTask->verified_cost;
                    $productOption['prices'][$workTask->snapshot['commitment']]['satis'] = $workTask->proposed_sale;
                }
            }
            unset($productOption);
        }

        $formConfig = [
            'type' => $type,
            'lockedType' => $quote !== null,
            'vatRate' => $vatRate === null ? '' : (string) $vatRate,
            'products' => $productOptions,
            'lines' => $lines,
            'commitmentTypes' => Quote::COMMITMENTS,
            'commitmentLabels' => Quote::commitmentLabels(),
        ];

        return [
            'type' => $type,
            'isEdit' => $quote !== null,
            'quote' => $quote,
            'workTask' => $workTask,
            'workTasks' => $workTasks,
            'formConfig' => $formConfig,
            'customerCaris' => Cari::query()
                ->whereIn('cari_type', ['customer', 'both'])
                ->orderBy('name')
                ->get(['id', 'name', 'short_name', 'tax_number', 'email']),
            'productOptions' => $productOptions,
            'lines' => $lines,
            'vatRate' => $formConfig['vatRate'],
            'commitmentTypes' => Quote::COMMITMENTS,
            'commitmentLabels' => Quote::commitmentLabels(),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @return array<int, array<string, mixed>>
     */
    private function productOptions($products): array
    {
        return $products->map(function (Product $product): array {
            $prices = [];
            foreach (Quote::COMMITMENTS as $tip) {
                $pair = $product->pricesForCommitment($tip);
                $prices[$tip] = [
                    'alis' => $pair['alis'],
                    'satis' => $pair['satis'],
                ];
            }

            $currency = $product->currency ?? Product::CURRENCY_USD;

            return [
                'id' => $product->id,
                'name' => $product->name,
                'stock_code' => $product->stock_code,
                'currency' => $currency,
                'label' => $product->name
                    .($product->stock_code ? ' ('.$product->stock_code.')' : '')
                    .' — '.($currency === Product::CURRENCY_TRY ? 'TL' : 'USD'),
                'prices' => $prices,
            ];
        })->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function linesFromQuote(Quote $quote): array
    {
        return $quote->items->map(function (QuoteItem $item): array {
            $options = [];
            foreach (Quote::COMMITMENTS as $tip) {
                $existing = $item->options->firstWhere('taahhut_tipi', $tip);
                $options[$tip] = [
                    'enabled' => $existing !== null,
                    'birim_satis' => $existing?->birim_satis !== null ? $this->inputPrice($existing->birim_satis) : '',
                ];
            }

            return [
                'key' => 'item-'.$item->id,
                'id' => $item->id,
                'work_task_id' => $item->work_task_id,
                'product_id' => (string) $item->product_id,
                'quantity' => $item->quantity,
                'taahhut_tipi' => $item->taahhut_tipi ?? Subscription::TAAHHUT_MONTHLY_COMMITMENT,
                'birim_satis' => $item->birim_satis !== null ? $this->inputPrice($item->birim_satis) : '',
                'options' => $options,
            ];
        })->all();
    }

    /**
     * @param  array<int, mixed>  $oldItems
     * @return array<int, array<string, mixed>>
     */
    private function linesFromOld(array $oldItems): array
    {
        $lines = [];
        foreach (array_values($oldItems) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $options = [];
            foreach (Quote::COMMITMENTS as $tip) {
                $option = is_array($row['options'][$tip] ?? null) ? $row['options'][$tip] : [];
                $options[$tip] = [
                    'enabled' => $this->isEnabled($option['enabled'] ?? false),
                    'birim_satis' => (string) ($option['birim_satis'] ?? ''),
                ];
            }

            $lines[] = [
                'key' => 'old-'.$index,
                'id' => $row['id'] ?? '',
                'work_task_id' => $row['work_task_id'] ?? '',
                'product_id' => (string) ($row['product_id'] ?? ''),
                'quantity' => $row['quantity'] ?? 1,
                'taahhut_tipi' => $row['taahhut_tipi'] ?? Subscription::TAAHHUT_MONTHLY_COMMITMENT,
                'birim_satis' => (string) ($row['birim_satis'] ?? ''),
                'options' => $options,
            ];
        }

        return $lines === [] ? [$this->blankLine()] : $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function blankLine(): array
    {
        $options = [];
        foreach (Quote::COMMITMENTS as $tip) {
            $options[$tip] = [
                'enabled' => false,
                'birim_satis' => '',
            ];
        }

        return [
            'key' => 'line-new',
            'id' => '',
            'product_id' => '',
            'quantity' => 1,
            'taahhut_tipi' => Subscription::TAAHHUT_MONTHLY_COMMITMENT,
            'birim_satis' => '',
            'options' => $options,
        ];
    }

    private function inputPrice(mixed $value): string
    {
        $unit = QuoteMath::unit($value);
        if ($unit === null) {
            return '';
        }

        return (string) BigDecimal::of($unit)->toScale(2, RoundingMode::HALF_UP);
    }

    private function isEnabled(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $type): array
    {
        $data = $request->validate($this->rules($type), $this->messages());
        $data['type'] = $type;
        $data['refresh_catalog'] = $request->boolean('refresh_catalog');

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(string $type): array
    {
        $rules = [
            'work_task_id' => ['nullable', 'integer', 'exists:work_tasks,id'],
            'work_task_ids' => ['nullable', 'array', 'max:50'],
            'work_task_ids.*' => ['integer', 'distinct', 'exists:work_tasks,id'],
            'customer_cari_id' => [
                'required',
                Rule::exists('caris', 'id')->where(fn ($query) => $query->whereIn('cari_type', ['customer', 'both'])),
            ],
            'valid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'refresh_catalog' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.work_task_id' => ['nullable', 'integer', 'exists:work_tasks,id'],
            'items.*.product_id' => ['required', 'exists:products,id'],
        ];

        if ($type === Quote::TYPE_FIRM) {
            $rules['vat_rate'] = ['required', 'numeric', 'min:0', 'max:100'];
            $rules['items.*.quantity'] = ['required', 'integer', 'min:1', 'max:1000000'];
            $rules['items.*.taahhut_tipi'] = ['required', 'string', 'in:'.implode(',', Quote::COMMITMENTS)];
            $rules['items.*.birim_satis'] = ['nullable', 'numeric', 'min:0'];
        } else {
            $rules['items.*.options'] = ['nullable', 'array'];
            foreach (Quote::COMMITMENTS as $tip) {
                $rules["items.*.options.$tip.enabled"] = ['nullable'];
                $rules["items.*.options.$tip.birim_satis"] = ['nullable', 'numeric', 'min:0'];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'type.required' => 'Teklif türü seçilmelidir.',
            'customer_cari_id.required' => 'Müşteri seçilmelidir.',
            'customer_cari_id.exists' => 'Müşteri bulunamadı.',
            'items.required' => 'En az bir teklif kalemi girilmelidir.',
            'items.min' => 'En az bir teklif kalemi girilmelidir.',
            'items.*.product_id.required' => 'Her kalemde ürün seçilmelidir.',
            'items.*.quantity.required' => 'Adet girilmelidir.',
            'items.*.quantity.min' => 'Adet en az 1 olmalıdır.',
            'vat_rate.required' => 'Kesin teklifte KDV oranı girilmelidir.',
            'items.*.taahhut_tipi.required' => 'Kesin teklif kaleminde taahhüt tipi seçilmelidir.',
            'lines.required' => 'Kesin teklife en az bir kalem alınmalıdır.',
            'lines.min' => 'Kesin teklife en az bir kalem alınmalıdır.',
        ];
    }
}
