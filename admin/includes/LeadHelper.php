<?php
/**
 * Lead yardımcıları — API (lead-kayit.php) ve Lead Yönetimi sayfası ortak kullanır.
 */

class LeadHelper {

    /** Her biçimi 90XXXXXXXXXX yapar; normalize edilemezse yalnız rakamları döndürür */
    public static function telefonNormalize(?string $tel): ?string {
        $t = preg_replace('/\D/', '', (string)$tel);
        if ($t === '') return null;
        if (str_starts_with($t, '00')) $t = substr($t, 2);                              // 0090...
        if (strlen($t) === 11 && $t[0] === '0') $t = '9' . $t;                           // 05550000000
        if (strlen($t) === 10 && $t[0] !== '0') $t = '90' . $t;                          // 5550000000
        if (strlen($t) === 13 && str_starts_with($t, '900')) $t = '90' . substr($t, 3);  // +90 0501...
        return substr($t, 0, 20);
    }

    /** Türkçe karakter ve büyük/küçük harf duyarsız karşılaştırma anahtarı */
    public static function sadelestir(string $metin): string {
        $metin = strtr($metin, [
            'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g',
            'Ü' => 'u', 'ü' => 'u', 'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c', 'Â' => 'a', 'â' => 'a',
        ]);
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($metin, 'UTF-8'));
    }

    /** Şehir metnini Adres_Sehirler.SehirId ile eşleştirir */
    public static function sehirBul(Database $db, string $sehir): ?int {
        $aranan = self::sadelestir($sehir);
        if ($aranan === '') return null;
        foreach ($db->fetchAll("SELECT SehirId, SehirAdi FROM Adres_Sehirler WHERE UlkeId = 1") as $s) {
            if (self::sadelestir($s['SehirAdi']) === $aranan) {
                return (int)$s['SehirId'];
            }
        }
        return null;
    }

    /** Yeni lead'e atanacak varsayılan durum (ilk lead durumu) */
    public static function varsayilanDurum(Database $db): ?int {
        $id = $db->fetchOne("
            SELECT TOP 1 durumlar_id FROM tanim_durumlar
            WHERE durumlar_lead = 1 AND Durum = 1
            ORDER BY durumlar_id
        ")['durumlar_id'] ?? null;
        return $id !== null ? (int)$id : null;
    }
}
