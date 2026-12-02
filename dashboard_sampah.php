<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/database.php';

$pesan_sukses = $_SESSION['flash_sukses'] ?? '';
$pesan_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);

// ==========================================
// 1. PROSES LOGOUT MANUAL
// ==========================================
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ==========================================
// 2. PROSES LOGIN KHUSUS ROLE TWC (PASSWORD HASH SUPPORT)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $username = trim($_POST['username']);
    $pass     = $_POST['password'];

    try {
        $stmt = $pdo->prepare("SELECT * FROM pma_users_tps WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            // Support password_verify dan fallback plaintext untuk akun lama
            $is_password_valid = password_verify($pass, $user['password']) || ($pass === $user['password']);

            if ($is_password_valid) {
                if ($user['role'] === 'TWC') {
                    $_SESSION['user_id_tps']  = $user['id_user'];
                    $_SESSION['role_tps']     = $user['role'];
                    $_SESSION['nama_petugas'] = $user['nama_petugas'] ?? $user['username'];

                    header("Location: " . $_SERVER['PHP_SELF']);
                    exit;
                } else {
                    $pesan_error = "Akses ditolak! Halaman ini khusus untuk pengurus role TWC.";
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

// ==========================================
// STATUS LOGIN
// ==========================================
$is_logged_in = isset($_SESSION['user_id_tps']) && $_SESSION['role_tps'] === 'TWC';

// JIKA SUDAH LOGIN, JALANKAN LOGIC UTAMA
if ($is_logged_in) {

    // ==========================================
    // 3. PROSES CRUD POST REQUEST
    // ==========================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

        // CRUD MASTER TPS 3R
        if ($_POST['action'] === 'tambah_master_tps') {
            try {
                $stmt = $pdo->prepare("INSERT INTO pma_master_tps (nama_tps, lokasi_tps, contact_person, no_hp, tarif_reguler, tarif_event) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$_POST['nama_tps'], $_POST['lokasi_tps'], $_POST['contact_person'], $_POST['no_hp'], $_POST['tarif_reguler'], $_POST['tarif_event']]);
                $_SESSION['flash_sukses'] = "Data Master TPS 3R baru berhasil ditambahkan!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal tambah Master TPS 3R: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=master_tps");
            exit;
        } elseif ($_POST['action'] === 'edit_master_tps') {
            try {
                $stmt = $pdo->prepare("UPDATE pma_master_tps SET nama_tps=?, lokasi_tps=?, contact_person=?, no_hp=?, tarif_reguler=?, tarif_event=? WHERE id_tps=?");
                $stmt->execute([$_POST['nama_tps'], $_POST['lokasi_tps'], $_POST['contact_person'], $_POST['no_hp'], $_POST['tarif_reguler'], $_POST['tarif_event'], $_POST['id_tps']]);
                $_SESSION['flash_sukses'] = "Data Master TPS 3R berhasil diupdate!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal edit Master TPS 3R: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=master_tps");
            exit;
        } elseif ($_POST['action'] === 'hapus_master_tps') {
            try {
                $stmt = $pdo->prepare("DELETE FROM pma_master_tps WHERE id_tps=?");
                $stmt->execute([$_POST['id_tps']]);
                $_SESSION['flash_sukses'] = "Master TPS 3R berhasil dihapus!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal hapus Master TPS 3R: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=master_tps");
            exit;
        }

        // CRUD USER TPS 3R (WITH HASHED PASSWORD)
        elseif ($_POST['action'] === 'tambah_user') {
            try {
                $hashed_pass = password_hash($_POST['password'], PASSWORD_DEFAULT);
                $role_input  = $_POST['role'] ?? 'petugas input';

                // JIKA ROLE DLH ATAU TWC, ID_TPS DISET NULL
                $id_tps = in_array($role_input, ['DLH', 'TWC']) ? null : (!empty($_POST['id_tps']) ? $_POST['id_tps'] : null);

                $stmt = $pdo->prepare("INSERT INTO pma_users_tps (id_tps, username, password, nama_petugas, role) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$id_tps, $_POST['username'], $hashed_pass, $_POST['nama_petugas'], $role_input]);
                $_SESSION['flash_sukses'] = "User baru berhasil ditambahkan!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal tambah user: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=users");
            exit;
        } elseif ($_POST['action'] === 'edit_user') {
            try {
                $id_user      = $_POST['id_user'];
                $username     = $_POST['username'];
                $nama_petugas = $_POST['nama_petugas'];
                $role_input   = $_POST['role'] ?? 'petugas input';
                $pass_input   = trim($_POST['password'] ?? '');

                // JIKA ROLE DLH ATAU TWC, ID_TPS DISET NULL
                $id_tps = in_array($role_input, ['DLH', 'TWC']) ? null : (!empty($_POST['id_tps']) ? $_POST['id_tps'] : null);

                if (!empty($pass_input)) {
                    $hashed_pass = password_hash($pass_input, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE pma_users_tps SET id_tps=?, username=?, password=?, nama_petugas=?, role=? WHERE id_user=?");
                    $stmt->execute([$id_tps, $username, $hashed_pass, $nama_petugas, $role_input, $id_user]);
                } else {
                    $stmt = $pdo->prepare("UPDATE pma_users_tps SET id_tps=?, username=?, nama_petugas=?, role=? WHERE id_user=?");
                    $stmt->execute([$id_tps, $username, $nama_petugas, $role_input, $id_user]);
                }

                $_SESSION['flash_sukses'] = "Data User berhasil diupdate!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal edit user: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=users");
            exit;
        } elseif ($_POST['action'] === 'hapus_user') {
            try {
                $stmt = $pdo->prepare("DELETE FROM pma_users_tps WHERE id_user=?");
                $stmt->execute([$_POST['id_user']]);
                $_SESSION['flash_sukses'] = "User TPS 3R berhasil dihapus!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal hapus user: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=users");
            exit;
        }

        // UPDATE REMINDER
        elseif ($_POST['action'] === 'update_reminder') {
            try {
                $stmt = $pdo->prepare("UPDATE pma_settings SET key_value=? WHERE key_name='reminder_text'");
                $stmt->execute([$_POST['reminder_text']]);
                $_SESSION['flash_sukses'] = "Teks reminder berhasil diupdate!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal update reminder: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=dashboard");
            exit;
        }

        // EDIT SAMPAH (TERMASUK JUMLAH ARMADA)
        elseif ($_POST['action'] === 'edit_sampah') {
            try {
                $asal_sampah   = $_POST['asal_sampah'];
                $jumlah_armada = ($asal_sampah === 'event') ? max(1, intval($_POST['jumlah_armada'] ?? 1)) : 1;
                $organik       = floatval($_POST['berat_organik']);
                $anorganik     = floatval($_POST['berat_anorganik']);
                $residu        = floatval($_POST['berat_residu']);
                $lainnya       = floatval($_POST['berat_lainnya']);

                $stmt = $pdo->prepare("UPDATE pma_sampah SET id_tps=?, asal_sampah=?, jumlah_armada=?, berat_organik=?, berat_anorganik=?, berat_residu=?, berat_lainnya=?, masukan=? WHERE id=?");
                $stmt->execute([$_POST['id_tps'], $asal_sampah, $jumlah_armada, $organik, $anorganik, $residu, $lainnya, $_POST['masukan'], $_POST['id_sampah']]);
                $_SESSION['flash_sukses'] = "Data Sampah berhasil diupdate!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal edit sampah: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=dashboard");
            exit;
        } elseif ($_POST['action'] === 'hapus_sampah') {
            try {
                $stmt_foto = $pdo->prepare("SELECT bukti_foto FROM pma_sampah WHERE id=?");
                $stmt_foto->execute([$_POST['id_sampah']]);
                $foto = $stmt_foto->fetchColumn();
                if ($foto && file_exists("uploads_tps/" . $foto)) {
                    unlink("uploads_tps/" . $foto);
                }

                $stmt = $pdo->prepare("DELETE FROM pma_sampah WHERE id=?");
                $stmt->execute([$_POST['id_sampah']]);
                $_SESSION['flash_sukses'] = "Data Sampah berhasil dihapus!";
            } catch (PDOException $e) {
                $_SESSION['flash_error'] = "Gagal hapus sampah: " . $e->getMessage();
            }
            header("Location: " . $_SERVER['PHP_SELF'] . "?tab=dashboard");
            exit;
        }
    }

    // ==========================================
    // 4. QUERY UTAMA & AMBIL DATA DASHBOARD
    // ==========================================
    $stmt_master = $pdo->query("SELECT * FROM pma_master_tps ORDER BY nama_tps ASC");
    $data_master_tps = $stmt_master->fetchAll(PDO::FETCH_ASSOC);

    // Ambil seluruh user untuk Manajemen Tab Users
    $stmt_users = $pdo->query("SELECT u.*, t.nama_tps FROM pma_users_tps u LEFT JOIN pma_master_tps t ON u.id_tps = t.id_tps ORDER BY u.id_user DESC");
    $data_users = $stmt_users->fetchAll(PDO::FETCH_ASSOC);

    // KHUSUS DROPDOWN FILTER: HANYA AMBIL USER DENGAN ROLE 'petugas input' ATAU 'petugas_lapangan'
    $stmt_petugas_input = $pdo->query("SELECT * FROM pma_users_tps WHERE role = 'petugas input' OR role = 'petugas_lapangan' ORDER BY nama_petugas ASC");
    $data_petugas_input = $stmt_petugas_input->fetchAll(PDO::FETCH_ASSOC);

    $f_mulai    = $_GET['tgl_mulai'] ?? '';
    $f_akhir    = $_GET['tgl_akhir'] ?? '';
    $f_bulan    = isset($_GET['bulan']) ? $_GET['bulan'] : date('n');
    $f_tahun    = isset($_GET['tahun']) ? $_GET['tahun'] : date('Y');
    $f_tps      = $_GET['filter_tps'] ?? '';
    $f_user     = $_GET['filter_user'] ?? '';
    $f_kategori = $_GET['filter_kategori'] ?? '';

    $sql_sampah = "SELECT s.*, t.nama_tps, t.lokasi_tps, t.tarif_reguler, t.tarif_event, u.nama_petugas, u.role AS role_user 
                   FROM pma_sampah s 
                   JOIN pma_master_tps t ON s.id_tps = t.id_tps 
                   LEFT JOIN pma_users_tps u ON s.user_id = u.id_user 
                   WHERE 1=1";
    $params = [];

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
    if (!empty($f_tps)) {
        $sql_sampah .= " AND s.id_tps = ?";
        $params[] = $f_tps;
    }
    if (!empty($f_user)) {
        $sql_sampah .= " AND s.user_id = ?";
        $params[] = $f_user;
    }
    if (!empty($f_kategori)) {
        $sql_sampah .= " AND s.asal_sampah = ?";
        $params[] = $f_kategori;
    }

    $sql_sampah .= " ORDER BY s.created_at DESC";
    $stmt_sampah = $pdo->prepare($sql_sampah);
    $stmt_sampah->execute($params);
    $data_sampah = $stmt_sampah->fetchAll(PDO::FETCH_ASSOC);

    // ========================================================
    // KALKULASI KPI BERAT, BIAYA, PENGIRIMAN & DATA CHART
    // ========================================================
    $tot_org     = array_sum(array_column($data_sampah, 'berat_organik'));
    $tot_anorg   = array_sum(array_column($data_sampah, 'berat_anorganik'));
    $tot_residu  = array_sum(array_column($data_sampah, 'berat_residu'));
    $tot_lainnya = array_sum(array_column($data_sampah, 'berat_lainnya'));
    $tot_keseluruhan = $tot_org + $tot_anorg + $tot_residu + $tot_lainnya;

    $tot_biaya_reguler   = 0;
    $tot_biaya_event     = 0;
    $tot_biaya_semua     = 0;
    $reguler_billed_keys = [];

    $tot_pengiriman     = count($data_sampah);
    $tot_armada_reguler = 0;
    $tot_armada_event   = 0;
    $tot_armada_all     = 0;
    $tren_map           = [];
    $tps_comparison_map = [];

    // Inisialisasi seluruh master TPS agar TPS dengan 0 pengiriman tetap terlihat perbandingannya
    if (!empty($data_master_tps)) {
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

    $data_sampah_asc = array_reverse($data_sampah);
    $is_grouped_by_month = empty($f_bulan) && empty($f_mulai) && empty($f_akhir);

    foreach ($data_sampah_asc as $row) {
        $t_kg      = floatval($row['berat_organik']) + floatval($row['berat_anorganik']) + floatval($row['berat_residu']) + floatval($row['berat_lainnya']);
        $armada    = max(1, intval($row['jumlah_armada'] ?? 1));
        $tarif_reg = floatval($row['tarif_reguler'] ?? 400000);
        $tarif_evt = floatval($row['tarif_event'] ?? 500000);

        $tot_armada_all += $armada;

        // 1. Kalkulasi Biaya & Armada (Reguler vs Event)
        if ($row['asal_sampah'] === 'reguler') {
            $tot_armada_reguler += $armada;

            $ym_key = $row['id_tps'] . '_' . date('Y-m', strtotime($row['created_at']));
            if (!isset($reguler_billed_keys[$ym_key])) {
                $biaya_reg = (isset($row['total_biaya']) && floatval($row['total_biaya']) > 0)
                    ? floatval($row['total_biaya'])
                    : $tarif_reg;
                $tot_biaya_reguler += $biaya_reg;
                $reguler_billed_keys[$ym_key] = true;
            }
        } else {
            $tot_armada_event += $armada;

            $biaya_row = (isset($row['total_biaya']) && floatval($row['total_biaya']) > 0)
                ? floatval($row['total_biaya'])
                : ($tarif_evt * $armada);
            $tot_biaya_event += $biaya_row;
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

    $tot_biaya_semua = $tot_biaya_reguler + $tot_biaya_event;

    // Siapkan Array JSON untuk Chart.js
    $chart_tren_labels = array_column($tren_map, 'label');
    $chart_tren_ritase = array_column($tren_map, 'ritase');
    $chart_tren_berat  = array_column($tren_map, 'berat');

    $chart_tps_labels    = array_column($tps_comparison_map, 'nama_tps');
    $chart_tps_organik   = array_column($tps_comparison_map, 'organik');
    $chart_tps_anorganik = array_column($tps_comparison_map, 'anorganik');
    $chart_tps_residu    = array_column($tps_comparison_map, 'residu');
    $chart_tps_lainnya   = array_column($tps_comparison_map, 'lainnya');


    // ================= EXPORT EXCEL FORMAL =================
    if (isset($_GET['action']) && $_GET['action'] === 'export_excel') {
        header("Content-Type: application/vnd-ms-excel");
        header("Content-Disposition: attachment; filename=Laporan_Pengiriman_Sampah_TPS3R_" . date('Ymd_His') . ".xls");
        header("Pragma: no-cache");
        header("Expires: 0");

        echo "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>
        <head>
            <meta http-equiv='Content-Type' content='text/html; charset=utf-8'>
            <style>
                .title { font-size: 16pt; font-weight: bold; text-align: center; font-family: Calibri, sans-serif; }
                .subtitle { font-size: 11pt; font-style: italic; text-align: center; font-family: Calibri, sans-serif; }
                .th-header { background-color: #1F4E79; color: #FFFFFF; font-weight: bold; text-align: center; border: 0.5pt solid #000000; font-family: Calibri, sans-serif; }
                .td-cell { border: 0.5pt solid #000000; font-family: Calibri, sans-serif; font-size: 10pt; }
                .td-center { border: 0.5pt solid #000000; text-align: center; font-family: Calibri, sans-serif; font-size: 10pt; }
                .td-right { border: 0.5pt solid #000000; text-align: right; font-family: Calibri, sans-serif; font-size: 10pt; }
                .tf-footer { background-color: #D9E1F2; font-weight: bold; border: 0.5pt solid #000000; font-family: Calibri, sans-serif; font-size: 10pt; }
            </style>
        </head>
        <body>
            <table>
                <tr><td colspan='13' class='title'>LAPORAN REKAPITULASI PENGIRIMAN SAMPAH TPS 3R</td></tr>
                <tr><td colspan='13' class='subtitle'>Tanggal Cetak: " . date('d/m/Y H:i') . " WIB</td></tr>
                <tr><td colspan='13'></td></tr>
                <thead>
                    <tr>
                        <th class='th-header'>No</th>
                        <th class='th-header'>Tanggal & Waktu</th>
                        <th class='th-header'>Nama TPS 3R</th>
                        <th class='th-header'>Lokasi TPS 3R</th>
                        <th class='th-header'>Petugas Input</th>
                        <th class='th-header'>Kategori</th>
                        <th class='th-header'>Jumlah Armada</th>
                        <th class='th-header'>Organik (Kg)</th>
                        <th class='th-header'>Anorganik (Kg)</th>
                        <th class='th-header'>Residu (Kg)</th>
                        <th class='th-header'>Lainnya (Kg)</th>
                        <th class='th-header'>Total Berat (Kg)</th>
                        <th class='th-header'>Biaya Pengiriman (Rp)</th>
                    </tr>
                </thead>
                <tbody>";

        $no = 1;
        $tot_org_exp = $tot_anorg_exp = $tot_res_exp = $tot_lain_exp = $tot_berat_exp = 0;

        foreach ($data_sampah as $row) {
            $total_kg = $row['berat_organik'] + $row['berat_anorganik'] + $row['berat_residu'] + $row['berat_lainnya'];
            $armada   = max(1, intval($row['jumlah_armada'] ?? 1));

            $tot_org_exp   += $row['berat_organik'];
            $tot_anorg_exp += $row['berat_anorganik'];
            $tot_res_exp   += $row['berat_residu'];
            $tot_lain_exp  += $row['berat_lainnya'];
            $tot_berat_exp += $total_kg;

            $biaya_text = ($row['asal_sampah'] === 'event')
                ? "Rp " . number_format($armada * floatval($row['tarif_event'] ?? 500000), 0, ',', '.')
                : "Flat Bulanan";

            echo "<tr>";
            echo "<td class='td-center'>" . $no++ . "</td>";
            echo "<td class='td-center'>" . date('d/m/Y H:i', strtotime($row['created_at'])) . "</td>";
            echo "<td class='td-cell'>" . htmlspecialchars($row['nama_tps'] ?? '') . "</td>";
            echo "<td class='td-cell'>" . htmlspecialchars($row['lokasi_tps'] ?? '') . "</td>";
            echo "<td class='td-cell'>" . htmlspecialchars($row['nama_petugas'] ?? '') . "</td>";
            echo "<td class='td-center'>" . ucfirst($row['asal_sampah']) . "</td>";
            echo "<td class='td-center'>" . $armada . "</td>";
            echo "<td class='td-right'>" . number_format($row['berat_organik'], 2, ',', '.') . "</td>";
            echo "<td class='td-right'>" . number_format($row['berat_anorganik'], 2, ',', '.') . "</td>";
            echo "<td class='td-right'>" . number_format($row['berat_residu'], 2, ',', '.') . "</td>";
            echo "<td class='td-right'>" . number_format($row['berat_lainnya'], 2, ',', '.') . "</td>";
            echo "<td class='td-right'>" . number_format($total_kg, 2, ',', '.') . "</td>";
            echo "<td class='td-center'>" . $biaya_text . "</td>";
            echo "</tr>";
        }

        echo "
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan='7' class='tf-footer' style='text-align: right;'>TOTAL KESELURUHAN BIAYA (EVENT + REGULER BULANAN)</td>
                        <td class='tf-footer' style='text-align: right;'>" . number_format($tot_org_exp, 2, ',', '.') . "</td>
                        <td class='tf-footer' style='text-align: right;'>" . number_format($tot_anorg_exp, 2, ',', '.') . "</td>
                        <td class='tf-footer' style='text-align: right;'>" . number_format($tot_res_exp, 2, ',', '.') . "</td>
                        <td class='tf-footer' style='text-align: right;'>" . number_format($tot_lain_exp, 2, ',', '.') . "</td>
                        <td class='tf-footer' style='text-align: right;'>" . number_format($tot_berat_exp, 2, ',', '.') . "</td>
                        <td class='tf-footer' style='text-align: right;'>Rp " . number_format($tot_biaya_semua, 0, ',', '.') . "</td>
                    </tr>
                </tfoot>
            </table>
        </body>
        </html>";
        exit;
    }

    $stmt_rem = $pdo->query("SELECT key_value FROM pma_settings WHERE key_name = 'reminder_text'");
    $reminder_text = $stmt_rem->fetchColumn();

    $active_tab = $_GET['tab'] ?? 'dashboard';
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - TPS 3R Terpadu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f4f6f9;
            color: #333;
        }

        .card-custom {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.04);
            border: none;
            margin-bottom: 20px;
        }

        .nav-tabs .nav-link {
            font-weight: 600;
            color: #6c757d;
            border: none;
            padding: 12px 20px;
        }

        .nav-tabs .nav-link.active {
            color: #0d6efd;
            border-bottom: 3px solid #0d6efd;
            background: transparent;
        }

        .table th {
            background-color: #f8f9fa;
            font-size: 0.85rem;
            text-transform: uppercase;
        }

        .table td {
            vertical-align: middle;
            font-size: 0.9rem;
        }

        .foto-thumb {
            width: 50px;
            height: 50px;
            object-fit: cover;
            border-radius: 8px;
            cursor: pointer;
            border: 1px solid #ddd;
            transition: transform 0.2s;
        }

        .foto-thumb:hover {
            transform: scale(1.08);
        }

        .header-logo {
            max-height: 55px;
            width: auto;
            object-fit: contain;
        }
    </style>
</head>

<body class="pb-5">

    <?php if (!$is_logged_in): ?>
        <!-- ================= HALAMAN LOGIN ================= -->
        <nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm mb-4">
            <div class="container-fluid px-4">
                <a class="navbar-brand fw-bold d-flex align-items-center" href="#">
                    <i class="fa-solid fa-user-shield fs-4 me-2"></i> Dashboard Admin TPS 3R - TWC
                </a>
            </div>
        </nav>

        <div class="container-fluid px-4">
            <?php if (!empty($pesan_error)): ?>
                <div class="row justify-content-center">
                    <div class="col-12 col-sm-8 col-md-5 col-lg-4">
                        <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-sm" role="alert">
                            <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= $pesan_error ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="row justify-content-center py-4">
                <div class="col-12 col-sm-8 col-md-5 col-lg-4">
                    <div class="card card-custom p-4 shadow-lg border-0">
                        <div class="text-center mb-4">
                            <div class="d-inline-flex align-items-center justify-content-center bg-primary text-white rounded-circle mb-2" style="width: 55px; height: 55px;">
                                <i class="fa-solid fa-user-lock fs-3"></i>
                            </div>
                            <h5 class="fw-bold text-dark m-0">Login Admin TWC</h5>
                            <span class="text-muted small">Silakan login untuk kelola Master TPS 3R</span>
                        </div>
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="login">
                            <div class="mb-3">
                                <label class="form-label fw-semibold small text-secondary">Username</label>
                                <input type="text" name="username" class="form-control" placeholder="Username TWC" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-semibold small text-secondary">Password</label>
                                <input type="password" name="password" class="form-control" placeholder="••••••••" required>
                            </div>
                            <button type="submit" class="btn btn-primary w-100 py-2 fw-bold"><i class="fa-solid fa-right-to-bracket me-2"></i>Masuk Dashboard</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <?php else: ?>
        <!-- ================= HEADER DENGAN 2 LOGO PERUSAHAAN (KIRI & KANAN) ================= -->
        <div class="bg-white border-bottom shadow-sm px-4 py-3 mb-3">
            <div class="d-flex justify-content-between align-items-center">
                <!-- LOGO PERUSAHAAN KIRI -->
                <div class="d-flex align-items-center gap-3">
                    <img src="img/injourney.png" alt="Logo Perusahaan Kiri" class="header-logo" onerror="this.onerror=null; this.src='https://via.placeholder.com/150x50?text=Logo+Kiri';">
                    <div>
                        <h5 class="fw-bold m-0 text-primary">Sistem Monitoring TPS 3R</h5>
                        <small class="text-muted fw-semibold">PT Taman Wisata Candi Borobudur, Prambanan & Ratu Boko</small>
                    </div>
                </div>

                <!-- LOGO PERUSAHAAN KANAN & LOGOUT -->
                <div class="d-flex align-items-center gap-3">
                    <div class="text-end d-none d-md-block">
                        <span class="small text-muted fw-bold d-block"><i class="fa-solid fa-circle-user me-1"></i> <?= htmlspecialchars($_SESSION['nama_petugas'] ?? '') ?> (TWC)</span>
                        <a href="?logout=1" class="text-danger small fw-bold text-decoration-none"><i class="fa-solid fa-power-off me-1"></i> Logout</a>
                    </div>
                    <img src="img/Prambanan.png" alt="Logo Perusahaan Kanan" class="header-logo" onerror="this.onerror=null; this.src='https://via.placeholder.com/150x50?text=Logo+Kanan';">
                </div>
            </div>
        </div>

        <div class="container-fluid px-4 py-2">

            <?php if (!empty($pesan_sukses)): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert"><i class="fa-solid fa-check-circle me-2"></i><?= $pesan_sukses ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>
            <?php if (!empty($pesan_error)): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert"><i class="fa-solid fa-triangle-exclamation me-2"></i><?= $pesan_error ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <ul class="nav nav-tabs mb-4 mt-2 border-0 border-bottom" id="adminTabs" role="tablist">
                <li class="nav-item">
                    <a class="nav-link <?= $active_tab == 'dashboard' ? 'active' : '' ?>" href="?tab=dashboard"><i class="fa-solid fa-chart-pie me-2"></i>Data Pengiriman Sampah</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $active_tab == 'master_tps' ? 'active' : '' ?>" href="?tab=master_tps"><i class="fa-solid fa-map-location-dot me-2"></i>Master Lokasi & Tarif TPS 3R</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $active_tab == 'users' ? 'active' : '' ?>" href="?tab=users"><i class="fa-solid fa-users-gear me-2"></i>Akun User TPS 3R</a>
                </li>
            </ul>

            <div class="tab-content">
                <!-- ================= TAB 1: DASHBOARD ================= -->
                <div class="tab-pane fade <?= $active_tab == 'dashboard' ? 'show active' : '' ?>" id="dashboard">

                    <!-- KPI Cards -->
                    <div class="row g-3 mb-4 row-cols-2 row-cols-md-3 row-cols-xl-6">
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-primary h-100"><small class="text-muted fw-bold">TOTAL SAMPAH</small>
                                <h3 class="fw-bold mb-0 text-dark fs-5"><?= number_format($tot_keseluruhan, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                            </div>
                        </div>
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-success h-100"><small class="text-muted fw-bold">ORGANIK</small>
                                <h3 class="fw-bold mb-0 text-success fs-5"><?= number_format($tot_org, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                            </div>
                        </div>
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-warning h-100"><small class="text-muted fw-bold">ANORGANIK</small>
                                <h3 class="fw-bold mb-0 text-warning fs-5"><?= number_format($tot_anorg, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                            </div>
                        </div>
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-danger h-100"><small class="text-muted fw-bold">RESIDU</small>
                                <h3 class="fw-bold mb-0 text-danger fs-5"><?= number_format($tot_residu, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                            </div>
                        </div>
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-secondary h-100"><small class="text-muted fw-bold">LAINNYA</small>
                                <h3 class="fw-bold mb-0 text-secondary fs-5"><?= number_format($tot_lainnya, 2, ',', '.') ?> <small class="fs-6 fw-normal">Kg</small></h3>
                            </div>
                        </div>
                        <div class="col">
                            <div class="card card-custom p-3 border-start border-4 border-info h-100 bg-info-subtle" title="Event (Per Armada) + Reguler (Flat Bulanan)">
                                <small class="text-dark fw-bold">TOTAL BIAYA</small>
                                <h3 class="fw-bold mb-0 text-primary fs-6">Rp <?= number_format($tot_biaya_semua, 0, ',', '.') ?></h3>
                            </div>
                        </div>
                    </div>

                    <!-- KPI TAMBAHAN RINGKASAN PENGIRIMAN & ARMADA -->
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
                            <div class="card card-custom p-3 border-start border-4 border-dark h-100 m-0 d-flex flex-row align-items-center justify-content-between">
                                <div>
                                    <small class="text-muted fw-bold d-block text-uppercase">Total Pengiriman (<?= htmlspecialchars($periode_label) ?>)</small>
                                    <h3 class="fw-bold mb-0 text-dark fs-4 mt-1">
                                        <?= number_format($tot_pengiriman, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Pengiriman (<?= number_format($tot_armada_all, 0, ',', '.') ?> Armada)</small>
                                    </h3>
                                    <small class="text-muted" style="font-size: 0.78rem;">Reguler: <?= number_format($tot_armada_reguler, 0, ',', '.') ?> Armada &bull; Event: <?= number_format($tot_armada_event, 0, ',', '.') ?> Armada</small>
                                </div>
                                <div class="bg-dark-subtle text-dark rounded-circle d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; flex-shrink: 0;">
                                    <i class="fa-solid fa-truck-fast fs-4"></i>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card card-custom p-3 border-start border-4 border-primary h-100 m-0 d-flex flex-row align-items-center justify-content-between">
                                <div>
                                    <small class="text-muted fw-bold d-block text-uppercase">Rincian Biaya (<?= htmlspecialchars($periode_label) ?>)</small>
                                    <h3 class="fw-bold mb-0 text-primary fs-4 mt-1">Rp <?= number_format($tot_biaya_semua, 0, ',', '.') ?></h3>
                                    <small class="text-muted" style="font-size: 0.78rem;">Reguler: Rp <?= number_format($tot_biaya_reguler, 0, ',', '.') ?> &bull; Event: Rp <?= number_format($tot_biaya_event, 0, ',', '.') ?></small>
                                </div>
                                <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; flex-shrink: 0;">
                                    <i class="fa-solid fa-money-bill-wave fs-4"></i>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- FORM REMINDER PETUGAS -->
                    <div class="row g-3 mb-4">
                        <div class="col-12">
                            <div class="card card-custom p-3 border-start border-4 border-info bg-light">
                                <h6 class="fw-bold mb-2"><i class="fa-solid fa-bell text-warning me-1"></i> Teks Pengingat Petugas TPS 3R (Global)</h6>
                                <form method="POST" action="" class="row g-2 align-items-end">
                                    <input type="hidden" name="action" value="update_reminder">
                                    <div class="col-md-10">
                                        <input type="text" name="reminder_text" class="form-control form-control-sm" value="<?= htmlspecialchars($reminder_text ?? '') ?>" placeholder="Tulis instruksi/pengingat untuk petugas lapangan...">
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn btn-sm btn-info text-white w-100 fw-bold"><i class="fa-solid fa-paper-plane me-1"></i> Update Reminder</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- FILTER DATA OTOMATIS (AUTO-SUBMIT ONCHANGE) & CHART -->
                    <div class="row g-3 mb-4">
                        <div class="col-xl-8 col-lg-7">
                            <div class="card card-custom p-3 h-100">
                                <h6 class="fw-bold mb-3"><i class="fa-solid fa-filter text-primary me-2"></i>Filter Data Sampah (Otomatis)</h6>
                                <form method="GET" action="" class="row g-3 align-items-end">
                                    <input type="hidden" name="tab" value="dashboard">

                                    <div class="col-md-3">
                                        <label class="form-label small fw-bold">Tgl Mulai</label>
                                        <input type="date" name="tgl_mulai" class="form-control form-control-sm" value="<?= $f_mulai ?>" onchange="this.form.submit()">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-bold">Tgl Akhir</label>
                                        <input type="date" name="tgl_akhir" class="form-control form-control-sm" value="<?= $f_akhir ?>" onchange="this.form.submit()">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold">Bulan</label>
                                        <select name="bulan" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua --</option>
                                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                                <option value="<?= $m ?>" <?= $f_bulan == $m ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 10)) ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold">Tahun</label>
                                        <select name="tahun" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua --</option>
                                            <?php for ($y = date('Y'); $y >= 2024; $y--): ?>
                                                <option value="<?= $y ?>" <?= $f_tahun == $y ? 'selected' : '' ?>><?= $y ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold">Pilih TPS 3R</label>
                                        <select name="filter_tps" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua TPS 3R --</option>
                                            <?php foreach ($data_master_tps as $t): ?>
                                                <option value="<?= $t['id_tps'] ?>" <?= $f_tps == $t['id_tps'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nama_tps'] ?? '') ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <!-- FILTER PETUGAS INPUT KHUSUS ROLE PETUGAS INPUT / LAPANGAN -->
                                    <div class="col-md-4 mt-2">
                                        <label class="form-label small fw-bold">Pilih Petugas Input</label>
                                        <select name="filter_user" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua Petugas Input --</option>
                                            <?php foreach ($data_petugas_input as $u): ?>
                                                <option value="<?= $u['id_user'] ?>" <?= $f_user == $u['id_user'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($u['nama_petugas'] ?? $u['username']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <!-- FILTER KATEGORI SAMPAH (REGULER / EVENT) -->
                                    <div class="col-md-3 mt-2">
                                        <label class="form-label small fw-bold">Kategori Sampah</label>
                                        <select name="filter_kategori" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">-- Semua Kategori --</option>
                                            <option value="reguler" <?= $f_kategori === 'reguler' ? 'selected' : '' ?>>Reguler</option>
                                            <option value="event" <?= $f_kategori === 'event' ? 'selected' : '' ?>>Event</option>
                                        </select>
                                    </div>

                                    <div class="col-md-5 mt-2 d-flex justify-content-end gap-2 flex-wrap">
                                        <a href="?tab=dashboard" class="btn btn-outline-secondary btn-sm">
                                            <i class="fa-solid fa-rotate-right"></i> Reset Filter
                                        </a>

                                        <a href="?<?= http_build_query(array_merge($_GET, ['action' => 'export_excel'])) ?>" class="btn btn-success btn-sm">
                                            <i class="fa-solid fa-file-excel me-1"></i> Cetak Excel Formal
                                        </a>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <div class="col-xl-4 col-lg-5">
                            <div class="card card-custom p-4 h-100 d-flex flex-column justify-content-center align-items-center">
                                <h6 class="fw-bold mb-3 w-100 text-center">Komposisi Sampah Masuk</h6>
                                <canvas id="pieChart" style="max-height: 220px;"></canvas>
                            </div>
                        </div>
                    </div>

                    <!-- GRAFIK ANALITIK TAMBAHAN: TREN PENGIRIMAN & PERBANDINGAN KINERJA TPS3R -->
                    <div class="row g-3 mb-4">
                        <div class="col-lg-6">
                            <div class="card card-custom p-4 h-100 m-0">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold m-0"><i class="fa-solid fa-chart-column text-primary me-2"></i>Tren Pengiriman Sampah</h6>
                                    <span class="badge bg-primary-subtle text-primary"><?= $is_grouped_by_month ? 'Per Bulan' : 'Per Tanggal' ?></span>
                                </div>
                                <div style="position: relative; height: 260px; width: 100%;">
                                    <canvas id="trenBarChart"></canvas>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <div class="card card-custom p-4 h-100 m-0">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold m-0"><i class="fa-solid fa-scale-balanced text-success me-2"></i>Comparison Chart Kinerja TPS3R (Kg)</h6>
                                    <span class="badge bg-success-subtle text-success">Komposisi per TPS</span>
                                </div>
                                <div style="position: relative; height: 260px; width: 100%;">
                                    <canvas id="tpsComparisonChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- TABEL LOG PENGIRIMAN -->
                    <div class="card card-custom p-3">
                        <h5 class="fw-bold mb-3"><i class="fa-solid fa-table-list text-primary me-2"></i>Log Pengiriman TPS 3R</h5>
                        <div class="table-responsive">
                            <table class="table table-hover table-bordered align-middle">
                                <thead>
                                    <tr>
                                        <th class="text-center">No</th>
                                        <th>Tanggal & Waktu</th>
                                        <th>Nama TPS 3R</th>
                                        <th class="text-center">Kategori</th>
                                        <th class="text-center">Armada</th>
                                        <th class="text-center">Organik</th>
                                        <th class="text-center">Anorganik</th>
                                        <th class="text-center">Residu</th>
                                        <th class="text-center">Lainnya</th>
                                        <th class="text-center">Total Berat</th>
                                        <th class="text-center">Biaya Pengiriman</th>
                                        <th class="text-center">Bukti Foto</th>
                                        <th class="text-center">Aksi</th>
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
                                            $armada = max(1, intval($row['jumlah_armada'] ?? 1));
                                        ?>
                                            <tr>
                                                <td class="text-center"><?= $no++ ?></td>
                                                <td><?= date('d/m/Y H:i', strtotime($row['created_at'])) ?></td>
                                                <td>
                                                    <div class="fw-bold text-primary"><?= htmlspecialchars($row['nama_tps'] ?? '') ?></div>
                                                    <small class="text-muted"><i class="fa-solid fa-user me-1"></i><?= htmlspecialchars($row['nama_petugas'] ?? '-') ?> (<?= htmlspecialchars($row['role_user'] ?? '-') ?>)</small>
                                                </td>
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

                                                <!-- BIAYA PENGIRIMAN: EVENT BERDASARKAN ARMADA, REGULER FLAT BULANAN -->
                                                <td class="text-center">
                                                    <?php if ($row['asal_sampah'] === 'event'): ?>
                                                        <span class="fw-bold text-primary">Rp <?= number_format($armada * floatval($row['tarif_event'] ?? 500000), 0, ',', '.') ?></span>
                                                    <?php else: ?>
                                                        <span class="badge bg-secondary" title="Tarif reguler dibayar flat per bulan Rp <?= number_format($row['tarif_reguler'], 0, ',', '.') ?>">Flat Bulanan</span>
                                                    <?php endif; ?>
                                                </td>

                                                <td class="text-center">
                                                    <?php if (!empty($row['bukti_foto'])): ?>
                                                        <img src="uploads_tps/<?= $row['bukti_foto'] ?>" class="foto-thumb" data-bs-toggle="modal" data-bs-target="#modalFoto<?= $row['id'] ?>" title="Klik untuk lihat foto besar">
                                                    <?php else: ?>
                                                        <span class="badge bg-secondary">No Image</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <button class="btn btn-sm btn-info text-white mb-1" data-bs-toggle="modal" data-bs-target="#editSampah<?= $row['id'] ?>"><i class="fa-solid fa-pen-to-square"></i> Edit</button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin menghapus data ini secara permanen?');">
                                                        <input type="hidden" name="action" value="hapus_sampah">
                                                        <input type="hidden" name="id_sampah" value="<?= $row['id'] ?>">
                                                        <button class="btn btn-sm btn-danger mb-1"><i class="fa-solid fa-trash"></i> Hapus</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- MODAL POP-UP FOTO BUKTI -->
                    <?php foreach ($data_sampah as $row): ?>
                        <?php if (!empty($row['bukti_foto'])): ?>
                            <div class="modal fade" id="modalFoto<?= $row['id'] ?>" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-centered modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header bg-dark text-white">
                                            <h6 class="modal-title"><i class="fa-solid fa-image me-2"></i>Bukti Pengiriman - <?= htmlspecialchars($row['nama_tps'] ?? '') ?> (<?= date('d/m/Y H:i', strtotime($row['created_at'])) ?>)</h6>
                                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body text-center p-2 bg-light">
                                            <img src="uploads_tps/<?= $row['bukti_foto'] ?>" class="img-fluid rounded shadow" style="max-height: 75vh; object-fit: contain;">
                                        </div>
                                        <div class="modal-footer py-2">
                                            <span class="small text-muted me-auto"><i class="fa-solid fa-comment me-1"></i> Catatan: <?= htmlspecialchars($row['masukan'] ?? '-') ?></span>
                                            <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <!-- MODAL EDIT SAMPAH -->
                    <?php if (!empty($data_sampah)): ?>
                        <?php foreach ($data_sampah as $row): ?>
                            <div class="modal fade" id="editSampah<?= $row['id'] ?>" tabindex="-1">
                                <div class="modal-dialog modal-lg">
                                    <form method="POST" class="modal-content">
                                        <div class="modal-header bg-info text-white">
                                            <h5 class="modal-title"><i class="fa-solid fa-pen-to-square me-2"></i>Edit Data Sampah (ID: <?= $row['id'] ?>)</h5>
                                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body p-4">
                                            <input type="hidden" name="action" value="edit_sampah">
                                            <input type="hidden" name="id_sampah" value="<?= $row['id'] ?>">

                                            <div class="row mb-3 g-3">
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold">Sumber TPS 3R</label>
                                                    <select name="id_tps" class="form-select">
                                                        <?php foreach ($data_master_tps as $t): ?>
                                                            <option value="<?= $t['id_tps'] ?>" <?= $row['id_tps'] == $t['id_tps'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nama_tps'] ?? '') ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold">Asal Sampah</label>
                                                    <select name="asal_sampah" class="form-select" onchange="toggleArmadaAdmin(this.value, 'box_armada_admin_<?= $row['id'] ?>')">
                                                        <option value="reguler" <?= $row['asal_sampah'] == 'reguler' ? 'selected' : '' ?>>Reguler</option>
                                                        <option value="event" <?= $row['asal_sampah'] == 'event' ? 'selected' : '' ?>>Event</option>
                                                    </select>
                                                </div>
                                            </div>

                                            <!-- INPUT ARMADA DALAM MODAL ADMIN -->
                                            <div class="mb-3" id="box_armada_admin_<?= $row['id'] ?>" style="display: <?= $row['asal_sampah'] === 'event' ? 'block' : 'none' ?>;">
                                                <label class="form-label fw-bold text-primary"><i class="fa-solid fa-truck-moving me-1"></i> Jumlah Armada</label>
                                                <input type="number" min="1" name="jumlah_armada" class="form-control" value="<?= intval($row['jumlah_armada'] ?? 1) ?>">
                                            </div>

                                            <div class="row g-3 mb-3">
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold text-success">Organik (Kg)</label>
                                                    <input type="number" step="0.01" name="berat_organik" class="form-control form-control-lg" value="<?= htmlspecialchars($row['berat_organik']) ?>" required>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold text-warning">Anorganik (Kg)</label>
                                                    <input type="number" step="0.01" name="berat_anorganik" class="form-control form-control-lg" value="<?= htmlspecialchars($row['berat_anorganik']) ?>" required>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold text-danger">Residu (Kg)</label>
                                                    <input type="number" step="0.01" name="berat_residu" class="form-control form-control-lg" value="<?= htmlspecialchars($row['berat_residu']) ?>" required>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label fw-bold text-secondary">Lainnya (Kg)</label>
                                                    <input type="number" step="0.01" name="berat_lainnya" class="form-control form-control-lg" value="<?= htmlspecialchars($row['berat_lainnya']) ?>" required>
                                                </div>
                                            </div>

                                            <div class="mb-3">
                                                <label class="form-label fw-bold">Masukan / Catatan</label>
                                                <textarea name="masukan" class="form-control" rows="3"><?= htmlspecialchars($row['masukan'] ?? '') ?></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                                            <button type="submit" class="btn btn-info text-white"><i class="fa-solid fa-save me-1"></i> Simpan Perubahan</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- ================= TAB 2: MASTER LOKASI & TARIF TPS 3R ================= -->
                <div class="tab-pane fade <?= $active_tab == 'master_tps' ? 'show active' : '' ?>" id="master_tps">
                    <div class="card card-custom p-4">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <h5 class="fw-bold m-0"><i class="fa-solid fa-map-location-dot me-2 text-primary"></i>Daftar Master Lokasi & Tarif TPS 3R</h5>
                            <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modalAddMasterTPS"><i class="fa-solid fa-plus me-1"></i> Tambah Master TPS 3R</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover table-bordered align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th class="text-center">ID TPS 3R</th>
                                        <th>Nama Titik TPS 3R</th>
                                        <th>Alamat / Lokasi Lengkap</th>
                                        <th>Contact Person</th>
                                        <th>No HP / WA</th>
                                        <th class="text-center">Tarif Reguler (Rp/Bln)</th>
                                        <th class="text-center">Tarif Event (Rp/Armada)</th>
                                        <th class="text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data_master_tps)): ?>
                                        <tr>
                                            <td colspan="8" class="text-center text-muted">Belum ada data Master TPS 3R</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($data_master_tps as $tps): ?>
                                            <tr>
                                                <td class="text-center fw-bold"><?= $tps['id_tps'] ?></td>
                                                <td class="fw-bold text-dark"><?= htmlspecialchars($tps['nama_tps'] ?? '') ?></td>
                                                <td><?= htmlspecialchars($tps['lokasi_tps'] ?? '') ?></td>
                                                <td><?= htmlspecialchars($tps['contact_person'] ?? '-') ?></td>
                                                <td><?= htmlspecialchars($tps['no_hp'] ?? '-') ?></td>
                                                <td class="text-center fw-bold text-success">Rp <?= number_format($tps['tarif_reguler'] ?? 400000, 0, ',', '.') ?></td>
                                                <td class="text-center fw-bold text-warning">Rp <?= number_format($tps['tarif_event'] ?? 500000, 0, ',', '.') ?></td>
                                                <td class="text-center">
                                                    <button class="btn btn-sm btn-primary py-1 px-2" data-bs-toggle="modal" data-bs-target="#editMasterTPS<?= $tps['id_tps'] ?>"><i class="fa-solid fa-pen"></i> Edit</button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Hapus Master TPS 3R ini? Seluruh akun user terkait akan ikut terhapus!');">
                                                        <input type="hidden" name="action" value="hapus_master_tps">
                                                        <input type="hidden" name="id_tps" value="<?= $tps['id_tps'] ?>">
                                                        <button class="btn btn-sm btn-danger py-1 px-2"><i class="fa-solid fa-trash"></i> Hapus</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- MODAL EDIT MASTER TPS 3R & TARIF -->
                    <?php foreach ($data_master_tps as $tps): ?>
                        <div class="modal fade" id="editMasterTPS<?= $tps['id_tps'] ?>" tabindex="-1">
                            <div class="modal-dialog">
                                <form method="POST" class="modal-content">
                                    <div class="modal-header bg-primary text-white">
                                        <h5 class="modal-title"><i class="fa-solid fa-pen me-2"></i>Edit Master Lokasi & Tarif TPS 3R</h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-4 row g-3">
                                        <input type="hidden" name="action" value="edit_master_tps">
                                        <input type="hidden" name="id_tps" value="<?= $tps['id_tps'] ?>">

                                        <div class="col-12">
                                            <label class="form-label fw-bold">Nama TPS 3R</label>
                                            <input type="text" name="nama_tps" class="form-control" value="<?= htmlspecialchars($tps['nama_tps'] ?? '') ?>" required>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Detail Lokasi / Alamat Lengkap</label>
                                            <textarea name="lokasi_tps" class="form-control" rows="2"><?= htmlspecialchars($tps['lokasi_tps'] ?? '') ?></textarea>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold">Contact Person</label>
                                            <input type="text" name="contact_person" class="form-control" value="<?= htmlspecialchars($tps['contact_person'] ?? '') ?>">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold">No HP / WhatsApp</label>
                                            <input type="text" name="no_hp" class="form-control" value="<?= htmlspecialchars($tps['no_hp'] ?? '') ?>">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold text-success">Tarif Reguler (Rp/Bln)</label>
                                            <input type="number" step="0.01" name="tarif_reguler" class="form-control" value="<?= $tps['tarif_reguler'] ?? 400000 ?>" required>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold text-warning">Tarif Event (Rp/Armada)</label>
                                            <input type="number" step="0.01" name="tarif_event" class="form-control" value="<?= $tps['tarif_event'] ?? 500000 ?>" required>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save me-1"></i> Update TPS 3R</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- ================= TAB 3: AKUN USER TPS 3R ================= -->
                <div class="tab-pane fade <?= $active_tab == 'users' ? 'show active' : '' ?>" id="users">
                    <div class="card card-custom p-4">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <h5 class="fw-bold m-0"><i class="fa-solid fa-users me-2 text-primary"></i>Daftar Akun Pengguna TPS 3R</h5>
                            <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modalAddUser"><i class="fa-solid fa-user-plus me-1"></i> Tambah Akun TPS 3R</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover table-bordered align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th class="text-center">ID</th>
                                        <th>Username Login</th>
                                        <th>Nama Petugas</th>
                                        <th>Role Hak Akses</th>
                                        <th>Ditugaskan di TPS 3R</th>
                                        <th class="text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data_users)): ?>
                                        <tr>
                                            <td colspan="6" class="text-center text-muted">Belum ada data User Petugas TPS 3R</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($data_users as $user): ?>
                                            <tr>
                                                <td class="text-center"><?= $user['id_user'] ?></td>
                                                <td class="fw-bold text-dark"><?= htmlspecialchars($user['username'] ?? '') ?></td>
                                                <td><?= htmlspecialchars($user['nama_petugas'] ?? '-') ?></td>
                                                <td><span class="badge bg-info text-dark"><?= htmlspecialchars($user['role'] ?? 'petugas_lapangan') ?></span></td>
                                                <td>
                                                    <span class="badge bg-primary">
                                                        <?= empty($user['id_tps']) ? 'Pusat / Instansi (Tanpa TPS)' : htmlspecialchars($user['nama_tps'] ?? 'Pusat/Instansi') ?>
                                                    </span>
                                                </td>
                                                <td class="text-center">
                                                    <button class="btn btn-sm btn-primary py-1 px-2" data-bs-toggle="modal" data-bs-target="#editUser<?= $user['id_user'] ?>"><i class="fa-solid fa-pen"></i> Edit</button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Hapus User ini?');">
                                                        <input type="hidden" name="action" value="hapus_user">
                                                        <input type="hidden" name="id_user" value="<?= $user['id_user'] ?>">
                                                        <button class="btn btn-sm btn-danger py-1 px-2"><i class="fa-solid fa-trash"></i> Hapus</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- MODAL EDIT USER -->
                    <?php foreach ($data_users as $user): ?>
                        <div class="modal fade" id="editUser<?= $user['id_user'] ?>" tabindex="-1">
                            <div class="modal-dialog">
                                <form method="POST" class="modal-content">
                                    <div class="modal-header bg-primary text-white">
                                        <h5 class="modal-title"><i class="fa-solid fa-user-pen me-2"></i>Edit Akun Petugas TPS 3R</h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-4 row g-3">
                                        <input type="hidden" name="action" value="edit_user">
                                        <input type="hidden" name="id_user" value="<?= $user['id_user'] ?>">

                                        <div class="col-12">
                                            <label class="form-label fw-bold">Pilih Master TPS 3R</label>
                                            <select name="id_tps" class="form-select">
                                                <option value="">-- Pusat / Instansi (Tanpa TPS) --</option>
                                                <?php foreach ($data_master_tps as $t): ?>
                                                    <option value="<?= $t['id_tps'] ?>" <?= $user['id_tps'] == $t['id_tps'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nama_tps'] ?? '') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold">Username</label>
                                            <input type="text" name="username" class="form-control" value="<?= htmlspecialchars($user['username'] ?? '') ?>" required>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label fw-bold">Role Hak Akses</label>
                                            <select name="role" class="form-select" required>
                                                <option value="petugas input" <?= ($user['role'] ?? '') === 'petugas input' ? 'selected' : '' ?>>petugas input</option>
                                                <option value="TPS3R" <?= ($user['role'] ?? '') === 'TPS3R' ? 'selected' : '' ?>>TPS3R</option>
                                                <option value="TWC" <?= ($user['role'] ?? '') === 'TWC' ? 'selected' : '' ?>>TWC</option>
                                                <option value="DLH" <?= ($user['role'] ?? '') === 'DLH' ? 'selected' : '' ?>>DLH</option>
                                            </select>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Password Login</label>
                                            <input type="password" name="password" class="form-control" placeholder="Kosongkan jika tidak ingin mengubah password">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Nama Petugas / Penanggung Jawab</label>
                                            <input type="text" name="nama_petugas" class="form-control" value="<?= htmlspecialchars($user['nama_petugas'] ?? '') ?>">
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save me-1"></i> Update Akun</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

            </div>
        </div>

        <!-- MODAL TAMBAH MASTER TPS 3R BARU -->
        <div class="modal fade" id="modalAddMasterTPS" tabindex="-1">
            <div class="modal-dialog">
                <form method="POST" class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title"><i class="fa-solid fa-map-pin me-2"></i>Registrasi Master TPS 3R Baru</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4 row g-3">
                        <input type="hidden" name="action" value="tambah_master_tps">

                        <div class="col-12">
                            <label class="form-label fw-bold">Nama TPS 3R</label>
                            <input type="text" name="nama_tps" class="form-control" placeholder="Contoh: TPS 3R Candi Ratu Boko" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Detail Lokasi / Alamat Lengkap</label>
                            <textarea name="lokasi_tps" class="form-control" rows="2" placeholder="Masukkan alamat lengkap TPS 3R"></textarea>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold">Contact Person</label>
                            <input type="text" name="contact_person" class="form-control" placeholder="Nama pengurus TPS 3R">
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold">No HP / WA</label>
                            <input type="text" name="no_hp" class="form-control" placeholder="08xxxxxxxxxx">
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold text-success">Tarif Reguler (Rp/Bln)</label>
                            <input type="number" step="0.01" name="tarif_reguler" class="form-control" value="400000" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold text-warning">Tarif Event (Rp/Armada)</label>
                            <input type="number" step="0.01" name="tarif_event" class="form-control" value="500000" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-success"><i class="fa-solid fa-save me-1"></i> Simpan Lokasi</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL TAMBAH USER BARU -->
        <div class="modal fade" id="modalAddUser" tabindex="-1">
            <div class="modal-dialog">
                <form method="POST" class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title"><i class="fa-solid fa-user-plus me-2"></i>Registrasi Akun TPS 3R Baru</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4 row g-3">
                        <input type="hidden" name="action" value="tambah_user">

                        <div class="col-12">
                            <label class="form-label fw-bold">Pilih Master TPS 3R</label>
                            <select name="id_tps" id="tps_tambah" class="form-select" required>
                                <option value="" disabled selected>-- Pilih Lokasi TPS 3R --</option>
                                <?php foreach ($data_master_tps as $t): ?>
                                    <option value="<?= $t['id_tps'] ?>"><?= htmlspecialchars($t['nama_tps'] ?? '') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold">Username</label>
                            <input type="text" name="username" class="form-control" placeholder="Contoh: bugisan_admin" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold">Role Hak Akses</label>
                            <select name="role" id="role_tambah" class="form-select" onchange="handleRoleChange('role_tambah', 'tps_tambah')" required>
                                <option value="petugas input" selected>petugas input</option>
                                <option value="TPS3R">TPS3R</option>
                                <option value="TWC">TWC</option>
                                <option value="DLH">DLH</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Password Login</label>
                            <input type="password" name="password" class="form-control" placeholder="Buat password untuk login" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold">Nama Petugas</label>
                            <input type="text" name="nama_petugas" class="form-control" placeholder="Nama pengurus/petugas TPS 3R">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-success"><i class="fa-solid fa-save me-1"></i> Simpan Pendaftaran</button>
                    </div>
                </form>
            </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            function toggleArmadaAdmin(val, targetId) {
                const box = document.getElementById(targetId);
                if (!box) return;
                if (val === 'event') {
                    box.style.display = 'block';
                } else {
                    box.style.display = 'none';
                }
            }

            const ctxPie = document.getElementById('pieChart').getContext('2d');
            new Chart(ctxPie, {
                type: 'doughnut',
                data: {
                    labels: ['Organik (Kg)', 'Anorganik (Kg)', 'Residu (Kg)', 'Lainnya (Kg)'],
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
                        }
                    }
                }
            });

            // BAR CHART TREN PENGIRIMAN
            const ctxTren = document.getElementById('trenBarChart').getContext('2d');
            new Chart(ctxTren, {
                type: 'bar',
                data: {
                    labels: <?= json_encode($chart_tren_labels) ?>,
                    datasets: [{
                            label: 'Jumlah Pengiriman (Ritase)',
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

            // COMPARISON CHART KINERJA TPS3R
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
        </script>
    <?php endif; ?>
    <script>
        function handleRoleChange(roleSelectId, tpsSelectId) {
            const roleSelect = document.getElementById(roleSelectId);
            const tpsSelect = document.getElementById(tpsSelectId);
            if (!roleSelect || !tpsSelect) return;

            const role = roleSelect.value;
            if (role === 'DLH' || role === 'TWC') {
                tpsSelect.value = "";
                tpsSelect.disabled = true;
                tpsSelect.removeAttribute('required');
            } else {
                tpsSelect.disabled = false;
                tpsSelect.setAttribute('required', 'required');
            }
        }
    </script>
</body>

</html>
