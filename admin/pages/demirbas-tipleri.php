<?php
/**
 * Admin Panel - Demirbaş Tipleri Yönetimi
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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Demirbaş Tipleri';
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
                    'toplam' => $db->fetchOne("SELECT COUNT(*) as cnt FROM DemirbasTipleri")['cnt'] ?? 0,
                    'aktif'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM DemirbasTipleri WHERE Durum = 1")['cnt'] ?? 0,
                    'pasif'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM DemirbasTipleri WHERE Durum = 0")['cnt'] ?? 0,
                    'kullanimda' => $db->fetchOne("SELECT COUNT(DISTINCT DemirbasLar_tip_id) as cnt FROM DemirbasLar WHERE Durum = 1")['cnt'] ?? 0,
                ]]);
                break;

            case 'list':
                $search = trim($_POST['search'] ?? '');
                $durum  = $_POST['durum'] ?? '';

                $where  = ["1=1"];
                $params = [];

                if ($search) {
                    $where[]  = "(t.DemirbasTipleri_adi LIKE ? OR t.DemirbasTipleri_kimlik_adi LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if ($durum !== '') {
                    $where[]  = "t.Durum = ?";
                    $params[] = $durum;
                }

                $list = $db->fetchAll("
                    SELECT
                        t.DemirbasTipleri_id,
                        t.DemirbasTipleri_adi,
                        t.DemirbasTipleri_kimlik_adi,
                        t.DemirbasTipleri_ikon,
                        t.Durum,
                        CONVERT(VARCHAR(19), t.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        (SELECT COUNT(*) FROM DemirbasLar d WHERE d.DemirbasLar_tip_id = t.DemirbasTipleri_id AND d.Durum = 1) as demirbas_sayisi
                    FROM DemirbasTipleri t
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY t.DemirbasTipleri_adi
                ", $params);

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $id  = (int)($_POST['tip_id'] ?? 0);
                $row = $db->fetchOne("SELECT * FROM DemirbasTipleri WHERE DemirbasTipleri_id = ?", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            case 'save':
                $id = (int)($_POST['tip_id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']); break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']); break;
                }

                $adi        = trim($_POST['DemirbasTipleri_adi']        ?? '');
                $kimlikAdi  = trim($_POST['DemirbasTipleri_kimlik_adi'] ?? '');
                $ikon       = trim($_POST['DemirbasTipleri_ikon']       ?? 'bi bi-box');
                $durum      = isset($_POST['Durum']) ? 1 : 0;

                if (!$adi || !$kimlikAdi) {
                    echo json_encode(['success' => false, 'message' => 'Tip adı ve kimlik alanı adı zorunludur!']); break;
                }

                $data = [
                    'DemirbasTipleri_adi'        => $adi,
                    'DemirbasTipleri_kimlik_adi' => $kimlikAdi,
                    'DemirbasTipleri_ikon'       => $ikon ?: 'bi bi-box',
                    'Durum'                      => $durum,
                    'GuncellemeTarihi'           => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'       => $user['kullanici_id'],
                ];

                if ($id > 0) {
                    $result = $db->update('DemirbasTipleri', $data, ['DemirbasTipleri_id' => $id]);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Tip güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi']    = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $result = $db->insert('DemirbasTipleri', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Tip eklendi' : 'Ekleme hatası']);
                }
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }

                $id = (int)($_POST['tip_id'] ?? 0);

                $kullanimda = $db->fetchOne(
                    "SELECT COUNT(*) as cnt FROM DemirbasLar WHERE DemirbasLar_tip_id = ?",
                    [$id]
                )['cnt'] ?? 0;

                if ($kullanimda > 0) {
                    echo json_encode(['success' => false, 'message' => "Bu tipe ait $kullanimda demirbaş kaydı var, silinemez!"]); break;
                }

                $result = $db->delete('DemirbasTipleri', ['DemirbasTipleri_id' => $id]);
                echo json_encode(['success' => (bool)$result, 'message' => $result ? 'Tip silindi' : 'Silme hatası']);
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
        .ikon-onizleme   { font-size: 1.5rem; width: 40px; display: inline-block; text-align: center; }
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
                            <span class="info-box-icon"><i class="bi bi-grid"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Tip</span>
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
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-x-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-info">
                            <span class="info-box-icon"><i class="bi bi-box-seam"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Kullanımda</span>
                                <span class="info-box-number" id="stat-kullanimda">0</span>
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
                                <div class="col-md-5">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" id="filter_search" name="search" placeholder="Tip adı veya kimlik alanı...">
                                </div>
                                <div class="col-md-3">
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
                        <h3 class="card-title"><i class="bi bi-grid me-1"></i> Demirbaş Tipleri</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#tipModal" onclick="resetForm()">
                                <i class="bi bi-plus-circle"></i> Yeni Tip Ekle
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="tipTable" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Tip Adı</th>
                                    <th>Kimlik Alanı</th>
                                    <th>İkon</th>
                                    <th>Demirbaş</th>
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

<!-- Modal -->
<div class="modal fade" id="tipModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="tipModalLabel">Yeni Tip Ekle</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="tipForm">
                <div class="modal-body">
                    <input type="hidden" id="tip_id" name="tip_id" value="">

                    <div class="mb-3">
                        <label for="DemirbasTipleri_adi" class="form-label">Tip Adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="DemirbasTipleri_adi" name="DemirbasTipleri_adi" placeholder="Örn: Araç, Telefon, Notebook..." required>
                    </div>

                    <div class="mb-3">
                        <label for="DemirbasTipleri_kimlik_adi" class="form-label">Kimlik Alanı Adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="DemirbasTipleri_kimlik_adi" name="DemirbasTipleri_kimlik_adi" placeholder="Örn: Plaka, IMEI, Seri No, Telefon No..." required>
                        <div class="form-text">Demirbaş formunda bu tipe özgü tanımlayıcı alanın etiketi olarak görünür.</div>
                    </div>

                    <div class="mb-3">
                        <label for="DemirbasTipleri_ikon" class="form-label">Bootstrap Icon Sınıfı</label>
                        <div class="input-group">
                            <span class="input-group-text"><i id="ikonOnizleme" class="bi bi-box"></i></span>
                            <input type="text" class="form-control" id="DemirbasTipleri_ikon" name="DemirbasTipleri_ikon" placeholder="bi bi-box" value="bi bi-box">
                        </div>
                        <div class="form-text">
                            Örnekler: <code>bi bi-car-front</code>, <code>bi bi-phone</code>, <code>bi bi-laptop</code>, <code>bi bi-sim</code>, <code>bi bi-box</code>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="Durum" name="Durum" checked>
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
    let tipModal, dataTable;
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
        if (!str && str !== 0) return '-';
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    $(document).ready(function () {
        tipModal = new bootstrap.Modal(document.getElementById('tipModal'));

        dataTable = $('#tipTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[0, 'asc']],
            columnDefs: [{ orderable: false, targets: [2, 6] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Tümü']]
        });

        $('#filter_durum').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

        // İkon önizleme
        $('#DemirbasTipleri_ikon').on('input', function () {
            const val = $(this).val().trim();
            $('#ikonOnizleme').attr('class', val || 'bi bi-box');
        });

        loadStats();
        loadList();

        $('#tipForm').on('submit', function (e) { e.preventDefault(); saveTip(); });

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                search: $('#filter_search').val(),
                durum:  $('#filter_durum').val()
            };
            Object.keys(currentFilters).forEach(k => { if (currentFilters[k] === '') delete currentFilters[k]; });
            loadList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_durum').val('').trigger('change.select2');
            currentFilters = {};
            loadList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (!r.success) return;
            $('#stat-toplam').text(r.data.toplam);
            $('#stat-aktif').text(r.data.aktif);
            $('#stat-pasif').text(r.data.pasif);
            $('#stat-kullanimda').text(r.data.kullanimda);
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
            const ikon     = d.DemirbasTipleri_ikon || 'bi bi-box';
            const ikonHtml = `<i class="${escHtml(ikon)} ikon-onizleme"></i>`;

            const durum = d.Durum == 1
                ? '<span class="status-badge status-active">Aktif</span>'
                : '<span class="status-badge status-inactive">Pasif</span>';

            const demirbas = d.demirbas_sayisi > 0
                ? `<span class="badge bg-primary">${d.demirbas_sayisi}</span>`
                : '<span class="badge bg-secondary">0</span>';

            let islemler = '';
            if (permissions.canEdit) {
                islemler += `<button class="btn btn-sm btn-warning me-1" onclick="editTip(${d.DemirbasTipleri_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
            }
            if (permissions.canDelete) {
                islemler += `<button class="btn btn-sm btn-danger" onclick="deleteTip(${d.DemirbasTipleri_id}, ${d.demirbas_sayisi})" title="Sil"><i class="bi bi-trash"></i></button>`;
            }
            if (!islemler) islemler = '<span class="text-muted">-</span>';

            dataTable.row.add([
                escHtml(d.DemirbasTipleri_adi),
                `<span class="badge bg-secondary">${escHtml(d.DemirbasTipleri_kimlik_adi)}</span>`,
                `${ikonHtml} <small class="text-muted font-monospace">${escHtml(ikon)}</small>`,
                demirbas,
                durum,
                formatDate(d.OlusturmaTarihi),
                islemler
            ]);
        });
        dataTable.draw();
    }

    function resetForm() {
        document.getElementById('tipForm').reset();
        document.getElementById('tip_id').value = '';
        document.getElementById('DemirbasTipleri_ikon').value = 'bi bi-box';
        document.getElementById('ikonOnizleme').className = 'bi bi-box';
        document.getElementById('tipModalLabel').textContent = 'Yeni Tip Ekle';
        document.getElementById('Durum').checked = true;
    }

    function saveTip() {
        const formData = new FormData(document.getElementById('tipForm'));
        formData.append('action', 'save');
        $.ajax({
            url: '', method: 'POST',
            data: formData, processData: false, contentType: false,
            dataType: 'json',
            success: function (r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    tipModal.hide();
                    loadList();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            },
            error: function () { showToast('Kayıt sırasında hata oluştu', 'error'); }
        });
    }

    function editTip(id) {
        $.ajax({
            url: '', method: 'POST',
            data: { action: 'get', tip_id: id },
            dataType: 'json',
            success: function (r) {
                if (r.success && r.data) {
                    const d = r.data;
                    document.getElementById('tip_id').value                      = d.DemirbasTipleri_id;
                    document.getElementById('DemirbasTipleri_adi').value         = d.DemirbasTipleri_adi || '';
                    document.getElementById('DemirbasTipleri_kimlik_adi').value  = d.DemirbasTipleri_kimlik_adi || '';
                    document.getElementById('DemirbasTipleri_ikon').value        = d.DemirbasTipleri_ikon || 'bi bi-box';
                    document.getElementById('ikonOnizleme').className            = d.DemirbasTipleri_ikon || 'bi bi-box';
                    document.getElementById('Durum').checked                     = d.Durum == 1;
                    document.getElementById('tipModalLabel').textContent         = 'Tip Düzenle';
                    tipModal.show();
                }
            },
            error: function () { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
        });
    }

    function deleteTip(id, demirbasSayisi) {
        if (demirbasSayisi > 0) {
            showToast(`Bu tipe ait ${demirbasSayisi} demirbaş kaydı var, silinemez!`, 'warning');
            return;
        }
        confirmAction(
            'Bu tipi silmek istediğinize emin misiniz?',
            'Bu işlem geri alınamaz!',
            function () {
                $.ajax({
                    url: '', method: 'POST',
                    data: { action: 'delete', tip_id: id },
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
