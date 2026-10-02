<?php
/**
 * Admin Panel - Lead Yönetimi
 * Dış sitelerden (admin/api/lead-kayit.php) ve elle girilen başvurular.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/LeadHelper.php';

requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pagePermissions = PageAuth::checkPagePermissions(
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

$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Lead Yönetimi';
$pageDescription = $pageinfo['sayfalar_aciklama']  ?? '';
$menuAdi         = $pageinfo['menu_adi']            ?? null;

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'CRM Portal';

/**
 * Filtre koşulları — yalnız Leadler tablosu (JOIN yok), liste ve istatistik ortak kullanır.
 * $haric: istatistikte kendi kırılımını bozmaması için atlanacak filtre adları
 */
function leadFiltre(array $girdi, array $haric = []): array {
    $where  = ["l.Durum = 1"];
    $params = [];

    $kaynak   = trim($girdi['kaynak']    ?? '');
    $durumId  = trim($girdi['durum_id']  ?? '');
    $sehirId  = trim($girdi['sehir_id']  ?? '');
    $tarihBas = trim($girdi['tarih_bas'] ?? '');
    $tarihBit = trim($girdi['tarih_bit'] ?? '');
    $arama    = trim($girdi['arama']     ?? '');
    $ozel     = trim($girdi['ozel']      ?? '');

    if ($kaynak !== '')  { $where[] = "l.Leadler_Kaynak = ?";   $params[] = $kaynak; }
    if ($durumId !== '' && !in_array('durum', $haric, true)) {
        if ($durumId === '0') { $where[] = "l.Leadler_Durum_id IS NULL"; }
        else { $where[] = "l.Leadler_Durum_id = ?"; $params[] = (int)$durumId; }
    }
    if ($sehirId !== '') {
        if ($sehirId === '0') { $where[] = "l.Leadler_Sehir_id IS NULL"; }
        else { $where[] = "l.Leadler_Sehir_id = ?"; $params[] = (int)$sehirId; }
    }
    // ISO 8601 (YYYY-MM-DDTHH:MM:SS) — SQL Server dil ayarından bağımsız
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarihBas)) {
        $where[]  = "l.OlusturmaTarihi >= ?";
        $params[] = $tarihBas . 'T00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarihBit)) {
        $where[]  = "l.OlusturmaTarihi < ?";
        $params[] = date('Y-m-d', strtotime($tarihBit . ' +1 day')) . 'T00:00:00';
    }

    if ($arama !== '') {
        $telArama = preg_replace('/\D/', '', $arama);
        $kosul    = "l.Leadler_AdSoyad LIKE ? OR l.Leadler_Aciklama LIKE ? OR l.Leadler_SehirHam LIKE ? OR l.Leadler_Notlar LIKE ?";
        array_push($params, "%$arama%", "%$arama%", "%$arama%", "%$arama%");
        if (strlen($telArama) >= 4) {
            $kosul   .= " OR l.Leadler_Telefon LIKE ?";
            $params[] = '%' . ltrim($telArama, '0') . '%';
        }
        $where[] = "($kosul)";
    }

    if (!in_array('ozel', $haric, true)) {
        if ($ozel === 'mukerrer') {
            $where[] = "l.Leadler_Telefon IS NOT NULL AND EXISTS (SELECT 1 FROM Leadler x
                        WHERE x.Leadler_Telefon = l.Leadler_Telefon AND x.Leadler_id <> l.Leadler_id AND x.Durum = 1)";
        } elseif ($ozel === 'gecersiz') {
            $where[] = "(l.Leadler_Telefon IS NULL OR LEN(l.Leadler_Telefon) <> 12 OR l.Leadler_Telefon NOT LIKE '90%')";
        } elseif ($ozel === 'bugun') {
            $where[] = "l.OlusturmaTarihi >= CAST(GETDATE() AS DATE)";
        }
    }

    return [implode(' AND ', $where), $params];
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
        // İstatistikler (tablo yüklendikten sonra ayrı çağrılır)
        // ----------------------------------------------------------------
        if ($action === 'stats') {
            [$whereOzet, $paramsOzet] = leadFiltre($_POST, ['ozel']);
            $ozet = $db->fetchOne("
                SELECT
                    COUNT(*) AS toplam,
                    SUM(CASE WHEN l.OlusturmaTarihi >= CAST(GETDATE() AS DATE) THEN 1 ELSE 0 END) AS bugun,
                    SUM(CASE WHEN l.Leadler_Telefon IS NULL OR LEN(l.Leadler_Telefon) <> 12
                              OR l.Leadler_Telefon NOT LIKE '90%' THEN 1 ELSE 0 END) AS gecersiz
                FROM Leadler l
                WHERE $whereOzet
            ", $paramsOzet);

            $mukerrer = $db->fetchOne("
                SELECT COUNT(*) AS sayi
                FROM Leadler l
                WHERE $whereOzet AND l.Leadler_Telefon IS NOT NULL
                  AND EXISTS (SELECT 1 FROM Leadler x
                              WHERE x.Leadler_Telefon = l.Leadler_Telefon AND x.Leadler_id <> l.Leadler_id AND x.Durum = 1)
            ", $paramsOzet);

            [$whereDurum, $paramsDurum] = leadFiltre($_POST, ['durum']);
            $sayilar = $db->fetchAll("
                SELECT l.Leadler_Durum_id AS durum_id, COUNT(*) AS sayi
                FROM Leadler l
                WHERE $whereDurum
                GROUP BY l.Leadler_Durum_id
            ", $paramsDurum);
            $sayiMap = [];
            foreach ($sayilar as $r) $sayiMap[(int)($r['durum_id'] ?? 0)] = (int)$r['sayi'];

            $durumlar = $db->fetchAll("
                SELECT durumlar_id, durumlar_adi, durumlar_renk
                FROM tanim_durumlar
                WHERE durumlar_lead = 1 AND Durum = 1
                ORDER BY durumlar_id
            ");
            $durumKutulari = [];
            foreach ($durumlar as $d) {
                $durumKutulari[] = [
                    'id'   => (int)$d['durumlar_id'],
                    'adi'  => $d['durumlar_adi'],
                    'renk' => $d['durumlar_renk'],
                    'sayi' => $sayiMap[(int)$d['durumlar_id']] ?? 0,
                ];
            }
            if (!empty($sayiMap[0])) {
                $durumKutulari[] = ['id' => 0, 'adi' => 'Durumsuz', 'renk' => '#6c757d', 'sayi' => $sayiMap[0]];
            }

            echo json_encode([
                'success' => true,
                'data'    => [
                    'toplam'   => (int)($ozet['toplam']   ?? 0),
                    'bugun'    => (int)($ozet['bugun']    ?? 0),
                    'gecersiz' => (int)($ozet['gecersiz'] ?? 0),
                    'mukerrer' => (int)($mukerrer['sayi'] ?? 0),
                    'durumlar' => $durumKutulari,
                ],
            ]);
            exit;
        }

        // ----------------------------------------------------------------
        // Lookup verileri
        // ----------------------------------------------------------------
        if ($action === 'get_lookups') {
            $durumlar = $db->fetchAll("
                SELECT durumlar_id, durumlar_adi, durumlar_renk
                FROM tanim_durumlar
                WHERE durumlar_lead = 1 AND Durum = 1
                ORDER BY durumlar_id
            ");
            $sehirler = $db->fetchAll("SELECT SehirId, SehirAdi FROM Adres_Sehirler WHERE UlkeId = 1 ORDER BY SehirAdi");
            $kaynaklar = $db->fetchAll("
                SELECT Leadler_Kaynak AS kaynak, COUNT(*) AS sayi
                FROM Leadler
                WHERE Durum = 1
                GROUP BY Leadler_Kaynak
                ORDER BY Leadler_Kaynak
            ");
            echo json_encode([
                'success'   => true,
                'durumlar'  => $durumlar,
                'sehirler'  => $sehirler,
                'kaynaklar' => $kaynaklar,
            ]);
            exit;
        }

        // ----------------------------------------------------------------
        // Liste (server-side, iki aşamalı)
        // ----------------------------------------------------------------
        if ($action === 'listele') {
            $draw   = (int)($_POST['draw']   ?? 1);
            $start  = max(0, (int)($_POST['start']  ?? 0));
            $length = (int)($_POST['length'] ?? 25);
            if ($length <= 0 || $length > 500) $length = 25;

            // Sıralama: kolon index → kolon adı whitelist
            $siralamaKolonlari = [
                0 => 'l.OlusturmaTarihi',
                1 => 'l.Leadler_AdSoyad',
                2 => 'l.Leadler_Telefon',
                3 => 'l.Leadler_SehirHam',
                4 => 'l.Leadler_Kaynak',
                5 => 'l.Leadler_Durum_id',
            ];
            $kolonIdx = (int)($_POST['order'][0]['column'] ?? 0);
            $kolon    = $siralamaKolonlari[$kolonIdx] ?? 'l.OlusturmaTarihi';
            $yon      = strtoupper($_POST['order'][0]['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
            $orderBy  = "$kolon $yon, l.Leadler_id $yon";

            [$whereClause, $params] = leadFiltre($_POST);

            $recordsTotal    = (int)($db->fetchOne("SELECT COUNT(*) AS sayi FROM Leadler WHERE Durum = 1")['sayi'] ?? 0);
            $recordsFiltered = (int)($db->fetchOne("SELECT COUNT(*) AS sayi FROM Leadler l WHERE $whereClause", $params)['sayi'] ?? 0);

            $liste = $db->fetchAll("
                WITH Sayfa AS (
                    SELECT l.Leadler_id, ROW_NUMBER() OVER (ORDER BY $orderBy) AS sira
                    FROM Leadler l
                    WHERE $whereClause
                    ORDER BY $orderBy
                    OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                )
                SELECT
                    l.Leadler_id,
                    CONVERT(VARCHAR(16), l.OlusturmaTarihi, 120) AS OlusturmaTarihi,
                    l.Leadler_AdSoyad,
                    l.Leadler_Telefon,
                    l.Leadler_TelefonHam,
                    l.Leadler_Sehir_id,
                    s.SehirAdi,
                    l.Leadler_SehirHam,
                    l.Leadler_Aciklama,
                    l.Leadler_Kaynak,
                    l.Leadler_Durum_id,
                    d.durumlar_adi  AS DurumAdi,
                    d.durumlar_renk AS DurumRenk,
                    l.Leadler_Notlar,
                    ISNULL(t.tekrar, 1) AS Tekrar
                FROM Sayfa p
                INNER JOIN Leadler l          ON l.Leadler_id = p.Leadler_id
                LEFT JOIN Adres_Sehirler s    ON s.SehirId = l.Leadler_Sehir_id
                LEFT JOIN tanim_durumlar d    ON d.durumlar_id = l.Leadler_Durum_id
                OUTER APPLY (
                    SELECT COUNT(*) AS tekrar
                    FROM Leadler x
                    WHERE x.Leadler_Telefon = l.Leadler_Telefon AND x.Durum = 1
                ) t
                ORDER BY p.sira
            ", array_merge($params, [$start, $length]));

            echo json_encode([
                'draw'            => $draw,
                'recordsTotal'    => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data'            => $liste,
            ]);
            exit;
        }

        // ----------------------------------------------------------------
        // Tek kayıt
        // ----------------------------------------------------------------
        if ($action === 'getir') {
            $id  = (int)($_POST['id'] ?? 0);
            $row = $db->fetchOne("
                SELECT l.*,
                       CONVERT(VARCHAR(16), l.OlusturmaTarihi, 120)  AS OlusturmaTarihiStr,
                       CONVERT(VARCHAR(16), l.GuncellemeTarihi, 120) AS GuncellemeTarihiStr,
                       ko.kullanici_ad + ' ' + ko.kullanici_soyad AS OlusturanAdi,
                       kg.kullanici_ad + ' ' + kg.kullanici_soyad AS GuncelleyenAdi
                FROM Leadler l
                LEFT JOIN Kullanicilar ko ON ko.kullanici_id = l.OlusturanKullanici
                LEFT JOIN Kullanicilar kg ON kg.kullanici_id = l.GuncelleyenKullanici
                WHERE l.Leadler_id = ? AND l.Durum = 1
            ", [$id]);
            if (!$row) throw new Exception('Kayıt bulunamadı.');
            echo json_encode(['success' => true, 'data' => $row]);
            exit;
        }

        // ----------------------------------------------------------------
        // Kaydet (ekle / güncelle)
        // ----------------------------------------------------------------
        if ($action === 'kaydet') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0 && !$pagePermissions['can_edit']) throw new Exception('Düzenleme yetkiniz bulunmamaktadır.');
            if ($id === 0 && !$pagePermissions['can_add']) throw new Exception('Ekleme yetkiniz bulunmamaktadır.');

            $adSoyad    = trim($_POST['ad_soyad'] ?? '');
            $telefonHam = trim($_POST['telefon']  ?? '');
            $sehirId    = (int)($_POST['sehir_id'] ?? 0);
            $aciklama   = trim($_POST['aciklama'] ?? '');
            $kaynak     = trim($_POST['kaynak']   ?? '');
            $durumId    = (int)($_POST['durum_id'] ?? 0);
            $notlar     = trim($_POST['notlar']   ?? '');

            if ($adSoyad === '')    throw new Exception('Ad soyad zorunludur.');
            if ($telefonHam === '') throw new Exception('Telefon zorunludur.');
            if ($kaynak === '')     $kaynak = 'Manuel';

            $sehirAdi = null;
            if ($sehirId) {
                $sehirAdi = $db->fetchOne("SELECT SehirAdi FROM Adres_Sehirler WHERE SehirId = ?", [$sehirId])['SehirAdi'] ?? null;
                if ($sehirAdi === null) $sehirId = 0;
            }

            $simdi = date('Y-m-d H:i:s');
            $data  = [
                'Leadler_AdSoyad'      => mb_substr($adSoyad, 0, 150),
                'Leadler_Telefon'      => LeadHelper::telefonNormalize($telefonHam),
                'Leadler_Sehir_id'     => $sehirId ?: null,
                'Leadler_Aciklama'     => $aciklama !== '' ? $aciklama : null,
                'Leadler_Kaynak'       => mb_substr($kaynak, 0, 150),
                'Leadler_Durum_id'     => $durumId ?: null,
                'Leadler_Notlar'       => $notlar !== '' ? $notlar : null,
                'GuncellemeTarihi'     => $simdi,
                'GuncelleyenKullanici' => $user['kullanici_id'],
            ];

            if ($id > 0) {
                $mevcut = $db->fetchOne("SELECT Leadler_TelefonHam, Leadler_Telefon, Leadler_SehirHam FROM Leadler WHERE Leadler_id = ? AND Durum = 1", [$id]);
                if (!$mevcut) throw new Exception('Kayıt bulunamadı.');
                // Telefon değiştiyse ham değeri de güncelle; şehir seçildiyse ham metin seçilen şehir olur
                if ($data['Leadler_Telefon'] !== $mevcut['Leadler_Telefon']) $data['Leadler_TelefonHam'] = mb_substr($telefonHam, 0, 50);
                if ($sehirAdi !== null) $data['Leadler_SehirHam'] = $sehirAdi;
                $db->update('Leadler', $data, ['Leadler_id' => $id]);
                $mesaj = 'Lead güncellendi.';
            } else {
                $data['Leadler_TelefonHam'] = mb_substr($telefonHam, 0, 50);
                $data['Leadler_SehirHam']   = $sehirAdi;
                $data['OlusturanKullanici'] = $user['kullanici_id'];
                $data['OlusturmaTarihi']    = $simdi;
                $data['Durum']              = 1;
                $id    = (int)$db->insert('Leadler', $data);
                $mesaj = 'Lead eklendi.';
            }

            echo json_encode(['success' => true, 'message' => $mesaj, 'id' => $id]);
            exit;
        }

        // ----------------------------------------------------------------
        // Hızlı durum değişikliği (tablodan)
        // ----------------------------------------------------------------
        if ($action === 'durum_degistir') {
            if (!$pagePermissions['can_edit']) throw new Exception('Düzenleme yetkiniz bulunmamaktadır.');
            $id      = (int)($_POST['id'] ?? 0);
            $durumId = (int)($_POST['durum_id'] ?? 0);
            $db->update('Leadler', [
                'Leadler_Durum_id'     => $durumId ?: null,
                'GuncellemeTarihi'     => date('Y-m-d H:i:s'),
                'GuncelleyenKullanici' => $user['kullanici_id'],
            ], ['Leadler_id' => $id]);
            echo json_encode(['success' => true, 'message' => 'Durum güncellendi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Sil (pasife al)
        // ----------------------------------------------------------------
        if ($action === 'sil') {
            if (!$pagePermissions['can_delete']) throw new Exception('Silme yetkiniz bulunmamaktadır.');
            $id = (int)($_POST['id'] ?? 0);
            $db->update('Leadler', [
                'Durum'                => 0,
                'GuncellemeTarihi'     => date('Y-m-d H:i:s'),
                'GuncelleyenKullanici' => $user['kullanici_id'],
            ], ['Leadler_id' => $id]);
            echo json_encode(['success' => true, 'message' => 'Lead silindi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // API bilgisi (yalnız admin)
        // ----------------------------------------------------------------
        if ($action === 'api_bilgi') {
            if (empty($pagePermissions['is_admin'])) throw new Exception('Bu bilgi yalnız yöneticilere açıktır.');
            $ent = $db->fetchOne("
                SELECT TOP 1 Entegrasyonlar_ApiKey, Durum
                FROM Entegrasyonlar WHERE Entegrasyonlar_tip = 'LEAD_API'
            ");
            $sema = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            echo json_encode([
                'success'  => true,
                'url'      => $sema . '://' . $_SERVER['HTTP_HOST'] . '/admin/api/lead-kayit.php',
                'anahtar'  => $ent['Entegrasyonlar_ApiKey'] ?? '',
                'aktif'    => (int)($ent['Durum'] ?? 0) === 1,
            ]);
            exit;
        }

        echo json_encode(['success' => false, 'message' => 'Geçersiz işlem.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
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
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">
    <style>
        .info-box-clickable { cursor: pointer; transition: transform .1s ease, box-shadow .1s ease; }
        .info-box-clickable:hover { transform: translateY(-2px); box-shadow: 0 3px 10px rgba(0,0,0,.15); }
        .info-box-active { outline: 2px solid #0d6efd; outline-offset: 1px; }
        .lead-tel { font-family: var(--bs-font-monospace); white-space: nowrap; }
        .lead-rozet { cursor: pointer; font-size: .75rem; }
        .lead-durum-sec { min-width: 140px; }
        .lead-ham { max-height: 220px; overflow: auto; font-size: .8rem; }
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

                <!-- InfoBox'lar (filtreye göre güncellenir) -->
                <div class="row mb-1" id="infoBoxOzet"></div>
                <div class="row mb-3" id="infoBoxDurum"></div>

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
                                <div class="col-md-3">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" name="arama" id="filter_arama" placeholder="Ad soyad, telefon, açıklama, not...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Kaynak</label>
                                    <select class="form-select" name="kaynak" id="filter_kaynak">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" name="durum_id" id="filter_durum_id">
                                        <option value="">Tümü</option>
                                        <option value="0">Durumsuz</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Şehir</label>
                                    <select class="form-select" name="sehir_id" id="filter_sehir_id">
                                        <option value="">Tümü</option>
                                        <option value="0">Eşleşmeyen / Boş</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Özel</label>
                                    <select class="form-select" name="ozel" id="filter_ozel">
                                        <option value="">Tümü</option>
                                        <option value="bugun">Bugün gelenler</option>
                                        <option value="mukerrer">Mükerrer telefon</option>
                                        <option value="gecersiz">Geçersiz telefon</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Tarih Başlangıç</label>
                                    <input type="date" class="form-control" name="tarih_bas" id="filter_tarih_bas">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Tarih Bitiş</label>
                                    <input type="date" class="form-control" name="tarih_bit" id="filter_tarih_bit">
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-search"></i> Filtrele
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="btnFiltreTemizle">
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
                        <h3 class="card-title"><i class="bi bi-person-lines-fill me-1"></i> Lead Listesi</h3>
                        <div class="card-tools d-flex gap-1">
                            <?php if (!empty($pagePermissions['is_admin'])): ?>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnApiBilgi">
                                <i class="bi bi-code-slash"></i> API Bilgisi
                            </button>
                            <?php endif; ?>
                            <?php if ($pagePermissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" id="btnYeniLead">
                                <i class="bi bi-plus-circle"></i> Yeni Lead
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="leadTable" class="table table-bordered table-striped table-hover" style="width:100%">
                            <thead>
                                <tr>
                                    <th>TARİH</th>
                                    <th>AD SOYAD</th>
                                    <th>TELEFON</th>
                                    <th>ŞEHİR</th>
                                    <th>KAYNAK</th>
                                    <th>DURUM</th>
                                    <th>AÇIKLAMA</th>
                                    <th>İŞLEMLER</th>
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
     MODAL: Lead Ekle / Düzenle
================================================================ -->
<div class="modal fade" id="leadModal" tabindex="-1" aria-labelledby="leadModalLabel" aria-hidden="true" data-bs-focus="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="leadModalLabel">Yeni Lead</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="leadForm" novalidate>
                <input type="hidden" name="id" id="lead_id">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Ad Soyad <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="ad_soyad" id="lead_ad_soyad" maxlength="150" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Telefon <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="telefon" id="lead_telefon" maxlength="50" placeholder="0 (5XX) XXX XX XX" required>
                            <small class="text-muted" id="lead_telefon_onizleme"></small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Şehir</label>
                            <select class="form-select" name="sehir_id" id="lead_sehir_id">
                                <option value="">Seçiniz...</option>
                            </select>
                            <small class="text-muted" id="lead_sehir_ham"></small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Kaynak</label>
                            <input type="text" class="form-control" name="kaynak" id="lead_kaynak" maxlength="150" list="kaynakListesi" placeholder="Manuel">
                            <datalist id="kaynakListesi"></datalist>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Durum</label>
                            <select class="form-select" name="durum_id" id="lead_durum_id">
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Açıklama</label>
                            <textarea class="form-control" name="aciklama" id="lead_aciklama" rows="3"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Notlar <small class="text-muted">(iç not)</small></label>
                            <textarea class="form-control" name="notlar" id="lead_notlar" rows="2"></textarea>
                        </div>

                        <div class="col-12" id="lead_meta" style="display:none">
                            <div class="border rounded p-2 bg-body-secondary small">
                                <div><strong>Oluşturma:</strong> <span id="meta_olusturma"></span></div>
                                <div><strong>Son güncelleme:</strong> <span id="meta_guncelleme"></span></div>
                                <div><strong>Gelen telefon:</strong> <span id="meta_tel_ham" class="font-monospace"></span></div>
                                <a class="d-inline-block mt-1" data-bs-toggle="collapse" href="#metaHamVeri" role="button">
                                    <i class="bi bi-braces"></i> Gelen ham veri
                                </a>
                                <pre class="collapse lead-ham mt-1 mb-0 bg-body p-2 rounded" id="metaHamVeri"></pre>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x-circle"></i> İptal
                    </button>
                    <button type="submit" class="btn btn-primary" id="btnLeadKaydet">
                        <i class="bi bi-save"></i> Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ================================================================
     MODAL: API Bilgisi
================================================================ -->
<div class="modal fade" id="apiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-code-slash"></i> Lead API</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="apiPasifUyari" class="alert alert-warning py-2" style="display:none">
                    Lead API entegrasyonu pasif. Entegrasyonlar sayfasından aktif edin.
                </div>
                <label class="form-label">Adres</label>
                <div class="input-group mb-3">
                    <input type="text" class="form-control font-monospace" id="apiUrl" readonly>
                    <button class="btn btn-outline-secondary" type="button" data-kopyala="#apiUrl"><i class="bi bi-clipboard"></i></button>
                </div>
                <label class="form-label">API Anahtarı <small class="text-muted">(X-Api-Anahtar başlığı)</small></label>
                <div class="input-group mb-3">
                    <input type="text" class="form-control font-monospace" id="apiAnahtar" readonly>
                    <button class="btn btn-outline-secondary" type="button" data-kopyala="#apiAnahtar"><i class="bi bi-clipboard"></i></button>
                </div>
                <label class="form-label">Örnek istek</label>
                <pre class="bg-body-secondary p-2 rounded small mb-2" id="apiOrnek"></pre>
                <small class="text-muted">
                    Alanlar: <code>ad_soyad</code>, <code>telefon</code>, <code>sehir</code>, <code>aciklama</code>, <code>kaynak</code>.
                    JSON veya form-data kabul edilir. <code>kaynak</code> boşsa gönderen sitenin alan adı yazılır.
                    Anahtar Entegrasyonlar sayfasındaki "Lead API" kaydından değiştirilir.
                </small>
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
const PAGE_URL    = '/Admin/pages/lead-yonetimi.php';
const FILTER_KEY  = 'lead_yonetimi_filters';
const permissions = <?= json_encode($pagePermissions) ?>;

let table, leadModal, apiModal, currentFilters = {}, durumListesi = [];

function post(data) { return $.post(PAGE_URL, data); }

function esc(v) {
    return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                          .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// JS tarafı önizleme — sunucudaki LeadHelper::telefonNormalize ile aynı kurallar
function telefonNormalize(tel) {
    let t = String(tel || '').replace(/\D/g, '');
    if (!t) return '';
    if (t.startsWith('00')) t = t.substring(2);
    if (t.length === 11 && t[0] === '0') t = '9' + t;
    if (t.length === 10 && t[0] !== '0') t = '90' + t;
    if (t.length === 13 && t.startsWith('900')) t = '90' + t.substring(3);
    return t;
}
function telefonGecerli(t) { return /^90\d{10}$/.test(t || ''); }
function telefonBicim(t) {
    return telefonGecerli(t) ? `${t.substring(0, 2)} ${t.substring(2, 5)} ${t.substring(5)}` : (t || '');
}

// ----------------------------------------------------------------
// InfoBox'lar
// ----------------------------------------------------------------
function infoBox(colClass, tip, deger, adi, sayi, ikonHtml, aktif) {
    return `
        <div class="${colClass}">
            <div class="info-box info-box-clickable ${aktif ? 'info-box-active' : ''}"
                 data-filter-type="${tip}" data-filter-value="${esc(deger)}">
                ${ikonHtml}
                <div class="info-box-content">
                    <span class="info-box-text">${esc(adi)}</span>
                    <span class="info-box-number">${sayi}</span>
                </div>
            </div>
        </div>`;
}

function loadStats() {
    post({ action: 'stats', ...currentFilters }).done(res => {
        if (!res.success) return;
        const d   = res.data;
        const col = 'col-6 col-md-3';
        const ozel = currentFilters.ozel || '';

        $('#infoBoxOzet').html(
            infoBox(col, 'ozel', '',         'Toplam Lead',      d.toplam,   '<span class="info-box-icon text-bg-primary shadow-sm"><i class="bi bi-people"></i></span>', ozel === '') +
            infoBox(col, 'ozel', 'bugun',    'Bugün Gelen',      d.bugun,    '<span class="info-box-icon text-bg-success shadow-sm"><i class="bi bi-calendar-check"></i></span>', ozel === 'bugun') +
            infoBox(col, 'ozel', 'mukerrer', 'Mükerrer Telefon', d.mukerrer, '<span class="info-box-icon text-bg-danger shadow-sm"><i class="bi bi-exclamation-triangle"></i></span>', ozel === 'mukerrer') +
            infoBox(col, 'ozel', 'gecersiz', 'Geçersiz Telefon', d.gecersiz, '<span class="info-box-icon text-bg-warning shadow-sm"><i class="bi bi-telephone-x"></i></span>', ozel === 'gecersiz')
        );

        const durumlar = d.durumlar || [];
        const dCol = durumlar.length >= 6 ? 'col-6 col-sm-4 col-lg-2' : 'col-6 col-sm-4 col-lg';
        let html = '';
        durumlar.forEach(x => {
            const aktif = String(currentFilters.durum_id ?? '') === String(x.id);
            const ikon  = `<span class="info-box-icon shadow-sm" style="background:${esc(x.renk || '#6c757d')};color:#fff"><i class="bi bi-circle-fill"></i></span>`;
            html += infoBox(dCol, 'durum', x.id, x.adi, x.sayi, ikon, aktif);
        });
        $('#infoBoxDurum').html(html);
    });
}

// ----------------------------------------------------------------
// Select2
// ----------------------------------------------------------------
const S2_DIL = { noResults: () => 'Sonuç bulunamadı', searching: () => 'Aranıyor...' };
function s2Disari(sel) {
    $(sel).select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: 'Tümü', language: S2_DIL });
}
function s2Modal(sel) {
    const $el = $(sel);
    if ($el.hasClass('select2-hidden-accessible')) $el.select2('destroy');
    $el.select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: 'Seçiniz...',
                  dropdownParent: $('body'), language: S2_DIL });
}

// ----------------------------------------------------------------
// Lookups
// ----------------------------------------------------------------
function loadLookups(callback) {
    post({ action: 'get_lookups' }).done(res => {
        if (!res.success) return;
        durumListesi = res.durumlar || [];

        durumListesi.forEach(d => {
            $('#filter_durum_id, #lead_durum_id').append(new Option(d.durumlar_adi, d.durumlar_id));
        });
        (res.sehirler || []).forEach(s => {
            $('#filter_sehir_id, #lead_sehir_id').append(new Option(s.SehirAdi, s.SehirId));
        });
        const $dl = $('#kaynakListesi').empty();
        (res.kaynaklar || []).forEach(k => {
            $('#filter_kaynak').append(new Option(`${k.kaynak} (${k.sayi})`, k.kaynak));
            $dl.append($('<option>').attr('value', k.kaynak));
        });

        if (callback) callback();
    });
}

// ----------------------------------------------------------------
// DataTable (server-side)
// ----------------------------------------------------------------
function durumHucresi(d) {
    if (!durumListesi.length && !d.DurumAdi) {
        return '<span class="text-muted small" title="Durum Yönetimi\'nden en az bir duruma Lead Durumu işareti verin">Lead durumu tanımlı değil</span>';
    }
    if (!permissions.can_edit) {
        return d.DurumAdi
            ? `<span class="badge" style="background:${esc(d.DurumRenk || '#6c757d')}">${esc(d.DurumAdi)}</span>`
            : '<span class="text-muted">-</span>';
    }
    let opts = '<option value="">-</option>';
    durumListesi.forEach(x => {
        opts += `<option value="${x.durumlar_id}" ${String(x.durumlar_id) === String(d.Leadler_Durum_id) ? 'selected' : ''}>${esc(x.durumlar_adi)}</option>`;
    });
    const renk = d.DurumRenk || '#6c757d';
    return `<select class="form-select form-select-sm lead-durum-sec" data-id="${d.Leadler_id}"
                    style="border-left:4px solid ${esc(renk)}">${opts}</select>`;
}

function initDataTable() {
    table = $('#leadTable').DataTable({
        serverSide: true,
        processing: true,
        scrollX:    true,
        autoWidth:  false,
        dom:        'lrtip',
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, 250], [10, 25, 50, 100, 250]],
        // CDN tr.json'da infoPostFix = info metni olduğu için bilgi satırı iki kez yazılıyordu; dil burada tanımlanır
        language: {
            info:         '_TOTAL_ kayıttan _START_ - _END_ arasındaki kayıtlar gösteriliyor',
            infoEmpty:    'Kayıt yok',
            infoFiltered: '(_MAX_ kayıt içerisinden bulunan)',
            infoPostFix:  '',
            thousands:    '.',
            lengthMenu:   'Sayfada _MENU_ kayıt göster',
            processing:   'İşleniyor...',
            zeroRecords:  'Eşleşen kayıt bulunamadı',
            emptyTable:   'Tabloda veri bulunmuyor',
            paginate:     { first: 'İlk', last: 'Son', next: 'Sonraki', previous: 'Önceki' }
        },
        ajax: {
            url:  PAGE_URL,
            type: 'POST',
            data: d => Object.assign(d, { action: 'listele' }, currentFilters),
            error: xhr => { console.error('AJAX:', xhr.responseText); showToast('Liste yüklenemedi', 'error'); }
        },
        columns: [
            { data: 'OlusturmaTarihi', render: v => `<span class="text-nowrap">${esc(v)}</span>` },
            { data: 'Leadler_AdSoyad', render: v => v ? `<strong>${esc(v)}</strong>` : '<span class="text-muted">-</span>' },
            {
                data: null,
                render: d => {
                    const t = d.Leadler_Telefon;
                    if (!t) return '<span class="badge bg-warning text-dark">Telefon yok</span>';
                    let html = `<span class="lead-tel">${esc(telefonBicim(t))}</span>`;
                    if (telefonGecerli(t)) {
                        html += ` <a href="https://wa.me/${t}" target="_blank" rel="noopener" class="text-success" title="WhatsApp"><i class="bi bi-whatsapp"></i></a>`;
                    } else {
                        html += `<br><span class="badge bg-warning text-dark" title="Gelen: ${esc(d.Leadler_TelefonHam)}"><i class="bi bi-telephone-x"></i> Geçersiz</span>`;
                    }
                    if (d.Tekrar > 1) {
                        html += `<br><span class="badge bg-danger lead-rozet" data-tel="${esc(t)}" title="Bu telefonun tüm kayıtlarını göster">
                                    <i class="bi bi-exclamation-triangle-fill"></i> ${d.Tekrar}x</span>`;
                    }
                    return html;
                }
            },
            {
                data: null,
                render: d => {
                    if (d.SehirAdi) return esc(d.SehirAdi);
                    if (d.Leadler_SehirHam) return `<span class="text-muted" title="Şehir listesiyle eşleşmedi">${esc(d.Leadler_SehirHam)} <i class="bi bi-question-circle"></i></span>`;
                    return '<span class="text-muted">-</span>';
                }
            },
            { data: 'Leadler_Kaynak', render: v => `<span class="badge text-bg-light border">${esc(v)}</span>` },
            { data: null, render: d => durumHucresi(d) },
            {
                data: 'Leadler_Aciklama', orderable: false,
                render: v => v
                    ? `<span title="${esc(v)}">${esc(v.length > 60 ? v.substring(0, 60) + '…' : v)}</span>`
                    : '<span class="text-muted">-</span>'
            },
            {
                data: null, orderable: false, width: '80px',
                render: d => {
                    let btns = `<button class="btn btn-sm btn-${permissions.can_edit ? 'warning' : 'info'} me-1 btn-lead-duzenle" data-id="${d.Leadler_id}" title="${permissions.can_edit ? 'Düzenle' : 'Görüntüle'}">
                                    <i class="bi bi-${permissions.can_edit ? 'pencil' : 'eye'}"></i></button>`;
                    if (permissions.can_delete) {
                        btns += `<button class="btn btn-sm btn-danger btn-lead-sil" data-id="${d.Leadler_id}" data-ad="${esc(d.Leadler_AdSoyad)}" title="Sil">
                                    <i class="bi bi-trash"></i></button>`;
                    }
                    return `<div class="text-nowrap">${btns}</div>`;
                }
            }
        ],
        order: [[0, 'desc']]
    });
}

function yenile() {
    table.ajax.reload(null, false);
    loadStats();
}

// ----------------------------------------------------------------
// Modal: ekle / düzenle
// ----------------------------------------------------------------
function modalSifirla() {
    $('#leadForm')[0].reset();
    $('#lead_id').val('');
    $('#lead_sehir_id, #lead_durum_id').val('').trigger('change.select2');
    $('#lead_telefon_onizleme, #lead_sehir_ham').text('');
    $('#lead_meta').hide();
    $('#leadForm input, #leadForm textarea, #leadForm select').prop('disabled', false);
    $('#btnLeadKaydet').show();
}

function yeniLead() {
    modalSifirla();
    $('#leadModalLabel').text('Yeni Lead');
    if (durumListesi.length) $('#lead_durum_id').val(durumListesi[0].durumlar_id).trigger('change.select2');
    leadModal.show();
}

function leadDuzenle(id) {
    post({ action: 'getir', id }).done(res => {
        if (!res.success) { showError('Hata!', res.message); return; }
        const r = res.data;
        modalSifirla();
        $('#leadModalLabel').text(permissions.can_edit ? 'Lead Düzenle' : 'Lead Detayı');
        $('#lead_id').val(r.Leadler_id);
        $('#lead_ad_soyad').val(r.Leadler_AdSoyad || '');
        $('#lead_telefon').val(r.Leadler_Telefon || r.Leadler_TelefonHam || '').trigger('input');
        $('#lead_sehir_id').val(r.Leadler_Sehir_id || '').trigger('change.select2');
        $('#lead_sehir_ham').text(!r.Leadler_Sehir_id && r.Leadler_SehirHam ? 'Gelen: ' + r.Leadler_SehirHam : '');
        $('#lead_kaynak').val(r.Leadler_Kaynak || '');
        $('#lead_durum_id').val(r.Leadler_Durum_id || '').trigger('change.select2');
        $('#lead_aciklama').val(r.Leadler_Aciklama || '');
        $('#lead_notlar').val(r.Leadler_Notlar || '');

        $('#meta_olusturma').text((r.OlusturmaTarihiStr || '-') + (r.OlusturanAdi ? ' · ' + r.OlusturanAdi : ' · API'));
        $('#meta_guncelleme').text((r.GuncellemeTarihiStr || '-') + (r.GuncelleyenAdi ? ' · ' + r.GuncelleyenAdi : ''));
        $('#meta_tel_ham').text(r.Leadler_TelefonHam || '-');
        let ham = r.Leadler_HamVeri || '';
        try { ham = JSON.stringify(JSON.parse(ham), null, 2); } catch (e) {}
        $('#metaHamVeri').text(ham || '-');
        $('#lead_meta').show();

        if (!permissions.can_edit) {
            $('#leadForm input, #leadForm textarea, #leadForm select').prop('disabled', true);
            $('#btnLeadKaydet').hide();
        }
        leadModal.show();
    });
}

function leadKaydet(e) {
    e.preventDefault();
    const $btn = $('#btnLeadKaydet');
    $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> Kaydediliyor...');
    post($('#leadForm').serialize() + '&action=kaydet').done(res => {
        if (res.success) {
            showToast(res.message, 'success');
            leadModal.hide();
            yenile();
        } else {
            showError('Hata!', res.message);
        }
    }).fail(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'))
      .always(() => $btn.prop('disabled', false).html('<i class="bi bi-save"></i> Kaydet'));
}

function leadSil(id, ad) {
    confirmAction(`"${esc(ad)}" kaydını silmek istediğinize emin misiniz?`, 'Kayıt listeden kaldırılır.', () => {
        post({ action: 'sil', id }).done(res => {
            if (res.success) { showToast(res.message, 'success'); yenile(); }
            else showError('Hata!', res.message);
        }).fail(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'));
    });
}

// ----------------------------------------------------------------
// Filtre
// ----------------------------------------------------------------
const FILTRE_ALANLARI = ['arama', 'kaynak', 'durum_id', 'sehir_id', 'ozel', 'tarih_bas', 'tarih_bit'];

function filtreleriOku() {
    const f = {};
    FILTRE_ALANLARI.forEach(k => {
        const v = $('#filter_' + k).val();
        if (v !== null && v !== '') f[k] = v;
    });
    return f;
}
function filtreleriYaz(f) {
    FILTRE_ALANLARI.forEach(k => $('#filter_' + k).val(f[k] ?? ''));
    $('#filter_kaynak, #filter_durum_id, #filter_sehir_id, #filter_ozel').trigger('change.select2');
}
function filtreUygula(f) {
    currentFilters = f;
    try { localStorage.setItem(FILTER_KEY, JSON.stringify(f)); } catch (e) {}
    table.ajax.reload();
    loadStats();
}
function filtreYukle() {
    try { return JSON.parse(localStorage.getItem(FILTER_KEY) || '{}') || {}; } catch (e) { return {}; }
}

// ================================================================
// DOM Hazır
// ================================================================
$(document).ready(() => {
    leadModal = new bootstrap.Modal(document.getElementById('leadModal'));
    apiModal  = new bootstrap.Modal(document.getElementById('apiModal'));

    currentFilters = filtreYukle();

    loadLookups(() => {
        ['#filter_kaynak', '#filter_durum_id', '#filter_sehir_id', '#filter_ozel'].forEach(s2Disari);
        filtreleriYaz(currentFilters);
        if (Object.keys(currentFilters).length) $('#filterCard').addClass('show');
        initDataTable();
        loadStats();
    });

    $('#filterForm').on('submit', e => { e.preventDefault(); filtreUygula(filtreleriOku()); });
    $('#btnFiltreTemizle').on('click', () => { filtreleriYaz({}); filtreUygula({}); });

    // InfoBox tıklama → filtre
    $(document).on('click', '.info-box-clickable', function () {
        const tip = $(this).data('filter-type');
        const val = String($(this).data('filter-value') ?? '');
        const f   = { ...currentFilters };
        if (tip === 'durum') {
            if (String(f.durum_id ?? '') === val) delete f.durum_id; else f.durum_id = val;
        } else {
            if (!val || f.ozel === val) delete f.ozel; else f.ozel = val;
        }
        filtreleriYaz(f);
        filtreUygula(f);
    });

    // Mükerrer rozeti → o telefonun tüm kayıtları
    $(document).on('click', '.lead-rozet', function () {
        const f = { arama: String($(this).data('tel')) };
        filtreleriYaz(f);
        $('#filterCard').addClass('show');
        filtreUygula(f);
    });

    // Tablodan hızlı durum değişikliği
    $(document).on('change', '.lead-durum-sec', function () {
        post({ action: 'durum_degistir', id: $(this).data('id'), durum_id: $(this).val() }).done(res => {
            if (res.success) { showToast(res.message, 'success'); yenile(); }
            else showError('Hata!', res.message);
        });
    });

    $(document).on('click', '.btn-lead-duzenle', function () { leadDuzenle($(this).data('id')); });
    $(document).on('click', '.btn-lead-sil', function () { leadSil($(this).data('id'), $(this).data('ad')); });

    $('#btnYeniLead').on('click', yeniLead);
    $('#leadForm').on('submit', leadKaydet);
    $('#leadModal').on('shown.bs.modal', () => { s2Modal('#lead_sehir_id'); s2Modal('#lead_durum_id'); });

    // Telefon önizleme
    $('#lead_telefon').on('input', function () {
        const t = telefonNormalize(this.value);
        if (!t) { $('#lead_telefon_onizleme').text(''); return; }
        $('#lead_telefon_onizleme')
            .toggleClass('text-danger', !telefonGecerli(t))
            .text((telefonGecerli(t) ? '✓ Kaydedilecek: ' : '⚠ Geçersiz, olduğu gibi kaydedilecek: ') + t);
    });

    // API bilgisi
    $('#btnApiBilgi').on('click', () => {
        post({ action: 'api_bilgi' }).done(res => {
            if (!res.success) { showError('Hata!', res.message); return; }
            $('#apiUrl').val(res.url);
            $('#apiAnahtar').val(res.anahtar);
            $('#apiPasifUyari').toggle(!res.aktif);
            $('#apiOrnek').text(
`curl -X POST ${res.url} \\
  -H "X-Api-Anahtar: ${res.anahtar}" \\
  -H "Content-Type: application/json" \\
  -d '{"ad_soyad":"Ali Veli","telefon":"0 (555) 000 00 00","sehir":"İzmir","aciklama":"Fiber internet","kaynak":"ornekfirma.com iletişim formu"}'`);
            apiModal.show();
        });
    });
    $(document).on('click', '[data-kopyala]', function () {
        const v = $($(this).data('kopyala')).val();
        navigator.clipboard.writeText(v).then(() => showToast('Kopyalandı', 'success'));
    });
});
</script>
</body>
</html>
