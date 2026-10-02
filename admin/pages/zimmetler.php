<?php
/**
 * Admin Panel - Zimmet Yönetimi
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Zimmet Yönetimi';
$pageDescription = $pageinfo['sayfalar_aciklama']  ?? '';
$menuAdi         = $pageinfo['menu_adi']            ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);
if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Portal';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

            case 'stats':
                echo json_encode(['success' => true, 'data' => [
                    'toplam'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM Zimmetler")['cnt'] ?? 0,
                    'aktif'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM Zimmetler WHERE Durum = 1")['cnt'] ?? 0,
                    'iade'    => $db->fetchOne("SELECT COUNT(*) as cnt FROM Zimmetler WHERE Durum = 0 AND Zimmetler_iade_tarihi IS NOT NULL")['cnt'] ?? 0,
                    'bu_ay'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM Zimmetler WHERE MONTH(OlusturmaTarihi) = MONTH(GETDATE()) AND YEAR(OlusturmaTarihi) = YEAR(GETDATE())")['cnt'] ?? 0,
                ]]);
                break;

            case 'demirbaslar':
                // Zimmetlenebilir (aktif ve şu an zimmetli olmayan) demirbaşlar
                $liste = $db->fetchAll("
                    SELECT
                        d.DemirbasLar_id as id,
                        t.DemirbasTipleri_adi + ' - ' + d.DemirbasLar_adi as adi,
                        d.DemirbasLar_kimlik_degeri as kimlik_degeri,
                        t.DemirbasTipleri_kimlik_adi as kimlik_adi
                    FROM DemirbasLar d
                    LEFT JOIN DemirbasTipleri t ON d.DemirbasLar_tip_id = t.DemirbasTipleri_id
                    WHERE d.Durum = 1
                    AND NOT EXISTS (SELECT 1 FROM Zimmetler z WHERE z.Zimmetler_demirbas_id = d.DemirbasLar_id AND z.Durum = 1)
                    ORDER BY t.DemirbasTipleri_adi, d.DemirbasLar_adi
                ");
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'kullanicilar':
                $liste = $db->fetchAll("
                    SELECT kullanici_id as id, kullanici_ad + ' ' + kullanici_soyad as adi
                    FROM kullanicilar
                    WHERE kullanici_durum = 1
                    ORDER BY kullanici_ad, kullanici_soyad
                ");
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'list':
                $search     = trim($_POST['search']      ?? '');
                $kullaniciId = (int)($_POST['kullanici_id'] ?? 0);
                $demirbasId  = (int)($_POST['demirbas_id']  ?? 0);
                $durum       = $_POST['durum']             ?? '';

                $where  = ["1=1"];
                $params = [];

                if ($search) {
                    $where[]  = "(d.DemirbasLar_adi LIKE ? OR k.kullanici_ad LIKE ? OR k.kullanici_soyad LIKE ? OR d.DemirbasLar_kimlik_degeri LIKE ?)";
                    $params   = array_merge($params, ["%$search%", "%$search%", "%$search%", "%$search%"]);
                }
                if ($kullaniciId > 0) {
                    $where[]  = "z.Zimmetler_kullanici_id = ?";
                    $params[] = $kullaniciId;
                }
                if ($demirbasId > 0) {
                    $where[]  = "z.Zimmetler_demirbas_id = ?";
                    $params[] = $demirbasId;
                }
                if ($durum !== '') {
                    $where[]  = "z.Durum = ?";
                    $params[] = $durum;
                }

                $list = $db->fetchAll("
                    SELECT
                        z.Zimmetler_id,
                        z.Zimmetler_demirbas_id,
                        z.Zimmetler_kullanici_id,
                        z.Durum,
                        CONVERT(VARCHAR(10), z.Zimmetler_teslim_tarihi, 120) as teslim_tarihi,
                        CONVERT(VARCHAR(10), z.Zimmetler_iade_tarihi,   120) as iade_tarihi,
                        CONVERT(VARCHAR(19), z.OlusturmaTarihi,         120) as OlusturmaTarihi,
                        z.Zimmetler_aciklama,
                        d.DemirbasLar_adi          as demirbas_adi,
                        d.DemirbasLar_kimlik_degeri as kimlik_degeri,
                        t.DemirbasTipleri_adi       as tip_adi,
                        t.DemirbasTipleri_ikon      as tip_ikon,
                        t.DemirbasTipleri_kimlik_adi as kimlik_adi,
                        k.kullanici_ad + ' ' + k.kullanici_soyad as kullanici_adi
                    FROM Zimmetler z
                    LEFT JOIN DemirbasLar d       ON z.Zimmetler_demirbas_id  = d.DemirbasLar_id
                    LEFT JOIN DemirbasTipleri t   ON d.DemirbasLar_tip_id     = t.DemirbasTipleri_id
                    LEFT JOIN kullanicilar k      ON z.Zimmetler_kullanici_id = k.kullanici_id
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY z.OlusturmaTarihi DESC
                ", $params);

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $id  = (int)($_POST['zimmet_id'] ?? 0);
                $row = $db->fetchOne("SELECT * FROM Zimmetler WHERE Zimmetler_id = ?", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            case 'save':
                $id = (int)($_POST['zimmet_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $demirbasId  = (int)($_POST['Zimmetler_demirbas_id']  ?? 0);
                $kullaniciId = (int)($_POST['Zimmetler_kullanici_id'] ?? 0);
                $teslimTar   = $_POST['Zimmetler_teslim_tarihi']      ?? '';
                $iadeTar     = $_POST['Zimmetler_iade_tarihi']        ?? '';
                $aciklama    = trim($_POST['Zimmetler_aciklama']      ?? '');
                $durum       = isset($_POST['Durum']) ? 1 : 0;

                if (!$demirbasId || !$kullaniciId) {
                    echo json_encode(['success' => false, 'message' => 'Demirbaş ve personel seçimi zorunludur!']); break;
                }

                // Yeni zimmet eklerken çakışma kontrolü
                if ($id == 0) {
                    $mevcutZimmet = $db->fetchOne(
                        "SELECT Zimmetler_id FROM Zimmetler WHERE Zimmetler_demirbas_id = ? AND Durum = 1",
                        [$demirbasId]
                    );
                    if ($mevcutZimmet) {
                        echo json_encode(['success' => false, 'message' => 'Bu demirbaş zaten zimmetli!']); break;
                    }
                }

                $data = [
                    'Zimmetler_demirbas_id'  => $demirbasId,
                    'Zimmetler_kullanici_id' => $kullaniciId,
                    'Zimmetler_teslim_tarihi'=> $teslimTar ?: null,
                    'Zimmetler_iade_tarihi'  => $iadeTar   ?: null,
                    'Zimmetler_aciklama'     => $aciklama  ?: null,
                    'Durum'                  => $durum,
                    'GuncellemeTarihi'       => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'   => $user['kullanici_id'],
                ];

                if ($id > 0) {
                    $result = $db->update('Zimmetler', $data, ['Zimmetler_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Zimmet güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']    = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('Zimmetler', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Zimmet oluşturuldu' : 'Ekleme hatası']);
                }
                break;

            case 'iade':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                $id      = (int)($_POST['zimmet_id']            ?? 0);
                $iadeTar = $_POST['Zimmetler_iade_tarihi']      ?? date('Y-m-d');
                $result  = $db->update('Zimmetler', [
                    'Durum'                  => 0,
                    'Zimmetler_iade_tarihi'  => $iadeTar,
                    'GuncellemeTarihi'       => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'   => $user['kullanici_id'],
                ], ['Zimmetler_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'İade işlemi tamamlandı' : 'Güncelleme hatası']);
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }
                $id     = (int)($_POST['zimmet_id'] ?? 0);
                $result = $db->delete('Zimmetler', ['Zimmetler_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Zimmet silindi' : 'Silme hatası']);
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
        .status-badge    { padding: 0.25rem 0.5rem; border-radius: 0.25rem; font-size: 0.875rem; }
        .status-active   { background-color: #fff3cd; color: #856404; }
        .status-inactive { background-color: #d4edda; color: #155724; }
        .tip-icon        { font-size: 1.1rem; margin-right: 0.3rem; }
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
                    <div class="col-md-3">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-clipboard-check"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Zimmet</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-warning">
                            <span class="info-box-icon"><i class="bi bi-person-check"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif Zimmetler</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-arrow-return-left"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">İade Edilenler</span>
                                <span class="info-box-number" id="stat-iade">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-info">
                            <span class="info-box-icon"><i class="bi bi-calendar-month"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bu Ay</span>
                                <span class="info-box-number" id="stat-buay">0</span>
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
                                <div class="col-md-4">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" id="filter_search" name="search" placeholder="Demirbaş adı, personel adı...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Personel</label>
                                    <select class="form-select" id="filter_kullanici" name="kullanici_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="filter_durum" name="durum">
                                        <option value="">Tümü</option>
                                        <option value="1">Aktif</option>
                                        <option value="0">İade Edildi</option>
                                    </select>
                                </div>
                                <div class="col-md-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-search"></i> Filtrele
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="clearFilters">
                                        <i class="bi bi-x-circle"></i> Temizle
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Liste -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-clipboard-check me-1"></i> Zimmet Listesi</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" id="btnYeniZimmet">
                                <i class="bi bi-plus-circle"></i> Yeni Zimmet Oluştur
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="zimmetTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Demirbaş</th>
                                    <th>Kimlik Değeri</th>
                                    <th>Personel</th>
                                    <th>Teslim Tarihi</th>
                                    <th>İade Tarihi</th>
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

<!-- Zimmet Modal -->
<div class="modal fade" id="zimmetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="zimmetModalLabel">Yeni Zimmet Oluştur</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="zimmetForm">
                <div class="modal-body">
                    <input type="hidden" id="zimmet_id" name="zimmet_id" value="">

                    <div class="mb-3">
                        <label for="Zimmetler_demirbas_id" class="form-label">Demirbaş <span class="text-danger">*</span></label>
                        <select class="form-select" id="Zimmetler_demirbas_id" name="Zimmetler_demirbas_id" required>
                            <option value="">Demirbaş seçiniz...</option>
                        </select>
                        <div class="form-text" id="demirbasKimlikBilgi"></div>
                    </div>

                    <div class="mb-3">
                        <label for="Zimmetler_kullanici_id" class="form-label">Personel <span class="text-danger">*</span></label>
                        <select class="form-select" id="Zimmetler_kullanici_id" name="Zimmetler_kullanici_id" required>
                            <option value="">Personel seçiniz...</option>
                        </select>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="Zimmetler_teslim_tarihi" class="form-label">Teslim Tarihi</label>
                            <input type="date" class="form-control" id="Zimmetler_teslim_tarihi" name="Zimmetler_teslim_tarihi">
                        </div>
                        <div class="col-md-6">
                            <label for="Zimmetler_iade_tarihi" class="form-label">İade Tarihi</label>
                            <input type="date" class="form-control" id="Zimmetler_iade_tarihi" name="Zimmetler_iade_tarihi">
                        </div>
                    </div>

                    <div class="mb-3 mt-3">
                        <label for="Zimmetler_aciklama" class="form-label">Açıklama / Not</label>
                        <textarea class="form-control" id="Zimmetler_aciklama" name="Zimmetler_aciklama" rows="2"></textarea>
                    </div>

                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="Durum" name="Durum" checked>
                            <label class="form-check-label" for="Durum">Aktif (zimmet devam ediyor)</label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x-circle"></i> İptal
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-save"></i> Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- İade Modal -->
<div class="modal fade" id="iadeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">İade İşlemi</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="iade_zimmet_id">
                <p class="mb-2" id="iadeDemirbasAdi"></p>
                <label for="iade_tarihi" class="form-label">İade Tarihi <span class="text-danger">*</span></label>
                <input type="date" class="form-control" id="iade_tarihi">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                <button type="button" class="btn btn-success" id="btnIadeOnayla">
                    <i class="bi bi-arrow-return-left"></i> İadeyi Onayla
                </button>
            </div>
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
    let zimmetModal, iadeModal, dataTable;
    let currentFilters = {};
    let demirbaslarCache = [];

    const permissions = {
        canAdd:    <?= $permissions['can_add']    ? 'true' : 'false' ?>,
        canEdit:   <?= $permissions['can_edit']   ? 'true' : 'false' ?>,
        canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
    };

    function escHtml(str) {
        if (!str && str !== 0) return '-';
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    $(document).ready(function () {
        zimmetModal = new bootstrap.Modal(document.getElementById('zimmetModal'));
        iadeModal   = new bootstrap.Modal(document.getElementById('iadeModal'));

        dataTable = $('#zimmetTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[3, 'desc']],
            columnDefs: [{ orderable: false, targets: [6] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Tümü']]
        });

        loadKullanicilar();
        loadStats();
        loadList();

        // Demirbaş seçilince kimlik bilgisi göster
        $('#Zimmetler_demirbas_id').on('change', function () {
            const id  = parseInt($(this).val());
            const d   = demirbaslarCache.find(x => x.id == id);
            if (d && d.kimlik_degeri) {
                $('#demirbasKimlikBilgi').html(`<i class="bi bi-info-circle text-info"></i> ${escHtml(d.kimlik_adi)}: <strong>${escHtml(d.kimlik_degeri)}</strong>`);
            } else {
                $('#demirbasKimlikBilgi').html('');
            }
        });

        $('#btnYeniZimmet').on('click', function () {
            resetForm();
            loadMusaitDemirbaslar();
            zimmetModal.show();
        });

        $('#zimmetForm').on('submit', function (e) { e.preventDefault(); saveZimmet(); });

        $('#btnIadeOnayla').on('click', iadeOnayla);

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                search:       $('#filter_search').val(),
                kullanici_id: $('#filter_kullanici').val(),
                durum:        $('#filter_durum').val()
            };
            Object.keys(currentFilters).forEach(k => { if (!currentFilters[k] && currentFilters[k] !== '0') delete currentFilters[k]; });
            loadList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_kullanici, #filter_durum').val('').trigger('change.select2');
            currentFilters = {};
            loadList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadKullanicilar() {
        $.post('', { action: 'kullanicilar' }, function (r) {
            if (!r.success) return;

            const $fk = $('#filter_kullanici');
            $fk.find('option:not(:first)').remove();
            r.data.forEach(k => $fk.append(`<option value="${k.id}">${k.adi}</option>`));
            $fk.select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

            const $mk = $('#Zimmetler_kullanici_id');
            $mk.find('option:not(:first)').remove();
            r.data.forEach(k => $mk.append(`<option value="${k.id}">${k.adi}</option>`));
            $mk.select2({
                theme: 'bootstrap-5',
                placeholder: 'Personel seçiniz...',
                allowClear: true,
                width: '100%',
                dropdownParent: $('#zimmetModal')
            });

            $('#filter_durum').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
        });
    }

    function loadMusaitDemirbaslar(secilenId) {
        $.post('', { action: 'demirbaslar' }, function (r) {
            if (!r.success) return;
            demirbaslarCache = r.data;

            const $md = $('#Zimmetler_demirbas_id');
            $md.find('option:not(:first)').remove();
            r.data.forEach(d => {
                const text = d.kimlik_degeri ? `${d.adi} (${d.kimlik_degeri})` : d.adi;
                $md.append(`<option value="${d.id}">${text}</option>`);
            });

            if (secilenId) $md.val(secilenId).trigger('change.select2');

            $md.select2({
                theme: 'bootstrap-5',
                placeholder: 'Demirbaş seçiniz...',
                allowClear: true,
                width: '100%',
                dropdownParent: $('#zimmetModal')
            });
        });
    }

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (!r.success) return;
            $('#stat-toplam').text(r.data.toplam);
            $('#stat-aktif').text(r.data.aktif);
            $('#stat-iade').text(r.data.iade);
            $('#stat-buay').text(r.data.bu_ay);
        });
    }

    function loadList() {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'list', ...currentFilters },
            dataType: 'json',
            success: function (r) {
                if (r.success) renderTable(r.data);
                else showToast('Liste yüklenirken hata oluştu', 'error');
            },
            error: function () { showToast('Sunucu hatası', 'error'); }
        });
    }

    function renderTable(data) {
        dataTable.clear();
        data.forEach(d => {
            const ikon     = d.tip_ikon || 'bi bi-box';
            const tipHtml  = `<i class="${escHtml(ikon)} tip-icon"></i><strong>${escHtml(d.demirbas_adi)}</strong><br><small class="text-muted">${escHtml(d.tip_adi)}</small>`;

            const kimlikHtml = d.kimlik_degeri
                ? `<small class="text-muted">${escHtml(d.kimlik_adi)}:</small><br><strong>${escHtml(d.kimlik_degeri)}</strong>`
                : '<span class="text-muted">-</span>';

            const durum = d.Durum == 1
                ? '<span class="status-badge status-active"><i class="bi bi-person-check me-1"></i>Zimmetli</span>'
                : '<span class="status-badge status-inactive"><i class="bi bi-check-circle me-1"></i>İade Edildi</span>';

            let islemler = '';
            if (permissions.canEdit && d.Durum == 1) {
                islemler += `<button class="btn btn-sm btn-success me-1" onclick="showIadeModal(${d.Zimmetler_id}, '${escHtml(d.demirbas_adi)}')" title="İade Et"><i class="bi bi-arrow-return-left"></i></button>`;
                islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editZimmet(${d.Zimmetler_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
            }
            if (permissions.canDelete) {
                islemler += `<button class="btn btn-sm btn-danger" onclick="deleteZimmet(${d.Zimmetler_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
            }
            if (!islemler) islemler = '<span class="text-muted">-</span>';

            dataTable.row.add([
                tipHtml,
                kimlikHtml,
                escHtml(d.kullanici_adi),
                d.teslim_tarihi || '-',
                d.iade_tarihi   || '-',
                durum,
                islemler
            ]);
        });
        dataTable.draw();
    }

    function resetForm() {
        document.getElementById('zimmetForm').reset();
        document.getElementById('zimmet_id').value = '';
        document.getElementById('zimmetModalLabel').textContent = 'Yeni Zimmet Oluştur';
        document.getElementById('Durum').checked = true;
        document.getElementById('demirbasKimlikBilgi').innerHTML = '';
        $('#Zimmetler_demirbas_id').val('').trigger('change.select2');
        $('#Zimmetler_kullanici_id').val('').trigger('change.select2');
        // Bugünün tarihini varsayılan olarak koy
        document.getElementById('Zimmetler_teslim_tarihi').value = new Date().toISOString().split('T')[0];
    }

    function saveZimmet() {
        const formData = new FormData(document.getElementById('zimmetForm'));
        formData.append('action', 'save');
        $.ajax({
            url: '', method: 'POST',
            data: formData, processData: false, contentType: false,
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    zimmetModal.hide();
                    loadList();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            },
            error: function () { showToast('Kayıt sırasında hata oluştu', 'error'); }
        });
    }

    function editZimmet(id) {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'get', zimmet_id: id },
            dataType: 'json',
            success: function (r) {
                if (r.success && r.data) {
                    const d = r.data;
                    resetForm();
                    loadMusaitDemirbaslar(d.Zimmetler_demirbas_id);
                    document.getElementById('zimmet_id').value                     = d.Zimmetler_id;
                    document.getElementById('Zimmetler_teslim_tarihi').value       = d.Zimmetler_teslim_tarihi ? d.Zimmetler_teslim_tarihi.substring(0, 10) : '';
                    document.getElementById('Zimmetler_iade_tarihi').value         = d.Zimmetler_iade_tarihi   ? d.Zimmetler_iade_tarihi.substring(0, 10)   : '';
                    document.getElementById('Zimmetler_aciklama').value            = d.Zimmetler_aciklama || '';
                    document.getElementById('Durum').checked                       = d.Durum == 1;
                    document.getElementById('zimmetModalLabel').textContent        = 'Zimmet Düzenle';
                    $('#Zimmetler_kullanici_id').val(d.Zimmetler_kullanici_id).trigger('change.select2');
                    zimmetModal.show();
                }
            },
            error: function () { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
        });
    }

    function showIadeModal(zimmetId, demirbasAdi) {
        document.getElementById('iade_zimmet_id').value = zimmetId;
        document.getElementById('iadeDemirbasAdi').innerHTML = `<strong>${escHtml(demirbasAdi)}</strong> iade ediliyor.`;
        document.getElementById('iade_tarihi').value = new Date().toISOString().split('T')[0];
        iadeModal.show();
    }

    function iadeOnayla() {
        const zimmetId = document.getElementById('iade_zimmet_id').value;
        const iadeTar  = document.getElementById('iade_tarihi').value;
        if (!iadeTar) { showToast('İade tarihi seçiniz', 'warning'); return; }

        $.ajax({
            url: '', method: 'POST',
            data: { action: 'iade', zimmet_id: zimmetId, Zimmetler_iade_tarihi: iadeTar },
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showSuccess('Tamam!', r.message);
                    iadeModal.hide();
                    loadList();
                    loadStats();
                } else {
                    showError('Hata!', r.message);
                }
            },
            error: function () { showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'); }
        });
    }

    function deleteZimmet(id) {
        confirmAction(
            'Bu zimmet kaydını silmek istediğinize emin misiniz?',
            'Bu işlem geri alınamaz!',
            function () {
                $.ajax({
                    url: '', method: 'POST',
                    data: { action: 'delete', zimmet_id: id },
                    dataType: 'json',
                    success: function (r) {
                        if (r.success) {
                            showSuccess('Silindi!', r.message);
                            loadList();
                            loadStats();
                        } else {
                            showError('Hata!', r.message);
                        }
                    },
                    error: function () { showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'); }
                });
            }
        );
    }
</script>
</body>
</html>
