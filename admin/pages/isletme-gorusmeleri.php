<?php
/**
 * Admin Panel - İşletme Görüşmeleri
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';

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

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'İşletme Görüşmeleri';
$pageDescription = $pageinfo['sayfalar_aciklama']  ?? '';
$menuAdi         = $pageinfo['menu_adi']            ?? null;

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'CRM Portal';

// Statik listeler — kodda tutulur, DB'ye yazılmaz
const NEREDEN_LISTE = ['SFA' => 'SFA', 'CAGRI_MERKEZI' => 'ÇAĞRI MERKEZİ', 'SAHA' => 'SAHA'];
const TIP_LISTE     = ['TELEFON' => 'Telefon', 'YUZYUZE' => 'Yüzyüze', 'WHATSAPP' => 'WhatsApp', 'DIGER' => 'Diğer'];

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
            // Filtreler — gorusme_listele ile aynı mantık
            $where  = ["g.Durum = 1"];
            $params = [];

            if ($pagePermissions['can_view_own_records'] && !$pagePermissions['is_admin']) {
                $where[]  = "(g.IsletmeGorusmeleri_KMDP_id = ? OR g.IsletmeGorusmeleri_KSY_id = ? OR g.OlusturanKullanici = ?)";
                $params[] = $user['kullanici_id'];
                $params[] = $user['kullanici_id'];
                $params[] = $user['kullanici_id'];
            }

            $cariId   = $_POST['cari_id']   ?? '';
            $durumId  = $_POST['durum_id']  ?? '';
            $tip      = $_POST['tip']       ?? '';
            $nereden  = $_POST['nereden']   ?? '';
            $kmdpId   = $_POST['kmdp_id']   ?? '';
            $ksyId    = $_POST['ksy_id']    ?? '';
            $tarihBas = $_POST['tarih_bas'] ?? '';
            $tarihBit = $_POST['tarih_bit'] ?? '';
            $search   = $_POST['search']    ?? '';
            $takipDurum = $_POST['takip_durum'] ?? '';

            if ($cariId)  { $where[] = "g.IsletmeGorusmeleri_Cari_id = ?";  $params[] = $cariId; }
            if ($durumId !== '') { $where[] = "g.IsletmeGorusmeleri_Durum_id = ?"; $params[] = $durumId; }
            if ($tip)     { $where[] = "g.IsletmeGorusmeleri_Tip = ?";       $params[] = $tip; }
            if ($nereden) { $where[] = "g.IsletmeGorusmeleri_Nereden = ?";   $params[] = $nereden; }
            if ($kmdpId !== '') { $where[] = "g.IsletmeGorusmeleri_KMDP_id = ?"; $params[] = $kmdpId; }
            if ($ksyId !== '')  { $where[] = "g.IsletmeGorusmeleri_KSY_id = ?";  $params[] = $ksyId; }
            if ($tarihBas) { $where[] = "CAST(g.IsletmeGorusmeleri_GorusmeTarihi AS DATE) >= ?"; $params[] = $tarihBas; }
            if ($tarihBit) { $where[] = "CAST(g.IsletmeGorusmeleri_GorusmeTarihi AS DATE) <= ?"; $params[] = $tarihBit; }
            if ($search) {
                $where[] = "(c.Cariler_Unvan LIKE ? OR cy.CariYetkililer_AdSoyad LIKE ? OR g.IsletmeGorusmeleri_Aciklama LIKE ? OR g.IsletmeGorusmeleri_Sonuc LIKE ?)";
                $params[] = "%$search%"; $params[] = "%$search%";
                $params[] = "%$search%"; $params[] = "%$search%";
            }

            if ($takipDurum === 'gecikti') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) < CAST(GETDATE() AS DATE)";
            } elseif ($takipDurum === 'bekliyor') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) >= CAST(GETDATE() AS DATE)";
            } elseif ($takipDurum === 'dokunulmamis') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NULL";
            }

            $whereClause = implode(" AND ", $where);
            $fromJoin = "
                FROM IsletmeGorusmeleri g
                LEFT JOIN Cariler c         ON g.IsletmeGorusmeleri_Cari_id        = c.Cariler_id
                LEFT JOIN CariYetkililer cy ON g.IsletmeGorusmeleri_CariYetkili_id = cy.CariYetkililer_id
            ";

            // Durum bazında sayılar
            $durumSayilari = $db->fetchAll("
                SELECT g.IsletmeGorusmeleri_Durum_id AS durum_id, COUNT(*) AS sayi
                $fromJoin
                WHERE $whereClause
                GROUP BY g.IsletmeGorusmeleri_Durum_id
            ", $params);
            $sayiMap = [];
            foreach ($durumSayilari as $r) $sayiMap[$r['durum_id'] ?? 0] = (int)$r['sayi'];

            // Tüm görüşme durumları (0 olanlar da gösterilsin)
            $durumlar = $db->fetchAll("
                SELECT durumlar_id, durumlar_adi, durumlar_renk
                FROM tanim_durumlar
                WHERE durumlar_gorusme = 1 AND Durum = 1
                ORDER BY durumlar_adi
            ");
            $durumKutulari = [];
            foreach ($durumlar as $d) {
                $durumKutulari[] = [
                    'id'   => $d['durumlar_id'],
                    'adi'  => $d['durumlar_adi'],
                    'renk' => $d['durumlar_renk'],
                    'sayi' => $sayiMap[$d['durumlar_id']] ?? 0,
                ];
            }

            // Takip kırılımı — takip tarihine göre
            $takipRow = $db->fetchOne("
                SELECT
                    SUM(CASE WHEN g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL
                              AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) < CAST(GETDATE() AS DATE)
                             THEN 1 ELSE 0 END) AS gecikti,
                    SUM(CASE WHEN g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL
                              AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) >= CAST(GETDATE() AS DATE)
                             THEN 1 ELSE 0 END) AS bekliyor,
                    SUM(CASE WHEN g.IsletmeGorusmeleri_TakipTarihi IS NULL
                             THEN 1 ELSE 0 END) AS dokunulmamis
                $fromJoin
                WHERE $whereClause
            ", $params);

            echo json_encode([
                'success' => true,
                'data'    => [
                    'durumlar' => $durumKutulari,
                    'takip'    => [
                        'gecikti'      => (int)($takipRow['gecikti']      ?? 0),
                        'bekliyor'     => (int)($takipRow['bekliyor']     ?? 0),
                        'dokunulmamis' => (int)($takipRow['dokunulmamis'] ?? 0),
                    ],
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
                WHERE durumlar_gorusme = 1 AND Durum = 1
                ORDER BY durumlar_adi
            ");
            $kullanicilar = $db->fetchAll("
                SELECT kullanici_id as id,
                       kullanici_ad + ' ' + kullanici_soyad as ad
                FROM Kullanicilar
                WHERE kullanici_durum = 1
                ORDER BY kullanici_ad
            ");
            $urunKategorileri = $db->fetchAll("
                SELECT UrunKategorileri_id as id, UrunKategorileri_adi as ad
                FROM UrunKategorileri
                WHERE Durum = 1
                ORDER BY UrunKategorileri_adi
            ");
            echo json_encode([
                'success'          => true,
                'durumlar'         => $durumlar,
                'kullanicilar'     => $kullanicilar,
                'urunKategorileri' => $urunKategorileri,
            ]);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari arama (Select2 AJAX)
        // ----------------------------------------------------------------
        if ($action === 'cari_ara') {
            $q      = trim($_POST['q'] ?? '');
            $params = [];
            $where  = "Durum = 1";
            if ($q) {
                $where   .= " AND (Cariler_Unvan LIKE ? OR Cariler_AdSoyad LIKE ?)";
                $params[] = "%$q%";
                $params[] = "%$q%";
            }
            $cariler = $db->fetchAll("
                SELECT TOP 50 Cariler_id as id,
                       Cariler_Unvan + ' - ' + Cariler_AdSoyad as text
                FROM Cariler
                WHERE $where
                ORDER BY Cariler_Unvan
            ", $params);
            echo json_encode(['results' => $cariler]);
            exit;
        }

        // ----------------------------------------------------------------
        // Cari yetkililerini getir
        // ----------------------------------------------------------------
        if ($action === 'get_cari_yetkililer') {
            $cariId = intval($_POST['cari_id'] ?? 0);
            if (!$cariId) { echo json_encode(['success' => true, 'data' => []]); exit; }
            $data = $db->fetchAll("
                SELECT CariYetkililer_id as id,
                       CariYetkililer_AdSoyad as ad,
                       CariYetkililer_Telefon as telefon
                FROM CariYetkililer
                WHERE CariYetkililer_Cari_id = ? AND Durum = 1
                ORDER BY CariYetkililer_AdSoyad
            ", [$cariId]);
            echo json_encode(['success' => true, 'data' => $data]);
            exit;
        }

        // ----------------------------------------------------------------
        // İl / İlçe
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
        // Görüşme listele
        // ----------------------------------------------------------------
        if ($action === 'gorusme_listele') {
            $where  = ["g.Durum = 1"];
            $params = [];

            // Sadece kendi kayıtlarını gör
            if ($pagePermissions['can_view_own_records'] && !$pagePermissions['is_admin']) {
                $where[]  = "(g.IsletmeGorusmeleri_KMDP_id = ? OR g.IsletmeGorusmeleri_KSY_id = ? OR g.OlusturanKullanici = ?)";
                $params[] = $user['kullanici_id'];
                $params[] = $user['kullanici_id'];
                $params[] = $user['kullanici_id'];
            }

            $cariId     = $_POST['cari_id']      ?? '';
            $durumId    = $_POST['durum_id']      ?? '';
            $tip        = $_POST['tip']           ?? '';
            $nereden    = $_POST['nereden']        ?? '';
            $kmdpId     = $_POST['kmdp_id']        ?? '';
            $ksyId      = $_POST['ksy_id']         ?? '';
            $tarihBas   = $_POST['tarih_bas']      ?? '';
            $tarihBit   = $_POST['tarih_bit']      ?? '';
            $search     = $_POST['search']         ?? '';
            $takipDurum = $_POST['takip_durum']    ?? '';

            if ($cariId)  { $where[] = "g.IsletmeGorusmeleri_Cari_id = ?";  $params[] = $cariId; }
            if ($durumId !== '') { $where[] = "g.IsletmeGorusmeleri_Durum_id = ?"; $params[] = $durumId; }
            if ($tip)     { $where[] = "g.IsletmeGorusmeleri_Tip = ?";       $params[] = $tip; }
            if ($nereden) { $where[] = "g.IsletmeGorusmeleri_Nereden = ?";   $params[] = $nereden; }
            if ($kmdpId !== '') { $where[] = "g.IsletmeGorusmeleri_KMDP_id = ?"; $params[] = $kmdpId; }
            if ($ksyId !== '')  { $where[] = "g.IsletmeGorusmeleri_KSY_id = ?";  $params[] = $ksyId; }
            if ($tarihBas) { $where[] = "CAST(g.IsletmeGorusmeleri_GorusmeTarihi AS DATE) >= ?"; $params[] = $tarihBas; }
            if ($tarihBit) { $where[] = "CAST(g.IsletmeGorusmeleri_GorusmeTarihi AS DATE) <= ?"; $params[] = $tarihBit; }
            if ($search) {
                $where[] = "(c.Cariler_Unvan LIKE ? OR cy.CariYetkililer_AdSoyad LIKE ? OR g.IsletmeGorusmeleri_Aciklama LIKE ? OR g.IsletmeGorusmeleri_Sonuc LIKE ?)";
                $params[] = "%$search%"; $params[] = "%$search%";
                $params[] = "%$search%"; $params[] = "%$search%";
            }

            if ($takipDurum === 'gecikti') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) < CAST(GETDATE() AS DATE)";
            } elseif ($takipDurum === 'bekliyor') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NOT NULL AND CAST(g.IsletmeGorusmeleri_TakipTarihi AS DATE) >= CAST(GETDATE() AS DATE)";
            } elseif ($takipDurum === 'dokunulmamis') {
                $where[] = "g.IsletmeGorusmeleri_TakipTarihi IS NULL";
            }

            $whereClause = implode(" AND ", $where);

            $liste = $db->fetchAll("
                SELECT
                    g.IsletmeGorusmeleri_id,
                    CONVERT(VARCHAR(16), g.IsletmeGorusmeleri_GorusmeTarihi, 120)  AS GorusmeTarihi,
                    g.IsletmeGorusmeleri_KMDP_id,
                    kmdp.kullanici_ad + ' ' + kmdp.kullanici_soyad                AS KMDPAdi,
                    g.IsletmeGorusmeleri_Cari_id,
                    c.Cariler_Unvan,
                    g.IsletmeGorusmeleri_UrunKategori_id,
                    uk.UrunKategorileri_adi                                        AS UrunKategoriAdi,
                    g.IsletmeGorusmeleri_CariYetkili_id,
                    cy.CariYetkililer_AdSoyad                                      AS YetkiliAdi,
                    cy.CariYetkililer_Telefon                                      AS YetkiliTelefon,
                    g.IsletmeGorusmeleri_Nereden,
                    g.IsletmeGorusmeleri_KSY_id,
                    ksy.kullanici_ad + ' ' + ksy.kullanici_soyad                  AS KSYAdi,
                    g.IsletmeGorusmeleri_Tip,
                    g.IsletmeGorusmeleri_Durum_id,
                    d.durumlar_adi                                                 AS DurumAdi,
                    d.durumlar_renk                                                AS DurumRenk,
                    g.IsletmeGorusmeleri_Aciklama,
                    g.IsletmeGorusmeleri_Sonuc,
                    g.IsletmeGorusmeleri_TakipTarihi,
                    g.OlusturanKullanici,
                    CONVERT(VARCHAR(16), g.OlusturmaTarihi, 120)                  AS OlusturmaTarihi,
                    okul.kullanici_ad + ' ' + okul.kullanici_soyad                AS OlusturanAdi,
                    g.GuncelleyenKullanici,
                    CONVERT(VARCHAR(16), g.GuncellemeTarihi, 120)                 AS GuncellemeTarihi,
                    gkul.kullanici_ad + ' ' + gkul.kullanici_soyad               AS GuncelleyenAdi
                FROM IsletmeGorusmeleri g
                LEFT JOIN Cariler c           ON g.IsletmeGorusmeleri_Cari_id         = c.Cariler_id
                LEFT JOIN Kullanicilar kmdp   ON g.IsletmeGorusmeleri_KMDP_id         = kmdp.kullanici_id
                LEFT JOIN UrunKategorileri uk ON g.IsletmeGorusmeleri_UrunKategori_id = uk.UrunKategorileri_id
                LEFT JOIN CariYetkililer cy   ON g.IsletmeGorusmeleri_CariYetkili_id  = cy.CariYetkililer_id
                LEFT JOIN Kullanicilar ksy    ON g.IsletmeGorusmeleri_KSY_id          = ksy.kullanici_id
                LEFT JOIN tanim_durumlar d    ON g.IsletmeGorusmeleri_Durum_id        = d.durumlar_id
                LEFT JOIN Kullanicilar okul   ON g.OlusturanKullanici                 = okul.kullanici_id
                LEFT JOIN Kullanicilar gkul   ON g.GuncelleyenKullanici               = gkul.kullanici_id
                WHERE $whereClause
                ORDER BY g.IsletmeGorusmeleri_GorusmeTarihi DESC
            ", $params);

            echo json_encode(['success' => true, 'data' => $liste]);
            exit;
        }

        // ----------------------------------------------------------------
        // Görüşme ekle
        // ----------------------------------------------------------------
        if ($action === 'gorusme_ekle') {
            if (!$pagePermissions['can_add']) throw new Exception('Ekleme yetkiniz bulunmamaktadır.');

            $gorusmeTarihi  = trim($_POST['gorusme_tarihi']       ?? '');
            $kmdpId         = intval($_POST['kmdp_id']             ?? 0);
            $cariId         = intval($_POST['cari_id']             ?? 0);
            $urunKatId      = intval($_POST['urun_kategori_id']    ?? 0);
            $yetkiliId      = intval($_POST['cari_yetkili_id']     ?? 0);
            $nereden        = trim($_POST['nereden']               ?? '');
            $ksyId          = intval($_POST['ksy_id']              ?? 0);
            $tip            = trim($_POST['tip']                   ?? '');
            $durumId        = intval($_POST['durum_id']            ?? 0);
            $aciklama       = trim($_POST['aciklama']              ?? '');
            $sonuc          = trim($_POST['sonuc']                 ?? '');
            $takipTarihi    = trim($_POST['takip_tarihi']          ?? '');
            $hizliUnvan     = trim($_POST['hizli_unvan']           ?? '');
            $hizliTCNVKN    = trim($_POST['hizli_tcnvkn']          ?? '');
            $hizliIlId      = intval($_POST['hizli_il_id']         ?? 0);
            $hizliIlceId    = intval($_POST['hizli_ilce_id']       ?? 0);
            $hizliYetkili   = trim($_POST['hizli_yetkili']         ?? '');
            $hizliIletisim  = trim($_POST['hizli_iletisim']        ?? '');

            // Hızlı Cari — select ile seçilmemişse ve ünvan doluysa oluştur
            if ($hizliUnvan && !$cariId) {
                if (empty($hizliTCNVKN)) throw new Exception('Hızlı cari eklerken TC/Vergi Kimlik No zorunludur.');
                if (!$hizliIlId)         throw new Exception('Hızlı cari eklerken İl seçimi zorunludur.');
                $mevcutCari = $db->fetchOne("SELECT Cariler_id FROM Cariler WHERE Cariler_TCNVKN = ?", [$hizliTCNVKN]);
                if ($mevcutCari) throw new Exception('Bu TC/Vergi Kimlik No ile zaten bir cari kayıtlı.');
                $cariId = $db->insert('Cariler', [
                    'Cariler_Unvan'      => $hizliUnvan,
                    'Cariler_AdSoyad'    => $hizliUnvan,
                    'Cariler_TCNVKN'     => $hizliTCNVKN,
                    'Cariler_Il_id'      => $hizliIlId,
                    'Cariler_Ilce_id'    => $hizliIlceId ?: null,
                    'OlusturanKullanici' => $user['kullanici_id'],
                    'OlusturmaTarihi'    => date('Y-m-d H:i:s'),
                    'Durum'              => 1,
                ]);
            }

            // Hızlı CariYetkili — select ile seçilmemişse ve yetkili adı doluysa oluştur
            if ($hizliYetkili && $cariId && !$yetkiliId) {
                $yetkiliId = $db->insert('CariYetkililer', [
                    'CariYetkililer_Cari_id'  => $cariId,
                    'CariYetkililer_AdSoyad'  => $hizliYetkili,
                    'CariYetkililer_Telefon'  => $hizliIletisim ?: null,
                    'OlusturanKullanici'      => $user['kullanici_id'],
                    'OlusturmaTarihi'         => date('Y-m-d H:i:s'),
                    'Durum'                   => 1,
                ]);
            }

            if (empty($gorusmeTarihi)) throw new Exception('Görüşme tarihi zorunludur.');
            if (!$cariId)              throw new Exception('Cari / İşletme seçimi veya Ünvan girişi zorunludur.');
            if (empty($aciklama))      throw new Exception('Açıklama zorunludur.');
            if (empty($tip))           throw new Exception('Görüşme tipi zorunludur.');
            if (!array_key_exists($tip, TIP_LISTE)) throw new Exception('Geçersiz görüşme tipi.');
            if ($nereden && !array_key_exists($nereden, NEREDEN_LISTE)) throw new Exception('Geçersiz nereden değeri.');

            $id = $db->insert('IsletmeGorusmeleri', [
                'IsletmeGorusmeleri_GorusmeTarihi'   => date('Y-m-d H:i:s', strtotime($gorusmeTarihi)),
                'IsletmeGorusmeleri_KMDP_id'         => $kmdpId    ?: null,
                'IsletmeGorusmeleri_Cari_id'         => $cariId,
                'IsletmeGorusmeleri_UrunKategori_id' => $urunKatId  ?: null,
                'IsletmeGorusmeleri_CariYetkili_id'  => $yetkiliId  ?: null,
                'IsletmeGorusmeleri_Nereden'         => $nereden    ?: null,
                'IsletmeGorusmeleri_KSY_id'          => $ksyId      ?: null,
                'IsletmeGorusmeleri_Tip'             => $tip,
                'IsletmeGorusmeleri_Durum_id'        => $durumId ?: null,
                'IsletmeGorusmeleri_Aciklama'        => $aciklama   ?: null,
                'IsletmeGorusmeleri_Sonuc'           => $sonuc      ?: null,
                'IsletmeGorusmeleri_TakipTarihi'     => ($takipTarihi && $durumId == 3) ? date('Y-m-d H:i:s', strtotime($takipTarihi)) : null,
                'OlusturanKullanici'                 => $user['kullanici_id'],
                'OlusturmaTarihi'                    => date('Y-m-d H:i:s'),
                'Durum'                              => 1,
            ]);

            echo json_encode(['success' => true, 'message' => 'Görüşme kaydedildi.', 'id' => $id]);
            exit;
        }

        // ----------------------------------------------------------------
        // Görüşme güncelle
        // ----------------------------------------------------------------
        if ($action === 'gorusme_guncelle') {
            if (!$pagePermissions['can_edit']) throw new Exception('Düzenleme yetkiniz bulunmamaktadır.');

            $id             = intval($_POST['id']                  ?? 0);
            $gorusmeTarihi  = trim($_POST['gorusme_tarihi']        ?? '');
            $kmdpId         = intval($_POST['kmdp_id']             ?? 0);
            $cariId         = intval($_POST['cari_id']             ?? 0);
            $urunKatId      = intval($_POST['urun_kategori_id']    ?? 0);
            $yetkiliId      = intval($_POST['cari_yetkili_id']     ?? 0);
            $nereden        = trim($_POST['nereden']               ?? '');
            $ksyId          = intval($_POST['ksy_id']              ?? 0);
            $tip            = trim($_POST['tip']                   ?? '');
            $durumId        = intval($_POST['durum_id']            ?? 0);
            $aciklama       = trim($_POST['aciklama']              ?? '');
            $sonuc          = trim($_POST['sonuc']                 ?? '');
            $takipTarihi    = trim($_POST['takip_tarihi']          ?? '');
            $hizliUnvan     = trim($_POST['hizli_unvan']           ?? '');
            $hizliTCNVKN    = trim($_POST['hizli_tcnvkn']          ?? '');
            $hizliIlId      = intval($_POST['hizli_il_id']         ?? 0);
            $hizliIlceId    = intval($_POST['hizli_ilce_id']       ?? 0);
            $hizliYetkili   = trim($_POST['hizli_yetkili']         ?? '');
            $hizliIletisim  = trim($_POST['hizli_iletisim']        ?? '');

            // Hızlı Cari
            if ($hizliUnvan && !$cariId) {
                if (empty($hizliTCNVKN)) throw new Exception('Hızlı cari eklerken TC/Vergi Kimlik No zorunludur.');
                if (!$hizliIlId)         throw new Exception('Hızlı cari eklerken İl seçimi zorunludur.');
                $mevcutCari = $db->fetchOne("SELECT Cariler_id FROM Cariler WHERE Cariler_TCNVKN = ?", [$hizliTCNVKN]);
                if ($mevcutCari) throw new Exception('Bu TC/Vergi Kimlik No ile zaten bir cari kayıtlı.');
                $cariId = $db->insert('Cariler', [
                    'Cariler_Unvan'      => $hizliUnvan,
                    'Cariler_AdSoyad'    => $hizliUnvan,
                    'Cariler_TCNVKN'     => $hizliTCNVKN,
                    'Cariler_Il_id'      => $hizliIlId,
                    'Cariler_Ilce_id'    => $hizliIlceId ?: null,
                    'OlusturanKullanici' => $user['kullanici_id'],
                    'OlusturmaTarihi'    => date('Y-m-d H:i:s'),
                    'Durum'              => 1,
                ]);
            }

            // Hızlı CariYetkili
            if ($hizliYetkili && $cariId && !$yetkiliId) {
                $yetkiliId = $db->insert('CariYetkililer', [
                    'CariYetkililer_Cari_id'  => $cariId,
                    'CariYetkililer_AdSoyad'  => $hizliYetkili,
                    'CariYetkililer_Telefon'  => $hizliIletisim ?: null,
                    'OlusturanKullanici'      => $user['kullanici_id'],
                    'OlusturmaTarihi'         => date('Y-m-d H:i:s'),
                    'Durum'                   => 1,
                ]);
            }

            if ($id <= 0)              throw new Exception('Geçersiz kayıt.');
            if (empty($gorusmeTarihi)) throw new Exception('Görüşme tarihi zorunludur.');
            if (!$cariId)              throw new Exception('Cari / İşletme seçimi veya Ünvan girişi zorunludur.');
            if (empty($aciklama))      throw new Exception('Açıklama zorunludur.');
            if (empty($tip))           throw new Exception('Görüşme tipi zorunludur.');
            if (!array_key_exists($tip, TIP_LISTE)) throw new Exception('Geçersiz görüşme tipi.');
            if ($nereden && !array_key_exists($nereden, NEREDEN_LISTE)) throw new Exception('Geçersiz nereden değeri.');

            $db->update('IsletmeGorusmeleri', [
                'IsletmeGorusmeleri_GorusmeTarihi'   => date('Y-m-d H:i:s', strtotime($gorusmeTarihi)),
                'IsletmeGorusmeleri_KMDP_id'         => $kmdpId    ?: null,
                'IsletmeGorusmeleri_Cari_id'         => $cariId,
                'IsletmeGorusmeleri_UrunKategori_id' => $urunKatId  ?: null,
                'IsletmeGorusmeleri_CariYetkili_id'  => $yetkiliId  ?: null,
                'IsletmeGorusmeleri_Nereden'         => $nereden    ?: null,
                'IsletmeGorusmeleri_KSY_id'          => $ksyId      ?: null,
                'IsletmeGorusmeleri_Tip'             => $tip,
                'IsletmeGorusmeleri_Durum_id'        => $durumId ?: null,
                'IsletmeGorusmeleri_Aciklama'        => $aciklama   ?: null,
                'IsletmeGorusmeleri_Sonuc'           => $sonuc      ?: null,
                'IsletmeGorusmeleri_TakipTarihi'     => ($takipTarihi && $durumId == 3) ? date('Y-m-d H:i:s', strtotime($takipTarihi)) : null,
                'GuncelleyenKullanici'               => $user['kullanici_id'],
                'GuncellemeTarihi'                   => date('Y-m-d H:i:s'),
            ], ['IsletmeGorusmeleri_id' => $id]);

            echo json_encode(['success' => true, 'message' => 'Görüşme güncellendi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Görüşme sil
        // ----------------------------------------------------------------
        if ($action === 'gorusme_sil') {
            if (!$pagePermissions['can_delete']) throw new Exception('Silme yetkiniz bulunmamaktadır.');

            $id = intval($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Geçersiz kayıt.');

            $db->update('IsletmeGorusmeleri',
                ['Durum' => 0, 'GuncelleyenKullanici' => $user['kullanici_id'], 'GuncellemeTarihi' => date('Y-m-d H:i:s')],
                ['IsletmeGorusmeleri_id' => $id]
            );
            echo json_encode(['success' => true, 'message' => 'Görüşme silindi.']);
            exit;
        }

        // ----------------------------------------------------------------
        // Excel Toplu Import
        // ----------------------------------------------------------------
        if ($action === 'excel_import') {
            if (!$pagePermissions['can_add']) throw new Exception('Ekleme yetkiniz bulunmamaktadır.');

            $rows         = json_decode($_POST['rows'] ?? '[]', true);
            $varsayilanTip = $_POST['varsayilan_tip'] ?? 'TELEFON';
            if (!array_key_exists($varsayilanTip, TIP_LISTE)) $varsayilanTip = 'TELEFON';

            if (empty($rows)) throw new Exception('Yüklenecek satır bulunamadı.');

            // Lookup map'leri önceden hazırla
            $kullanicilar = $db->fetchAll("SELECT kullanici_id, kullanici_ad, kullanici_soyad FROM Kullanicilar WHERE kullanici_durum = 1");
            $kullaniciMap = [];
            foreach ($kullanicilar as $k) {
                $tam  = mb_strtoupper(trim($k['kullanici_ad'] . ' ' . $k['kullanici_soyad']), 'UTF-8');
                $ilk  = mb_strtoupper(trim($k['kullanici_ad']), 'UTF-8');
                $kullaniciMap[$tam] = $k['kullanici_id'];
                if (!isset($kullaniciMap[$ilk])) $kullaniciMap[$ilk] = $k['kullanici_id'];
            }

            $durumlar = $db->fetchAll("SELECT durumlar_id, durumlar_adi FROM tanim_durumlar WHERE Durum = 1");
            $durumMap = [];
            foreach ($durumlar as $d) $durumMap[mb_strtoupper(trim($d['durumlar_adi']), 'UTF-8')] = $d['durumlar_id'];

            $kategoriler = $db->fetchAll("SELECT UrunKategorileri_id, UrunKategorileri_adi FROM UrunKategorileri WHERE Durum = 1");
            $kategoriMap = [];
            foreach ($kategoriler as $k) $kategoriMap[mb_strtoupper(trim($k['UrunKategorileri_adi']), 'UTF-8')] = $k['UrunKategorileri_id'];

            $neredenMap = [
                'SFA'            => 'SFA',
                'ÇAĞRI MERKEZİ' => 'CAGRI_MERKEZI',
                'CAGRI MERKEZI'  => 'CAGRI_MERKEZI',
                'SAHA'           => 'SAHA',
            ];

            $basari = 0;
            $hatalar = [];

            foreach ($rows as $i => $row) {
                $satirNo = $i + 2;
                try {
                    $tarih     = trim($row['tarih']    ?? '');
                    $kmdpAdi   = mb_strtoupper(trim($row['kmdp']     ?? ''), 'UTF-8');
                    $firmaAdi  = trim($row['firma_adi'] ?? '');
                    $urunKat   = mb_strtoupper(trim($row['urun']     ?? ''), 'UTF-8');
                    $yetkiliAd = trim($row['yetkili']  ?? '');
                    $iletisim  = trim($row['iletisim'] ?? '');
                    $bolgeAdi  = mb_strtoupper(trim($row['bolge']   ?? ''), 'UTF-8');
                    $neredenRaw = mb_strtoupper(trim($row['nereden'] ?? ''), 'UTF-8');
                    $ksyAdi    = mb_strtoupper(trim($row['ksy']      ?? ''), 'UTF-8');
                    $durumAdi  = mb_strtoupper(trim($row['durum']    ?? ''), 'UTF-8');
                    $aciklama  = trim($row['aciklama'] ?? '');
                    $sonuc     = trim($row['sonuc']    ?? '');

                    if (empty($firmaAdi)) throw new Exception('Firma adı boş');
                    if (empty($tarih))    throw new Exception('Tarih boş');

                    $parsed = strtotime(str_replace('.', '-', $tarih));
                    if (!$parsed) throw new Exception("Geçersiz tarih: $tarih");
                    $gorusmeTarihi = date('Y-m-d H:i:s', $parsed);

                    // Kullanıcı eşleştirme
                    $kmdpId = $kullaniciMap[$kmdpAdi] ?? null;
                    $ksyId  = $kullaniciMap[$ksyAdi]  ?? null;

                    // Ürün kategorisi
                    $urunKatId = $kategoriMap[$urunKat] ?? null;

                    // Bölge → İlçe adından il+ilçe ID bul (Cariler için)
                    $ilId   = null;
                    $ilceId = null;
                    if ($bolgeAdi) {
                        $ilceRow = $db->fetchOne(
                            "SELECT ai.ilceId, ai.SehirId FROM Adres_Ilceler ai WHERE UPPER(ai.IlceAdi) = ?",
                            [$bolgeAdi]
                        );
                        if ($ilceRow) {
                            $ilceId = $ilceRow['ilceId'];
                            $ilId   = $ilceRow['SehirId'];
                        }
                    }

                    // Nereden
                    $nereden = $neredenMap[$neredenRaw] ?? null;

                    // Durum
                    $durumId = $durumMap[$durumAdi] ?? null;

                    // Cari: önce Unvan ile ara, yoksa oluştur
                    $cariRow = $db->fetchOne("SELECT Cariler_id FROM Cariler WHERE UPPER(Cariler_Unvan) = ? AND Durum = 1", [mb_strtoupper($firmaAdi, 'UTF-8')]);
                    if ($cariRow) {
                        $cariId = $cariRow['Cariler_id'];
                    } else {
                        $cariId = $db->insert('Cariler', [
                            'Cariler_Unvan'      => $firmaAdi,
                            'Cariler_AdSoyad'    => $firmaAdi,
                            'Cariler_Il_id'      => $ilId,
                            'Cariler_Ilce_id'    => $ilceId,
                            'OlusturanKullanici' => $user['kullanici_id'],
                            'OlusturmaTarihi'    => date('Y-m-d H:i:s'),
                            'Durum'              => 1,
                        ]);
                    }

                    // CariYetkili: ada göre bul, yoksa oluştur
                    $yetkiliId = null;
                    if ($yetkiliAd) {
                        $yetkiliRow = $db->fetchOne(
                            "SELECT CariYetkililer_id FROM CariYetkililer WHERE CariYetkililer_Cari_id = ? AND UPPER(CariYetkililer_AdSoyad) = ? AND Durum = 1",
                            [$cariId, mb_strtoupper($yetkiliAd, 'UTF-8')]
                        );
                        if ($yetkiliRow) {
                            $yetkiliId = $yetkiliRow['CariYetkililer_id'];
                        } else {
                            $yetkiliId = $db->insert('CariYetkililer', [
                                'CariYetkililer_Cari_id'  => $cariId,
                                'CariYetkililer_AdSoyad'  => $yetkiliAd,
                                'CariYetkililer_Telefon'  => $iletisim ?: null,
                                'OlusturanKullanici'      => $user['kullanici_id'],
                                'OlusturmaTarihi'         => date('Y-m-d H:i:s'),
                                'Durum'                   => 1,
                            ]);
                        }
                    }

                    $db->insert('IsletmeGorusmeleri', [
                        'IsletmeGorusmeleri_GorusmeTarihi'   => $gorusmeTarihi,
                        'IsletmeGorusmeleri_KMDP_id'         => $kmdpId,
                        'IsletmeGorusmeleri_Cari_id'         => $cariId,
                        'IsletmeGorusmeleri_UrunKategori_id' => $urunKatId,
                        'IsletmeGorusmeleri_CariYetkili_id'  => $yetkiliId,
                        'IsletmeGorusmeleri_Nereden'         => $nereden,
                        'IsletmeGorusmeleri_KSY_id'          => $ksyId,
                        'IsletmeGorusmeleri_Tip'             => $varsayilanTip,
                        'IsletmeGorusmeleri_Durum_id'        => $durumId,
                        'IsletmeGorusmeleri_Aciklama'        => $aciklama ?: null,
                        'IsletmeGorusmeleri_Sonuc'           => $sonuc    ?: null,
                        'OlusturanKullanici'                 => $user['kullanici_id'],
                        'OlusturmaTarihi'                    => date('Y-m-d H:i:s'),
                        'Durum'                              => 1,
                    ]);

                    $basari++;
                } catch (Exception $e) {
                    $hatalar[] = "Satır $satirNo: " . $e->getMessage();
                }
            }

            echo json_encode(['success' => true, 'basari' => $basari, 'hatalar' => $hatalar]);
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
    <style>
        .tip-badge { font-size: 0.75rem; padding: 3px 8px; border-radius: 4px; font-weight: 500; }
        .tip-TELEFON   { background: #e3f2fd; color: #1565c0; }
        .tip-YUZYUZE   { background: #e8f5e9; color: #2e7d32; }
        .tip-WHATSAPP  { background: #f3e5f5; color: #6a1b9a; }
        .tip-DIGER     { background: #fff3e0; color: #e65100; }
        .nereden-badge { font-size: 0.72rem; padding: 2px 7px; border-radius: 4px; font-weight: 500; }
        .nereden-SFA           { background: #e8eaf6; color: #283593; }
        .nereden-CAGRI_MERKEZI { background: #fce4ec; color: #880e4f; }
        .nereden-SAHA          { background: #e0f2f1; color: #004d40; }
        .info-box-clickable { cursor: pointer; transition: transform .1s ease, box-shadow .1s ease; }
        .info-box-clickable:hover { transform: translateY(-2px); box-shadow: 0 3px 10px rgba(0,0,0,.15); }
        .info-box-active { outline: 2px solid #0d6efd; outline-offset: 1px; }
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

                <!-- InfoBoxes (Durum başına + Takip — filtreye göre güncellenir) -->
                <div class="row mb-3" id="infoBoxContainer"></div>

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
                                    <label class="form-label">Ünvan (Cari)</label>
                                    <select class="form-select" name="cari_id" id="filter_cari_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" name="durum_id" id="filter_durum_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Görüşme Tipi</label>
                                    <select class="form-select" name="tip" id="filter_tip">
                                        <option value="">Tümü</option>
                                        <option value="TELEFON">Telefon</option>
                                        <option value="YUZYUZE">Yüzyüze</option>
                                        <option value="WHATSAPP">WhatsApp</option>
                                        <option value="DIGER">Diğer</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Nereden</label>
                                    <select class="form-select" name="nereden" id="filter_nereden">
                                        <option value="">Tümü</option>
                                        <option value="SFA">SFA</option>
                                        <option value="CAGRI_MERKEZI">ÇAĞRI MERKEZİ</option>
                                        <option value="SAHA">SAHA</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">KMDP</label>
                                    <select class="form-select" name="kmdp_id" id="filter_kmdp_id">
                                        <option value="">Tümü</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">KSY</label>
                                    <select class="form-select" name="ksy_id" id="filter_ksy_id">
                                        <option value="">Tümü</option>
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
                                <div class="col-md-3">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" name="search" id="filter_search" placeholder="Ünvan, yetkili, açıklama, sonuç...">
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
                        <h3 class="card-title">Görüşmeler</h3>
                        <div class="card-tools d-flex gap-1">
                            <button type="button" class="btn btn-outline-success btn-sm" id="btnExcelIndir">
                                <i class="bi bi-download"></i> Excel İndir
                            </button>
                            <?php if ($pagePermissions['can_add']): ?>
                            <button type="button" class="btn btn-success btn-sm" id="btnExcelYukle">
                                <i class="bi bi-file-earmark-excel"></i> Excel Yükle
                            </button>
                            <button type="button" class="btn btn-primary btn-sm" id="btnYeniGorusme">
                                <i class="bi bi-plus-circle"></i> Yeni Görüşme
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body table-responsive">
                        <table id="gorusmeTable" class="table table-bordered table-striped table-hover" style="width:100%">
                            <thead>
                                <tr>
                                    <th>GÖRÜŞME TARİHİ</th>
                                    <th>KMDP</th>
                                    <th>ÜNVAN</th>
                                    <th>ÜRÜN K.</th>
                                    <th>YETKİLİ ADI</th>
                                    <th>İLETİŞİM</th>
                                    <th>NEREDEN</th>
                                    <th>KSY</th>
                                    <th>GÖRÜŞME TİPİ</th>
                                    <th>DURUM</th>
                                    <th>TAKİP</th>
                                    <th>AÇIKLAMA</th>
                                    <th>SONUÇ</th>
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
     MODAL: Görüşme Ekle / Düzenle
================================================================ -->
<div class="modal fade" id="gorusmeModal" tabindex="-1" aria-labelledby="gorusmeModalLabel" aria-hidden="true" data-bs-focus="false">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gorusmeModalLabel">Yeni Görüşme</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="gorusmeForm" novalidate>
                <input type="hidden" id="gorusme_id" name="id">
                <div class="modal-body">
                    <div class="row g-3">

                        <!-- Görüşme Tarihi -->
                        <div class="col-md-4">
                            <label class="form-label">Görüşme Tarihi <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control" name="gorusme_tarihi" id="gorusme_tarihi" required>
                        </div>

                        <!-- KMDP -->
                        <div class="col-md-4">
                            <label class="form-label">KMDP</label>
                            <select class="form-select" name="kmdp_id" id="gorusme_kmdp_id">
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>

                        <!-- KSY -->
                        <div class="col-md-4">
                            <label class="form-label">KSY</label>
                            <select class="form-select" name="ksy_id" id="gorusme_ksy_id">
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>

                        <!-- Cari -->
                        <div class="col-md-6">
                            <label class="form-label">Ünvan (Cari / İşletme) <span class="text-danger">*</span></label>
                            <select class="form-select" name="cari_id" id="gorusme_cari_id" required>
                                <option value="">Arayın veya seçin...</option>
                            </select>
                        </div>

                        <!-- Ürün Kategorisi -->
                        <div class="col-md-6">
                            <label class="form-label">Ürün Kategorisi</label>
                            <select class="form-select" name="urun_kategori_id" id="gorusme_urun_kategori_id">
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>

                        <!-- Yetkili Adı (Cari seçilince yüklenir) -->
                        <div class="col-md-6">
                            <label class="form-label">Yetkili Adı</label>
                            <select class="form-select" name="cari_yetkili_id" id="gorusme_cari_yetkili_id">
                                <option value="">Önce cari seçin...</option>
                            </select>
                            <small class="text-muted" id="yetkili_telefon_goster"></small>
                        </div>

                        <!-- Hızlı Kayıt Bölümü -->
                        <div class="col-12">
                            <div class="d-flex align-items-center gap-2">
                                <hr class="flex-grow-1 my-0">
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="btnToggleHizliKayit">
                                    <i class="bi bi-plus-circle me-1"></i>Yeni Cari / Yetkili Ekle
                                </button>
                                <hr class="flex-grow-1 my-0">
                            </div>
                        </div>

                        <div id="hizliKayitSection" class="col-12" style="display:none">
                            <div class="border border-warning rounded p-3 bg-warning bg-opacity-10">
                                <div class="row g-2">
                                    <div class="col-md-4">
                                        <label class="form-label fw-semibold">Ünvan <span class="text-danger">*</span> <small class="text-muted fw-normal">(yeni cari)</small></label>
                                        <input type="text" class="form-control" name="hizli_unvan" id="hizli_unvan" maxlength="200" placeholder="İşletme ünvanı...">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label fw-semibold">TC / Vergi Kimlik No <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="hizli_tcnvkn" id="hizli_tcnvkn" maxlength="11" placeholder="TC veya VKN...">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label fw-semibold">İl <span class="text-danger">*</span></label>
                                        <select class="form-select" name="hizli_il_id" id="hizli_il_id">
                                            <option value="">Seçiniz...</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label fw-semibold">İlçe <span class="text-danger">*</span></label>
                                        <select class="form-select" name="hizli_ilce_id" id="hizli_ilce_id">
                                            <option value="">Önce il...</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label fw-semibold">Yetkili Adı</label>
                                        <input type="text" class="form-control" name="hizli_yetkili" id="hizli_yetkili" maxlength="200" placeholder="Ad Soyad...">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label fw-semibold">İletişim (Telefon)</label>
                                        <input type="text" class="form-control" name="hizli_iletisim" id="hizli_iletisim" maxlength="20" placeholder="5XXXXXXXXX">
                                    </div>
                                </div>
                                <div class="mt-2">
                                    <small class="text-warning-emphasis"><i class="bi bi-info-circle me-1"></i>Ünvan, TC/VKN ve İl doldurulursa kaydederken otomatik <strong>Cari</strong> ve <strong>CariYetkili</strong> kaydı oluşturulur. Üstten seçim yapılmışsa bu alan göz ardı edilir.</small>
                                </div>
                            </div>
                        </div>

                        <!-- Nereden -->
                        <div class="col-md-4">
                            <label class="form-label">Nereden</label>
                            <select class="form-select" name="nereden" id="gorusme_nereden">
                                <option value="">Seçiniz...</option>
                                <option value="SFA">SFA</option>
                                <option value="CAGRI_MERKEZI">ÇAĞRI MERKEZİ</option>
                                <option value="SAHA">SAHA</option>
                            </select>
                        </div>

                        <!-- Görüşme Tipi -->
                        <div class="col-md-4">
                            <label class="form-label">Görüşme Tipi <span class="text-danger">*</span></label>
                            <select class="form-select" name="tip" id="gorusme_tip" required>
                                <option value="">Seçiniz...</option>
                                <option value="TELEFON">Telefon</option>
                                <option value="YUZYUZE">Yüzyüze</option>
                                <option value="WHATSAPP">WhatsApp</option>
                                <option value="DIGER">Diğer</option>
                            </select>
                        </div>

                        <!-- Durum -->
                        <div class="col-md-4">
                            <label class="form-label">Durum</label>
                            <select class="form-select" name="durum_id" id="gorusme_durum_id">
                                <option value="">Seçiniz...</option>
                            </select>
                        </div>

                        <!-- Takip Tarihi (yalnızca Durum = Takip Gerekli seçilince görünür) -->
                        <div class="col-md-4" id="takip_tarihi_wrap" style="display:none">
                            <label class="form-label">⚠️ Takip Tarihi <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control border-warning" name="takip_tarihi" id="gorusme_takip_tarihi">
                        </div>

                        <!-- Açıklama -->
                        <div class="col-md-6">
                            <label class="form-label">Açıklama <span class="text-danger">*</span></label>
                            <textarea class="form-control" name="aciklama" id="gorusme_aciklama" rows="3" maxlength="4000" required></textarea>
                        </div>

                        <!-- Sonuç -->
                        <div class="col-md-6">
                            <label class="form-label">Sonuç</label>
                            <textarea class="form-control" name="sonuc" id="gorusme_sonuc" rows="3" maxlength="4000"></textarea>
                        </div>

                        <!-- Oluşturan / Güncelleyen (sadece düzenleme modunda) -->
                        <div class="col-12" id="gorusme_meta_bilgi" style="display:none">
                            <div class="border rounded px-3 py-2 bg-light d-flex flex-wrap gap-4">
                                <small class="text-muted">
                                    <i class="bi bi-person-plus me-1"></i>
                                    <strong>Oluşturan:</strong>
                                    <span id="gorusme_olusturan_adi">-</span>
                                    <span class="ms-1 text-secondary" id="gorusme_olusturma_tarihi"></span>
                                </small>
                                <small class="text-muted">
                                    <i class="bi bi-person-check me-1"></i>
                                    <strong>Güncelleyen:</strong>
                                    <span id="gorusme_guncelle_adi">-</span>
                                    <span class="ms-1 text-secondary" id="gorusme_guncelleme_tarihi"></span>
                                </small>
                            </div>
                        </div>

                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-primary" id="btnGorusmeKaydet">
                        <i class="bi bi-save"></i> Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ================================================================
     MODAL: Excel Import
================================================================ -->
<div class="modal fade" id="excelImportModal" tabindex="-1" aria-labelledby="excelImportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="excelImportModalLabel"><i class="bi bi-file-earmark-excel me-1"></i> Excel ile Toplu Görüşme Yükle</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">

                <!-- Sütun rehberi -->
                <div class="alert alert-info py-2 mb-3">
                    <strong>Beklenen sütun sırası:</strong>
                    <span class="badge bg-secondary me-1">TARİH</span>
                    <span class="badge bg-secondary me-1">KMDP</span>
                    <span class="badge bg-secondary me-1">FİRMA ADI</span>
                    <span class="badge bg-secondary me-1">ÜRÜN</span>
                    <span class="badge bg-secondary me-1">YETKİLİ ADI</span>
                    <span class="badge bg-secondary me-1">İLETİŞİM</span>
                    <span class="badge bg-secondary me-1">BÖLGE</span>
                    <span class="badge bg-secondary me-1">NEREDEN</span>
                    <span class="badge bg-secondary me-1">KSY</span>
                    <span class="badge bg-secondary me-1">DURUM</span>
                    <span class="badge bg-secondary me-1">AÇIKLAMA</span>
                    <span class="badge bg-secondary me-1">SONUÇ</span>
                    <br><small class="text-muted mt-1 d-block">1. satır başlık olmalıdır. Firma Adı eşleşmezse otomatik yeni cari oluşturulur.</small>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Excel Dosyası <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" id="excelDosya" accept=".xlsx,.xls,.csv">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Varsayılan Görüşme Tipi</label>
                        <select class="form-select" id="importVarsayilanTip">
                            <option value="TELEFON">Telefon</option>
                            <option value="YUZYUZE">Yüzyüze</option>
                            <option value="WHATSAPP">WhatsApp</option>
                            <option value="DIGER">Diğer</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <button type="button" class="btn btn-outline-primary w-100" id="btnExcelOnizle">
                            <i class="bi bi-eye"></i> Önizle
                        </button>
                    </div>
                </div>

                <!-- Önizleme tablosu -->
                <div id="excelOnizlemeWrap" style="display:none">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-semibold" id="excelSatirBilgi"></span>
                        <small class="text-muted">İlk 5 satır gösteriliyor</small>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered table-hover" id="excelOnizlemeTable">
                            <thead class="table-dark">
                                <tr>
                                    <th>TARİH</th><th>KMDP</th><th>FİRMA ADI</th><th>ÜRÜN</th>
                                    <th>YETKİLİ ADI</th><th>İLETİŞİM</th><th>BÖLGE</th><th>NEREDEN</th>
                                    <th>KSY</th><th>DURUM</th><th>AÇIKLAMA</th><th>SONUÇ</th>
                                </tr>
                            </thead>
                            <tbody id="excelOnizlemeTbody"></tbody>
                        </table>
                    </div>
                </div>

                <!-- Sonuç -->
                <div id="importSonucWrap" style="display:none">
                    <div id="importSonucIcerik"></div>
                </div>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
                <button type="button" class="btn btn-success" id="btnImportBaslat" style="display:none">
                    <i class="bi bi-upload"></i> Yüklemeyi Başlat
                </button>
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
<script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
<script src="/Admin/assets/js/custom.js"></script>

<script>
const PAGE_URL   = '/Admin/pages/isletme-gorusmeleri.php';
const FILTER_KEY = 'isletme_gorusmeleri_filters';
const permissions = <?= json_encode($pagePermissions) ?>;

const TIP_ETIKETLER = {
    TELEFON:  '<span class="tip-badge tip-TELEFON">📞 Telefon</span>',
    YUZYUZE:  '<span class="tip-badge tip-YUZYUZE">🤝 Yüzyüze</span>',
    WHATSAPP: '<span class="tip-badge tip-WHATSAPP">💬 WhatsApp</span>',
    DIGER:    '<span class="tip-badge tip-DIGER">📋 Diğer</span>',
};

const NEREDEN_ETIKETLER = {
    SFA:           '<span class="nereden-badge nereden-SFA">SFA</span>',
    CAGRI_MERKEZI: '<span class="nereden-badge nereden-CAGRI_MERKEZI">ÇAĞRI MERKEZİ</span>',
    SAHA:          '<span class="nereden-badge nereden-SAHA">SAHA</span>',
};

let table, gorusmeModal, currentFilters = {};

function post(data) { return $.post(PAGE_URL, data); }

// ----------------------------------------------------------------
// Stats
// ----------------------------------------------------------------
function loadStats() {
    post({ action: 'stats', ...currentFilters }).done(res => {
        if (!res.success) return;

        const durumlar = res.data.durumlar || [];
        const takip    = res.data.takip || { gecikti: 0, bekliyor: 0, dokunulmamis: 0 };
        const kutuSayisi = durumlar.length + 3;                 // durumlar + 3 takip kutusu
        const colClass = kutuSayisi >= 6 ? 'col-6 col-sm-4 col-lg-2'
                       : kutuSayisi === 5 ? 'col-6 col-sm-4 col-md-2'
                       : 'col-12 col-sm-6 col-md-3';

        let html = '';

        // Durum kutuları (tanim_durumlar renkleriyle)
        durumlar.forEach(d => {
            const renk  = d.renk || '#6c757d';
            const aktif = String(currentFilters.durum_id ?? '') === String(d.id);
            html += `
                <div class="${colClass}">
                    <div class="info-box info-box-clickable ${aktif ? 'info-box-active' : ''}"
                         data-filter-type="durum" data-filter-value="${d.id}">
                        <span class="info-box-icon shadow-sm" style="background:${renk};color:#fff">
                            <i class="bi bi-circle-fill"></i>
                        </span>
                        <div class="info-box-content">
                            <span class="info-box-text">${d.adi}</span>
                            <span class="info-box-number">${d.sayi}</span>
                        </div>
                    </div>
                </div>`;
        });

        // Takip kutuları — takip tarihine göre kırılım
        const takipKutulari = [
            { adi: '⚠️ Gecikti!',    sayi: takip.gecikti,      bg: 'text-bg-danger',    ikon: 'bi-exclamation-triangle', val: 'gecikti' },
            { adi: 'Bekliyor',       sayi: takip.bekliyor,     bg: 'text-bg-warning',   ikon: 'bi-clock-history',        val: 'bekliyor' },
            { adi: 'Dokunulmamış',   sayi: takip.dokunulmamis, bg: 'text-bg-secondary', ikon: 'bi-dash-circle',          val: 'dokunulmamis' },
        ];
        takipKutulari.forEach(t => {
            const aktif = (currentFilters.takip_durum ?? '') === t.val;
            html += `
                <div class="${colClass}">
                    <div class="info-box info-box-clickable ${aktif ? 'info-box-active' : ''}"
                         data-filter-type="takip" data-filter-value="${t.val}">
                        <span class="info-box-icon ${t.bg} shadow-sm"><i class="bi ${t.ikon}"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">${t.adi}</span>
                            <span class="info-box-number">${t.sayi}</span>
                        </div>
                    </div>
                </div>`;
        });

        $('#infoBoxContainer').html(html);
    });
}

// ----------------------------------------------------------------
// Select2 yardımcılar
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
        dropdownParent: $('body'),
        language: { noResults: () => 'Sonuç bulunamadı', searching: () => 'Aranıyor...' }
    });
}
function initCariSelect2(selector, parent) {
    $(selector).select2({
        theme: 'bootstrap-5', width: '100%', allowClear: true,
        dropdownParent: parent ? $('body') : null,
        placeholder: 'Cari ara...',
        minimumInputLength: 0,
        ajax: {
            url: PAGE_URL, type: 'POST', dataType: 'json', delay: 250,
            data: params => ({ action: 'cari_ara', q: params.term || '' }),
            processResults: data => ({ results: data.results || [] }),
            cache: true,
        },
        language: { noResults: () => 'Cari bulunamadı', searching: () => 'Aranıyor...' }
    });
}

// NOT: Modal içi Select2 dropdown'ları body'ye eklendiğinden (mobil opsiyon
// seçimi için, v1.9.2), Bootstrap 5 modal focus-trap'i body'deki arama
// kutusundan odağı çalıp yazı yazılmasını engelliyordu. Çözüm: modal'a
// data-bs-focus="false" verilerek focus-trap tamamen kapatıldı (v1.9.4).
// Böylece ek JS focus hack'ine gerek kalmadı; hem masaüstü hem mobil çalışır.

// ----------------------------------------------------------------
// Lookups (durumlar, kullanicilar, urun kategorileri)
// ----------------------------------------------------------------
function loadLookups(callback) {
    post({ action: 'get_lookups' }).done(res => {
        if (!res.success) return;

        // Durumlar
        res.durumlar.forEach(d => {
            const opt = `<option value="${d.durumlar_id}" data-renk="${d.durumlar_renk}">${d.durumlar_adi}</option>`;
            $('#filter_durum_id, #gorusme_durum_id').append(opt);
        });

        // Kullanıcılar → KMDP, KSY filtreleri + modal
        res.kullanicilar.forEach(k => {
            const opt = `<option value="${k.id}">${k.ad}</option>`;
            $('#filter_kmdp_id, #filter_ksy_id, #gorusme_kmdp_id, #gorusme_ksy_id').append(opt);
        });

        // Ürün kategorileri
        res.urunKategorileri.forEach(u => {
            $('#gorusme_urun_kategori_id').append(`<option value="${u.id}">${u.ad}</option>`);
        });

        if (callback) callback();
    });
}

// ----------------------------------------------------------------
// Cari yetkililerini yükle
// ----------------------------------------------------------------
function loadCariYetkililer(cariId, selectedId) {
    const $sel = $('#gorusme_cari_yetkili_id');
    if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
    $sel.find('option').remove().end().append('<option value="">Seçiniz...</option>');
    $('#yetkili_telefon_goster').text('');

    if (!cariId) {
        $sel.append('<option value="" disabled>Önce cari seçin...</option>');
        initSelect2Modal('#gorusme_cari_yetkili_id', '#gorusmeModal');
        return;
    }
    post({ action: 'get_cari_yetkililer', cari_id: cariId }).done(res => {
        if (!res.success) return;
        res.data.forEach(y => {
            $sel.append(`<option value="${y.id}" data-tel="${y.telefon || ''}">${y.ad}</option>`);
        });
        if (selectedId) {
            $sel.val(selectedId);
            const tel = $sel.find(`option[value="${selectedId}"]`).data('tel') || '';
            $('#yetkili_telefon_goster').text(tel ? '📞 ' + tel : '');
        }
        initSelect2Modal('#gorusme_cari_yetkili_id', '#gorusmeModal');
    });
}

// ----------------------------------------------------------------
// DataTable
// ----------------------------------------------------------------
function initDataTable() {
    table = $('#gorusmeTable').DataTable({
        processing: true,
        scrollX:    true,
        autoWidth:  false,
        language:   { url: '//cdn.datatables.net/plug-ins/1.13.7/i18n/tr.json' },
        ajax: {
            url:     PAGE_URL,
            type:    'POST',
            data:    () => ({ action: 'gorusme_listele', ...currentFilters }),
            dataSrc: json => json.success ? json.data : [],
            error:   xhr => console.error('AJAX:', xhr.responseText)
        },
        columns: [
            { data: 'GorusmeTarihi',           defaultContent: '-' },
            { data: 'KMDPAdi',                 defaultContent: '-', render: v => v ? `<small>${v}</small>` : '<span class="text-muted">-</span>' },
            { data: 'Cariler_Unvan',            defaultContent: '-', render: v => `<strong>${v || '-'}</strong>` },
            { data: 'UrunKategoriAdi',          defaultContent: '-' },
            { data: 'YetkiliAdi',               defaultContent: '-' },
            { data: 'YetkiliTelefon',           defaultContent: '-' },
            { data: 'IsletmeGorusmeleri_Nereden', render: v => NEREDEN_ETIKETLER[v] || '<span class="text-muted">-</span>' },
            { data: 'KSYAdi',                   defaultContent: '-', render: v => v ? `<small>${v}</small>` : '<span class="text-muted">-</span>' },
            { data: 'IsletmeGorusmeleri_Tip',   render: v => TIP_ETIKETLER[v] || v || '-' },
            {
                data: null,
                render: d => d.DurumAdi
                    ? `<span class="badge" style="background:${d.DurumRenk || '#6c757d'}">${d.DurumAdi}</span>`
                    : '<span class="text-muted">-</span>'
            },
            {
                data: 'IsletmeGorusmeleri_TakipTarihi',
                render: v => {
                    if (!v) return '<span class="text-muted">-</span>';
                    const bugun = new Date(); bugun.setHours(0,0,0,0);
                    const takip = new Date(v.replace(' ','T')); takip.setHours(0,0,0,0);
                    const fark  = Math.round((takip - bugun) / 86400000);
                    const tarih = v.substring(0, 10);
                    if (fark < 0)  return `<span class="badge bg-danger">⚠️ Gecikti! (${tarih})</span>`;
                    if (fark === 0) return `<span class="badge bg-warning text-dark">⚠️ Bugün! (${tarih})</span>`;
                    if (fark <= 3)  return `<span class="badge bg-warning text-dark">⚠️ ${fark} gün (${tarih})</span>`;
                    if (fark <= 7)  return `<span class="badge bg-info text-white">${fark} gün (${tarih})</span>`;
                    return `<span class="badge bg-secondary">${tarih}</span>`;
                }
            },
            {
                data: 'IsletmeGorusmeleri_Aciklama',
                render: v => v
                    ? `<span title="${(v).replace(/"/g,'&quot;')}">${v.length > 50 ? v.substring(0,50)+'…' : v}</span>`
                    : '<span class="text-muted">-</span>'
            },
            {
                data: 'IsletmeGorusmeleri_Sonuc',
                render: v => v
                    ? `<span title="${(v).replace(/"/g,'&quot;')}">${v.length > 50 ? v.substring(0,50)+'…' : v}</span>`
                    : '<span class="text-muted">-</span>'
            },
            {
                data: null, orderable: false, width: '80px',
                render: d => {
                    let btns = '';
                    if (permissions.can_edit) {
                        btns += `<button class="btn btn-sm btn-warning me-1" onclick="gorusmeDuzenle(${d.IsletmeGorusmeleri_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
                    }
                    if (permissions.can_delete) {
                        const unvan = (d.Cariler_Unvan || '').replace(/'/g,"\\'");
                        btns += `<button class="btn btn-sm btn-danger" onclick="gorusmeSil(${d.IsletmeGorusmeleri_id}, '${unvan}')" title="Sil"><i class="bi bi-trash"></i></button>`;
                    }
                    return btns || '-';
                }
            }
        ],
        order: [[0, 'desc']]
    });
}

// ----------------------------------------------------------------
// Görüşme Sil
// ----------------------------------------------------------------
function gorusmeSil(id, unvan) {
    confirmAction(
        `"${unvan}" görüşmesini silmek istediğinize emin misiniz?`,
        'Bu işlem geri alınamaz!',
        () => {
            fetch(PAGE_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=gorusme_sil&id=${id}`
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
// Görüşme Düzenle
// ----------------------------------------------------------------
function gorusmeDuzenle(id) {
    const row = table.rows().data().toArray().find(r => r.IsletmeGorusmeleri_id == id);
    if (!row) return;

    $('#gorusmeModalLabel').text('Görüşme Düzenle');
    $('#gorusme_id').val(row.IsletmeGorusmeleri_id);
    $('#gorusme_tarihi').val((row.GorusmeTarihi || '').replace(' ', 'T'));
    $('#gorusme_kmdp_id').val(row.IsletmeGorusmeleri_KMDP_id || '').trigger('change.select2');
    $('#gorusme_ksy_id').val(row.IsletmeGorusmeleri_KSY_id || '').trigger('change.select2');

    // Cari Select2
    const $cariSel = $('#gorusme_cari_id');
    if ($cariSel.find(`option[value="${row.IsletmeGorusmeleri_Cari_id}"]`).length === 0) {
        $cariSel.append(new Option(row.Cariler_Unvan || '', row.IsletmeGorusmeleri_Cari_id, true, true));
    }
    $cariSel.val(row.IsletmeGorusmeleri_Cari_id).trigger('change.select2');

    $('#gorusme_urun_kategori_id').val(row.IsletmeGorusmeleri_UrunKategori_id || '').trigger('change.select2');

    // Yetkililer
    loadCariYetkililer(row.IsletmeGorusmeleri_Cari_id, row.IsletmeGorusmeleri_CariYetkili_id);

    $('#gorusme_nereden').val(row.IsletmeGorusmeleri_Nereden || '').trigger('change.select2');
    $('#gorusme_tip').val(row.IsletmeGorusmeleri_Tip || '').trigger('change.select2');
    $('#gorusme_durum_id').val(row.IsletmeGorusmeleri_Durum_id || '').trigger('change.select2');

    // Takip tarihi
    const takipVal = row.IsletmeGorusmeleri_TakipTarihi || '';
    $('#gorusme_takip_tarihi').val(takipVal ? takipVal.replace(' ', 'T') : '');
    $('#takip_tarihi_wrap').toggle(row.IsletmeGorusmeleri_Durum_id == 3);

    $('#gorusme_aciklama').val(row.IsletmeGorusmeleri_Aciklama || '');
    $('#gorusme_sonuc').val(row.IsletmeGorusmeleri_Sonuc || '');

    // Meta bilgi
    $('#gorusme_olusturan_adi').text(row.OlusturanAdi || '-');
    $('#gorusme_olusturma_tarihi').text(row.OlusturmaTarihi ? '(' + row.OlusturmaTarihi + ')' : '');
    $('#gorusme_guncelle_adi').text(row.GuncelleyenAdi || '-');
    $('#gorusme_guncelleme_tarihi').text(row.GuncellemeTarihi ? '(' + row.GuncellemeTarihi + ')' : '');
    $('#gorusme_meta_bilgi').show();

    gorusmeModal.show();
}

// ----------------------------------------------------------------
// Görüşme Form Kaydet
// ----------------------------------------------------------------
function gorusmeFormKaydet(e) {
    e.preventDefault();
    const id     = $('#gorusme_id').val();
    const action = id ? 'gorusme_guncelle' : 'gorusme_ekle';
    const data   = $('#gorusmeForm').serialize() + '&action=' + action;

    $('#btnGorusmeKaydet').prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> Kaydediliyor...');

    post(data).done(res => {
        if (res.success) {
            showToast(res.message, 'success');
            gorusmeModal.hide();
            table.ajax.reload();
            loadStats();
        } else {
            showError('Hata!', res.message);
        }
    }).fail(() => {
        showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.');
    }).always(() => {
        $('#btnGorusmeKaydet').prop('disabled', false).html('<i class="bi bi-save"></i> Kaydet');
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
    if (f.durum_id)  $('#filter_durum_id').val(f.durum_id);
    if (f.tip)       $('#filter_tip').val(f.tip);
    if (f.nereden)   $('#filter_nereden').val(f.nereden);
    if (f.kmdp_id)   $('#filter_kmdp_id').val(f.kmdp_id);
    if (f.ksy_id)    $('#filter_ksy_id').val(f.ksy_id);
    if (f.tarih_bas) $('#filter_tarih_bas').val(f.tarih_bas);
    if (f.tarih_bit) $('#filter_tarih_bit').val(f.tarih_bit);
    if (f.search)    $('#filter_search').val(f.search);
    setTimeout(() => {
        $('#filter_durum_id, #filter_tip, #filter_nereden, #filter_kmdp_id, #filter_ksy_id').trigger('change.select2');
    }, 100);
}

// ================================================================
// DOM Hazır
// ================================================================
$(document).ready(() => {
    gorusmeModal = new bootstrap.Modal(document.getElementById('gorusmeModal'));

    const urlParams = new URLSearchParams(window.location.search);
    const urlCariId = urlParams.get('cari_id');
    currentFilters  = urlCariId ? { cari_id: urlCariId } : loadFiltersFromStorage();

    loadStats();

    loadLookups(() => {
        // Lookuplar yüklendi, şimdi select2 init et
        setTimeout(() => {
            initSelect2Outside('#filter_durum_id');
            initSelect2Outside('#filter_tip');
            initSelect2Outside('#filter_nereden');
            initSelect2Outside('#filter_kmdp_id');
            initSelect2Outside('#filter_ksy_id');
            initCariSelect2('#filter_cari_id', null);

            if (urlCariId) {
                $.post(PAGE_URL, { action: 'cari_ara', q: '' }).done(res => {
                    const cari = (res.results || []).find(c => c.id == urlCariId);
                    if (cari) $('#filter_cari_id').append(new Option(cari.text, cari.id, true, true)).trigger('change');
                });
                $('#filterCard').addClass('show');
            } else {
                applyFiltersToForm(currentFilters);
                if (Object.keys(currentFilters).length > 0) $('#filterCard').addClass('show');
            }
        }, 200);
    });

    initDataTable();

    // Modal açıldığında Select2 init (her açılışta önce destroy)
    $('#gorusmeModal').on('shown.bs.modal', () => {
        [
            '#gorusme_cari_id', '#gorusme_kmdp_id', '#gorusme_ksy_id',
            '#gorusme_urun_kategori_id', '#gorusme_cari_yetkili_id',
            '#gorusme_nereden', '#gorusme_tip', '#gorusme_durum_id'
        ].forEach(sel => {
            const $el = $(sel);
            if ($el.hasClass('select2-hidden-accessible')) $el.select2('destroy');
        });

        initCariSelect2('#gorusme_cari_id',            '#gorusmeModal');
        initSelect2Modal('#gorusme_kmdp_id',           '#gorusmeModal');
        initSelect2Modal('#gorusme_ksy_id',            '#gorusmeModal');
        initSelect2Modal('#gorusme_urun_kategori_id',  '#gorusmeModal');
        initSelect2Modal('#gorusme_cari_yetkili_id',   '#gorusmeModal');
        initSelect2Modal('#gorusme_nereden',           '#gorusmeModal');
        initSelect2Modal('#gorusme_tip',               '#gorusmeModal');
        initSelect2Modal('#gorusme_durum_id',          '#gorusmeModal');
    });

    // Cari değişince yetkililer yenile
    $('#gorusme_cari_id').on('change', function() {
        loadCariYetkililer($(this).val(), null);
    });

    // Yetkili değişince telefon göster
    $('#gorusme_cari_yetkili_id').on('change', function() {
        const tel = $('option:selected', this).data('tel') || '';
        $('#yetkili_telefon_goster').text(tel ? '📞 ' + tel : '');
    });

    // Hızlı kayıt — il → ilçe cascade
    function loadHizliIlceler(ilId) {
        const $ilce = $('#hizli_ilce_id');
        if ($ilce.hasClass('select2-hidden-accessible')) $ilce.select2('destroy');
        $ilce.find('option').remove().end().append('<option value="">Seçiniz...</option>');
        if (!ilId) {
            initSelect2Modal('#hizli_ilce_id', '#gorusmeModal');
            return;
        }
        post({ action: 'get_ilceler', il_id: ilId }).done(res => {
            if (!res.success) return;
            res.data.forEach(i => $ilce.append(`<option value="${i.ilceId}">${i.IlceAdi}</option>`));
            initSelect2Modal('#hizli_ilce_id', '#gorusmeModal');
        });
    }

    // Hızlı kayıt toggle
    $('#btnToggleHizliKayit').on('click', function() {
        const $sec = $('#hizliKayitSection');
        const visible = $sec.is(':visible');
        $sec.slideToggle(200);
        $(this).toggleClass('btn-outline-secondary btn-warning');
        $(this).find('i').toggleClass('bi-plus-circle bi-dash-circle');
        if (visible) {
            $('#hizli_unvan, #hizli_tcnvkn, #hizli_yetkili, #hizli_iletisim').val('');
            $('#hizli_il_id, #hizli_ilce_id').val('').trigger('change.select2');
        } else {
            // İller henüz yüklenmemişse yükle
            if ($('#hizli_il_id option').length <= 1) {
                post({ action: 'get_iller' }).done(res => {
                    if (!res.success) return;
                    const $il = $('#hizli_il_id');
                    $il.find('option:not(:first)').remove();
                    res.data.forEach(s => $il.append(`<option value="${s.SehirId}">${s.SehirAdi}</option>`));
                    $il.trigger('change.select2');
                    initSelect2Modal('#hizli_il_id', '#gorusmeModal');
                    initSelect2Modal('#hizli_ilce_id', '#gorusmeModal');
                });
            }
        }
    });

    $('#hizli_il_id').on('change', function() {
        loadHizliIlceler($(this).val());
    });

    // Hızlı kayıt — cari seçilince ünvan + tcnvkn + il + ilçe alanları pasif
    $('#gorusme_cari_id').on('change', function() {
        const selected = !!$(this).val();
        $('#hizli_unvan').prop('disabled', selected).attr('placeholder', selected ? 'Üstten cari seçildi' : 'İşletme ünvanı...');
        $('#hizli_tcnvkn').prop('disabled', selected).attr('placeholder', selected ? 'Üstten cari seçildi' : 'TC veya VKN...');
        $('#hizli_il_id, #hizli_ilce_id').prop('disabled', selected).trigger('change.select2');
    });

    // Hızlı kayıt — yetkili seçilince yetkili alanları pasif
    $('#gorusme_cari_yetkili_id').on('change.select2', function() {
        const filled = $(this).val();
        $('#hizli_yetkili, #hizli_iletisim').prop('disabled', !!filled);
    });

    function temizleHizliKayit() {
        $('#hizliKayitSection').hide();
        $('#btnToggleHizliKayit').removeClass('btn-warning').addClass('btn-outline-secondary');
        $('#btnToggleHizliKayit i').removeClass('bi-dash-circle').addClass('bi-plus-circle');
        $('#hizli_unvan, #hizli_tcnvkn, #hizli_yetkili, #hizli_iletisim').val('').prop('disabled', false);
        $('#hizli_il_id, #hizli_ilce_id').val('').prop('disabled', false).trigger('change.select2');
    }

    // Yeni Görüşme
    $('#btnYeniGorusme').on('click', () => {
        $('#gorusmeModalLabel').text('Yeni Görüşme');
        $('#gorusmeForm')[0].reset();
        $('#gorusme_id').val('');
        $('#gorusme_meta_bilgi').hide();
        $('#gorusme_cari_id').val(null).trigger('change');
        $('#gorusme_cari_yetkili_id').find('option').remove().end()
            .append('<option value="">Önce cari seçin...</option>');
        $('#yetkili_telefon_goster').text('');
        ['#gorusme_kmdp_id','#gorusme_ksy_id','#gorusme_urun_kategori_id',
         '#gorusme_nereden','#gorusme_tip','#gorusme_durum_id']
            .forEach(sel => $(sel).val('').trigger('change.select2'));
        $('#gorusme_takip_tarihi').val('');
        $('#takip_tarihi_wrap').hide();
        temizleHizliKayit();
        gorusmeModal.show();
    });

    // Modal kapanınca hızlı kayıt temizle
    document.getElementById('gorusmeModal').addEventListener('hidden.bs.modal', temizleHizliKayit);

    // Durum değişince Takip Tarihi alanını göster/gizle
    $('#gorusme_durum_id').on('change', function() {
        const takipGerekli = $(this).val() == '3';
        $('#takip_tarihi_wrap').toggle(takipGerekli);
        if (!takipGerekli) $('#gorusme_takip_tarihi').val('');
    });

    // Form submit
    $('#gorusmeForm').on('submit', gorusmeFormKaydet);

    // Filtre submit
    $('#filterForm').on('submit', e => {
        e.preventDefault();
        const takipDurum = currentFilters.takip_durum;   // InfoBox takip filtresini koru
        currentFilters = {
            cari_id:  $('#filter_cari_id').val(),
            durum_id: $('#filter_durum_id').val(),
            tip:      $('#filter_tip').val(),
            nereden:  $('#filter_nereden').val(),
            kmdp_id:  $('#filter_kmdp_id').val(),
            ksy_id:   $('#filter_ksy_id').val(),
            tarih_bas: $('#filter_tarih_bas').val(),
            tarih_bit: $('#filter_tarih_bit').val(),
            search:   $('#filter_search').val(),
        };
        Object.keys(currentFilters).forEach(k => { if (!currentFilters[k]) delete currentFilters[k]; });
        if (takipDurum) currentFilters.takip_durum = takipDurum;
        saveFilters();
        table.ajax.reload();
        loadStats();
    });

    // InfoBox tıklama → DataTable filtrele (toggle)
    $('#infoBoxContainer').on('click', '.info-box-clickable', function() {
        const type  = $(this).data('filter-type');
        const value = String($(this).data('filter-value'));

        if (type === 'durum') {
            if (String(currentFilters.durum_id ?? '') === value) {
                delete currentFilters.durum_id;
                $('#filter_durum_id').val('').trigger('change.select2');
            } else {
                currentFilters.durum_id = value;
                $('#filter_durum_id').val(value).trigger('change.select2');
            }
        } else if (type === 'takip') {
            if (currentFilters.takip_durum === value) {
                delete currentFilters.takip_durum;
            } else {
                currentFilters.takip_durum = value;
            }
        }

        saveFilters();
        table.ajax.reload();
        loadStats();
    });

    // Filtre temizle
    $('#btnFilterTemizle').on('click', () => {
        $('#filterForm')[0].reset();
        $('#filter_cari_id, #filter_durum_id, #filter_tip, #filter_nereden, #filter_kmdp_id, #filter_ksy_id')
            .val(null).trigger('change');
        currentFilters = {};
        saveFilters();
        table.ajax.reload();
        loadStats();
    });
});

// ================================================================
// Excel Export (filtreye uyan tüm kayıtlar, tüm alanlar)
// ================================================================
$(document).on('click', '#btnExcelIndir', function () {
    const satirlar = table.rows({ search: 'applied', order: 'applied' }).data().toArray();
    if (!satirlar.length) { showError('Kayıt Yok', 'Dışa aktarılacak kayıt bulunamadı.'); return; }

    const etiket = html => html ? $('<div>').html(html).text().trim() : '';
    const kolonlar = [
        ['GÖRÜŞME TARİHİ',    d => d.GorusmeTarihi,                                   18],
        ['KMDP',              d => d.KMDPAdi,                                         22],
        ['ÜNVAN',             d => d.Cariler_Unvan,                                   35],
        ['ÜRÜN KATEGORİ',     d => d.UrunKategoriAdi,                                 18],
        ['YETKİLİ ADI',       d => d.YetkiliAdi,                                      22],
        ['İLETİŞİM',          d => d.YetkiliTelefon,                                  16],
        ['NEREDEN',           d => etiket(NEREDEN_ETIKETLER[d.IsletmeGorusmeleri_Nereden]) || d.IsletmeGorusmeleri_Nereden, 15],
        ['KSY',               d => d.KSYAdi,                                          22],
        ['GÖRÜŞME TİPİ',      d => etiket(TIP_ETIKETLER[d.IsletmeGorusmeleri_Tip]) || d.IsletmeGorusmeleri_Tip, 15],
        ['DURUM',             d => d.DurumAdi,                                        18],
        ['TAKİP TARİHİ',      d => (d.IsletmeGorusmeleri_TakipTarihi || '').substring(0, 10), 14],
        ['AÇIKLAMA',          d => d.IsletmeGorusmeleri_Aciklama,                     50],
        ['SONUÇ',             d => d.IsletmeGorusmeleri_Sonuc,                        50],
        ['OLUŞTURAN',         d => d.OlusturanAdi,                                    22],
        ['OLUŞTURMA TARİHİ',  d => d.OlusturmaTarihi,                                 18],
        ['GÜNCELLEYEN',       d => d.GuncelleyenAdi,                                  22],
        ['GÜNCELLEME TARİHİ', d => d.GuncellemeTarihi,                                18],
    ];

    const aoa = [kolonlar.map(k => k[0])]
        .concat(satirlar.map(d => kolonlar.map(k => k[1](d) ?? '')));

    const ws = XLSX.utils.aoa_to_sheet(aoa);
    ws['!cols']       = kolonlar.map(k => ({ wch: k[2] }));
    ws['!autofilter'] = { ref: ws['!ref'] };

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'Görüşmeler');
    XLSX.writeFile(wb, `isletme-gorusmeleri_${new Date().toLocaleDateString('sv-SE')}.xlsx`);
});

// ================================================================
// Excel Import
// ================================================================
(function () {
    const KOLON_MAP = ['tarih','kmdp','firma_adi','urun','yetkili','iletisim','bolge','nereden','ksy','durum','aciklama','sonuc'];
    let importRows = [];
    let excelModal;

    document.addEventListener('DOMContentLoaded', () => {
        excelModal = new bootstrap.Modal(document.getElementById('excelImportModal'));

        document.getElementById('btnExcelYukle').addEventListener('click', () => {
            // Sıfırla
            document.getElementById('excelDosya').value = '';
            importRows = [];
            document.getElementById('excelOnizlemeWrap').style.display = 'none';
            document.getElementById('importSonucWrap').style.display = 'none';
            document.getElementById('btnImportBaslat').style.display = 'none';
            excelModal.show();
        });

        document.getElementById('btnExcelOnizle').addEventListener('click', excelOnizle);
        document.getElementById('btnImportBaslat').addEventListener('click', importBaslat);
    });

    function formatExcelTarih(val) {
        if (!val) return '';
        // SheetJS'den gelen w (formatted) değerini kullan
        if (typeof val === 'string') return val;
        return val;
    }

    function excelOnizle() {
        const dosya = document.getElementById('excelDosya').files[0];
        if (!dosya) { showError('Dosya Seçilmedi', 'Lütfen bir Excel dosyası seçin.'); return; }

        const reader = new FileReader();
        reader.onload = function (e) {
            try {
                const wb = XLSX.read(e.target.result, { type: 'binary', cellDates: false, raw: false });
                const ws = wb.Sheets[wb.SheetNames[0]];
                const data = XLSX.utils.sheet_to_json(ws, { header: 1, raw: false, dateNF: 'DD.MM.YYYY HH:mm' });

                // Başlık satırını atla
                const satirlar = data.slice(1).filter(r => r.some(c => c && String(c).trim()));

                if (!satirlar.length) { showError('Boş Dosya', 'Dosyada veri satırı bulunamadı.'); return; }

                importRows = satirlar.map(r => {
                    const obj = {};
                    KOLON_MAP.forEach((k, i) => { obj[k] = String(r[i] ?? '').trim(); });
                    return obj;
                });

                // Önizleme tablosu
                const tbody = document.getElementById('excelOnizlemeTbody');
                tbody.innerHTML = '';
                importRows.slice(0, 5).forEach(row => {
                    const tr = document.createElement('tr');
                    KOLON_MAP.forEach(k => {
                        const td = document.createElement('td');
                        td.style.maxWidth = '120px';
                        td.style.overflow = 'hidden';
                        td.style.textOverflow = 'ellipsis';
                        td.style.whiteSpace = 'nowrap';
                        td.title = row[k];
                        td.textContent = row[k] || '-';
                        tr.appendChild(td);
                    });
                    tbody.appendChild(tr);
                });

                document.getElementById('excelSatirBilgi').textContent = `Toplam ${importRows.length} satır okundu.`;
                document.getElementById('excelOnizlemeWrap').style.display = '';
                document.getElementById('importSonucWrap').style.display = 'none';
                document.getElementById('btnImportBaslat').style.display = '';
            } catch (err) {
                showError('Dosya Hatası', 'Excel dosyası okunamadı: ' + err.message);
            }
        };
        reader.readAsBinaryString(dosya);
    }

    function importBaslat() {
        if (!importRows.length) return;

        const btn = document.getElementById('btnImportBaslat');
        btn.disabled = true;
        btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Yükleniyor...';

        $.post(PAGE_URL, {
            action:        'excel_import',
            rows:          JSON.stringify(importRows),
            varsayilan_tip: document.getElementById('importVarsayilanTip').value,
        }).done(res => {
            document.getElementById('importSonucWrap').style.display = '';
            let html = '';
            if (res.success) {
                html += `<div class="alert alert-success"><i class="bi bi-check-circle me-1"></i><strong>${res.basari}</strong> görüşme başarıyla yüklendi.</div>`;
                if (res.hatalar && res.hatalar.length) {
                    html += `<div class="alert alert-warning"><strong>${res.hatalar.length} satırda hata:</strong><ul class="mb-0 mt-1">`;
                    res.hatalar.forEach(h => { html += `<li>${h}</li>`; });
                    html += '</ul></div>';
                }
                if (res.basari > 0) { table.ajax.reload(); loadStats(); }
            } else {
                html = `<div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i>${res.message}</div>`;
            }
            document.getElementById('importSonucIcerik').innerHTML = html;
        }).fail(() => {
            showError('Bağlantı Hatası', 'Sunucuya ulaşılamıyor.');
        }).always(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-upload"></i> Yüklemeyi Başlat';
        });
    }
})();
</script>
</body>
</html>
