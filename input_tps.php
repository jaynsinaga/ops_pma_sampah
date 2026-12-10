<?php
// WAJIB ADA DI BARIS PALING ATAS SEBELUM KODE APAPUN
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

$pesan_sukses       = $_SESSION['flash_sukses'] ?? '';
$pesan_error        = $_SESSION['flash_error'] ?? '';
$show_popup_sukses  = $_SESSION['flash_popup_submit'] ?? false;
unset($_SESSION['flash_sukses'], $_SESSION['flash_error'], $_SESSION['flash_popup_submit']);

// ==========================================
// 2. FUNGSI KOMPRESI GAMBAR & HELPER API
// ==========================================
function kompresDanSimpanGambar($source_path, $target_path, $max_dim = 1280, $quality = 70)
{
    list($width, $height, $type) = getimagesize($source_path);

    switch ($type) {
        case IMAGETYPE_JPEG:
            $image = imagecreatefromjpeg($source_path);
            break;
        case IMAGETYPE_PNG:
            $image = imagecreatefrompng($source_path);
            break;
        case IMAGETYPE_WEBP:
            $image = imagecreatefromwebp($source_path);
            break;
        default:
            return false;
    }

    if ($width > $max_dim || $height > $max_dim) {
        if ($width >= $height) {
            $new_width = $max_dim;
            $new_height = floor(($height / $width) * $max_dim);
        } else {
            $new_height = $max_dim;
            $new_width = floor(($width / $height) * $max_dim);
        }
    } else {
        $new_width = $width;
        $new_height = $height;
    }

    $canvas = imagecreatetruecolor($new_width, $new_height);

    if ($type === IMAGETYPE_PNG) {
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
        imagefilledrectangle($canvas, 0, 0, $new_width, $new_height, $transparent);
    }

    imagecopyresampled($canvas, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
    $status = imagejpeg($canvas, $target_path, $quality);

    imagedestroy($image);
    imagedestroy($canvas);

    return $status;
}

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
// 3. LOGOUT MANUAL
// ==========================================
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ==========================================
// 4. PROSES LOGIN (DENGAN SUPPORT HASH & PLAINTEXT)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $username = trim($_POST['username']);
    $pass     = $_POST['password'];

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
                $_SESSION['user_id_tps']  = $user['id_user'];
                $_SESSION['role_tps']     = $user['role'];
                $_SESSION['id_tps']       = $user['id_tps'];
                $_SESSION['nama_tps']     = $user['nama_tps'] ?? 'Instansi/Pusat';
                $_SESSION['nama_petugas'] = $user['nama_petugas'];

                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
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

// ==========================================
// 5. PROSES INPUT, EDIT & HAPUS SAMPAH
// ==========================================
$is_logged_in = isset($_SESSION['user_id_tps']);
$user_role    = $_SESSION['role_tps'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!$is_logged_in) {
        $_SESSION['flash_error'] = "Sesi Anda telah habis atau akses ditolak. Silakan login kembali.";
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    if (in_array($user_role, ['petugas input', 'petugas_lapangan']) && !empty($_SESSION['id_tps'])) {
        $user_id = $_SESSION['user_id_tps'];
        $id_tps  = $_SESSION['id_tps'];

        // --- SUBMIT BARU ---
        if ($_POST['action'] === 'submit_sampah') {
            $asal_sampah   = isset($_POST['asal_sampah']) && in_array($_POST['asal_sampah'], ['reguler', 'event']) ? $_POST['asal_sampah'] : 'reguler';
            $jumlah_armada = ($asal_sampah === 'event') ? max(1, intval($_POST['jumlah_armada'] ?? 1)) : 1;
            $organik       = floatval($_POST['berat_organik'] ?? 0);
            $anorganik     = floatval($_POST['berat_anorganik'] ?? 0);
            $residu        = floatval($_POST['berat_residu'] ?? 0);
            $lainnya       = floatval($_POST['berat_lainnya'] ?? 0);
            $created_at    = date('Y-m-d H:i:s');
            $masukan       = trim($_POST['masukan'] ?? '');

            $nama_foto = '';
            $dir_upload = "uploads_tps/";
            if (!is_dir($dir_upload)) mkdir($dir_upload, 0777, true);

            if (!empty($_POST['bukti_foto_resized'])) {
                $base64_data = $_POST['bukti_foto_resized'];
                if (preg_match('/^data:image\/(\w+);base64,/', $base64_data, $type)) {
                    $base64_data = substr($base64_data, strpos($base64_data, ',') + 1);
                    $base64_data = base64_decode($base64_data);
                    if ($base64_data !== false) {
                        $nama_foto = time() . "_tps_" . $id_tps . "_usr_" . $user_id . ".jpg";
                        file_put_contents($dir_upload . $nama_foto, $base64_data);
                    }
                }
            } else {
                $file_upload = null;
                if (isset($_FILES['bukti_foto_file']) && $_FILES['bukti_foto_file']['error'] === UPLOAD_ERR_OK) {
                    $file_upload = $_FILES['bukti_foto_file'];
                } elseif (isset($_FILES['bukti_foto_cam']) && $_FILES['bukti_foto_cam']['error'] === UPLOAD_ERR_OK) {
                    $file_upload = $_FILES['bukti_foto_cam'];
                }

                if ($file_upload) {
                    $nama_foto = time() . "_tps_" . $id_tps . "_usr_" . $user_id . ".jpg";
                    $target_path = $dir_upload . $nama_foto;
                    kompresDanSimpanGambar($file_upload['tmp_name'], $target_path, 1280, 70);
                }
            }

            try {
                $stmt_insert = $pdo->prepare("INSERT INTO pma_sampah (id_tps, user_id, asal_sampah, jumlah_armada, berat_organik, berat_anorganik, berat_residu, berat_lainnya, created_at, bukti_foto, masukan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt_insert->execute([$id_tps, $user_id, $asal_sampah, $jumlah_armada, $organik, $anorganik, $residu, $lainnya, $created_at, $nama_foto, $masukan]);

                $_SESSION['flash_sukses']       = "Data pengiriman sampah berhasil dikirim dan tersimpan!";
                $_SESSION['flash_popup_submit'] = true;
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } catch (PDOException $e) {
                $pesan_error = "Gagal menyimpan data: " . $e->getMessage();
            }

            // --- EDIT DATA & GANTI FOTO ---
        } elseif ($_POST['action'] === 'edit_sampah') {
            $id_sampah     = intval($_POST['id_sampah']);
            $asal_sampah   = isset($_POST['asal_sampah']) && in_array($_POST['asal_sampah'], ['reguler', 'event']) ? $_POST['asal_sampah'] : 'reguler';
            $jumlah_armada = ($asal_sampah === 'event') ? max(1, intval($_POST['jumlah_armada'] ?? 1)) : 1;
            $organik       = floatval($_POST['berat_organik'] ?? 0);
            $anorganik     = floatval($_POST['berat_anorganik'] ?? 0);
            $residu        = floatval($_POST['berat_residu'] ?? 0);
            $lainnya       = floatval($_POST['berat_lainnya'] ?? 0);
            $created_at    = $_POST['created_at'];
            $masukan       = trim($_POST['masukan'] ?? '');

            $nama_foto_baru = null;
            $dir_upload = "uploads_tps/";

            if (!empty($_POST['bukti_foto_edit_resized'])) {
                $base64_data = $_POST['bukti_foto_edit_resized'];
                if (preg_match('/^data:image\/(\w+);base64,/', $base64_data, $type)) {
                    $base64_data = substr($base64_data, strpos($base64_data, ',') + 1);
                    $base64_data = base64_decode($base64_data);
                    if ($base64_data !== false) {
                        $nama_foto_baru = time() . "_edit_tps_" . $id_tps . "_usr_" . $user_id . ".jpg";
                        file_put_contents($dir_upload . $nama_foto_baru, $base64_data);

                        $stmt_old = $pdo->prepare("SELECT bukti_foto FROM pma_sampah WHERE id=? AND id_tps=?");
                        $stmt_old->execute([$id_sampah, $id_tps]);
                        $old_foto = $stmt_old->fetchColumn();

                        if ($old_foto && file_exists($dir_upload . $old_foto)) {
                            unlink($dir_upload . $old_foto);
                        }
                    }
                }
            }

            try {
                if ($nama_foto_baru) {
                    $stmt_edit = $pdo->prepare("UPDATE pma_sampah SET asal_sampah=?, jumlah_armada=?, berat_organik=?, berat_anorganik=?, berat_residu=?, berat_lainnya=?, masukan=?, created_at=?, bukti_foto=? WHERE id=? AND id_tps=?");
                    $stmt_edit->execute([$asal_sampah, $jumlah_armada, $organik, $anorganik, $residu, $lainnya, $masukan, $created_at, $nama_foto_baru, $id_sampah, $id_tps]);
                } else {
                    $stmt_edit = $pdo->prepare("UPDATE pma_sampah SET asal_sampah=?, jumlah_armada=?, berat_organik=?, berat_anorganik=?, berat_residu=?, berat_lainnya=?, masukan=?, created_at=? WHERE id=? AND id_tps=?");
                    $stmt_edit->execute([$asal_sampah, $jumlah_armada, $organik, $anorganik, $residu, $lainnya, $masukan, $created_at, $id_sampah, $id_tps]);
                }

                $_SESSION['flash_sukses'] = "Data pengiriman sampah berhasil diperbarui!";
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } catch (PDOException $e) {
                $pesan_error = "Gagal mengedit data: " . $e->getMessage();
            }

            // --- HAPUS LOG SELURUH DATA & FOTO ---
        } elseif ($_POST['action'] === 'hapus_sampah') {
            $id_sampah = intval($_POST['id_sampah']);

            try {
                $stmt_old = $pdo->prepare("SELECT bukti_foto FROM pma_sampah WHERE id=? AND id_tps=?");
                $stmt_old->execute([$id_sampah, $id_tps]);
                $old_foto = $stmt_old->fetchColumn();

                $stmt_del = $pdo->prepare("DELETE FROM pma_sampah WHERE id=? AND id_tps=?");
                $stmt_del->execute([$id_sampah, $id_tps]);

                if ($stmt_del->rowCount() > 0 && $old_foto && file_exists("uploads_tps/" . $old_foto)) {
                    unlink("uploads_tps/" . $old_foto);
                }

                $_SESSION['flash_sukses'] = "Data dan foto pengiriman berhasil dihapus sepenuhnya!";
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } catch (PDOException $e) {
                $pesan_error = "Gagal menghapus data: " . $e->getMessage();
            }
        }
    }
}

// ==========================================
// 6. PERSIAPAN DATA DASHBOARD & FILTER
// ==========================================
if ($is_logged_in) {
    $role_upper      = strtoupper(trim($user_role));
    $is_monitor_role = in_array($role_upper, ['DLH', 'TWC']);

    $reminder_text = '';
    if (!$is_monitor_role) {
        try {
            $stmt_rem = $pdo->query("SELECT key_value FROM pma_settings WHERE key_name = 'reminder_text'");
            $reminder_text = $stmt_rem->fetchColumn();
        } catch (PDOException $e) {
            $reminder_text = '';
        }
    }

    $f_mulai    = $_GET['tgl_mulai'] ?? '';
    $f_akhir    = $_GET['tgl_akhir'] ?? '';
    $f_bulan    = isset($_GET['bulan']) ? $_GET['bulan'] : date('n');
    $f_tahun    = isset($_GET['tahun']) ? $_GET['tahun'] : date('Y');
    $f_tps      = $_GET['filter_tps'] ?? '';
    $f_petugas  = $_GET['filter_petugas'] ?? '';
    $f_kategori = $_GET['filter_kategori'] ?? '';

    $data_master_tps   = [];
    $data_user_petugas = [];
    $data_sampah       = [];
    $api_response      = null;

    // ========================================================
    // SUMBER DATA 100% DARI API UNTUK ROLE DLH & TWC
    // ========================================================
    if ($is_monitor_role) {
        // Ambil tarif asli dari database pma_master_tps
        $tarif_master_map = [];
        try {
            $stmt_tarif = $pdo->query("SELECT id_tps, tarif_reguler, tarif_event FROM pma_master_tps");
            while ($tr = $stmt_tarif->fetch(PDO::FETCH_ASSOC)) {
                $tarif_master_map[intval($tr['id_tps'])] = [
                    'tarif_reguler' => floatval($tr['tarif_reguler']),
                    'tarif_event'   => floatval($tr['tarif_event']),
                ];
            }
        } catch (PDOException $e) {
            // Fallback ke nilai default jika tabel tidak dapat diakses
        }

        $api_response = fetchMonitoringApi($API_ENDPOINT_URL, $API_SECRET_KEY, [
            'tgl_mulai' => $f_mulai,
            'tgl_akhir' => $f_akhir,
            'bulan'     => $f_bulan,
            'tahun'     => $f_tahun,
        ]);

        if (($api_response['status'] ?? '') === 'success') {
            $raw_api_rows   = $api_response['data'] ?? [];
            $tps_unique     = [];
            $petugas_unique = [];

            foreach ($raw_api_rows as $item) {
                $id_tps_item   = intval($item['id_tps']);
                $nama_tps_item = $item['nama_tps'] ?? ('TPS #' . $id_tps_item);

                if (!isset($tps_unique[$id_tps_item])) {
                    $tps_unique[$id_tps_item] = [
                        'id_tps'   => $id_tps_item,
                        'nama_tps' => $nama_tps_item
                    ];
                }

                $nama_ptg = trim($item['petugas_input'] ?? '');
                if ($nama_ptg !== '' && $nama_ptg !== '-' && !isset($petugas_unique[$nama_ptg])) {
                    $petugas_unique[$nama_ptg] = [
                        'id_user'      => $nama_ptg,
                        'nama_petugas' => $nama_ptg,
                        'username'     => $item['role_petugas'] ?? 'petugas'
                    ];
                }

                // Filter tambahan sisi client (TPS, Petugas, Kategori)
                if (!empty($f_tps) && $id_tps_item !== intval($f_tps)) {
                    continue;
                }
                if (!empty($f_petugas) && $nama_ptg !== $f_petugas) {
                    continue;
                }
                if (!empty($f_kategori) && ($item['kategori'] ?? '') !== $f_kategori) {
                    continue;
                }

                $berat_obj    = $item['berat_kg'] ?? [];
                $foto_url     = $item['url_bukti_foto'] ?? '';
                $tarif_reg_db = $tarif_master_map[$id_tps_item]['tarif_reguler'] ?? 400000;
                $tarif_evt_db = $tarif_master_map[$id_tps_item]['tarif_event'] ?? 500000;

                $data_sampah[] = [
                    'id'              => intval($item['id']),
                    'id_tps'          => $id_tps_item,
                    'nama_tps'        => $nama_tps_item,
                    'tarif_reguler'   => $tarif_reg_db,
                    'tarif_event'     => $tarif_evt_db,
                    'nama_petugas'    => $nama_ptg ?: '-',
                    'asal_sampah'     => $item['kategori'] ?? 'reguler',
                    'jumlah_armada'   => max(1, intval($item['jumlah_armada'] ?? 1)),
                    'berat_organik'   => floatval($berat_obj['organik'] ?? 0),
                    'berat_anorganik' => floatval($berat_obj['anorganik'] ?? 0),
                    'berat_residu'    => floatval($berat_obj['residu'] ?? 0),
                    'berat_lainnya'   => floatval($berat_obj['lainnya'] ?? 0),
                    'biaya_rupiah'    => $item['biaya_rupiah'] ?? 0,
                    'created_at'      => $item['tanggal_waktu'],
                    'masukan'         => $item['catatan'] ?? '',
                    'bukti_foto'      => !empty($foto_url) ? basename(parse_url($foto_url, PHP_URL_PATH)) : '',
                    'url_bukti_foto'  => $foto_url,
                ];
            }

            $data_master_tps   = array_values($tps_unique);
            $data_user_petugas = array_values($petugas_unique);
        } else {
            $pesan_error = "Gagal memuat data dari API (" . htmlspecialchars($API_ENDPOINT_URL) . "): " . ($api_response['message'] ?? 'Unknown error');
        }
    } else {
        // Query database lokal HANYA untuk role petugas input / TPS3R
        $sql_sampah = "SELECT s.*, t.nama_tps, t.tarif_reguler, t.tarif_event, u.nama_petugas, u.username AS username_petugas
                       FROM pma_sampah s 
                       JOIN pma_master_tps t ON s.id_tps = t.id_tps 
                       LEFT JOIN pma_users_tps u ON s.user_id = u.id_user
                       WHERE s.id_tps = ?";
        $params = [$_SESSION['id_tps']];

        if (!empty($f_mulai)) {
            $sql_sampah .= " AND DATE(s.created_at) >= ?";
            $params[] = $f_mulai;
        }
        if (!empty($f_akhir)) {
            $sql_sampah .= " AND DATE(s.created_at) <= ?";
            $params[] = $f_akhir;
        }
        if (!empty($f_bulan)) {
            $sql_sampah .= " AND MONTH(s.created_at) = ?";
            $params[] = $f_bulan;
        }
        if (!empty($f_tahun)) {
            $sql_sampah .= " AND YEAR(s.created_at) = ?";
            $params[] = $f_tahun;
        }
        if (!empty($f_kategori)) {
            $sql_sampah .= " AND s.asal_sampah = ?";
            $params[] = $f_kategori;
        }

        $sql_sampah .= " ORDER BY s.created_at DESC";
        $stmt_sampah = $pdo->prepare($sql_sampah);
        $stmt_sampah->execute($params);
        $data_sampah = $stmt_sampah->fetchAll(PDO::FETCH_ASSOC);

        foreach ($data_sampah as &$row_local) {
            $row_local['url_bukti_foto'] = !empty($row_local['bukti_foto']) ? 'uploads_tps/' . $row_local['bukti_foto'] : '';
        }
        unset($row_local);
    }

    // ================= EXPORT PDF =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_pdf' && in_array($role_upper, ['TPS3R', 'TWC'])) {
        $jenis = $_GET['jenis'] ?? 'reguler';

        $filtered_data = array_filter($data_sampah, function ($item) use ($jenis) {
            return $item['asal_sampah'] === $jenis;
        });

        $data_sampah_invoice = [];
        $reguler_billed_pdf = [];
        foreach ($filtered_data as $row) {
            $tarif_reg = floatval($row['tarif_reguler'] ?? 400000);
            $tarif_evt = floatval($row['tarif_event'] ?? 500000);
            $armada    = max(1, intval($row['jumlah_armada'] ?? 1));

            if ($jenis === 'reguler') {
                $ym_key = $row['id_tps'] . '_' . date('Y-m', strtotime($row['created_at']));
                if (!isset($reguler_billed_pdf[$ym_key])) {
                    $row['total_biaya'] = $tarif_reg;
                    $reguler_billed_pdf[$ym_key] = true;
                } else {
                    $row['total_biaya'] = 0;
                }
            } else {
                $row['total_biaya'] = is_numeric($row['biaya_rupiah'] ?? null)
                    ? floatval($row['biaya_rupiah'])
                    : ($tarif_evt * $armada);
            }
            $data_sampah_invoice[] = $row;
        }

        include 'template_invoice_tps.php';
        exit;
    }

    // ================= EXPORT KWITANSI =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_kwitansi' && in_array($role_upper, ['TPS3R', 'TWC'])) {
        $jenis = $_GET['jenis'] ?? 'reguler';

        $filtered_data = array_filter($data_sampah, function ($item) use ($jenis) {
            return $item['asal_sampah'] === $jenis;
        });

        $data_sampah_kwitansi = [];
        $reguler_billed_kwitansi = [];
        foreach ($filtered_data as $row) {
            $tarif_reg = floatval($row['tarif_reguler'] ?? 400000);
            $tarif_evt = floatval($row['tarif_event'] ?? 500000);
            $armada    = max(1, intval($row['jumlah_armada'] ?? 1));

            if ($jenis === 'reguler') {
                $ym_key = $row['id_tps'] . '_' . date('Y-m', strtotime($row['created_at']));
                if (!isset($reguler_billed_kwitansi[$ym_key])) {
                    $row['total_biaya'] = $tarif_reg;
                    $reguler_billed_kwitansi[$ym_key] = true;
                } else {
                    $row['total_biaya'] = 0;
                }
            } else {
                $row['total_biaya'] = is_numeric($row['biaya_rupiah'] ?? null)
                    ? floatval($row['biaya_rupiah'])
                    : ($tarif_evt * $armada);
            }
            $data_sampah_kwitansi[] = $row;
        }

        include 'template_kwitansi_tps.php';
        exit;
    }

    // ================= EXPORT EXCEL =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_excel' && in_array($role_upper, ['TPS3R', 'DLH', 'TWC'])) {
        header("Content-Type: application/vnd-ms-excel");
        header("Content-Disposition: attachment; filename=Laporan_Pengiriman_TPS_" . date('Ymd_His') . ".xls");
        header("Pragma: no-cache");
        header("Expires: 0");

        echo "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>";
        echo "<head><meta http-equiv='Content-Type' content='text/html; charset=utf-8'>
              <style>
                .title { font-size: 14pt; font-weight: bold; text-align: center; font-family: Calibri; }
                .th-hdr { background-color: #1F4E79; color: #FFF; font-weight: bold; text-align: center; border: 0.5pt solid #000; }
                .td-c { border: 0.5pt solid #000; text-align: center; font-family: Calibri; }
                .td-l { border: 0.5pt solid #000; text-align: left; font-family: Calibri; }
                .td-r { border: 0.5pt solid #000; text-align: right; font-family: Calibri; }
                .tf-tot { background-color: #D9E1F2; font-weight: bold; border: 0.5pt solid #000; }
              </style></head><body>";
        echo "<table>";
        echo "<tr><td colspan='11' class='title'>LAPORAN REKAPITULASI PENGIRIMAN SAMPAH</td></tr>";
        echo "<tr><td colspan='11' style='text-align:center;'>Tgl Cetak: " . date('d/m/Y H:i') . " WIB</td></tr><tr></tr>";
        echo "<thead><tr>
                <th class='th-hdr'>No</th><th class='th-hdr'>Tanggal & Waktu</th><th class='th-hdr'>Nama TPS</th>
                <th class='th-hdr'>Petugas Input</th><th class='th-hdr'>Kategori</th><th class='th-hdr'>Armada</th><th class='th-hdr'>Organik (Kg)</th>
                <th class='th-hdr'>Anorganik (Kg)</th><th class='th-hdr'>Residu (Kg)</th><th class='th-hdr'>Lainnya (Kg)</th>
                <th class='th-hdr'>Total Berat (Kg)</th>
              </tr></thead><tbody>";

        $no = 1;
        $tot_b = 0;
        foreach ($data_sampah as $r) {
            $t_kg = $r['berat_organik'] + $r['berat_anorganik'] + $r['berat_residu'] + $r['berat_lainnya'];
            $tot_b += $t_kg;
            echo "<tr>
                    <td class='td-c'>" . $no++ . "</td>
                    <td class='td-c'>" . date('d/m/Y H:i', strtotime($r['created_at'])) . "</td>
                    <td class='td-l'>" . htmlspecialchars($r['nama_tps']) . "</td>
                    <td class='td-l'>" . htmlspecialchars($r['nama_petugas']) . "</td>
                    <td class='td-c'>" . ucfirst($r['asal_sampah']) . "</td>
                    <td class='td-c'>" . intval($r['jumlah_armada'] ?? 1) . "</td>
                    <td class='td-r'>" . number_format($r['berat_organik'], 2, ',', '.') . "</td>
                    <td class='td-r'>" . number_format($r['berat_anorganik'], 2, ',', '.') . "</td>
                    <td class='td-r'>" . number_format($r['berat_residu'], 2, ',', '.') . "</td>
                    <td class='td-r'>" . number_format($r['berat_lainnya'], 2, ',', '.') . "</td>
                    <td class='td-r'>" . number_format($t_kg, 2, ',', '.') . "</td>
                  </tr>";
        }
        echo "</tbody><tfoot><tr>
                <td colspan='10' class='tf-tot' style='text-align:right;'>TOTAL KESELURUHAN:</td>
                <td class='tf-tot' style='text-align:right;'>" . number_format($tot_b, 2, ',', '.') . " Kg</td>
              </tr></tfoot></table></body></html>";
        exit;
    }

    // ========================================================
    // KALKULASI KPI & GRAFIK (MENGGUNAKAN DATA API UNTUK DLH & TWC)
    // ========================================================
    $has_sub_filter = !empty($f_tps) || !empty($f_petugas) || !empty($f_kategori);

    if ($is_monitor_role && ($api_response['status'] ?? '') === 'success' && !$has_sub_filter) {
        $ringkasan            = $api_response['ringkasan'] ?? [];
        $tot_org              = floatval($ringkasan['total_organik_kg'] ?? 0);
        $tot_anorg            = floatval($ringkasan['total_anorganik_kg'] ?? 0);
        $tot_residu           = floatval($ringkasan['total_residu_kg'] ?? 0);
        $tot_lainnya          = floatval($ringkasan['total_lainnya_kg'] ?? 0);
        $tot_keseluruhan      = floatval($ringkasan['total_berat_kg'] ?? 0);

        $dlh_biaya_reguler    = floatval($ringkasan['total_biaya_reguler'] ?? 0);
        $dlh_biaya_event      = floatval($ringkasan['total_biaya_event'] ?? 0);
        $dlh_total_biaya      = floatval($ringkasan['total_biaya_semua'] ?? 0);
        $dlh_total_pengiriman = intval($ringkasan['total_transaksi'] ?? count($data_sampah));
    } else {
        $tot_org              = array_sum(array_column($data_sampah, 'berat_organik'));
        $tot_anorg            = array_sum(array_column($data_sampah, 'berat_anorganik'));
        $tot_residu           = array_sum(array_column($data_sampah, 'berat_residu'));
        $tot_lainnya          = array_sum(array_column($data_sampah, 'berat_lainnya'));
        $tot_keseluruhan      = $tot_org + $tot_anorg + $tot_residu + $tot_lainnya;

        $dlh_biaya_reguler    = 0;
        $dlh_biaya_event      = 0;
        $dlh_total_biaya      = 0;
        $dlh_total_pengiriman = count($data_sampah);
    }

    $dlh_armada_reguler   = 0;
    $dlh_armada_event     = 0;
    $dlh_total_armada     = 0;
    $reguler_billed_keys  = [];

    $tren_map             = [];
    $jumlah_hari_kosong   = 0;

    $mode_tren_api        = $api_response['mode_tren'] ?? ((!empty($f_tahun) && empty($f_bulan) && empty($f_mulai) && empty($f_akhir)) ? 'bulanan' : 'harian');
    $is_grouped_by_month  = ($mode_tren_api === 'bulanan');

    // Daftar TPS target yang dipantau (sesuai filter TPS jika dipilih, atau seluruh TPS dari API)
    $monitored_tps_list = [];
    if ($is_monitor_role && !empty($data_master_tps)) {
        foreach ($data_master_tps as $m_tps) {
            if (!empty($f_tps) && intval($m_tps['id_tps']) !== intval($f_tps)) continue;
            $monitored_tps_list[intval($m_tps['id_tps'])] = $m_tps['nama_tps'];
        }
    }

    // Ambil kerangka kalender / tren langsung dari response API (agar hari dengan total 0 muncul sebagai hari kosong)
    if ($is_monitor_role && ($api_response['status'] ?? '') === 'success') {
        if ($mode_tren_api === 'bulanan') {
            foreach (($api_response['tren_pengiriman_bulanan'] ?? []) as $tb) {
                $p_key     = $tb['periode'];
                $berat_val = !$has_sub_filter ? floatval($tb['total'] ?? 0) : 0;
                $tren_map[$p_key] = [
                    'key'            => $p_key,
                    'label'          => $tb['label'] . ' ' . $tb['tahun'],
                    'ritase'         => 0,
                    'ritase_reguler' => 0,
                    'ritase_event'   => 0,
                    'berat'          => $berat_val,
                    'berat_reguler'  => 0,
                    'berat_event'    => 0,
                    'is_kosong'      => ($berat_val <= 0),
                    'tps_aktif'      => [],
                    'tps_kosong'     => []
                ];
            }
        } else {
            foreach (($api_response['tren_pengiriman_harian'] ?? []) as $th) {
                $d_key     = $th['tanggal'];
                $berat_val = !$has_sub_filter ? floatval($th['total'] ?? 0) : 0;
                $tren_map[$d_key] = [
                    'key'            => $d_key,
                    'label'          => date('d M', strtotime($d_key)),
                    'ritase'         => 0,
                    'ritase_reguler' => 0,
                    'ritase_event'   => 0,
                    'berat'          => $berat_val,
                    'berat_reguler'  => 0,
                    'berat_event'    => 0,
                    'is_kosong'      => ($berat_val <= 0),
                    'tps_aktif'      => [],
                    'tps_kosong'     => []
                ];
            }
        }
    }

    // Matriks harian/periode per TPS: [id_tps][tanggal_atau_periode] => rincian jenis sampah & kategori
    $tps_daily_matrix = [];
    foreach ($monitored_tps_list as $m_id => $m_name) {
        $tps_daily_matrix[$m_id] = [];
        foreach ($tren_map as $t_key => $t_item) {
            $tps_daily_matrix[$m_id][$t_key] = [
                'organik'        => 0,
                'anorganik'      => 0,
                'residu'         => 0,
                'lainnya'        => 0,
                'total'          => 0,
                'reguler_kg'     => 0,
                'event_kg'       => 0,
                'reguler_ritase' => 0,
                'event_ritase'   => 0,
            ];
        }
    }

    // Urutkan data kronologis (ASC) untuk agregasi ritase, armada, biaya, tren, matriks, dan comparison harian per TPS3R
    $data_sampah_asc = array_reverse($data_sampah);

    foreach ($data_sampah_asc as $row) {
        $org_kg     = floatval($row['berat_organik']);
        $anorg_kg   = floatval($row['berat_anorganik']);
        $residu_kg  = floatval($row['berat_residu']);
        $lainnya_kg = floatval($row['berat_lainnya']);
        $t_kg       = $org_kg + $anorg_kg + $residu_kg + $lainnya_kg;

        $armada     = max(1, intval($row['jumlah_armada'] ?? 1));
        $tarif_reg  = floatval($row['tarif_reguler'] ?? 400000);
        $tarif_evt  = floatval($row['tarif_event'] ?? 500000);
        $id_tps_row = intval($row['id_tps']);
        $is_event   = ($row['asal_sampah'] === 'event');

        $dlh_total_armada += $armada;

        // 1. Kalkulasi Armada & Biaya jika sub-filter aktif
        if (!$is_event) {
            $dlh_armada_reguler += $armada;
            if ($has_sub_filter) {
                $ym_key = $id_tps_row . '_' . date('Y-m', strtotime($row['created_at']));
                if (!isset($reguler_billed_keys[$ym_key])) {
                    $dlh_biaya_reguler += $tarif_reg;
                    $reguler_billed_keys[$ym_key] = true;
                }
            }
        } else {
            $dlh_armada_event += $armada;
            if ($has_sub_filter) {
                $biaya_row = is_numeric($row['biaya_rupiah'] ?? null)
                    ? floatval($row['biaya_rupiah'])
                    : ($tarif_evt * $armada);
                $dlh_biaya_event += $biaya_row;
            }
        }

        // 2. Aggregasi Data Tren Pengiriman (Terpisah Reguler vs Event) & Catat TPS yang Aktif
        if ($is_grouped_by_month) {
            $t_key   = date('Y-m', strtotime($row['created_at']));
            $t_label = date('M Y', strtotime($row['created_at']));
        } else {
            $t_key   = date('Y-m-d', strtotime($row['created_at']));
            $t_label = date('d M', strtotime($row['created_at']));
        }

        if (!isset($tren_map[$t_key])) {
            $tren_map[$t_key] = [
                'key'            => $t_key,
                'label'          => $t_label,
                'ritase'         => 0,
                'ritase_reguler' => 0,
                'ritase_event'   => 0,
                'berat'          => 0,
                'berat_reguler'  => 0,
                'berat_event'    => 0,
                'is_kosong'      => false,
                'tps_aktif'      => [],
                'tps_kosong'     => []
            ];
        }

        $tren_map[$t_key]['ritase'] += 1;
        if ($is_event) {
            $tren_map[$t_key]['ritase_event'] += 1;
            $tren_map[$t_key]['berat_event']  += $t_kg;
        } else {
            $tren_map[$t_key]['ritase_reguler'] += 1;
            $tren_map[$t_key]['berat_reguler']  += $t_kg;
        }

        if ($has_sub_filter) {
            $tren_map[$t_key]['berat'] += $t_kg;
        }
        $tren_map[$t_key]['is_kosong'] = false;
        $tren_map[$t_key]['tps_aktif'][$id_tps_row] = $row['nama_tps'];

        // 3. Isi Matriks Harian/Periode per TPS untuk Matriks Status & Comparison Chart
        if (!isset($monitored_tps_list[$id_tps_row])) {
            $monitored_tps_list[$id_tps_row] = $row['nama_tps'];
        }
        if (!isset($tps_daily_matrix[$id_tps_row])) {
            $tps_daily_matrix[$id_tps_row] = [];
        }
        if (!isset($tps_daily_matrix[$id_tps_row][$t_key])) {
            $tps_daily_matrix[$id_tps_row][$t_key] = [
                'organik'        => 0,
                'anorganik'      => 0,
                'residu'         => 0,
                'lainnya'        => 0,
                'total'          => 0,
                'reguler_kg'     => 0,
                'event_kg'       => 0,
                'reguler_ritase' => 0,
                'event_ritase'   => 0,
            ];
        }
        $tps_daily_matrix[$id_tps_row][$t_key]['organik']   += $org_kg;
        $tps_daily_matrix[$id_tps_row][$t_key]['anorganik'] += $anorg_kg;
        $tps_daily_matrix[$id_tps_row][$t_key]['residu']    += $residu_kg;
        $tps_daily_matrix[$id_tps_row][$t_key]['lainnya']   += $lainnya_kg;
        $tps_daily_matrix[$id_tps_row][$t_key]['total']     += $t_kg;

        if ($is_event) {
            $tps_daily_matrix[$id_tps_row][$t_key]['event_kg']     += $t_kg;
            $tps_daily_matrix[$id_tps_row][$t_key]['event_ritase'] += 1;
        } else {
            $tps_daily_matrix[$id_tps_row][$t_key]['reguler_kg']     += $t_kg;
            $tps_daily_matrix[$id_tps_row][$t_key]['reguler_ritase'] += 1;
        }
    }

    if ($has_sub_filter) {
        $dlh_total_biaya = $dlh_biaya_reguler + $dlh_biaya_event;
    }

    ksort($tren_map);

    // Hitung TPS mana saja yang tidak mengirim pada setiap tanggal/bulan
    $tps_missing_summary = [];
    foreach ($monitored_tps_list as $m_id => $m_name) {
        $tps_missing_summary[$m_id] = [
            'nama_tps'       => $m_name,
            'tanggal_kosong' => []
        ];
    }

    foreach ($tren_map as $t_key => &$t_item) {
        if (!empty($t_item['is_kosong'])) {
            $jumlah_hari_kosong++;
        }

        $missing_names = [];
        foreach ($monitored_tps_list as $m_id => $m_name) {
            if (!isset($t_item['tps_aktif'][$m_id])) {
                $missing_names[] = $m_name;
                $tps_missing_summary[$m_id]['tanggal_kosong'][] = $t_item['label'];
            }
            if (!isset($tps_daily_matrix[$m_id][$t_key])) {
                $tps_daily_matrix[$m_id][$t_key] = [
                    'organik'        => 0,
                    'anorganik'      => 0,
                    'residu'         => 0,
                    'lainnya'        => 0,
                    'total'          => 0,
                    'reguler_kg'     => 0,
                    'event_kg'       => 0,
                    'reguler_ritase' => 0,
                    'event_ritase'   => 0,
                ];
            }
        }
        $t_item['tps_kosong'] = $missing_names;
    }
    unset($t_item);

    // Siapkan Array JSON untuk Chart.js Tren Pengiriman
    $chart_tren_labels         = array_column($tren_map, 'label');
    $chart_tren_ritase         = array_column($tren_map, 'ritase');
    $chart_tren_ritase_reguler = array_column($tren_map, 'ritase_reguler');
    $chart_tren_ritase_event   = array_column($tren_map, 'ritase_event');
    $chart_tren_berat          = array_column($tren_map, 'berat');
    $chart_tren_berat_reguler  = array_column($tren_map, 'berat_reguler');
    $chart_tren_berat_event    = array_column($tren_map, 'berat_event');
    $chart_tren_is_kosong      = array_column($tren_map, 'is_kosong');
    $chart_tren_tps_kosong     = array_column($tren_map, 'tps_kosong');

    // Siapkan Dataset Comparison Chart Per Hari/Periode (Membandingkan Tiap TPS dari Hari ke Hari)
    $all_period_keys = array_keys($tren_map);
    $comparison_tps_series = [];
    foreach ($monitored_tps_list as $m_id => $m_name) {
        $series_organik    = [];
        $series_anorganik  = [];
        $series_residu     = [];
        $series_lainnya    = [];
        $series_total      = [];
        $series_reguler_kg = [];
        $series_event_kg   = [];

        foreach ($all_period_keys as $p_key) {
            $cell = $tps_daily_matrix[$m_id][$p_key] ?? [
                'organik' => 0,
                'anorganik' => 0,
                'residu' => 0,
                'lainnya' => 0,
                'total' => 0,
                'reguler_kg' => 0,
                'event_kg' => 0
            ];
            $series_organik[]    = round($cell['organik'], 2);
            $series_anorganik[]  = round($cell['anorganik'], 2);
            $series_residu[]     = round($cell['residu'], 2);
            $series_lainnya[]    = round($cell['lainnya'], 2);
            $series_total[]      = round($cell['total'], 2);
            $series_reguler_kg[] = round($cell['reguler_kg'], 2);
            $series_event_kg[]   = round($cell['event_kg'], 2);
        }

        $comparison_tps_series[] = [
            'id_tps'     => $m_id,
            'nama_tps'   => $m_name,
            'organik'    => $series_organik,
            'anorganik'  => $series_anorganik,
            'residu'     => $series_residu,
            'lainnya'    => $series_lainnya,
            'total'      => $series_total,
            'reguler_kg' => $series_reguler_kg,
            'event_kg'   => $series_event_kg,
        ];
    }
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Pengiriman TPS Terpadu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2"></script>

    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #f1f5f9;
            color: #1e293b;
        }

        .app-card {
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.03);
            border: none;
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

        .foto-thumb {
            width: 50px;
            height: 50px;
            object-fit: cover;
            border-radius: 8px;
            cursor: pointer;
            border: 1px solid #cbd5e1;
            transition: transform 0.2s;
        }

        .foto-thumb:hover {
            transform: scale(1.1);
        }

        .btn-upload-choice {
            border: 2px dashed #cbd5e1;
            background: #f8fafc;
            border-radius: 12px;
            padding: 14px 10px;
            text-align: center;
            cursor: pointer;
            height: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }

        .btn-upload-choice:hover {
            border-color: #10b981;
            background: #ecfdf5;
            color: #047857;
        }

        .preview-box {
            position: relative;
            border-radius: 12px;
            overflow: hidden;
            display: none;
            margin-top: 10px;
            border: 1px solid #e2e8f0;
        }

        .preview-box img {
            width: 100%;
            max-height: 200px;
            object-fit: cover;
        }

        .btn-remove-photo {
            position: absolute;
            top: 8px;
            right: 8px;
            background: rgba(239, 68, 68, 0.9);
            color: white;
            border: none;
            border-radius: 50%;
            width: 28px;
            height: 28px;
        }

        .table th {
            background-color: #f8fafc;
            font-size: 0.85rem;
            text-transform: uppercase;
        }

        .table td {
            vertical-align: middle;
            font-size: 0.9rem;
        }

        .header-logo-img {
            height: 36px;
            width: auto;
            object-fit: contain;
            background: #ffffff;
            padding: 3px 8px;
            border-radius: 8px;
        }

        .login-logo-img {
            height: 42px;
            max-width: 110px;
            width: auto;
            object-fit: contain;
        }

        /* Fullscreen Pop-up Berhasil Kirim */
        .fullscreen-success-overlay {
            position: fixed;
            inset: 0;
            width: 100vw;
            height: 100vh;
            background: rgba(15, 23, 42, 0.78);
            backdrop-filter: blur(5px);
            -webkit-backdrop-filter: blur(5px);
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            animation: fadeInOverlay 0.25s ease-out;
        }

        .fullscreen-success-card {
            background: #ffffff;
            border-radius: 24px;
            max-width: 440px;
            width: 100%;
            padding: 36px 28px;
            text-align: center;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
            position: relative;
            animation: popInCard 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .fullscreen-success-icon {
            width: 84px;
            height: 84px;
            border-radius: 50%;
            background: #dcfce7;
            color: #16a34a;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 2.75rem;
            margin-bottom: 18px;
            box-shadow: 0 0 0 10px #f0fdf4;
        }

        @keyframes fadeInOverlay {
            from {
                opacity: 0;
            }

            to {
                opacity: 1;
            }
        }

        @keyframes popInCard {
            from {
                opacity: 0;
                transform: scale(0.88) translateY(14px);
            }

            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }

        /* Matriks Status Pengiriman (Siap Cetak PDF tanpa Hover) */
        .matrix-table {
            font-size: 0.72rem;
            border-collapse: collapse;
            width: 100%;
        }

        .matrix-table th,
        .matrix-table td {
            border: 1px solid #cbd5e1 !important;
            padding: 5px 4px;
            text-align: center;
            vertical-align: middle;
        }

        .matrix-tps-col {
            min-width: 165px;
            text-align: left !important;
            font-weight: 700;
            background-color: #f8fafc !important;
            position: sticky;
            left: 0;
            z-index: 2;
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
            font-size: 0.63rem;
            display: block;
            margin-top: 2px;
            white-space: nowrap;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            body {
                background-color: #ffffff !important;
                padding-bottom: 0 !important;
            }

            .app-card {
                box-shadow: none !important;
                border: 1px solid #cbd5e1 !important;
                break-inside: avoid;
                padding: 12px !important;
                margin-bottom: 12px !important;
            }

            .matrix-table {
                font-size: 0.60rem;
            }

            .matrix-tps-col {
                position: static !important;
                min-width: 120px;
            }
        }

        @media (max-width: 576px) {
            .header-logo-img {
                height: 28px;
                padding: 2px 5px;
            }

            .login-logo-img {
                height: 34px;
                max-width: 85px;
            }

            .navbar-brand-text {
                font-size: 0.85rem !important;
                text-align: center;
            }
        }
    </style>
</head>

<body class="pb-5">
    <!-- POP-UP FULLSCREEN SAAT BERHASIL MENGIRIM DATA SAMPAH -->
    <?php if (!empty($pesan_sukses) && $show_popup_sukses): ?>
        <div id="fullscreenSuccessModal" class="fullscreen-success-overlay d-print-none" onclick="if(event.target === this) tutupPopupSukses();">
            <div class="fullscreen-success-card">
                <button type="button" class="btn-close position-absolute top-0 end-0 m-3" aria-label="Tutup" onclick="tutupPopupSukses()"></button>
                <div class="fullscreen-success-icon">
                    <i class="fa-solid fa-check"></i>
                </div>
                <h4 class="fw-bold text-dark mb-2">Pengiriman Berhasil!</h4>
                <p class="text-muted mb-4"><?= htmlspecialchars($pesan_sukses) ?></p>
                <button type="button" class="btn btn-success btn-lg w-100 fw-bold rounded-3 shadow-sm" onclick="tutupPopupSukses()">
                    <i class="fa-solid fa-eye me-2"></i> Tutup &amp; Lihat Halaman
                </button>
            </div>
        </div>
    <?php endif; ?>

    <nav class="navbar navbar-dark bg-success shadow-sm mb-4">
        <div class="container-fluid px-2 px-md-4 d-flex align-items-center justify-content-between">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2 m-0" href="#">
                <img src="img/injourney.png" alt="InJourney" class="header-logo-img" onerror="this.style.display='none';">
                <span class="navbar-brand-text"><i class="fa-solid fa-recycle me-1 d-none d-sm-inline"></i> Dashboard TPS</span>
            </a>

            <div class="d-flex align-items-center gap-2 gap-md-3">
                <?php if ($is_logged_in): ?>
                    <span class="small text-white d-none d-md-inline">
                        <i class="fa-solid fa-user me-1"></i> <?= htmlspecialchars($_SESSION['nama_petugas'] ?? $_SESSION['nama_tps']) ?>
                        <span class="badge bg-light text-success ms-1"><?= htmlspecialchars($user_role) ?></span>
                    </span>

                    <?php if (strtoupper(trim($user_role)) === 'TWC'): ?>
                        <a href="laporan.php" class="btn btn-sm btn-warning text-dark fw-bold d-print-none">
                            <i class="fa-solid fa-table-cells me-1"></i> Laporan Pengiriman
                        </a>
                    <?php endif; ?>

                    <a href="?logout=1" class="btn btn-sm btn-light text-danger fw-bold me-1 d-print-none"><i class="fa-solid fa-power-off me-1"></i> Keluar</a>
                <?php endif; ?>

                <img src="img/Prambanan.png" alt="Prambanan" class="header-logo-img" onerror="this.style.display='none';">
            </div>
        </div>
    </nav>

    <div class="container-fluid px-4">

        <?php if (!empty($pesan_sukses) && !$show_popup_sukses): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-3 shadow-sm mb-4 d-print-none" role="alert">
                <i class="fa-solid fa-circle-check me-2"></i> <?= $pesan_sukses ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($pesan_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-sm mb-4 d-print-none" role="alert">
                <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= $pesan_error ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (!$is_logged_in): ?>
            <div class="row justify-content-center py-5">
                <div class="col-12 col-sm-8 col-md-5 col-lg-4">
                    <div class="app-card p-4 shadow">
                        <div class="text-center mb-4">
                            <div class="d-flex align-items-center justify-content-center gap-2 me-4 pe-5 gap-sm-3 mb-3 flex-nowrap">
                                <img src="../../assets/img/injourney.png" alt="Logo InJourney" class="login-logo-img img-fluid" onerror="this.style.display='none';">
                                <div class="d-inline-flex align-items-center justify-content-center bg-success text-white rounded-circle shadow-sm" style="width: 40px; height: 40px; flex-shrink: 0;">
                                    <i class="fa-solid fa-recycle fs-5"></i>
                                </div>
                                <img src="../../assets/img/Prambanan.png" alt="Logo Prambanan" class="login-logo-img img-fluid" onerror="this.style.display='none';">
                            </div>

                            <h5 class="fw-bold text-dark m-0">Masuk Aplikasi</h5>
                            <span class="text-muted small">Silakan login untuk mengakses data</span>
                        </div>

                        <form method="POST" action="">
                            <input type="hidden" name="action" value="login">
                            <div class="mb-3">
                                <label class="form-label fw-semibold small text-secondary">Username</label>
                                <input type="text" name="username" class="form-control" placeholder="Username Anda" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-semibold small text-secondary">Password</label>
                                <input type="password" name="password" class="form-control" placeholder="••••••••" required>
                            </div>
                            <button type="submit" class="btn btn-success w-100 py-2 fw-bold"><i class="fa-solid fa-right-to-bracket me-2"></i>Masuk Aplikasi</button>
                        </form>
                    </div>
                </div>
            </div>

        <?php else: ?>

            <?php if (!empty($reminder_text) && in_array($user_role, ['petugas input', 'petugas_lapangan', 'TPS3R'])): ?>
                <div class="alert alert-warning border-warning border-2 d-flex align-items-center mb-4 rounded-3 d-print-none" role="alert">
                    <i class="fa-solid fa-bell fa-lg me-3 text-warning"></i>
                    <div>
                        <strong class="d-block mb-1">PENGINGAT:</strong>
                        <span class="small"><?= htmlspecialchars($reminder_text) ?></span>
                    </div>
                </div>
            <?php endif; ?>

            <!-- KPI CARDS -->
            <div class="row g-3 mb-4 row-cols-2 row-cols-md-5">
                <div class="col">
                    <div class="card app-card p-3 border-start border-4 border-primary h-100 m-0 bg-primary-subtle">
                        <small class="text-dark fw-bold">TOTAL SAMPAH</small>
                        <h3 class="fw-bold mb-0 text-primary fs-5 mt-1"><?= number_format($tot_keseluruhan, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                    </div>
                </div>
                <div class="col">
                    <div class="card app-card p-3 border-start border-4 border-success h-100 m-0">
                        <small class="text-muted fw-bold">ORGANIK</small>
                        <h3 class="fw-bold mb-0 text-success fs-5 mt-1"><?= number_format($tot_org, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                    </div>
                </div>
                <div class="col">
                    <div class="card app-card p-3 border-start border-4 border-warning h-100 m-0">
                        <small class="text-muted fw-bold">ANORGANIK</small>
                        <h3 class="fw-bold mb-0 text-warning fs-5 mt-1"><?= number_format($tot_anorg, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                    </div>
                </div>
                <div class="col">
                    <div class="card app-card p-3 border-start border-4 border-danger h-100 m-0">
                        <small class="text-muted fw-bold">RESIDU</small>
                        <h3 class="fw-bold mb-0 text-danger fs-5 mt-1"><?= number_format($tot_residu, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                    </div>
                </div>
                <div class="col">
                    <div class="card app-card p-3 border-start border-4 border-secondary h-100 m-0">
                        <small class="text-muted fw-bold">LAINNYA</small>
                        <h3 class="fw-bold mb-0 text-secondary fs-5 mt-1"><?= number_format($tot_lainnya, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                    </div>
                </div>
            </div>

            <!-- KPI TAMBAHAN KHUSUS USER DLH & TWC (RINCIAN ESTIMASI BIAYA & TOTAL PENGIRIMAN) -->
            <?php if ($is_monitor_role): ?>
                <?php
                $periode_label = 'Semua Waktu';
                if (!empty($f_mulai) && !empty($f_akhir)) {
                    $periode_label = date('d/m/Y', strtotime($f_mulai)) . ' - ' . date('d/m/Y', strtotime($f_akhir));
                } elseif (!empty($f_mulai)) {
                    $periode_label = 'Mulai ' . date('d/m/Y', strtotime($f_mulai));
                } elseif (!empty($f_akhir)) {
                    $periode_label = 'S/d ' . date('d/m/Y', strtotime($f_akhir));
                } elseif (!empty($f_bulan) && !empty($f_tahun)) {
                    $periode_label = date('F', mktime(0, 0, 0, $f_bulan, 10)) . ' ' . $f_tahun;
                } elseif (!empty($f_tahun)) {
                    $periode_label = 'Tahun ' . $f_tahun;
                }
                ?>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="card app-card p-3 border-start border-4 border-primary h-100 m-0 d-flex flex-row align-items-center justify-content-between">
                            <div>
                                <small class="text-muted fw-bold d-block text-uppercase">Rincian Estimasi Biaya (<?= htmlspecialchars($periode_label) ?>)</small>
                                <h3 class="fw-bold mb-0 text-primary fs-4 mt-1">Rp <?= number_format($dlh_total_biaya, 0, ',', '.') ?></h3>
                                <small class="text-muted" style="font-size: 0.78rem;">Reguler: Rp <?= number_format($dlh_biaya_reguler, 0, ',', '.') ?> &bull; Event: Rp <?= number_format($dlh_biaya_event, 0, ',', '.') ?></small>
                            </div>
                            <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; flex-shrink: 0;">
                                <i class="fa-solid fa-money-bill-wave fs-4"></i>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card app-card p-3 border-start border-4 border-dark h-100 m-0 d-flex flex-row align-items-center justify-content-between">
                            <div>
                                <small class="text-muted fw-bold d-block text-uppercase">Total Pengiriman (<?= htmlspecialchars($periode_label) ?>)</small>
                                <h3 class="fw-bold mb-0 text-dark fs-4 mt-1">
                                    <?= number_format($dlh_total_pengiriman, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Pengiriman (<?= number_format($dlh_total_armada, 0, ',', '.') ?> Armada)</small>
                                </h3>
                                <small class="text-muted" style="font-size: 0.78rem;">Reguler: <?= number_format($dlh_armada_reguler, 0, ',', '.') ?> Armada &bull; Event: <?= number_format($dlh_armada_event, 0, ',', '.') ?> Armada</small>
                            </div>
                            <div class="bg-dark-subtle text-dark rounded-circle d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; flex-shrink: 0;">
                                <i class="fa-solid fa-truck-fast fs-4"></i>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="row g-4 mb-4">

                <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                    <div class="col-xl-5 col-lg-6 d-print-none">
                        <div class="app-card h-100">
                            <div class="d-flex align-items-center mb-3 pb-2 border-bottom">
                                <i class="fa-solid fa-pen-to-square text-success fs-5 me-2"></i>
                                <h6 class="fw-bold m-0">Input Pengiriman - <?= htmlspecialchars($_SESSION['nama_tps']) ?></h6>
                            </div>

                            <form method="POST" action="" enctype="multipart/form-data" id="formSubmitSampah">
                                <input type="hidden" name="action" value="submit_sampah">
                                <input type="hidden" name="bukti_foto_resized" id="bukti_foto_resized">

                                <div class="mb-2">
                                    <label class="form-label small fw-bold text-dark mb-1"><i class="fa-solid fa-tags me-1"></i> Asal Sampah</label>
                                    <select name="asal_sampah" id="asal_sampah" class="form-select form-select-sm" onchange="toggleArmadaInput(this.value, 'box_armada')" required>
                                        <option value="reguler" selected>Reguler</option>
                                        <option value="event">Event</option>
                                    </select>
                                </div>

                                <div class="mb-2" id="box_armada" style="display: none;">
                                    <label class="form-label small fw-bold text-primary mb-1"><i class="fa-solid fa-truck-moving me-1"></i> Jumlah Armada</label>
                                    <input type="number" min="1" name="jumlah_armada" id="input_jumlah_armada" class="form-control form-control-sm" value="1" placeholder="1">
                                </div>

                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-success mb-1">Organik (Kg)</label>
                                        <input type="number" step="0.01" name="berat_organik" class="form-control form-control-sm" value="0" placeholder="0.00" required>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-warning mb-1">Anorganik (Kg)</label>
                                        <input type="number" step="0.01" name="berat_anorganik" class="form-control form-control-sm" value="0" placeholder="0.00" required>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-danger mb-1">Residu (Kg)</label>
                                        <input type="number" step="0.01" name="berat_residu" class="form-control form-control-sm" value="0" placeholder="0.00" required>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-secondary mb-1">Lainnya (Kg)</label>
                                        <input type="number" step="0.01" name="berat_lainnya" class="form-control form-control-sm" value="0" placeholder="0.00" required>
                                    </div>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1"><i class="fa-solid fa-camera me-1"></i> Bukti Foto</label>
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label for="bukti_foto_file" class="btn-upload-choice text-primary">
                                                <i class="fa-solid fa-image"></i><span class="small fw-semibold">Galeri</span>
                                            </label>
                                            <input type="file" id="bukti_foto_file" name="bukti_foto_file" accept="image/*" class="d-none" onchange="kompresDanPreviewJS(this, 'previewContainer', 'imgPreview', 'bukti_foto_resized', 'btnSubmitForm')">
                                        </div>
                                        <div class="col-6">
                                            <label for="bukti_foto_cam" class="btn-upload-choice text-success">
                                                <i class="fa-solid fa-camera-retro"></i><span class="small fw-semibold">Kamera HP</span>
                                            </label>
                                            <input type="file" id="bukti_foto_cam" name="bukti_foto_cam" accept="image/*" capture="environment" class="d-none" onchange="kompresDanPreviewJS(this, 'previewContainer', 'imgPreview', 'bukti_foto_resized', 'btnSubmitForm')">
                                        </div>
                                    </div>
                                    <div id="loadingCompress" class="small text-muted text-center mt-2" style="display: none;">
                                        <i class="fa-solid fa-spinner fa-spin me-1"></i> Memproses & Memperkecil foto...
                                    </div>
                                    <div class="preview-box" id="previewContainer">
                                        <img id="imgPreview" src="#" alt="Preview Foto">
                                        <button type="button" class="btn-remove-photo" onclick="removePhoto('bukti_foto_file', 'bukti_foto_cam', 'imgPreview', 'previewContainer', 'bukti_foto_resized')"><i class="fa-solid fa-xmark"></i></button>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold mb-1">Masukan / Catatan</label>
                                    <textarea name="masukan" class="form-control form-control-sm" rows="2" placeholder="Catatan opsional..."></textarea>
                                </div>

                                <button type="submit" id="btnSubmitForm" class="btn btn-success w-100 fw-bold py-2"><i class="fa-solid fa-paper-plane me-2"></i>Kirim Data Sampah</button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="col-xl-<?= in_array($user_role, ['petugas input', 'petugas_lapangan']) ? '7' : '12' ?> col-lg-<?= in_array($user_role, ['petugas input', 'petugas_lapangan']) ? '6' : '12' ?>">
                    <div class="row g-3 h-100">
                        <div class="col-12 d-print-none">
                            <div class="app-card">
                                <h6 class="fw-bold mb-3"><i class="fa-solid fa-filter text-primary me-2"></i>Filter Data Sampah</h6>
                                <form method="GET" action="" class="row g-2 align-items-end">

                                    <?php if ($is_monitor_role): ?>
                                        <div class="col-md-3">
                                            <label class="form-label small fw-bold">Berdasarkan Petugas Input</label>
                                            <select name="filter_petugas" class="form-select form-select-sm" onchange="this.form.submit()">
                                                <option value="">-- Semua Petugas Input --</option>
                                                <?php foreach ($data_user_petugas as $p): ?>
                                                    <option value="<?= htmlspecialchars($p['id_user']) ?>" <?= $f_petugas == $p['id_user'] ? 'selected' : '' ?>><?= htmlspecialchars($p['nama_petugas']) ?> (<?= htmlspecialchars($p['username']) ?>)</option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label small fw-bold">Lokasi Master TPS</label>
                                            <select name="filter_tps" class="form-select form-select-sm" onchange="this.form.submit()">
                                                <option value="">-- Semua Lokasi TPS --</option>
                                                <?php foreach ($data_master_tps as $t): ?>
                                                    <option value="<?= $t['id_tps'] ?>" <?= $f_tps == $t['id_tps'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nama_tps']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endif; ?>

                                    <div class="col-md-2 col-6">
                                        <label class="form-label small fw-bold">Kategori</label>
                                        <select name="filter_kategori" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua --</option>
                                            <option value="reguler" <?= $f_kategori === 'reguler' ? 'selected' : '' ?>>Reguler</option>
                                            <option value="event" <?= $f_kategori === 'event' ? 'selected' : '' ?>>Event</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2 col-6">
                                        <label class="form-label small fw-bold">Tgl Mulai</label>
                                        <input type="date" name="tgl_mulai" class="form-control form-control-sm" value="<?= $f_mulai ?>" onchange="this.form.submit()">
                                    </div>
                                    <div class="col-md-2 col-6">
                                        <label class="form-label small fw-bold">Tgl Akhir</label>
                                        <input type="date" name="tgl_akhir" class="form-control form-control-sm" value="<?= $f_akhir ?>" onchange="this.form.submit()">
                                    </div>
                                    <div class="col-md-2 col-6">
                                        <label class="form-label small fw-bold">Bulan</label>
                                        <select name="bulan" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua --</option>
                                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                                <option value="<?= $m ?>" <?= $f_bulan == $m ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 10)) ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2 col-6">
                                        <label class="form-label small fw-bold">Tahun</label>
                                        <select name="tahun" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua --</option>
                                            <?php for ($y = date('Y'); $y >= 2024; $y--): ?>
                                                <option value="<?= $y ?>" <?= $f_tahun == $y ? 'selected' : '' ?>><?= $y ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>

                                    <div class="col-12 mt-3 d-flex gap-2 flex-wrap align-items-center">
                                        <a href="<?= $_SERVER['PHP_SELF'] ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-rotate-right me-1"></i> Reset Filter</a>

                                        <?php if (in_array($role_upper, ['TPS3R', 'DLH', 'TWC'])): ?>
                                            <div class="ms-auto d-flex gap-2 flex-wrap">
                                                <?php if ($role_upper === 'TWC'): ?>
                                                    <a href="laporan.php" class="btn btn-primary btn-sm fw-bold">
                                                        <i class="fa-solid fa-table-cells me-1"></i> Laporan pengiriman
                                                    </a>
                                                <?php endif; ?>

                                                <?php if ($is_monitor_role): ?>
                                                    <button type="button" onclick="window.print()" class="btn btn-dark btn-sm"><i class="fa-solid fa-print me-1"></i> Cetak Visual PDF</button>
                                                <?php endif; ?>
                                                <?php if ($role_upper !== 'DLH'): ?>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_pdf', 'jenis' => 'reguler'])) ?>" target="_blank" class="btn btn-danger btn-sm"><i class="fa-solid fa-file-pdf me-1"></i> Invoice Reguler</a>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_pdf', 'jenis' => 'event'])) ?>" target="_blank" class="btn btn-outline-danger btn-sm"><i class="fa-solid fa-file-pdf me-1"></i> Invoice Event</a>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_kwitansi', 'jenis' => 'reguler'])) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fa-solid fa-receipt me-1"></i> Kwitansi Reguler</a>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_kwitansi', 'jenis' => 'event'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-receipt me-1"></i> Kwitansi Event</a>
                                                <?php endif; ?>
                                                <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_excel'])) ?>" class="btn btn-success btn-sm"><i class="fa-solid fa-file-excel me-1"></i> Cetak Excel</a>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <?php if ($is_monitor_role): ?>
                            <!-- GRID CHART KHUSUS USER DLH & TWC -->
                            <div class="col-lg-4">
                                <div class="app-card h-100 m-0 d-flex flex-column justify-content-center align-items-center">
                                    <h6 class="fw-bold mb-2 text-center w-100">Komposisi Sampah Masuk</h6>
                                    <div style="position: relative; height: 260px; width: 100%;">
                                        <canvas id="pieChart"></canvas>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-8">
                                <div class="app-card h-100 m-0 d-flex flex-column justify-content-center">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-2">
                                        <h6 class="fw-bold m-0"><i class="fa-solid fa-chart-column text-primary me-2"></i>Tren Pengiriman Sampah (Reguler vs Event)</h6>
                                        <div class="d-flex align-items-center gap-2">
                                            <?php if ($jumlah_hari_kosong > 0): ?>
                                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle">
                                                    <i class="fa-solid fa-circle-exclamation me-1"></i><?= $jumlah_hari_kosong ?> <?= $is_grouped_by_month ? 'Bulan' : 'Hari' ?> Kosong Total
                                                </span>
                                            <?php endif; ?>
                                            <span class="badge bg-primary-subtle text-primary"><?= $is_grouped_by_month ? 'Per Bulan' : 'Per Tanggal' ?></span>
                                        </div>
                                    </div>
                                    <div style="position: relative; height: 260px; width: 100%;">
                                        <canvas id="trenBarChart"></canvas>
                                    </div>
                                </div>
                            </div>

                            <!-- VISUAL MATRIKS TERPADU: STATUS PENGIRIMAN, REGULER/EVENT, & TPS KOSONG (TANPA HOVER / SIAP PDF) -->
                            <?php if (!empty($monitored_tps_list) && !empty($tren_map)): ?>
                                <div class="col-12 mt-3">
                                    <div class="app-card m-0">
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                            <div>
                                                <h6 class="fw-bold m-0 text-dark">
                                                    <i class="fa-solid fa-table-cells text-success me-2"></i>Matriks Status & Kategori Pengiriman <?= $is_grouped_by_month ? 'Bulanan' : 'Harian' ?> TPS3R
                                                </h6>
                                                <small class="text-muted">Seluruh status kirim (✓), tidak kirim (✕), kategori (Reguler/Event), bobot (Kg), dan TPS kosong tampil langsung tanpa hover</small>
                                            </div>

                                            <!-- LEGENDA VISUAL -->
                                            <div class="d-flex flex-wrap gap-2 align-items-center" style="font-size: 0.75rem;">
                                                <span class="px-2 py-1 rounded border cell-reguler fw-semibold">
                                                    <i class="fa-solid fa-check me-1"></i> Reguler
                                                </span>
                                                <span class="px-2 py-1 rounded border cell-event fw-semibold">
                                                    <i class="fa-solid fa-star me-1"></i> Event
                                                </span>
                                                <span class="px-2 py-1 rounded border cell-mixed fw-semibold">
                                                    <i class="fa-solid fa-check-double me-1"></i> Reguler + Event
                                                </span>
                                                <span class="px-2 py-1 rounded border cell-kosong fw-semibold">
                                                    <i class="fa-solid fa-xmark me-1"></i> Tidak Mengirim
                                                </span>
                                            </div>
                                        </div>

                                        <div class="table-responsive">
                                            <table class="matrix-table">
                                                <thead>
                                                    <tr>
                                                        <th class="matrix-tps-col">Nama TPS3R</th>
                                                        <?php foreach ($tren_map as $t_key => $t_item): ?>
                                                            <th style="min-width: 46px; <?= !empty($t_item['is_kosong']) ? 'background-color:#fee2e2 !important; color:#b91c1c;' : 'background-color:#f8fafc;' ?>">
                                                                <?= $is_grouped_by_month ? htmlspecialchars($t_item['label']) : date('d/m', strtotime($t_key)) ?>
                                                            </th>
                                                        <?php endforeach; ?>
                                                        <th style="min-width: 72px; background-color:#eff6ff !important; color:#1d4ed8;">Total Kirim</th>
                                                        <th style="min-width: 72px; background-color:#fef2f2 !important; color:#b91c1c;">Kosong</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($monitored_tps_list as $m_id => $m_name):
                                                        $jml_hadir_tps  = 0;
                                                        $jml_kosong_tps = 0;
                                                    ?>
                                                        <tr>
                                                            <td class="matrix-tps-col">
                                                                <?= htmlspecialchars($m_name) ?>
                                                            </td>

                                                            <?php foreach ($tren_map as $t_key => $t_item):
                                                                $cell      = $tps_daily_matrix[$m_id][$t_key] ?? null;
                                                                $reg_rit   = intval($cell['reguler_ritase'] ?? 0);
                                                                $evt_rit   = intval($cell['event_ritase'] ?? 0);
                                                                $total_kg  = floatval($cell['total'] ?? 0);
                                                                $has_kirim = ($reg_rit + $evt_rit) > 0;

                                                                if ($has_kirim) {
                                                                    $jml_hadir_tps++;
                                                                } else {
                                                                    $jml_kosong_tps++;
                                                                }
                                                            ?>
                                                                <?php if (!$has_kirim): ?>
                                                                    <td class="cell-kosong">
                                                                        <span class="cell-icon">✕</span>
                                                                        <span class="cell-subtext">Kosong</span>
                                                                    </td>
                                                                <?php elseif ($reg_rit > 0 && $evt_rit > 0): ?>
                                                                    <td class="cell-mixed">
                                                                        <span class="cell-icon">✓ + ★</span>
                                                                        <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?> Kg</span>
                                                                        <span class="cell-subtext" style="font-size:0.58rem;">Reg &amp; Evt</span>
                                                                    </td>
                                                                <?php elseif ($evt_rit > 0): ?>
                                                                    <td class="cell-event">
                                                                        <span class="cell-icon">★</span>
                                                                        <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?> Kg</span>
                                                                        <span class="cell-subtext" style="font-size:0.58rem;">Event</span>
                                                                    </td>
                                                                <?php else: ?>
                                                                    <td class="cell-reguler">
                                                                        <span class="cell-icon">✓</span>
                                                                        <span class="cell-subtext fw-bold"><?= number_format($total_kg, 0, ',', '.') ?> Kg</span>
                                                                        <span class="cell-subtext" style="font-size:0.58rem;">Reguler</span>
                                                                    </td>
                                                                <?php endif; ?>
                                                            <?php endforeach; ?>

                                                            <td class="fw-bold text-primary bg-light">
                                                                <?= $jml_hadir_tps ?> <?= $is_grouped_by_month ? 'Bln' : 'Hr' ?>
                                                            </td>
                                                            <td class="fw-bold <?= $jml_kosong_tps > 0 ? 'text-danger bg-danger-subtle' : 'text-success bg-success-subtle' ?>">
                                                                <?= $jml_kosong_tps ?> <?= $is_grouped_by_month ? 'Bln' : 'Hr' ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                                <tfoot>
                                                    <tr style="background-color: #f1f5f9; font-weight: 700;">
                                                        <td class="matrix-tps-col">TPS Tidak Mengirim</td>
                                                        <?php foreach ($tren_map as $t_key => $t_item):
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
                                                        <td colspan="2" class="text-center text-muted" style="font-size:0.65rem;">Rekap <?= $is_grouped_by_month ? 'Bulanan' : 'Harian' ?></td>
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <!-- RINGKASAN LENGKAP TANGGAL KOSONG PER TPS3R (DIJABARKAN SEMUA TANPA SINGKATAN) -->
                            <?php if (!empty($tps_missing_summary)): ?>
                                <div class="col-12 mt-3">
                                    <div class="app-card m-0 border-start border-4 border-danger">
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                            <h6 class="fw-bold m-0 text-danger"><i class="fa-solid fa-calendar-xmark me-2"></i>Rincian Lengkap Kekosongan Pengiriman per TPS3R</h6>
                                            <span class="badge bg-danger-subtle text-danger"><?= count($tren_map) ?> Total <?= $is_grouped_by_month ? 'Bulan' : 'Hari' ?> Dipantau</span>
                                        </div>
                                        <div class="row g-2">
                                            <?php foreach ($tps_missing_summary as $m_tps_info):
                                                $cnt_kosong = count($m_tps_info['tanggal_kosong']);
                                            ?>
                                                <div class="col-md-6 col-lg-4">
                                                    <div class="p-2 px-3 rounded-3 border <?= $cnt_kosong > 0 ? 'bg-danger-subtle border-danger-subtle' : 'bg-success-subtle border-success-subtle' ?> h-100">
                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                            <strong class="small text-dark"><?= htmlspecialchars($m_tps_info['nama_tps']) ?></strong>
                                                            <?php if ($cnt_kosong > 0): ?>
                                                                <span class="badge bg-danger"><?= $cnt_kosong ?> <?= $is_grouped_by_month ? 'Bulan' : 'Hari' ?> Kosong</span>
                                                            <?php else: ?>
                                                                <span class="badge bg-success">Lengkap</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ($cnt_kosong > 0): ?>
                                                            <div class="small text-danger" style="font-size: 0.78rem; line-height: 1.5;">
                                                                <strong>Tidak kirim pada:</strong>
                                                                <?= htmlspecialchars(implode(', ', $m_tps_info['tanggal_kosong'])) ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="small text-success" style="font-size: 0.78rem;">Seluruh <?= $is_grouped_by_month ? 'bulan' : 'tanggal' ?> pada periode ini terisi pengiriman.</div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <!-- COMPARISON CHART PER HARI ANTAR TPS3R SESUAI FILTER -->
                            <div class="col-12 mt-3">
                                <div class="app-card m-0">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                        <div>
                                            <h6 class="fw-bold m-0"><i class="fa-solid fa-scale-balanced text-success me-2"></i>Comparison Chart Pengiriman TPS3R <?= $is_grouped_by_month ? 'Per Bulan' : 'Per Hari' ?> (Kg)</h6>
                                            <small class="text-muted">Perbandingan bobot harian antar-TPS sesuai filter aktif &bull; <span id="compMetricLabel" class="fw-semibold text-success">Semua Jenis Sampah (Kg)</span></small>
                                        </div>
                                        <div class="d-flex align-items-center gap-2 d-print-none">
                                            <label for="selectCompMetric" class="small fw-bold text-secondary mb-0 text-nowrap">
                                                <i class="fa-solid fa-layer-group me-1"></i> Filter Tampilan Grafik:
                                            </label>
                                            <select id="selectCompMetric" class="form-select form-select-sm" style="min-width: 225px;" onchange="updateComparisonMetric(this.value)">
                                                <option value="total" selected>Semua Jenis Sampah (Kg)</option>
                                                <option value="reguler_kg">Kategori: Reguler (Kg)</option>
                                                <option value="event_kg">Kategori: Event (Kg)</option>
                                                <option value="organik">Jenis: Organik (Kg)</option>
                                                <option value="anorganik">Jenis: Anorganik (Kg)</option>
                                                <option value="residu">Jenis: Residu (Kg)</option>
                                                <option value="lainnya">Jenis: Lainnya (Kg)</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div style="position: relative; height: 340px; width: 100%;">
                                        <canvas id="tpsComparisonChart"></canvas>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- CHART DEFAULT UNTUK ROLE SELAIN DLH & TWC -->
                            <div class="<?= in_array($user_role, ['petugas input', 'petugas_lapangan']) ? 'col-12' : 'col-md-6 mx-auto' ?>">
                                <div class="app-card d-flex flex-column justify-content-center align-items-center" style="min-height: 220px;">
                                    <h6 class="fw-bold mb-2 text-center w-100">Komposisi Sampah Masuk</h6>
                                    <canvas id="pieChart" style="max-height: 180px;"></canvas>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

            <!-- TABEL LOG PENGIRIMAN SAMPAH -->
            <div class="app-card">
                <h6 class="fw-bold mb-3"><i class="fa-solid fa-table-list text-primary me-2"></i>Log Riwayat Pengiriman</h6>
                <div class="table-responsive">
                    <table class="table table-hover table-bordered align-middle">
                        <thead>
                            <tr>
                                <th class="text-center">No</th>
                                <th>Tanggal & Waktu</th>
                                <th>Nama TPS</th>
                                <th>Petugas Input</th>
                                <th class="text-center">Kategori</th>
                                <th class="text-center">Armada</th>
                                <th class="text-center">Organik</th>
                                <th class="text-center">Anorganik</th>
                                <th class="text-center">Residu</th>
                                <th class="text-center">Lainnya</th>
                                <th class="text-center">Total Berat</th>
                                <th class="text-center d-print-none">Bukti Foto</th>

                                <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                                    <th class="text-center d-print-none" style="min-width: 90px;">Aksi</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($data_sampah)): ?>
                                <tr>
                                    <td colspan="13" class="text-center text-muted py-3">Tidak ada data sampah ditemukan.</td>
                                </tr>
                            <?php else: ?>
                                <?php $no = 1;
                                foreach ($data_sampah as $row):
                                    $tot_kg   = $row['berat_organik'] + $row['berat_anorganik'] + $row['berat_residu'] + $row['berat_lainnya'];
                                    $armada   = intval($row['jumlah_armada'] ?? 1);
                                    $foto_src = $row['url_bukti_foto'] ?? (!empty($row['bukti_foto']) ? 'uploads_tps/' . $row['bukti_foto'] : '');
                                ?>
                                    <tr>
                                        <td class="text-center"><?= $no++ ?></td>
                                        <td><?= date('d/m/Y H:i', strtotime($row['created_at'])) ?></td>
                                        <td>
                                            <div class="fw-bold text-primary"><?= htmlspecialchars($row['nama_tps']) ?></div>
                                        </td>
                                        <td><?= htmlspecialchars($row['nama_petugas']) ?></td>

                                        <td class="text-center">
                                            <span class="badge <?= $row['asal_sampah'] == 'event' ? 'bg-warning text-dark' : 'bg-info' ?>"><?= ucfirst($row['asal_sampah']) ?></span>
                                        </td>
                                        <td class="text-center fw-bold text-dark">
                                            <?= $armada ?> <small class="text-muted fw-normal">Armada</small>
                                        </td>
                                        <td class="text-center text-success fw-bold"><?= floatval($row['berat_organik']) ?> Kg</td>
                                        <td class="text-center text-warning fw-bold"><?= floatval($row['berat_anorganik']) ?> Kg</td>
                                        <td class="text-center text-danger fw-bold"><?= floatval($row['berat_residu']) ?> Kg</td>
                                        <td class="text-center text-secondary fw-bold"><?= floatval($row['berat_lainnya']) ?> Kg</td>
                                        <td class="text-center fw-bold bg-light"><?= floatval($tot_kg) ?> Kg</td>

                                        <td class="text-center d-print-none">
                                            <?php if (!empty($foto_src)): ?>
                                                <img src="<?= htmlspecialchars($foto_src) ?>" class="foto-thumb" data-bs-toggle="modal" data-bs-target="#modalFoto<?= $row['id'] ?>" title="Klik untuk pratinjau foto">
                                            <?php else: ?>
                                                <span class="badge bg-secondary">No Image</span>
                                            <?php endif; ?>
                                        </td>

                                        <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                                            <td class="text-center d-print-none">
                                                <div class="d-flex justify-content-center gap-1">
                                                    <button type="button" class="btn btn-sm btn-info text-white" data-bs-toggle="modal" data-bs-target="#modalEditSampah<?= $row['id'] ?>" title="Edit Data">
                                                        <i class="fa-solid fa-pen-to-square"></i>
                                                    </button>
                                                    <form method="POST" action="" onsubmit="return confirm('Yakin ingin menghapus log ini? Foto juga akan terhapus dari server.');" class="m-0">
                                                        <input type="hidden" name="action" value="hapus_sampah">
                                                        <input type="hidden" name="id_sampah" value="<?= $row['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-danger" title="Hapus Data">
                                                            <i class="fa-solid fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- TABEL TERPISAH KHUSUS CATATAN / MASUKAN -->
            <?php
            $data_catatan = array_values(array_filter($data_sampah, function ($item) {
                return trim($item['masukan'] ?? '') !== '';
            }));
            ?>
            <div class="app-card mt-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <h6 class="fw-bold m-0">
                        <i class="fa-solid fa-comment-dots text-warning me-2"></i>Log Catatan &amp; Masukan Pengiriman
                    </h6>
                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle">
                        <?= count($data_catatan) ?> Catatan Ditemukan
                    </span>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-bordered align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" style="width: 50px;">No</th>
                                <th style="width: 150px;">Tanggal &amp; Waktu</th>
                                <th style="width: 180px;">Nama TPS</th>
                                <th style="width: 160px;">Petugas Input</th>
                                <th class="text-center" style="width: 110px;">Kategori</th>
                                <th>Isi Catatan / Masukan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($data_catatan)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-3">
                                        Belum ada catatan atau masukan pada periode filter ini.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php $no_cat = 1;
                                foreach ($data_catatan as $row_cat): ?>
                                    <tr>
                                        <td class="text-center"><?= $no_cat++ ?></td>
                                        <td><?= date('d/m/Y H:i', strtotime($row_cat['created_at'])) ?></td>
                                        <td class="fw-bold text-primary"><?= htmlspecialchars($row_cat['nama_tps']) ?></td>
                                        <td><?= htmlspecialchars($row_cat['nama_petugas']) ?></td>
                                        <td class="text-center">
                                            <span class="badge <?= $row_cat['asal_sampah'] == 'event' ? 'bg-warning text-dark' : 'bg-info' ?>">
                                                <?= ucfirst($row_cat['asal_sampah']) ?>
                                            </span>
                                        </td>
                                        <td style="white-space: pre-line;"><?= htmlspecialchars($row_cat['masukan']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- POP-UP MODAL PRATINJAU FOTO & MODAL EDIT SAMPAH -->
            <?php foreach ($data_sampah as $row):
                $foto_src = $row['url_bukti_foto'] ?? (!empty($row['bukti_foto']) ? 'uploads_tps/' . $row['bukti_foto'] : '');
            ?>
                <?php if (!empty($foto_src)): ?>
                    <div class="modal fade d-print-none" id="modalFoto<?= $row['id'] ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <div class="modal-header bg-dark text-white py-2">
                                    <h6 class="modal-title small"><i class="fa-solid fa-image me-2"></i>Bukti Pengiriman - <?= htmlspecialchars($row['nama_tps']) ?></h6>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body text-center p-2 bg-light">
                                    <img src="<?= htmlspecialchars($foto_src) ?>" class="img-fluid rounded shadow-sm" style="max-height: 70vh; object-fit: contain;">
                                </div>
                                <div class="modal-footer py-2">
                                    <span class="small text-muted me-auto"><i class="fa-solid fa-clock me-1"></i> <?= date('d/m/Y H:i', strtotime($row['created_at'])) ?></span>
                                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                    <div class="modal fade d-print-none" id="modalEditSampah<?= $row['id'] ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <form method="POST" action="" enctype="multipart/form-data">
                                    <input type="hidden" name="action" value="edit_sampah">
                                    <input type="hidden" name="id_sampah" value="<?= $row['id'] ?>">
                                    <input type="hidden" name="bukti_foto_edit_resized" id="bukti_foto_edit_resized_<?= $row['id'] ?>">

                                    <div class="modal-header bg-success text-white py-2">
                                        <h6 class="modal-title small"><i class="fa-solid fa-pen-to-square me-2"></i>Edit Log Pengiriman</h6>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-3">

                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-dark"><i class="fa-solid fa-calendar-day me-1"></i> Tanggal & Waktu Pengiriman</label>
                                            <input type="datetime-local" name="created_at" class="form-control form-control-sm" value="<?= date('Y-m-d\TH:i', strtotime($row['created_at'])) ?>" required>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-dark"><i class="fa-solid fa-tags me-1"></i> Asal Sampah</label>
                                            <select name="asal_sampah" class="form-select form-select-sm" onchange="toggleArmadaInput(this.value, 'box_armada_edit_<?= $row['id'] ?>')" required>
                                                <option value="reguler" <?= $row['asal_sampah'] === 'reguler' ? 'selected' : '' ?>>Reguler</option>
                                                <option value="event" <?= $row['asal_sampah'] === 'event' ? 'selected' : '' ?>>Event</option>
                                            </select>
                                        </div>

                                        <div class="mb-3" id="box_armada_edit_<?= $row['id'] ?>" style="display: <?= $row['asal_sampah'] === 'event' ? 'block' : 'none' ?>;">
                                            <label class="form-label small fw-bold text-primary mb-1"><i class="fa-solid fa-truck-moving me-1"></i> Jumlah Armada</label>
                                            <input type="number" min="1" name="jumlah_armada" class="form-control form-control-sm" value="<?= intval($row['jumlah_armada'] ?? 1) ?>">
                                        </div>

                                        <div class="row g-2 mb-3">
                                            <div class="col-6">
                                                <label class="form-label small fw-bold text-success mb-1">Organik (Kg)</label>
                                                <input type="number" step="0.01" name="berat_organik" class="form-control form-control-sm" value="<?= htmlspecialchars($row['berat_organik']) ?>" required>
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold text-warning mb-1">Anorganik (Kg)</label>
                                                <input type="number" step="0.01" name="berat_anorganik" class="form-control form-control-sm" value="<?= htmlspecialchars($row['berat_anorganik']) ?>" required>
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold text-danger mb-1">Residu (Kg)</label>
                                                <input type="number" step="0.01" name="berat_residu" class="form-control form-control-sm" value="<?= htmlspecialchars($row['berat_residu']) ?>" required>
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold text-secondary mb-1">Lainnya (Kg)</label>
                                                <input type="number" step="0.01" name="berat_lainnya" class="form-control form-control-sm" value="<?= htmlspecialchars($row['berat_lainnya']) ?>" required>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label small fw-bold mb-1"><i class="fa-solid fa-camera me-1"></i> Ganti Bukti Foto (Kosongkan jika tidak diubah)</label>
                                            <input type="file" name="bukti_foto_edit" accept="image/*" class="form-control form-control-sm" onchange="kompresDanPreviewJS(this, 'previewContainerEdit<?= $row['id'] ?>', 'imgPreviewEdit<?= $row['id'] ?>', 'bukti_foto_edit_resized_<?= $row['id'] ?>', 'btnSubmitEdit<?= $row['id'] ?>')">

                                            <div class="preview-box mt-2" id="previewContainerEdit<?= $row['id'] ?>" style="display: <?= !empty($row['bukti_foto']) ? 'block' : 'none' ?>;">
                                                <img id="imgPreviewEdit<?= $row['id'] ?>" src="<?= !empty($row['bukti_foto']) ? 'uploads_tps/' . $row['bukti_foto'] : '#' ?>" alt="Preview Foto Edit">
                                            </div>
                                        </div>

                                        <div class="mb-2">
                                            <label class="form-label small fw-bold mb-1">Masukan / Catatan</label>
                                            <textarea name="masukan" class="form-control form-control-sm" rows="2"><?= htmlspecialchars($row['masukan'] ?? '') ?></textarea>
                                        </div>
                                    </div>
                                    <div class="modal-footer py-2">
                                        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Batal</button>
                                        <button type="submit" id="btnSubmitEdit<?= $row['id'] ?>" class="btn btn-sm btn-success"><i class="fa-solid fa-floppy-disk me-1"></i>Simpan</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

        <?php endif; ?>

    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        if (typeof ChartDataLabels !== 'undefined') {
            Chart.register(ChartDataLabels);
        }

        function tutupPopupSukses() {
            const modalEl = document.getElementById('fullscreenSuccessModal');
            if (modalEl) {
                modalEl.style.display = 'none';
            }
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                tutupPopupSukses();
            }
        });

        function toggleArmadaInput(val, targetId) {
            const box = document.getElementById(targetId);
            if (!box) return;
            box.style.display = (val === 'event') ? 'block' : 'none';
        }

        function kompresDanPreviewJS(input, containerId, imgId, hiddenInputId, btnId) {
            if (input.files && input.files[0]) {
                const file = input.files[0];
                const loading = document.getElementById('loadingCompress');
                const submitBtn = document.getElementById(btnId);

                if (loading) loading.style.display = 'block';
                if (submitBtn) submitBtn.disabled = true;

                const reader = new FileReader();
                reader.onload = function(e) {
                    const img = new Image();
                    img.onload = function() {
                        const canvas = document.createElement('canvas');
                        let width = img.width;
                        let height = img.height;
                        const maxDim = 1024;

                        if (width > maxDim || height > maxDim) {
                            if (width >= height) {
                                height = Math.round((height / width) * maxDim);
                                width = maxDim;
                            } else {
                                width = Math.round((width / height) * maxDim);
                                height = maxDim;
                            }
                        }

                        canvas.width = width;
                        canvas.height = height;

                        const ctx = canvas.getContext('2d');
                        ctx.drawImage(img, 0, 0, width, height);

                        const compressedBase64 = canvas.toDataURL('image/jpeg', 0.7);

                        document.getElementById(imgId).src = compressedBase64;
                        document.getElementById(containerId).style.display = 'block';
                        document.getElementById(hiddenInputId).value = compressedBase64;

                        if (loading) loading.style.display = 'none';
                        if (submitBtn) submitBtn.disabled = false;
                    };
                    img.src = e.target.result;
                };
                reader.readAsDataURL(file);
            }
        }

        function removePhoto(fileId, camId, imgId, containerId, hiddenInputId) {
            document.getElementById(fileId).value = "";
            if (document.getElementById(camId)) {
                document.getElementById(camId).value = "";
            }
            if (document.getElementById(hiddenInputId)) {
                document.getElementById(hiddenInputId).value = "";
            }
            document.getElementById(imgId).src = "#";
            document.getElementById(containerId).style.display = 'none';
        }

        <?php if ($is_logged_in): ?>
            const totalSampah = <?= $tot_keseluruhan > 0 ? $tot_keseluruhan : 1 ?>;

            // 1. PIE / DOUGHNUT CHART KOMPOSISI SAMPAH (LABEL PERMANEN TANPA HOVER)
            const ctxPie = document.getElementById('pieChart').getContext('2d');
            new Chart(ctxPie, {
                type: 'doughnut',
                data: {
                    labels: ['Organik', 'Anorganik', 'Residu', 'Lainnya'],
                    datasets: [{
                        data: [<?= $tot_org ?>, <?= $tot_anorg ?>, <?= $tot_residu ?>, <?= $tot_lainnya ?>],
                        backgroundColor: ['#198754', '#ffc107', '#dc3545', '#6c757d'],
                        borderWidth: 1,
                        borderColor: '#ffffff',
                        hoverOffset: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom'
                        },
                        datalabels: {
                            display: function(ctx) {
                                return ctx.dataset.data[ctx.dataIndex] > 0;
                            },
                            color: '#ffffff',
                            font: {
                                weight: 'bold',
                                size: 10
                            },
                            formatter: function(val) {
                                const pct = ((val / totalSampah) * 100).toFixed(1);
                                return pct + '%';
                            }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    let label = context.label || '';
                                    let value = context.raw || 0;
                                    if (label) {
                                        label += ': ';
                                    }
                                    let percentage = ((value / totalSampah) * 100).toFixed(1) + "%";
                                    return label + value + " Kg (" + percentage + ")";
                                }
                            }
                        }
                    }
                }
            });

            <?php if ($is_monitor_role): ?>
                // 2. BAR CHART TREN PENGIRIMAN (TERPISAH REGULER VS EVENT + PENANDA HARI KOSONG)
                const trenIsKosong = <?= json_encode($chart_tren_is_kosong) ?>;
                const trenTpsKosong = <?= json_encode($chart_tren_tps_kosong) ?>;
                const periodLabels = <?= json_encode($chart_tren_labels) ?>;
                const trenRitaseReguler = <?= json_encode($chart_tren_ritase_reguler) ?>;
                const trenRitaseEvent = <?= json_encode($chart_tren_ritase_event) ?>;
                const trenBeratReguler = <?= json_encode($chart_tren_berat_reguler) ?>;
                const trenBeratEvent = <?= json_encode($chart_tren_berat_event) ?>;

                const emptyDaysHighlightPlugin = {
                    id: 'emptyDaysHighlight',
                    beforeDatasetsDraw(chart) {
                        const {
                            ctx,
                            chartArea,
                            scales: {
                                x
                            }
                        } = chart;
                        if (!chartArea || !x) return;

                        ctx.save();
                        const step = x.ticks.length > 1 ?
                            (x.getPixelForTick(1) - x.getPixelForTick(0)) :
                            (chartArea.right - chartArea.left);

                        trenIsKosong.forEach((isKosong, idx) => {
                            const hasPartialMissing = trenTpsKosong[idx] && trenTpsKosong[idx].length > 0;
                            if (!isKosong && !hasPartialMissing) return;

                            const centerX = x.getPixelForValue(idx);
                            const left = Math.max(chartArea.left, centerX - step / 2);
                            const right = Math.min(chartArea.right, centerX + step / 2);

                            ctx.fillStyle = isKosong ? 'rgba(220, 53, 69, 0.14)' : 'rgba(255, 193, 7, 0.10)';
                            ctx.fillRect(left, chartArea.top, right - left, chartArea.bottom - chartArea.top);
                        });
                        ctx.restore();
                    }
                };

                const ctxTren = document.getElementById('trenBarChart').getContext('2d');
                new Chart(ctxTren, {
                    type: 'bar',
                    plugins: [emptyDaysHighlightPlugin],
                    data: {
                        labels: periodLabels,
                        datasets: [{
                                label: 'Pengiriman Reguler (Kali)',
                                data: trenRitaseReguler,
                                backgroundColor: 'rgba(13, 110, 253, 0.85)',
                                borderRadius: 4,
                                stack: 'ritase',
                                yAxisID: 'y'
                            },
                            {
                                label: 'Pengiriman Event (Kali)',
                                data: trenRitaseEvent,
                                backgroundColor: 'rgba(255, 193, 7, 0.92)',
                                borderRadius: 4,
                                stack: 'ritase',
                                yAxisID: 'y'
                            },
                            {
                                label: 'Berat Reguler (Kg)',
                                data: trenBeratReguler,
                                backgroundColor: 'rgba(25, 135, 84, 0.85)',
                                borderRadius: 4,
                                stack: 'berat',
                                yAxisID: 'y1'
                            },
                            {
                                label: 'Berat Event (Kg)',
                                data: trenBeratEvent,
                                backgroundColor: 'rgba(253, 126, 20, 0.90)',
                                borderRadius: 4,
                                stack: 'berat',
                                yAxisID: 'y1'
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        scales: {
                            x: {
                                stacked: true,
                                ticks: {
                                    color: function(ctx) {
                                        if (trenIsKosong[ctx.index]) return '#dc3545';
                                        if (trenTpsKosong[ctx.index] && trenTpsKosong[ctx.index].length > 0) return '#b45309';
                                        return '#64748b';
                                    },
                                    font: function(ctx) {
                                        const isMissing = trenIsKosong[ctx.index] || (trenTpsKosong[ctx.index] && trenTpsKosong[ctx.index].length > 0);
                                        return isMissing ? {
                                            weight: 'bold'
                                        } : {
                                            weight: 'normal'
                                        };
                                    }
                                }
                            },
                            y: {
                                type: 'linear',
                                display: true,
                                position: 'left',
                                stacked: true,
                                beginAtZero: true,
                                ticks: {
                                    stepSize: 1
                                },
                                title: {
                                    display: true,
                                    text: 'Pengiriman (Kali)'
                                }
                            },
                            y1: {
                                type: 'linear',
                                display: true,
                                position: 'right',
                                stacked: true,
                                beginAtZero: true,
                                grid: {
                                    drawOnChartArea: false
                                },
                                title: {
                                    display: true,
                                    text: 'Berat (Kg)'
                                }
                            }
                        },
                        plugins: {
                            legend: {
                                position: 'top'
                            },
                            datalabels: {
                                display: function(context) {
                                    return context.dataset.data[context.dataIndex] > 0;
                                },
                                color: '#1e293b',
                                anchor: 'center',
                                align: 'center',
                                font: {
                                    size: 8.5,
                                    weight: 'bold'
                                },
                                formatter: function(value) {
                                    return Number(value).toLocaleString('id-ID');
                                }
                            },
                            tooltip: {
                                callbacks: {
                                    afterBody: function(items) {
                                        if (!items.length) return '';
                                        const idx = items[0].dataIndex;
                                        const missingList = trenTpsKosong[idx] || [];
                                        if (trenIsKosong[idx]) {
                                            return [
                                                '',
                                                '⚠ KOSONG TOTAL (Tidak ada pengiriman):',
                                                ...(missingList.length ? missingList.map(n => ' • ' + n) : [' • Semua TPS3R'])
                                            ];
                                        }
                                        if (missingList.length > 0) {
                                            return [
                                                '',
                                                '⚠ TPS3R yang tidak mengirim:',
                                                ...missingList.map(n => ' • ' + n)
                                            ];
                                        }
                                        return ['', '✓ Semua TPS3R aktif mengirim'];
                                    }
                                }
                            }
                        }
                    }
                });

                // 3. COMPARISON CHART HARIAN ANTAR TPS3R SESUAI FILTER (LABEL ANGKA PERMANEN TANPA HOVER)
                const tpsSeriesList = <?= json_encode($comparison_tps_series) ?>;
                const tpsPalette = [{
                        bg: 'rgba(25, 135, 84, 0.85)',
                        border: '#198754'
                    },
                    {
                        bg: 'rgba(13, 110, 253, 0.85)',
                        border: '#0d6efd'
                    },
                    {
                        bg: 'rgba(255, 193, 7, 0.88)',
                        border: '#d97706'
                    },
                    {
                        bg: 'rgba(220, 53, 69, 0.85)',
                        border: '#dc3545'
                    },
                    {
                        bg: 'rgba(111, 66, 193, 0.85)',
                        border: '#6f42c1'
                    },
                    {
                        bg: 'rgba(13, 202, 240, 0.85)',
                        border: '#0891b2'
                    }
                ];

                const metricTitles = {
                    total: 'Semua Jenis Sampah (Kg)',
                    reguler_kg: 'Kategori: Reguler (Kg)',
                    event_kg: 'Kategori: Event (Kg)',
                    organik: 'Jenis: Organik (Kg)',
                    anorganik: 'Jenis: Anorganik (Kg)',
                    residu: 'Jenis: Residu (Kg)',
                    lainnya: 'Jenis: Lainnya (Kg)'
                };

                function buildComparisonDatasets(metricKey) {
                    return tpsSeriesList.map((tps, idx) => {
                        const color = tpsPalette[idx % tpsPalette.length];
                        return {
                            label: tps.nama_tps,
                            data: tps[metricKey] || [],
                            backgroundColor: color.bg,
                            borderColor: color.border,
                            borderWidth: 1,
                            borderRadius: 4,
                            tpsMeta: tps
                        };
                    });
                }

                const ctxTpsComp = document.getElementById('tpsComparisonChart').getContext('2d');
                const tpsComparisonChart = new Chart(ctxTpsComp, {
                    type: 'bar',
                    plugins: [emptyDaysHighlightPlugin],
                    data: {
                        labels: periodLabels,
                        datasets: buildComparisonDatasets('total')
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        scales: {
                            x: {
                                ticks: {
                                    color: function(ctx) {
                                        if (trenIsKosong[ctx.index]) return '#dc3545';
                                        if (trenTpsKosong[ctx.index] && trenTpsKosong[ctx.index].length > 0) return '#b45309';
                                        return '#64748b';
                                    },
                                    font: function(ctx) {
                                        const isMissing = trenIsKosong[ctx.index] || (trenTpsKosong[ctx.index] && trenTpsKosong[ctx.index].length > 0);
                                        return isMissing ? {
                                            weight: 'bold'
                                        } : {
                                            weight: 'normal'
                                        };
                                    }
                                }
                            },
                            y: {
                                beginAtZero: true,
                                title: {
                                    display: true,
                                    text: 'Berat Sampah (Kg)'
                                }
                            }
                        },
                        plugins: {
                            legend: {
                                position: 'top'
                            },
                            datalabels: {
                                display: function(context) {
                                    return context.dataset.data[context.dataIndex] > 0;
                                },
                                anchor: 'end',
                                align: 'top',
                                offset: -2,
                                rotation: -45,
                                color: '#1e293b',
                                font: {
                                    size: 8.5,
                                    weight: 'bold'
                                },
                                formatter: function(value) {
                                    return Number(value).toLocaleString('id-ID');
                                }
                            },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        const ds = context.dataset;
                                        const idx = context.dataIndex;
                                        const val = Number(context.raw || 0);
                                        if (val === 0) {
                                            return ds.label + ': 0 Kg (Tidak ada pengiriman)';
                                        }
                                        const regKg = ds.tpsMeta.reguler_kg[idx] || 0;
                                        const evtKg = ds.tpsMeta.event_kg[idx] || 0;
                                        const org = ds.tpsMeta.organik[idx] || 0;
                                        const anorg = ds.tpsMeta.anorganik[idx] || 0;
                                        const res = ds.tpsMeta.residu[idx] || 0;
                                        const lain = ds.tpsMeta.lainnya[idx] || 0;
                                        const tot = ds.tpsMeta.total[idx] || 0;
                                        return [
                                            ds.label + ' — Total: ' + tot.toLocaleString('id-ID') + ' Kg',
                                            '   • Kategori -> Reguler: ' + regKg.toLocaleString('id-ID') + ' Kg | Event: ' + evtKg.toLocaleString('id-ID') + ' Kg',
                                            '   • Jenis -> Organik: ' + org.toLocaleString('id-ID') + ' Kg | Anorganik: ' + anorg.toLocaleString('id-ID') + ' Kg',
                                            '   • Jenis -> Residu: ' + res.toLocaleString('id-ID') + ' Kg | Lainnya: ' + lain.toLocaleString('id-ID') + ' Kg'
                                        ];
                                    }
                                }
                            }
                        }
                    }
                });

                function updateComparisonMetric(metricKey) {
                    tpsComparisonChart.data.datasets = buildComparisonDatasets(metricKey);
                    tpsComparisonChart.update();

                    const lbl = document.getElementById('compMetricLabel');
                    if (lbl) {
                        lbl.textContent = metricTitles[metricKey] || 'Semua Jenis Sampah (Kg)';
                    }
                }
            <?php endif; ?>
        <?php endif; ?>
    </script>
</body>

</html>