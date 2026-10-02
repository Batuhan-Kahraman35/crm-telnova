<?php
/**
 * Admin Panel - Durum Yönetimi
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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Durum Yönetimi';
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

            case 'list':
                $search   = $_POST['search']   ?? '';
                $status   = $_POST['status']   ?? '';
                $gorusme  = $_POST['gorusme']  ?? '';
                $lead     = $_POST['lead']     ?? '';

                $whereConditions = ["1=1"];
                $params = [];

                if ($search) {
                    $whereConditions[] = "d.durumlar_adi LIKE ?";
                    $params[] = "%$search%";
                }
                if ($status !== '') {
                    $whereConditions[] = "d.Durum = ?";
                    $params[] = $status;
                }
                if ($gorusme !== '') {
                    $whereConditions[] = "d.durumlar_gorusme = ?";
                    $params[] = $gorusme;
                }
                if ($lead !== '') {
                    $whereConditions[] = "d.durumlar_lead = ?";
                    $params[] = $lead;
                }

                $whereClause = implode(" AND ", $whereConditions);
                $list = $db->fetchAll("
                    SELECT
                        d.durumlar_id,
                        d.durumlar_adi,
                        d.durumlar_renk,
                        d.durumlar_gorusme,
                        d.durumlar_lead,
                        d.Durum,
                        CONVERT(VARCHAR(19), d.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        ko.kullanici_ad + ' ' + ko.kullanici_soyad as OlusturanAd
                    FROM tanim_durumlar d
                    LEFT JOIN kullanicilar ko ON d.OlusturanKullanici = ko.kullanici_id
                    WHERE $whereClause
                    ORDER BY d.durumlar_adi
                ", $params);

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $durumId = (int)($_POST['durum_id'] ?? 0);
                $durum = $db->fetchOne("SELECT * FROM tanim_durumlar WHERE durumlar_id = ?", [$durumId]);
                echo json_encode(['success' => true, 'data' => $durum]);
                break;

            case 'save':
                $durumId = (int)($_POST['durum_id'] ?? 0);
                if ($durumId > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($durumId == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $adi = trim($_POST['durumlar_adi'] ?? '');
                if (!$adi) {
                    echo json_encode(['success' => false, 'message' => 'Durum adı zorunludur!']); break;
                }

                $renk = $_POST['durumlar_renk'] ?? '#6c757d';
                if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) {
                    $renk = '#6c757d';
                }

                $data = [
                    'durumlar_adi'     => $adi,
                    'durumlar_renk'    => $renk,
                    'durumlar_gorusme' => isset($_POST['durumlar_gorusme']) ? 1 : 0,
                    'durumlar_lead'    => isset($_POST['durumlar_lead']) ? 1 : 0,
                    'Durum'            => isset($_POST['Durum']) ? 1 : 0,
                ];

                if ($durumId > 0) {
                    $data['GuncellemeTarihi']     = date('Y-m-d H:i:s');
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $result = $db->update('tanim_durumlar', $data, ['durumlar_id' => $durumId]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Durum başarıyla güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']      = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici']   = $user['kullanici_id'];
                    $data['GuncellemeTarihi']     = date('Y-m-d H:i:s');
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('tanim_durumlar', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Durum başarıyla eklendi' : 'Ekleme hatası']);
                }
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }

                $durumId = (int)($_POST['durum_id'] ?? 0);
                $result = $db->delete('tanim_durumlar', ['durumlar_id' => $durumId]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Durum başarıyla silindi' : 'Silme hatası']);
                break;

            case 'stats':
                $stats = [
                    'toplam'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM tanim_durumlar")['cnt'] ?? 0,
                    'aktif'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM tanim_durumlar WHERE Durum = 1")['cnt'] ?? 0,
                    'pasif'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM tanim_durumlar WHERE Durum = 0")['cnt'] ?? 0,
                    'gorusme' => $db->fetchOne("SELECT COUNT(*) as cnt FROM tanim_durumlar WHERE durumlar_gorusme = 1")['cnt'] ?? 0,
                    'lead'    => $db->fetchOne("SELECT COUNT(*) as cnt FROM tanim_durumlar WHERE durumlar_lead = 1")['cnt'] ?? 0,
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">

    <style>
        .status-badge    { padding: 0.25rem 0.5rem; border-radius: 0.25rem; font-size: 0.875rem; }
        .status-active   { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
        .renk-onizleme   { width: 28px; height: 28px; border-radius: 4px; display: inline-block; border: 1px solid #dee2e6; vertical-align: middle; }
        input[type="color"] { width: 50px; height: 38px; padding: 2px 4px; cursor: pointer; }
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

                <!-- Info Boxes -->
                <div class="row mb-3">
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-tags"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Durum</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-x-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box text-bg-info">
                            <span class="info-box-icon"><i class="bi bi-chat-dots"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Görüşme Durumu</span>
                                <span class="info-box-number" id="stat-gorusme">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box text-bg-warning">
                            <span class="info-box-icon"><i class="bi bi-person-lines-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Lead Durumu</span>
                                <span class="info-box-number" id="stat-lead">0</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filtre -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools">
                            <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterCard" aria-expanded="false">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterCard">
                        <form id="filterForm">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" name="search" id="filter_search" placeholder="Durum adı...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Görüşme</label>
                                    <select class="form-select" name="gorusme" id="filter_gorusme">
                                        <option value="">Tümü</option>
                                        <option value="1">Evet</option>
                                        <option value="0">Hayır</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Lead</label>
                                    <select class="form-select" name="lead" id="filter_lead">
                                        <option value="">Tümü</option>
                                        <option value="1">Evet</option>
                                        <option value="0">Hayır</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" name="status" id="filter_status">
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

                <!-- Durum Listesi -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-tags me-1"></i> Durum Listesi</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#durumModal" onclick="resetForm()">
                                <i class="bi bi-plus-circle"></i> Yeni Durum Ekle
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="durumTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Durum Adı</th>
                                    <th>Renk</th>
                                    <th>Görüşme</th>
                                    <th>Lead</th>
                                    <th>Durum</th>
                                    <th>Oluşturma</th>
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

<!-- Durum Modal -->
<div class="modal fade" id="durumModal" tabindex="-1" aria-labelledby="durumModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="durumModalLabel">Yeni Durum Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="durumForm">
                <div class="modal-body">
                    <input type="hidden" id="durum_id" name="durum_id" value="">

                    <div class="mb-3">
                        <label for="durumlar_adi" class="form-label">Durum Adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="durumlar_adi" name="durumlar_adi" required>
                    </div>
                    <div class="mb-3">
                        <label for="durumlar_renk" class="form-label">Renk</label>
                        <div class="d-flex align-items-center gap-2">
                            <input type="color" class="form-control form-control-color" id="durumlar_renk" name="durumlar_renk" value="#6c757d">
                            <span id="renk_hex" class="text-muted font-monospace">#6c757d</span>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="durumlar_gorusme" name="durumlar_gorusme" value="1">
                            <label class="form-check-label" for="durumlar_gorusme">Görüşme Durumu</label>
                        </div>
                        <div class="form-text">Bu durum bir görüşme kaydı oluşturur.</div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="durumlar_lead" name="durumlar_lead" value="1">
                            <label class="form-check-label" for="durumlar_lead">Lead Durumu</label>
                        </div>
                        <div class="form-text">Lead yönetiminde kullanılır. İlk lead durumu yeni gelen başvurulara otomatik atanır.</div>
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="Durum" name="Durum" value="1" checked>
                            <label class="form-check-label" for="Durum">Aktif</label>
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
    let durumModal, dataTable;
    let currentFilters = {};

    const permissions = {
        canAdd:    <?= $permissions['can_add']    ? 'true' : 'false' ?>,
        canEdit:   <?= $permissions['can_edit']   ? 'true' : 'false' ?>,
        canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
    };

    function formatDate(d) {
        if (!d) return '-';
        try {
            if (typeof d === 'object' && d.date) d = d.date;
            const dt = new Date(String(d).replace(' ', 'T'));
            if (isNaN(dt.getTime())) return '-';
            return dt.toLocaleDateString('tr-TR', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
        } catch(e) { return '-'; }
    }

    function escHtml(str) {
        if (!str || str === '-') return str || '-';
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    $(document).ready(function () {
        durumModal = new bootstrap.Modal(document.getElementById('durumModal'));

        dataTable = $('#durumTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[0, 'asc']],
            columnDefs: [{ orderable: false, targets: [6] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Tümü']]
        });

        $('#filter_gorusme').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
        $('#filter_status').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });
        $('#filter_lead').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

        loadStats();
        loadDurumList();

        // Renk seçici hex gösterimi
        $('#durumlar_renk').on('input', function () {
            $('#renk_hex').text(this.value);
        });

        $('#durumForm').on('submit', function (e) { e.preventDefault(); saveDurum(); });

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                search:  $('#filter_search').val(),
                gorusme: $('#filter_gorusme').val(),
                lead:    $('#filter_lead').val(),
                status:  $('#filter_status').val()
            };
            Object.keys(currentFilters).forEach(k => { if (currentFilters[k] === '') delete currentFilters[k]; });
            loadDurumList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_gorusme, #filter_lead, #filter_status').val('').trigger('change.select2');
            currentFilters = {};
            loadDurumList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (r.success) {
                $('#stat-toplam').text(r.data.toplam);
                $('#stat-aktif').text(r.data.aktif);
                $('#stat-pasif').text(r.data.pasif);
                $('#stat-gorusme').text(r.data.gorusme);
                $('#stat-lead').text(r.data.lead);
            }
        });
    }

    function loadDurumList() {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'list', ...currentFilters },
            dataType: 'json',
            success: function (r) {
                if (r.success) renderDurumTable(r.data);
                else showToast('Liste yüklenirken hata oluştu', 'error');
            },
            error: function () { showToast('Sunucu hatası oluştu', 'error'); }
        });
    }

    function renderDurumTable(data) {
        dataTable.clear();
        data.forEach(d => {
            const renk = d.durumlar_renk || '#6c757d';
            const renkHtml = `<span class="renk-onizleme me-1" style="background:${escHtml(renk)}"></span><span class="font-monospace small">${escHtml(renk)}</span>`;

            const gorusme = d.durumlar_gorusme == 1
                ? '<span class="badge bg-info"><i class="bi bi-chat-dots me-1"></i>Evet</span>'
                : '<span class="badge bg-secondary">Hayır</span>';

            const lead = d.durumlar_lead == 1
                ? '<span class="badge bg-warning text-dark"><i class="bi bi-person-lines-fill me-1"></i>Evet</span>'
                : '<span class="badge bg-secondary">Hayır</span>';

            const durum = d.Durum
                ? '<span class="status-badge status-active">Aktif</span>'
                : '<span class="status-badge status-inactive">Pasif</span>';

            let islemler = '';
            if (permissions.canEdit) {
                islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editDurum(${d.durumlar_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
            }
            if (permissions.canDelete) {
                islemler += `<button class="btn btn-sm btn-danger" onclick="deleteDurum(${d.durumlar_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
            }
            if (!islemler) islemler = '<span class="text-muted">-</span>';

            dataTable.row.add([
                `<span style="border-left: 4px solid ${escHtml(renk)}; padding-left: 8px;">${escHtml(d.durumlar_adi)}</span>`,
                renkHtml,
                gorusme,
                lead,
                durum,
                formatDate(d.OlusturmaTarihi),
                islemler
            ]);
        });
        dataTable.draw();
    }

    function resetForm() {
        document.getElementById('durumForm').reset();
        document.getElementById('durum_id').value = '';
        document.getElementById('durumModalLabel').textContent = 'Yeni Durum Ekle';
        document.getElementById('durumlar_renk').value = '#6c757d';
        document.getElementById('renk_hex').textContent = '#6c757d';
    }

    function saveDurum() {
        const formData = new FormData(document.getElementById('durumForm'));
        formData.append('action', 'save');
        $.ajax({
            url: '', method: 'POST',
            data: formData, processData: false, contentType: false,
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    durumModal.hide();
                    loadDurumList();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            },
            error: function () { showToast('Kayıt sırasında hata oluştu', 'error'); }
        });
    }

    function editDurum(durumId) {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'get', durum_id: durumId },
            dataType: 'json',
            success: function (r) {
                if (r.success && r.data) {
                    const d = r.data;
                    document.getElementById('durum_id').value             = d.durumlar_id;
                    document.getElementById('durumlar_adi').value         = d.durumlar_adi || '';
                    document.getElementById('durumlar_renk').value        = d.durumlar_renk || '#6c757d';
                    document.getElementById('renk_hex').textContent       = d.durumlar_renk || '#6c757d';
                    document.getElementById('durumlar_gorusme').checked   = d.durumlar_gorusme == 1;
                    document.getElementById('durumlar_lead').checked      = d.durumlar_lead == 1;
                    document.getElementById('Durum').checked              = d.Durum == 1;
                    document.getElementById('durumModalLabel').textContent = 'Durum Düzenle';
                    durumModal.show();
                }
            },
            error: function () { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
        });
    }

    function deleteDurum(durumId) {
        confirmAction(
            'Bu durumu silmek istediğinize emin misiniz?',
            'Bu işlem geri alınamaz!',
            function () {
                $.ajax({
                    url: '', method: 'POST',
                    data: { action: 'delete', durum_id: durumId },
                    dataType: 'json',
                    success: function (r) {
                        if (r.success) {
                            showSuccess('Silindi!', r.message);
                            loadDurumList();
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
