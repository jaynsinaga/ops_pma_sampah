<?php
// template_kwitansi_tps.php
// File ini di-include oleh dashboard_sampah.php saat aksi export/cetak kwitansi dipanggil

if (!isset($data_sampah_kwitansi)) {
    die("Akses langsung tidak diizinkan.");
}

$f_bulan_nama = !empty($f_bulan) ? date('F', mktime(0, 0, 0, $f_bulan, 10)) : 'Semua Bulan';
$f_tahun_nama = !empty($f_tahun) ? $f_tahun : 'Semua Tahun';

// Fungsi untuk membuat teks terbilang rupiah (Fix Deprecated PHP 8.1+)
if (!function_exists('terbilang')) {
    function terbilang($angka)
    {
        $angka = (int) round(abs($angka));
        $baca = array("", "satu", "dua", "tiga", "empat", "lima", "enam", "tujuh", "delapan", "sembilan", "sepuluh", "sebelas");
        $terbilang = "";

        if ($angka < 12) {
            $terbilang = " " . $baca[$angka];
        } else if ($angka < 20) {
            $terbilang = terbilang($angka - 10) . " belas";
        } else if ($angka < 100) {
            $terbilang = terbilang((int)($angka / 10)) . " puluh" . terbilang($angka % 10);
        } else if ($angka < 200) {
            $terbilang = " seratus" . terbilang($angka - 100);
        } else if ($angka < 1000) {
            $terbilang = terbilang((int)($angka / 100)) . " ratus" . terbilang($angka % 100);
        } else if ($angka < 2000) {
            $terbilang = " seribu" . terbilang($angka - 1000);
        } else if ($angka < 1000000) {
            $terbilang = terbilang((int)($angka / 1000)) . " ribu" . terbilang($angka % 1000);
        } else if ($angka < 1000000000) {
            $terbilang = terbilang((int)($angka / 1000000)) . " juta" . terbilang($angka % 1000000);
        }
        return $terbilang;
    }
}

// Deteksi jenis kwitansi & tarif dari Master TPS
$jenis_kwitansi = strtolower($_GET['jenis'] ?? 'reguler');
$grand_total_biaya = 0;
$total_armada_event = 0;
$nama_tps_penerima = 'TPS 3R';
$tarif_per_armada = 500000;

if (!empty($data_sampah_kwitansi)) {
    $nama_tps_penerima = $data_sampah_kwitansi[0]['nama_tps'];
    $jenis_kwitansi    = strtolower($data_sampah_kwitansi[0]['asal_sampah'] ?? $jenis_kwitansi);

    if (!empty($data_sampah_kwitansi[0]['tarif_event'])) {
        $tarif_per_armada = floatval($data_sampah_kwitansi[0]['tarif_event']);
    }
}

// Hitung ulang grand total biaya (sama persis dengan template_invoice_tps.php)
if ($jenis_kwitansi === 'reguler') {
    $grand_total_biaya = !empty($data_sampah_kwitansi[0]['total_biaya'])
        ? $data_sampah_kwitansi[0]['total_biaya']
        : (!empty($data_sampah_kwitansi[0]['tarif_reguler']) ? $data_sampah_kwitansi[0]['tarif_reguler'] : 4000000);
} else {
    foreach ($data_sampah_kwitansi as $item) {
        $armada = max(1, intval($item['jumlah_armada'] ?? 1));
        $tarif_baris = !empty($item['tarif_event']) ? floatval($item['tarif_event']) : $tarif_per_armada;
        $total_armada_event += $armada;
        $grand_total_biaya  += ($armada * $tarif_baris);
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Kwitansi <?= ucfirst($jenis_kwitansi) ?> Retribusi Sampah - <?= $f_bulan_nama ?> <?= $f_tahun_nama ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Times New Roman', Times, serif;
            font-size: 12pt;
            background-color: #fff;
            color: #000;
        }

        .kwitansi-box {
            padding: 35px 40px;
            border: 2px solid #000;
            margin: auto;
            max-width: 900px;
        }

        .kwitansi-table td {
            padding: 8px 6px;
            font-size: 12pt;
            vertical-align: top;
        }

        .terbilang-box {
            background-color: #f2f2f2 !important;
            border: 1px solid #000;
            padding: 10px 14px;
            font-style: italic;
            font-weight: bold;
        }

        .nominal-box {
            border: 2px solid #000;
            background-color: #f2f2f2 !important;
            padding: 10px 20px;
            font-size: 14pt;
            font-weight: bold;
            display: inline-block;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .no-print {
                display: none !important;
            }

            body {
                padding: 0;
                background-color: #fff;
            }

            .kwitansi-box {
                max-width: 100%;
            }
        }
    </style>
</head>

<body onload="window.print()">

    <div class="container my-3 no-print text-end">
        <button onclick="window.print()" class="btn btn-primary">Cetak / Simpan PDF</button>
        <button onclick="window.close()" class="btn btn-secondary">Tutup</button>
    </div>

    <div class="kwitansi-box">
        <!-- HEADER KWITANSI FORMAL -->
        <div class="text-center border-bottom border-dark border-2 pb-3 mb-4">
            <h4 class="fw-bold mb-0">KWITANSI PEMBAYARAN</h4>
            <h5 class="fw-bold mb-0">JASA PENGELOLAAN SAMPAH <?= strtoupper($jenis_kwitansi) ?></h5>
        </div>

        <table class="kwitansi-table w-100 mb-4">
            <tr>
                <td width="26%">Nomor Kwitansi</td>
                <td width="3%">:</td>
                <td>________________________________________</td>
            </tr>
            <tr>
                <td>Sudah Terima Dari</td>
                <td>:</td>
                <td class="fw-bold fs-5">PT Taman Wisata Candi Borobudur, Prambanan dan Ratu Boko</td>
            </tr>
            <tr>
                <td>Uang Sejumlah</td>
                <td>:</td>
                <td>
                    <div class="terbilang-box">
                        <?= ucfirst(trim(terbilang($grand_total_biaya))) ?> rupiah.
                    </div>
                </td>
            </tr>
            <tr>
                <td>Untuk Pembayaran</td>
                <td>:</td>
                <td>
                    <?php if ($jenis_kwitansi === 'reguler'): ?>
                        Biaya jasa pengelolaan sampah reguler bulanan sesuai kesepakatan dalam Perjanjian Kerja Sama (PKS) periode <strong><?= $f_bulan_nama ?> <?= $f_tahun_nama ?></strong> pada <strong><?= htmlspecialchars($nama_tps_penerima) ?></strong>.
                    <?php else: ?>
                        Biaya jasa pengelolaan sampah kegiatan/event periode <strong><?= $f_bulan_nama ?> <?= $f_tahun_nama ?></strong> pada <strong><?= htmlspecialchars($nama_tps_penerima) ?></strong> sebanyak <strong><?= $total_armada_event ?> Armada</strong> (<?= count($data_sampah_kwitansi) ?> pengiriman @ Rp <?= number_format($tarif_per_armada, 0, ',', '.') ?> / armada).
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <div class="row align-items-end mt-5 pt-3">
            <div class="col-6">
                <div class="mb-2 fw-bold">Jumlah Pembayaran :</div>
                <div class="nominal-box">
                    Rp <?= number_format($grand_total_biaya, 0, ',', '.') ?>,-
                </div>
            </div>
            <div class="col-6 text-center">
                <p class="mb-1">Yogyakarta, <?= date('d F Y') ?></p>
                <p class="mb-5">Yang Menerima,<br><strong><?= htmlspecialchars($nama_tps_penerima) ?></strong></p>
                <br>
                <p class="fw-bold text-decoration-underline mb-0"> ________________________ </p>

            </div>
        </div>
    </div>

</body>

</html>