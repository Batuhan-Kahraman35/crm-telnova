<?php
/**
 * Admin Panel - Ürün Kategorileri Yönetimi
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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Ürün Kategorileri';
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
                $search = $_POST['search'] ?? '';
                $status = $_POST['status'] ?? '';

                $whereConditions = ["1=1"];
                $params = [];

                if ($search) {
                    $whereConditions[] = "k.UrunKategorileri_adi LIKE ?";
                    $params[] = "%$search%";
                }
                if ($status !== '') {
                    $whereConditions[] = "k.Durum = ?";
                    $params[] = $status;
                }

                $whereClause = implode(" AND ", $whereConditions);
                $list = $db->fetchAll("
                    SELECT
                        k.UrunKategorileri_id,
                        k.UrunKategorileri_adi,
                        k.UrunKategorileri_renk,
                        k.UrunKategorileri_ikon,
                        k.Durum,
                        CONVERT(VARCHAR(19), k.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        ko.kullanici_ad + ' ' + ko.kullanici_soyad as OlusturanAd
                    FROM UrunKategorileri k
                    LEFT JOIN kullanicilar ko ON k.OlusturanKullanici = ko.kullanici_id
                    WHERE $whereClause
                    ORDER BY k.UrunKategorileri_adi
                ", $params);

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $id = (int)($_POST['kategori_id'] ?? 0);
                $row = $db->fetchOne("SELECT * FROM UrunKategorileri WHERE UrunKategorileri_id = ?", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            case 'save':
                $id = (int)($_POST['kategori_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $adi = trim($_POST['UrunKategorileri_adi'] ?? '');
                if (!$adi) {
                    echo json_encode(['success' => false, 'message' => 'Kategori adı zorunludur!']); break;
                }

                $renk = $_POST['UrunKategorileri_renk'] ?? '#6c757d';
                if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) {
                    $renk = '#6c757d';
                }

                $ikon = trim($_POST['UrunKategorileri_ikon'] ?? 'bi-tag');
                if (!$ikon) $ikon = 'bi-tag';

                $data = [
                    'UrunKategorileri_adi'  => $adi,
                    'UrunKategorileri_renk' => $renk,
                    'UrunKategorileri_ikon' => $ikon,
                    'Durum'                 => isset($_POST['Durum']) ? 1 : 0,
                ];

                if ($id > 0) {
                    $data['GuncellemeTarihi']     = date('Y-m-d H:i:s');
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $result = $db->update('UrunKategorileri', $data, ['UrunKategorileri_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kategori başarıyla güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']      = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici']   = $user['kullanici_id'];
                    $data['GuncellemeTarihi']     = date('Y-m-d H:i:s');
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('UrunKategorileri', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kategori başarıyla eklendi' : 'Ekleme hatası']);
                }
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }

                $id = (int)($_POST['kategori_id'] ?? 0);
                $result = $db->delete('UrunKategorileri', ['UrunKategorileri_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Kategori başarıyla silindi' : 'Silme hatası']);
                break;

            case 'stats':
                $stats = [
                    'toplam' => $db->fetchOne("SELECT COUNT(*) as cnt FROM UrunKategorileri")['cnt'] ?? 0,
                    'aktif'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM UrunKategorileri WHERE Durum = 1")['cnt'] ?? 0,
                    'pasif'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM UrunKategorileri WHERE Durum = 0")['cnt'] ?? 0,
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

        .ikon-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(42px, 1fr));
            gap: 4px;
            max-height: 220px;
            overflow-y: auto;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            padding: 6px;
        }
        .ikon-item {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            cursor: pointer;
            font-size: 1.1rem;
            transition: all .15s;
        }
        .ikon-item:hover  { background: #e9ecef; border-color: #adb5bd; }
        .ikon-item.active { background: #0d6efd; color: #fff; border-color: #0d6efd; }
        .ikon-preview-wrap { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
        .ikon-preview-box  { font-size: 1.5rem; width: 40px; text-align: center; }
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
                    <div class="col-md-4">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-grid"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Kategori</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-x-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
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
                                <div class="col-md-5">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" name="search" id="filter_search" placeholder="Kategori adı...">
                                </div>
                                <div class="col-md-3">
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

                <!-- Kategori Listesi -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-grid me-1"></i> Kategori Listesi</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#kategoriModal" onclick="resetForm()">
                                <i class="bi bi-plus-circle"></i> Yeni Kategori Ekle
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="kategoriTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Kategori Adı</th>
                                    <th>İkon</th>
                                    <th>Renk</th>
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

<!-- Kategori Modal -->
<div class="modal fade" id="kategoriModal" tabindex="-1" aria-labelledby="kategoriModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="kategoriModalLabel">Yeni Kategori Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="kategoriForm">
                <div class="modal-body">
                    <input type="hidden" id="kategori_id" name="kategori_id" value="">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="UrunKategorileri_adi" class="form-label">Kategori Adı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="UrunKategorileri_adi" name="UrunKategorileri_adi" required>
                        </div>
                        <div class="col-md-3">
                            <label for="UrunKategorileri_renk" class="form-label">Renk</label>
                            <div class="d-flex align-items-center gap-2">
                                <input type="color" class="form-control form-control-color" id="UrunKategorileri_renk" name="UrunKategorileri_renk" value="#6c757d">
                                <span id="renk_hex" class="text-muted font-monospace small">#6c757d</span>
                            </div>
                        </div>
                        <div class="col-md-3 d-flex align-items-end">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="Durum" name="Durum" checked>
                                <label class="form-check-label" for="Durum">Aktif</label>
                            </div>
                        </div>

                        <!-- İkon Seçici -->
                        <div class="col-12">
                            <label class="form-label">İkon</label>
                            <input type="hidden" id="UrunKategorileri_ikon" name="UrunKategorileri_ikon" value="bi-tag">

                            <div class="ikon-preview-wrap">
                                <div class="ikon-preview-box">
                                    <i id="ikon_onizleme" class="bi bi-tag"></i>
                                </div>
                                <input type="text" class="form-control form-control-sm w-auto" id="ikon_arama" placeholder="İkon ara... (örn: phone, wifi)">
                            </div>

                            <div class="ikon-grid" id="ikonGrid">
                                <!-- JS ile doldurulacak -->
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
    let kategoriModal, dataTable;
    let currentFilters = {};

    // Yaygın Bootstrap ikonları
    const ikonListesi = [
        'bi-tag','bi-tags','bi-grid','bi-grid-3x3','bi-list','bi-layers',
        'bi-wifi','bi-wifi-1','bi-wifi-2','bi-router','bi-modem',
        'bi-phone','bi-phone-fill','bi-phone-vibrate','bi-mobile',
        'bi-telephone','bi-telephone-fill','bi-telephone-inbound','bi-telephone-outbound',
        'bi-hdd-network','bi-hdd-network-fill','bi-diagram-3','bi-diagram-2',
        'bi-cpu','bi-cpu-fill','bi-server','bi-pc-display',
        'bi-envelope','bi-envelope-fill','bi-envelope-at','bi-mailbox',
        'bi-broadcast','bi-broadcast-pin','bi-reception-4','bi-signal',
        'bi-globe','bi-globe2','bi-cloud','bi-cloud-fill',
        'bi-lightning','bi-lightning-fill','bi-activity','bi-graph-up',
        'bi-gear','bi-gear-fill','bi-tools','bi-wrench',
        'bi-shield','bi-shield-fill','bi-lock','bi-key',
        'bi-house','bi-building','bi-buildings','bi-shop',
        'bi-person','bi-people','bi-person-badge','bi-headset',
        'bi-box','bi-boxes','bi-archive','bi-collection',
        'bi-star','bi-heart','bi-bookmark','bi-flag',
        'bi-check-circle','bi-exclamation-circle','bi-info-circle','bi-question-circle'
    ];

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

    function renderIkonGrid(filtre) {
        const grid = document.getElementById('ikonGrid');
        const secili = document.getElementById('UrunKategorileri_ikon').value || 'bi-tag';
        const liste = filtre
            ? ikonListesi.filter(i => i.includes(filtre.toLowerCase()))
            : ikonListesi;

        grid.innerHTML = liste.map(ikon => `
            <div class="ikon-item ${ikon === secili ? 'active' : ''}" title="${ikon}" onclick="secIkon('${ikon}')">
                <i class="bi ${ikon}"></i>
            </div>
        `).join('');
    }

    function secIkon(ikon) {
        document.getElementById('UrunKategorileri_ikon').value = ikon;
        document.getElementById('ikon_onizleme').className = 'bi ' + ikon;
        renderIkonGrid(document.getElementById('ikon_arama').value);
    }

    $(document).ready(function () {
        kategoriModal = new bootstrap.Modal(document.getElementById('kategoriModal'));

        renderIkonGrid('');

        dataTable = $('#kategoriTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[0, 'asc']],
            columnDefs: [{ orderable: false, targets: [1, 2, 5] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Tümü']]
        });

        $('#filter_status').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

        loadStats();
        loadList();

        $('#UrunKategorileri_renk').on('input', function () {
            $('#renk_hex').text(this.value);
        });

        $('#ikon_arama').on('input', function () {
            renderIkonGrid(this.value);
        });

        $('#kategoriForm').on('submit', function (e) { e.preventDefault(); saveKategori(); });

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                search: $('#filter_search').val(),
                status: $('#filter_status').val()
            };
            Object.keys(currentFilters).forEach(k => { if (currentFilters[k] === '') delete currentFilters[k]; });
            loadList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_status').val('').trigger('change.select2');
            currentFilters = {};
            loadList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (r.success) {
                $('#stat-toplam').text(r.data.toplam);
                $('#stat-aktif').text(r.data.aktif);
                $('#stat-pasif').text(r.data.pasif);
            }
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
            error: function () { showToast('Sunucu hatası oluştu', 'error'); }
        });
    }

    function renderTable(data) {
        dataTable.clear();
        data.forEach(d => {
            const renk = d.UrunKategorileri_renk || '#6c757d';
            const ikon = d.UrunKategorileri_ikon || 'bi-tag';

            const ikonHtml = `<span class="badge" style="background:${escHtml(renk)};font-size:0.85rem;padding:0.4rem 0.6rem;">
                <i class="bi ${escHtml(ikon)} me-1"></i>${escHtml(d.UrunKategorileri_adi)}
            </span>`;

            const renkHtml = `<span class="renk-onizleme me-1" style="background:${escHtml(renk)}"></span>
                <span class="font-monospace small">${escHtml(renk)}</span>`;

            const durum = d.Durum
                ? '<span class="status-badge status-active">Aktif</span>'
                : '<span class="status-badge status-inactive">Pasif</span>';

            let islemler = '';
            if (permissions.canEdit) {
                islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editKategori(${d.UrunKategorileri_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
            }
            if (permissions.canDelete) {
                islemler += `<button class="btn btn-sm btn-danger" onclick="deleteKategori(${d.UrunKategorileri_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
            }
            if (!islemler) islemler = '<span class="text-muted">-</span>';

            dataTable.row.add([
                ikonHtml,
                `<i class="bi ${escHtml(ikon)} fs-5" style="color:${escHtml(renk)}"></i> <code class="small">${escHtml(ikon)}</code>`,
                renkHtml,
                durum,
                formatDate(d.OlusturmaTarihi),
                islemler
            ]);
        });
        dataTable.draw();
    }

    function resetForm() {
        document.getElementById('kategoriForm').reset();
        document.getElementById('kategori_id').value = '';
        document.getElementById('kategoriModalLabel').textContent = 'Yeni Kategori Ekle';
        document.getElementById('UrunKategorileri_renk').value = '#6c757d';
        document.getElementById('renk_hex').textContent = '#6c757d';
        document.getElementById('UrunKategorileri_ikon').value = 'bi-tag';
        document.getElementById('ikon_onizleme').className = 'bi bi-tag';
        document.getElementById('ikon_arama').value = '';
        renderIkonGrid('');
    }

    function saveKategori() {
        const formData = new FormData(document.getElementById('kategoriForm'));
        formData.append('action', 'save');
        $.ajax({
            url: '', method: 'POST',
            data: formData, processData: false, contentType: false,
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    kategoriModal.hide();
                    loadList();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            },
            error: function () { showToast('Kayıt sırasında hata oluştu', 'error'); }
        });
    }

    function editKategori(id) {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'get', kategori_id: id },
            dataType: 'json',
            success: function (r) {
                if (r.success && r.data) {
                    const d = r.data;
                    document.getElementById('kategori_id').value              = d.UrunKategorileri_id;
                    document.getElementById('UrunKategorileri_adi').value     = d.UrunKategorileri_adi || '';
                    document.getElementById('UrunKategorileri_renk').value    = d.UrunKategorileri_renk || '#6c757d';
                    document.getElementById('renk_hex').textContent           = d.UrunKategorileri_renk || '#6c757d';
                    document.getElementById('UrunKategorileri_ikon').value    = d.UrunKategorileri_ikon || 'bi-tag';
                    document.getElementById('ikon_onizleme').className        = 'bi ' + (d.UrunKategorileri_ikon || 'bi-tag');
                    document.getElementById('Durum').checked                  = d.Durum == 1;
                    document.getElementById('ikon_arama').value               = '';
                    document.getElementById('kategoriModalLabel').textContent  = 'Kategori Düzenle';
                    renderIkonGrid('');
                    kategoriModal.show();
                }
            },
            error: function () { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
        });
    }

    function deleteKategori(id) {
        confirmAction(
            'Bu kategoriyi silmek istediğinize emin misiniz?',
            'Bu işlem geri alınamaz!',
            function () {
                $.ajax({
                    url: '', method: 'POST',
                    data: { action: 'delete', kategori_id: id },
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
