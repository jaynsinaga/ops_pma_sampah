<?php
// WAJIB ADA DI BARIS PALING ATAS SEBELUM KODE APAPUN
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

// ==========================================
// 1. KONEKSI DATABASE
// ==========================================
require_once __DIR__ . '/database.php';

$pesan_sukses = $_SESSION['flash_sukses'] ?? '';
$pesan_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);

// ==========================================
// 2. FUNGSI KOMPRESI GAMBAR (PHP GD FALLBACK)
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

                $_SESSION['flash_sukses'] = "Data pengiriman sampah berhasil ditambahkan!";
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
    try {
        $stmt_rem = $pdo->query("SELECT key_value FROM pma_settings WHERE key_name = 'reminder_text'");
        $reminder_text = $stmt_rem->fetchColumn();
    } catch (PDOException $e) {
        $reminder_text = '';
    }

    $data_master_tps = [];
    $data_user_petugas = [];

    if (in_array($user_role, ['DLH', 'TWC'])) {
        $stmt_master = $pdo->query("SELECT * FROM pma_master_tps ORDER BY nama_tps ASC");
        $data_master_tps = $stmt_master->fetchAll(PDO::FETCH_ASSOC);

        $stmt_petugas = $pdo->query("SELECT id_user, nama_petugas, username FROM pma_users_tps WHERE role IN ('petugas input', 'petugas_lapangan') ORDER BY nama_petugas ASC");
        $data_user_petugas = $stmt_petugas->fetchAll(PDO::FETCH_ASSOC);
    }

    $f_mulai    = $_GET['tgl_mulai'] ?? '';
    $f_akhir    = $_GET['tgl_akhir'] ?? '';

    $f_bulan    = isset($_GET['bulan']) ? $_GET['bulan'] : date('n');
    $f_tahun    = isset($_GET['tahun']) ? $_GET['tahun'] : date('Y');

    $f_tps      = $_GET['filter_tps'] ?? '';
    $f_petugas  = $_GET['filter_petugas'] ?? '';
    $f_kategori = $_GET['filter_kategori'] ?? '';

    // Ambil juga kolom tarif_reguler dan tarif_event dari pma_master_tps
    $sql_sampah = "SELECT s.*, t.nama_tps, t.tarif_reguler, t.tarif_event, u.nama_petugas, u.username AS username_petugas
                   FROM pma_sampah s 
                   JOIN pma_master_tps t ON s.id_tps = t.id_tps 
                   LEFT JOIN pma_users_tps u ON s.user_id = u.id_user
                   WHERE 1=1";
    $params = [];

    if (in_array($user_role, ['petugas input', 'petugas_lapangan', 'TPS3R'])) {
        $sql_sampah .= " AND s.id_tps = ?";
        $params[] = $_SESSION['id_tps'];
    } elseif (in_array($user_role, ['DLH', 'TWC'])) {
        if (!empty($f_tps)) {
            $sql_sampah .= " AND s.id_tps = ?";
            $params[] = $f_tps;
        }
        if (!empty($f_petugas)) {
            $sql_sampah .= " AND s.user_id = ?";
            $params[] = $f_petugas;
        }
    }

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

    // ================= EXPORT PDF =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_pdf' && in_array($user_role, ['TPS3R', 'TWC'])) {
        $jenis = $_GET['jenis'] ?? 'reguler';

        $filtered_data = array_filter($data_sampah, function ($item) use ($jenis) {
            return $item['asal_sampah'] === $jenis;
        });

        $data_sampah_invoice = [];
        $reguler_billed_pdf = [];
        foreach ($filtered_data as $row) {
            $tarif_reg = floatval($row['tarif_reguler'] ?? 0);
            $tarif_evt = floatval($row['tarif_event'] ?? 0);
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
                if (!isset($row['total_biaya']) || floatval($row['total_biaya']) <= 0) {
                    $row['total_biaya'] = $tarif_evt * $armada;
                }
            }
            $data_sampah_invoice[] = $row;
        }

        include 'template_invoice_tps.php';
        exit;
    }

    // ================= EXPORT EXCEL =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_excel' && in_array($user_role, ['TPS3R', 'DLH', 'TWC'])) {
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

    // Kalkulasi KPI Cards Standar
    $tot_org     = array_sum(array_column($data_sampah, 'berat_organik'));
    $tot_anorg   = array_sum(array_column($data_sampah, 'berat_anorganik'));
    $tot_residu  = array_sum(array_column($data_sampah, 'berat_residu'));
    $tot_lainnya = array_sum(array_column($data_sampah, 'berat_lainnya'));
    $tot_keseluruhan = $tot_org + $tot_anorg + $tot_residu + $tot_lainnya;

    // ========================================================
    // KALKULASI KHUSUS USER DLH (KPI BIAYA, PENGIRIMAN & CHART)
    // ========================================================
    $dlh_biaya_reguler    = 0;
    $dlh_biaya_event      = 0;
    $dlh_total_biaya      = 0;
    $dlh_total_pengiriman = count($data_sampah);
    $dlh_armada_reguler   = 0;
    $dlh_armada_event     = 0;
    $dlh_total_armada     = 0;
    $reguler_billed_keys  = [];

    $tren_map             = [];
    $tps_comparison_map   = [];

    // Inisialisasi seluruh master TPS agar TPS dengan 0 pengiriman tetap terlihat perbandingannya
    if ($user_role === 'DLH' && !empty($data_master_tps)) {
        foreach ($data_master_tps as $m_tps) {
            if (!empty($f_tps) && $m_tps['id_tps'] != $f_tps) continue;
            $tps_comparison_map[$m_tps['id_tps']] = [
                'nama_tps'  => $m_tps['nama_tps'],
                'organik'   => 0,
                'anorganik' => 0,
                'residu'    => 0,
                'lainnya'   => 0,
                'total_kg'  => 0,
                'ritase'    => 0
            ];
        }
    }

    // Urutkan data kronologis (ASC) sementara untuk penyusunan tren chart
    $data_sampah_asc = array_reverse($data_sampah);
    $is_grouped_by_month = empty($f_bulan) && empty($f_mulai) && empty($f_akhir);

    foreach ($data_sampah_asc as $row) {
        $t_kg      = floatval($row['berat_organik']) + floatval($row['berat_anorganik']) + floatval($row['berat_residu']) + floatval($row['berat_lainnya']);
        $armada    = max(1, intval($row['jumlah_armada'] ?? 1));
        $tarif_reg = floatval($row['tarif_reguler'] ?? 0);
        $tarif_evt = floatval($row['tarif_event'] ?? 0);

        $dlh_total_armada += $armada;

        // 1. Kalkulasi Total Biaya & Rincian Armada (Reguler vs Event)
        if ($row['asal_sampah'] === 'reguler') {
            $dlh_armada_reguler += $armada;

            $ym_key = $row['id_tps'] . '_' . date('Y-m', strtotime($row['created_at']));
            if (!isset($reguler_billed_keys[$ym_key])) {
                $biaya_reg = (isset($row['total_biaya']) && floatval($row['total_biaya']) > 0)
                    ? floatval($row['total_biaya'])
                    : $tarif_reg;
                $dlh_biaya_reguler += $biaya_reg;
                $reguler_billed_keys[$ym_key] = true;
            }
        } else {
            $dlh_armada_event += $armada;

            $biaya_row = (isset($row['total_biaya']) && floatval($row['total_biaya']) > 0)
                ? floatval($row['total_biaya'])
                : ($tarif_evt * $armada);
            $dlh_biaya_event += $biaya_row;
        }

        // 2. Aggregasi Data Tren Pengiriman (Bar Chart)
        if ($is_grouped_by_month) {
            $t_key   = date('Y-m', strtotime($row['created_at']));
            $t_label = date('M Y', strtotime($row['created_at']));
        } else {
            $t_key   = date('Y-m-d', strtotime($row['created_at']));
            $t_label = date('d M', strtotime($row['created_at']));
        }

        if (!isset($tren_map[$t_key])) {
            $tren_map[$t_key] = [
                'label'  => $t_label,
                'ritase' => 0,
                'berat'  => 0
            ];
        }
        $tren_map[$t_key]['ritase'] += 1;
        $tren_map[$t_key]['berat']  += $t_kg;

        // 3. Aggregasi Kinerja TPS3R (Comparison Chart)
        $id_tps_row = $row['id_tps'];
        if (!isset($tps_comparison_map[$id_tps_row])) {
            $tps_comparison_map[$id_tps_row] = [
                'nama_tps'  => $row['nama_tps'],
                'organik'   => 0,
                'anorganik' => 0,
                'residu'    => 0,
                'lainnya'   => 0,
                'total_kg'  => 0,
                'ritase'    => 0
            ];
        }
        $tps_comparison_map[$id_tps_row]['organik']   += floatval($row['berat_organik']);
        $tps_comparison_map[$id_tps_row]['anorganik'] += floatval($row['berat_anorganik']);
        $tps_comparison_map[$id_tps_row]['residu']    += floatval($row['berat_residu']);
        $tps_comparison_map[$id_tps_row]['lainnya']   += floatval($row['berat_lainnya']);
        $tps_comparison_map[$id_tps_row]['total_kg']  += $t_kg;
        $tps_comparison_map[$id_tps_row]['ritase']    += 1;
    }

    $dlh_total_biaya = $dlh_biaya_reguler + $dlh_biaya_event;

    // Siapkan Array JSON untuk Chart.js
    $chart_tren_labels = array_column($tren_map, 'label');
    $chart_tren_ritase = array_column($tren_map, 'ritase');
    $chart_tren_berat  = array_column($tren_map, 'berat');

    $chart_tps_labels    = array_column($tps_comparison_map, 'nama_tps');
    $chart_tps_organik   = array_column($tps_comparison_map, 'organik');
    $chart_tps_anorganik = array_column($tps_comparison_map, 'anorganik');
    $chart_tps_residu    = array_column($tps_comparison_map, 'residu');
    $chart_tps_lainnya   = array_column($tps_comparison_map, 'lainnya');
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
                    <a href="?logout=1" class="btn btn-sm btn-light text-danger fw-bold me-1"><i class="fa-solid fa-power-off me-1"></i> Keluar</a>
                <?php endif; ?>

                <img src="img/Prambanan.png" alt="Prambanan" class="header-logo-img" onerror="this.style.display='none';">
            </div>
        </div>
    </nav>

    <div class="container-fluid px-4">

        <?php if (!empty($pesan_sukses)): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-3 shadow-sm mb-4" role="alert">
                <i class="fa-solid fa-circle-check me-2"></i> <?= $pesan_sukses ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($pesan_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-sm mb-4" role="alert">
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
                <div class="alert alert-warning border-warning border-2 d-flex align-items-center mb-4 rounded-3" role="alert">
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

            <!-- KPI TAMBAHAN KHUSUS USER DLH (RINCIAN ESTIMASI BIAYA & TOTAL PENGIRIMAN) -->
            <?php if ($user_role === 'DLH'): ?>
                <?php
                // Label periode dinamis sesuai filter aktif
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
                    <div class="col-xl-5 col-lg-6">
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
                        <div class="col-12">
                            <div class="app-card">
                                <h6 class="fw-bold mb-3"><i class="fa-solid fa-filter text-primary me-2"></i>Filter Data Sampah</h6>
                                <form method="GET" action="" class="row g-2 align-items-end">

                                    <?php if (in_array($user_role, ['DLH', 'TWC'])): ?>
                                        <div class="col-md-3">
                                            <label class="form-label small fw-bold">Berdasarkan Petugas Input</label>
                                            <select name="filter_petugas" class="form-select form-select-sm" onchange="this.form.submit()">
                                                <option value="">-- Semua Petugas Input --</option>
                                                <?php foreach ($data_user_petugas as $p): ?>
                                                    <option value="<?= $p['id_user'] ?>" <?= $f_petugas == $p['id_user'] ? 'selected' : '' ?>><?= htmlspecialchars($p['nama_petugas']) ?> (<?= htmlspecialchars($p['username']) ?>)</option>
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

                                        <?php if (in_array($user_role, ['TPS3R', 'DLH', 'TWC'])): ?>
                                            <div class="ms-auto d-flex gap-2 flex-wrap">
                                                <?php if ($user_role !== 'DLH'): ?>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_pdf', 'jenis' => 'reguler'])) ?>" target="_blank" class="btn btn-danger btn-sm"><i class="fa-solid fa-file-pdf me-1"></i> Cetak Reguler</a>
                                                    <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_pdf', 'jenis' => 'event'])) ?>" target="_blank" class="btn btn-outline-danger btn-sm"><i class="fa-solid fa-file-pdf me-1"></i> Cetak Event</a>
                                                <?php endif; ?>
                                                <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_excel'])) ?>" class="btn btn-success btn-sm"><i class="fa-solid fa-file-excel me-1"></i> Cetak Excel</a>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <?php if ($user_role === 'DLH'): ?>
                            <!-- GRID CHART KHUSUS USER DLH -->
                            <div class="col-lg-4">
                                <div class="app-card h-100 m-0 d-flex flex-column justify-content-center align-items-center">
                                    <h6 class="fw-bold mb-2 text-center w-100">Komposisi Sampah Masuk</h6>
                                    <div style="position: relative; height: 240px; width: 100%;">
                                        <canvas id="pieChart"></canvas>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-8">
                                <div class="app-card h-100 m-0 d-flex flex-column justify-content-center">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="fw-bold m-0"><i class="fa-solid fa-chart-column text-primary me-2"></i>Tren Pengiriman Sampah</h6>
                                        <span class="badge bg-primary-subtle text-primary"><?= $is_grouped_by_month ? 'Per Bulan' : 'Per Tanggal' ?></span>
                                    </div>
                                    <div style="position: relative; height: 240px; width: 100%;">
                                        <canvas id="trenBarChart"></canvas>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12 mt-3">
                                <div class="app-card m-0">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="fw-bold m-0"><i class="fa-solid fa-scale-balanced text-success me-2"></i>Comparison Chart Kinerja TPS3R (Kg)</h6>
                                        <span class="badge bg-success-subtle text-success">Komposisi per TPS</span>
                                    </div>
                                    <div style="position: relative; height: 280px; width: 100%;">
                                        <canvas id="tpsComparisonChart"></canvas>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- CHART DEFAULT UNTUK ROLE SELAIN DLH -->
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
                                <th class="text-center">Bukti Foto</th>

                                <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                                    <th class="text-center" style="min-width: 90px;">Aksi</th>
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
                                    $tot_kg = $row['berat_organik'] + $row['berat_anorganik'] + $row['berat_residu'] + $row['berat_lainnya'];
                                    $armada = intval($row['jumlah_armada'] ?? 1);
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

                                        <td class="text-center">
                                            <?php if (!empty($row['bukti_foto'])): ?>
                                                <img src="uploads_tps/<?= $row['bukti_foto'] ?>" class="foto-thumb" data-bs-toggle="modal" data-bs-target="#modalFoto<?= $row['id'] ?>" title="Klik untuk pratinjau foto">
                                            <?php else: ?>
                                                <span class="badge bg-secondary">No Image</span>
                                            <?php endif; ?>
                                        </td>

                                        <?php if (in_array($user_role, ['petugas input', 'petugas_lapangan'])): ?>
                                            <td class="text-center">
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

            <!-- POP-UP MODAL PRATINJAU FOTO & MODAL EDIT SAMPAH -->
            <?php foreach ($data_sampah as $row): ?>
                <?php if (!empty($row['bukti_foto'])): ?>
                    <div class="modal fade" id="modalFoto<?= $row['id'] ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <div class="modal-header bg-dark text-white py-2">
                                    <h6 class="modal-title small"><i class="fa-solid fa-image me-2"></i>Bukti Pengiriman - <?= htmlspecialchars($row['nama_tps']) ?></h6>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body text-center p-2 bg-light">
                                    <img src="uploads_tps/<?= $row['bukti_foto'] ?>" class="img-fluid rounded shadow-sm" style="max-height: 70vh; object-fit: contain;">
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
                    <div class="modal fade" id="modalEditSampah<?= $row['id'] ?>" tabindex="-1" aria-hidden="true">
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
        function toggleArmadaInput(val, targetId) {
            const box = document.getElementById(targetId);
            if (!box) return;
            if (val === 'event') {
                box.style.display = 'block';
            } else {
                box.style.display = 'none';
            }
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

            // 1. PIE / DOUGHNUT CHART KOMPOSISI SAMPAH
            const ctxPie = document.getElementById('pieChart').getContext('2d');
            new Chart(ctxPie, {
                type: 'doughnut',
                data: {
                    labels: ['Organik', 'Anorganik', 'Residu', 'Lainnya'],
                    datasets: [{
                        data: [<?= $tot_org ?>, <?= $tot_anorg ?>, <?= $tot_residu ?>, <?= $tot_lainnya ?>],
                        backgroundColor: ['#198754', '#ffc107', '#dc3545', '#6c757d'],
                        borderWidth: 0,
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

            <?php if ($user_role === 'DLH'): ?>
                // 2. BAR CHART TREN PENGIRIMAN (DLH)
                const ctxTren = document.getElementById('trenBarChart').getContext('2d');
                new Chart(ctxTren, {
                    type: 'bar',
                    data: {
                        labels: <?= json_encode($chart_tren_labels) ?>,
                        datasets: [{
                                label: 'Jumlah Pengiriman ',
                                data: <?= json_encode($chart_tren_ritase) ?>,
                                backgroundColor: 'rgba(13, 110, 253, 0.8)',
                                borderRadius: 6,
                                yAxisID: 'y'
                            },
                            {
                                label: 'Total Berat (Kg)',
                                data: <?= json_encode($chart_tren_berat) ?>,
                                backgroundColor: 'rgba(25, 135, 84, 0.8)',
                                borderRadius: 6,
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
                            y: {
                                type: 'linear',
                                display: true,
                                position: 'left',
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
                            }
                        }
                    }
                });

                // 3. COMPARISON CHART KINERJA TPS3R (DLH)
                const ctxTpsComp = document.getElementById('tpsComparisonChart').getContext('2d');
                new Chart(ctxTpsComp, {
                    type: 'bar',
                    data: {
                        labels: <?= json_encode($chart_tps_labels) ?>,
                        datasets: [{
                                label: 'Organik (Kg)',
                                data: <?= json_encode($chart_tps_organik) ?>,
                                backgroundColor: '#198754',
                                borderRadius: 4
                            },
                            {
                                label: 'Anorganik (Kg)',
                                data: <?= json_encode($chart_tps_anorganik) ?>,
                                backgroundColor: '#ffc107',
                                borderRadius: 4
                            },
                            {
                                label: 'Residu (Kg)',
                                data: <?= json_encode($chart_tps_residu) ?>,
                                backgroundColor: '#dc3545',
                                borderRadius: 4
                            },
                            {
                                label: 'Lainnya (Kg)',
                                data: <?= json_encode($chart_tps_lainnya) ?>,
                                backgroundColor: '#6c757d',
                                borderRadius: 4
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
                                stacked: false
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
                            tooltip: {
                                callbacks: {
                                    footer: function(tooltipItems) {
                                        let total = 0;
                                        tooltipItems.forEach(item => {
                                            total += item.parsed.y;
                                        });
                                        return 'Total TPS: ' + total.toLocaleString('id-ID') + ' Kg';
                                    }
                                }
                            }
                        }
                    }
                });
            <?php endif; ?>
        <?php endif; ?>
    </script>
</body>

</html>
