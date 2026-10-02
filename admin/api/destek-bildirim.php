<?php
/**
 * Destek Bildirim Proxy Endpoint
 * Widget ve header tarafından AJAX ile çağrılır.
 * API key'i client-side'da açığa çıkarmamak için server-side proxy olarak çalışır.
 *
 * GET destek-bildirim.php?son_kontrol=2026-05-07T12:00:00
 * Döndürür: { success, yeni_sayisi, toplam, ticketler[] }
 */
require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!Auth::check()) {
    echo json_encode(['success' => false, 'message' => 'Oturum bulunamadı.']);
    exit;
}

$user   = Auth::user();
$eposta = $user['email'] ?? null;

if (!$eposta) {
    echo json_encode(['success' => false, 'message' => 'Kullanıcı e-postası bulunamadı.']);
    exit;
}

$db = Database::getInstance();
$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_destek_api_key, site_ayarlari_destek_api_url FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$apiKey = $siteAyarlari['site_ayarlari_destek_api_key'] ?? '';
$apiUrl = $siteAyarlari['site_ayarlari_destek_api_url'] ?? '';

function destekApiCall(string $url, string $apiKey, array $payload): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-API-KEY: ' . $apiKey,
            'User-Agent: Mozilla/5.0 (compatible; CRM/1.0)',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($res === false) {
        return ['success' => false, 'message' => 'API bağlantı hatası: ' . ($err ?: 'Bilinmeyen hata')];
    }
    $data = json_decode($res, true);
    if (is_array($data)) return $data;
    if ($code < 200 || $code >= 300) {
        return ['success' => false, 'message' => 'API HTTP hatası: ' . $code];
    }
    return ['success' => false, 'message' => 'Geçersiz API yanıtı'];
}

$result = destekApiCall($apiUrl, $apiKey, ['action' => 'list_tickets', 'eposta' => $eposta]);

if (!($result['success'] ?? false)) {
    echo json_encode(['success' => false, 'message' => $result['message'] ?? 'API hatası.']);
    exit;
}

$tickets = $result['data'] ?? [];
$toplam  = count($tickets);

$sonKontrol     = trim($_GET['son_kontrol'] ?? '');
$sonKontrolTime = $sonKontrol !== '' ? strtotime($sonKontrol) : 0;

$yeniSayisi    = 0;
$yeniTicketler = [];

foreach ($tickets as $t) {
    $sonYanitStr = $t['son_yanit_tarihi'] ?? null;
    if (!$sonYanitStr) continue;
    $sonYanitTime = strtotime($sonYanitStr);
    if ($sonKontrolTime > 0 && $sonYanitTime > $sonKontrolTime) {
        $yeniSayisi++;
        $yeniTicketler[] = [
            'id'        => (int)($t['Tickets_id'] ?? 0),
            'no'        => $t['Tickets_no'] ?? '',
            'konu'      => $t['Tickets_konu'] ?? '',
            'son_yanit' => $sonYanitStr,
        ];
    }
}

echo json_encode([
    'success'     => true,
    'yeni_sayisi' => $yeniSayisi,
    'toplam'      => $toplam,
    'ticketler'   => $yeniTicketler,
], JSON_UNESCAPED_UNICODE);
