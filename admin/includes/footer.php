<?php
/**
 * Admin Panel - Footer Component
 * Portal Örnek Yazılım
 */

// Veritabanından site ayarlarını çek
if (!isset($db)) {
    $db = Database::getInstance();
}

$footerYazi = '';
$siteAyarlari = null;

try {
    $siteAyarlari = $db->fetchOne("
        SELECT TOP 1 site_ayarlari_footer_yazi 
        FROM dbo.tanim_site_ayarlari 
        ORDER BY site_ayarlari_id DESC
    ");
} catch (Exception $e) {
    error_log("Footer SQL hatası: " . $e->getMessage());
}

if ($siteAyarlari && !empty($siteAyarlari['site_ayarlari_footer_yazi'])) {
    $footerYazi = htmlspecialchars($siteAyarlari['site_ayarlari_footer_yazi']);
} else {
    $footerYazi = '© ' . date('Y') . ' Örnek Yazılım Portal. Tüm hakları saklıdır.';
}

// En son versiyon numarasını çek
$sonVersiyon = null;
$versiyonNo = '1.0.0';

try {
    $sonVersiyon = $db->fetchOne("
        SELECT TOP 1 surum_versiyon 
        FROM Sistem_Surum_Notlari 
        ORDER BY surum_id DESC
    ");
    if ($sonVersiyon) {
        $versiyonNo = $sonVersiyon['surum_versiyon'];
    }
} catch (Exception $e) {
    error_log("Versiyon SQL hatası: " . $e->getMessage());
}
?>
<!--begin::Footer-->
<footer class="app-footer" style="display: block; visibility: visible; height: auto;">
    <div class="float-start">
        <strong><?= $footerYazi ?? '© 2026 Örnek Yazılım Portal' ?></strong>
    </div>
    <div class="float-end">
        <a href="/admin/surum-notlari" class="text-decoration-none" title="Sürüm notlarını görüntüle">
            <i class="bi bi-info-circle me-1"></i>Versiyon <?= htmlspecialchars($versiyonNo ?? '1.0.0') ?>
        </a>
    </div>
</footer>
<!--end::Footer-->


<?php
// Destek widget'ı giriş/kayıt ve destek sayfaları hariç her yerde göster
$_destekCurrentPage = basename($_SERVER['PHP_SELF']);
$_destekHaricSayfalar = ['login.php', 'register.php', 'destek.php', 'destek-detay.php'];
$_destekWidgetGoster = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true
                       && !in_array($_destekCurrentPage, $_destekHaricSayfalar);
?>

<?php if ($_destekWidgetGoster): ?>
<!-- ═══ DESTEK YÜZEN WIDGET ═══ -->
<a href="/admin/destek" id="destekWidget" title="Destek Talepleri">
    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" viewBox="0 0 16 16">
        <path d="M8 1a5 5 0 0 0-5 5v1h1a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a6 6 0 1 1 12 0v6a2.5 2.5 0 0 1-2.5 2.5H9.366a1 1 0 0 1-.866.5h-1a1 1 0 1 1 0-2h1a1 1 0 0 1 .866.5H11.5A1.5 1.5 0 0 0 13 12h-1a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1h1V6a5 5 0 0 0-5-5"/>
    </svg>
    <span id="destekBadge"></span>
</a>
<style>
#destekWidget {
    position: fixed; bottom: 24px; right: 24px; width: 56px; height: 56px;
    border-radius: 50%; background: linear-gradient(135deg, #1e3a5f, #2d5a8e);
    color: #fff; display: flex; align-items: center; justify-content: center;
    text-decoration: none; box-shadow: 0 4px 15px rgba(0,0,0,.25);
    z-index: 9999; transition: transform .2s, box-shadow .2s;
}
#destekWidget:hover { transform: scale(1.1); box-shadow: 0 6px 20px rgba(0,0,0,.35); color: #fff; }
#destekBadge {
    display: none; position: absolute; top: -4px; right: -4px;
    min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px;
    background: #dc3545; color: #fff; font-size: .7rem; font-weight: 700;
    line-height: 20px; text-align: center;
}
@keyframes destekShake {
    0%,100% { transform: rotate(0deg); } 15% { transform: rotate(12deg); }
    30% { transform: rotate(-10deg); } 45% { transform: rotate(8deg); }
    60% { transform: rotate(-6deg); } 75% { transform: rotate(3deg); }
}
#destekWidget.shake { animation: destekShake .6s ease-in-out; }
</style>
<?php endif; ?>

<!-- Destek Bildirim Polling (widget + header dropdown) -->
<script>
(function() {
    var POLLING_INTERVAL = 60000;
    var BILDIRIM_URL     = '/admin/api/destek-bildirim.php';
    var LS_KEY           = 'destek_son_kontrol';

    var badge   = document.getElementById('destekBadge');
    var widget  = document.getElementById('destekWidget');
    var hBadge  = document.getElementById('destek-header-badge');
    var hListe  = document.getElementById('destek-header-liste');

    function getSonKontrol() {
        var val = localStorage.getItem(LS_KEY);
        if (!val) { val = new Date().toISOString(); localStorage.setItem(LS_KEY, val); }
        return val;
    }

    function badgeGuncelle(sayi) {
        // Yüzen widget badge
        if (badge) {
            if (sayi > 0) {
                badge.textContent = sayi > 99 ? '99+' : sayi;
                badge.style.display = 'block';
                if (widget) {
                    widget.classList.remove('shake');
                    void widget.offsetWidth;
                    widget.classList.add('shake');
                }
            } else {
                badge.style.display = 'none';
                badge.textContent = '';
            }
        }
        // Header dropdown badge
        if (hBadge) {
            if (sayi > 0) {
                hBadge.textContent = sayi > 9 ? '9+' : sayi;
                hBadge.style.display = '';
            } else {
                hBadge.style.display = 'none';
            }
        }
    }

    function headerListeGuncelle(ticketler) {
        if (!hListe) return;
        if (!ticketler || ticketler.length === 0) {
            hListe.innerHTML = '<li><span class="dropdown-item text-muted small">Yeni bildirim yok</span></li>';
            return;
        }
        var html = '';
        ticketler.forEach(function(t) {
            html += '<li><a class="dropdown-item py-2" href="/admin/destek-detay?id=' + t.id + '">' +
                    '<div class="fw-bold small text-truncate">#' + t.no + ' ' + t.konu + '</div>' +
                    '<div class="text-muted" style="font-size:0.75rem;"><i class="bi bi-clock me-1"></i>' + t.son_yanit + '</div>' +
                    '</a></li>';
        });
        hListe.innerHTML = html;
    }

    function bildirimKontrol() {
        var url = BILDIRIM_URL + '?son_kontrol=' + encodeURIComponent(getSonKontrol());
        var xhr = new XMLHttpRequest();
        xhr.open('GET', url, true);
        xhr.timeout = 15000;
        xhr.onreadystatechange = function() {
            if (xhr.readyState !== 4 || xhr.status !== 200) return;
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    badgeGuncelle(res.yeni_sayisi || 0);
                    headerListeGuncelle(res.ticketler || []);
                }
            } catch(e) {}
        };
        xhr.send();
    }

    bildirimKontrol();
    setInterval(bildirimKontrol, POLLING_INTERVAL);
})();
</script>

<?php if (isset($hasNotificationAccess) && $hasNotificationAccess): ?>
<!-- Bildirim Sistemi -->
<script>
// jQuery yüklenene kadar bekle
(function checkJQuery() {
    if (typeof jQuery !== 'undefined') {
        initNotifications();
    } else {
        setTimeout(checkJQuery, 50);
    }
})();

function initNotifications() {
    // Bildirimleri yükle
    function loadNotifications() {
        $.get('/admin/api/notifications.php?action=get_notifications', function(response) {
            if (response.success) {
                const count = response.count || 0;
                const bildirimler = response.data || [];
                
                // Badge güncelle
                const badge = $('#notificationBadge');
                if (count > 0) {
                    badge.text(count > 9 ? '9+' : count).show();
                } else {
                    badge.hide();
                }
                
                // Header güncelle
                $('#notificationHeader').html(`<i class="bi bi-bell"></i> ${count} Bildirim`);
                
                // Liste güncelle
                const liste = $('#notificationList');
                liste.empty();
                
                if (bildirimler.length > 0) {
                    bildirimler.forEach(bildirim => {
                        const item = `
                            <a href="${bildirim.link}" class="dropdown-item">
                                <i class="bi ${bildirim.icon} me-2 text-${bildirim.renk}"></i>
                                <div class="d-inline-block text-truncate" style="max-width: 250px;">
                                    <strong>${bildirim.baslik}:</strong> ${bildirim.mesaj}
                                </div>
                                <span class="float-end text-muted text-sm">${bildirim.zaman}</span>
                            </a>
                            <div class="dropdown-divider"></div>
                        `;
                        liste.append(item);
                    });
                } else {
                    liste.html('<div class="dropdown-item text-center text-muted py-3">Yeni bildirim yok</div>');
                }
            }
        }).fail(function() {
            $('#notificationHeader').html('<i class="bi bi-bell"></i> Bildirimler yüklenemedi');
            $('#notificationList').html('<div class="dropdown-item text-center text-danger py-3">Hata oluştu</div>');
        });
    }
    
    // Sayfa yüklendiğinde bildirimleri yükle
    $(document).ready(function() {
        loadNotifications();
        
        // Her 60 saniyede bir güncelle
        setInterval(loadNotifications, 60000);
        
        // Dropdown açıldığında yenile
        $('#notificationDropdown').on('click', function() {
            loadNotifications();
        });
    });
}
</script>
<?php endif; ?>
<?php
// --- Oturum Sure Takibi ---
// Sure bitimine 30 sn kala uyari (uzatma / cikis), ayrica oturumu bitmis
// AJAX isteklerinin (401) yakalanmasi. Script kosulsuz yuklenir: kalan sure
// sifir olsa bile 401 yakalayicisinin devrede olmasi gerekir.
if (Auth::check()):
    // Idle timeout: kalan sure son aktiviteden itibaren hesaplanir
    $_oturumTemel = $_SESSION['last_activity'] ?? $_SESSION['login_time'] ?? 0;
    $_oturumKalan = $_oturumTemel
        ? oturumTimeoutSaniye() - (time() - $_oturumTemel)
        : 0;
?>
<script>
window.OTURUM_TAKIP = {
    kalan: <?= max(0, (int)$_oturumKalan) ?>,
    omur:  <?= (int)oturumTimeoutSaniye() ?>
};
</script>
<script src="/admin/assets/js/oturum-takip.js?v=<?= @filemtime(__DIR__ . '/../assets/js/oturum-takip.js') ?>" defer></script>
<?php endif; ?>