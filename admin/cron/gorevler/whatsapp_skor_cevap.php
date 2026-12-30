<?php
/**
 * Gorev: WhatsApp Skor Cevapları
 *
 * Gorev kodu: whatsapp_skor_cevap
 * Parametreler:
 *   onizleme (bool) — açıkken kayıt değişmez, mesaj gönderilmez; yapılacaklar yalnız çıktıya yazılır
 *
 * Skor robotunun soru_jid grubuna sorduğu sorulara yetkililerin (skor ayarı "yetkili") yazdığı
 * cevapları okur, yapay zekâyla sorulara eşleştirip uygular ve gruba ne yaptığını yazar.
 * Okunan aralık: aynı moddaki (önizleme / uygulama) bir önceki başarılı çalışmanın başlangıcından şimdiye;
 * ilk çalışmada en eski açık sorudan. Önizlemeden uygulamaya geçişte önizlemede görülen cevaplar bir kez uygulanır.
 * Açık soru olmasa da grup okunur: yönetimin kendiliğinden yazdığı talimatlar hafızaya alınır
 * ("📝 Not aldım"), satış ayıklama ve cevap yorumlamada yapay zekâya verilir. Yetkili mesajı yoksa
 * yapay zekâya istek gitmez.
 *
 * teknik_jid kişisinin robota özelden yazdıkları da okunur ve aynı şekilde işlenir; yanıtı özelden döner.
 *
 * Yetkililerin sesli mesajları okunamaz; yazılı yazılması istenir.
 *
 * Geri sorulan sorunun geri soru metni kaydına yazılır; mesaj yanıtlanmadan verilen kısa cevap ("2") da eşleşir.
 * Son KAPALI_GUN günde kapanmış bir soru, mesajı yanıtlanarak veya #N yazılarak düzeltilirse yeniden ele alınır:
 * düzeltme uygulanır ("🔁 #N DÜZELTİLDİ, KONU KAPANDI"), belirsizse soru yeniden açılıp geri sorulur.
 * WhatsApp ve Claude isteklerinde geçici hatalar TEKRAR_DENEME kez yeniden denenir.
 *
 * Teknik bildirimler (teknik_jid kişisine, yönetim grubuna değil):
 *   - yalnız not alınan, hiçbir işleme dönüşmeyen cevaplar (kod değişikliği gerekebilir)
 *   - günlük skorun beklenen saatinden GECIKME_DK sonra hâlâ başarılı çalışmamış olması
 *   - görevin hata vermesi (art arda hatalarda yalnız ilki) ve hatadan sonra yeniden düzelmesi
 *   - gruba hatırlatıldığı hâlde TEKNIK_SAAT saattir cevapsız sorular
 *
 * Cevapsız sorular HATIRLATMA_SAAT saat sonra gruba bir kez hatırlatılır (yalnız mesai saatlerinde).
 *
 * Önerilen zamanlama: *\/5 * * * *   ·   TelafiEt = 0   ·   MaxSureSn >= 300
 *
 * @see admin/includes/WhatsappSkor.php
 */

if (!defined('CRON_SISTEMI')) exit('Dogrudan calistirilamaz.');

require_once __DIR__ . '/../../includes/WhatsappSkor.php';

function gorev_whatsapp_skor_cevap(array $params, $db): array
{
    $onizleme = !empty($params['onizleme']);
    $cikti    = '';
    $skor     = null;

    try {
        $skor  = new WhatsappSkor($db);
        $bitis = time();

        $son = $db->fetchOne("
            SELECT TOP 1 CONVERT(VARCHAR(19), l.CronCalismaLog_BaslangicTarihi, 120) AS t
            FROM dbo.CronCalismaLog l
            INNER JOIN dbo.CronGorevler g ON g.CronGorevler_Id = l.CronCalismaLog_GorevId
            WHERE g.CronGorevler_GorevKodu = 'whatsapp_skor_cevap' AND l.CronCalismaLog_CalismaDurum = 1
              AND CASE WHEN ISNULL(l.CronCalismaLog_Parametreler, '') LIKE '%\"onizleme\":1%' THEN 1 ELSE 0 END = ?
            ORDER BY l.CronCalismaLog_Id DESC
        ", [$onizleme ? 1 : 0]);
        $bas = $son ? (int)strtotime($son['t']) : 0;
        $cikti .= '[ARALIK] ' . ($bas ? date('d.m.Y H:i:s', $bas) : 'en eski açık soru') . ' - ' . date('d.m.Y H:i:s', $bitis) . "\n";

        $sonuc = $skor->cevaplariIsle($bas, $bitis, !$onizleme);
        $cikti .= "[MESAJ] {$sonuc['mesaj']} yetkili mesaj, {$sonuc['islenen']} soru işlendi\n" . $sonuc['cikti'];
        if ($sonuc['rapor'] !== '') {
            $cikti .= "\n[RAPOR] " . ($onizleme ? 'gönderilmedi' : 'gönderildi') . "\n{$sonuc['rapor']}\n";
        }

        if ($sonuc['ozel'] !== '') {
            $cikti .= "\n[OZEL YANIT] " . ($onizleme ? 'gönderilmedi' : 'gönderildi') . "\n{$sonuc['ozel']}\n";
        }

        if ($sonuc['teknik'] !== '') {
            $cikti .= "\n[TEKNIK] " . ($onizleme ? 'gönderilmedi' : 'gönderildi') . "\n{$sonuc['teknik']}\n";
        }

        // Cevapsız sorular: önce gruba hatırlatma, daha uzun beklerse teknik kişiye (cevaplar işlendikten sonra)
        try {
            $hat = $skor->hatirlat($bitis, !$onizleme);
            foreach (['grup' => 'HATIRLATMA', 'teknik' => 'HATIRLATMA TEKNIK'] as $alan => $etiket) {
                if ($hat[$alan] !== '') $cikti .= "\n[{$etiket}] " . ($onizleme ? 'gönderilmedi' : 'gönderildi') . "\n{$hat[$alan]}\n";
            }
        } catch (Throwable $e) {
            $cikti .= '[HATIRLATMA HATA] ' . $e->getMessage() . "\n";
        }

        // Günlük skor beklenen saatte çalışmadıysa teknik kişiye bildirilir
        if (!$onizleme) {
            foreach ($skor->kacanSkorlar($bitis) as $k) gorev_whatsapp_skor_cevap_teknik($skor, $k, $cikti);
        }

        // Hatadan sonra ilk başarılı çalışma: düzeldiği bildirilir
        if (!$onizleme && $skor->oncekiHatali('whatsapp_skor_cevap')) {
            $sonBasari = $skor->sonBasarili('whatsapp_skor_cevap');
            gorev_whatsapp_skor_cevap_teknik($skor, 'Cevap görevi yeniden sorunsuz çalışıyor (' . date('d.m.Y H:i') . '). Hatadan önceki son başarılı çalışma: '
                . ($sonBasari ? date('d.m.Y H:i', $sonBasari) : 'yok') . '; aradaki cevaplar bu çalışmada okundu.', $cikti);
        }

        $durum = $sonuc['mesaj'] ? "{$sonuc['mesaj']} cevap, {$sonuc['islenen']} soru işlendi" : 'Yeni cevap yok';
        return ['durum' => 1, 'sonuc' => ($onizleme ? 'Önizleme: ' : '') . $durum, 'cikti' => $cikti];

    } catch (Throwable $e) {
        // Aynı hata her 5 dakikada bir bildirilmesin: yalnız önceki çalışma başarılıysa (ilk hata)
        if (!$onizleme && $skor !== null && !$skor->oncekiHatali('whatsapp_skor_cevap')) {
            gorev_whatsapp_skor_cevap_teknik($skor, 'Cevap görevi hata verdi (' . date('d.m.Y H:i') . "); düzelene kadar tekrar bildirilmeyecek.\n" . $e->getMessage(), $cikti);
        }
        return ['durum' => 2, 'sonuc' => $e->getMessage(), 'cikti' => $cikti . '[HATA] ' . $e->getMessage() . "\n"];
    }
}

/** Teknik bildirim; gönderilemezse görevi düşürmez, çıktıya yazar */
function gorev_whatsapp_skor_cevap_teknik(WhatsappSkor $skor, string $metin, string &$cikti): void
{
    try {
        $skor->teknikBildir($metin);
        $cikti .= '[TEKNIK] ' . strtok($metin, "\n") . "\n";
    } catch (Throwable $e) {
        $cikti .= '[BILDIRIM HATA] ' . $e->getMessage() . "\n";
    }
}
