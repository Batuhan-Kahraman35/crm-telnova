<?php
/**
 * Oturum Durum / Uzatma API  (idle timeout surumu)
 *
 * Bu sitede oturum "sliding session" mantigiyla calisir: sure son aktiviteden
 * itibaren sayilir ve Auth::check() her istekte last_activity'yi tazeler.
 * Bu nedenle kalan sure login_time'dan degil last_activity'den hesaplanir.
 *
 * action=durum  -> kalan sureyi doner (aktiviteyi TAZELEMEZ, yoksa sayac hic bitmezdi)
 * action=uzat   -> last_activity'yi tazeler, sure ayardaki deger kadar yeniden baslar
 *
 * NOT: Bilerek requireAuth() / Auth::check() kullanilmaz; ikisi de ya 302 dondurur
 * ya da aktiviteyi tazeleyerek olcumu bozardi. Bu uc nokta her zaman JSON doner.
 */

require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_POST['action'] ?? $_GET['action'] ?? 'durum';
$omur   = oturumTimeoutSaniye();

// Oturum hic yoksa (cikis yapilmis / session temizlenmis)
if (empty($_SESSION['logged_in'])) {
    echo json_encode(['oturum' => false, 'kalan' => 0, 'omur' => $omur]);
    exit;
}

// Idle timeout: olcum son aktivite anindan baslar
$temel = $_SESSION['last_activity'] ?? $_SESSION['login_time'] ?? 0;
if (!$temel) {
    echo json_encode(['oturum' => false, 'kalan' => 0, 'omur' => $omur]);
    exit;
}

$kalan = $omur - (time() - $temel);

if ($action === 'uzat') {
    if ($kalan <= 0) {
        // Suresi dolmus bir oturum uzatilamaz
        Auth::logout();
        echo json_encode(['oturum' => false, 'kalan' => 0, 'omur' => $omur]);
        exit;
    }

    // Uzatma miktari da ayardan gelir; hicbir yerde sabit sure yoktur
    $_SESSION['last_activity'] = time();
    $kalan = $omur;
}

echo json_encode([
    'oturum' => $kalan > 0,
    'kalan'  => max(0, $kalan),
    'omur'   => $omur
]);
