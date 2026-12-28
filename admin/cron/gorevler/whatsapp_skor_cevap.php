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
 * Açık soru yoksa Evolution'a ve yapay zekâya istek gitmez.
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

        $durum = $sonuc['mesaj'] ? "{$sonuc['mesaj']} cevap, {$sonuc['islenen']} soru işlendi" : 'Yeni cevap yok';
        return ['durum' => 1, 'sonuc' => ($onizleme ? 'Önizleme: ' : '') . $durum, 'cikti' => $cikti];

    } catch (Throwable $e) {
        return ['durum' => 2, 'sonuc' => $e->getMessage(), 'cikti' => $cikti . '[HATA] ' . $e->getMessage() . "\n"];
    }
}
