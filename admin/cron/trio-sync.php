<?php
/**
 * Trio Mobil - Araç & Konum Senkronizasyon Cron
 * Çalışma sıklığı: Her 5 dakikada bir (Plesk Cron)
 * Komut: php D:\Inetpub\vhosts\ornekfirma.com\crm.ornekfirma.com\admin\cron\trio-sync.php
 */

define('CRON_RUN', true);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/TrioMobilAPI.php';

$baslangic = microtime(true);
$log = [];

function cronLog(string $mesaj): void
{
    global $log;
    $log[] = '[' . date('H:i:s') . '] ' . $mesaj;
    echo $mesaj . PHP_EOL;
}

try {
    $db  = Database::getInstance();
    $api = new TrioMobilAPI();

    cronLog("Tag filtresi: " . ($api->getTagFiltre() ?? 'yok'));

    // -------------------------------------------------------------------------
    // 1. Araç listesi çek → TrioAraclar'a upsert
    // -------------------------------------------------------------------------
    cronLog("Araç listesi çekiliyor...");
    $araclar = $api->getAllVehicles();
    cronLog("  " . count($araclar) . " araç bulundu.");

    $eklenen   = 0;
    $guncellen = 0;

    foreach ($araclar as $a) {
        $trioId = $a['_id'] ?? null;
        if (!$trioId) continue;

        $mevcut = $db->fetchOne(
            "SELECT TrioAraclar_id FROM TrioAraclar WHERE TrioAraclar_trio_id = ?",
            [$trioId]
        );

        $data = [
            'TrioAraclar_plaka'  => $a['licensePlate'] ?? '',
            'TrioAraclar_bilgi'  => $a['info']         ?? null,
            'TrioAraclar_tag'    => $a['tag']           ?? null,
            'TrioAraclar_profil' => $a['profile']       ?? null,
            'TrioAraclar_imei'   => $a['imei']          ?? null,
            'TrioAraclar_gsm'    => $a['gsmNo']         ?? null,
            'GuncelleyenKullanici' => 1,
            'GuncellemeTarihi'     => date('Y-m-d H:i:s'),
        ];

        if ($mevcut) {
            $db->update('TrioAraclar', $data, ['TrioAraclar_trio_id' => $trioId]);
            $guncellen++;
        } else {
            $data['TrioAraclar_trio_id']    = $trioId;
            $data['OlusturanKullanici']     = 1;
            $data['OlusturmaTarihi']        = date('Y-m-d H:i:s');
            $db->insert('TrioAraclar', $data);
            $eklenen++;
        }
    }

    cronLog("  Eklenen: $eklenen | Güncellenen: $guncellen");

    // Trio'da artık olmayan araçları pasife çek
    $trioIdler = array_column($araclar, '_id');
    if (!empty($trioIdler)) {
        $placeholders = implode(',', array_fill(0, count($trioIdler), '?'));
        $pasifSayisi  = $db->query(
            "UPDATE TrioAraclar SET Durum = 0, GuncellemeTarihi = GETDATE()
             WHERE TrioAraclar_trio_id NOT IN ($placeholders) AND Durum = 1",
            $trioIdler
        );
        if ($pasifSayisi) {
            cronLog("  Pasife çekilen araç var.");
        }
    }

    // -------------------------------------------------------------------------
    // 2. Anlık konumları çek → TrioAraclar'ı güncelle
    // -------------------------------------------------------------------------
    cronLog("Anlık konumlar çekiliyor...");
    $konumlar = $api->getLatestLocations();
    $httpCode = $konumlar['_http_code'] ?? 0;

    if ($httpCode !== 200) {
        cronLog("  HATA: Konum API HTTP $httpCode");
    } else {
        $konumSayisi = 0;

        foreach ($konumlar as $k => $konum) {
            if ($k === '_http_code') continue;

            $vehicleId = $konum['vehicle']['_id'] ?? null;
            if (!$vehicleId) continue;

            $lat    = $konum['location']['lat']    ?? null;
            $lon    = $konum['location']['lon']    ?? null;
            $ts     = $konum['ts']                 ?? null;
            $kontak = $konum['ignition']            ?? null;
            $hiz    = $konum['speed']              ?? null;
            $km     = $konum['mileage']            ?? null;

            // ts UTC → yerel formata çevir
            $tsDt = $ts ? date('Y-m-d H:i:s', strtotime($ts)) : null;

            $db->query("
                UPDATE TrioAraclar
                SET TrioAraclar_son_konum_lat = ?,
                    TrioAraclar_son_konum_lon = ?,
                    TrioAraclar_son_konum_ts  = ?,
                    TrioAraclar_kontak        = ?,
                    TrioAraclar_hiz           = ?,
                    TrioAraclar_km            = ?,
                    GuncellemeTarihi          = GETDATE()
                WHERE TrioAraclar_trio_id = ?
            ", [$lat, $lon, $tsDt, $kontak, $hiz, $km, $vehicleId]);

            $konumSayisi++;
        }

        cronLog("  $konumSayisi araç konumu güncellendi.");
    }

    // -------------------------------------------------------------------------
    // Özet log
    // -------------------------------------------------------------------------
    $sure = round(microtime(true) - $baslangic, 2);
    cronLog("Tamamlandı. Süre: {$sure}s");

} catch (Throwable $e) {
    cronLog("KRİTİK HATA: " . $e->getMessage());
    exit(1);
}
