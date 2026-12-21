<li>1. Sipariş geçildikten sonra iade veya iptal hakkı yoktur.</li>
@if ($quote->isOptional())
    <li>2. Sipariş sırasında bir sonraki dönem için otomatik yenileme tercihinizi bildirmenizi rica ederiz. Otomatik yenileme fiyatı sabitlemez. Fiyat değişiklikleri ayrıca bildirilir.</li>
    <li>3. Taahhütlü siparişlerde 12 aylık taahhüt süresince lisans adedi azaltılamaz.</li>
    <li>4. Taahhütlü siparişlerde lisans adedi dönem içinde artırılabilir. Ek lisanslar kalan gün sayısı üzerinden faturalandırılır.</li>
    <li>5. <strong>Aylık Taahhütlü:</strong> Taahhüt süresi 12 aydır ve fatura her ay düzenlenir.</li>
    <li>6. <strong>Aylık Taahhütsüz:</strong> Üyelik devam ettiği sürece her ay güncel fiyat üzerinden faturalandırılır. Fiyat koruması yoktur.</li>
    <li>7. <strong>Yıllık Taahhütlü:</strong> Taahhüt süresi 12 aydır ve dönemin toplam bedeli sipariş sırasında tek seferde faturalandırılır.</li>
    <li>8. Otomatik yenilemesi kapalı aboneliklerde, yenileme onayı iletilmediğinde yeni dönem başlatılmaz.</li>
@else
    <li>2. Sipariş geçilirken bir sonraki sene otomatik yenileme yapılıp yapılmayacağının iletilmesi rica edilir. Otomatik yenileme fiyatı sabitlemez. Fiyatlarda değişim var ise bilgi verilir.</li>
    <li>3. Taahhütlü siparişlerde 12 ay içerisinde adet azaltma hakkı bulunmamaktadır.</li>
    <li>4. Taahhütlü siparişlerde 12 ay içerisinde istenilen zaman adet arttırma yapılabilir, kalan gün sayısı üzerinden fatura kesilir.</li>
    <li>5. Aylık taahhütsüz geçilen siparişlerde fiyat koruması yoktur, üyelik devam ettiği sürece aylık olarak her ayın güncel fiyatları ile faturalandırılır. Yıllık Taahütlü siparişerin 12 aylık toplam bedeli sipariş geçildiğinde faturalandırılır.</li>
    <li>6. Sizlerden olumlu olumsuz bilgi gelmemesi durumunda, otomatik yenileme yapılmayacak ve yenilemeler sistem tarafından otomatik durdurulacaktır.</li>
@endif
