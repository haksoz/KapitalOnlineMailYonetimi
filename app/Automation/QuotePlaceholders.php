<?php

namespace App\Automation;

use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Subscription;
use App\Services\QuoteMath;

final class QuotePlaceholders
{
    /**
     * @return array<string, string>
     */
    public static function forQuote(Quote $quote, bool $htmlLines = false): array
    {
        $quote->loadMissing(['customerCari', 'items.options']);
        $cari = $quote->customerCari;
        $contexts = collect($quote->renewalContexts());
        $priceTable = $htmlLines
            ? ($quote->isFirm() ? self::firmLinesHtml($quote) : self::optionalPriceTableHtml($quote))
            : self::lines($quote);
        $lines = $quote->isOptional()
            ? self::optionalLines($priceTable, $htmlLines)
            : $priceTable;

        return [
            '{musteri}' => (string) ($cari?->short_name ?: $cari?->name ?: ''),
            '{tur}' => Quote::typeLabel($quote->type),
            '{teklif_no}' => (string) $quote->quote_number,
            '{teklif_turu}' => Quote::typeLabel($quote->type),
            '{tarih}' => $quote->created_at?->timezone('Europe/Istanbul')->format('d.m.Y') ?? '—',
            '{gecerlilik}' => $quote->valid_until?->format('d.m.Y') ?? '—',
            '{satici}' => self::seller($quote),
            '{cari_unvani}' => (string) ($cari?->name ?: '—'),
            '{alici}' => self::buyer($quote),
            '{kalemler}' => $lines,
            '{fiyat_tablosu}' => $priceTable,
            '{yenileme_aciklamasi}' => $quote->renewalText(),
            '{abonelik_ozeti}' => $contexts->map(fn (array $context) => '• '.$context['product_name'].' · '.$context['quantity'].' lisans'
                .' · Dönem bitişi '.\Carbon\Carbon::parse($context['end_date'])->format('d.m.Y')
                .' · Otomatik yenileme '.($context['auto_renew'] ? 'açık' : 'kapalı'))->implode("\n"),
            '{abonelik_urun}' => $contexts->pluck('product_name')->implode(', '),
            '{abonelik_lisans_adedi}' => $contexts->isEmpty() ? '' : (string) $contexts->sum('quantity'),
            '{abonelik_bitis_tarihi}' => $contexts->map(fn ($context) => \Carbon\Carbon::parse($context['end_date'])->format('d.m.Y'))->unique()->implode(', '),
            '{abonelik_otomatik_yenileme}' => $contexts->map(fn ($context) => $context['auto_renew'] ? 'Açık' : 'Kapalı')->unique()->implode(', '),
            '{dinamik_kosullar}' => self::warnings($quote),
            '{not}' => trim((string) $quote->notes),
            '{kosullar}' => self::terms(),
        ];
    }

    /**
     * Şablon metnini kaçışlayıp teklif tablolarını HTML olarak ekler.
     */
    public static function renderPreview(string $template, Quote $quote): string
    {
        $template = self::filterRenewalBlocks($template, $quote);
        $replacements = self::forQuote($quote, htmlLines: true);
        $htmlTokens = ['{kalemler}', '{fiyat_tablosu}'];
        $slots = [];
        foreach ($htmlTokens as $index => $token) {
            $slot = '%%HTMLTOKEN'.$index.'%%';
            $slots[$slot] = $replacements[$token] ?? '';
            $template = str_replace($token, $slot, $template);
        }

        $html = nl2br(e($template), false);
        foreach ($replacements as $token => $value) {
            if (in_array($token, $htmlTokens, true)) {
                continue;
            }
            $html = str_replace($token, nl2br(e($value), false), $html);
        }
        foreach ($slots as $slot => $value) {
            $html = str_replace($slot, $value, $html);
        }

        return $html;
    }

    public static function renderText(string $template, Quote $quote, array $replacements): string
    {
        return strtr(self::filterRenewalBlocks($template, $quote), $replacements);
    }

    private static function filterRenewalBlocks(string $template, Quote $quote): string
    {
        $states = collect($quote->renewalContexts())->map(fn (array $context) => (bool) $context['auto_renew']);

        return preg_replace_callback(
            '/\{otomatik_yenileme_(acik|kapali)\}(.*?)\{\/otomatik_yenileme_\1\}/s',
            fn (array $matches) => $states->containsStrict($matches[1] === 'acik') ? $matches[2] : '',
            $template,
        );
    }

    public static function deliveredHtml(string $templateBody, Quote $quote): string
    {
        $body = self::renderPreview($templateBody, $quote);

        return '<!DOCTYPE html>'
            .'<html lang="tr"><head><meta charset="UTF-8"></head>'
            .'<body style="margin:0;padding:24px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#111827;">'
            .$body
            .'</body></html>';
    }

    /**
     * @param  list<string>  $recipients
     * @return array<string, mixed>
     */
    public static function context(Quote $quote, array $recipients): array
    {
        return [
            'recipients' => array_values($recipients),
            'placeholders' => self::forQuote($quote),
        ];
    }

    public static function eventFor(Quote $quote): EventType
    {
        if ($quote->renewal_context) {
            return $quote->isFirm() ? EventType::QuoteRenewalFirmSent : EventType::QuoteRenewalOptionalSent;
        }

        return $quote->isFirm() ? EventType::QuoteFirmSent : EventType::QuoteOptionalSent;
    }

    public static function optionalIntro(): string
    {
        return 'İhtiyaç duyduğunuz ürünleri ve adet bilgilerini bizimle paylaşmanız halinde, seçiminize uygun kesin teklifimizi hazırlayarak tarafınıza iletebiliriz.';
    }

    public static function optionalDocumentIntro(): string
    {
        return 'Tercih ettiğiniz taahhüt seçeneğini ve yeni dönemde ihtiyaç duyduğunuz lisans adedini iletirseniz kesin teklifimizi hazırlayabiliriz.';
    }

    public static function documentBody(): string
    {
        return self::skeleton(false);
    }

    public static function firmDocumentBody(): string
    {
        return self::skeleton(true);
    }

    private static function skeleton(bool $warnings): string
    {
        $afterLines = $warnings
            ? "{kalemler}\n\n{dinamik_kosullar}\n\n{not}\n\n{kosullar}"
            : "{kalemler}\n\n{not}\n\n{kosullar}";

        return "{tur}\nNo {teklif_no}\n\nTarih {tarih}\nGeçerlilik {gecerlilik}\n\nSatıcı\n{satici}\n\nAlıcı\n{alici}\n\n".$afterLines;
    }

    public static function seller(Quote $quote): string
    {
        if ($quote->isOptional()) {
            return 'KAPİTAL ONLİNE BİLGİSAYAR VE İLETİŞİM HİZ. TİC. LTD. ŞTİ.';
        }

        return implode("\n", [
            'KAPİTAL ONLİNE BİLGİSAYAR VE İLETİŞİM HİZ. TİC. LTD. ŞTİ.',
            'Orta Mah. Ordu Sok. Ozan İş Merkezi No:21/8 Kartal / İstanbul',
            'VD YAKACIK - Vergi No: 4980863169',
            'E-posta: muhasebe@ko.com.tr',
        ]);
    }

    public static function buyer(Quote $quote): string
    {
        $cari = $quote->customerCari;
        $lines = [(string) ($cari?->name ?: '—')];
        if ($quote->isFirm()) {
            if (filled($cari?->tax_number)) {
                $lines[] = 'Vergi No: '.$cari->tax_number;
            }
            if (filled($cari?->email)) {
                $lines[] = 'E-posta: '.$cari->email;
            }
        }

        return implode("\n", $lines);
    }

    public static function warnings(Quote $quote): string
    {
        if (! $quote->isFirm()) {
            return '';
        }

        $lines = ['- Birim fiyatlara KDV dahil değildir.'];
        foreach (self::firmPaymentNotes($quote) as $note) {
            $lines[] = '- '.$note;
        }

        return implode("\n", $lines);
    }

    public static function terms(): string
    {
        return implode("\n", [
            '1. Sipariş geçildikten sonra iade veya iptal hakkı yoktur.',
            '2. Sipariş geçilirken bir sonraki sene otomatik yenileme yapılıp yapılmayacağının iletilmesi rica edilir. Otomatik yenileme fiyatı sabitlemez. Fiyatlarda değişim var ise bilgi verilir.',
            '3. Taahhütlü siparişlerde 12 ay içerisinde adet azaltma hakkı bulunmamaktadır.',
            '4. Taahhütlü siparişlerde 12 ay içerisinde istenilen zaman adet arttırma yapılabilir, kalan gün sayısı üzerinden fatura kesilir.',
            '5. Aylık taahhütsüz geçilen siparişlerde fiyat koruması yoktur, üyelik devam ettiği sürece aylık olarak her ayın güncel fiyatları ile faturalandırılır. Yıllık Taahütlü siparişerin 12 aylık toplam bedeli sipariş geçildiğinde faturalandırılır.',
            '6. Sizlerden olumlu olumsuz bilgi gelmemesi durumunda, otomatik yenileme yapılmayacak ve yenilemeler sistem tarafından otomatik durdurulacaktır.',
        ]);
    }

    private static function lines(Quote $quote): string
    {
        $blocks = [];
        foreach ($quote->items as $item) {
            $blocks[] = $quote->isFirm()
                ? self::firmLine($quote, $item)
                : self::optionalLine($quote, $item);
        }

        if ($quote->isFirm()) {
            $summary = $quote->firmSummary();
            $blocks[] = 'Ara toplam: '.$quote->formatMoney($summary['net'])
                ."\n".'KDV (%'.QuoteMath::display($quote->vat_rate).'): '.$quote->formatMoney($summary['vat'])
                ."\n".'Genel toplam: '.$quote->formatMoney($summary['gross']);
        }

        return implode("\n\n", array_filter($blocks, fn (string $block): bool => $block !== ''));
    }

    private static function optionalLine(Quote $quote, QuoteItem $item): string
    {
        $lines = [trim($item->product_name)];
        foreach (Quote::COMMITMENTS as $tip) {
            $option = $item->options->firstWhere('taahhut_tipi', $tip);
            $price = $option ? $quote->formatMoney($option->birim_satis) : '—';
            $lines[] = Quote::commitmentLabel($tip).' — '.self::paymentHint($tip).': '.$price;
        }

        return implode("\n", $lines);
    }

    private static function optionalLines(string $prices, bool $html): string
    {
        $vatNote = 'Birim fiyatlara KDV dahil değildir.';
        if (! $html) {
            return implode("\n\n", array_filter([self::optionalIntro(), $prices, $vatNote]));
        }

        return '<p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#374151;">'.e(self::optionalIntro()).'</p>'
            .$prices
            .'<p style="margin:12px 0 0;font-size:14px;color:#374151;">'.e($vatNote).'</p>';
    }

    private static function optionalPriceTableHtml(Quote $quote): string
    {
        $name = 'padding:8px 12px;border-bottom:1px solid #e5e7eb;font-size:14px;color:#111827;vertical-align:top;text-align:left;width:46%;';
        $head = 'padding:8px 6px;border-bottom:1px solid #e5e7eb;font-size:13px;font-weight:700;color:#111827;text-align:right;vertical-align:bottom;width:18%;';
        $hint = 'display:block;margin-top:4px;font-size:12px;line-height:1.35;font-weight:400;color:#6b7280;text-align:right;';
        $price = 'padding:8px 6px;border-bottom:1px solid #e5e7eb;font-size:14px;color:#111827;text-align:right;white-space:nowrap;width:18%;';

        $headers = '<th align="left" width="46%" style="'.$name.'"></th>';
        foreach (Quote::COMMITMENTS as $tip) {
            $headers .= '<th align="right" width="18%" style="'.$head.'">'.e(Quote::commitmentLabel($tip))
                .'<br><span style="'.$hint.'">'.e(self::paymentHint($tip)).'</span></th>';
        }

        $rows = '';
        foreach ($quote->items as $item) {
            $rows .= '<tr><th align="left" width="46%" style="'.$name.'font-weight:600;">'.e(trim($item->product_name)).'</th>';
            foreach (Quote::COMMITMENTS as $tip) {
                $option = $item->options->firstWhere('taahhut_tipi', $tip);
                $rows .= '<td align="right" width="18%" style="'.$price.'">'
                    .e($option ? $quote->formatMoney($option->birim_satis) : '—')
                    .'</td>';
            }
            $rows .= '</tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;table-layout:fixed;">'
            .'<tr>'.$headers.'</tr>'
            .$rows
            .'</table>';
    }

    private static function firmLine(Quote $quote, QuoteItem $item): string
    {
        return implode("\n", [
            trim($item->product_name),
            'Taahhüt: '.($item->commitmentLabel() ?: '—'),
            'Adet: '.$item->quantity,
            'Birim fiyat: '.$quote->formatMoney($item->birim_satis),
            'Tutar: '.$quote->formatMoney($item->saleTotal()),
        ]);
    }

    private static function firmLinesHtml(Quote $quote): string
    {
        $cell = 'padding:8px 10px;border-bottom:1px solid #e5e7eb;font-size:14px;color:#111827;';
        $head = 'padding:8px 10px;border-bottom:1px solid #e5e7eb;font-size:11px;letter-spacing:0.04em;text-transform:uppercase;color:#6b7280;font-weight:600;';
        $rows = '';
        foreach ($quote->items as $item) {
            $rows .= '<tr>'
                .'<td style="'.$cell.'font-weight:600;">'.e(trim($item->product_name)).'</td>'
                .'<td align="center" style="'.$cell.'text-align:center;">'.e($item->commitmentLabel() ?: '—').'</td>'
                .'<td align="center" style="'.$cell.'text-align:center;">'.e((string) $item->quantity).'</td>'
                .'<td align="right" style="'.$cell.'text-align:right;">'.e($quote->formatMoney($item->birim_satis)).'</td>'
                .'<td align="right" style="'.$cell.'text-align:right;font-weight:600;">'.e($quote->formatMoney($item->saleTotal())).'</td>'
                .'</tr>';
        }

        $summary = $quote->firmSummary();

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">'
            .'<tr>'
            .'<th align="left" style="'.$head.'">Ürün</th>'
            .'<th align="center" style="'.$head.'text-align:center;">Taahhüt</th>'
            .'<th align="center" style="'.$head.'text-align:center;">Adet</th>'
            .'<th align="right" style="'.$head.'text-align:right;">Birim fiyat</th>'
            .'<th align="right" style="'.$head.'text-align:right;">Tutar</th>'
            .'</tr>'
            .$rows
            .'</table>'
            .'<div style="margin-top:16px;text-align:right;font-size:14px;color:#374151;">'
            .'<div>Ara toplam: '.e($quote->formatMoney($summary['net'])).'</div>'
            .'<div style="margin-top:4px;">KDV (%'.e(QuoteMath::display($quote->vat_rate)).'): '.e($quote->formatMoney($summary['vat'])).'</div>'
            .'<div style="margin-top:4px;font-size:16px;font-weight:700;color:#111827;">Genel toplam: '.e($quote->formatMoney($summary['gross'])).'</div>'
            .'</div>';
    }

    /**
     * @return list<string>
     */
    private static function firmPaymentNotes(Quote $quote): array
    {
        $notes = [
            Subscription::TAAHHUT_MONTHLY_COMMITMENT => 'Aylık taahhütlü seçeneğinde yıllık taahhüt verilir, aylık ödenir.',
            Subscription::TAAHHUT_MONTHLY_NO_COMMITMENT => 'Aylık taahhütsüz seçeneğinde aylık ödenir.',
            Subscription::TAAHHUT_ANNUAL_COMMITMENT => 'Yıllık taahhütlü seçeneğinde, yıllık ödenir.',
        ];
        $used = $quote->items->pluck('taahhut_tipi')->filter()->unique();
        $lines = [];
        foreach (Quote::COMMITMENTS as $tip) {
            if ($used->contains($tip)) {
                $lines[] = $notes[$tip];
            }
        }

        return $lines;
    }

    private static function paymentHint(string $tip): string
    {
        return match ($tip) {
            Subscription::TAAHHUT_MONTHLY_COMMITMENT => 'Yıllık taahhüt, aylık ödeme',
            Subscription::TAAHHUT_MONTHLY_NO_COMMITMENT => 'Aylık ödeme',
            Subscription::TAAHHUT_ANNUAL_COMMITMENT => 'Yıllık ödeme',
            default => '',
        };
    }
}
