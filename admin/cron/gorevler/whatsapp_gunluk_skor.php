<?php
/**
 * Gorev: WhatsApp Günlük Satış Skoru
 *
 * Gorev kodu: whatsapp_gunluk_skor
 * Parametreler:
 *   tarih    (text) — boş: bugün. Dolu: o günün tamamı (GG.AA.YYYY)
 *   onizleme (bool) — açıkken mesaj gönderilmez, talep açılmaz; skor yalnız çıktıya yazılır
 *
 * Aralıkta satış yoksa mesaj gönderilmez.
 * Hat sessizlik_dk (varsayılan 180) dakikadır gelen mesaj almıyorsa skor gönderilmez,
 * "Skor üretilemedi" talebi açılır (tarih verilen geçmiş gün çalışmalarında kontrol edilmez).
 *
 * Uyarılar (tanımsız kişi, düzenlenmiş mesaj, okunamayan satış, hata) destek talebi olarak
 * açılır. Konusu "[Skor] " ile başlayan açık talep varsa yenisi açılmaz.
 * Sorun giderildiğinde talep otomatik "Çözüldü" yapılır:
 *   Tanımsız kişi      → kişi CRM'de eşleşince
 *   Skor üretilemedi   → sonraki başarılı çalışmada
 *   Günlü talepler     → skor günü kapandıktan sonraki ilk çalışmada
 * Destek API'sine ulaşılamazsa uyarı uyari_jid adresine WhatsApp ile gider.
 *
 * Ayarlar WhatsApp kanalının meta alanındaki "skor" nesnesindedir (bkz. WhatsappSkor.php).
 * Destek API adresi ve anahtarı tanim_site_ayarlari'nda.
 *
 * Önerilen zamanlama: 0 19 * * *   ·   TelafiEt = 1 (1 saat)   ·   MaxSureSn >= 600
 *
 * @see admin/includes/WhatsappSkor.php
 */

if (!defined('CRON_SISTEMI')) exit('Dogrudan calistirilamaz.');

require_once __DIR__ . '/../../includes/WhatsappSkor.php';

const SKOR_TALEP_ONEK = '[Skor] ';
const SKOR_TALEP_HATA = 'Skor üretilemedi';

function gorev_whatsapp_gunluk_skor(array $params, $db): array
{
    $onizleme = !empty($params['onizleme']);
    $tarih    = trim((string)($params['tarih'] ?? ''));
    $cikti    = '';
    $gun      = '';
    $skor     = null;

    try {
        $skor = new WhatsappSkor($db);

        [$bas, $bitis] = $skor->aralik($tarih);
        $gun = $skor->gunEtiketi($bas);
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

        $sonuc = $skor->satislariTopla($bas, $bitis);
        $cikti .= "[MESAJ] {$sonuc['mesaj_sayisi']} mesaj, " . count($sonuc['satislar']) . " satis\n";
        foreach ($sonuc['satislar'] as $s) {
            $cikti .= '  ' . date('d.m H:i', $s['zaman']) . " | {$s['ad']} | {$s['musteri']} | " . $skor->kalemMetni($s['kalemler']) . "\n";
        }
        foreach ($sonuc['atlananlar'] as $a) $cikti .= "  [ATLANAN] {$a}\n";
        foreach ($sonuc['uyarilar'] as $u)   $cikti .= "  [UYARI] {$u['konu']}\n";

        $metin = $skor->metin($sonuc['satislar']);
        $ozet  = count($sonuc['satislar']) . ' satış, ' . count($sonuc['uyarilar']) . ' uyarı';

        if ($onizleme) {
            return ['durum' => 1, 'sonuc' => $metin === '' ? 'Önizleme: satış yok' : "Önizleme: {$ozet}",
                    'cikti' => $cikti . ($metin !== '' ? "\n{$metin}\n" : '')];
        }

        if ($metin === '') {
            $durumMetni = 'Satış yok, skor gönderilmedi';
        } else {
            $cikti .= "\n{$metin}\n";
            $hedef = $skor->ayar('hedef_jid');
            if ($hedef === '') throw new RuntimeException('Skor ayarında hedef_jid boş.');

            $skor->gonder($hedef, $metin);
            $durumMetni = "Skor gönderildi: {$ozet}";
        }

        $cikti .= skorTalepleriEsitle($db, $skor, $sonuc['uyarilar'], $gun, true);

        return ['durum' => 1, 'sonuc' => $durumMetni, 'cikti' => $cikti];

    } catch (Throwable $e) {
        if (!$onizleme && $skor !== null) {
            $hat = $skor->hat();
            $cikti .= skorTalepleriEsitle($db, $skor, [[
                'konu'      => SKOR_TALEP_HATA,
                'metin'     => "Günlük satış skoru " . date('d.m.Y H:i') . " çalışmasında üretilemedi veya gönderilemedi.\n\nHata: " . $e->getMessage()
                             . "\n\nAyrıntı: Cron Yönetimi > Çalışma Geçmişi > WhatsApp Günlük Satış Skoru",
                'yapilacak' => "1. Hata mesajına bakın:\n"
                             . "   - Claude / Anthropic hatası: Entegrasyonlar sayfasında anthropic kaydının API anahtarını ve hesap bakiyesini kontrol edin.\n"
                             . "   - Evolution / gönderim hatası: {$hat} hattının bağlı olduğunu kontrol edin.\n"
                             . "   - Gelen mesaj almıyor hatası: Evolution'da {$hat} hattını yeniden başlatın (Restart), bekleyen mesajların düşmesini bekleyin.\n"
                             . "   - Ayar eksik hatası: WhatsApp kanalının meta alanındaki skor ayarlarını kontrol edin.\n"
                             . "2. Sorun giderildikten sonra Cron Yönetimi'nden görevi elle çalıştırarak skoru gönderin.\n\n"
                             . "Sonraki başarılı çalışmada talep otomatik olarak Çözüldü yapılır.",
            ]], $gun, false);
        }
        return ['durum' => 2, 'sonuc' => $e->getMessage(), 'cikti' => $cikti . '[HATA] ' . $e->getMessage() . "\n"];
    }
}

/**
 * Uyarıları destek talepleriyle eşitler: yenilerini açar, gideri bulunanları çözer.
 * Destek API'sine ulaşılamazsa yeni uyarıları WhatsApp ile bildirir.
 *
 * @return string çıktıya eklenecek satırlar
 */
function skorTalepleriEsitle($db, WhatsappSkor $skor, array $uyarilar, string $gun, bool $basarili): string
{
    $cikti = '';
    try {
        $api = skorDestekBaglanti($db, $skor);

        $liste = skorDestekIstek($api, ['action' => 'list_tickets', 'eposta' => $api['eposta']]);
        $acik  = [];
        foreach ($liste['data'] ?? [] as $t) {
            $konu = (string)($t['Tickets_konu'] ?? '');
            if (!str_starts_with($konu, SKOR_TALEP_ONEK)) continue;
            if ((int)$t['durum_id'] === $api['cozuldu_id'] || !empty($t['Ticket_Durumlar_kapatma_durumu'])) continue;
            $acik[substr($konu, strlen(SKOR_TALEP_ONEK))] = (int)$t['Tickets_id'];
        }

        // Yeni uyarılar: aynı konulu açık talep yoksa aç
        foreach ($uyarilar as $u) {
            if (isset($acik[$u['konu']])) continue;
            $r = skorDestekIstek($api, [
                'action'      => 'create_ticket',
                'konu'        => SKOR_TALEP_ONEK . $u['konu'],
                'mesaj'       => $u['metin'] . "\n\nNe yapmalısınız:\n" . $u['yapilacak'],
                'kategori_id' => $api['kategori_id'],
                'oncelik_id'  => $api['oncelik_id'],
                'kullanici'   => $api['kullanici'],
            ]);
            $acik[$u['konu']] = -1; // aynı çalışmada çözülmesin
            $cikti .= "  [TALEP] Açıldı #" . (int)($r['data']['ticket_id'] ?? 0) . ": {$u['konu']}\n";
        }

        // Gideri bulunan talepleri çöz
        foreach ($acik as $konu => $id) {
            if ($id <= 0) continue;
            $neden = skorTalepCozumNedeni($skor, $konu, $gun, $basarili);
            if ($neden === null) continue;

            skorDestekIstek($api, ['action' => 'reply_ticket', 'ticket_id' => $id, 'eposta' => $api['eposta'],
                                   'mesaj' => "Otomatik: {$neden} Talep Çözüldü olarak işaretlendi."]);
            skorDestekIstek($api, ['action' => 'update_status', 'ticket_id' => $id, 'eposta' => $api['eposta'],
                                   'durum_id' => $api['cozuldu_id']]);
            $cikti .= "  [TALEP] Çözüldü #{$id}: {$konu}\n";
        }

    } catch (Throwable $e) {
        $cikti .= '  [TALEP HATA] ' . $e->getMessage() . "\n";
        $jid = $skor->ayar('uyari_jid');
        if ($uyarilar && $jid !== '') {
            $metin = "⚠️ Günlük skor (destek talebi açılamadı: {$e->getMessage()})";
            foreach ($uyarilar as $u) $metin .= "\n\n• {$u['konu']}\n{$u['metin']}";
            try {
                $skor->gonder($jid, $metin);
            } catch (Throwable $e2) {
                $cikti .= '  [UYARI GONDERILEMEDI] ' . $e2->getMessage() . "\n";
            }
        }
    }
    return $cikti;
}

/** Talebin sorunu giderildiyse açıklamasını, değilse null döner */
function skorTalepCozumNedeni(WhatsappSkor $skor, string $konu, string $gun, bool $basarili): ?string
{
    if ($konu === SKOR_TALEP_HATA) {
        return $basarili ? 'Skor bu çalışmada başarıyla üretildi.' : null;
    }
    if (preg_match('/^Tanımsız kişi: (\S+)/u', $konu, $m)) {
        $ad = $skor->kisiAdi($m[1]);
        return $ad !== null ? "Kişi CRM'de \"{$ad}\" olarak eşleşti." : null;
    }
    if ($gun !== '' && preg_match('/\((\d{2}\.\d{2}\.\d{4})\)$/', $konu, $m)) {
        $talepGunu = DateTime::createFromFormat('!d.m.Y', $m[1]);
        $buGun     = DateTime::createFromFormat('!d.m.Y', $gun);
        return ($talepGunu && $buGun && $talepGunu < $buGun) ? "{$m[1]} skor günü kapandı." : null;
    }
    return null;
}

/** Destek API bağlantı bilgileri ve talep sahibi */
function skorDestekBaglanti($db, WhatsappSkor $skor): array
{
    $s = $db->fetchOne("
        SELECT TOP 1 site_ayarlari_destek_api_key AS k, site_ayarlari_destek_api_url AS u
        FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC
    ");
    $eposta = $skor->ayar('destek_eposta');
    if (empty($s['k']) || empty($s['u']) || $eposta === '') {
        throw new RuntimeException('Destek API ayarı veya skor destek_eposta ayarı eksik.');
    }

    // API talep sahibinin adını/telefonunu gönderilen değerle günceller; mevcut kayıt gönderilir
    $k = $db->fetchOne("
        SELECT TOP 1 kullanici_ad, kullanici_soyad, kullanici_telefon
        FROM dbo.Kullanicilar WHERE kullanici_email = ? AND kullanici_durum = 1
    ", [$eposta]);
    if (!$k) throw new RuntimeException("destek_eposta ({$eposta}) kullanıcılarda bulunamadı.");

    return [
        'url'         => $s['u'],
        'key'         => $s['k'],
        'eposta'      => $eposta,
        'kategori_id' => (int)$skor->ayar('destek_kategori_id'),
        'oncelik_id'  => (int)$skor->ayar('destek_oncelik_id'),
        'cozuldu_id'  => (int)$skor->ayar('destek_cozuldu_id'),
        'kullanici'   => [
            'ad'      => (string)$k['kullanici_ad'],
            'soyad'   => (string)$k['kullanici_soyad'],
            'telefon' => (string)$k['kullanici_telefon'],
            'eposta'  => $eposta,
        ],
    ];
}

/** Destek API çağrısı; başarısız yanıtta hata fırlatır */
function skorDestekIstek(array $api, array $payload): array
{
    $ch = curl_init($api['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT      => 'OrnekFirma-Cron/1.0',
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-API-KEY: ' . $api['key']],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $ham = curl_exec($ch);
    $err = curl_error($ch);

    $r = $ham === false ? null : json_decode($ham, true);
    if (!is_array($r) || empty($r['success'])) {
        throw new RuntimeException("Destek API ({$payload['action']}): " . ($r['message'] ?? ($err ?: 'geçersiz yanıt')));
    }
    return $r;
}
