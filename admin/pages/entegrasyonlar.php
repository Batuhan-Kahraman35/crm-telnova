<?php
/**
 * Admin Panel - Entegrasyon Yönetimi
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT
        s.sayfalar_sayfa_adi,
        s.sayfalar_aciklama,
        m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Entegrasyon Yönetimi';
$pageDescription = $pageinfo['sayfalar_aciklama']  ?? '';
$menuAdi         = $pageinfo['menu_adi']            ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);

if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Portal';

// AJAX işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

            // --- İstatistikler ---
            case 'stats':
                $stats = [
                    'toplam_entegrasyon' => $db->fetchOne("SELECT COUNT(*) as cnt FROM Entegrasyonlar WHERE Durum = 1")['cnt'] ?? 0,
                    'toplam_kanal'       => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonKanallari WHERE Durum = 1")['cnt'] ?? 0,
                    'pasif_kanal'        => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonKanallari WHERE Durum = 0")['cnt'] ?? 0,
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
                break;

            // --- Entegrasyon listesi ---
            case 'list_entegrasyonlar':
                $search = trim($_POST['search'] ?? '');
                $durum  = $_POST['durum'] ?? '';

                $where  = ["1=1"];
                $params = [];

                if ($search) {
                    $where[]  = "(e.Entegrasyonlar_adi LIKE ? OR e.Entegrasyonlar_tip LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if ($durum !== '') {
                    $where[]  = "e.Durum = ?";
                    $params[] = $durum;
                }

                $whereClause = implode(' AND ', $where);
                $list = $db->fetchAll("
                    SELECT
                        e.Entegrasyonlar_id,
                        e.Entegrasyonlar_adi,
                        e.Entegrasyonlar_tip,
                        e.Entegrasyonlar_BaseURL,
                        e.Entegrasyonlar_ApiKey,
                        e.Entegrasyonlar_ikon,
                        e.Durum,
                        CONVERT(VARCHAR(19), e.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        (SELECT COUNT(*) FROM EntegrasyonKanallari k WHERE k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id AND k.Durum = 1) as aktif_kanal
                    FROM Entegrasyonlar e
                    WHERE $whereClause
                    ORDER BY e.Entegrasyonlar_id
                ", $params);
                echo json_encode(['success' => true, 'data' => $list]);
                break;

            // --- Entegrasyon getir ---
            case 'get_entegrasyon':
                $id  = (int)($_POST['entegrasyon_id'] ?? 0);
                $row = $db->fetchOne("SELECT * FROM Entegrasyonlar WHERE Entegrasyonlar_id = ?", [$id]);
                // ApiKey maskeli gelsin, ham değer yok
                if ($row) unset($row['Entegrasyonlar_ApiKey']);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            // --- Entegrasyon kaydet / güncelle ---
            case 'save_entegrasyon':
                $id = (int)($_POST['entegrasyon_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $adi     = trim($_POST['Entegrasyonlar_adi']    ?? '');
                $tip     = trim($_POST['Entegrasyonlar_tip']    ?? '');
                $baseUrl = trim($_POST['Entegrasyonlar_BaseURL'] ?? '');
                $apiKey  = trim($_POST['Entegrasyonlar_ApiKey']  ?? '');
                $ikon    = trim($_POST['Entegrasyonlar_ikon']    ?? 'bi bi-plug');
                $durum   = isset($_POST['Durum']) ? 1 : 0;

                if (!$adi || !$tip) {
                    echo json_encode(['success' => false, 'message' => 'Ad ve tip zorunludur!']); break;
                }

                $data = [
                    'Entegrasyonlar_adi'     => $adi,
                    'Entegrasyonlar_tip'     => $tip,
                    'Entegrasyonlar_BaseURL' => $baseUrl ?: null,
                    'Entegrasyonlar_ikon'    => $ikon ?: 'bi bi-plug',
                    'Durum'                  => $durum,
                    'GuncellemeTarihi'       => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'   => $user['kullanici_id'],
                ];

                if ($apiKey !== '') {
                    $data['Entegrasyonlar_ApiKey'] = $apiKey;
                }

                if ($id > 0) {
                    $result = $db->update('Entegrasyonlar', $data, ['Entegrasyonlar_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Entegrasyon güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']    = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('Entegrasyonlar', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Entegrasyon eklendi' : 'Ekleme hatası']);
                }
                break;

            // --- Kanal listesi ---
            case 'list_kanallar':
                $entId  = (int)($_POST['entegrasyon_id'] ?? 0);
                $search = trim($_POST['search'] ?? '');
                $durum  = $_POST['durum'] ?? '';

                $where  = ["1=1"];
                $params = [];

                if ($entId) {
                    $where[]  = "k.EntegrasyonKanallari_Entegrasyon_id = ?";
                    $params[] = $entId;
                }
                if ($search) {
                    $where[]  = "k.EntegrasyonKanallari_adi LIKE ?";
                    $params[] = "%$search%";
                }
                if ($durum !== '') {
                    $where[]  = "k.Durum = ?";
                    $params[] = $durum;
                }

                $whereClause = implode(' AND ', $where);
                $list = $db->fetchAll("
                    SELECT
                        k.EntegrasyonKanallari_id,
                        k.EntegrasyonKanallari_Entegrasyon_id,
                        k.EntegrasyonKanallari_adi,
                        k.Durum,
                        CONVERT(VARCHAR(19), k.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        ko.kullanici_ad + ' ' + ko.kullanici_soyad as OlusturanAd,
                        e.Entegrasyonlar_adi,
                        e.Entegrasyonlar_ikon,
                        e.Entegrasyonlar_tip
                    FROM EntegrasyonKanallari k
                    LEFT JOIN kullanicilar ko ON k.OlusturanKullanici = ko.kullanici_id
                    LEFT JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE $whereClause
                    ORDER BY e.Entegrasyonlar_id, k.EntegrasyonKanallari_id
                ", $params);
                echo json_encode(['success' => true, 'data' => $list]);
                break;

            // --- Kanal getir ---
            case 'get_kanal':
                $id  = (int)($_POST['kanal_id'] ?? 0);
                $row = $db->fetchOne("
                    SELECT EntegrasyonKanallari_id, EntegrasyonKanallari_Entegrasyon_id,
                           EntegrasyonKanallari_adi, Durum
                    FROM EntegrasyonKanallari WHERE EntegrasyonKanallari_id = ?
                ", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            // --- Kanal kaydet / güncelle ---
            case 'save_kanal':
                $id = (int)($_POST['kanal_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $entId = (int)($_POST['EntegrasyonKanallari_Entegrasyon_id'] ?? 0);
                $adi   = trim($_POST['EntegrasyonKanallari_adi']   ?? '');
                $sifre = trim($_POST['EntegrasyonKanallari_sifre'] ?? '');
                $durum = isset($_POST['Durum']) ? 1 : 0;

                if (!$adi) {
                    echo json_encode(['success' => false, 'message' => 'Kanal adı zorunludur!']); break;
                }
                if ($id == 0 && !$entId) {
                    echo json_encode(['success' => false, 'message' => 'Entegrasyon seçilmedi!']); break;
                }

                $data = [
                    'EntegrasyonKanallari_adi' => $adi,
                    'Durum'                    => $durum,
                    'GuncellemeTarihi'         => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'     => $user['kullanici_id'],
                ];
                if ($sifre !== '') {
                    $data['EntegrasyonKanallari_sifre'] = $sifre;
                }

                if ($id > 0) {
                    $result = $db->update('EntegrasyonKanallari', $data, ['EntegrasyonKanallari_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kanal güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['EntegrasyonKanallari_Entegrasyon_id'] = $entId;
                    $data['OlusturmaTarihi']    = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('EntegrasyonKanallari', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kanal eklendi' : 'Ekleme hatası']);
                }
                break;

            // --- Kanal sil ---
            case 'delete_kanal':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }
                $id     = (int)($_POST['kanal_id'] ?? 0);
                $result = $db->delete('EntegrasyonKanallari', ['EntegrasyonKanallari_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kanal silindi' : 'Silme hatası']);
                break;

            // --- Entegrasyon test ---
            case 'test_entegrasyon':
                $id  = (int)($_POST['entegrasyon_id'] ?? 0);
                $ent = $db->fetchOne("SELECT * FROM Entegrasyonlar WHERE Entegrasyonlar_id = ?", [$id]);

                if (!$ent) { echo json_encode(['success' => false, 'message' => 'Entegrasyon bulunamadı']); break; }

                if ($ent['Entegrasyonlar_tip'] === 'whatsapp_evolution') {
                    if (!$ent['Entegrasyonlar_BaseURL'] || !$ent['Entegrasyonlar_ApiKey']) {
                        echo json_encode(['success' => false, 'message' => 'BaseURL veya Global API Key eksik. Lütfen önce kaydedin.']); break;
                    }
                    $url = rtrim($ent['Entegrasyonlar_BaseURL'], '/') . '/instance/fetchInstances';
                    $ch  = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 10,
                        CURLOPT_HTTPHEADER     => ['apikey: ' . $ent['Entegrasyonlar_ApiKey']],
                        CURLOPT_SSL_VERIFYPEER => false,
                    ]);
                    $response  = curl_exec($ch);
                    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlError = curl_error($ch);
                    curl_close($ch);

                    if ($curlError) {
                        echo json_encode(['success' => false, 'message' => 'Bağlantı hatası: ' . $curlError, 'detail' => null]); break;
                    }
                    $decoded = json_decode($response, true);
                    if ($httpCode === 200) {
                        $count = is_array($decoded) ? count($decoded) : '?';
                        echo json_encode(['success' => true, 'message' => "Bağlantı başarılı! Sunucuda $count instance bulundu.", 'detail' => $response]);
                    } else {
                        echo json_encode(['success' => false, 'message' => "Sunucu HTTP $httpCode döndü.", 'detail' => $response]);
                    }
                } elseif ($ent['Entegrasyonlar_tip'] === 'gmail') {
                    // Gmail için sadece SMTP sunucusuna erişim testi
                    $fp = @stream_socket_client('ssl://smtp.gmail.com:465', $errno, $errstr, 10);
                    if ($fp) {
                        fclose($fp);
                        echo json_encode(['success' => true, 'message' => 'Gmail SMTP sunucusuna (smtp.gmail.com:465) erişim başarılı.', 'detail' => null]);
                    } else {
                        echo json_encode(['success' => false, 'message' => "Gmail SMTP sunucusuna erişilemedi. Hata: $errstr ($errno)", 'detail' => null]);
                    }
                } else {
                    echo json_encode(['success' => false, 'message' => 'Bu entegrasyon tipi için test desteklenmiyor.', 'detail' => null]);
                }
                break;

            // --- Kanal test ---
            case 'test_kanal':
                $id   = (int)($_POST['kanal_id'] ?? 0);
                $kanal = $db->fetchOne("
                    SELECT k.*, e.Entegrasyonlar_tip, e.Entegrasyonlar_BaseURL, e.Entegrasyonlar_ApiKey
                    FROM EntegrasyonKanallari k
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE k.EntegrasyonKanallari_id = ?
                ", [$id]);

                if (!$kanal) { echo json_encode(['success' => false, 'message' => 'Kanal bulunamadı']); break; }

                if ($kanal['Entegrasyonlar_tip'] === 'whatsapp_evolution') {
                    if (!$kanal['Entegrasyonlar_BaseURL'] || !$kanal['Entegrasyonlar_ApiKey']) {
                        echo json_encode(['success' => false, 'message' => 'Entegrasyon BaseURL veya API Key eksik.']); break;
                    }
                    $instanceName = $kanal['EntegrasyonKanallari_adi'];
                    $url = rtrim($kanal['Entegrasyonlar_BaseURL'], '/') . '/instance/connectionState/' . urlencode($instanceName);
                    $ch  = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 10,
                        CURLOPT_HTTPHEADER     => ['apikey: ' . $kanal['Entegrasyonlar_ApiKey']],
                        CURLOPT_SSL_VERIFYPEER => false,
                    ]);
                    $response  = curl_exec($ch);
                    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlError = curl_error($ch);
                    curl_close($ch);

                    if ($curlError) {
                        echo json_encode(['success' => false, 'message' => 'Bağlantı hatası: ' . $curlError, 'detail' => null]); break;
                    }
                    $decoded = json_decode($response, true);
                    $state   = $decoded['instance']['state'] ?? ($decoded['state'] ?? null);

                    if ($httpCode === 200 && $state) {
                        $ok = in_array(strtolower($state), ['open', 'connected']);
                        echo json_encode([
                            'success' => $ok,
                            'message' => $ok ? "Instance bağlı! Durum: $state" : "Instance bağlı değil. Durum: $state",
                            'detail'  => $response
                        ]);
                    } elseif ($httpCode === 404) {
                        echo json_encode(['success' => false, 'message' => "Instance bulunamadı. Adı kontrol edin: \"$instanceName\"", 'detail' => $response]);
                    } else {
                        echo json_encode(['success' => false, 'message' => "Sunucu HTTP $httpCode döndü.", 'detail' => $response]);
                    }

                } elseif ($kanal['Entegrasyonlar_tip'] === 'gmail') {
                    $email    = $kanal['EntegrasyonKanallari_adi'];
                    $password = $kanal['EntegrasyonKanallari_sifre'];

                    if (!$email || !$password) {
                        echo json_encode(['success' => false, 'message' => 'E-posta veya uygulama şifresi eksik.']); break;
                    }

                    $smtp = @stream_socket_client('ssl://smtp.gmail.com:465', $errno, $errstr, 15);
                    if (!$smtp) {
                        echo json_encode(['success' => false, 'message' => "SMTP sunucusuna bağlanılamadı: $errstr ($errno)", 'detail' => null]); break;
                    }

                    stream_set_timeout($smtp, 10);
                    fgets($smtp, 1024); // 220 greeting

                    fwrite($smtp, "EHLO localhost\r\n");
                    $ehlo = '';
                    while ($line = fgets($smtp, 1024)) { $ehlo .= $line; if ($line[3] === ' ') break; }

                    fwrite($smtp, "AUTH LOGIN\r\n");
                    fgets($smtp, 1024); // 334 Username

                    fwrite($smtp, base64_encode($email) . "\r\n");
                    fgets($smtp, 1024); // 334 Password

                    fwrite($smtp, base64_encode($password) . "\r\n");
                    $authResp = fgets($smtp, 1024);

                    fwrite($smtp, "QUIT\r\n");
                    fclose($smtp);

                    if (strpos($authResp, '235') !== false) {
                        echo json_encode(['success' => true, 'message' => "Gmail kimlik doğrulaması başarılı! ($email)", 'detail' => trim($authResp)]);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Kimlik doğrulaması başarısız. Uygulama şifresini kontrol edin.', 'detail' => trim($authResp)]);
                    }
                } else {
                    echo json_encode(['success' => false, 'message' => 'Bu kanal tipi için test desteklenmiyor.', 'detail' => null]);
                }
                break;

            // --- Entegrasyon listesi (dropdown için) ---
            case 'entegrasyon_dropdown':
                $list = $db->fetchAll("SELECT Entegrasyonlar_id, Entegrasyonlar_adi, Entegrasyonlar_tip, Entegrasyonlar_ikon FROM Entegrasyonlar WHERE Durum = 1 ORDER BY Entegrasyonlar_adi");
                echo json_encode(['success' => true, 'data' => $list]);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">

    <style>
        .status-badge    { padding: .25rem .5rem; border-radius: .25rem; font-size: .8rem; }
        .status-active   { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
        .api-key-wrap    { position: relative; }
        .api-key-wrap input { padding-right: 40px; font-family: monospace; font-size: .875rem; }
        .api-key-toggle  { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #6c757d; cursor: pointer; padding: 0; }
        .ent-ikon        { font-size: 1.2rem; vertical-align: middle; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
<div class="app-wrapper">
    <?php include __DIR__ . '/../includes/header.php'; ?>
    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="app-main">
        <div class="app-content-header">
            <div class="container-fluid">
                <div class="row">
                    <div class="col-sm-6"><h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3></div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-end">
                            <?php if ($menuAdi): ?>
                            <li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li>
                            <?php endif; ?>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div class="app-content">
            <div class="container-fluid">

                <!-- Info Boxes -->
                <div class="row mb-3">
                    <div class="col-md-4">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-plug-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif Entegrasyon</span>
                                <span class="info-box-number" id="stat-entegrasyon">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-diagram-3-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif Kanal</span>
                                <span class="info-box-number" id="stat-kanal">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="info-box text-bg-secondary">
                            <span class="info-box-icon"><i class="bi bi-pause-circle-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif Kanal</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ===================== ENTEGRASYONLAR ===================== -->

                <!-- Filtre: Entegrasyonlar -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Entegrasyon Filtresi</h3>
                        <div class="card-tools">
                            <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterEntCard">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterEntCard">
                        <form id="filterEntForm">
                            <div class="row g-3">
                                <div class="col-md-5">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" id="fent_search" placeholder="Entegrasyon adı veya tip...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="fent_durum">
                                        <option value="">Tümü</option>
                                        <option value="1">Aktif</option>
                                        <option value="0">Pasif</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                    <button type="button" class="btn btn-secondary" id="clearEntFilters"><i class="bi bi-x-circle"></i> Temizle</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Entegrasyonlar DataTable -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-plug me-1"></i> Entegrasyonlar</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button class="btn btn-primary btn-sm" onclick="openEntModal(0)">
                                <i class="bi bi-plus-circle"></i> Yeni Entegrasyon
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="entTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Entegrasyon</th>
                                    <th>Tip</th>
                                    <th>Base URL</th>
                                    <th>Aktif Kanal</th>
                                    <th>Durum</th>
                                    <th>İşlemler</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>

                <!-- ===================== KANALLAR ===================== -->

                <!-- Filtre: Kanallar -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Kanal Filtresi</h3>
                        <div class="card-tools">
                            <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterKanalCard">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterKanalCard">
                        <form id="filterKanalForm">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Entegrasyon</label>
                                    <select class="form-select" id="fk_entegrasyon">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" id="fk_search" placeholder="Kanal adı...">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="fk_durum">
                                        <option value="">Tümü</option>
                                        <option value="1">Aktif</option>
                                        <option value="0">Pasif</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                    <button type="button" class="btn btn-secondary" id="clearKanalFilters"><i class="bi bi-x-circle"></i> Temizle</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Kanallar DataTable -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-diagram-3 me-1"></i> Kanallar</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button class="btn btn-primary btn-sm" onclick="openKanalModal(0)">
                                <i class="bi bi-plus-circle"></i> Yeni Kanal
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="kanalTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Entegrasyon</th>
                                    <th>Kanal Adı</th>
                                    <th>Durum</th>
                                    <th>Ekleyen</th>
                                    <th>Eklenme Tarihi</th>
                                    <th>İşlemler</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </main>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- Test Sonuç Modal -->
<div class="modal fade" id="testModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header text-bg-secondary" id="testModalHeader">
                <h5 class="modal-title"><i class="bi bi-lightning-charge me-1"></i> Bağlantı Testi</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="testModalBody">
                <div class="d-flex align-items-center">
                    <div class="spinner-border text-primary me-2" role="status" style="width:1.4rem;height:1.4rem;"></div>
                    Test yapılıyor...
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
            </div>
        </div>
    </div>
</div>

<!-- Entegrasyon Modal -->
<div class="modal fade" id="entModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="entModalLabel">Entegrasyon Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="entForm">
                <div class="modal-body">
                    <input type="hidden" id="entegrasyon_id" name="entegrasyon_id" value="">

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Entegrasyon Adı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="Entegrasyonlar_adi" name="Entegrasyonlar_adi" required placeholder="Örn: WhatsApp (Evolution API)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Tip <span class="text-danger">*</span></label>
                            <select class="form-select" id="Entegrasyonlar_tip" name="Entegrasyonlar_tip" required>
                                <option value="">Seçin...</option>
                                <option value="whatsapp_evolution">whatsapp_evolution</option>
                                <option value="gmail">gmail</option>
                                <option value="anthropic">anthropic</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">İkon (Bootstrap)</label>
                            <input type="text" class="form-control" id="Entegrasyonlar_ikon" name="Entegrasyonlar_ikon" placeholder="bi bi-plug">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Base URL</label>
                            <input type="url" class="form-control" id="Entegrasyonlar_BaseURL" name="Entegrasyonlar_BaseURL" placeholder="https://...">
                        </div>
                        <div class="col-12">
                            <label class="form-label">API Key / Global Şifre</label>
                            <div class="api-key-wrap">
                                <input type="password" class="form-control" id="Entegrasyonlar_ApiKey" name="Entegrasyonlar_ApiKey" placeholder="Değiştirmek için girin">
                                <button type="button" class="api-key-toggle" onclick="toggleVis('Entegrasyonlar_ApiKey', 'entApiIcon')"><i class="bi bi-eye" id="entApiIcon"></i></button>
                            </div>
                            <div class="form-text">Boş bırakırsanız mevcut değer korunur.</div>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="entDurum" name="Durum" checked>
                                <label class="form-check-label" for="entDurum">Aktif</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Kanal Modal -->
<div class="modal fade" id="kanalModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="kanalModalLabel">Kanal Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="kanalForm">
                <div class="modal-body">
                    <input type="hidden" id="kanal_id" name="kanal_id" value="">

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Entegrasyon <span class="text-danger">*</span></label>
                            <select class="form-select" id="EntegrasyonKanallari_Entegrasyon_id" name="EntegrasyonKanallari_Entegrasyon_id" required>
                                <option value="">Seçin...</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label" id="kanalAdiLabel">Kanal Adı / E-posta <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="EntegrasyonKanallari_adi" name="EntegrasyonKanallari_adi" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label" id="sifreLabel">Şifre / API Key / Uygulama Şifresi</label>
                            <div class="api-key-wrap">
                                <input type="password" class="form-control" id="EntegrasyonKanallari_sifre" name="EntegrasyonKanallari_sifre" placeholder="Değiştirmek için girin, boş bırakın">
                                <button type="button" class="api-key-toggle" onclick="toggleVis('EntegrasyonKanallari_sifre', 'kanalSifreIcon')"><i class="bi bi-eye" id="kanalSifreIcon"></i></button>
                            </div>
                            <div class="form-text">Boş bırakırsanız mevcut değer korunur.</div>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="kanalDurum" name="Durum" checked>
                                <label class="form-check-label" for="kanalDurum">Aktif</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
<script src="/Admin/assets/js/custom.js"></script>

<script>
const permissions = {
    canAdd:    <?= $permissions['can_add']    ? 'true' : 'false' ?>,
    canEdit:   <?= $permissions['can_edit']   ? 'true' : 'false' ?>,
    canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
};

let entModal, kanalModal;
let entTable, kanalTable;
let entFilters = {}, kanalFilters = {};

function escHtml(str) {
    if (!str) return '-';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

function formatDate(d) {
    if (!d) return '-';
    try {
        if (typeof d === 'object' && d.date) d = d.date;
        const dt = new Date(String(d).replace(' ', 'T'));
        if (isNaN(dt.getTime())) return '-';
        return dt.toLocaleDateString('tr-TR', { year:'numeric', month:'2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit' });
    } catch(e) { return '-'; }
}

$(document).ready(function () {
    entModal   = new bootstrap.Modal(document.getElementById('entModal'));
    kanalModal = new bootstrap.Modal(document.getElementById('kanalModal'));

    entTable = $('#entTable').DataTable({
        language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
        order: [[0, 'asc']],
        columnDefs: [{ orderable: false, targets: [3, 4, 5] }],
        pageLength: 25,
        lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Tümü']]
    });

    kanalTable = $('#kanalTable').DataTable({
        language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
        order: [[0, 'asc']],
        columnDefs: [{ orderable: false, targets: [2, 5] }],
        pageLength: 25,
        lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Tümü']]
    });

    // Select2 başlat
    $('#fent_durum, #fk_entegrasyon, #fk_durum').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
    $('#Entegrasyonlar_tip').select2({ theme: 'bootstrap-5', placeholder: 'Seçin...', width: '100%', dropdownParent: $('#entModal') });
    $('#EntegrasyonKanallari_Entegrasyon_id').select2({ theme: 'bootstrap-5', placeholder: 'Seçin...', width: '100%', dropdownParent: $('#kanalModal') });

    loadStats();
    loadEntegrasyonlar();
    loadKanallar();
    loadEntegrasyonDropdown();

    // Entegrasyon filtresi
    $('#filterEntForm').on('submit', function (e) {
        e.preventDefault();
        entFilters = { search: $('#fent_search').val(), durum: $('#fent_durum').val() };
        Object.keys(entFilters).forEach(k => { if (!entFilters[k]) delete entFilters[k]; });
        loadEntegrasyonlar();
        showToast('Filtre uygulandı', 'info');
    });
    $('#clearEntFilters').on('click', function () {
        $('#filterEntForm')[0].reset();
        $('#fent_durum').val('').trigger('change.select2');
        entFilters = {};
        loadEntegrasyonlar();
        showToast('Filtreler temizlendi', 'info');
    });

    // Kanal filtresi
    $('#filterKanalForm').on('submit', function (e) {
        e.preventDefault();
        kanalFilters = {
            entegrasyon_id: $('#fk_entegrasyon').val(),
            search:         $('#fk_search').val(),
            durum:          $('#fk_durum').val()
        };
        Object.keys(kanalFilters).forEach(k => { if (!kanalFilters[k]) delete kanalFilters[k]; });
        loadKanallar();
        showToast('Filtre uygulandı', 'info');
    });
    $('#clearKanalFilters').on('click', function () {
        $('#filterKanalForm')[0].reset();
        $('#fk_entegrasyon, #fk_durum').val('').trigger('change.select2');
        kanalFilters = {};
        loadKanallar();
        showToast('Filtreler temizlendi', 'info');
    });

    // Form submit
    $('#entForm').on('submit', function (e) { e.preventDefault(); saveEntegrasyon(); });
    $('#kanalForm').on('submit', function (e) { e.preventDefault(); saveKanal(); });

    // Entegrasyon seçilince kanal adı etiketini güncelle
    $('#EntegrasyonKanallari_Entegrasyon_id').on('change', function () {
        updateKanalLabels($(this).find(':selected').data('tip') || '');
    });
});

function loadStats() {
    $.post('', { action: 'stats' }, function (r) {
        if (r.success) {
            $('#stat-entegrasyon').text(r.data.toplam_entegrasyon);
            $('#stat-kanal').text(r.data.toplam_kanal);
            $('#stat-pasif').text(r.data.pasif_kanal);
        }
    });
}

function loadEntegrasyonDropdown() {
    $.post('', { action: 'entegrasyon_dropdown' }, function (r) {
        if (!r.success) return;
        const sel = $('#EntegrasyonKanallari_Entegrasyon_id');
        const fk  = $('#fk_entegrasyon');
        sel.find('option:not(:first)').remove();
        fk.find('option:not(:first)').remove();
        r.data.forEach(e => {
            sel.append(`<option value="${e.Entegrasyonlar_id}" data-tip="${escHtml(e.Entegrasyonlar_tip)}">${escHtml(e.Entegrasyonlar_adi)}</option>`);
            fk.append(`<option value="${e.Entegrasyonlar_id}">${escHtml(e.Entegrasyonlar_adi)}</option>`);
        });
        sel.trigger('change.select2');
        fk.trigger('change.select2');
    });
}

function loadEntegrasyonlar() {
    $.ajax({
        url: '', method: 'POST',
        data: { action: 'list_entegrasyonlar', ...entFilters },
        dataType: 'json',
        success: function (r) {
            if (!r.success) { showToast('Entegrasyonlar yüklenemedi', 'error'); return; }
            entTable.clear();
            r.data.forEach(function (e) {
                const ikon = e.Entegrasyonlar_ikon || 'bi bi-plug';
                const entAdi = `<i class="${escHtml(ikon)} ent-ikon me-1"></i>${escHtml(e.Entegrasyonlar_adi)}`;
                const tip    = `<code class="small">${escHtml(e.Entegrasyonlar_tip)}</code>`;
                const url    = e.Entegrasyonlar_BaseURL
                    ? `<a href="${escHtml(e.Entegrasyonlar_BaseURL)}" target="_blank" class="small text-truncate d-block" style="max-width:200px">${escHtml(e.Entegrasyonlar_BaseURL)}</a>`
                    : '<span class="text-muted small">—</span>';
                const kanalBadge = `<span class="badge bg-success">${e.aktif_kanal}</span>`;
                const durum = e.Durum
                    ? '<span class="status-badge status-active">Aktif</span>'
                    : '<span class="status-badge status-inactive">Pasif</span>';

                let islemler = '';
                islemler += `<button class="btn btn-sm btn-outline-success me-1" onclick="testEntegrasyon(${e.Entegrasyonlar_id})" title="Bağlantıyı Test Et"><i class="bi bi-lightning-charge"></i></button>`;
                if (permissions.canEdit) {
                    islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editEntegrasyon(${e.Entegrasyonlar_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
                }
                islemler += `<button class="btn btn-sm btn-outline-info" onclick="filterByEnt(${e.Entegrasyonlar_id})" title="Kanallarını göster"><i class="bi bi-diagram-3"></i></button>`;

                entTable.row.add([entAdi, tip, url, kanalBadge, durum, islemler]);
            });
            entTable.draw();
        },
        error: function () { showToast('Sunucu hatası', 'error'); }
    });
}

function loadKanallar() {
    $.ajax({
        url: '', method: 'POST',
        data: { action: 'list_kanallar', ...kanalFilters },
        dataType: 'json',
        success: function (r) {
            if (!r.success) { showToast('Kanallar yüklenemedi', 'error'); return; }
            kanalTable.clear();
            r.data.forEach(function (k) {
                const ikon   = k.Entegrasyonlar_ikon || 'bi bi-plug';
                const entAdi = `<small><i class="${escHtml(ikon)} me-1"></i>${escHtml(k.Entegrasyonlar_adi)}</small>`;
                const durum  = k.Durum
                    ? '<span class="status-badge status-active">Aktif</span>'
                    : '<span class="status-badge status-inactive">Pasif</span>';

                let islemler = '';
                islemler += `<button class="btn btn-sm btn-outline-success me-1" onclick="testKanal(${k.EntegrasyonKanallari_id})" title="Kanalı Test Et"><i class="bi bi-lightning-charge"></i></button>`;
                if (permissions.canEdit) {
                    islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editKanal(${k.EntegrasyonKanallari_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
                }
                if (permissions.canDelete) {
                    islemler += `<button class="btn btn-sm btn-danger" onclick="deleteKanal(${k.EntegrasyonKanallari_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
                }
                if (!islemler) islemler = '<span class="text-muted">-</span>';

                kanalTable.row.add([
                    entAdi,
                    escHtml(k.EntegrasyonKanallari_adi),
                    durum,
                    escHtml(k.OlusturanAd),
                    formatDate(k.OlusturmaTarihi),
                    islemler
                ]);
            });
            kanalTable.draw();
        },
        error: function () { showToast('Sunucu hatası', 'error'); }
    });
}

// Entegrasyon satırındaki "kanalları göster" butonu
function filterByEnt(entId) {
    $('#fk_entegrasyon').val(entId).trigger('change.select2');
    kanalFilters = { entegrasyon_id: entId };
    loadKanallar();
    // Kanal filtresini aç
    const fc = document.getElementById('filterKanalCard');
    if (!fc.classList.contains('show')) {
        new bootstrap.Collapse(fc, { toggle: true });
    }
    document.getElementById('kanalTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
    showToast('Kanal filtresi uygulandı', 'info');
}

function openEntModal(id) {
    document.getElementById('entForm').reset();
    document.getElementById('entegrasyon_id').value = id;
    document.getElementById('entModalLabel').textContent = id ? 'Entegrasyon Düzenle' : 'Yeni Entegrasyon Ekle';
    document.getElementById('Entegrasyonlar_ApiKey').placeholder = id ? 'Değiştirmek için girin' : 'API anahtarı';
    $('#Entegrasyonlar_tip').val('').trigger('change.select2');
    entModal.show();
}

function editEntegrasyon(id) {
    $.post('', { action: 'get_entegrasyon', entegrasyon_id: id }, function (r) {
        if (!r.success || !r.data) { showToast('Kayıt bulunamadı', 'error'); return; }
        const d = r.data;
        document.getElementById('entegrasyon_id').value          = d.Entegrasyonlar_id;
        document.getElementById('Entegrasyonlar_adi').value      = d.Entegrasyonlar_adi || '';
        document.getElementById('Entegrasyonlar_BaseURL').value  = d.Entegrasyonlar_BaseURL || '';
        document.getElementById('Entegrasyonlar_ikon').value     = d.Entegrasyonlar_ikon || '';
        document.getElementById('Entegrasyonlar_ApiKey').value   = '';
        document.getElementById('entDurum').checked              = d.Durum == 1;
        document.getElementById('entModalLabel').textContent     = 'Entegrasyon Düzenle';
        $('#Entegrasyonlar_tip').val(d.Entegrasyonlar_tip).trigger('change.select2');
        entModal.show();
    });
}

function saveEntegrasyon() {
    const formData = new FormData(document.getElementById('entForm'));
    formData.append('action', 'save_entegrasyon');
    $.ajax({
        url: '', method: 'POST',
        data: formData, processData: false, contentType: false, dataType: 'json',
        success: function (r) {
            if (r.success) {
                showToast(r.message, 'success');
                entModal.hide();
                loadEntegrasyonlar();
                loadEntegrasyonDropdown();
                loadStats();
            } else {
                showToast(r.message, 'error');
            }
        },
        error: function () { showToast('Kayıt hatası', 'error'); }
    });
}

function openKanalModal(id) {
    document.getElementById('kanalForm').reset();
    document.getElementById('kanal_id').value = id;
    document.getElementById('kanalModalLabel').textContent = id ? 'Kanal Düzenle' : 'Yeni Kanal Ekle';
    document.getElementById('EntegrasyonKanallari_sifre').placeholder = id ? 'Değiştirmek için girin' : 'Şifre / API Key';
    $('#EntegrasyonKanallari_Entegrasyon_id').val('').trigger('change.select2');
    updateKanalLabels('');
    kanalModal.show();
}

function editKanal(id) {
    $.post('', { action: 'get_kanal', kanal_id: id }, function (r) {
        if (!r.success || !r.data) { showToast('Kayıt bulunamadı', 'error'); return; }
        const d = r.data;
        document.getElementById('kanal_id').value = d.EntegrasyonKanallari_id;
        document.getElementById('EntegrasyonKanallari_adi').value   = d.EntegrasyonKanallari_adi || '';
        document.getElementById('EntegrasyonKanallari_sifre').value = '';
        document.getElementById('kanalDurum').checked = d.Durum == 1;
        document.getElementById('kanalModalLabel').textContent = 'Kanal Düzenle';
        $('#EntegrasyonKanallari_Entegrasyon_id').val(d.EntegrasyonKanallari_Entegrasyon_id).trigger('change.select2');
        const tip = $('#EntegrasyonKanallari_Entegrasyon_id').find(':selected').data('tip') || '';
        updateKanalLabels(tip);
        kanalModal.show();
    });
}

function saveKanal() {
    const formData = new FormData(document.getElementById('kanalForm'));
    formData.append('action', 'save_kanal');
    $.ajax({
        url: '', method: 'POST',
        data: formData, processData: false, contentType: false, dataType: 'json',
        success: function (r) {
            if (r.success) {
                showToast(r.message, 'success');
                kanalModal.hide();
                loadKanallar();
                loadStats();
            } else {
                showToast(r.message, 'error');
            }
        },
        error: function () { showToast('Kayıt hatası', 'error'); }
    });
}

function deleteKanal(id) {
    confirmAction('Bu kanalı silmek istediğinize emin misiniz?', 'Bu işlem geri alınamaz!', function () {
        $.post('', { action: 'delete_kanal', kanal_id: id }, function (r) {
            if (r.success) {
                showSuccess('Silindi!', r.message);
                loadKanallar();
                loadStats();
            } else {
                showError('Hata!', r.message);
            }
        });
    });
}

function updateKanalLabels(tip) {
    const labels = {
        'whatsapp_evolution': { adi: 'Instance Adı', sifre: 'Instance API Key (opsiyonel)' },
        'gmail':              { adi: 'E-posta Adresi', sifre: 'Uygulama Şifresi (Gmail App Password)' },
    };
    const lbl = labels[tip] || { adi: 'Kanal Adı / E-posta', sifre: 'Şifre / API Key' };
    document.getElementById('kanalAdiLabel').innerHTML = `${lbl.adi} <span class="text-danger">*</span>`;
    document.getElementById('sifreLabel').textContent  = lbl.sifre;
}

function testEntegrasyon(id) {
    showTestModal('Entegrasyon Test Ediliyor...', null, null);
    $.post('', { action: 'test_entegrasyon', entegrasyon_id: id }, function (r) {
        showTestModal(r.message, r.success, r.detail || null);
    }).fail(function () {
        showTestModal('Sunucu hatası oluştu.', false, null);
    });
}

function testKanal(id) {
    showTestModal('Kanal Test Ediliyor...', null, null);
    $.post('', { action: 'test_kanal', kanal_id: id }, function (r) {
        showTestModal(r.message, r.success, r.detail || null);
    }).fail(function () {
        showTestModal('Sunucu hatası oluştu.', false, null);
    });
}

function showTestModal(message, success, detail) {
    let icon, headerCls;
    if (success === null) {
        icon = '<div class="spinner-border text-primary me-2" role="status" style="width:1.4rem;height:1.4rem;"></div>';
        headerCls = 'text-bg-secondary';
    } else if (success) {
        icon = '<i class="bi bi-check-circle-fill text-success me-2 fs-5"></i>';
        headerCls = 'text-bg-success';
    } else {
        icon = '<i class="bi bi-x-circle-fill text-danger me-2 fs-5"></i>';
        headerCls = 'text-bg-danger';
    }

    let detailHtml = '';
    if (detail) {
        let prettyDetail = detail;
        try { prettyDetail = JSON.stringify(JSON.parse(detail), null, 2); } catch(e) {}
        detailHtml = `<hr><small class="text-muted">Sunucu yanıtı:</small>
            <pre style="background:#f8f9fa;border:1px solid #dee2e6;border-radius:4px;padding:8px;font-size:.75rem;max-height:200px;overflow-y:auto;white-space:pre-wrap;word-break:break-all">${escHtml(prettyDetail)}</pre>`;
    }

    document.getElementById('testModalHeader').className = `modal-header ${headerCls}`;
    document.getElementById('testModalBody').innerHTML   = `<p class="mb-0 d-flex align-items-center">${icon} ${escHtml(message)}</p>${detailHtml}`;

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('testModal'));
    modal.show();
}

function toggleVis(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon  = document.getElementById(iconId);
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'bi bi-eye';
    }
}
</script>
</body>
</html>
