<?php
/**
 * Trio Mobil GPS Tracking Platform API Wrapper
 * Base URL: https://telematik.triomobil.com/fleet/v1
 * Auth: POST /auth → token (48 saat geçerli, her kullanımda sıfırlanır)
 */
class TrioMobilAPI
{
    private $db;
    private $baseUrl;
    private $kanalId;
    private $token;
    private $tagFiltre; // null = tüm araçlar, string = sadece bu tag'e sahip araçlar

    /** @throws RuntimeException */
    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->boot();
    }

    // -------------------------------------------------------------------------
    // Başlangıç: entegrasyon + kanal bilgilerini yükle
    // -------------------------------------------------------------------------
    private function boot(): void
    {
        $row = $this->db->fetchOne("
            SELECT
                e.Entegrasyonlar_BaseURL,
                k.EntegrasyonKanallari_id,
                k.EntegrasyonKanallari_adi   AS kullanici,
                k.EntegrasyonKanallari_sifre AS sifre,
                k.EntegrasyonKanallari_meta  AS meta
            FROM Entegrasyonlar e
            INNER JOIN EntegrasyonKanallari k
                ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
               AND k.Durum = 1
            WHERE e.Entegrasyonlar_tip = 'trio_mobil'
              AND e.Durum = 1
        ");

        if (!$row) {
            throw new RuntimeException('Trio Mobil entegrasyonu bulunamadı veya pasif.');
        }

        $this->baseUrl  = rtrim($row['Entegrasyonlar_BaseURL'], '/');
        $this->kanalId  = (int)$row['EntegrasyonKanallari_id'];

        $meta = $row['meta'] ? json_decode($row['meta'], true) : [];

        // tag_filtre her durumda okunur (token yenilense de korunur)
        $this->tagFiltre = $meta['tag_filtre'] ?? null;

        // Token geçerliyse tekrar auth yapma
        if (!empty($meta['token']) && !empty($meta['token_expires_at'])) {
            if (strtotime($meta['token_expires_at']) > time() + 300) {
                $this->token = $meta['token'];
                return;
            }
        }

        $this->authenticate($row['kullanici'], $row['sifre'], $meta);
    }

    // -------------------------------------------------------------------------
    // Auth: yeni token al, meta alanına kaydet (tag_filtre gibi alanlar korunur)
    // -------------------------------------------------------------------------
    private function authenticate(string $kullanici, string $sifre, array $mevcutMeta = []): void
    {
        $response = $this->rawRequest('POST', '/auth', [], [
            'username' => $kullanici,
            'password' => $sifre,
        ], false);

        if (empty($response['token'])) {
            $this->log('auth', 'basarisiz', $kullanici, 'Token alınamadı', json_encode($response));
            throw new RuntimeException('Trio Mobil token alınamadı.');
        }

        $this->token = $response['token'];
        $expiresAt   = date('Y-m-d H:i:s', time() + 48 * 3600);

        // Mevcut meta'daki tüm alanları koru, yalnızca token bilgilerini güncelle
        $yeniMeta = array_merge($mevcutMeta, [
            'token'            => $this->token,
            'token_expires_at' => $expiresAt,
        ]);

        $this->db->query("
            UPDATE EntegrasyonKanallari
            SET EntegrasyonKanallari_meta = ?,
                GuncellemeTarihi = GETDATE()
            WHERE EntegrasyonKanallari_id = ?
        ", [json_encode($yeniMeta), $this->kanalId]);

        $this->log('auth', 'basarili', $kullanici, 'Token alındı. Geçerlilik: ' . $expiresAt, null);
    }

    // -------------------------------------------------------------------------
    // Genel HTTP istek
    // -------------------------------------------------------------------------
    private function rawRequest(
        string $method,
        string $endpoint,
        array  $queryParams = [],
        array  $body        = [],
        bool   $withAuth    = true
    ): array {
        $url = $this->baseUrl . $endpoint;

        if ($queryParams) {
            $url .= '?' . $this->buildQuery($queryParams);
        }

        $headers = ['Content-Type: application/json'];
        if ($withAuth && $this->token) {
            $headers[] = 'Authorization: ' . $this->token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($body) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            }
        }

        $raw      = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            throw new RuntimeException('cURL hatası: ' . $curlErr);
        }

        $data = json_decode($raw, true) ?? [];
        $data['_http_code'] = $httpCode;

        return $data;
    }

    // -------------------------------------------------------------------------
    // Auth gerektiren istek + otomatik log
    // -------------------------------------------------------------------------
    public function request(
        string $method,
        string $endpoint,
        array  $queryParams = [],
        array  $body        = [],
        string $islemTipi   = 'api_istek'
    ): array {
        try {
            $result   = $this->rawRequest($method, $endpoint, $queryParams, $body);
            $httpCode = $result['_http_code'] ?? 0;
            $durum    = ($httpCode >= 200 && $httpCode < 300) ? 'basarili' : 'basarisiz';
            $hata     = $durum === 'basarisiz' ? json_encode($result) : null;

            $this->log($islemTipi, $durum, $endpoint, "HTTP $httpCode", $hata);
            return $result;
        } catch (RuntimeException $e) {
            $this->log($islemTipi, 'basarisiz', $endpoint, $e->getMessage(), null);
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Hazır metodlar
    // -------------------------------------------------------------------------

    /** Aktif tag filtresi */
    public function getTagFiltre(): ?string
    {
        return $this->tagFiltre;
    }

    /** Araç listesi — tag bilgisiyle birlikte, filtre uygulanır */
    public function getVehicles(int $page = 1, int $perPage = 50): array
    {
        return $this->request('GET', '/vehicles', [
            '_page'    => $page,
            '_perPage' => $perPage,
            '_pull'    => 'tag',
        ], [], 'arac_listesi');
    }

    /**
     * Tüm araçları tag bilgisiyle çeker, $tagFiltre ayarlıysa filtreler.
     * Her araç: ['_id', 'licensePlate', 'tag', 'profile', 'imei', 'gsmNo', 'info', ...]
     */
    public function getAllVehicles(): array
    {
        $tumAraclar = [];
        $page       = 1;
        $perPage    = 50;
        $rows       = [];

        do {
            $result = $this->rawRequest('GET', '/vehicles', [
                '_page'    => $page,
                '_perPage' => $perPage,
                '_pull'    => 'tag',
            ]);

            if (isset($result['data']) && is_array($result['data'])) {
                $list = $result['data'];
            } else {
                $list = array_filter($result, fn($k) => is_int($k), ARRAY_FILTER_USE_KEY);
            }

            $rows = array_values($list);

            foreach ($rows as $v) {
                if (empty($v['_id'])) continue;

                // Tag filtresi uygulanıyorsa sadece eşleşenleri al
                if ($this->tagFiltre !== null) {
                    $aracTag = $v['tag'] ?? null;
                    if ($aracTag !== $this->tagFiltre) continue;
                }

                $tumAraclar[] = $v;
            }

            $page++;
        } while (count($rows) === $perPage && count($tumAraclar) < 500);

        return $tumAraclar;
    }

    /** Filtreli araçların sadece ID listesi */
    public function getAllVehicleIds(): array
    {
        return array_column($this->getAllVehicles(), '_id');
    }

    /** Anlık konum raporu — vehicleIds boşsa filtrelenmiş araçlar kullanılır */
    public function getLatestLocations(array $vehicleIds = [], bool $withAddress = false): array
    {
        if (empty($vehicleIds)) {
            $vehicleIds = $this->getAllVehicleIds();
        }

        if (empty($vehicleIds)) {
            return [];
        }

        $params = ['vehicleId' => array_slice($vehicleIds, 0, 100)];
        if ($withAddress) {
            $params['_pull'] = ['location.address'];
        }

        return $this->request('GET', '/reports/vehicle/locations/latest', $params, [], 'anlik_konum');
    }

    /** Sürüş özeti raporu */
    public function getDrivingSummary(
        array  $vehicleIds,
        string $since,
        string $until,
        array  $pull = ['mileage', 'ignition', 'speed', 'idle']
    ): array {
        return $this->request('GET', '/reports/vehicle/driving/summary', [
            'vehicleId' => $vehicleIds,
            'ts.since'  => $since,
            'ts.until'  => $until,
            '_pull'     => $pull,
        ], [], 'surus_ozeti');
    }

    /** Konum geçmişi */
    public function getLocationsHistory(
        array  $vehicleIds,
        string $since,
        string $until,
        int    $page    = 1,
        int    $perPage = 20
    ): array {
        return $this->request('GET', '/reports/vehicle/locations/history', [
            'vehicleId' => $vehicleIds,
            'ts.since'  => $since,
            'ts.until'  => $until,
            '_page'     => $page,
            '_perPage'  => $perPage,
        ], [], 'konum_gecmisi');
    }

    /** Son alarm raporu */
    public function getLatestAlarms(array $vehicleIds = []): array
    {
        $params = [];
        if ($vehicleIds) {
            $params['vehicleId'] = $vehicleIds;
        }
        return $this->request('GET', '/reports/alarm/latest', $params, [], 'son_alarmlar');
    }

    /** Bölge varlık özeti */
    public function getRegionPresenceSummary(
        array  $vehicleIds,
        string $since,
        string $until
    ): array {
        return $this->request('GET', '/reports/region/presence/summary', [
            'vehicleId' => $vehicleIds,
            'ts.since'  => $since,
            'ts.until'  => $until,
        ], [], 'bolge_ozeti');
    }

    // -------------------------------------------------------------------------
    // Swagger 2.0 collectionFormat default = csv → vehicleId=id1,id2,id3
    // -------------------------------------------------------------------------
    private function buildQuery(array $params): string
    {
        $parts = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $parts[] = urlencode($key) . '=' . implode(',', array_map('urlencode', array_map('strval', $value)));
            } else {
                $parts[] = urlencode($key) . '=' . urlencode((string)$value);
            }
        }
        return implode('&', $parts);
    }

    // -------------------------------------------------------------------------
    // Log yazıcı
    // -------------------------------------------------------------------------
    private function log(
        string  $islemTipi,
        string  $durum,
        string  $alici,
        ?string $mesaj,
        ?string $hata
    ): void {
        try {
            $this->db->query("
                INSERT INTO EntegrasyonLoglari (
                    EntegrasyonLoglari_Kanal_id,
                    EntegrasyonLoglari_islem_tipi,
                    EntegrasyonLoglari_durum,
                    EntegrasyonLoglari_alici,
                    EntegrasyonLoglari_mesaj,
                    EntegrasyonLoglari_hata,
                    OlusturanKullanici,
                    OlusturmaTarihi,
                    GuncelleyenKullanici,
                    GuncellemeTarihi,
                    Durum
                ) VALUES (?, ?, ?, ?, ?, ?, 1, GETDATE(), 1, GETDATE(), 1)
            ", [
                $this->kanalId,
                $islemTipi,
                $durum,
                mb_substr($alici, 0, 255),
                $mesaj ? mb_substr($mesaj, 0, 2000) : null,
                $hata  ? mb_substr($hata,  0, 4000) : null,
            ]);
        } catch (Throwable $e) {
            error_log('TrioMobilAPI log hatası: ' . $e->getMessage());
        }
    }
}
