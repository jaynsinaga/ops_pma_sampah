<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY, X-Requested-With");

// Tangani preflight request dari browser
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/database.php';

// Hanya izinkan method GET
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Method tidak diizinkan. Gunakan GET."
    ]);
    exit;
}

// ==========================================
// 1. KEAMANAN SEDERHANA (API KEY)
// ==========================================
// Ganti token ini dengan kode rahasia Anda sendiri
$API_SECRET_KEY = "TWC_TPS3R_2026_SECRET";
$client_key     = $_GET['api_key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';

if ($client_key !== $API_SECRET_KEY) {
    http_response_code(401);
    echo json_encode([
        "status" => "error",
        "message" => "Unauthorized: API Key tidak valid atau kosong."
    ]);
    exit;
}

try {
    // ==========================================
    // 2. TANGKAP PARAMETER FILTER
    // ==========================================
    $tgl_mulai = $_GET['tgl_mulai'] ?? ''; // Format: YYYY-MM-DD
    $tgl_akhir = $_GET['tgl_akhir'] ?? ''; // Format: YYYY-MM-DD
    $bulan     = $_GET['bulan'] ?? '';     // Format: 1 - 12 (atau 01 - 12)
    $tahun     = $_GET['tahun'] ?? '';     // Format: YYYY (opsional, disarankan jika pakai filter bulan)

    // ==========================================
    // 3. QUERY DATABASE (SESUAI STRUKTUR DASHBOARD)
    // ==========================================
    $sql = "SELECT 
                s.id,
                s.id_tps,
                t.nama_tps,
                t.lokasi_tps,
                t.tarif_reguler,
                t.tarif_event,
                s.user_id,
                u.nama_petugas,
                u.role AS role_user,
                s.asal_sampah,
                s.jumlah_armada,
                s.berat_organik,
                s.berat_anorganik,
                s.berat_residu,
                s.berat_lainnya,
                s.masukan,
                s.bukti_foto,
                s.created_at
            FROM pma_sampah s
            JOIN pma_master_tps t ON s.id_tps = t.id_tps
            LEFT JOIN pma_users_tps u ON s.user_id = u.id_user
            WHERE 1=1";

    $params = [];

    // Filter Rentang Tanggal
    if (!empty($tgl_mulai)) {
        $sql .= " AND DATE(s.created_at) >= ?";
        $params[] = $tgl_mulai;
    }
    if (!empty($tgl_akhir)) {
        $sql .= " AND DATE(s.created_at) <= ?";
        $params[] = $tgl_akhir;
    }

    // Filter Bulan (dan Tahun jika disertakan)
    if (!empty($bulan)) {
        $sql .= " AND MONTH(s.created_at) = ?";
        $params[] = intval($bulan);
    }
    if (!empty($tahun)) {
        $sql .= " AND YEAR(s.created_at) = ?";
        $params[] = intval($tahun);
    }

    $sql .= " ORDER BY s.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ==========================================
    // 4. FORMAT DATA & KALKULASI RINGKASAN (KPI)
    // ==========================================
    $tot_organik     = 0;
    $tot_anorganik   = 0;
    $tot_residu      = 0;
    $tot_lainnya     = 0;
    $tot_biaya_event = 0;
    $reguler_active_months = [];
    $formatted_data  = [];

    // Deteksi base URL otomatis untuk link foto
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
    $base_dir = $protocol . $_SERVER['HTTP_HOST'] . dirname($_SERVER['PHP_SELF']);

    foreach ($rows as $row) {
        $org     = floatval($row['berat_organik']);
        $anorg   = floatval($row['berat_anorganik']);
        $residu  = floatval($row['berat_residu']);
        $lainnya = floatval($row['berat_lainnya']);
        $sub_tot = $org + $anorg + $residu + $lainnya;
        $armada  = max(1, intval($row['jumlah_armada'] ?? 1));

        $tot_organik   += $org;
        $tot_anorganik += $anorg;
        $tot_residu    += $residu;
        $tot_lainnya   += $lainnya;

        // Kalkulasi Biaya (Event per armada, Reguler flat 1x per bulan per TPS)
        $biaya_pengiriman = 0;
        if ($row['asal_sampah'] === 'event') {
            $tarif_ev = floatval($row['tarif_event'] ?? 500000);
            $biaya_pengiriman = $armada * $tarif_ev;
            $tot_biaya_event += $biaya_pengiriman;
        } elseif ($row['asal_sampah'] === 'reguler') {
            $ym_key = $row['id_tps'] . '_' . date('Y-m', strtotime($row['created_at']));
            if (!isset($reguler_active_months[$ym_key])) {
                $reguler_active_months[$ym_key] = floatval($row['tarif_reguler'] ?? 400000);
            }
        }

        $formatted_data[] = [
            "id"               => intval($row['id']),
            "tanggal_waktu"    => $row['created_at'],
            "id_tps"           => intval($row['id_tps']),
            "nama_tps"         => $row['nama_tps'],
            "lokasi_tps"       => $row['lokasi_tps'],
            "petugas_input"    => $row['nama_petugas'] ?? '-',
            "role_petugas"     => $row['role_user'] ?? '-',
            "kategori"         => $row['asal_sampah'],
            "jumlah_armada"    => $armada,
            "berat_kg"         => [
                "organik"   => $org,
                "anorganik" => $anorg,
                "residu"    => $residu,
                "lainnya"   => $lainnya,
                "total"     => round($sub_tot, 2)
            ],
            "biaya_rupiah"     => ($row['asal_sampah'] === 'event') ? $biaya_pengiriman : "Flat Bulanan",
            "catatan"          => $row['masukan'] ?? '',
            "url_bukti_foto"   => !empty($row['bukti_foto']) ? $base_dir . "/uploads_tps/" . $row['bukti_foto'] : null
        ];
    }

    $tot_biaya_reguler = array_sum($reguler_active_months);

    // ==========================================
    // 5. KIRIM RESPONSE JSON
    // ==========================================
    http_response_code(200);
    echo json_encode([
        "status"  => "success",
        "filter_diterapkan" => [
            "tgl_mulai" => $tgl_mulai ?: null,
            "tgl_akhir" => $tgl_akhir ?: null,
            "bulan"     => $bulan ?: null,
            "tahun"     => $tahun ?: null
        ],
        "ringkasan" => [
            "total_transaksi"     => count($formatted_data),
            "total_berat_kg"      => round($tot_organik + $tot_anorganik + $tot_residu + $tot_lainnya, 2),
            "total_organik_kg"    => round($tot_organik, 2),
            "total_anorganik_kg"  => round($tot_anorganik, 2),
            "total_residu_kg"     => round($tot_residu, 2),
            "total_lainnya_kg"    => round($tot_lainnya, 2),
            "total_biaya_event"   => $tot_biaya_event,
            "total_biaya_reguler" => $tot_biaya_reguler,
            "total_biaya_semua"   => $tot_biaya_event + $tot_biaya_reguler
        ],
        "data" => $formatted_data
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status"  => "error",
        "message" => "Database error: " . $e->getMessage()
    ]);
}
