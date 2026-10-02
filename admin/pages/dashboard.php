<?php
/**
 * Admin Panel - Default Dashboard
 * Departmana özel dashboard tanımlanmamışsa bu sayfa gösterilir
 * NOT: Bu dosya anasayfa.php tarafından include edilir, doğrudan çağrılmaz!
 */

/** @var Database $db */ /** @var array $user */
// $user ve $db değişkenleri anasayfa.php'den geliyor

// Departman 10 için kısıtlar: sadece kendi kayıtları
$departmanKisitAktif = ((int)($user['departman_id'] ?? 0) === 10);
$teklifKendiWhere = '';
$teklifKendiParams = [];
$cariKendiWhere = '';
$cariKendiParams = [];

if ($departmanKisitAktif) {
    $kullaniciId = (int)($user['kullanici_id'] ?? 0);

    $teklifKendiWhere = ' AND t.Teklifler_hazirlayan_id = ?';
    $teklifKendiParams[] = $kullaniciId;

    $cariKendiWhere = ' AND c.cari_olusturan_kullanici = ?';
    $cariKendiParams[] = $kullaniciId;
}

// Site ayarlarını çek
$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title, site_ayarlari_favicon_url FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle   = $siteAyarlari['site_ayarlari_site_title'] ?? 'Portal';
$faviconUrl  = $siteAyarlari['site_ayarlari_favicon_url'] ?? null;

// AJAX İşlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';
    
    try {
        switch ($action) {
            case 'ksy_infobox':
                // Seçili ay/yıl (boşsa içinde bulunulan ay). Güvenlik için int'e zorla ve aralık doğrula.
                $secilenYil = isset($_POST['yil']) ? (int)$_POST['yil'] : (int)date('Y');
                $secilenAy  = isset($_POST['ay'])  ? (int)$_POST['ay']  : (int)date('n');
                if ($secilenAy < 1 || $secilenAy > 12)          $secilenAy  = (int)date('n');
                if ($secilenYil < 2000 || $secilenYil > 2100)    $secilenYil = (int)date('Y');

                $rows = $db->fetchAll("
                    SELECT
                        ISNULL(g.IsletmeGorusmeleri_Durum_id, 0)          AS DurumId,
                        ISNULL(d.durumlar_adi,  N'Belirtilmemiş')          AS DurumAdi,
                        ISNULL(d.durumlar_renk, '#6c757d')                 AS DurumRenk,
                        ksy.kullanici_ad + ' ' + ksy.kullanici_soyad       AS PersonelAdi,
                        COUNT(*) AS Adet
                    FROM IsletmeGorusmeleri g
                    INNER JOIN Kullanicilar ksy ON g.IsletmeGorusmeleri_KSY_id = ksy.kullanici_id
                    LEFT  JOIN tanim_durumlar d  ON d.durumlar_id = g.IsletmeGorusmeleri_Durum_id
                                                AND d.Durum = 1
                                                AND d.durumlar_gorusme = 1
                    WHERE g.Durum = 1
                      AND g.IsletmeGorusmeleri_KSY_id IS NOT NULL
                      AND YEAR(g.IsletmeGorusmeleri_GorusmeTarihi)  = ?
                      AND MONTH(g.IsletmeGorusmeleri_GorusmeTarihi) = ?
                    GROUP BY g.IsletmeGorusmeleri_Durum_id, d.durumlar_id, d.durumlar_adi, d.durumlar_renk,
                             g.IsletmeGorusmeleri_KSY_id, ksy.kullanici_ad, ksy.kullanici_soyad
                    ORDER BY DurumId, Adet DESC
                ", [$secilenYil, $secilenAy]);
                // Durumlara göre grupla
                $grouped = [];
                foreach ($rows as $row) {
                    $dId = (int)$row['DurumId'];
                    if (!isset($grouped[$dId])) {
                        $grouped[$dId] = [
                            'DurumId'    => $dId,
                            'DurumAdi'   => $row['DurumAdi'],
                            'DurumRenk'  => $row['DurumRenk'],
                            'Personeller' => []
                        ];
                    }
                    $grouped[$dId]['Personeller'][] = [
                        'PersonelAdi' => $row['PersonelAdi'],
                        'Adet'        => (int)$row['Adet']
                    ];
                }
                echo json_encode(['success' => true, 'data' => array_values($grouped)]);
                break;

            case 'ksy_aylar':
                // Görüşme kaydı olan ay/yıl kombinasyonlarını çek (dropdown için, en yeni önce)
                $aylar = $db->fetchAll("
                    SELECT DISTINCT
                        YEAR(g.IsletmeGorusmeleri_GorusmeTarihi)  AS Yil,
                        MONTH(g.IsletmeGorusmeleri_GorusmeTarihi) AS Ay
                    FROM IsletmeGorusmeleri g
                    WHERE g.Durum = 1
                      AND g.IsletmeGorusmeleri_KSY_id IS NOT NULL
                      AND g.IsletmeGorusmeleri_GorusmeTarihi IS NOT NULL
                    ORDER BY Yil DESC, Ay DESC
                ");
                echo json_encode(['success' => true, 'data' => $aylar]);
                break;

            case 'bugun_ksy':
                $data = $db->fetchAll("
                    SELECT
                        ksy.kullanici_ad + ' ' + ksy.kullanici_soyad AS PersonelAdi,
                        COUNT(*) AS Adet,
                        ISNULL(ai.IlceAdi, '-') AS Bolge
                    FROM IsletmeGorusmeleri g
                    LEFT JOIN Kullanicilar ksy ON g.IsletmeGorusmeleri_KSY_id = ksy.kullanici_id
                    LEFT JOIN Adres_Ilceler ai ON g.IsletmeGorusmeleri_Ilce_id = ai.ilceId
                    WHERE g.Durum = 1
                      AND CAST(g.IsletmeGorusmeleri_GorusmeTarihi AS DATE) = CAST(GETDATE() AS DATE)
                      AND g.IsletmeGorusmeleri_KSY_id IS NOT NULL
                    GROUP BY g.IsletmeGorusmeleri_KSY_id, ksy.kullanici_ad, ksy.kullanici_soyad,
                             g.IsletmeGorusmeleri_Ilce_id, ai.IlceAdi
                    ORDER BY Adet DESC, PersonelAdi
                ");
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            case 'son_isletmeler':
                $data = $db->fetchAll("
                    SELECT TOP 10
                        c.Cariler_id,
                        c.Cariler_Unvan,
                        c.Cariler_AdSoyad,
                        ISNULL(ai.IlceAdi, '-') AS IlceAdi,
                        ISNULL(k.kullanici_ad + ' ' + k.kullanici_soyad, '-') AS EkleyenAdi,
                        CONVERT(VARCHAR(16), c.OlusturmaTarihi, 120) AS OlusturmaTarihi
                    FROM Cariler c
                    LEFT JOIN Adres_Ilceler ai ON ai.ilceId = c.Cariler_Ilce_id
                    LEFT JOIN Kullanicilar k ON k.kullanici_id = c.OlusturanKullanici
                    WHERE c.Durum = 1
                    ORDER BY c.OlusturmaTarihi DESC
                ");
                echo json_encode(['success' => true, 'data' => $data]);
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
    <title>Ana Sayfa - <?= htmlspecialchars($siteTitle) ?></title>
    <?php if ($faviconUrl): ?>
    <link rel="icon" type="image/x-icon" href="<?= htmlspecialchars($faviconUrl) ?>">
    <?php endif; ?>
    
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/admin/assets/css/adminlte.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/custom.css">
    <style>
        .dashboard-card { transition: transform 0.2s, box-shadow 0.2s; border: none; }
        .dashboard-card:hover { transform: translateY(-3px); box-shadow: 0 8px 25px rgba(0,0,0,0.1); }
        .small-box .inner h3 { font-size: 2rem; font-weight: 700; }
        .small-box .inner p { font-size: 0.9rem; }
        .module-header { font-size: 1rem; font-weight: 600; letter-spacing: 0.5px; text-transform: uppercase; }
        .module-header i { font-size: 1.1rem; }
        .stat-highlight { font-size: 1.5rem; font-weight: 700; }
        .stat-label { font-size: 0.8rem; color: #6c757d; }
        .table-dashboard th { font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; color: #6c757d; border-top: none; }
        .table-dashboard td { font-size: 0.85rem; vertical-align: middle; }
        .progress-thin { height: 6px; border-radius: 3px; }
        .welcome-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
        .section-divider { border: none; border-top: 2px solid #e9ecef; margin: 1.5rem 0; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
    <div class="app-wrapper">
        <?php include __DIR__ . '/../includes/header.php'; ?>
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>
        
        <main class="app-main">
            <div class="app-content">
                <div class="container-fluid">

                    <!-- KSY İnfoBox'lar (Seçili Ay) -->
                    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
                        <h3 class="module-header mb-0"><i class="bi bi-person-lines-fill me-2"></i>KSY Görüşmeleri</h3>
                        <div class="d-flex align-items-center">
                            <label for="ksy_ay_secim" class="me-2 mb-0 text-muted small">Dönem:</label>
                            <select id="ksy_ay_secim" class="form-select form-select-sm" style="min-width:180px">
                                <option>Yükleniyor...</option>
                            </select>
                        </div>
                    </div>
                    <div class="row mb-4" id="ksy_infobox_row">
                        <div class="col-12 text-center text-muted py-3" id="ksy_infobox_loading">
                            <i class="bi bi-hourglass-split me-1"></i> Yükleniyor...
                        </div>
                    </div>

                    <div class="row mb-4">
                        <!-- Bugünkü KSY Görüşme Özeti -->
                        <div class="col-lg-5">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title"><i class="bi bi-person-lines-fill me-2"></i>Bugünkü KSY Görüşmeleri</h3>
                                    <div class="card-tools">
                                        <small class="text-muted" id="ksy_tarih"></small>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Personel Adı</th>
                                                    <th class="text-center">Adet</th>
                                                    <th>Bölge (İlçe)</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_bugun_ksy">
                                                <tr><td colspan="3" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Son Eklenen İşletmeler -->
                        <div class="col-lg-7">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title"><i class="bi bi-building me-2"></i>Son Eklenen İşletmeler</h3>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Ünvan</th>
                                                    <th>Ad Soyad</th>
                                                    <th>İlçe</th>
                                                    <th>Ekleyen</th>
                                                    <th>Eklenme Tarihi</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_son_isletmeler">
                                                <tr><td colspan="5" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>



                </div>
            </div>
        </main>
        
        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
    <script src="/admin/assets/js/adminlte.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
    <script src="/admin/assets/js/custom.js"></script>
    <script>
    // Para formatlama (kısa)
    function fmtMoney(val) {
        if (!val && val !== 0) return '-';
        return parseFloat(val).toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 0 }) + ' ₺';
    }
    function fmtMoneyShort(val) {
        if (!val && val !== 0) return '-';
        val = parseFloat(val);
        if (val >= 1000000) return (val / 1000000).toFixed(1).replace('.', ',') + 'M ₺';
        if (val >= 1000) return (val / 1000).toFixed(0) + 'K ₺';
        return val.toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 0 }) + ' ₺';
    }

    // Ay isimleri (TR)
    const AY_ADLARI = ['Ocak','Şubat','Mart','Nisan','Mayıs','Haziran','Temmuz','Ağustos','Eylül','Ekim','Kasım','Aralık'];

    $(document).ready(function() {
        loadKsyAylar();   // Dönem dropdown'ını doldurur, ardından infobox'ları yükler
        loadBugunKsy();
        loadSonIsletmeler();

        const bugun = new Date().toLocaleDateString('tr-TR', { day: '2-digit', month: 'long', year: 'numeric' });
        $('#ksy_tarih').text(bugun);

        // Dönem değişince ilgili ayın kutularını getir
        $('#ksy_ay_secim').on('change', function() {
            const val = ($(this).val() || '').split('-');
            if (val.length === 2) loadKsyInfobox(parseInt(val[0]), parseInt(val[1]));
        });
    });

    // ======================================
    // Dönem (Ay/Yıl) dropdown'ı — kaydı olan aylar DB'den
    // ======================================
    function loadKsyAylar() {
        const simdiYil = new Date().getFullYear();
        const simdiAy  = new Date().getMonth() + 1;
        $.post('', { action: 'ksy_aylar' }, function(res) {
            let opts = '';
            let liste = (res.success && res.data.length) ? res.data : [{ Yil: simdiYil, Ay: simdiAy }];
            liste.forEach(function(r) {
                opts += `<option value="${r.Yil}-${r.Ay}">${AY_ADLARI[r.Ay - 1]} ${r.Yil}</option>`;
            });
            $('#ksy_ay_secim').html(opts).val(`${simdiYil}-${simdiAy}`);
            // Seçili değer listede yoksa ilk seçeneğe düş
            if (!$('#ksy_ay_secim').val()) $('#ksy_ay_secim').prop('selectedIndex', 0);
            $('#ksy_ay_secim').select2({ theme: 'bootstrap-5', width: 'style', minimumResultsForSearch: 0 });

            const sec = ($('#ksy_ay_secim').val() || `${simdiYil}-${simdiAy}`).split('-');
            loadKsyInfobox(parseInt(sec[0]), parseInt(sec[1]));
        }, 'json');
    }

    // ======================================
    // KSY İnfoBox'lar (Seçili Ay, Duruma Göre)
    // ======================================
    function loadKsyInfobox(yil, ay) {
        yil = yil || new Date().getFullYear();
        ay  = ay  || (new Date().getMonth() + 1);
        $('#ksy_infobox_row').html('<div class="col-12 text-center text-muted py-3"><i class="bi bi-hourglass-split me-1"></i> Yükleniyor...</div>');
        $.post('', { action: 'ksy_infobox', yil: yil, ay: ay }, function(res) {
            const ayAdi = (AY_ADLARI[ay - 1] || '') + ' ' + yil;
            if (!res.success || !res.data.length) {
                $('#ksy_infobox_row').html('<div class="col-12 text-center text-muted py-3">' + ayAdi + ' için görüşme kaydı yok</div>');
                return;
            }
            const ay_txt = ayAdi;
            let html = '';
            res.data.forEach(function(durum) {
                const renk = (durum.DurumRenk && durum.DurumRenk.startsWith('#')) ? durum.DurumRenk : '#6c757d';
                let liste = '';
                if (durum.Personeller.length === 0) {
                    liste = `<small class="text-white text-opacity-75">Kayıt yok</small>`;
                } else {
                    durum.Personeller.forEach(function(p) {
                        liste += `<div class="d-flex justify-content-between align-items-center py-1" style="border-bottom:1px solid rgba(255,255,255,0.2)">
                            <small class="text-white fw-semibold">${p.PersonelAdi.toLocaleUpperCase('tr-TR')}</small>
                            <span class="badge rounded-pill bg-white ms-2 fw-bold" style="color:${renk}">${p.Adet}</span>
                        </div>`;
                    });
                }
                html += `<div class="col-6 col-lg-3 mb-3">
                    <div class="small-box dashboard-card" style="background:${renk}">
                        <div class="inner">
                            <p class="fw-bold text-white mb-2" style="font-size:1rem">${durum.DurumAdi}</p>
                            ${liste}
                        </div>
                        <div class="small-box-icon opacity-25"><i class="bi bi-person-lines-fill"></i></div>
                        <a href="/admin/isletme-gorusmeleri" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                            ${ay_txt} görüşmeleri <i class="bi bi-arrow-right-circle ms-1"></i>
                        </a>
                    </div>
                </div>`;
            });
            $('#ksy_infobox_row').html(html);
        }, 'json');
    }

    // ======================================
    // Grafikler
    // ======================================


    // ======================================
    // Son Kayıtlar Tabloları
    // ======================================
    function loadBugunKsy() {
        $.post('', { action: 'bugun_ksy' }, function(res) {
            if (!res.success || !res.data.length) {
                $('#tbl_bugun_ksy').html('<tr><td colspan="3" class="text-center text-muted py-3">Bugün görüşme kaydı yok</td></tr>');
                return;
            }
            let html = '';
            res.data.forEach(function(r) {
                html += '<tr>' +
                    '<td class="fw-semibold">' + (r.PersonelAdi ? r.PersonelAdi.toLocaleUpperCase('tr-TR') : '-') + '</td>' +
                    '<td class="text-center"><span class="badge bg-primary">' + r.Adet + '</span></td>' +
                    '<td><small class="text-muted">' + (r.Bolge || '-') + '</small></td>' +
                    '</tr>';
            });
            $('#tbl_bugun_ksy').html(html);
        }, 'json');
    }

    function loadSonIsletmeler() {
        $.post('', { action: 'son_isletmeler' }, function(res) {
            if (!res.success || !res.data.length) {
                $('#tbl_son_isletmeler').html('<tr><td colspan="5" class="text-center text-muted py-3">Kayıt bulunamadı</td></tr>');
                return;
            }
            let html = '';
            res.data.forEach(function(r) {
                html += '<tr>' +
                    '<td class="fw-semibold">' + (r.Cariler_Unvan ? r.Cariler_Unvan.toLocaleUpperCase('tr-TR') : '-') + '</td>' +
                    '<td>' + (r.Cariler_AdSoyad ? r.Cariler_AdSoyad.toLocaleUpperCase('tr-TR') : '-') + '</td>' +
                    '<td><small class="text-muted">' + (r.IlceAdi || '-') + '</small></td>' +
                    '<td><small class="text-muted">' + (r.EkleyenAdi || '-') + '</small></td>' +
                    '<td><small class="text-muted">' + (r.OlusturmaTarihi || '-') + '</small></td>' +
                    '</tr>';
            });
            $('#tbl_son_isletmeler').html(html);
        }, 'json');
    }


    </script>
</body>
</html>
