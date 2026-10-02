<?php
/**
 * Admin Panel - Entegrasyon Logları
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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Entegrasyon Logları';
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

            case 'stats':
                $stats = [
                    'toplam'     => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonLoglari")['cnt'] ?? 0,
                    'basarili'   => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonLoglari WHERE EntegrasyonLoglari_durum = 'basarili'")['cnt'] ?? 0,
                    'basarisiz'  => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonLoglari WHERE EntegrasyonLoglari_durum = 'basarisiz'")['cnt'] ?? 0,
                    'bugun'      => $db->fetchOne("SELECT COUNT(*) as cnt FROM EntegrasyonLoglari WHERE CAST(OlusturmaTarihi AS DATE) = CAST(GETDATE() AS DATE)")['cnt'] ?? 0,
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
                break;

            case 'list':
                $kanalId    = (int)($_POST['kanal_id']    ?? 0);
                $durum      = trim($_POST['durum']        ?? '');
                $islemTipi  = trim($_POST['islem_tipi']   ?? '');
                $basTarih   = trim($_POST['bas_tarih']    ?? '');
                $bitTarih   = trim($_POST['bit_tarih']    ?? '');

                $where  = ["1=1"];
                $params = [];

                if ($kanalId) {
                    $where[]  = "l.EntegrasyonLoglari_Kanal_id = ?";
                    $params[] = $kanalId;
                }
                if ($durum !== '') {
                    $where[]  = "l.EntegrasyonLoglari_durum = ?";
                    $params[] = $durum;
                }
                if ($islemTipi !== '') {
                    $where[]  = "l.EntegrasyonLoglari_islem_tipi = ?";
                    $params[] = $islemTipi;
                }
                if ($basTarih) {
                    $where[]  = "CAST(l.OlusturmaTarihi AS DATE) >= ?";
                    $params[] = $basTarih;
                }
                if ($bitTarih) {
                    $where[]  = "CAST(l.OlusturmaTarihi AS DATE) <= ?";
                    $params[] = $bitTarih;
                }

                $whereClause = implode(' AND ', $where);
                $list = $db->fetchAll("
                    SELECT TOP 500
                        l.EntegrasyonLoglari_id,
                        l.EntegrasyonLoglari_islem_tipi,
                        l.EntegrasyonLoglari_durum,
                        l.EntegrasyonLoglari_alici,
                        LEFT(l.EntegrasyonLoglari_mesaj, 100) as EntegrasyonLoglari_mesaj_kisa,
                        l.EntegrasyonLoglari_hata,
                        CONVERT(VARCHAR(19), l.OlusturmaTarihi, 120) as OlusturmaTarihi,
                        k.EntegrasyonKanallari_adi,
                        e.Entegrasyonlar_adi,
                        e.Entegrasyonlar_ikon
                    FROM EntegrasyonLoglari l
                    LEFT JOIN EntegrasyonKanallari k ON l.EntegrasyonLoglari_Kanal_id = k.EntegrasyonKanallari_id
                    LEFT JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE $whereClause
                    ORDER BY l.EntegrasyonLoglari_id DESC
                ", $params);

                echo json_encode(['success' => true, 'data' => $list]);
                break;

            case 'get':
                $id  = (int)($_POST['log_id'] ?? 0);
                $row = $db->fetchOne("
                    SELECT
                        l.*,
                        k.EntegrasyonKanallari_adi,
                        e.Entegrasyonlar_adi,
                        e.Entegrasyonlar_ikon,
                        CONVERT(VARCHAR(19), l.OlusturmaTarihi, 120) as OlusturmaTarihi_str
                    FROM EntegrasyonLoglari l
                    LEFT JOIN EntegrasyonKanallari k ON l.EntegrasyonLoglari_Kanal_id = k.EntegrasyonKanallari_id
                    LEFT JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE l.EntegrasyonLoglari_id = ?
                ", [$id]);
                echo json_encode(['success' => true, 'data' => $row]);
                break;

            case 'temizle':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']); break;
                }
                $gun = (int)($_POST['gun'] ?? 30);
                if ($gun < 1) $gun = 1;
                $db->query("DELETE FROM EntegrasyonLoglari WHERE OlusturmaTarihi < DATEADD(DAY, -?, GETDATE())", [$gun]);
                echo json_encode(['success' => true, 'message' => "$gun günden eski loglar temizlendi"]);
                break;

            case 'kanallar':
                $list = $db->fetchAll("
                    SELECT
                        k.EntegrasyonKanallari_id,
                        k.EntegrasyonKanallari_adi,
                        e.Entegrasyonlar_adi
                    FROM EntegrasyonKanallari k
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE k.Durum = 1
                    ORDER BY e.Entegrasyonlar_adi, k.EntegrasyonKanallari_adi
                ");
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
        .durum-basarili   { background-color: #d4edda; color: #155724; padding: .2rem .5rem; border-radius: .25rem; font-size: .8rem; }
        .durum-basarisiz  { background-color: #f8d7da; color: #721c24; padding: .2rem .5rem; border-radius: .25rem; font-size: .8rem; }
        .islem-giden      { background-color: #cce5ff; color: #004085; padding: .2rem .5rem; border-radius: .25rem; font-size: .8rem; }
        .islem-gelen      { background-color: #fff3cd; color: #856404; padding: .2rem .5rem; border-radius: .25rem; font-size: .8rem; }
        .log-mesaj-kisa   { max-width: 240px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        pre.log-detail    { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 4px; padding: 10px; font-size: .8rem; max-height: 260px; overflow-y: auto; white-space: pre-wrap; word-break: break-all; }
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
                    <div class="col-md-3">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-journal-text"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Log</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-check-circle-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Başarılı</span>
                                <span class="info-box-number" id="stat-basarili">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-x-circle-fill"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Başarısız</span>
                                <span class="info-box-number" id="stat-basarisiz">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-info">
                            <span class="info-box-icon"><i class="bi bi-calendar-day"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bugün</span>
                                <span class="info-box-number" id="stat-bugun">0</span>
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
                                <div class="col-md-3">
                                    <label class="form-label">Kanal</label>
                                    <select class="form-select" id="filter_kanal" name="kanal_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="filter_durum" name="durum">
                                        <option value="">Tümü</option>
                                        <option value="basarili">Başarılı</option>
                                        <option value="basarisiz">Başarısız</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">İşlem Tipi</label>
                                    <select class="form-select" id="filter_islem" name="islem_tipi">
                                        <option value="">Tümü</option>
                                        <option value="giden">Giden</option>
                                        <option value="gelen">Gelen</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Başlangıç Tarihi</label>
                                    <input type="date" class="form-control" id="filter_bas" name="bas_tarih">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Bitiş Tarihi</label>
                                    <input type="date" class="form-control" id="filter_bit" name="bit_tarih">
                                </div>
                                <div class="col-md-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-search"></i> Filtrele
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="clearFilters">
                                        <i class="bi bi-x-circle"></i> Temizle
                                    </button>
                                    <?php if ($permissions['can_delete']): ?>
                                    <button type="button" class="btn btn-danger float-end" onclick="temizleModal()">
                                        <i class="bi bi-trash3"></i> Eski Logları Temizle
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Log Listesi -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-journal-text me-1"></i> Log Kayıtları <small class="text-muted">(Son 500)</small></h3>
                    </div>
                    <div class="card-body">
                        <table id="logTable" class="table table-bordered table-striped table-hover table-sm">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Entegrasyon / Kanal</th>
                                    <th>Tip</th>
                                    <th>Durum</th>
                                    <th>Alıcı</th>
                                    <th>Mesaj</th>
                                    <th>Tarih</th>
                                    <th>Detay</th>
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

<!-- Log Detay Modal -->
<div class="modal fade" id="logDetayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Log Detayı</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="logDetayBody">
                <!-- JS ile doldurulacak -->
            </div>
        </div>
    </div>
</div>

<!-- Temizle Modal -->
<div class="modal fade" id="temizleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-trash3"></i> Eski Logları Temizle</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Kaç günden eski loglar silinsin?</label>
                    <input type="number" class="form-control" id="temizle_gun" value="30" min="1" max="365">
                    <div class="form-text text-danger">Bu işlem geri alınamaz!</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                <button type="button" class="btn btn-danger" onclick="doTemizle()"><i class="bi bi-trash3"></i> Temizle</button>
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
    let dataTable;
    let logDetayModal, temizleModalObj;
    let currentFilters = {};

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
        logDetayModal  = new bootstrap.Modal(document.getElementById('logDetayModal'));
        temizleModalObj = new bootstrap.Modal(document.getElementById('temizleModal'));

        dataTable = $('#logTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order: [[0, 'desc']],
            columnDefs: [{ orderable: false, targets: [2, 3, 7] }],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]]
        });

        // Select2 filtreler
        $('#filter_kanal, #filter_durum, #filter_islem').select2({ theme: 'bootstrap-5', placeholder: 'Tümü', allowClear: true, width: '100%' });

        loadKanallar();
        loadStats();
        loadList();

        $('#filterForm').on('submit', function (e) {
            e.preventDefault();
            currentFilters = {
                kanal_id:   $('#filter_kanal').val()  || '',
                durum:      $('#filter_durum').val()  || '',
                islem_tipi: $('#filter_islem').val()  || '',
                bas_tarih:  $('#filter_bas').val()    || '',
                bit_tarih:  $('#filter_bit').val()    || '',
            };
            Object.keys(currentFilters).forEach(k => { if (currentFilters[k] === '') delete currentFilters[k]; });
            loadList();
            showToast('Filtre uygulandı', 'info');
        });

        $('#clearFilters').on('click', function () {
            $('#filterForm')[0].reset();
            $('#filter_kanal, #filter_durum, #filter_islem').val('').trigger('change.select2');
            currentFilters = {};
            loadList();
            showToast('Filtreler temizlendi', 'info');
        });
    });

    function loadKanallar() {
        $.post('', { action: 'kanallar' }, function (r) {
            if (!r.success) return;
            const sel = $('#filter_kanal');
            sel.find('option:not(:first)').remove();
            r.data.forEach(k => {
                sel.append(`<option value="${k.EntegrasyonKanallari_id}">${escHtml(k.Entegrasyonlar_adi)} → ${escHtml(k.EntegrasyonKanallari_adi)}</option>`);
            });
            sel.trigger('change.select2');
        });
    }

    function loadStats() {
        $.post('', { action: 'stats' }, function (r) {
            if (r.success) {
                $('#stat-toplam').text(r.data.toplam);
                $('#stat-basarili').text(r.data.basarili);
                $('#stat-basarisiz').text(r.data.basarisiz);
                $('#stat-bugun').text(r.data.bugun);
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
        data.forEach(function (d) {
            const durumHtml = d.EntegrasyonLoglari_durum === 'basarili'
                ? `<span class="durum-basarili"><i class="bi bi-check-circle"></i> Başarılı</span>`
                : `<span class="durum-basarisiz"><i class="bi bi-x-circle"></i> Başarısız</span>`;

            const tipHtml = d.EntegrasyonLoglari_islem_tipi === 'giden'
                ? `<span class="islem-giden"><i class="bi bi-arrow-up-right"></i> Giden</span>`
                : `<span class="islem-gelen"><i class="bi bi-arrow-down-left"></i> Gelen</span>`;

            const kanalHtml = `<small><i class="${escHtml(d.Entegrasyonlar_ikon || 'bi bi-plug')} me-1"></i>${escHtml(d.Entegrasyonlar_adi)}<br><span class="text-muted">${escHtml(d.EntegrasyonKanallari_adi)}</span></small>`;

            const mesajHtml = `<span class="log-mesaj-kisa" title="${escHtml(d.EntegrasyonLoglari_mesaj_kisa)}">${escHtml(d.EntegrasyonLoglari_mesaj_kisa)}</span>`;

            const detayBtn = `<button class="btn btn-sm btn-outline-info" onclick="showDetay(${d.EntegrasyonLoglari_id})" title="Detay"><i class="bi bi-eye"></i></button>`;

            dataTable.row.add([
                d.EntegrasyonLoglari_id,
                kanalHtml,
                tipHtml,
                durumHtml,
                escHtml(d.EntegrasyonLoglari_alici),
                mesajHtml,
                formatDate(d.OlusturmaTarihi),
                detayBtn
            ]);
        });
        dataTable.draw();
    }

    function showDetay(id) {
        $.post('', { action: 'get', log_id: id }, function (r) {
            if (!r.success || !r.data) { showToast('Log bulunamadı', 'error'); return; }
            const d = r.data;

            const durumCls = d.EntegrasyonLoglari_durum === 'basarili' ? 'success' : 'danger';
            const tipLabel = d.EntegrasyonLoglari_islem_tipi === 'giden' ? 'Giden' : 'Gelen';

            let html = `
            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <strong>Entegrasyon:</strong><br>
                    <i class="${escHtml(d.Entegrasyonlar_ikon || 'bi bi-plug')} me-1"></i>${escHtml(d.Entegrasyonlar_adi)}
                    &nbsp;/&nbsp; ${escHtml(d.EntegrasyonKanallari_adi)}
                </div>
                <div class="col-sm-3">
                    <strong>İşlem Tipi:</strong><br>
                    <span class="islem-${escHtml(d.EntegrasyonLoglari_islem_tipi)}">${escHtml(tipLabel)}</span>
                </div>
                <div class="col-sm-3">
                    <strong>Durum:</strong><br>
                    <span class="badge bg-${durumCls}">${escHtml(d.EntegrasyonLoglari_durum)}</span>
                </div>
                <div class="col-sm-6">
                    <strong>Alıcı:</strong><br>${escHtml(d.EntegrasyonLoglari_alici)}
                </div>
                <div class="col-sm-6">
                    <strong>Tarih:</strong><br>${escHtml(d.OlusturmaTarihi_str)}
                </div>
            </div>`;

            if (d.EntegrasyonLoglari_mesaj) {
                html += `<strong>Mesaj:</strong><pre class="log-detail">${escHtml(d.EntegrasyonLoglari_mesaj)}</pre>`;
            }
            if (d.EntegrasyonLoglari_hata) {
                html += `<strong class="text-danger">Hata:</strong><pre class="log-detail border-danger">${escHtml(d.EntegrasyonLoglari_hata)}</pre>`;
            }
            if (d.EntegrasyonLoglari_meta) {
                let meta = d.EntegrasyonLoglari_meta;
                try { meta = JSON.stringify(JSON.parse(meta), null, 2); } catch(e) {}
                html += `<strong>API Yanıtı (meta):</strong><pre class="log-detail">${escHtml(meta)}</pre>`;
            }

            document.getElementById('logDetayBody').innerHTML = html;
            logDetayModal.show();
        });
    }

    function temizleModal() {
        temizleModalObj.show();
    }

    function doTemizle() {
        const gun = parseInt(document.getElementById('temizle_gun').value) || 30;
        $.post('', { action: 'temizle', gun: gun }, function (r) {
            showToast(r.message, r.success ? 'success' : 'error');
            if (r.success) {
                temizleModalObj.hide();
                loadStats();
                loadList();
            }
        });
    }
</script>
</body>
</html>
