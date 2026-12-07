<?php

namespace App\Services;

use App\Automation\DomainEvents;
use App\Models\ExchangeRate;
use App\Models\PendingBilling;
use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PendingBillingService
{
    /**
     * Tek bir ödeme bekleyen kaydının beklenen alış/satış TL tutarlarını güncel kur ile günceller.
     * Kur verilmezse bugünkü USD efektif satış (forex_selling) kullanılır.
     *
     * @return bool Güncelleme yapıldıysa true (kur ve abonelik verisi yeterliyse)
     */
    public function refreshAmountsForRecord(PendingBilling $pendingBilling, ?float $rate = null): bool
    {
        if (! in_array($pendingBilling->status, [PendingBilling::STATUS_PENDING, PendingBilling::STATUS_POSTPONED], true)) {
            return false;
        }

        $subscription = $pendingBilling->subscription;
        if ($subscription === null) {
            return false;
        }

        $birimAlis = $subscription->usd_birim_alis !== null && $subscription->usd_birim_alis !== ''
            ? (float) $subscription->usd_birim_alis
            : null;
        $birimSatis = $subscription->usd_birim_satis !== null && $subscription->usd_birim_satis !== ''
            ? (float) $subscription->usd_birim_satis
            : null;

        if ($birimAlis === null && $birimSatis === null) {
            return false;
        }

        $quantity = $pendingBilling->quantityForPeriod();
        $isTry = $subscription->isTry();

        // Alış faturası gelmişse beklenen alış 0 TL sabit; beklenen satışı orana göre yeniden hesapla
        if ($pendingBilling->actual_alis_tl !== null && $pendingBilling->actual_alis_tl !== '') {
            $actualAlis = (float) $pendingBilling->actual_alis_tl;
            $satisTl = null;

            if ($birimAlis !== null && $birimAlis > 0 && $birimSatis !== null) {
                $satisTl = $actualAlis * ($birimSatis / $birimAlis);
            } elseif ($isTry && ($birimAlis === null || $birimAlis <= 0) && $birimSatis !== null) {
                // Sabit TL destek: alış 0/yok; satış birim × adet
                $satisTl = $birimSatis * $quantity;
            }

            $pendingBilling->update([
                'expected_satis_tl' => $satisTl,
                'amounts_updated_at' => now(),
            ]);

            return true;
        }

        if (! $isTry && $rate === null) {
            $usd = ExchangeRate::where('currency_code', 'USD')
                ->where('effective_date', Carbon::today()->toDateString())
                ->first();
            if ($usd?->forex_selling !== null && $usd->forex_selling !== '') {
                $rate = (float) $usd->forex_selling;
            } else {
                $usdLast = ExchangeRate::where('currency_code', 'USD')
                    ->whereNotNull('forex_selling')
                    ->orderByDesc('effective_date')
                    ->first();
                $rate = $usdLast?->forex_selling !== null && $usdLast->forex_selling !== '' ? (float) $usdLast->forex_selling : null;
            }
        }

        $amounts = $this->calculateUninvoicedAmounts($pendingBilling, $rate);
        if ($amounts === null) {
            return false;
        }

        $pendingBilling->update($amounts + [
            'amounts_updated_at' => now(),
        ]);

        return true;
    }

    private function calculateUninvoicedAmounts(PendingBilling $billing, ?float $usdRate): ?array
    {
        $subscription = $billing->subscription;
        $purchase = $subscription->usd_birim_alis;
        $sale = $subscription->usd_birim_satis;
        $rate = $subscription->isTry() ? 1.0 : $usdRate;

        if (($purchase === null && $sale === null)
            || (! $subscription->isTry() && ($rate === null || (float) $purchase <= 0))) {
            return null;
        }

        $quantity = $billing->quantityForPeriod();

        return [
            'expected_alis_tl' => round(max(0.0, (float) $purchase) * $quantity * $rate, 2),
            'expected_satis_tl' => $sale === null ? null : round((float) $sale * $quantity * $rate, 2),
            'period_quantity' => $quantity,
            'exchange_rate_used' => $rate,
        ];
    }

    public function saleAmountForOrder(PendingBilling $billing, ?float $usdRate): ?float
    {
        if ($billing->actual_satis_tl !== null) {
            return (float) $billing->actual_satis_tl;
        }

        $needsCorrection = $billing->expectedAmountsNeedQuantityCorrection();
        if (! $needsCorrection && $billing->expected_satis_tl !== null) {
            return (float) $billing->expected_satis_tl;
        }

        if ($billing->actual_alis_tl !== null) {
            $subscription = $billing->subscription;
            $purchase = (float) $subscription->usd_birim_alis;
            $sale = $subscription->usd_birim_satis;
            if ($sale !== null && $purchase > 0) {
                return round((float) $billing->actual_alis_tl * ((float) $sale / $purchase), 2);
            }

            return $sale !== null && $subscription->isTry()
                ? round((float) $sale * $billing->quantityForPeriod(), 2)
                : null;
        }

        $rate = $this->rateForQuantityCorrection($billing, $usdRate);

        return $this->calculateUninvoicedAmounts($billing, $rate)['expected_satis_tl'] ?? null;
    }

    public function rateForQuantityCorrection(PendingBilling $billing, ?float $usdRate): ?float
    {
        return $billing->exchange_rate_used !== null
            ? (float) $billing->exchange_rate_used
            : $usdRate;
    }

    /**
     * Beklemedeki (pending) tüm kayıtların beklenen alış/satış tutarlarını bugünkü kur ile günceller.
     *
     * @return int Güncellenen kayıt sayısı
     */
    public function refreshAllPendingAmounts(): int
    {
        $usd = ExchangeRate::where('currency_code', 'USD')
            ->where('effective_date', Carbon::today()->toDateString())
            ->first();
        if ($usd?->forex_selling !== null && $usd->forex_selling !== '') {
            $rate = (float) $usd->forex_selling;
        } else {
            $usdLast = ExchangeRate::where('currency_code', 'USD')
                ->whereNotNull('forex_selling')
                ->orderByDesc('effective_date')
                ->first();
            $rate = $usdLast?->forex_selling !== null && $usdLast->forex_selling !== '' ? (float) $usdLast->forex_selling : null;
        }

        if ($rate === null) {
            return 0;
        }

        $pending = PendingBilling::where('status', PendingBilling::STATUS_PENDING)
            ->with(['subscription.quantityChanges', 'subscription.quantityHistories'])
            ->get();

        $updated = 0;
        foreach ($pending as $pb) {
            if ($this->refreshAmountsForRecord($pb, $rate)) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Abonelik oluşturulduğunda ilk dönemi ödeme bekleyenlere ekler.
     * Koşul: baslangic_tarihi <= bugün ve baslangic_tarihi < bitis_tarihi.
     * Başlangıç gelecekteyse sipariş oluşturulmaz; dönem başında pending-billings:enqueue ekler.
     */
    public function addFirstPeriodForSubscription(Subscription $subscription): ?PendingBilling
    {
        $subscription->refresh();
        $baslangic = $subscription->baslangic_tarihi;
        $bitis = $subscription->bitis_tarihi;

        if (! $baslangic || ! $bitis) {
            return null;
        }

        // Gelecek başlangıçlı abonelik: siparişi henüz açma
        if ($baslangic->copy()->startOfDay()->gt(Carbon::today())) {
            return null;
        }

        $periodStart = $baslangic->copy();
        if ($periodStart->gte($bitis)) {
            return null;
        }

        $existing = PendingBilling::query()
            ->withDeleted()
            ->where('subscription_id', $subscription->id)
            ->where('period_start', $periodStart->toDateString())
            ->first();

        if ($existing !== null) {
            return null;
        }

        $periodEnd = $this->computePeriodEnd($periodStart, $subscription->faturalama_periyodu);

        $pending = PendingBilling::create([
            'subscription_id' => $subscription->id,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'status' => PendingBilling::STATUS_PENDING,
        ]);

        $this->refreshAmountsForRecord($pending->fresh(['subscription']));
        $fresh = $pending->fresh(['subscription.customerCari']);
        if ($fresh !== null) {
            $this->emitOrderCreated($fresh);
        }

        return $fresh ?? $pending->fresh();
    }

    /**
     * Seçilen ayda bu aboneliğin faturalama gününe denk gelen dönem başlangıcı.
     * Yıllık abonelikte ay, başlangıç ayıyla aynı değilse dönem yoktur.
     * 29-31 gibi günler kısa aylarda ayın son gününe çekilir.
     */
    public function periodStartInMonth(Subscription $subscription, int $year, int $month): ?Carbon
    {
        if ($subscription->baslangic_tarihi === null) {
            return null;
        }

        if ($subscription->faturalama_periyodu === Subscription::FATURALAMA_YEARLY) {
            if ((int) $subscription->baslangic_tarihi->month !== $month) {
                return null;
            }
        } elseif ($subscription->faturalama_periyodu !== Subscription::FATURALAMA_MONTHLY) {
            return null;
        }

        $billingDay = (int) $subscription->baslangic_tarihi->day;
        $daysInMonth = Carbon::createFromDate($year, $month, 1)->daysInMonth;
        $effectiveBillingDay = min($billingDay, $daysInMonth);

        return Carbon::createFromDate($year, $month, $effectiveBillingDay)->startOfDay();
    }

    /**
     * Sipariş motoruyla aynı koşul: baslangic_tarihi <= dönem başlangıcı < bitis_tarihi.
     * Bitiş, faturalama gününe eşitse o ay için yeni dönem açılmaz.
     */
    public function expectsPeriodInMonth(Subscription $subscription, int $year, int $month, ?Carbon $bitis = null): bool
    {
        if ($subscription->baslangic_tarihi === null) {
            return false;
        }

        $bitisDate = ($bitis ?? $subscription->bitis_tarihi)?->copy()->startOfDay();
        if ($bitisDate === null) {
            return false;
        }

        $periodStart = $this->periodStartInMonth($subscription, $year, $month);
        if ($periodStart === null) {
            return false;
        }

        $baslangic = $subscription->baslangic_tarihi->copy()->startOfDay();

        return $periodStart->gte($baslangic) && $periodStart->lt($bitisDate);
    }

    /**
     * Verilen tarihte dönem başı gelen aktif abonelikler için havuza kayıt ekler.
     * Dönem başı = aboneliğin baslangic_tarihi günü; aylık/yıllık faturalama_periyodu.
     * Koşul: baslangic_tarihi <= period_start < bitis_tarihi.
     *
     * @return int Eklenen kayıt sayısı
     */
    public function enqueueDuePeriods(Carbon $onDate): int
    {
        $day = $onDate->day;
        $year = $onDate->year;
        $month = $onDate->month;

        $subscriptions = Subscription::query()
            ->where('durum', Subscription::DURUM_ACTIVE)
            ->whereNotNull('bitis_tarihi')
            ->whereNotNull('baslangic_tarihi')
            ->get();

        $added = 0;

        foreach ($subscriptions as $subscription) {
            // Aboneliğin faturalandırma günü (29, 30, 31 gibi yüksek günler için kısa aylarda ayın son günü kullanılır).
            $billingDay = $subscription->baslangic_tarihi->day;
            $daysInMonth = Carbon::createFromDate($year, $month, 1)->daysInMonth;
            $effectiveBillingDay = min($billingDay, $daysInMonth);

            if ($effectiveBillingDay !== $day) {
                continue;
            }

            $periodStart = null;
            if ($subscription->faturalama_periyodu === Subscription::FATURALAMA_MONTHLY) {
                $periodStart = Carbon::createFromDate($year, $month, $effectiveBillingDay);
            } elseif ($subscription->faturalama_periyodu === Subscription::FATURALAMA_YEARLY) {
                if ($subscription->baslangic_tarihi->month !== $month) {
                    continue;
                }
                $periodStart = Carbon::createFromDate($year, $month, $effectiveBillingDay);
            } else {
                continue;
            }

            $baslangic = $subscription->baslangic_tarihi;
            $bitis = $subscription->bitis_tarihi;
            if ($periodStart->lt($baslangic) || $periodStart->gte($bitis)) {
                continue;
            }

            if ($this->periodOrderExists($subscription->id, $periodStart)) {
                continue;
            }

            $periodEnd = $this->computePeriodEnd($periodStart, $subscription->faturalama_periyodu);

            PendingBilling::create([
                'subscription_id' => $subscription->id,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'status' => PendingBilling::STATUS_PENDING,
            ]);
            $created = PendingBilling::query()
                ->where('subscription_id', $subscription->id)
                ->whereDate('period_start', $periodStart->toDateString())
                ->latest('id')
                ->first();
            if ($created !== null) {
                $this->emitOrderCreated($created->load('subscription.customerCari'));
            }
            $added++;
        }

        return $added;
    }

    /**
     * Bugüne (veya verilen tarihe) kadar eksik kalan dönemleri tüm aktif abonelikler için ekler.
     * baslangic_tarihi ile upToDate arasında, henüz PendingBilling kaydı olmayan her dönem için kayıt oluşturur.
     * Koşul: baslangic_tarihi <= period_start < bitis_tarihi.
     *
     * @return int Eklenen kayıt sayısı
     */
    public function enqueueMissingPeriodsUpTo(Carbon $upToDate): int
    {
        $subscriptions = Subscription::query()
            ->where('durum', Subscription::DURUM_ACTIVE)
            ->whereNotNull('bitis_tarihi')
            ->whereNotNull('baslangic_tarihi')
            ->get();

        $added = 0;

        foreach ($subscriptions as $subscription) {
            $baslangic = $subscription->baslangic_tarihi;
            $bitis = $subscription->bitis_tarihi;
            $billingDay = $baslangic->day;
            $cursor = $baslangic->copy()->startOfDay();

            while ($cursor->lte($upToDate)) {
                if ($cursor->lt($baslangic) || $cursor->gte($bitis)) {
                    $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
                    continue;
                }

                $exists = $this->periodOrderExists($subscription->id, $cursor);
                if ($exists) {
                    $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
                    continue;
                }

                $periodEnd = $this->computePeriodEnd($cursor->copy(), $subscription->faturalama_periyodu);
                PendingBilling::create([
                    'subscription_id' => $subscription->id,
                    'period_start' => $cursor->copy(),
                    'period_end' => $periodEnd,
                    'status' => PendingBilling::STATUS_PENDING,
                ]);
                $created = PendingBilling::query()
                    ->where('subscription_id', $subscription->id)
                    ->whereDate('period_start', $cursor->toDateString())
                    ->latest('id')
                    ->first();
                if ($created !== null) {
                    $this->emitOrderCreated($created->load('subscription.customerCari'));
                }
                $added++;

                $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
            }
        }

        return $added;
    }

    /**
     * Belirtilen cariye ait aktif abonelikler için, verilen tarihe kadar eksik dönem siparişlerini oluşturur.
     * Abone Takip sayfasında "Bu ay için siparişleri oluştur" aksiyonu bu metodu kullanır.
     *
     * @return int Eklenen kayıt sayısı
     */
    public function enqueueMissingPeriodsUpToForCustomer(Carbon $upToDate, int $customerCariId): int
    {
        $subscriptions = Subscription::query()
            ->where('customer_cari_id', $customerCariId)
            ->where('durum', Subscription::DURUM_ACTIVE)
            ->whereNotNull('bitis_tarihi')
            ->whereNotNull('baslangic_tarihi')
            ->get();

        $added = 0;

        foreach ($subscriptions as $subscription) {
            $baslangic = $subscription->baslangic_tarihi;
            $bitis = $subscription->bitis_tarihi;
            $billingDay = $baslangic->day;
            $cursor = $baslangic->copy()->startOfDay();

            while ($cursor->lte($upToDate)) {
                if ($cursor->lt($baslangic) || $cursor->gte($bitis)) {
                    $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
                    continue;
                }

                $exists = $this->periodOrderExists($subscription->id, $cursor);
                if ($exists) {
                    $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
                    continue;
                }

                $periodEnd = $this->computePeriodEnd($cursor->copy(), $subscription->faturalama_periyodu);
                PendingBilling::create([
                    'subscription_id' => $subscription->id,
                    'period_start' => $cursor->copy(),
                    'period_end' => $periodEnd,
                    'status' => PendingBilling::STATUS_PENDING,
                ]);
                $created = PendingBilling::query()
                    ->where('subscription_id', $subscription->id)
                    ->whereDate('period_start', $cursor->toDateString())
                    ->latest('id')
                    ->first();
                if ($created !== null) {
                    $this->emitOrderCreated($created->load('subscription.customerCari'));
                }
                $added++;

                $this->advancePeriodCursor($cursor, $subscription->faturalama_periyodu, $billingDay);
            }
        }

        return $added;
    }

    /** Seçilen abonelik ve ayın tek eksik dönemini tamamlar. */
    public function enqueueMissingPeriodForSubscriptionInMonth(int $subscriptionId, int $year, int $month): ?PendingBilling
    {
        return DB::transaction(function () use ($subscriptionId, $year, $month): ?PendingBilling {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);
            if ($subscription->durum !== Subscription::DURUM_ACTIVE || $subscription->bitis_tarihi === null) {
                return null;
            }

            $periodStart = $this->periodStartInMonth($subscription, $year, $month);
            if ($periodStart === null || $periodStart->lt($subscription->baslangic_tarihi)
                || $this->periodOrderExists($subscription->id, $periodStart)) {
                return null;
            }

            if ($periodStart->gte($subscription->bitis_tarihi)) {
                if (! $subscription->auto_renew) {
                    return null;
                }

                app(SubscriptionRenewalService::class)->processRenewalsUpToForSubscriptionIds($periodStart, [$subscription->id]);
                $subscription->refresh();
            }

            if (! $this->expectsPeriodInMonth($subscription, $year, $month)) {
                return null;
            }

            $pending = PendingBilling::create([
                'subscription_id' => $subscription->id,
                'period_start' => $periodStart,
                'period_end' => $this->computePeriodEnd($periodStart, $subscription->faturalama_periyodu),
                'status' => PendingBilling::STATUS_PENDING,
            ]);
            $this->refreshAmountsForRecord($pending->load('subscription'));
            $this->emitOrderCreated($pending->load('subscription.customerCari'));

            return $pending;
        });
    }

    /**
     * Silinen sipariş de bu dönem için vardır. Yeniden oluşturulmaz.
     */
    private function periodOrderExists(int $subscriptionId, Carbon $periodStart): bool
    {
        return PendingBilling::query()
            ->withDeleted()
            ->where('subscription_id', $subscriptionId)
            ->whereYear('period_start', $periodStart->year)
            ->whereMonth('period_start', $periodStart->month)
            ->exists();
    }

    /**
     * Dönem cursor'ını bir periyot ileri taşır.
     *
     * Aylıkta: bir ay ileri, gün = min(abonelik başlangıç günü, yeni ayın son günü).
     * Yıllıkta: bir yıl ileri, gün = min(abonelik başlangıç günü, yeni yıl/ayın son günü).
     */
    private function advancePeriodCursor(Carbon $cursor, string $faturalamaPeriyodu, int $billingDay): void
    {
        if ($faturalamaPeriyodu === Subscription::FATURALAMA_MONTHLY) {
            // Bir sonraki ayın 1. gününe git, sonra faturalandırma gününü uygula
            $year = $cursor->year;
            $month = $cursor->month;

            if ($month === 12) {
                $year++;
                $month = 1;
            } else {
                $month++;
            }

            $cursor->setDate($year, $month, 1);
        } else {
            // Yıllıkta: bir sonraki yılın aynı ayının 1. gününe git
            $year = $cursor->year + 1;
            $month = $cursor->month;
            $cursor->setDate($year, $month, 1);
        }

        $daysInMonth = $cursor->daysInMonth;
        $cursor->day = min($billingDay, $daysInMonth);
    }

    /**
     * Dönem başlangıcına göre dönem bitiş tarihi (son gün).
     */
    public function computePeriodEnd(Carbon $periodStart, string $faturalamaPeriyodu): Carbon
    {
        $copy = $periodStart->copy();
        if ($faturalamaPeriyodu === Subscription::FATURALAMA_MONTHLY) {
            $copy->addMonth()->subDay();
        } else {
            $copy->addYear()->subDay();
        }

        return $copy;
    }

    private function emitOrderCreated(PendingBilling $pending): void
    {
        app(DomainEvents::class)->orderCreated($pending);
    }
}
