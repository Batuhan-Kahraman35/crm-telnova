<?php
/**
 * Admin Panel - Demirbaşlar Yönetimi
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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Demirbaşlar';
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
                    'toplam'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM DemirbasLar")['cnt'] ?? 0,
                    'aktif'    => $db->fetchOne("SELECT COUNT(*) as cnt FROM DemirbasLar WHERE Durum = 1")['cnt'] ?? 0,
                    'zimmetli' => $db->fetchOne("
                        SELECT COUNT(*) as cnt FROM DemirbasLar d
                        WHERE d.Durum = 1
                        AND EXISTS (SELECT 1 FROM Zimmetler z WHERE z.Zimmetler_demirbas_id = d.DemirbasLar_id AND z.Durum = 1)
                    ")['cnt'] ?? 0,
                    'musait'   => $db->fetchOne("
                        SELECT COUNT(*) as cnt FROM DemirbasLar d
                        WHERE d.Durum = 1
                        AND NOT EXISTS (SELECT 1 FROM Zimmetler z WHERE z.Zimmetler_demirbas_id = d.DemirbasLar_id AND z.Durum = 1)
                    ")['cnt'] ?? 0,
                ]]);
                break;

            case 'tipler':
                $tipler = $db->fetchAll("SELECT DemirbasTipleri_id as id, DemirbasTipleri_adi as adi, DemirbasTipleri_kimlik_adi as kimlik_adi, DemirbasTipleri_ikon as ikon FROM DemirbasTipleri WHERE Durum = 1 ORDER BY DemirbasTipleri_adi");
                echo json_encode(['success' => true, 'data' => $tipler]);
                break;

            case 'list':
                $search = trim($_POST['search'] ?? '');
                $tipId  = (int)($_POST['tip_id'] ?? 0);
                $durum  = $_POST['durum'] ?? '';
                $zimmet = $_POST['zimmet'] ?? '';

                $where  = ["1=1"];
                $params = [];

                if ($search) {
                    $where[]  = "(d.DemirbasLar_adi LIKE ? OR d.DemirbasLar_kimlik_degeri LIKE ? OR d.DemirbasLar_marka LIKE ? OR d.DemirbasLar_model LIKE ?)";
                    $params   = array_merge($params, ["%$search%", "%$search%", "%$search%", "%$search%"]);
                }
                if ($tipId > 0) {
                    $where[]  = "d.DemirbasLar_tip_id = ?";
                    $params[] = $tipId;
                }
                if ($durum !== '') {
                    $where[]  = "d.Durum = ?";
                    $params[] = $durum;
                }

                $list = $db->fetchAll("
                    SELECT
                        d.DemirbasLar_id,
                        d.DemirbasLar_adi,
                        d.DemirbasLar_kimlik_degeri,
                        d.DemirbasLar_marka,
                        d.DemirbasLar_model,
                        d.Durum,
                        CONVERT(VARCHAR(19), d.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        t.DemirbasTipleri_adi  as tip_adi,
                        t.DemirbasTipleri_ikon as tip_ikon,
                        t.DemirbasTipleri_kimlik_adi as kimlik_adi,
                        CASE WHEN EXISTS (
                            SELECT 1 FROM Zimmetler z WHERE z.Zimmetler_demirbas_id = d.DemirbasLar_id AND z.Durum = 1
                        ) THEN 1 ELSE 0 END as zimmetli,
                        (
                            SELECT TOP 1 k.kullanici_ad + ' ' + k.kullanici_soyad
                            FROM Zimmetler z
                            JOIN kullanicilar k ON z.Zimmetler_kullanici_id = k.kullanici_id
                            WHERE z.Zimmetler_demirbas_id = d.DemirbasLar_id AND z.Durum = 1
                        ) as zimmet_sahibi
                    FROM DemirbasLar d
                    LEFT JOIN DemirbasTipleri t ON d.DemirbasLar_tip_id = t.DemirbasTipleri_id
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY d.DemirbasLar_adi
                ", $params);

                // Zimmet filtresi PHP tarafında uygulanır
                if ($zimmet === '1') {
                    $list = array_values(array_filter($list, fn($r) => $r['zimmetli'] == 1));
                } elseif ($zimmet === '0') {
                    $list = array_values(array_filter($list, fn($r) => $r['zimmetli'] == 0));
                }

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $id  = (int)($_POST['demirbas_id'] ?? 0);
                $row = $db->fetchOne("
                    SELECT d.*, t.DemirbasTipleri_kimlik_adi as kimlik_adi
                    FROM DemirbasLar d
                    LEFT JOIN DemirbasTipleri t ON d.DemirbasLar_tip_id = t.DemirbasTipleri_id
                    WHERE d.DemirbasLar_id = ?
                ", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            case 'save':
                $id = (int)($_POST['demirbas_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $tipId        = (int)($_POST['DemirbasLar_tip_id']       ?? 0);
                $adi          = trim($_POST['DemirbasLar_adi']            ?? '');
                $kimlikDegeri = trim($_POST['DemirbasLar_kimlik_degeri']  ?? '');
                $marka        = trim($_POST['DemirbasLar_marka']          ?? '');
                $model        = trim($_POST['DemirbasLar_model']          ?? '');
                $aciklama     = trim($_POST['DemirbasLar_aciklama']       ?? '');
                $durum        = isset($_POST['Durum']) ? 1 : 0;

                if (!$tipId || !$adi) {
                    echo json_encode(['success' => false, 'message' => 'Tip ve demirbaş adı zorunludur!']); break;
                }

                $data = [
                    'DemirbasLar_tip_id'       => $tipId,
                    'DemirbasLar_adi'          => $adi,
                    'DemirbasLar_kimlik_degeri'=> $kimlikDegeri ?: null,
                    'DemirbasLar_marka'        => $marka ?: null,
                    'DemirbasLar_model'        => $model ?: null,
                    'DemirbasLar_aciklama'     => $aciklama ?: null,
                    'Durum'                    => $durum,
                    'GuncellemeTarihi'             => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'         => $user['kullanici_id'],
                ];

                if ($id > 0) {
                    $result = $db->update('DemirbasLar', $data, ['DemirbasLar_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Demirbaş güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']    = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('DemirbasLar', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Demirbaş eklendi' : 'Ekleme hatası']);
                }
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }

                $id = (int)($_POST['demirbas_id'] ?? 0);

                $zimmetSayisi = $db->fetchOne(
                    "SELECT COUNT(*) as cnt FROM Zimmetler WHERE Zimmetler_demirbas_id = ?", [$id]
                )['cnt'] ?? 0;

                if ($zimmetSayisi > 0) {
                    echo json_encode(['success' => false, 'message' => "Bu demirbaşa ait $zimmetSayisi zimmet kaydı var, silinemez!"]); break;
                }

                $result = $db->delete('DemirbasLar', ['DemirbasLar_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Demirbaş silindi' : 'Silme hatası']);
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
        .status-active   { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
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
                            <span class="info-box-icon"><i class="bi bi-box-seam"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Demirbaş</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-warning">
                            <span class="info-box-icon"><i class="bi bi-person-check"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Zimmetli</span>
                                <span class="info-box-number" id="stat-zimmetli">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-info">
                            <span class="info-box-icon"><i class="bi bi-box"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Müsait</span>
                                <span class="info-box-number" id="stat-musait">0</span>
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
                                    <input type="text" class="form-control" id="filter_search" name="search" placeholder="Ad, kimlik değeri, seri no, marka...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Tip</label>
                                    <select class="form-select" id="filter_tip" name="tip_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Zimmet</label>
                                    <select class="form-select" id="filter_zimmet" name="zimmet">
                                        <option value="">Tümü</option>
                                        <option value="1">Zimmetli</option>
                                        <option value="0">Müsait</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="filter_durum" name="durum">
                                        <option value="">Tümü</option>
                                        <option value="1">Aktif</option>
                                        <option value="0">Pasif</option>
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
                        <h3 class="card-title"><i class="bi bi-box-seam me-1"></i> Demirbaş Listesi</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#demirbasModal" onclick="resetForm()">
                                <i class="bi bi-plus-circle"></i> Yeni Demirbaş Ekle
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="demirbasTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Tip</th>
                                    <th>Demirbaş Adı</th>
                                    <th>Kimlik Değeri</th>
                                    <th>Marka / Model</th>
                                    <th>Zimmet</th>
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

<!-- Demirbaş Modal -->
<div class="modal fade" id="demirbasModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="demirbasModalLabel">Yeni Demirbaş Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="demirbasForm">
                <div class="modal-body">
                    <input type="hidden" id="demirbas_id" name="demirbas_id" value="">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="DemirbasLar_tip_id" class="form-label">Demirbaş Tipi <span class="text-danger">*</span></label>
                            <select class="form-select" id="DemirbasLar_tip_id" name="DemirbasLar_tip_id" required>
                                <option value="">Tip seçiniz...</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="DemirbasLar_adi" class="form-label">Demirbaş Adı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="DemirbasLar_adi" name="DemirbasLar_adi" placeholder="Örn: iPhone 14 Pro, Ford Transit..." required>
                        </div>
                        <div class="col-md-6">
                            <label for="DemirbasLar_kimlik_degeri" class="form-label" id="kimlikAlanEtiketi">Kimlik Değeri</label>
                            <input type="text" class="form-control" id="DemirbasLar_kimlik_degeri" name="DemirbasLar_kimlik_degeri" placeholder="Tip seçildikten sonra doldurun...">
                        </div>
                        <div class="col-md-6">
                            <label for="DemirbasLar_marka" class="form-label">Marka</label>
                            <input type="text" class="form-control" id="DemirbasLar_marka" name="DemirbasLar_marka">
                        </div>
                        <div class="col-md-6">
                            <label for="DemirbasLar_model" class="form-label">Model</label>
                            <input type="text" class="form-control" id="DemirbasLar_model" name="DemirbasLar_model">
                        </div>
                        <div class="col-md-12">
                            <label for="DemirbasLar_aciklama" class="form-label">Açıklama</label>
                            <textarea class="form-control" id="DemirbasLar_aciklama" name="DemirbasLar_aciklama" rows="2"></textarea>
                        </div>
                        <div class="col-md-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="Durum" name="Durum" checked>
                                <label class="form-check-label" for="Durum">Aktif</label>
                            </div>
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
    let demirbasModal, dataTable;
    let currentFilters = {};
    let tiplerCache = [];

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
        demirbasModal = new bootstrap.Modal(document.getElementById('demirbasModal'));

        dataTable = $('#demirbasTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[1, 'asc']],
            columnDefs: [{ orderable: false, targets: [4, 6] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Tümü']]
        });

        loadTipler();
        loadStats();
        loadList();

        // Tip seçilince kimlik alanı etiketi değişir
        $('#DemirbasLar_tip_id').on('change', function () {
            const tipId = parseInt($(this).val());
            const tip   = tiplerCache.find(t => t.id == tipId);
            const etiket = tip ? tip.kimlik_adi : 'Kimlik Değeri';
            $('#kimlikAlanEtiketi').text(etiket);
            $('#DemirbasLar_kimlik_degeri').attr('placeholder', etiket + ' giriniz...');
        });

        $('#demirbasForm').on('submit', function (e) { e.preventDefault(); saveDemirbas(); });

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                search: $('#filter_search').val(),
                tip_id: $('#filter_tip').val(),
                zimmet: $('#filter_zimmet').val(),
                durum:  $('#filter_durum').val()
            };
            Object.keys(currentFilters).forEach(k => { if (!currentFilters[k] && currentFilters[k] !== '0') delete currentFilters[k]; });
            loadList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_tip, #filter_zimmet, #filter_durum').val('').trigger('change.select2');
            currentFilters = {};
            loadList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadTipler() {
        $.post('', { action: 'tipler' }, function (r) {
            if (!r.success) return;
            tiplerCache = r.data;

            // Filtre dropdown
            const $filterTip = $('#filter_tip');
            $filterTip.find('option:not(:first)').remove();
            r.data.forEach(t => {
                $filterTip.append(`<option value="${t.id}">${t.adi}</option>`);
            });
            $filterTip.select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

            // Modal dropdown
            const $modalTip = $('#DemirbasLar_tip_id');
            $modalTip.find('option:not(:first)').remove();
            r.data.forEach(t => {
                $modalTip.append(`<option value="${t.id}" data-kimlik="${t.kimlik_adi}">${t.adi}</option>`);
            });
            $modalTip.select2({
                theme: 'bootstrap-5',
                placeholder: 'Tip seçiniz...',
                allowClear: true,
                width: '100%',
                dropdownParent: $('#demirbasModal')
            });

            // Filtre select2
            $('#filter_zimmet').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
            $('#filter_durum').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
        });
    }

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (!r.success) return;
            $('#stat-toplam').text(r.data.toplam);
            $('#stat-aktif').text(r.data.aktif);
            $('#stat-zimmetli').text(r.data.zimmetli);
            $('#stat-musait').text(r.data.musait);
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
            const ikon    = d.tip_ikon || 'bi bi-box';
            const tipHtml = `<i class="${escHtml(ikon)} tip-icon"></i>${escHtml(d.tip_adi)}`;

            const kimlikHtml = d.DemirbasLar_kimlik_degeri
                ? `<small class="text-muted">${escHtml(d.kimlik_adi)}:</small><br><strong>${escHtml(d.DemirbasLar_kimlik_degeri)}</strong>`
                : '<span class="text-muted">-</span>';

            const markaModel = [d.DemirbasLar_marka, d.DemirbasLar_model].filter(Boolean).join(' / ') || '-';

            const zimmet = d.zimmetli == 1
                ? `<span class="badge bg-warning text-dark"><i class="bi bi-person-check me-1"></i>${escHtml(d.zimmet_sahibi || 'Zimmetli')}</span>`
                : '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Müsait</span>';

            const durum = d.Durum == 1
                ? '<span class="status-badge status-active">Aktif</span>'
                : '<span class="status-badge status-inactive">Pasif</span>';

            let islemler = '';
            if (permissions.canEdit) {
                islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editDemirbas(${d.DemirbasLar_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
            }
            if (permissions.canDelete) {
                islemler += `<button class="btn btn-sm btn-danger" onclick="deleteDemirbas(${d.DemirbasLar_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
            }
            if (!islemler) islemler = '<span class="text-muted">-</span>';

            dataTable.row.add([
                tipHtml,
                escHtml(d.DemirbasLar_adi),
                kimlikHtml,
                escHtml(markaModel),
                zimmet,
                durum,
                islemler
            ]);
        });
        dataTable.draw();
    }

    function resetForm() {
        document.getElementById('demirbasForm').reset();
        document.getElementById('demirbas_id').value = '';
        document.getElementById('demirbasModalLabel').textContent = 'Yeni Demirbaş Ekle';
        document.getElementById('kimlikAlanEtiketi').textContent = 'Kimlik Değeri';
        document.getElementById('DemirbasLar_kimlik_degeri').placeholder = 'Tip seçildikten sonra doldurun...';
        document.getElementById('Durum').checked = true;
        $('#DemirbasLar_tip_id').val('').trigger('change.select2');
    }

    function saveDemirbas() {
        const formData = new FormData(document.getElementById('demirbasForm'));
        formData.append('action', 'save');
        $.ajax({
            url: '', method: 'POST',
            data: formData, processData: false, contentType: false,
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    demirbasModal.hide();
                    loadList();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            },
            error: function () { showToast('Kayıt sırasında hata oluştu', 'error'); }
        });
    }

    function editDemirbas(id) {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'get', demirbas_id: id },
            dataType: 'json',
            success: function (r) {
                if (r.success && r.data) {
                    const d = r.data;
                    document.getElementById('demirbas_id').value                        = d.DemirbasLar_id;
                    document.getElementById('DemirbasLar_adi').value                    = d.DemirbasLar_adi || '';
                    document.getElementById('DemirbasLar_kimlik_degeri').value          = d.DemirbasLar_kimlik_degeri || '';
                    document.getElementById('DemirbasLar_marka').value                  = d.DemirbasLar_marka || '';
                    document.getElementById('DemirbasLar_model').value                  = d.DemirbasLar_model || '';
                    document.getElementById('DemirbasLar_aciklama').value               = d.DemirbasLar_aciklama || '';
                    document.getElementById('Durum').checked                            = d.Durum == 1;
                    document.getElementById('demirbasModalLabel').textContent           = 'Demirbaş Düzenle';

                    // Kimlik etiketi
                    const kimlikAdi = d.kimlik_adi || 'Kimlik Değeri';
                    document.getElementById('kimlikAlanEtiketi').textContent = kimlikAdi;
                    document.getElementById('DemirbasLar_kimlik_degeri').placeholder = kimlikAdi + ' giriniz...';

                    // Tip select2
                    $('#DemirbasLar_tip_id').val(d.DemirbasLar_tip_id).trigger('change.select2');

                    demirbasModal.show();
                }
            },
            error: function () { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
        });
    }

    function deleteDemirbas(id) {
        confirmAction(
            'Bu demirbaşı silmek istediğinize emin misiniz?',
            'Bu işlem geri alınamaz!',
            function () {
                $.ajax({
                    url: '', method: 'POST',
                    data: { action: 'delete', demirbas_id: id },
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
