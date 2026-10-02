<?php
/**
 * Admin Panel - Cari Yönetimi
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';

requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

// Sayfa yetki kontrolü
$currentPagefile  = basename($_SERVER['PHP_SELF']);
$pagePermissions  = PageAuth::checkPagePermissions(
    $user['kullanici_id'],
    $user['departman_id'],
    $currentPagefile
);

if (!$pagePermissions['has_access']) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $pagePermissions['error'] ?? 'Bu sayfaya erişim yetkiniz bulunmamaktadır.']);
        exit;
    }
    PageAuth::accessDenied($pagePermissions['error'] ?? 'Bu sayfaya erişim yetkiniz bulunmamaktadır.');
}

// Sayfa bilgileri
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Cari Yönetimi';
$pageDescription = $pageinfo['sayfalar_aciklama']  ?? '';
$menuAdi         = $pageinfo['menu_adi']            ?? null;

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'CRM Portal';

// Telefon numarasını 905XXXXXXXXX formatına normalize eder
function normalizeTelefon(string $tel): string {
    $tel = preg_replace('/\D/', '', $tel); // sadece rakam
    if (str_starts_with($tel, '00')) $tel = substr($tel, 2); // 0090... → 90...
    if (str_starts_with($tel, '90') && strlen($tel) === 12) return $tel; // zaten doğru
    if (str_starts_with($tel, '0'))  $tel = '9' . $tel;     // 05... → 905...
    if (str_starts_with($tel, '5'))  $tel = '90' . $tel;    // 5... → 905...
    return $tel;
}

// =====================================================================
// AJAX İşlemleri
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');

    try {
        $action = $_POST['action'] ?? '';

        // ----------------------------------------------------------------
        // İstatistikler
        // ----------------------------------------------------------------
        if ($action === 'stats') {
            $stats = [
                'toplam' => $db->fetchOne("SELECT COUNT(*) as sayi FROM Cariler")['sayi'] ?? 0,
                'aktif'  => $db->fetchOne("SELECT COUNT(*) as sayi FROM Cariler WHERE Durum = 1")['sayi'] ?? 0,
                'pasif'  => $db->fetchOne("SELECT COUNT(*) as sayi FROM Cariler WHERE Durum = 0")['sayi'] ?? 0,
            ];

            $sonKayit = $db->fetchOne("
                SELECT TOP 1 Cariler_AdSoyad,
                       CONVERT(VARCHAR(10), OlusturmaTarihi, 104) as tarih
                FROM Cariler ORDER BY OlusturmaTarihi DESC
            ");
            $stats['son_kayit'] = $sonKayit
                ? $sonKayit['Cariler_AdSoyad'] . ' (' . $sonKayit['tarih'] . ')'
                : '-';

            echo json_encode(['success' => true, 'data' => $stats]);
            exit;
        }

        // ----------------------------------------------------------------
        // Lookup verileri
        // ----------------------------------------------------------------
        if ($action === 'get_iller') {
            $data = $db->fetchAll("SELECT SehirId, SehirAdi FROM Adres_Sehirler WHERE UlkeId = 1 ORDER BY SehirAdi");
            echo json_encode(['success' => true, 'data' => $data]);
            exit;
        }

        if ($action === 'get_ilceler') {
            $ilId = intval($_POST['il_id'] ?? 0);
            $data = $db->fetchAll("SELECT ilceId, IlceAdi FROM Adres_Ilceler WHERE SehirId = ? ORDER BY IlceAdi", [$ilId]);
            echo json_encode(['success' => true, 'data' => $data]);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari listele
        // ----------------------------------------------------------------
        if ($action === 'cari_listele') {
            $whereConditions = ["1=1"];
            $params          = [];

            $ilId   = $_POST['il_id']   ?? '';
            $ilceId = $_POST['ilce_id'] ?? '';
            $durum  = $_POST['durum']   ?? '';
            $search = $_POST['search']  ?? '';

            if ($ilId) {
                $whereConditions[] = "c.Cariler_Il_id = ?";
                $params[]          = $ilId;
            }
            if ($ilceId) {
                $whereConditions[] = "c.Cariler_Ilce_id = ?";
                $params[]          = $ilceId;
            }
            if ($durum !== '') {
                $whereConditions[] = "c.Durum = ?";
                $params[]          = $durum;
            }
            if ($search) {
                $whereConditions[] = "(c.Cariler_AdSoyad LIKE ? OR c.Cariler_Unvan LIKE ? OR c.Cariler_TCNVKN LIKE ? OR c.Cariler_Eposta LIKE ? OR c.Cariler_Telefon LIKE ?)";
                $params[] = "%$search%";
                $params[] = "%$search%";
                $params[] = "%$search%";
                $params[] = "%$search%";
                $params[] = "%$search%";
            }

            $whereClause = implode(" AND ", $whereConditions);

            $cariler = $db->fetchAll("
                SELECT
                    c.Cariler_id,
                    c.Cariler_Unvan,
                    c.Cariler_AdSoyad,
                    c.Cariler_TCNVKN,
                    c.Cariler_VergiDairesi,
                    c.Cariler_Telefon,
                    c.Cariler_Eposta,
                    c.Cariler_Il_id,
                    s.SehirAdi,
                    c.Cariler_Ilce_id,
                    i.IlceAdi,
                    c.Cariler_Adres,
                    c.Durum,
                    CONVERT(VARCHAR(19), c.OlusturmaTarihi, 120) as OlusturmaTarihi,
                    (SELECT COUNT(*) FROM IsletmeGorusmeleri g WHERE g.IsletmeGorusmeleri_Cari_id = c.Cariler_id) as GorusmeSayisi
                FROM Cariler c
                LEFT JOIN Adres_Sehirler s ON c.Cariler_Il_id = s.SehirId
                LEFT JOIN Adres_Ilceler  i ON c.Cariler_Ilce_id = i.ilceId
                WHERE $whereClause
                ORDER BY c.Cariler_AdSoyad
            ", $params);

            echo json_encode(['success' => true, 'data' => $cariler]);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari ekle
        // ----------------------------------------------------------------
        if ($action === 'cari_ekle') {
            if (!$pagePermissions['can_add']) {
                throw new Exception('Ekleme yetkiniz bulunmamaktadır.');
            }

            $unvan        = trim($_POST['unvan']           ?? '');
            $adSoyad      = trim($_POST['ad_soyad']        ?? '');
            $tcnvkn       = trim($_POST['tcnvkn']          ?? '');
            $vergiDairesi = trim($_POST['vergi_dairesi']   ?? '');
            $telefon      = trim($_POST['telefon']         ?? '');
            $eposta       = trim($_POST['eposta']          ?? '');
            $ilId         = intval($_POST['il_id']         ?? 0);
            $ilceId       = intval($_POST['ilce_id']       ?? 0);
            $adres        = trim($_POST['adres']           ?? '');

            if (empty($unvan))    throw new Exception('Ünvan zorunludur.');
            if (empty($adSoyad))  throw new Exception('Ad Soyad zorunludur.');
            if (empty($tcnvkn))   throw new Exception('TC Kimlik / Vergi Kimlik No zorunludur.');
            if (empty($telefon))  throw new Exception('Telefon zorunludur.');
            if (!$ilId)           throw new Exception('İl zorunludur.');
            if (!$ilceId)         throw new Exception('İlçe zorunludur.');
            if (empty($adres))    throw new Exception('Adres zorunludur.');

            if (!empty($eposta) && !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Geçersiz e-posta adresi.');
            }

            $telefon = normalizeTelefon($telefon);

            $tcnvknKontrol = $db->fetchOne("SELECT Cariler_id FROM Cariler WHERE Cariler_TCNVKN = ?", [$tcnvkn]);
            if ($tcnvknKontrol) {
                throw new Exception('Bu TC Kimlik / Vergi Kimlik No zaten kayıtlı.');
            }

            $id = $db->insert('Cariler', [
                'Cariler_Unvan'         => $unvan,
                'Cariler_AdSoyad'       => $adSoyad,
                'Cariler_TCNVKN'        => $tcnvkn,
                'Cariler_VergiDairesi'  => $vergiDairesi ?: null,
                'Cariler_Telefon'       => $telefon ?: null,
                'Cariler_Eposta'        => $eposta ?: null,
                'Cariler_Il_id'         => $ilId,
                'Cariler_Ilce_id'       => $ilceId,
                'Cariler_Adres'         => $adres,
                'OlusturanKullanici'    => $user['kullanici_id'],
                'OlusturmaTarihi'       => date('Y-m-d H:i:s'),
                'Durum'                 => 1,
            ]);

            echo json_encode(['success' => true, 'message' => 'Cari eklendi.', 'id' => $id]);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari güncelle
        // ----------------------------------------------------------------
        if ($action === 'cari_guncelle') {
            if (!$pagePermissions['can_edit']) {
                throw new Exception('Düzenleme yetkiniz bulunmamaktadır.');
            }

            $id           = intval($_POST['id']            ?? 0);
            $unvan        = trim($_POST['unvan']           ?? '');
            $adSoyad      = trim($_POST['ad_soyad']        ?? '');
            $tcnvkn       = trim($_POST['tcnvkn']          ?? '');
            $vergiDairesi = trim($_POST['vergi_dairesi']   ?? '');
            $telefon      = trim($_POST['telefon']         ?? '');
            $eposta       = trim($_POST['eposta']          ?? '');
            $ilId         = intval($_POST['il_id']         ?? 0);
            $ilceId       = intval($_POST['ilce_id']       ?? 0);
            $adres        = trim($_POST['adres']           ?? '');
            $durum        = intval($_POST['durum']         ?? 1);

            if ($id <= 0)         throw new Exception('Geçersiz kayıt.');
            if (empty($unvan))    throw new Exception('Ünvan zorunludur.');
            if (empty($adSoyad))  throw new Exception('Ad Soyad zorunludur.');
            if (empty($tcnvkn))   throw new Exception('TC Kimlik / Vergi Kimlik No zorunludur.');
            if (empty($telefon))  throw new Exception('Telefon zorunludur.');
            if (!$ilId)           throw new Exception('İl zorunludur.');
            if (!$ilceId)         throw new Exception('İlçe zorunludur.');
            if (empty($adres))    throw new Exception('Adres zorunludur.');

            if (!empty($eposta) && !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Geçersiz e-posta adresi.');
            }

            $telefon = normalizeTelefon($telefon);

            $tcnvknKontrol = $db->fetchOne("SELECT Cariler_id FROM Cariler WHERE Cariler_TCNVKN = ? AND Cariler_id != ?", [$tcnvkn, $id]);
            if ($tcnvknKontrol) {
                throw new Exception('Bu TC Kimlik / Vergi Kimlik No başka bir cariye kayıtlı.');
            }

            $db->update('Cariler', [
                'Cariler_Unvan'         => $unvan,
                'Cariler_AdSoyad'       => $adSoyad,
                'Cariler_TCNVKN'        => $tcnvkn,
                'Cariler_VergiDairesi'  => $vergiDairesi ?: null,
                'Cariler_Telefon'       => $telefon ?: null,
                'Cariler_Eposta'        => $eposta ?: null,
                'Cariler_Il_id'         => $ilId,
                'Cariler_Ilce_id'       => $ilceId,
                'Cariler_Adres'         => $adres,
                'Durum'                 => $durum,
                'GuncelleyenKullanici'  => $user['kullanici_id'],
                'GuncellemeTarihi'      => date('Y-m-d H:i:s'),
            ], ['Cariler_id' => $id]);

            echo json_encode(['success' => true, 'message' => 'Cari güncellendi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari sil
        // ----------------------------------------------------------------
        if ($action === 'cari_sil') {
            if (!$pagePermissions['can_delete']) {
                throw new Exception('Silme yetkiniz bulunmamaktadır.');
            }

            $id = intval($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Geçersiz kayıt.');

            $db->delete('Cariler', ['Cariler_id' => $id]);
            echo json_encode(['success' => true, 'message' => 'Cari silindi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Yetkili listele
        // ----------------------------------------------------------------
        if ($action === 'yetkili_listele') {
            $cariId = intval($_POST['cari_id'] ?? 0);
            if (!$cariId) throw new Exception('Geçersiz cari.');

            $yetkililer = $db->fetchAll("
                SELECT CariYetkililer_id, CariYetkililer_AdSoyad,
                       CariYetkililer_Birim, CariYetkililer_Telefon,
                       CariYetkililer_Eposta, Durum
                FROM CariYetkililer
                WHERE CariYetkililer_Cari_id = ?
                ORDER BY CariYetkililer_AdSoyad
            ", [$cariId]);

            echo json_encode(['success' => true, 'data' => $yetkililer]);
            exit;
        }

        // ----------------------------------------------------------------
        // Yetkili ekle
        // ----------------------------------------------------------------
        if ($action === 'yetkili_ekle') {
            if (!$pagePermissions['can_add']) throw new Exception('Ekleme yetkiniz bulunmamaktadır.');

            $cariId  = intval($_POST['cari_id']  ?? 0);
            $adSoyad = trim($_POST['ad_soyad']   ?? '');
            $birim   = trim($_POST['birim']       ?? '');
            $telefon = trim($_POST['telefon']     ?? '');
            $eposta  = trim($_POST['eposta']      ?? '');

            if (!$cariId)        throw new Exception('Geçersiz cari.');
            if (empty($adSoyad)) throw new Exception('Ad Soyad zorunludur.');
            if (empty($birim))   throw new Exception('Birim zorunludur.');
            if (!empty($eposta) && !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Geçersiz e-posta adresi.');
            }
            if (!empty($telefon)) $telefon = normalizeTelefon($telefon);

            $db->insert('CariYetkililer', [
                'CariYetkililer_Cari_id'  => $cariId,
                'CariYetkililer_AdSoyad'  => $adSoyad,
                'CariYetkililer_Birim'    => $birim,
                'CariYetkililer_Telefon'  => $telefon ?: null,
                'CariYetkililer_Eposta'   => $eposta  ?: null,
                'OlusturanKullanici'      => $user['kullanici_id'],
                'OlusturmaTarihi'         => date('Y-m-d H:i:s'),
                'Durum'                   => 1,
            ]);

            echo json_encode(['success' => true, 'message' => 'Yetkili eklendi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Yetkili güncelle
        // ----------------------------------------------------------------
        if ($action === 'yetkili_guncelle') {
            if (!$pagePermissions['can_edit']) throw new Exception('Düzenleme yetkiniz bulunmamaktadır.');

            $id      = intval($_POST['id']       ?? 0);
            $adSoyad = trim($_POST['ad_soyad']   ?? '');
            $birim   = trim($_POST['birim']       ?? '');
            $telefon = trim($_POST['telefon']     ?? '');
            $eposta  = trim($_POST['eposta']      ?? '');

            if ($id <= 0)        throw new Exception('Geçersiz kayıt.');
            if (empty($adSoyad)) throw new Exception('Ad Soyad zorunludur.');
            if (empty($birim))   throw new Exception('Birim zorunludur.');
            if (!empty($eposta) && !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Geçersiz e-posta adresi.');
            }
            if (!empty($telefon)) $telefon = normalizeTelefon($telefon);

            $db->update('CariYetkililer', [
                'CariYetkililer_AdSoyad'  => $adSoyad,
                'CariYetkililer_Birim'    => $birim,
                'CariYetkililer_Telefon'  => $telefon ?: null,
                'CariYetkililer_Eposta'   => $eposta  ?: null,
                'GuncelleyenKullanici'    => $user['kullanici_id'],
                'GuncellemeTarihi'        => date('Y-m-d H:i:s'),
            ], ['CariYetkililer_id' => $id]);

            echo json_encode(['success' => true, 'message' => 'Yetkili güncellendi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Yetkili sil
        // ----------------------------------------------------------------
        if ($action === 'yetkili_sil') {
            if (!$pagePermissions['can_delete']) throw new Exception('Silme yetkiniz bulunmamaktadır.');

            $id = intval($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Geçersiz kayıt.');

            $db->delete('CariYetkililer', ['CariYetkililer_id' => $id]);
            echo json_encode(['success' => true, 'message' => 'Yetkili silindi.']);
            exit;
        }

        throw new Exception('Geçersiz işlem.');

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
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
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
<div class="app-wrapper">
    <?php include __DIR__ . '/../includes/header.php'; ?>
    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="app-main">
        <!-- Sayfa Başlığı -->
        <div class="app-content-header">
            <div class="container-fluid">
                <div class="row">
                    <div class="col-sm-6">
                        <h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3>
                    </div>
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

                <!-- InfoBoxes -->
                <div class="row mb-3">
                    <div class="col-12 col-sm-6 col-md-3">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-primary shadow-sm"><i class="bi bi-people"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Cari</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-md-3">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-success shadow-sm"><i class="bi bi-check-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-md-3">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-danger shadow-sm"><i class="bi bi-x-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-md-3">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-info shadow-sm"><i class="bi bi-clock-history"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Son Kayıt</span>
                                <span class="info-box-number" id="stat-son" style="font-size:0.85rem">-</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filtre -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools">
                            <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterCard">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterCard">
                        <form id="filterForm">
                            <div class="row g-3">
                                <div class="col-md-2">
                                    <label class="form-label">İl</label>
                                    <select class="form-select" name="il_id" id="filter_il_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">İlçe</label>
                                    <select class="form-select" name="ilce_id" id="filter_ilce_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" name="durum" id="filter_durum">
                                        <option value="">Tümü</option>
                                        <option value="1">Aktif</option>
                                        <option value="0">Pasif</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" name="search" id="filter_search" placeholder="Ad soyad, ünvan, TC/VKN, e-posta, telefon...">
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-search"></i> Filtrele
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="btnFilterTemizle">
                                        <i class="bi bi-x-circle"></i> Temizle
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Tablo -->
                <div class="card card-primary card-outline">
                    <div class="card-header">
                        <h3 class="card-title">Cariler</h3>
                        <div class="card-tools">
                            <?php if ($pagePermissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" id="btnYeniCari">
                                <i class="bi bi-plus-circle"></i> Yeni Cari
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="cariTable" class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Ünvan</th>
                                    <th>Ad Soyad</th>
                                    <th>TC / VKN</th>
                                    <th>Telefon</th>
                                    <th>E-posta</th>
                                    <th>İl / İlçe</th>
                                    <th>Durum</th>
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

<!-- ================================================================
     MODAL: Cari Ekle / Düzenle
================================================================ -->
<div class="modal fade" id="cariModal" tabindex="-1" aria-labelledby="cariModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="cariModalLabel">Yeni Cari</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="cariForm" novalidate>
                <input type="hidden" id="cari_id" name="id">
                <div class="modal-body">
                    <div class="row g-3">

                        <!-- Ünvan -->
                        <div class="col-md-4">
                            <label class="form-label">Ünvan <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="unvan" id="cari_unvan" maxlength="200" required>
                        </div>

                        <!-- Ad Soyad -->
                        <div class="col-md-8">
                            <label class="form-label">Ad Soyad <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="ad_soyad" id="cari_ad_soyad" maxlength="200" required>
                        </div>

                        <!-- TC / VKN -->
                        <div class="col-md-4">
                            <label class="form-label">TC Kimlik / Vergi Kimlik No <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="tcnvkn" id="cari_tcnvkn" maxlength="11" required>
                        </div>

                        <!-- Vergi Dairesi -->
                        <div class="col-md-4">
                            <label class="form-label">Vergi Dairesi</label>
                            <input type="text" class="form-control" name="vergi_dairesi" id="cari_vergi_dairesi" maxlength="200">
                        </div>

                        <!-- Telefon -->
                        <div class="col-md-4">
                            <label class="form-label">Telefon <span class="text-danger">*</span> <small class="text-muted">(905XXXXXXXXX)</small></label>
                            <input type="text" class="form-control" name="telefon" id="cari_telefon" maxlength="15" placeholder="905550000000" required>
                        </div>

                        <!-- E-posta -->
                        <div class="col-md-6">
                            <label class="form-label">E-posta</label>
                            <input type="email" class="form-control" name="eposta" id="cari_eposta" maxlength="200">
                        </div>

                        <!-- İl -->
                        <div class="col-md-3">
                            <label class="form-label">İl <span class="text-danger">*</span></label>
                            <select class="form-select" name="il_id" id="cari_il_id" required>
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>

                        <!-- İlçe -->
                        <div class="col-md-3">
                            <label class="form-label">İlçe <span class="text-danger">*</span></label>
                            <select class="form-select" name="ilce_id" id="cari_ilce_id" required>
                                <option value="">Önce il seçin</option>
                            </select>
                        </div>

                        <!-- Adres -->
                        <div class="col-12">
                            <label class="form-label">Adres <span class="text-danger">*</span></label>
                            <textarea class="form-control" name="adres" id="cari_adres" rows="3" maxlength="500" required></textarea>
                        </div>

                        <!-- Durum (sadece düzenlemede) -->
                        <div class="col-md-3" id="durumField" style="display:none">
                            <label class="form-label">Durum</label>
                            <select class="form-select" name="durum" id="cari_durum">
                                <option value="1">Aktif</option>
                                <option value="0">Pasif</option>
                            </select>
                        </div>

                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-primary" id="btnCariKaydet">
                        <i class="bi bi-save"></i> Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ================================================================
     MODAL: Cari Yetkililer
================================================================ -->
<div class="modal fade" id="yetkiliModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="yetkiliModalLabel">Yetkililer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">

                <!-- Liste Paneli -->
                <div id="yetkiliListePanel">
                    <div class="d-flex justify-content-end mb-2">
                        <?php if ($pagePermissions['can_add']): ?>
                        <button type="button" class="btn btn-primary btn-sm" id="btnYeniYetkili">
                            <i class="bi bi-plus-circle"></i> Yeni Yetkili
                        </button>
                        <?php endif; ?>
                    </div>
                    <table class="table table-bordered table-striped table-sm" id="yetkiliListeTable">
                        <thead>
                            <tr>
                                <th>Ad Soyad</th>
                                <th>Birim</th>
                                <th>Telefon</th>
                                <th>E-posta</th>
                                <th style="width:90px">İşlemler</th>
                            </tr>
                        </thead>
                        <tbody id="yetkiliListeBody">
                            <tr><td colspan="5" class="text-center text-muted">Yükleniyor...</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Form Paneli -->
                <div id="yetkiliFormPanel" style="display:none">
                    <form id="yetkiliForm" novalidate>
                        <input type="hidden" id="yetkili_id"      name="id">
                        <input type="hidden" id="yetkili_cari_id" name="cari_id">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Ad Soyad <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="ad_soyad" id="yetkili_ad_soyad" maxlength="200" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Birim <span class="text-danger">*</span></label>
                                <select class="form-select" name="birim" id="yetkili_birim" required>
                                    <option value="">Seçiniz...</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Telefon <small class="text-muted">(905XXXXXXXXX)</small></label>
                                <input type="text" class="form-control" name="telefon" id="yetkili_telefon" maxlength="15" placeholder="905550000000">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">E-posta</label>
                                <input type="email" class="form-control" name="eposta" id="yetkili_eposta" maxlength="200">
                            </div>
                        </div>
                    </form>
                </div>

            </div>
            <div class="modal-footer" id="yetkiliFooter">
                <!-- Liste footer -->
                <div id="yetkiliListeFooter">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
                </div>
                <!-- Form footer -->
                <div id="yetkiliFormFooter" style="display:none">
                    <button type="button" class="btn btn-secondary me-1" id="btnYetkiliGeri">
                        <i class="bi bi-arrow-left"></i> Geri
                    </button>
                    <button type="button" class="btn btn-primary" id="btnYetkiliKaydet">
                        <i class="bi bi-save"></i> Kaydet
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
<script src="/Admin/assets/js/custom.js"></script>

<script>
const PAGE_URL    = '/Admin/pages/cari-yonetimi.php';
const FILTER_KEY  = 'cari_yonetimi_filters';
const permissions = <?= json_encode($pagePermissions) ?>;

const BIRIMLER = ['Müdür', 'Muhasebe', 'Satın Alma', 'Teknik', 'İdari', 'Finans', 'Diğer'];

let table;
let currentFilters = {};
let cariModal;
let yetkiliModal;
let aktifCariId = null;

function post(data) {
    return $.post(PAGE_URL, data);
}

// Telefon numarasını 905XXXXXXXXX formatına normalize eder
function normalizeTelefon(tel) {
    tel = tel.replace(/\D/g, '');
    if (tel.startsWith('00')) tel = tel.slice(2);
    if (tel.startsWith('90') && tel.length === 12) return tel;
    if (tel.startsWith('0'))  tel = '9' + tel;
    if (tel.startsWith('5'))  tel = '90' + tel;
    return tel;
}

// ----------------------------------------------------------------
// Stats
// ----------------------------------------------------------------
function loadStats() {
    post({ action: 'stats' }).done(res => {
        if (!res.success) return;
        $('#stat-toplam').text(res.data.toplam);
        $('#stat-aktif').text(res.data.aktif);
        $('#stat-pasif').text(res.data.pasif);
        $('#stat-son').text(res.data.son_kayit);
    });
}

// ----------------------------------------------------------------
// Select2
// ----------------------------------------------------------------
function initSelect2Outside(selector) {
    $(selector).select2({
        theme: 'bootstrap-5', width: '100%', allowClear: true,
        language: { noResults: () => 'Sonuç bulunamadı', searching: () => 'Aranıyor...' }
    });
}
function initSelect2Modal(selector, parent) {
    $(selector).select2({
        theme: 'bootstrap-5', width: '100%', allowClear: true,
        dropdownParent: $(parent),
        language: { noResults: () => 'Sonuç bulunamadı', searching: () => 'Aranıyor...' }
    });
}

// ----------------------------------------------------------------
// İl / İlçe dropdown
// ----------------------------------------------------------------
function loadIller(targetId, callback) {
    post({ action: 'get_iller' }).done(res => {
        if (!res.success) return;
        const $sel = $(targetId);
        $sel.find('option:not(:first)').remove();
        res.data.forEach(s => $sel.append(`<option value="${s.SehirId}">${s.SehirAdi}</option>`));
        if (callback) callback();
    });
}

function loadIlceler(targetId, ilId, selectedId) {
    const $sel = $(targetId);
    $sel.find('option').remove();
    $sel.append('<option value="">Seçiniz...</option>');

    if (!ilId) {
        $sel.append('<option value="" disabled>Önce il seçin</option>');
        $sel.trigger('change.select2');
        return;
    }

    post({ action: 'get_ilceler', il_id: ilId }).done(res => {
        if (!res.success) return;
        res.data.forEach(i => $sel.append(`<option value="${i.ilceId}">${i.IlceAdi}</option>`));
        if (selectedId) $sel.val(selectedId);
        $sel.trigger('change.select2');
    });
}

// ----------------------------------------------------------------
// DataTable
// ----------------------------------------------------------------
function initDataTable() {
    table = $('#cariTable').DataTable({
        processing: true,
        scrollX:    true,
        autoWidth:  false,
        language:   { url: '//cdn.datatables.net/plug-ins/1.13.7/i18n/tr.json' },
        ajax: {
            url:     PAGE_URL,
            type:    'POST',
            data:    () => ({ action: 'cari_listele', ...currentFilters }),
            dataSrc: json => json.success ? json.data : [],
            error:   xhr => console.error('AJAX:', xhr.responseText)
        },
        columns: [
            { data: 'Cariler_id' },
            { data: 'Cariler_Unvan',   defaultContent: '-' },
            { data: 'Cariler_AdSoyad', render: v => `<strong>${v || '-'}</strong>` },
            { data: 'Cariler_TCNVKN',  defaultContent: '-' },
            { data: 'Cariler_Telefon', defaultContent: '<span class="text-muted">-</span>' },
            { data: 'Cariler_Eposta',  defaultContent: '<span class="text-muted">-</span>' },
            { data: null, render: d => `${d.SehirAdi || '-'} / ${d.IlceAdi || '-'}` },
            {
                data: 'Durum',
                render: v => v == 1
                    ? '<span class="badge bg-success">Aktif</span>'
                    : '<span class="badge bg-danger">Pasif</span>'
            },
            {
                data: null, orderable: false,
                render: d => {
                    const adSoyad = (d.Cariler_AdSoyad || '').replace(/'/g, "\\'");
                    let btns = '';
                    if (d.GorusmeSayisi > 0) {
                        btns += `<a href="/Admin/pages/isletme-gorusmeleri.php?cari_id=${d.Cariler_id}" class="btn btn-sm btn-success me-1" title="${d.GorusmeSayisi} görüşme">
                                    <i class="bi bi-chat-dots"></i> <span class="badge bg-white text-success">${d.GorusmeSayisi}</span></a>`;
                    }
                    btns += `<button class="btn btn-sm btn-info text-white me-1" onclick="yetkiliListeAc(${d.Cariler_id}, '${adSoyad}')" title="Yetkililer">
                                    <i class="bi bi-people"></i></button>`;
                    if (permissions.can_edit) {
                        btns += `<button class="btn btn-sm btn-warning me-1" onclick="cariDuzenle(${d.Cariler_id})" title="Düzenle">
                                    <i class="bi bi-pencil"></i></button>`;
                    }
                    if (permissions.can_delete) {
                        btns += `<button class="btn btn-sm btn-danger" onclick="cariSil(${d.Cariler_id}, '${adSoyad}')">
                                    <i class="bi bi-trash"></i></button>`;
                    }
                    return btns;
                }
            }
        ],
        order: [[2, 'asc']]
    });
}

// ----------------------------------------------------------------
// Cari Sil
// ----------------------------------------------------------------
function cariSil(id, adSoyad) {
    confirmAction(
        `"${adSoyad}" carisini silmek istediğinize emin misiniz?`,
        'Bu işlem geri alınamaz!',
        () => {
            fetch(PAGE_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=cari_sil&id=${id}`
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) { showSuccess('Silindi!', data.message); table.ajax.reload(); loadStats(); }
                else showError('Hata!', data.message);
            })
            .catch(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'));
        }
    );
}

// ----------------------------------------------------------------
// Cari Düzenle
// ----------------------------------------------------------------
function cariDuzenle(id) {
    const row = table.rows().data().toArray().find(r => r.Cariler_id == id);
    if (!row) return;

    $('#cariModalLabel').text('Cari Düzenle');
    $('#cari_id').val(row.Cariler_id);
    $('#cari_unvan').val(row.Cariler_Unvan || '');
    $('#cari_ad_soyad').val(row.Cariler_AdSoyad || '');
    $('#cari_tcnvkn').val(row.Cariler_TCNVKN || '');
    $('#cari_vergi_dairesi').val(row.Cariler_VergiDairesi || '');
    $('#cari_telefon').val(row.Cariler_Telefon || '');
    $('#cari_eposta').val(row.Cariler_Eposta || '');
    $('#cari_adres').val(row.Cariler_Adres || '');
    $('#cari_durum').val(row.Durum);
    $('#durumField').show();

    $('#cari_il_id').val(row.Cariler_Il_id).trigger('change.select2');
    loadIlceler('#cari_ilce_id', row.Cariler_Il_id, row.Cariler_Ilce_id);

    cariModal.show();
}

// ----------------------------------------------------------------
// Form Kaydet
// ----------------------------------------------------------------
function cariFormKaydet(e) {
    e.preventDefault();
    const id     = $('#cari_id').val();
    const action = id ? 'cari_guncelle' : 'cari_ekle';
    const data   = $('#cariForm').serialize() + '&action=' + action;

    $('#btnCariKaydet').prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> Kaydediliyor...');

    post(data).done(res => {
        if (res.success) { showToast(res.message, 'success'); cariModal.hide(); table.ajax.reload(); loadStats(); }
        else showError('Hata!', res.message);
    }).fail(() => {
        showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.');
    }).always(() => {
        $('#btnCariKaydet').prop('disabled', false).html('<i class="bi bi-save"></i> Kaydet');
    });
}

// ----------------------------------------------------------------
// Filtre localStorage
// ----------------------------------------------------------------
function saveFilters() { localStorage.setItem(FILTER_KEY, JSON.stringify(currentFilters)); }
function loadFiltersFromStorage() {
    try { return JSON.parse(localStorage.getItem(FILTER_KEY) || '{}'); } catch(e) { return {}; }
}
function applyFiltersToForm(f) {
    if (f.il_id)   $('#filter_il_id').val(f.il_id);
    if (f.ilce_id) $('#filter_ilce_id').val(f.ilce_id);
    if (f.durum)   $('#filter_durum').val(f.durum);
    if (f.search)  $('#filter_search').val(f.search);
    setTimeout(() => $('#filter_il_id, #filter_ilce_id, #filter_durum').trigger('change.select2'), 100);
}

// ================================================================
// YETKİLİ YÖNETİMİ
// ================================================================

function yetkiliPanelGoster(panel) {
    const liste = panel === 'liste';
    $('#yetkiliListePanel').toggle(liste);
    $('#yetkiliFormPanel').toggle(!liste);
    $('#yetkiliListeFooter').toggle(liste);
    $('#yetkiliFormFooter').toggle(!liste);
}

function yetkiliListeAc(cariId, cariAdi) {
    aktifCariId = cariId;
    $('#yetkiliModalLabel').text(`Yetkililer — ${cariAdi}`);
    yetkiliPanelGoster('liste');
    yetkiliModal.show();
    yetkiliListeYukle();
}

function yetkiliListeYukle() {
    $('#yetkiliListeBody').html('<tr><td colspan="5" class="text-center text-muted">Yükleniyor...</td></tr>');
    post({ action: 'yetkili_listele', cari_id: aktifCariId }).done(res => {
        if (!res.success) { showError('Hata!', res.message); return; }
        if (!res.data.length) {
            $('#yetkiliListeBody').html('<tr><td colspan="5" class="text-center text-muted">Kayıt bulunamadı</td></tr>');
            return;
        }
        const html = res.data.map(y => `
            <tr>
                <td><strong>${y.CariYetkililer_AdSoyad || ''}</strong></td>
                <td>${y.CariYetkililer_Birim || ''}</td>
                <td>${y.CariYetkililer_Telefon || '<span class="text-muted">-</span>'}</td>
                <td>${y.CariYetkililer_Eposta  || '<span class="text-muted">-</span>'}</td>
                <td>
                    ${permissions.can_edit   ? `<button class="btn btn-sm btn-warning me-1" onclick="yetkiliDuzenle(${y.CariYetkililer_id})"><i class="bi bi-pencil"></i></button>` : ''}
                    ${permissions.can_delete ? `<button class="btn btn-sm btn-danger"       onclick="yetkiliSil(${y.CariYetkililer_id}, '${(y.CariYetkililer_AdSoyad||'').replace(/'/g,"\\'")}')"><i class="bi bi-trash"></i></button>` : ''}
                </td>
            </tr>`).join('');
        $('#yetkiliListeBody').html(html);
    });
}

function yetkiliFormAc(id) {
    $('#yetkiliForm')[0].reset();
    $('#yetkili_id').val(id || '');
    $('#yetkili_cari_id').val(aktifCariId);
    $('#yetkili_birim').val('').trigger('change.select2');
    yetkiliPanelGoster('form');
}

function yetkiliDuzenle(id) {
    const $row = $(`#yetkiliListeBody tr`).filter((_, tr) => $(tr).find('button[onclick*="yetkiliDuzenle(' + id + ')"]').length);
    yetkiliFormAc(id);

    post({ action: 'yetkili_listele', cari_id: aktifCariId }).done(res => {
        if (!res.success) return;
        const y = res.data.find(r => r.CariYetkililer_id == id);
        if (!y) return;
        $('#yetkili_ad_soyad').val(y.CariYetkililer_AdSoyad || '');
        $('#yetkili_birim').val(y.CariYetkililer_Birim || '').trigger('change.select2');
        $('#yetkili_telefon').val(y.CariYetkililer_Telefon || '');
        $('#yetkili_eposta').val(y.CariYetkililer_Eposta || '');
    });
}

function yetkiliSil(id, adSoyad) {
    confirmAction(
        `"${adSoyad}" yetkilisini silmek istediğinize emin misiniz?`,
        'Bu işlem geri alınamaz!',
        () => {
            fetch(PAGE_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=yetkili_sil&id=${id}`
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) { showToast(data.message, 'success'); yetkiliListeYukle(); }
                else showError('Hata!', data.message);
            })
            .catch(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'));
        }
    );
}

// ----------------------------------------------------------------
// DOM Hazır
// ----------------------------------------------------------------
$(document).ready(() => {
    cariModal    = new bootstrap.Modal(document.getElementById('cariModal'));
    yetkiliModal = new bootstrap.Modal(document.getElementById('yetkiliModal'));
    currentFilters = loadFiltersFromStorage();

    loadStats();
    initDataTable();

    loadIller('#filter_il_id', () => {
        applyFiltersToForm(currentFilters);
        if (Object.keys(currentFilters).length > 0) $('#filterCard').addClass('show');
    });
    loadIller('#cari_il_id');

    // Filtre: il → ilçe
    $('#filter_il_id').on('change', function() { loadIlceler('#filter_ilce_id', $(this).val(), null); });

    // Modal: il → ilçe
    $('#cari_il_id').on('change', function() { loadIlceler('#cari_ilce_id', $(this).val(), null); });

    // Select2 filtre
    setTimeout(() => {
        initSelect2Outside('#filter_il_id');
        initSelect2Outside('#filter_ilce_id');
        initSelect2Outside('#filter_durum');
    }, 200);

    // Select2 modal
    $('#cariModal').on('shown.bs.modal', () => {
        initSelect2Modal('#cari_il_id',   '#cariModal');
        initSelect2Modal('#cari_ilce_id', '#cariModal');
        initSelect2Modal('#cari_durum',   '#cariModal');
    });

    // Yeni Cari
    $('#btnYeniCari').on('click', () => {
        $('#cariModalLabel').text('Yeni Cari');
        $('#cariForm')[0].reset();
        $('#cari_id').val('');
        $('#cari_il_id, #cari_ilce_id').val('').trigger('change.select2');
        $('#durumField').hide();
        cariModal.show();
    });

    // Birim select'ini hardcoded listeden doldur
    BIRIMLER.forEach(b => $('#yetkili_birim').append(`<option value="${b}">${b}</option>`));

    // Select2 — yetkili birim (modal içi)
    $('#yetkiliModal').on('shown.bs.modal', () => {
        if (!$('#yetkili_birim').hasClass('select2-hidden-accessible')) {
            initSelect2Modal('#yetkili_birim', '#yetkiliModal');
        }
    });

    // Yeni Yetkili butonu
    $('#btnYeniYetkili').on('click', () => yetkiliFormAc(null));

    // Geri butonu
    $('#btnYetkiliGeri').on('click', () => { yetkiliPanelGoster('liste'); yetkiliListeYukle(); });

    // Yetkili Kaydet
    $('#btnYetkiliKaydet').on('click', () => {
        const id      = $('#yetkili_id').val();
        const adSoyad = $('#yetkili_ad_soyad').val().trim();
        const birim   = $('#yetkili_birim').val();

        if (!adSoyad) { showError('Uyarı', 'Ad Soyad zorunludur.'); return; }
        if (!birim)   { showError('Uyarı', 'Birim zorunludur.'); return; }

        const action = id ? 'yetkili_guncelle' : 'yetkili_ekle';
        const data   = $('#yetkiliForm').serialize() + '&action=' + action;

        $('#btnYetkiliKaydet').prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> Kaydediliyor...');

        post(data).done(res => {
            if (res.success) {
                showToast(res.message, 'success');
                yetkiliPanelGoster('liste');
                yetkiliListeYukle();
            } else {
                showError('Hata!', res.message);
            }
        }).fail(() => {
            showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.');
        }).always(() => {
            $('#btnYetkiliKaydet').prop('disabled', false).html('<i class="bi bi-save"></i> Kaydet');
        });
    });

    // Yetkili telefon normalize
    $('#yetkili_telefon').on('blur', function() {
        const val = $(this).val().trim();
        if (val) $(this).val(normalizeTelefon(val));
    });

    // Telefon alanı blur'da otomatik normalize et
    $('#cari_telefon').on('blur', function() {
        const val = $(this).val().trim();
        if (val) $(this).val(normalizeTelefon(val));
    });

    $('#cariForm').on('submit', cariFormKaydet);

    // Filtre submit
    $('#filterForm').on('submit', e => {
        e.preventDefault();
        currentFilters = {
            il_id:   $('#filter_il_id').val(),
            ilce_id: $('#filter_ilce_id').val(),
            durum:   $('#filter_durum').val(),
            search:  $('#filter_search').val(),
        };
        Object.keys(currentFilters).forEach(k => { if (!currentFilters[k]) delete currentFilters[k]; });
        saveFilters();
        table.ajax.reload();
        showToast('Filtre uygulandı', 'info');
    });

    // Filtre temizle
    $('#btnFilterTemizle').on('click', () => {
        $('#filterForm')[0].reset();
        $('#filter_il_id, #filter_ilce_id, #filter_durum').val('').trigger('change.select2');
        currentFilters = {};
        localStorage.removeItem(FILTER_KEY);
        table.ajax.reload();
        showToast('Filtreler temizlendi', 'info');
    });

    // Sidebar resize
    const observer = new MutationObserver(() => {
        setTimeout(() => { if (table) { $(window).trigger('resize'); table.columns.adjust().draw(); } }, 350);
    });
    const bodyEl = document.querySelector('body');
    if (bodyEl) observer.observe(bodyEl, { attributes: true });
    $('[data-lte-toggle="sidebar"]').on('click', () => {
        setTimeout(() => { if (table) { $(window).trigger('resize'); table.columns.adjust().draw(); } }, 350);
    });
});
</script>
</body>
</html>
