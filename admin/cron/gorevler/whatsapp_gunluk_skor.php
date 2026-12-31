<?php
/**
 * Gorev: WhatsApp Günlük Satış Skoru
 *
 * Gorev kodu: whatsapp_gunluk_skor
 * Parametreler:
 *   tarih    (text) — boş: bugün. Dolu: o günün tamamı (GG.AA.YYYY)
 *   onizleme (bool) — açıkken mesaj gönderilmez, kayıt yazılmaz; skor ve sorular yalnız çıktıya yazılır
 *   ozet     (text) — hafta | ay: o özet de gönderilir (boşsa otomatik: aşağıya bakın)
 *
 * Gün kapanmadan (kesim saatinden önce) yapılan çalışma "(SS:DD ARA RAPOR)" başlığıyla gider.
 * Gün kapanışında skor günü cumartesiyse haftalık (pazartesi–cumartesi), ayın son günüyse aylık özet de gönderilir.
 * Haftalık özetle birlikte robotun haftalık gelişim raporu (hata göstergeleri ve oranı dahil) teknik_jid kişisine gider.
 * Telefonla eşleşen kişinin CRM'de boş olan WhatsApp kimliği kullanici_whatsapp_lid alanına yazılır ([KIMLIK]).
 * Aralıkta satış yoksa skor gönderilmez.
 * Hat sessizlik_dk (varsayılan 180) dakikadır gelen mesaj almıyorsa skor gönderilmez
 * (tarih verilen geçmiş gün çalışmalarında kontrol edilmez).
 *
 * Robotun karar veremediği durumlar (tanımsız kişi, bilinmeyen ürün, düzenlenen mesaj, mükerrer
 * satış, itiraz, düzeltme vb.) skordan sonra soru_jid grubuna "🤖 Skor robotu:" mesajıyla sorulur.
 * Satış grubundaki görseller (satış formu, ekran görüntüsü) yapay zekâya okutulur; sesli mesajlar okunamaz,
 * "Sesli mesaj" sorusu olarak yönetime sorulur.
 * Gün kapanışında öz denetim yapılır: günün tüm mesajları kayıtlı satışlarla yapay zekâya karşılaştırılır,
 * kaçırılan / yanlış adetli / satış olmayan mesajdan açılan kayıtlar da "Öz denetim" sorusu olarak gider.
 * Gün kapanışında son DUZELTME_GUN günün gönderilmiş skoru tablodaki güncel hâlle karşılaştırılır; sonradan değişen
 * (cevapla veya elle düzeltilen) günler skorun altına "ÖNCEKİ GÜNLERE DÜZELTME" bölümü olarak yazılır. Gönderilen hâl
 * çıktıya "[SKOR] Y-m-d {json}" satırıyla kaydedilir.
 * Aynı soru ikinci kez sorulmaz. Hatalar ve cevap görevinin
 * CEVAP_SESSIZ_DK dakikadır çalışmaması yönetim grubuna değil, teknik_jid kişisine bildirilir.
 *
 * Ayarlar WhatsApp kanalının meta alanındaki "skor" nesnesindedir (bkz. WhatsappSkor.php).
 *
 * Önerilen zamanlama: 0 19 * * *   ·   TelafiEt = 1 (1 saat)   ·   MaxSureSn >= 600
 *
 * @see admin/includes/WhatsappSkor.php
 */

if (!defined('CRON_SISTEMI')) exit('Dogrudan calistirilamaz.');

require_once __DIR__ . '/../../includes/WhatsappSkor.php';

function gorev_whatsapp_gunluk_skor(array $params, $db): array
{
    $onizleme = !empty($params['onizleme']);
    $tarih    = trim((string)($params['tarih'] ?? ''));
    $cikti    = '';
    $skor     = null;

    try {
        $skor = new WhatsappSkor($db);

        [$bas, $bitis] = $skor->aralik($tarih);
        $cikti .= '[ARALIK] ' . date('d.m.Y H:i', $bas) . ' - ' . date('d.m.Y H:i', $bitis) . "\n";

        // Hat bağlı görünüp gelen mesajı almayı bırakabiliyor; eksik skor gönderilmez
        if ($tarih === '') {
            $sessizDk = (int)$skor->ayar('sessizlik_dk', '180');
            $sonGelen = $skor->sonGelenMesajZamani();
            if (time() - $sonGelen > $sessizDk * 60) {
                throw new RuntimeException("{$skor->hat()} hattı {$sessizDk} dakikadır gelen mesaj almıyor (son gelen: "
                    . ($sonGelen ? date('d.m.Y H:i', $sonGelen) : 'bulunamadı') . "). Skor eksik çıkacağı için gönderilmedi.");
            }
        }

        // Yeni satışlar tabloya yazılır (önizlemede yazılmaz), skor tablodan hesaplanır
        $sonuc    = $skor->kaydet($bas, $bitis, !$onizleme);
        $skorGunu = date('Y-m-d', $bas + 86400);
        $satislar = $skor->gunSatislari($skorGunu, !$onizleme);
        if ($onizleme) {
            foreach ($sonuc['yeni'] as $s) if ($s['asama'] === 'sayildi' && $s['gun'] === $skorGunu) $satislar[] = $s;
        }

        $cikti .= "[MESAJ] {$sonuc['mesaj_sayisi']} mesaj, {$sonuc['ayiklanan']} yeni aday, " . count($sonuc['yeni']) . " yeni satis, "
                . count($satislar) . " sayilan satis\n";
        foreach ($satislar as $s) {
            $cikti .= '  ' . date('d.m H:i', $s['zaman']) . " | {$s['ad']} | {$s['musteri']} | " . $skor->kalemMetni($s['kalemler']) . "\n";
        }
        foreach ($sonuc['yeni'] as $s) {
            if ($s['asama'] === 'mukerrer') {
                $cikti .= '  [MUKERRER] ' . date('d.m H:i', $s['zaman']) . " | {$s['ad']} | {$s['musteri']} | " . $skor->kalemMetni($s['kalemler']) . " (ilk satis #{$s['ilk']})\n";
            }
        }
        foreach ($sonuc['atlananlar'] as $a) $cikti .= "  [ATLANAN] {$a}\n";
        foreach ($sonuc['sorular'] as $s)    $cikti .= "  [SORU] {$s['anahtar']}\n";
        foreach ($sonuc['kimlik'] as $k)     $cikti .= "  [KIMLIK] CRM'e " . ($onizleme ? 'yazılacak' : 'yazılan') . " WhatsApp kimliği: {$k}\n";

        // Gün kapanmadan yapılan çalışma ara rapordur; destek sayıları tablodan (önizlemede yazılmamış yeni satışlarınki eklenir)
        $ara    = $bitis < $bas + 86400;
        $baslik = WhatsappSkor::SKOR_BASLIK . ($ara ? ' (' . date('H:i', $bitis) . ' ARA RAPOR)' : '');
        $metin  = $skor->metin($satislar, $baslik, $skor->destekSayilari($skorGunu, $skorGunu, $onizleme ? $sonuc['yeni'] : []));
        $ozet   = count($satislar) . ' satış';

        // Gün kapanışında: önceki günlerin gönderilmiş skoru sonradan değiştiyse fark satırı eklenir
        $duzeltme = ['metin' => '', 'gunler' => []];
        if (!$ara) {
            try {
                $duzeltme = $skor->duzeltmeler($skorGunu);
            } catch (Throwable $e) {
                $cikti .= '[DUZELTME HATA] ' . $e->getMessage() . "\n";
            }
            if ($duzeltme['metin'] !== '') {
                $metin  = $metin !== '' ? $metin . "\n\n" . WhatsappSkor::CIZGI . "\n\n" . $duzeltme['metin'] : '📊 ' . $duzeltme['metin'];
                $ozet  .= ', ' . count($duzeltme['gunler']) . ' gün düzeltme';
            }
        }

        if ($metin === '') {
            $durumMetni = $onizleme ? 'Önizleme: satış yok' : 'Satış yok, skor gönderilmedi';
        } else {
            $cikti .= "\n{$metin}\n";
            if (!$onizleme) {
                $hedef = $skor->ayar('hedef_jid');
                if ($hedef === '') throw new RuntimeException('Skor ayarında hedef_jid boş.');
                $skor->gonder($hedef, $metin);
            }
            $durumMetni = ($onizleme ? 'Önizleme: ' : 'Skor gönderildi: ') . $ozet;
        }

        // Gönderilen hâl kaydedilir; sonraki düzeltmeler buna göre bulunur (önizleme çıktısı dikkate alınmaz)
        if (!$ara) {
            foreach ([$skorGunu => $skor->skorOzeti($satislar)] + $duzeltme['gunler'] as $gun => $o) {
                $cikti .= "[SKOR] {$gun} " . json_encode($o ?: [], JSON_UNESCAPED_UNICODE) . "\n";
            }
        }

        // Gün kapanışında: cumartesi haftalık, ayın son günü aylık özet (ozet parametresiyle elle de)
        $ozetTur = trim((string)($params['ozet'] ?? ''));
        $turler  = $ozetTur !== '' ? [$ozetTur] : ($ara ? [] : array_filter([
            date('N', strtotime($skorGunu)) === '6' ? 'hafta' : null,
            date('t', strtotime($skorGunu)) === date('j', strtotime($skorGunu)) ? 'ay' : null,
        ]));
        foreach ($turler as $tur) {
            $ozetMetni = $skor->ozetMetni($tur, $skorGunu, !$onizleme);
            if ($ozetMetni === '') continue;
            $cikti .= "\n{$ozetMetni}\n";
            if (!$onizleme) $skor->gonder($skor->ayar('hedef_jid'), $ozetMetni);
            $durumMetni .= $tur === 'hafta' ? ', haftalık özet' : ', aylık özet';
        }

        // Haftalık özetle birlikte robotun gelişim raporu teknik kişiye gider
        if (in_array('hafta', $turler, true)) {
            try {
                $gelisim = $skor->gelisimRaporu($skorGunu);
                $cikti  .= "\n[GELISIM] " . ($onizleme ? 'gönderilmedi' : 'gönderildi') . "\n{$gelisim}\n";
                if (!$onizleme) $skor->teknikBildir($gelisim);
            } catch (Throwable $e) {
                $cikti .= '[GELISIM HATA] ' . $e->getMessage() . "\n";
            }
        }

        // Gün kapanışında öz denetim: günün mesajları kayıtlarla karşılaştırılır, kaçan/yanlış satışlar soruya eklenir
        if (!$ara) {
            try {
                $denetim = $skor->ozDenetim($bas, $bitis, $onizleme ? $sonuc['yeni'] : [], array_filter(array_column($sonuc['sorular'], 'kaynak')));
                $cikti  .= '[DENETIM] ' . count($denetim) . " bulgu\n";
                foreach ($denetim as $d) $cikti .= "  [SORU] {$d['anahtar']}\n";
                $sonuc['sorular'] = array_merge($sonuc['sorular'], $denetim);
            } catch (Throwable $e) {
                $cikti .= '[DENETIM HATA] ' . $e->getMessage() . "\n";
                if (!$onizleme) gorev_whatsapp_gunluk_skor_teknik($skor, 'Öz denetim yapılamadı (' . date('d.m.Y H:i') . ").\n" . $e->getMessage(), $cikti);
            }
        }

        // Sorular skordan sonra: gönderilemezse skor yine gitmiş olur
        try {
            $soru = $skor->sorulariGonder($sonuc['sorular'], !$onizleme);
            $durumMetni .= ", {$soru['yeni']} yeni soru";
            if ($soru['metin'] !== '') {
                $cikti .= "\n[SORULAR] " . ($onizleme ? 'gönderilmedi' : "{$soru['gonderilen']} soru gönderildi") . "\n{$soru['metin']}\n";
            }
        } catch (Throwable $e) {
            $cikti .= '[SORU HATA] ' . $e->getMessage() . "\n";
            if (!$onizleme) gorev_whatsapp_gunluk_skor_teknik($skor, 'Sorular gönderilemedi (' . date('d.m.Y H:i') . ").\n" . $e->getMessage(), $cikti);
        }

        // Cevap görevi bir süredir başarılı çalışmıyorsa (durmuş, hata veriyor) teknik kişiye bildirilir
        if (!$onizleme && $tarih === '') {
            $sonCevap = $skor->sonBasarili('whatsapp_skor_cevap');
            if (time() - $sonCevap > WhatsappSkor::CEVAP_SESSIZ_DK * 60) {
                gorev_whatsapp_gunluk_skor_teknik($skor, 'Cevap görevi (whatsapp_skor_cevap) ' . WhatsappSkor::CEVAP_SESSIZ_DK
                    . ' dakikadır başarılı çalışmadı. Son başarılı: ' . ($sonCevap ? date('d.m.Y H:i', $sonCevap) : 'yok')
                    . '. Yönetim grubundaki cevaplar okunmuyor.', $cikti);
            }
        }

        return ['durum' => 1, 'sonuc' => $durumMetni, 'cikti' => $cikti];

    } catch (Throwable $e) {
        if (!$onizleme && $skor !== null) {
            gorev_whatsapp_gunluk_skor_teknik($skor, 'Skor üretilemedi (' . date('d.m.Y H:i') . ").\n" . $e->getMessage(), $cikti);
        }
        return ['durum' => 2, 'sonuc' => $e->getMessage(), 'cikti' => $cikti . '[HATA] ' . $e->getMessage() . "\n"];
    }
}

/** Teknik bildirim; gönderilemezse görevi düşürmez, çıktıya yazar */
function gorev_whatsapp_gunluk_skor_teknik(WhatsappSkor $skor, string $metin, string &$cikti): void
{
    try {
        $skor->teknikBildir($metin);
        $cikti .= '[TEKNIK] ' . strtok($metin, "\n") . "\n";
    } catch (Throwable $e) {
        $cikti .= '[BILDIRIM HATA] ' . $e->getMessage() . "\n";
    }
}
