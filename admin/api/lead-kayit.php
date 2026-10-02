<?php
/**
 * Lead Kayıt Endpoint
 * Dış sitelerden gelen başvuruları Leadler tablosuna yazar.
 *
 * POST /admin/api/lead-kayit.php
 * Başlık : X-Api-Anahtar: <Entegrasyonlar.Entegrasyonlar_ApiKey (tip = LEAD_API)>
 *          (veya gövdede api_anahtar alanı)
 * Gövde  : JSON veya form-data → ad_soyad, telefon, sehir, aciklama, kaynak
 * Döner  : { success, lead_id, telefon, tekrar }
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/LeadHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Api-Anahtar');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function yanit(int $kod, array $veri): void {
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    yanit(405, ['success' => false, 'message' => 'Yalnız POST kabul edilir.']);
}

// ---------------------------------------------------------------------
// Girdi: JSON veya form-data
// ---------------------------------------------------------------------
$hamGovde = file_get_contents('php://input');
$girdi    = json_decode($hamGovde, true);
if (!is_array($girdi)) {
    $girdi = $_POST;
}

/** İlk dolu alanı döndürür (alan adı varyantları için) */
function alan(array $girdi, array $adlar): string {
    foreach ($adlar as $ad) {
        if (isset($girdi[$ad]) && is_scalar($girdi[$ad]) && trim((string)$girdi[$ad]) !== '') {
            return trim((string)$girdi[$ad]);
        }
    }
    return '';
}

// ---------------------------------------------------------------------
// Kimlik doğrulama
// ---------------------------------------------------------------------
$db = Database::getInstance();

$anahtar = $_SERVER['HTTP_X_API_ANAHTAR'] ?? alan($girdi, ['api_anahtar', 'api_key']);
$kayitliAnahtar = $db->fetchOne("
    SELECT TOP 1 Entegrasyonlar_ApiKey
    FROM Entegrasyonlar
    WHERE Entegrasyonlar_tip = 'LEAD_API' AND Durum = 1
")['Entegrasyonlar_ApiKey'] ?? '';

if ($kayitliAnahtar === '' || !is_string($anahtar) || !hash_equals($kayitliAnahtar, $anahtar)) {
    yanit(401, ['success' => false, 'message' => 'Geçersiz API anahtarı.']);
}

// ---------------------------------------------------------------------
// Alanlar
// ---------------------------------------------------------------------
$adSoyad = alan($girdi, ['ad_soyad', 'adsoyad', 'isim_soyisim', 'isim', 'name', 'full_name', 'fullname']);
if ($adSoyad === '') {
    $adSoyad = trim(alan($girdi, ['ad', 'first_name']) . ' ' . alan($girdi, ['soyad', 'soyadi', 'last_name']));
}

$telefonHam = alan($girdi, ['telefon', 'tel', 'gsm', 'cep', 'phone', 'phone_number']);
$sehirHam   = alan($girdi, ['sehir', 'il', 'city']);
$aciklama   = alan($girdi, ['aciklama', 'mesaj', 'not', 'message', 'description']);
$kaynak     = alan($girdi, ['kaynak', 'source', 'utm_source']);

if ($kaynak === '') {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $kaynak  = $referer !== '' ? (parse_url($referer, PHP_URL_HOST) ?: 'Bilinmiyor') : 'Bilinmiyor';
}

$telefon = LeadHelper::telefonNormalize($telefonHam);
$sehirId = $sehirHam !== '' ? LeadHelper::sehirBul($db, $sehirHam) : null;
$durumId = LeadHelper::varsayilanDurum($db);

// Ham veri (anahtar hariç)
$hamVeri = $girdi;
unset($hamVeri['api_anahtar'], $hamVeri['api_key']);
$hamVeri['_ip']      = $_SERVER['REMOTE_ADDR'] ?? null;
$hamVeri['_referer'] = $_SERVER['HTTP_REFERER'] ?? null;

// ---------------------------------------------------------------------
// Kayıt
// ---------------------------------------------------------------------
try {
    $simdi  = date('Y-m-d H:i:s');
    $leadId = $db->insert('Leadler', [
        'Leadler_AdSoyad'    => mb_substr($adSoyad, 0, 150),
        'Leadler_Telefon'    => $telefon,
        'Leadler_TelefonHam' => $telefonHam !== '' ? mb_substr($telefonHam, 0, 50) : null,
        'Leadler_Sehir_id'   => $sehirId,
        'Leadler_SehirHam'   => $sehirHam !== '' ? mb_substr($sehirHam, 0, 100) : null,
        'Leadler_Aciklama'   => $aciklama !== '' ? $aciklama : null,
        'Leadler_Kaynak'     => mb_substr($kaynak, 0, 150),
        'Leadler_Durum_id'   => $durumId,
        'Leadler_HamVeri'    => json_encode($hamVeri, JSON_UNESCAPED_UNICODE),
        'OlusturmaTarihi'    => $simdi,
        'GuncellemeTarihi'   => $simdi,
        'Durum'              => 1,
    ]);

    $tekrar = 1;
    if ($telefon !== null) {
        $tekrar = (int)($db->fetchOne(
            "SELECT COUNT(*) AS sayi FROM Leadler WHERE Leadler_Telefon = ? AND Durum = 1",
            [$telefon]
        )['sayi'] ?? 1);
    }

    yanit(200, [
        'success' => true,
        'lead_id' => (int)$leadId,
        'telefon' => $telefon,
        'tekrar'  => $tekrar,
    ]);
} catch (Exception $e) {
    error_log('Lead kayıt hatası: ' . $e->getMessage());
    yanit(500, ['success' => false, 'message' => 'Kayıt sırasında hata oluştu.']);
}
