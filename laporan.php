<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

// ==========================================
// 1. KONEKSI DATABASE & KONFIGURASI API
// ==========================================
require_once '../../../config/database.php';

$API_ENDPOINT_URL = 'https://opsprambo.my.id/pma/api_sampah.php';
$API_SECRET_KEY   = 'TWC_TPS3R_2026_SECRET';

$pesan_error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

function fetchMonitoringApi($url, $apiKey, $queryParams = [])
{
    $cleanParams = array_filter($queryParams, function ($v) {
        return $v !== '' && $v !== null;
    });
    $fullUrl = $url . (!empty($cleanParams) ? '?' . http_build_query($cleanParams) : '');

    $responseBody = false;
    $httpCode     = 0;

    if (function_exists('curl_init')) {
        $ch = curl_init($fullUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'X-API-KEY: ' . $apiKey
            ]
        ]);
        $responseBody = curl_exec($ch);
        $httpCode     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr      = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            return ['status' => 'error', 'message' => 'cURL Error: ' . $curlErr];
        }
    } else {
        $opts = [
            'http' => [
                'method'        => 'GET',
                'timeout'       => 20,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\nX-API-KEY: {$apiKey}\r\n"
            ]
        ];
        $context      = stream_context_create($opts);
        $responseBody = @file_get_contents($fullUrl, false, $context);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = intval($m[1]);
        }
    }

    if ($responseBody === false) {
        return ['status' => 'error', 'message' => 'Tidak dapat terhubung ke endpoint API TPS3R.'];
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        return ['status' => 'error', 'message' => 'Response API bukan JSON valid (HTTP ' . $httpCode . ').'];
    }

    return $decoded;
}

// ==========================================
// 2. LOGOUT MANUAL
// ==========================================
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ==========================================
// 3. PROSES LOGIN (KHUSUS ROLE TWC)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $username = trim($_POST['username'] ?? '');
    $pass     = $_POST['password'] ?? '';

    try {
        $stmt = $pdo->prepare("
            SELECT u.*, t.nama_tps
            FROM pma_users_tps u
            LEFT JOIN pma_master_tps t ON u.id_tps = t.id_tps
            WHERE u.username = ?
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $is_password_valid = password_verify($pass, $user['password']) || ($pass === $user['password']);

            if ($is_password_valid) {
                if (strtoupper(trim($user['role'] ?? '')) !== 'TWC') {
                    $pesan_error = "Akses ditolak! Halaman laporan ini khusus untuk akun TWC.";
                } else {
                    $_SESSION['user_id_tps']  = $user['id_user'];
                    $_SESSION['role_tps']     = $user['role'];
                    $_SESSION['id_tps']       = $user['id_tps'];
                    $_SESSION['nama_tps']     = $user['nama_tps'] ?? 'Instansi/Pusat';
                    $_SESSION['nama_petugas'] = $user['nama_petugas'];

                    header("Location: " . $_SERVER['PHP_SELF']);
                    exit;
                }
            } else {
                $pesan_error = "Username atau Password salah!";
            }
        } else {
            $pesan_error = "Username atau Password salah!";
        }
    } catch (PDOException $e) {
        $pesan_error = "Terjadi kesalahan pada database: " . $e->getMessage();
    }
}

$is_logged_in = isset($_SESSION['user_id_tps']);
$user_role    = $_SESSION['role_tps'] ?? '';
$is_twc_role  = ($is_logged_in && strtoupper(trim($user_role)) === 'TWC');

// ==========================================
// 4. PARAMETER FILTER BULAN, TAHUN, TPS, KATEGORI
// ==========================================
$nama_bulan_id = [
    1 => 'Januari',
    2 => 'Februari',
    3 => 'Maret',
    4 => 'April',
    5 => 'Mei',
    6 => 'Juni',
    7 => 'Juli',
    8 => 'Agustus',
    9 => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember'
];

$f_bulan    = isset($_GET['bulan']) ? $_GET['bulan'] : date('n');
$f_tahun    = isset($_GET['tahun']) ? $_GET['tahun'] : date('Y');
$f_tps      = $_GET['filter_tps'] ?? '';
$f_kategori = $_GET['filter_kategori'] ?? '';

$periode_teks = '';
if (!empty($f_bulan) && !empty($f_tahun)) {
    $periode_teks = ($nama_bulan_id[intval($f_bulan)] ?? date('F', mktime(0, 0, 0, intval($f_bulan), 10))) . ' ' . $f_tahun;
} elseif (!empty($f_tahun)) {
    $periode_teks = 'Tahun ' . $f_tahun . ' (Rekap Bulanan)';
} else {
    $periode_teks = 'Semua Periode';
}

// ==========================================
// 5. AMBIL & OLAH DATA DARI API (KHUSUS ROLE TWC)
// ==========================================
$data_master_tps     = [];
$data_sampah         = [];
$monitored_tps_list  = [];
$tren_map            = [];
$tps_daily_matrix    = [];
$matrix_chunks       = [];

$mode_tren_api       = ((!empty($f_tahun) && empty($f_bulan)) ? 'bulanan' : 'harian');
$is_grouped_by_month = ($mode_tren_api === 'bulanan');

$total_kiriman_reguler = 0;
$total_kiriman_event   = 0;
$total_berat_all       = 0;

if ($is_twc_role) {
    $api_response = fetchMonitoringApi($API_ENDPOINT_URL, $API_SECRET_KEY, [
        'bulan' => $f_bulan,
        'tahun' => $f_tahun,
    ]);

    $mode_tren_api       = $api_response['mode_tren'] ?? $mode_tren_api;
    $is_grouped_by_month = ($mode_tren_api === 'bulanan');

    if (($api_response['status'] ?? '') === 'success') {
        $raw_api_rows = $api_response['data'] ?? [];
        $tps_unique   = [];

        foreach ($raw_api_rows as $item) {
            $id_tps_item   = intval($item['id_tps']);
            $nama_tps_item = $item['nama_tps'] ?? ('TPS #' . $id_tps_item);

            if (!isset($tps_unique[$id_tps_item])) {
                $tps_unique[$id_tps_item] = [
                    'id_tps'   => $id_tps_item,
                    'nama_tps' => $nama_tps_item
                ];
            }

            if (!empty($f_tps) && $id_tps_item !== intval($f_tps)) {
                continue;
            }
            if (!empty($f_kategori) && ($item['kategori'] ?? '') !== $f_kategori) {
                continue;
            }

            $berat_obj = $item['berat_kg'] ?? [];
            $data_sampah[] = [
                'id'              => intval($item['id']),
                'id_tps'          => $id_tps_item,
                'nama_tps'        => $nama_tps_item,
                'asal_sampah'     => $item['kategori'] ?? 'reguler',
                'jumlah_armada'   => max(1, intval($item['jumlah_armada'] ?? 1)),
                'berat_organik'   => floatval($berat_obj['organik'] ?? 0),
                'berat_anorganik' => floatval($berat_obj['anorganik'] ?? 0),
                'berat_residu'    => floatval($berat_obj['residu'] ?? 0),
                'berat_lainnya'   => floatval($berat_obj['lainnya'] ?? 0),
                'created_at'      => $item['tanggal_waktu'],
            ];
        }

        $data_master_tps = array_values($tps_unique);
        usort($data_master_tps, function ($a, $b) {
            return strcmp($a['nama_tps'], $b['nama_tps']);
        });

        foreach ($data_master_tps as $m_tps) {
            if (!empty($f_tps) && intval($m_tps['id_tps']) !== intval($f_tps)) continue;
            $monitored_tps_list[intval($m_tps['id_tps'])] = $m_tps['nama_tps'];
        }

        if ($is_grouped_by_month) {
            foreach (($api_response['tren_pengiriman_bulanan'] ?? []) as $tb) {
                $p_key   = $tb['periode'];
                $bln_num = intval(date('n', strtotime($p_key . '-01')));
                $tren_map[$p_key] = [
                    'key'        => $p_key,
                    'label'      => ($nama_bulan_id[$bln_num] ?? $tb['label']) . ' ' . $tb['tahun'],
                    'short_lbl'  => substr($nama_bulan_id[$bln_num] ?? $tb['label'], 0, 3) . ' ' . $tb['tahun'],
                    'is_kosong'  => true,
                    'tps_aktif'  => [],
                    'tps_kosong' => []
                ];
            }
        } else {
            foreach (($api_response['tren_pengiriman_harian'] ?? []) as $th) {
                $d_key   = $th['tanggal'];
                $bln_num = intval(date('n', strtotime($d_key)));
                $tren_map[$d_key] = [
                    'key'        => $d_key,
                    'label'      => date('d', strtotime($d_key)) . ' ' . substr($nama_bulan_id[$bln_num] ?? date('M', strtotime($d_key)), 0, 3),
                    'short_lbl'  => date('d/m', strtotime($d_key)),
                    'is_kosong'  => true,
                    'tps_aktif'  => [],
                    'tps_kosong' => []
                ];
            }
        }

        if (empty($tren_map) && !empty($f_bulan) && !empty($f_tahun)) {
            $days_in_month = cal_days_in_month(CAL_GREGORIAN, intval($f_bulan), intval($f_tahun));
            for ($d = 1; $d <= $days_in_month; $d++) {
                $d_key = sprintf('%04d-%02d-%02d', intval($f_tahun), intval($f_bulan), $d);
                $tren_map[$d_key] = [
                    'key'        => $d_key,
                    'label'      => sprintf('%02d', $d) . ' ' . substr($nama_bulan_id[intval($f_bulan)], 0, 3),
                    'short_lbl'  => sprintf('%02d/%02d', $d, intval($f_bulan)),
                    'is_kosong'  => true,
                    'tps_aktif'  => [],
                    'tps_kosong' => []
                ];
            }
        }

        foreach ($monitored_tps_list as $m_id => $m_name) {
            $tps_daily_matrix[$m_id] = [];
            foreach ($tren_map as $t_key => $t_item) {
                $tps_daily_matrix[$m_id][$t_key] = [
                    'total'          => 0,
                    'reguler_kg'     => 0,
                    'event_kg'       => 0,
                    'reguler_ritase' => 0,
                    'event_ritase'   => 0,
                ];
            }
        }

        foreach ($data_sampah as $row) {
            $t_kg       = $row['berat_organik'] + $row['berat_anorganik'] + $row['berat_residu'] + $row['berat_lainnya'];
            $id_tps_row = intval($row['id_tps']);
            $is_event   = ($row['asal_sampah'] === 'event');

            $total_berat_all += $t_kg;
            if ($is_event) {
                $total_kiriman_event++;
            } else {
                $total_kiriman_reguler++;
            }

            if ($is_grouped_by_month) {
                $t_key     = date('Y-m', strtotime($row['created_at']));
                $bln_num   = intval(date('n', strtotime($row['created_at'])));
                $t_label   = ($nama_bulan_id[$bln_num] ?? date('M', strtotime($row['created_at']))) . ' ' . date('Y', strtotime($row['created_at']));
                $short_lbl = substr($nama_bulan_id[$bln_num] ?? date('M', strtotime($row['created_at'])), 0, 3) . ' ' . date('Y', strtotime($row['created_at']));
            } else {
                $t_key     = date('Y-m-d', strtotime($row['created_at']));
                $bln_num   = intval(date('n', strtotime($row['created_at'])));
                $t_label   = date('d', strtotime($row['created_at'])) . ' ' . substr($nama_bulan_id[$bln_num] ?? date('M', strtotime($row['created_at'])), 0, 3);
                $short_lbl = date('d/m', strtotime($row['created_at']));
            }

            if (!isset($tren_map[$t_key])) {
                $tren_map[$t_key] = [
                    'key'        => $t_key,
                    'label'      => $t_label,
                    'short_lbl'  => $short_lbl,
                    'is_kosong'  => false,
                    'tps_aktif'  => [],
                    'tps_kosong' => []
                ];
            }

            $tren_map[$t_key]['is_kosong'] = false;
            $tren_map[$t_key]['tps_aktif'][$id_tps_row] = $row['nama_tps'];

            if (!isset($monitored_tps_list[$id_tps_row])) {
                $monitored_tps_list[$id_tps_row] = $row['nama_tps'];
            }
            if (!isset($tps_daily_matrix[$id_tps_row][$t_key])) {
                $tps_daily_matrix[$id_tps_row][$t_key] = [
                    'total'          => 0,
                    'reguler_kg'     => 0,
                    'event_kg'       => 0,
                    'reguler_ritase' => 0,
                    'event_ritase'   => 0,
                ];
            }

            $tps_daily_matrix[$id_tps_row][$t_key]['total'] += $t_kg;
            if ($is_event) {
                $tps_daily_matrix[$id_tps_row][$t_key]['event_kg']     += $t_kg;
                $tps_daily_matrix[$id_tps_row][$t_key]['event_ritase'] += 1;
            } else {
                $tps_daily_matrix[$id_tps_row][$t_key]['reguler_kg']     += $t_kg;
                $tps_daily_matrix[$id_tps_row][$t_key]['reguler_ritase'] += 1;
            }
        }

        ksort($tren_map);

        foreach ($tren_map as $t_key => &$t_item) {
            $missing_names = [];
            foreach ($monitored_tps_list as $m_id => $m_name) {
                if (!isset($t_item['tps_aktif'][$m_id])) {
                    $missing_names[] = $m_name;
                }
                if (!isset($tps_daily_matrix[$m_id][$t_key])) {
                    $tps_daily_matrix[$m_id][$t_key] = [
                        'total'          => 0,
                        'reguler_kg'     => 0,
                        'event_kg'       => 0,
                        'reguler_ritase' => 0,
                        'event_ritase'   => 0,
                    ];
                }
            }
            $t_item['tps_kosong'] = $missing_names;
            $t_item['is_kosong']  = (count($missing_names) === count($monitored_tps_list) && count($monitored_tps_list) > 0);
        }
        unset($t_item);

        if (!$is_grouped_by_month && count($tren_map) > 16) {
            $matrix_chunks = array_chunk($tren_map, 15, true);
        } else {
            $matrix_chunks = [$tren_map];
        }
    } else {
        $pesan_error = "Gagal memuat data dari API (" . htmlspecialchars($API_ENDPOINT_URL) . "): " . ($api_response['message'] ?? 'Unknown error');
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Matriks Status & Kategori Pengiriman TPS3R (TWC) - <?= htmlspecialchars($periode_teks) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>

    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #f1f5f9;
            color: #1e293b;
            -webkit-tap-highlight-color: transparent;
        }

        .report-container {
            max-width: 1180px;
            margin: 0 auto;
        }

        .app-card {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
            border: 1px solid #e2e8f0;
            padding: 20px;
            margin-bottom: 20px;
        }

        .form-control,
        .form-select {
            border-radius: 10px;
            padding: 10px 14px;
            border: 1.5px solid #e2e8f0;
            font-size: 0.95rem;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #10b981;
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.15);
        }

        .header-logo-img {
            height: 42px;
            width: auto;
            object-fit: contain;
        }

        .login-logo-img {
            height: 42px;
            max-width: 110px;
            width: auto;
            object-fit: contain;
        }

        .chunk-badge {
            display: inline-block;
            background-color: #e2e8f0;
            color: #0f172a;
            font-weight: 700;
            font-size: 0.78rem;
            padding: 4px 10px;
            border-radius: 6px;
            margin-bottom: 8px;
        }

        /* =========================================================
           STYLING TABEL MATRIKS RESPONSIF & STICKY COLUMN DI HP
           ========================================================= */
        .table-responsive-matrix {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border-radius: 8px;
            border: 1px solid #cbd5e1;
        }

        .matrix-table {
            font-size: 0.75rem;
            border-collapse: separate;
            border-spacing: 0;
            width: 100%;
            table-layout: fixed;
            background-color: #ffffff;
        }

        .matrix-table th,
        .matrix-table td {
            border-right: 1px solid #94a3b8 !important;
            border-bottom: 1px solid #94a3b8 !important;
            padding: 6px 3px;
            text-align: center;
            vertical-align: middle;
            word-wrap: break-word;
        }

        .matrix-table thead th {
            background-color: #f8fafc;
            font-weight: 700;
            color: #0f172a;
            font-size: 0.72rem;
            border-top: none !important;
        }

        .matrix-tps-col {
            width: 165px;
            min-width: 165px;
            text-align: left !important;
            font-weight: 700;
            background-color: #f8fafc !important;
            padding-left: 10px !important;
            padding-right: 8px !important;
            font-size: 0.75rem;
        }

        .matrix-sum-col {
            width: 58px;
            min-width: 58px;
            font-size: 0.72rem;
        }

        .cell-reguler {
            background-color: #dcfce7 !important;
            color: #166534 !important;
        }

        .cell-event {
            background-color: #fef3c7 !important;
            color: #92400e !important;
        }

        .cell-mixed {
            background-color: #dbeafe !important;
            color: #1e40af !important;
        }

        .cell-kosong {
            background-color: #fee2e2 !important;
            color: #b91c1c !important;
        }

        .cell-icon {
            font-size: 0.85rem;
            font-weight: 800;
            display: block;
            line-height: 1.1;
        }

        .cell-subtext {
            font-size: 0.65rem;
            display: block;
            margin-top: 2px;
        }

        .cell-cat-tag {
            font-size: 0.58rem;
            display: block;
            opacity: 0.9;
        }

        /* =========================================================
           OPTIMASI KHUSUS LAYAR HP (MOBILE VIEWPORT < 768px)
           ========================================================= */
        @media (max-width: 767.98px) {
            .app-card {
                padding: 14px;
                border-radius: 12px;
                margin-bottom: 14px;
            }

            /* Paksa tabel punya lebar minimal yang lega agar sel tanggal tidak gepeng */
            .matrix-table {
                min-width: 960px;
            }

            /* Sticky Kolom Pertama (Nama TPS3R) agar tetap terlihat saat digeser ke kanan */
            .matrix-table th.matrix-tps-col,
            .matrix-table td.matrix-tps-col {
                position: sticky;
                left: 0;
                z-index: 3;
                width: 135px;
                min-width: 135px;
                max-width: 135px;
                font-size: 0.72rem;
                box-shadow: 3px 0 6px -2px rgba(15, 23, 42, 0.12);
            }

            .matrix-table thead th.matrix-tps-col {
                z-index: 4;
                background-color: #f1f5f9 !important;
            }

            /* Form select lebih nyaman disentuh jari (min-height 40px, font 14px+) */
            .form-select-sm {
                font-size: 0.85rem !important;
                padding: 8px 10px !important;
                min-height: 40px;
            }

            .report-title-mobile {
                font-size: 0.98rem !important;
                line-height: 1.3;
            }

            .summary-box-mobile {
                width: 100%;
                background-color: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                padding: 8px 12px;
                display: flex;
                justify-content: space-between;
                align-items: center;
                text-align: left !important;
            }
        }

        @media (max-width: 576px) {
            .header-logo-img {
                height: 26px;
            }

            .login-logo-img {
                height: 34px;
                max-width: 85px;
            }

            .navbar-brand {
                font-size: 0.85rem !important;
            }
        }

        /* =========================================================
           MODE SNAPSHOT FOTO PROPORSIONAL (1120px LEBAR A4)
           ========================================================= */
        .snapshot-mode {
            width: 1120px !important;
            max-width: 1120px !important;
            background: #ffffff !important;
            padding: 24px !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            margin: 0 !important;
        }

        .snapshot-mode .table-responsive-matrix {
            overflow: visible !important;
            border: none !important;
        }

        .snapshot-mode .matrix-table {
            min-width: 100% !important;
            width: 100% !important;
        }

        .snapshot-mode .matrix-tps-col {
            position: static !important;
            box-shadow: none !important;
            width: 165px !important;
            min-width: 165px !important;
            max-width: none !important;
        }

        /* ==============================================================
           MODE EKSPOR PDF: BERSIH & IDENTIK DENGAN TAMPILAN EKSPOR FOTO
           ============================================================== */
        @page {
            size: A4 landscape;
            margin: 6mm;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                box-shadow: none !important;
            }

            html,
            body {
                display: block !important;
                background-color: #ffffff !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }

            .container-fluid,
            .report-container {
                display: block !important;
                max-width: 100% !important;
                width: 100% !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            #exportableReportArea {
                display: block !important;
                width: 1120px !important;
                max-width: 1120px !important;
                margin: 0 auto !important;
                padding: 8px !important;
                background-color: #ffffff !important;
                zoom: 0.90;
            }

            .app-card {
                display: block !important;
                background: #ffffff !important;
                border: 1px solid #cbd5e1 !important;
                border-radius: 12px !important;
                padding: 16px !important;
                margin-bottom: 0 !important;
                box-shadow: none !important;
            }

            .table-responsive-matrix {
                overflow: visible !important;
                border: none !important;
            }

            .matrix-table {
                min-width: 100% !important;
                width: 100% !important;
                table-layout: fixed !important;
                font-size: 0.72rem !important;
            }

            .matrix-table th,
            .matrix-table td {
                padding: 5px 2px !important;
            }

            .matrix-tps-col {
                position: static !important;
                width: 160px !important;
                min-width: 160px !important;
                max-width: none !important;
            }

            .matrix-sum-col {
                width: 55px !important;
            }
        }
    </style>
</head>

<body class="pb-5">

    <!-- NAVBAR ATAS (RESPONSIF HP & DESKTOP) -->
    <nav class="navbar navbar-dark bg-success shadow-sm mb-3 mb-md-4 d-print-none">
        <div class="container-fluid px-2 px-md-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <img src="img/injourney.png" alt="InJourney" class="header-logo-img bg-white p-1 rounded" onerror="this.style.display='none';">
                <span class="navbar-brand fw-bold m-0 fs-6">
                    <i class="fa-solid fa-table-cells me-1 me-md-2"></i>Matriks TPS3R <span class="d-none d-sm-inline">(TWC)</span>
                </span>
            </div>
            <div class="d-flex align-items-center gap-1 gap-md-3">
                <?php if ($is_logged_in): ?>
                    <span class="small text-white d-none d-lg-inline">
                        <i class="fa-solid fa-user me-1"></i> <?= htmlspecialchars($_SESSION['nama_petugas'] ?? $_SESSION['nama_tps']) ?>
                        <span class="badge bg-light text-success ms-1"><?= htmlspecialchars($user_role) ?></span>
                    </span>
                    <?php if ($is_twc_role): ?>
                        <a href="input_tps.php" class="btn btn-sm btn-light text-success fw-bold px-2 px-md-3" title="Kembali ke Dashboard">
                            <i class="fa-solid fa-arrow-left"></i><span class="d-none d-sm-inline ms-1">Dashboard</span>
                        </a>
                    <?php endif; ?>
                    <a href="?logout=1" class="btn btn-sm btn-light text-danger fw-bold px-2 px-md-3" title="Keluar">
                        <i class="fa-solid fa-power-off"></i><span class="d-none d-sm-inline ms-1">Keluar</span>
                    </a>
                <?php endif; ?>
                <img src="img/Prambanan.png" alt="Prambanan" class="header-logo-img bg-white p-1 rounded" onerror="this.style.display='none';">
            </div>
        </div>
    </nav>

    <div class="container-fluid px-2 px-sm-3 px-md-4 report-container">

        <?php if (!empty($pesan_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-sm mb-3 d-print-none small" role="alert">
                <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= $pesan_error ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (!$is_logged_in): ?>
            <!-- FORM LOGIN KHUSUS TWC -->
            <div class="row justify-content-center py-4 py-md-5 mx-0">
                <div class="col-12 col-sm-8 col-md-5 col-lg-4 px-1">
                    <div class="app-card p-4 shadow">
                        <div class="text-center mb-4">
                            <div class="d-flex align-items-center justify-content-center gap-2 gap-sm-3 mb-3 flex-nowrap">
                                <img src="../../assets/img/injourney.png" alt="Logo InJourney" class="login-logo-img img-fluid" onerror="this.style.display='none';">
                                <div class="d-inline-flex align-items-center justify-content-center bg-success text-white rounded-circle shadow-sm" style="width: 40px; height: 40px; flex-shrink: 0;">
                                    <i class="fa-solid fa-recycle fs-5"></i>
                                </div>
                                <img src="../../assets/img/Prambanan.png" alt="Logo Prambanan" class="login-logo-img img-fluid" onerror="this.style.display='none';">
                            </div>

                            <h5 class="fw-bold text-dark m-0">Masuk Aplikasi (TWC)</h5>
                            <span class="text-muted small">Silakan login menggunakan akun TWC untuk mengakses laporan</span>
                        </div>

                        <form method="POST" action="">
                            <input type="hidden" name="action" value="login">
                            <div class="mb-3">
                                <label class="form-label fw-semibold small text-secondary">Username</label>
                                <input type="text" name="username" class="form-control" placeholder="Username TWC Anda" autocomplete="username" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-semibold small text-secondary">Password</label>
                                <input type="password" name="password" class="form-control" placeholder="••••••••" autocomplete="current-password" required>
                            </div>
                            <button type="submit" class="btn btn-success w-100 py-2 fw-bold">
                                <i class="fa-solid fa-right-to-bracket me-2"></i>Masuk Aplikasi
                            </button>
                        </form>
                    </div>
                </div>
            </div>

        <?php elseif (!$is_twc_role): ?>
            <!-- BLOKIR JIKA SUDAH LOGIN DENGAN ROLE SELAIN TWC -->
            <div class="row justify-content-center py-4 py-md-5 mx-0">
                <div class="col-12 col-sm-9 col-md-6 col-lg-5 px-1">
                    <div class="app-card p-4 text-center border-danger border-2 shadow-sm">
                        <div class="d-inline-flex align-items-center justify-content-center bg-danger-subtle text-danger rounded-circle mb-3" style="width: 56px; height: 56px;">
                            <i class="fa-solid fa-lock fs-3"></i>
                        </div>
                        <h5 class="fw-bold text-danger mb-2">Akses Ditolak</h5>
                        <p class="text-muted small mb-4">
                            Maaf, halaman laporan matriks ini hanya dapat diakses oleh akun dengan hak akses <strong>TWC</strong>.
                            Akun Anda saat ini terdaftar sebagai <strong><?= htmlspecialchars($user_role) ?></strong>.
                        </p>
                        <div class="d-flex justify-content-center gap-2">
                            <a href="?logout=1" class="btn btn-danger btn-sm fw-bold px-3 py-2">
                                <i class="fa-solid fa-right-from-bracket me-1"></i> Keluar &amp; Login Akun TWC
                            </a>
                        </div>
                    </div>
                </div>
            </div>

        <?php else: ?>

            <!-- PANEL FILTER BULAN, TAHUN & TOMBOL EKSPOR (RESPONSIF MOBILE) -->
            <div class="app-card d-print-none">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-stretch align-items-md-center gap-2 mb-3 pb-2 border-bottom">
                    <h6 class="fw-bold m-0 text-dark">
                        <i class="fa-solid fa-filter text-success me-2"></i>Filter Periode &amp; Ekspor
                    </h6>

                    <!-- 3 TOMBOL EKSPOR: RAPI DI HP & DESKTOP -->
                    <div class="row g-1 g-sm-2">
                        <div class="col-4 col-sm-auto">
                            <button type="button" id="btnExportFoto" onclick="exportToPhoto()" class="btn btn-warning btn-sm fw-bold text-dark w-100 py-2 py-sm-1">
                                <i class="fa-solid fa-camera me-1"></i><span class="d-none d-sm-inline">Ekspor </span>Foto
                            </button>
                        </div>
                        <div class="col-4 col-sm-auto">
                            <button type="button" onclick="exportToWord()" class="btn btn-primary btn-sm fw-bold w-100 py-2 py-sm-1">
                                <i class="fa-solid fa-file-word me-1"></i><span class="d-none d-sm-inline">Ekspor </span>Word
                            </button>
                        </div>
                        <div class="col-4 col-sm-auto">
                            <button type="button" onclick="window.print()" class="btn btn-danger btn-sm fw-bold w-100 py-2 py-sm-1">
                                <i class="fa-solid fa-file-pdf me-1"></i><span class="d-none d-sm-inline">Ekspor </span>PDF
                            </button>
                        </div>
                    </div>
                </div>

                <form method="GET" action="" class="row g-2 align-items-end">
                    <div class="col-md-3 col-6">
                        <label class="form-label small fw-bold text-secondary mb-1">Bulan</label>
                        <select name="bulan" class="form-select form-select-sm" onchange="this.form.submit()">
                            <option value="">-- Semua Bulan --</option>
                            <?php foreach ($nama_bulan_id as $num_b => $nama_b): ?>
                                <option value="<?= $num_b ?>" <?= (string)$f_bulan === (string)$num_b ? 'selected' : '' ?>>
                                    <?= $nama_b ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary mb-1">Tahun</label>
                        <select name="tahun" class="form-select form-select-sm" onchange="this.form.submit()">
                            <?php for ($y = date('Y'); $y >= 2024; $y--): ?>
                                <option value="<?= $y ?>" <?= (string)$f_tahun === (string)$y ? 'selected' : '' ?>>
                                    <?= $y ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="col-md-3 col-6">
                        <label class="form-label small fw-bold text-secondary mb-1">Filter TPS3R</label>
                        <select name="filter_tps" class="form-select form-select-sm" onchange="this.form.submit()">
                            <option value="">-- Semua TPS3R --</option>
                            <?php foreach ($data_master_tps as $t): ?>
                                <option value="<?= $t['id_tps'] ?>" <?= (string)$f_tps === (string)$t['id_tps'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($t['nama_tps']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary mb-1">Kategori</label>
                        <select name="filter_kategori" class="form-select form-select-sm" onchange="this.form.submit()">
                            <option value="">-- Semua --</option>
                            <option value="reguler" <?= $f_kategori === 'reguler' ? 'selected' : '' ?>>Reguler Saja</option>
                            <option value="event" <?= $f_kategori === 'event' ? 'selected' : '' ?>>Event Saja</option>
                        </select>
                    </div>

                    <div class="col-md-2 col-12 mt-2 mt-md-0">
                        <a href="<?= $_SERVER['PHP_SELF'] ?>" class="btn btn-outline-secondary btn-sm w-100 py-2 py-md-1">
                            <i class="fa-solid fa-rotate-right me-1"></i> Reset Filter
                        </a>
                    </div>
                </form>
            </div>

            <!-- ========================================================================= -->
            <!-- AREA LAPORAN UTAMA (IDENTIK DI LAYAR, EKSPOR FOTO PNG, & EKSPOR PDF)      -->
            <!-- ========================================================================= -->
            <div id="exportableReportArea">

                <!-- KOP / HEADER LAPORAN RESMI & MATRIKS PENGIRIMAN -->
                <div class="app-card mb-0">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 pb-3 border-bottom border-2">
                        <div class="d-flex align-items-center gap-2 gap-md-3">
                            <img src="img/injourney.png" alt="InJourney" class="header-logo-img" onerror="this.style.display='none';">
                            <div>
                                <h5 class="fw-bold m-0 text-dark text-uppercase report-title-mobile">
                                    Laporan Monitoring Status &amp; Kategori Pengiriman TPS3R
                                </h5>
                                <div class="text-muted small mt-1" style="font-size: 0.78rem;">
                                    Periode: <strong class="text-success"><?= htmlspecialchars($periode_teks) ?></strong>
                                    &bull; Kategori: <strong><?= $f_kategori ? ucfirst($f_kategori) : 'Reguler & Event' ?></strong>
                                    <span class="d-block d-sm-inline">
                                        <span class="d-none d-sm-inline">&bull; </span>Dicetak: <?= date('d/m/Y H:i') ?> WIB
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex align-items-center justify-content-between gap-3 w-100 w-md-auto">
                            <div class="text-end small summary-box-mobile">
                                <div>Total Bobot: <strong class="text-primary"><?= number_format($total_berat_all, 2, ',', '.') ?> Kg</strong></div>
                                <div>Reguler: <strong><?= $total_kiriman_reguler ?>x</strong> &bull; Event: <strong><?= $total_kiriman_event ?>x</strong></div>
                            </div>
                            <img src="img/Prambanan.png" alt="Prambanan" class="header-logo-img d-none d-md-block" onerror="this.style.display='none';">
                        </div>
                    </div>

                    <!-- BAGIAN MATRIKS STATUS & KATEGORI PENGIRIMAN -->
                    <div class="mt-3">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <h6 class="fw-bold m-0 text-dark">
                                <i class="fa-solid fa-table-cells text-success me-2"></i>Matriks Pengiriman <?= $is_grouped_by_month ? 'Bulanan' : 'Harian' ?> TPS3R
                            </h6>

                            <!-- LEGENDA STATUS -->
                            <div class="d-flex flex-wrap gap-1 gap-sm-2 align-items-center" style="font-size: 0.72rem;">
                                <span class="px-2 py-1 rounded border cell-reguler fw-semibold">
                                    ✓ Reguler
                                </span>
                                <span class="px-2 py-1 rounded border cell-event fw-semibold">
                                    ★ Event
                                </span>
                                <span class="px-2 py-1 rounded border cell-mixed fw-semibold">
                                    ✓+★ Reg &amp; Evt
                                </span>
                                <span class="px-2 py-1 rounded border cell-kosong fw-semibold">
                                    ✕ Kosong
                                </span>
                            </div>
                        </div>

                        <!-- PETUNJUK GESER KHUSUS DI HP -->
                        <div class="d-md-none text-muted mb-2 d-print-none" style="font-size: 0.73rem;">
                            <i class="fa-solid fa-arrows-left-right text-success me-1"></i> Geser tabel ke kiri/kanan untuk melihat seluruh tanggal.
                        </div>

                        <?php if (empty($monitored_tps_list) || empty($tren_map)): ?>
                            <div class="alert alert-warning small m-0">
                                Belum ada data pengiriman atau daftar TPS3R pada periode yang dipilih.
                            </div>
                        <?php else: ?>
                            <?php
                            $total_chunks = count($matrix_chunks);
                            foreach ($matrix_chunks as $chunk_idx => $chunk_items):
                                $first_item  = reset($chunk_items);
                                $last_item   = end($chunk_items);
                                $chunk_title = ($total_chunks > 1)
                                    ? 'Periode Bagian ' . ($chunk_idx + 1) . ' (' . $first_item['label'] . ' s/d ' . $last_item['label'] . ')'
                                    : '';
                            ?>
                                <div class="<?= $chunk_idx < ($total_chunks - 1) ? 'mb-4' : 'mb-1' ?>">
                                    <?php if (!empty($chunk_title)): ?>
                                        <div class="chunk-badge">
                                            <i class="fa-regular fa-calendar me-1"></i> <?= htmlspecialchars($chunk_title) ?>
                                        </div>
                                    <?php endif; ?>

                                    <div class="table-responsive-matrix">
                                        <table class="matrix-table matrix-export-table" data-chunk-title="<?= htmlspecialchars($chunk_title) ?>">
                                            <thead>
                                                <tr>
                                                    <th class="matrix-tps-col">Nama TPS3R</th>
                                                    <?php foreach ($chunk_items as $t_key => $t_item): ?>
                                                        <th style="<?= !empty($t_item['is_kosong']) ? 'background-color:#fee2e2 !important; color:#b91c1c;' : '' ?>">
                                                            <?= htmlspecialchars($t_item['short_lbl']) ?>
                                                        </th>
                                                    <?php endforeach; ?>
                                                    <th class="matrix-sum-col" style="background-color:#eff6ff !important; color:#1d4ed8;">Kirim</th>
                                                    <th class="matrix-sum-col" style="background-color:#fef2f2 !important; color:#b91c1c;">Kosong</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($monitored_tps_list as $m_id => $m_name):
                                                    $jml_hadir_chunk  = 0;
                                                    $jml_kosong_chunk = 0;
                                                ?>
                                                    <tr>
                                                        <td class="matrix-tps-col">
                                                            <?= htmlspecialchars($m_name) ?>
                                                        </td>

                                                        <?php foreach ($chunk_items as $t_key => $t_item):
                                                            $cell      = $tps_daily_matrix[$m_id][$t_key] ?? null;
                                                            $reg_rit   = intval($cell['reguler_ritase'] ?? 0);
                                                            $evt_rit   = intval($cell['event_ritase'] ?? 0);
                                                            $total_kg  = floatval($cell['total'] ?? 0);
                                                            $has_kirim = ($reg_rit + $evt_rit) > 0;

                                                            if ($has_kirim) {
                                                                $jml_hadir_chunk++;
                                                            } else {
                                                                $jml_kosong_chunk++;
                                                            }
                                                        ?>
                                                            <?php if (!$has_kirim): ?>
                                                                <td class="cell-kosong">
                                                                    <span class="cell-icon">✕</span>
                                                                    <span class="cell-subtext">Kosong</span>
                                                                </td>
                                                            <?php elseif ($reg_rit > 0 && $evt_rit > 0): ?>
                                                                <td class="cell-mixed">
                                                                    <span class="cell-icon">✓+★</span>
                                                                    <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?></span>
                                                                    <span class="cell-cat-tag">Reg&amp;Evt</span>
                                                                </td>
                                                            <?php elseif ($evt_rit > 0): ?>
                                                                <td class="cell-event">
                                                                    <span class="cell-icon">★</span>
                                                                    <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?></span>
                                                                    <span class="cell-cat-tag">Event</span>
                                                                </td>
                                                            <?php else: ?>
                                                                <td class="cell-reguler">
                                                                    <span class="cell-icon">✓</span>
                                                                    <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?></span>
                                                                    <span class="cell-cat-tag">Reguler</span>
                                                                </td>
                                                            <?php endif; ?>
                                                        <?php endforeach; ?>

                                                        <td class="fw-bold text-primary bg-light">
                                                            <?= $jml_hadir_chunk ?> <?= $is_grouped_by_month ? 'Bln' : 'Hr' ?>
                                                        </td>
                                                        <td class="fw-bold <?= $jml_kosong_chunk > 0 ? 'text-danger bg-danger-subtle' : 'text-success bg-success-subtle' ?>">
                                                            <?= $jml_kosong_chunk ?> <?= $is_grouped_by_month ? 'Bln' : 'Hr' ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                            <tfoot>
                                                <tr style="background-color: #f1f5f9; font-weight: 700;">
                                                    <td class="matrix-tps-col">TPS Tidak Mengirim</td>
                                                    <?php foreach ($chunk_items as $t_key => $t_item):
                                                        $missing = $t_item['tps_kosong'] ?? [];
                                                    ?>
                                                        <td style="font-size: 0.62rem; line-height: 1.25; <?= !empty($missing) ? 'color:#b91c1c; background-color:#fff1f2 !important;' : 'color:#15803d; background-color:#f0fdf4 !important;' ?>">
                                                            <?php if (empty($missing)): ?>
                                                                <span>✓ Lengkap</span>
                                                            <?php elseif (count($missing) === count($monitored_tps_list)): ?>
                                                                <span>Semua Kosong</span>
                                                            <?php else: ?>
                                                                <?= htmlspecialchars(implode(', ', $missing)) ?>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endforeach; ?>
                                                    <td colspan="2" class="text-center text-muted" style="font-size: 0.65rem;">
                                                        <?= ($total_chunks > 1) ? 'Bag. ' . ($chunk_idx + 1) : 'Rekap' ?>
                                                    </td>
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div class="text-muted small mt-2" style="font-size: 0.72rem;">
                                * Angka di dalam kotak menunjukkan total bobot pengiriman dalam satuan <strong>Kilogram (Kg)</strong>.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
            <!-- END EXPORTABLE REPORT AREA -->

        <?php endif; ?>

    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const namaPeriodeFile = "<?= preg_replace('/[^A-Za-z0-9_-]/', '_', $periode_teks) ?>";

        // ==========================================
        // 1. EKSPOR KE FOTO (PNG RESOLUSI TINGGI - AMAN DI HP & DESKTOP)
        // ==========================================
        async function exportToPhoto() {
            const btn = document.getElementById('btnExportFoto');
            const sourceEl = document.getElementById('exportableReportArea');
            const origText = btn.innerHTML;

            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Proses...';

            // Buat kloning tersembunyi berlebar desktop (1120px) agar hasil foto di HP tidak terpotong
            const cloneWrapper = document.createElement('div');
            cloneWrapper.style.position = 'fixed';
            cloneWrapper.style.left = '-9999px';
            cloneWrapper.style.top = '0';
            cloneWrapper.style.width = '1120px';
            cloneWrapper.style.zIndex = '-1';
            cloneWrapper.style.background = '#ffffff';

            const clonedTarget = sourceEl.cloneNode(true);
            clonedTarget.classList.add('snapshot-mode');
            // Tampilkan logo Prambanan pada mode snapshot meskipun di HP disembunyikan
            clonedTarget.querySelectorAll('.d-none.d-md-block').forEach(el => {
                el.classList.remove('d-none');
            });

            cloneWrapper.appendChild(clonedTarget);
            document.body.appendChild(cloneWrapper);

            try {
                await new Promise(resolve => setTimeout(resolve, 200));
                const canvas = await html2canvas(clonedTarget, {
                    scale: 2,
                    useCORS: true,
                    backgroundColor: '#ffffff',
                    width: 1120,
                    windowWidth: 1180
                });

                const link = document.createElement('a');
                link.download = 'Matriks_Pengiriman_TPS3R_' + namaPeriodeFile + '.png';
                link.href = canvas.toDataURL('image/png');
                link.click();
            } catch (err) {
                alert('Gagal mengekspor ke foto: ' + err.message);
            } finally {
                document.body.removeChild(cloneWrapper);
                btn.disabled = false;
                btn.innerHTML = origText;
            }
        }

        // ==========================================
        // 2. EKSPOR KE MICROSOFT WORD (.DOC LANDSCAPE PROPORSIONAL)
        // ==========================================
        function exportToWord() {
            const tablesMatriks = document.querySelectorAll('.matrix-export-table');
            if (!tablesMatriks.length) {
                alert('Tabel matriks belum tersedia untuk diekspor.');
                return;
            }

            let allMatrixTablesHtml = '';
            tablesMatriks.forEach((tbl) => {
                const chunkTitle = tbl.getAttribute('data-chunk-title');
                if (chunkTitle) {
                    allMatrixTablesHtml += `<p style="font-weight:bold; font-size:9.5pt; margin:10px 0 4px 0; color:#0f172a;">${chunkTitle}</p>`;
                }

                const clonedTable = tbl.cloneNode(true);
                clonedTable.removeAttribute('class');
                clonedTable.setAttribute('border', '1');
                clonedTable.setAttribute('cellspacing', '0');
                clonedTable.setAttribute('cellpadding', '3');
                clonedTable.style.width = '100%';
                clonedTable.style.borderCollapse = 'collapse';
                clonedTable.style.fontFamily = 'Calibri, Arial, sans-serif';
                clonedTable.style.fontSize = '8pt';

                clonedTable.querySelectorAll('th, td').forEach(cell => {
                    cell.style.border = '1px solid #64748b';
                    cell.style.textAlign = cell.classList.contains('matrix-tps-col') ? 'left' : 'center';
                    cell.style.verticalAlign = 'middle';

                    if (cell.classList.contains('matrix-tps-col')) {
                        cell.style.width = '145px';
                    } else if (cell.classList.contains('matrix-sum-col')) {
                        cell.style.width = '48px';
                    }

                    if (cell.classList.contains('cell-reguler')) {
                        cell.style.backgroundColor = '#dcfce7';
                        cell.style.color = '#166534';
                    } else if (cell.classList.contains('cell-event')) {
                        cell.style.backgroundColor = '#fef3c7';
                        cell.style.color = '#92400e';
                    } else if (cell.classList.contains('cell-mixed')) {
                        cell.style.backgroundColor = '#dbeafe';
                        cell.style.color = '#1e40af';
                    } else if (cell.classList.contains('cell-kosong')) {
                        cell.style.backgroundColor = '#fee2e2';
                        cell.style.color = '#b91c1c';
                    }
                });

                allMatrixTablesHtml += clonedTable.outerHTML;
            });

            const wordHtml = `
                <html xmlns:o='urn:schemas-microsoft-com:office:office'
                      xmlns:w='urn:schemas-microsoft-com:office:word'
                      xmlns='http://www.w3.org/TR/REC-html40'>
                <head>
                    <meta charset='utf-8'>
                    <title>Laporan Matriks TPS3R</title>
                    <style>
                        @page Section1 {
                            size: 29.7cm 21.0cm;
                            mso-page-orientation: landscape;
                            margin: 1.0cm 1.0cm 1.0cm 1.0cm;
                        }
                        div.Section1 { page: Section1; }
                        body { font-family: Calibri, Arial, sans-serif; font-size: 10pt; color: #1e293b; }
                        h2 { margin: 0 0 4px 0; font-size: 13pt; text-transform: uppercase; }
                        h3 { margin: 14px 0 6px 0; font-size: 11pt; }
                        p.meta { margin: 0 0 10px 0; font-size: 9.5pt; color: #475569; }
                    </style>
                </head>
                <body>
                    <div class="Section1">
                        <h2>Laporan Monitoring Status & Kategori Pengiriman TPS3R</h2>
                        <p class="meta">
                            <strong>Periode:</strong> <?= htmlspecialchars($periode_teks) ?> &nbsp;|&nbsp;
                            <strong>Kategori:</strong> <?= $f_kategori ? ucfirst($f_kategori) : 'Reguler & Event' ?> &nbsp;|&nbsp;
                            <strong>Total Bobot:</strong> <?= number_format($total_berat_all, 2, ',', '.') ?> Kg &nbsp;|&nbsp;
                            <strong>Dicetak:</strong> <?= date('d/m/Y H:i') ?> WIB
                        </p>
                        <p style="font-size:8.5pt; margin-bottom:8px;">
                            <strong>Keterangan Simbol:</strong>
                            <span style="background:#dcfce7; color:#166534; padding:2px 6px;">✓ Reguler</span> &nbsp;
                            <span style="background:#fef3c7; color:#92400e; padding:2px 6px;">★ Event</span> &nbsp;
                            <span style="background:#dbeafe; color:#1e40af; padding:2px 6px;">✓+★ Reguler & Event</span> &nbsp;
                            <span style="background:#fee2e2; color:#b91c1c; padding:2px 6px;">✕ Tidak Mengirim</span>
                            &nbsp;(Angka pada kotak menunjukkan bobot dalam Kg)
                        </p>

                        <h3>Matriks Status & Kategori Pengiriman TPS3R</h3>
                        ${allMatrixTablesHtml}
                    </div>
                </body>
                </html>
            `;

            const blob = new Blob(['\ufeff', wordHtml], {
                type: 'application/msword'
            });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'Laporan_Matriks_TPS3R_' + namaPeriodeFile + '.doc';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            URL.revokeObjectURL(url);
        }
    </script>
</body>

</html>