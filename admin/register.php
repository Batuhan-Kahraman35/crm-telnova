<?php
/**
 * Admin Panel - Hesap Oluşturma Talebi
 * Kullanıcı oluşturmaz; destek sistemine ticket açar.
 */

require_once __DIR__ . '/auth.php';

if (Auth::check()) {
    redirect('index.php');
}

$db = Database::getInstance();

$siteAyarlari = $db->fetchOne("
    SELECT TOP 1 site_ayarlari_footer_yazi, site_ayarlari_site_title,
                 site_ayarlari_destek_api_key, site_ayarlari_destek_api_url
    FROM dbo.tanim_site_ayarlari
    ORDER BY site_ayarlari_id DESC
");

$siteTitle  = $siteAyarlari['site_ayarlari_site_title']  ?? 'Örnek Yazılım Portal';
$footerYazi = $siteAyarlari['site_ayarlari_footer_yazi'] ?? '© ' . date('Y') . ' Örnek Yazılım. Tüm hakları saklıdır.';
$apiKey     = $siteAyarlari['site_ayarlari_destek_api_key'] ?? '';
$apiUrl     = $siteAyarlari['site_ayarlari_destek_api_url'] ?? '';

function registerApiCall(string $url, string $apiKey, array $payload): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-API-KEY: ' . $apiKey,
            'Accept: application/json',
            'User-Agent: Mozilla/5.0 (compatible; CRM/1.0)',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($res === false) return ['success' => false, 'message' => 'API bağlantı hatası: ' . $err, '_debug_http' => $code];
    $data = json_decode((string)$res, true);
    if (is_array($data)) {
        $data['_debug_http']  = $code;
        $data['_debug_raw']   = (string)$res;
        return $data;
    }
    return ['success' => false, 'message' => 'Geçersiz API yanıtı (HTTP ' . $code . ')', '_debug_http' => $code, '_debug_raw' => (string)$res];
}

// ticket_meta'dan "Diğer" kategori ve "Normal" öncelik ID'sini bul
function findMetaId(array $liste, string $aramaKelimesi): int {
    foreach ($liste as $item) {
        $ad = strtolower($item['ad'] ?? $item['name'] ?? '');
        if (str_contains($ad, strtolower($aramaKelimesi))) {
            return (int)($item['id'] ?? 0);
        }
    }
    // Bulunamazsa ilk kaydı döndür
    return (int)(($liste[0]['id'] ?? 0));
}

// Mükerrer gönderim koruması: form anahtarı yalnız bir kez kullanılabilir.
// PHP session kilidi aynı oturumdaki eşzamanlı istekleri sıraya sokar;
// ikinci istek, ilki bittikten sonra anahtarı dolu bulur.
function formAnahtarKaydi($anahtar) {
    return $_SESSION['register_form_anahtarlar'][$anahtar] ?? null;
}
function formAnahtarKaydet($anahtar, $sonucMesaji) {
    $liste = $_SESSION['register_form_anahtarlar'] ?? [];
    $liste[$anahtar] = $sonucMesaji;
    $_SESSION['register_form_anahtarlar'] = array_slice($liste, -20, null, true);
}

$error   = '';
$success = '';

$formAnahtar = (string)($_POST['form_anahtar'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !preg_match('/^[a-f0-9]{32}$/', $formAnahtar)) {
    $error = 'Geçersiz form anahtarı. Sayfayı yenileyip tekrar deneyin.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($oncekiSonuc = formAnahtarKaydi($formAnahtar))) {
    // Aynı form ikinci kez gönderildi: yeni ticket açmadan ilk sonucu göster
    $success = $oncekiSonuc;
    $_POST   = [];
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $adSoyad    = trim($_POST['ad_soyad']    ?? '');
    $telefon    = trim($_POST['telefon']      ?? '');
    $email      = trim($_POST['email']        ?? '');
    $aciklama   = trim($_POST['aciklama']     ?? '');

    // --- Validasyon ---
    if (!$adSoyad || !$email) {
        $error = 'Ad soyad ve e-posta zorunludur!';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Geçersiz e-posta adresi!';
    } elseif ($telefon && !preg_match('/^905[0-9]{9}$/', $telefon)) {
        $error = 'Telefon 905XXXXXXXXX formatında olmalıdır (ör: 905550000000).';
    } elseif (!$apiKey || !$apiUrl) {
        $error = 'Destek sistemi şu an kullanılamıyor. Lütfen yöneticinizle iletişime geçin.';
    } else {
        // ticket_meta al
        $meta        = registerApiCall($apiUrl, $apiKey, ['action' => 'ticket_meta']);
        $kategoriler = ($meta['success'] ?? false) ? ($meta['data']['kategoriler'] ?? []) : [];
        $oncelikler  = ($meta['success'] ?? false) ? ($meta['data']['oncelikler']  ?? []) : [];

        $kategoriId = findMetaId($kategoriler, 'diğer');
        $oncelikId  = findMetaId($oncelikler,  'normal');

        $crm_url = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'crm.ornekfirma.com');

        $bilgiler  = "Ad Soyad : " . $adSoyad;
        $bilgiler .= "\nE-posta  : " . $email;
        $bilgiler .= "\nTelefon  : " . ($telefon ?: '-');

        $mesaj = $bilgiler;
        if ($aciklama) $mesaj .= "\n\nAçıklama : " . $aciklama;
        $mesaj .= "\n\n---\nHesap oluşturmak için: " . $crm_url . "/admin/personel-yonetimi";

        $kullanici = ['kaynak_kullanici_id' => '0', 'ad' => $adSoyad, 'soyad' => '', 'eposta' => $email];
        if ($telefon) $kullanici['telefon'] = $telefon;

        $payload = [
            'action'      => 'create_ticket',
            'konu'        => 'Hesap oluşturma talebi',
            'mesaj'       => $mesaj,
            'kategori_id' => $kategoriId,
            'oncelik_id'  => $oncelikId,
            'kullanici'   => $kullanici,
        ];

        $result = registerApiCall($apiUrl, $apiKey, $payload);

        if ($result['success'] ?? false) {
            $success = 'Talebiniz alındı! Yönetici inceledikten sonra hesabınız oluşturulacak ve bilgilendirileceksiniz.';
            formAnahtarKaydet($formAnahtar, $success);
            $_POST   = [];
        } else {
            $debugHttp = $result['_debug_http'] ?? '?';
            $debugRaw  = $result['_debug_raw']  ?? '';
            $metaDebug = '[ticket_meta HTTP:' . ($meta['_debug_http'] ?? '?') . ' raw:' . substr($meta['_debug_raw'] ?? '', 0, 200) . ']';
            $error = 'Talep gönderilemedi: ' . ($result['message'] ?? 'Bilinmeyen hata')
                   . ' | HTTP:' . $debugHttp
                   . ' | raw:' . htmlspecialchars(substr($debugRaw, 0, 300))
                   . ' | apiKey:' . (empty($apiKey) ? 'BOŞ' : substr($apiKey, 0, 6) . '...')
                   . ' | apiUrl:' . htmlspecialchars($apiUrl)
                   . ' | meta:' . htmlspecialchars($metaDebug)
                   . ' | kategoriId:' . $kategoriId . ' oncelikId:' . $oncelikId;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hesap Oluştur - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/adminlte.min.css">

    <style>
        .register-box { width: 460px; }
        @media (max-width: 576px) { .register-box { width: 92%; } }
        .phone-hint { font-size: .78rem; color: #6c757d; margin-top: 2px; }
    </style>
</head>
<body class="register-page bg-body-secondary">
<div class="register-box">
    <div class="register-logo">
        <a href="login.php"><b><?= htmlspecialchars($siteTitle) ?></b></a>
    </div>

    <div class="card">
        <div class="card-body register-card-body">
            <p class="login-box-msg">Hesap Oluşturma Talebi</p>

            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    <i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    <i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($success) ?>
                </div>
                <div class="text-center mt-3">
                    <a href="login.php" class="btn btn-primary">
                        <i class="bi bi-box-arrow-in-right"></i> Giriş Sayfasına Dön
                    </a>
                </div>
            <?php else: ?>

            <form method="POST" action="" id="registerForm">
                <input type="hidden" name="form_anahtar" value="<?= bin2hex(random_bytes(16)) ?>">

                <!-- Ad Soyad -->
                <div class="input-group mb-3">
                    <input type="text" class="form-control" name="ad_soyad"
                           placeholder="Ad Soyad *" required
                           value="<?= htmlspecialchars($_POST['ad_soyad'] ?? '') ?>">
                    <div class="input-group-text"><i class="bi bi-person"></i></div>
                </div>

                <!-- E-posta -->
                <div class="input-group mb-3">
                    <input type="email" class="form-control" name="email"
                           placeholder="E-posta *" required
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                    <div class="input-group-text"><i class="bi bi-envelope"></i></div>
                </div>

                <!-- Telefon -->
                <div class="mb-3">
                    <div class="input-group">
                        <input type="tel" class="form-control" name="telefon" id="telefonInput"
                               placeholder="Telefon (905XXXXXXXXX)"
                               maxlength="12"
                               value="<?= htmlspecialchars($_POST['telefon'] ?? '') ?>">
                        <div class="input-group-text"><i class="bi bi-telephone"></i></div>
                    </div>
                    <div class="phone-hint">Opsiyonel — ör: 905550000000</div>
                </div>

                <!-- Açıklama -->
                <div class="mb-3">
                    <textarea class="form-control" name="aciklama" rows="3"
                              placeholder="Açıklama (opsiyonel) — Kendinizi kısaca tanıtın..."><?= htmlspecialchars($_POST['aciklama'] ?? '') ?></textarea>
                </div>

                <div class="d-grid mb-3">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-send"></i> Talep Gönder
                    </button>
                </div>
            </form>

            <?php endif; ?>

            <p class="mt-2 mb-0 text-center">
                <a href="login.php"><i class="bi bi-arrow-left"></i> Giriş sayfasına dön</a>
            </p>

            <p class="mt-3 mb-1 text-center">
                <small class="text-muted"><?= htmlspecialchars($footerYazi) ?></small>
            </p>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="assets/js/adminlte.min.js"></script>
<script>
    // Telefon alanını otomatik 905... formatına normalize et
    var telefonInput = document.getElementById('telefonInput');
    if (telefonInput) telefonInput.addEventListener('input', function () {
        let v = this.value.replace(/\D/g, '');
        if (v.startsWith('0')) v = '9' + v;          // 05XX → 905XX
        if (v.startsWith('5')) v = '90' + v;          // 5XX  → 905XX
        if (v.length > 12) v = v.slice(0, 12);
        this.value = v;
    });

    // Çift tıklamada formun ikinci kez gönderilmesini engelle
    var registerForm = document.getElementById('registerForm');
    if (registerForm) registerForm.addEventListener('submit', function (e) {
        if (this.dataset.gonderiliyor) { e.preventDefault(); return; }
        this.dataset.gonderiliyor = '1';
        var btn = this.querySelector('button[type="submit"]');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Gönderiliyor...';
        }
    });
</script>
</body>
</html>
