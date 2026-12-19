<?php
// karyawan/dashboard.php — Meja Operasional Kasir + Pengaturan Jadwal Pengantaran Cucian & Automatisasi Ongkir
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('karyawan');
$karyawan_id = (int)$_SESSION['user_id'];

const STATE_TRANSITIONS = [
    'Ditimbang'        => 'Sedang Dicuci',
    'Sedang Dicuci'    => 'Sedang Disetrika',
    'Sedang Disetrika' => 'Siap Diambil/Diantar',
];

$tarif_ongkir_list = $pdo->query("SELECT * FROM tarif_ongkir ORDER BY jarak_min_km ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'tambah_pesanan') {
        $nama = trim($_POST['nama_pelanggan'] ?? '');
        $no_wa = trim($_POST['no_wa_pelanggan'] ?? '');
        $layanan_id = (int)($_POST['layanan_id'] ?? 0);
        $berat_kg = (float)($_POST['berat_kg'] ?? 0);
        $metode = $_POST['metode_pembayaran'] ?? 'Tunai';
        $status_bayar = $_POST['status_pembayaran'] ?? 'Lunas';
        $tarif_ongkir_id = (int)($_POST['tarif_ongkir_id'] ?? 0);
        $jarak_manual = trim($_POST['jarak_km_manual'] ?? '');
        $catatan_pesanan = trim($_POST['catatan_pesanan'] ?? '');
        $detail_nama = $_POST['detail_nama'] ?? [];
        $detail_jumlah = $_POST['detail_jumlah'] ?? [];
        $detail_catatan = $_POST['detail_catatan'] ?? [];

        if ($nama === '' || $no_wa === '' || $layanan_id <= 0 || $berat_kg <= 0) {
            set_flash('error', 'Mohon lengkapi nama, nomor WA, layanan, dan berat cucian (minimal 0.1 kg).');
        } else {
            $stmtL = $pdo->prepare("SELECT * FROM layanan WHERE id = ?");
            $stmtL->execute([$layanan_id]);
            $layanan = $stmtL->fetch();

            if ($layanan) {
                try {
                    $pdo->beginTransaction();
                    $nomor_nota = generate_nomor_nota($pdo);
                    $biaya_cucian = $berat_kg * (float)$layanan['harga_per_kg'];

                    // Automatisasi Ongkos Kirim jika kasir mengaktifkan pengantaran/jarak
                    $ongkos_kirim = 0.0;
                    $jarak_km = null;
                    if ($jarak_manual !== '' && is_numeric($jarak_manual) && (float)$jarak_manual >= 0) {
                        $ongkir_info = cari_tarif_ongkir($pdo, (float)$jarak_manual);
                        $ongkos_kirim = $ongkir_info['biaya_ongkir'];
                        $jarak_km = $ongkir_info['jarak_km'];
                    } elseif ($tarif_ongkir_id > 0) {
                        $stmtO = $pdo->prepare("SELECT * FROM tarif_ongkir WHERE id = ?");
                        $stmtO->execute([$tarif_ongkir_id]);
                        $zona = $stmtO->fetch();
                        if ($zona) {
                            $ongkos_kirim = (float)$zona['biaya_ongkir'];
                            $jarak_km = $zona['jarak_max_km'] !== null ? (float)$zona['jarak_max_km'] : (float)$zona['jarak_min_km'];
                        }
                    }

                    $total_biaya = $biaya_cucian + $ongkos_kirim;
                    $now = date('Y-m-d H:i:s');
                    $estimasi_selesai = date('Y-m-d H:i:s', strtotime("+{$layanan['estimasi_jam']} hours"));

                    $stmtP = $pdo->prepare("INSERT INTO pesanan (nomor_nota, nama_pelanggan, no_wa_pelanggan, layanan_id, berat_kg, biaya_cucian, ongkos_kirim, jarak_km, total_biaya, status_pengerjaan, estimasi_selesai, catatan_pesanan, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Ditimbang', ?, ?, ?, ?, ?)");
                    $stmtP->execute([$nomor_nota, $nama, $no_wa, $layanan_id, $berat_kg, $biaya_cucian, $ongkos_kirim, $jarak_km, $total_biaya, $estimasi_selesai, $catatan_pesanan !== '' ? $catatan_pesanan : null, $karyawan_id, $now, $now]);
                    $pesanan_id = $pdo->lastInsertId();

                    if (is_array($detail_nama)) {
                        $stmtDet = $pdo->prepare("INSERT INTO detail_pesanan (pesanan_id, nama_item, jumlah, catatan) VALUES (?, ?, ?, ?)");
                        foreach ($detail_nama as $i => $nm) {
                            $nm = trim((string)$nm);
                            $jml = max(1, (int)($detail_jumlah[$i] ?? 1));
                            $cat_item = trim((string)($detail_catatan[$i] ?? ''));
                            if ($nm !== '') {
                                $stmtDet->execute([$pesanan_id, $nm, $jml, $cat_item !== '' ? $cat_item : null]);
                            }
                        }
                    }

                    $waktu_bayar = ($status_bayar === 'Lunas') ? $now : null;
                    $stmtT = $pdo->prepare("INSERT INTO transaksi_pembayaran (pesanan_id, nominal_bayar, metode_pembayaran, status_pembayaran, waktu_bayar) VALUES (?, ?, ?, ?, ?)");
                    $stmtT->execute([$pesanan_id, $total_biaya, $metode, $status_bayar, $waktu_bayar]);

                    $ket_log = 'Pesanan baru dicatat di gerai' . ($ongkos_kirim > 0 ? ' (termasuk ongkir ' . format_rupiah($ongkos_kirim) . ')' : '');
                    $stmtLog = $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, NULL, 'Ditimbang', ?, ?, ?)");
                    $stmtLog->execute([$pesanan_id, $karyawan_id, $ket_log, $now]);

                    $pdo->commit();
                    $_SESSION['nota_modal_id'] = $pesanan_id;
                    set_flash('success', "Pesanan <strong>{$nomor_nota}</strong> atas nama <strong>" . e($nama) . "</strong> berhasil dicatat.");
                } catch (Exception $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Gagal menyimpan pesanan: ' . $e->getMessage());
                }
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'timbang_jemputan') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $berat_kg = (float)($_POST['berat_kg'] ?? 0);
        $metode = $_POST['metode_pembayaran'] ?? 'Tunai';
        $status_bayar = $_POST['status_pembayaran'] ?? 'Belum Lunas';

        $stmt = $pdo->prepare("SELECT p.*, l.harga_per_kg, l.estimasi_jam FROM pesanan p JOIN layanan l ON p.layanan_id = l.id WHERE p.id = ? AND p.status_pengerjaan = 'Menunggu Penjemputan'");
        $stmt->execute([$pesanan_id]);
        $pesanan = $stmt->fetch();

        if ($pesanan && $berat_kg > 0) {
            try {
                $pdo->beginTransaction();
                $biaya_cucian = $berat_kg * (float)$pesanan['harga_per_kg'];
                $ongkos_kirim = (float)($pesanan['ongkos_kirim'] ?? 0);
                $total_biaya = $biaya_cucian + $ongkos_kirim;
                $now = date('Y-m-d H:i:s');
                $estimasi_selesai = date('Y-m-d H:i:s', strtotime("+{$pesanan['estimasi_jam']} hours"));

                $pdo->prepare("UPDATE pesanan SET berat_kg = ?, biaya_cucian = ?, total_biaya = ?, status_pengerjaan = 'Ditimbang', estimasi_selesai = ?, updated_at = ? WHERE id = ?")
                    ->execute([$berat_kg, $biaya_cucian, $total_biaya, $estimasi_selesai, $now, $pesanan_id]);

                $waktu_bayar = ($status_bayar === 'Lunas') ? $now : null;
                $pdo->prepare("INSERT INTO transaksi_pembayaran (pesanan_id, nominal_bayar, metode_pembayaran, status_pembayaran, waktu_bayar) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$pesanan_id, $total_biaya, $metode, $status_bayar, $waktu_bayar]);

                $ket_timbang = 'Cucian jemputan tiba di gerai dan telah ditimbang' . ($ongkos_kirim > 0 ? ' (termasuk ongkos jemput ' . format_rupiah($ongkos_kirim) . ')' : '');
                $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, 'Menunggu Penjemputan', 'Ditimbang', ?, ?, ?)")
                    ->execute([$pesanan_id, $karyawan_id, $ket_timbang, $now]);

                $pdo->commit();
                $_SESSION['nota_modal_id'] = $pesanan_id;
                set_flash('success', "Berat cucian nota <strong>{$pesanan['nomor_nota']}</strong> berhasil disimpan dan masuk antrean cuci.");
            } catch (Exception $e) {
                $pdo->rollBack();
                set_flash('error', 'Gagal memproses penimbangan: ' . $e->getMessage());
            }
        } else {
            set_flash('error', 'Pilih nota jemputan dan masukkan berat cucian yang valid.');
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'next_status') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM pesanan WHERE id = ?");
        $stmt->execute([$pesanan_id]);
        $pesanan = $stmt->fetch();

        if ($pesanan) {
            $current_status = $pesanan['status_pengerjaan'];
            if (isset(STATE_TRANSITIONS[$current_status])) {
                $next_status = STATE_TRANSITIONS[$current_status];
                $now = date('Y-m-d H:i:s');

                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("UPDATE pesanan SET status_pengerjaan = ?, updated_at = ? WHERE id = ?")
                        ->execute([$next_status, $now, $pesanan_id]);

                    $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, ?, ?, ?, ?, ?)")
                        ->execute([$pesanan_id, $current_status, $next_status, $karyawan_id, "Tahap pengerjaan dilanjutkan oleh staf gerai", $now]);

                    $pdo->commit();
                    set_flash('success', "Nota <strong>{$pesanan['nomor_nota']}</strong> maju ke tahap: <strong>{$next_status}</strong>.");
                } catch (Exception $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Gagal memperbarui status.');
                }
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'lunasi_pembayaran') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $metode = $_POST['metode_pembayaran'] ?? 'Tunai';
        $now = date('Y-m-d H:i:s');

        $stmt = $pdo->prepare("UPDATE transaksi_pembayaran SET status_pembayaran = 'Lunas', metode_pembayaran = ?, waktu_bayar = ? WHERE pesanan_id = ?");
        $stmt->execute([$metode, $now, $pesanan_id]);
        set_flash('success', 'Pembayaran berhasil ditandai Lunas (' . e($metode) . ').');
        header('Location: dashboard.php');
        exit;
    }

    // Admin/Karyawan Mengatur Pengantaran Cucian & Automatisasi Ongkir
    if ($action === 'admin_buat_pengantaran') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $kurir_id = (int)($_POST['kurir_id'] ?? 0);
        $jadwal_waktu = $_POST['jadwal_waktu'] ?? '';
        $alamat_tujuan = trim($_POST['alamat_tujuan'] ?? '');
        $pin_lat = trim($_POST['pin_lat'] ?? '');
        $pin_lng = trim($_POST['pin_lng'] ?? '');
        $tarif_ongkir_id = (int)($_POST['tarif_ongkir_id'] ?? 0);
        $catatan = trim($_POST['catatan_pelanggan'] ?? '');

        $stmtP = $pdo->prepare("SELECT * FROM pesanan WHERE id = ? AND status_pengerjaan = 'Siap Diambil/Diantar'");
        $stmtP->execute([$pesanan_id]);
        $pesanan = $stmtP->fetch();

        if (!$pesanan || $jadwal_waktu === '' || $alamat_tujuan === '') {
            set_flash('error', 'Pilih nota yang siap diantar, jadwal pengantaran, dan alamat tujuan dengan lengkap.');
        } else {
            $cek = $pdo->prepare("SELECT id FROM penugasan_kurir WHERE pesanan_id = ? AND jenis_tugas = 'Antar' AND status_pengantaran NOT IN ('Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')");
            $cek->execute([$pesanan_id]);
            if ($cek->fetch()) {
                set_flash('error', 'Nota ' . e($pesanan['nomor_nota']) . ' sudah memiliki jadwal pengantaran aktif.');
            } else {
                try {
                    $pdo->beginTransaction();
                    $now = date('Y-m-d H:i:s');
                    $alamat_lengkap_pin = gabung_alamat_dengan_pin($alamat_tujuan, $pin_lat, $pin_lng);
                    $status_tugas = ($kurir_id > 0) ? 'Kurir Ditetapkan' : 'Menunggu Verifikasi Karyawan';
                    $kurir_val = ($kurir_id > 0) ? $kurir_id : null;

                    // Hitung ongkos kirim otomatis dari Pin Maps atau fallback Zona yang dipilih admin
                    $ongkir_info = hitung_ongkir_dari_koordinat($pdo, $pin_lat, $pin_lng);
                    $ongkos_antar = $ongkir_info['biaya_ongkir'];
                    $jarak_km = $ongkir_info['jarak_km'];

                    if ($jarak_km === null && $tarif_ongkir_id > 0) {
                        $stmtO = $pdo->prepare("SELECT * FROM tarif_ongkir WHERE id = ?");
                        $stmtO->execute([$tarif_ongkir_id]);
                        $zona = $stmtO->fetch();
                        if ($zona) {
                            $ongkos_antar = (float)$zona['biaya_ongkir'];
                            $jarak_km = $zona['jarak_max_km'] !== null ? (float)$zona['jarak_max_km'] : (float)$zona['jarak_min_km'];
                        }
                    }

                    $stmtIns = $pdo->prepare("INSERT INTO penugasan_kurir (pesanan_id, kurir_id, jenis_tugas, jadwal_waktu, alamat_tujuan, jarak_km, biaya_ongkir, catatan_pelanggan, status_pengantaran) VALUES (?, ?, 'Antar', ?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$pesanan_id, $kurir_val, $jadwal_waktu, $alamat_lengkap_pin, $jarak_km, $ongkos_antar, $catatan, $status_tugas]);

                    // Integrasi ongkir ke pesanan & transaksi pembayaran
                    $new_ongkir = (float)$pesanan['ongkos_kirim'] + $ongkos_antar;
                    $biaya_cuci = $pesanan['biaya_cucian'] !== null ? (float)$pesanan['biaya_cucian'] : ((float)$pesanan['total_biaya'] - (float)$pesanan['ongkos_kirim']);
                    $new_total = $biaya_cuci + $new_ongkir;
                    $new_jarak = $jarak_km ?? $pesanan['jarak_km'];

                    $pdo->prepare("UPDATE pesanan SET biaya_cucian = ?, ongkos_kirim = ?, jarak_km = ?, total_biaya = ?, updated_at = ? WHERE id = ?")
                        ->execute([$biaya_cuci, $new_ongkir, $new_jarak, $new_total, $now, $pesanan_id]);
                    $pdo->prepare("UPDATE transaksi_pembayaran SET nominal_bayar = ? WHERE pesanan_id = ?")
                        ->execute([$new_total, $pesanan_id]);

                    $pdo->commit();
                    $info_ongkir = $ongkos_antar > 0 ? ' (Ongkir otomatis: ' . format_rupiah($ongkos_antar) . ')' : ' (Gratis Ongkir)';
                    set_flash('success', 'Jadwal pengantaran untuk nota <strong>' . e($pesanan['nomor_nota']) . '</strong> berhasil dibuat' . $info_ongkir . '!');
                } catch (Exception $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Gagal membuat jadwal pengantaran: ' . $e->getMessage());
                }
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    // Fitur Detil Pemesanan Cucian: Tambah Item
    if ($action === 'tambah_detail_item') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $nama_item = trim($_POST['nama_item'] ?? '');
        $jumlah = max(1, (int)($_POST['jumlah'] ?? 1));
        $catatan_item = trim($_POST['catatan_item'] ?? '');

        if ($pesanan_id > 0 && $nama_item !== '') {
            $stmt = $pdo->prepare("INSERT INTO detail_pesanan (pesanan_id, nama_item, jumlah, catatan) VALUES (?, ?, ?, ?)");
            $stmt->execute([$pesanan_id, $nama_item, $jumlah, $catatan_item !== '' ? $catatan_item : null]);
            $_SESSION['detail_modal_id'] = $pesanan_id;
            set_flash('success', 'Item <strong>' . e($nama_item) . '</strong> berhasil ditambahkan ke detil pesanan.');
        } else {
            $_SESSION['detail_modal_id'] = $pesanan_id;
            set_flash('error', 'Nama item wajib diisi.');
        }
        header('Location: dashboard.php');
        exit;
    }

    // Fitur Detil Pemesanan Cucian: Hapus Item
    if ($action === 'hapus_detail_item') {
        $detail_id = (int)($_POST['detail_id'] ?? 0);
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);

        if ($detail_id > 0 && $pesanan_id > 0) {
            $pdo->prepare("DELETE FROM detail_pesanan WHERE id = ? AND pesanan_id = ?")->execute([$detail_id, $pesanan_id]);
            $_SESSION['detail_modal_id'] = $pesanan_id;
            set_flash('success', 'Item detil cucian berhasil dihapus.');
        }
        header('Location: dashboard.php');
        exit;
    }

    // Fitur Detil Pemesanan Cucian: Update Catatan Umum
    if ($action === 'update_catatan_pesanan') {
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $catatan_pesanan = trim($_POST['catatan_pesanan'] ?? '');

        if ($pesanan_id > 0) {
            $pdo->prepare("UPDATE pesanan SET catatan_pesanan = ? WHERE id = ?")->execute([$catatan_pesanan !== '' ? $catatan_pesanan : null, $pesanan_id]);
            $_SESSION['detail_modal_id'] = $pesanan_id;
            set_flash('success', 'Catatan pesanan berhasil diperbarui.');
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'assign_kurir') {
        $tugas_id = (int)($_POST['tugas_id'] ?? 0);
        $kurir_id = (int)($_POST['kurir_id'] ?? 0);

        if ($tugas_id > 0 && $kurir_id > 0) {
            $stmt = $pdo->prepare("UPDATE penugasan_kurir SET kurir_id = ?, status_pengantaran = 'Kurir Ditetapkan' WHERE id = ?");
            $stmt->execute([$kurir_id, $tugas_id]);
            set_flash('success', 'Kurir berhasil ditugaskan.');
        } else {
            set_flash('error', 'Silakan pilih nama kurir terlebih dahulu.');
        }
        header('Location: dashboard.php');
        exit;
    }
}

$total_aktif = $pdo->query("SELECT COUNT(*) FROM pesanan WHERE status_pengerjaan != 'Selesai'")->fetchColumn();
$antrean_kilat = $pdo->query("SELECT COUNT(*) FROM pesanan p JOIN layanan l ON p.layanan_id = l.id WHERE l.nama_layanan = 'Kilat' AND p.status_pengerjaan != 'Selesai'")->fetchColumn();
$tugas_kurir_berjalan = $pdo->query("SELECT COUNT(*) FROM penugasan_kurir WHERE status_pengantaran NOT IN ('Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')")->fetchColumn();
$total_pemasukan = $pdo->query("SELECT COALESCE(SUM(nominal_bayar), 0) FROM transaksi_pembayaran WHERE status_pembayaran = 'Lunas'")->fetchColumn();

$layanan_list = $pdo->query("SELECT * FROM layanan ORDER BY tingkat_prioritas ASC")->fetchAll();
$kurir_list = $pdo->query("SELECT id, nama_lengkap, no_hp FROM users WHERE role = 'kurir' AND status_aktif = 1 ORDER BY nama_lengkap ASC")->fetchAll();

$pesanan_jemput_list = $pdo->query("
    SELECT p.*, l.nama_layanan, l.harga_per_kg 
    FROM pesanan p 
    JOIN layanan l ON p.layanan_id = l.id 
    WHERE p.status_pengerjaan = 'Menunggu Penjemputan' 
    ORDER BY p.created_at ASC
")->fetchAll();

$siap_diantar_list = $pdo->query("
    SELECT p.id, p.nomor_nota, p.nama_pelanggan, p.no_wa_pelanggan,
           (SELECT pk.alamat_tujuan FROM penugasan_kurir pk WHERE pk.pesanan_id = p.id ORDER BY pk.id DESC LIMIT 1) AS alamat_sebelumnya
    FROM pesanan p
    WHERE p.status_pengerjaan = 'Siap Diambil/Diantar'
      AND NOT EXISTS (
          SELECT 1 FROM penugasan_kurir pk2 
          WHERE pk2.pesanan_id = p.id 
            AND pk2.jenis_tugas = 'Antar' 
            AND pk2.status_pengantaran NOT IN ('Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')
      )
    ORDER BY p.updated_at DESC
")->fetchAll();

$antrean_list = $pdo->query("
    SELECT p.*, l.nama_layanan, l.tingkat_prioritas, l.harga_per_kg,
           tp.status_pembayaran, tp.metode_pembayaran,
           (SELECT COALESCE(SUM(dp.jumlah), 0) FROM detail_pesanan dp WHERE dp.pesanan_id = p.id) AS total_pcs,
           (SELECT COUNT(*) FROM detail_pesanan dp WHERE dp.pesanan_id = p.id) AS total_jenis
    FROM pesanan p
    JOIN layanan l ON p.layanan_id = l.id
    LEFT JOIN transaksi_pembayaran tp ON tp.pesanan_id = p.id
    WHERE p.status_pengerjaan NOT IN ('Menunggu Penjemputan', 'Selesai')
    ORDER BY l.tingkat_prioritas ASC, p.created_at ASC
")->fetchAll();

$tugas_kurir_list = $pdo->query("
    SELECT pk.*, p.nomor_nota, p.nama_pelanggan, p.no_wa_pelanggan, u.nama_lengkap AS nama_kurir
    FROM penugasan_kurir pk
    JOIN pesanan p ON pk.pesanan_id = p.id
    LEFT JOIN users u ON pk.kurir_id = u.id
    WHERE pk.status_pengantaran NOT IN ('Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')
    ORDER BY FIELD(pk.status_pengantaran, 'Menunggu Verifikasi Karyawan') DESC, pk.jadwal_waktu ASC
")->fetchAll();

$menunggu_verifikasi_count = 0;
foreach ($tugas_kurir_list as $item) {
    if ($item['status_pengantaran'] === 'Menunggu Verifikasi Karyawan') {
        $menunggu_verifikasi_count++;
    }
}

$arsip_bukti_list = $pdo->query("
    SELECT pk.*, p.nomor_nota, p.nama_pelanggan, u.nama_lengkap AS nama_kurir
    FROM penugasan_kurir pk
    JOIN pesanan p ON pk.pesanan_id = p.id
    LEFT JOIN users u ON pk.kurir_id = u.id
    WHERE pk.foto_bukti_path IS NOT NULL AND pk.foto_bukti_path != ''
    ORDER BY pk.waktu_sampai DESC
    LIMIT 12
")->fetchAll();

$nota_modal = null;
if (isset($_SESSION['nota_modal_id'])) {
    $stmtNota = $pdo->prepare("
        SELECT p.*, l.nama_layanan, l.harga_per_kg, tp.metode_pembayaran, tp.status_pembayaran
        FROM pesanan p
        JOIN layanan l ON p.layanan_id = l.id
        LEFT JOIN transaksi_pembayaran tp ON tp.pesanan_id = p.id
        WHERE p.id = ?
    ");
    $stmtNota->execute([$_SESSION['nota_modal_id']]);
    $nota_modal = $stmtNota->fetch();
    if ($nota_modal) {
        $stmtNotaDet = $pdo->prepare("SELECT * FROM detail_pesanan WHERE pesanan_id = ? ORDER BY id ASC");
        $stmtNotaDet->execute([$nota_modal['id']]);
        $nota_modal['detail_items'] = $stmtNotaDet->fetchAll();
    }
    unset($_SESSION['nota_modal_id']);
}

// Modal Detil Pemesanan Cucian (dari GET ?detail=ID atau redirect setelah tambah/hapus item)
$detail_modal = null;
$detail_modal_id = isset($_GET['detail']) ? (int)$_GET['detail'] : (isset($_SESSION['detail_modal_id']) ? (int)$_SESSION['detail_modal_id'] : 0);
unset($_SESSION['detail_modal_id']);
if ($detail_modal_id > 0) {
    $stmtDM = $pdo->prepare("
        SELECT p.*, l.nama_layanan, l.harga_per_kg, l.estimasi_jam,
               tp.metode_pembayaran, tp.status_pembayaran
        FROM pesanan p
        JOIN layanan l ON p.layanan_id = l.id
        LEFT JOIN transaksi_pembayaran tp ON tp.pesanan_id = p.id
        WHERE p.id = ?
    ");
    $stmtDM->execute([$detail_modal_id]);
    $detail_modal = $stmtDM->fetch();
    if ($detail_modal) {
        $stmtDItems = $pdo->prepare("SELECT * FROM detail_pesanan WHERE pesanan_id = ? ORDER BY id ASC");
        $stmtDItems->execute([$detail_modal_id]);
        $detail_modal['items'] = $stmtDItems->fetchAll();

        $stmtDLogs = $pdo->prepare("
            SELECT lsp.*, u.nama_lengkap AS nama_petugas
            FROM log_status_pesanan lsp
            LEFT JOIN users u ON lsp.diubah_oleh = u.id
            WHERE lsp.pesanan_id = ?
            ORDER BY lsp.waktu_perubahan DESC, lsp.id DESC
        ");
        $stmtDLogs->execute([$detail_modal_id]);
        $detail_modal['logs'] = $stmtDLogs->fetchAll();

        $stmtDKurir = $pdo->prepare("
            SELECT pk.*, u.nama_lengkap AS nama_kurir
            FROM penugasan_kurir pk
            LEFT JOIN users u ON pk.kurir_id = u.id
            WHERE pk.pesanan_id = ?
            ORDER BY pk.id DESC
        ");
        $stmtDKurir->execute([$detail_modal_id]);
        $detail_modal['kurir'] = $stmtDKurir->fetchAll();
    }
}

$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Kasir & Admin — Laundry HiEnd 2</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .top-banner { background: linear-gradient(135deg, #04328C 0%, #0D56D9 65%, #3B82F6 100%); }
        @media print {
            body * { visibility: hidden; }
            #printable-nota, #printable-nota * { visibility: visible; }
            #printable-nota { position: fixed; left: 0; top: 0; width: 100%; border: none; box-shadow: none; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body class="bg-[#F3F7FD] text-slate-800 antialiased min-h-[100dvh] pb-24 md:pb-12">

    <!-- Top Banner -->
    <div class="top-banner text-white pb-10 sm:pb-12 pt-3.5 sm:pt-4 shadow-sm">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-10 h-10 rounded-full bg-white text-[#0D56D9] flex items-center justify-center shadow-sm shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 6a2 2 0 1 0-2-2c0 .74.4 1.39 1 1.73V7l-7 4.2a1.5 1.5 0 0 0 .77 2.8h14.46a1.5 1.5 0 0 0 .77-2.8L13 7"/>
                    </svg>
                </div>
                <div class="truncate">
                    <h1 class="font-extrabold text-base sm:text-xl leading-tight truncate">Kasir & Admin</h1>
                    <p class="text-xs text-blue-100 truncate">Petugas: <strong><?= e($_SESSION['nama_lengkap']) ?></strong></p>
                </div>
            </div>
            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <a href="../index.php" target="_blank" class="min-h-[38px] px-3 py-2 rounded-full bg-white/15 hover:bg-white/25 text-xs font-bold border border-white/25 transition flex items-center gap-1">
                    <span class="hidden sm:inline">Portal</span>
                    <span>Pelanggan</span>
                </a>
                <a href="../logout.php" class="min-h-[38px] px-3.5 py-2 rounded-full bg-rose-500 hover:bg-rose-600 text-xs font-bold transition shadow-xs flex items-center">
                    Keluar
                </a>
            </div>
        </div>
    </div>

    <main class="max-w-7xl mx-auto px-4 sm:px-6 -mt-6 sm:-mt-7 space-y-5">

        <?php if ($flash): ?>
            <div class="p-3.5 sm:p-4 rounded-2xl border <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900' ?> flex justify-between items-center text-xs sm:text-sm shadow-md">
                <div><?= $flash['message'] ?></div>
                <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600 font-bold text-lg ml-3 px-1">&times;</button>
            </div>
        <?php endif; ?>

        <!-- 4 Kartu KPI -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
            <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-[24px] border border-slate-200/80 shadow-sm flex items-center gap-3">
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-xl sm:rounded-2xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                </div>
                <div class="min-w-0">
                    <span class="text-[10px] sm:text-[11px] font-bold text-slate-400 uppercase block truncate">Aktif</span>
                    <p class="text-lg sm:text-2xl font-extrabold text-slate-900"><?= (int)$total_aktif ?> <span class="text-[11px] font-medium text-slate-400">nota</span></p>
                </div>
            </div>

            <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-[24px] border border-rose-200 shadow-sm flex items-center gap-3">
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-xl sm:rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                </div>
                <div class="min-w-0">
                    <span class="text-[10px] sm:text-[11px] font-bold text-rose-500 uppercase block truncate">Kilat</span>
                    <p class="text-lg sm:text-2xl font-extrabold text-rose-700"><?= (int)$antrean_kilat ?> <span class="text-[11px] font-medium text-rose-400">nota</span></p>
                </div>
            </div>

            <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-[24px] border border-slate-200/80 shadow-sm flex items-center gap-3">
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-xl sm:rounded-2xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
                </div>
                <div class="min-w-0">
                    <span class="text-[10px] sm:text-[11px] font-bold text-slate-400 uppercase block truncate">Kurir</span>
                    <p class="text-lg sm:text-2xl font-extrabold text-sky-600"><?= (int)$tugas_kurir_berjalan ?> <span class="text-[11px] font-medium text-slate-400">tugas</span></p>
                </div>
            </div>

            <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-[24px] border border-slate-200/80 shadow-sm flex items-center gap-3">
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-xl sm:rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
                <div class="min-w-0">
                    <span class="text-[10px] sm:text-[11px] font-bold text-slate-400 uppercase block truncate">Kas Lunas</span>
                    <p class="text-sm sm:text-xl font-extrabold text-emerald-600 truncate"><?= format_rupiah($total_pemasukan) ?></p>
                </div>
            </div>
        </div>

        <!-- Navigasi Desktop & Tablet -->
        <div class="hidden md:flex bg-white p-2 rounded-[22px] border border-slate-200/80 shadow-xs flex-wrap gap-2">
            <button type="button" onclick="openSection('antrean')" id="btn-sec-antrean" class="px-5 py-3 rounded-2xl text-sm font-extrabold bg-blue-600 text-white shadow-xs transition flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.3" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                1. Antrean (<?= count($antrean_list) ?>)
            </button>
            <button type="button" onclick="openSection('input')" id="btn-sec-input" class="px-5 py-3 rounded-2xl text-sm font-extrabold text-slate-600 hover:bg-slate-100 transition flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.3" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"/></svg>
                <span>2. Terima Cucian</span>
                <?php if (count($pesanan_jemput_list) > 0): ?>
                    <span class="px-2 py-0.5 text-[11px] rounded-full bg-amber-100 text-amber-800"><?= count($pesanan_jemput_list) ?></span>
                <?php endif; ?>
            </button>
            <button type="button" onclick="openSection('kurir')" id="btn-sec-kurir" class="px-5 py-3 rounded-2xl text-sm font-extrabold text-slate-600 hover:bg-slate-100 transition flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.3" viewBox="0 0 24 24"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
                <span>3. Kurir & Antar</span>
                <?php if ($menunggu_verifikasi_count > 0 || count($siap_diantar_list) > 0): ?>
                    <span class="px-2 py-0.5 text-[11px] rounded-full bg-rose-100 text-rose-700"><?= $menunggu_verifikasi_count + count($siap_diantar_list) ?></span>
                <?php endif; ?>
            </button>
        </div>

        <!-- RUANG KERJA 1: ANTREAN -->
        <section id="sec-antrean" class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
                <div>
                    <h2 class="text-lg sm:text-xl font-extrabold text-slate-900">Antrean Cucian</h2>
                    <p class="text-xs text-slate-500">Urutan otomatis: <strong>Kilat</strong> &rarr; <strong>Express</strong> &rarr; <strong>Reguler</strong>.</p>
                </div>
                <div class="w-full sm:w-72">
                    <input type="text" id="search-antrean" onkeyup="filterAntrean()" placeholder="Cari nota atau nama..." 
                           class="w-full min-h-[44px] px-4 py-2.5 rounded-2xl bg-slate-100 border-2 border-transparent focus:border-blue-600 focus:bg-white text-base sm:text-sm focus:outline-none">
                </div>
            </div>

            <?php if (empty($antrean_list)): ?>
                <div class="py-10 text-center text-slate-400 text-sm bg-slate-50 rounded-2xl border border-slate-100">
                    Belum ada antrean aktif.
                </div>
            <?php else: ?>
                <!-- Tampilan Kartu untuk Mobile (< md) -->
                <div class="md:hidden space-y-3" id="mobile-antrean-list">
                    <?php foreach ($antrean_list as $row): ?>
                        <?php
                            $badge_color = match($row['nama_layanan']) {
                                'Kilat'   => 'bg-rose-100 text-rose-800 border-rose-200',
                                'Express' => 'bg-amber-100 text-amber-800 border-amber-200',
                                default   => 'bg-slate-100 text-slate-700 border-slate-200',
                            };
                            $next_step = STATE_TRANSITIONS[$row['status_pengerjaan']] ?? null;
                        ?>
                        <div class="antrean-item p-4 rounded-2xl border border-slate-200 bg-slate-50/50 space-y-3">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-extrabold text-blue-700 text-base"><?= e($row['nomor_nota']) ?></span>
                                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-extrabold border <?= $badge_color ?>">
                                            <?= e($row['nama_layanan']) ?>
                                        </span>
                                    </div>
                                    <p class="font-bold text-slate-900 text-sm mt-0.5"><?= e($row['nama_pelanggan']) ?></p>
                                    <p class="text-[11px] text-slate-400">Target: <?= $row['estimasi_selesai'] ? date('d M, H:i', strtotime($row['estimasi_selesai'])) . ' WIB' : '-' ?></p>
                                </div>
                                <span class="px-2.5 py-1 rounded-xl text-[11px] font-extrabold bg-blue-50 text-blue-700 border border-blue-200 shrink-0">
                                    <?= e($row['status_pengerjaan']) ?>
                                </span>
                            </div>

                            <div class="flex items-center justify-between text-xs bg-white p-3 rounded-xl border border-slate-200/80">
                                <div>
                                    <span class="text-slate-400 block">Berat & Total</span>
                                    <strong class="text-slate-900"><?= e($row['berat_kg']) ?> Kg &bull; <?= format_rupiah($row['total_biaya']) ?></strong>
                                    <?php if ((float)$row['ongkos_kirim'] > 0): ?>
                                        <span class="text-[10px] text-blue-600 font-bold block">+ Ongkir <?= format_rupiah($row['ongkos_kirim']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($row['status_pembayaran'] === 'Lunas'): ?>
                                    <span class="px-2.5 py-1 rounded-full text-[11px] font-extrabold bg-emerald-100 text-emerald-800">
                                        ✓ Lunas (<?= e($row['metode_pembayaran']) ?>)
                                    </span>
                                <?php else: ?>
                                    <span class="px-2.5 py-1 rounded-full text-[11px] font-extrabold bg-amber-100 text-amber-800">
                                        Belum Lunas
                                    </span>
                                <?php endif; ?>
                            </div>

                            <?php if ($row['status_pembayaran'] !== 'Lunas'): ?>
                                <form method="POST" action="dashboard.php" class="flex items-center gap-2 bg-amber-50 p-2 rounded-xl border border-amber-200">
                                    <input type="hidden" name="action" value="lunasi_pembayaran">
                                    <input type="hidden" name="pesanan_id" value="<?= (int)$row['id'] ?>">
                                    <select name="metode_pembayaran" class="flex-1 min-h-[38px] text-xs font-bold border border-amber-300 rounded-lg px-2.5 bg-white">
                                        <option value="Tunai">Tunai</option>
                                        <option value="QRIS">QRIS</option>
                                    </select>
                                    <button type="submit" class="min-h-[38px] px-4 bg-amber-600 hover:bg-amber-700 text-white text-xs font-extrabold rounded-lg">
                                        Lunasi
                                    </button>
                                </form>
                            <?php endif; ?>

                            <div class="flex gap-2">
                                <a href="dashboard.php?detail=<?= (int)$row['id'] ?>" class="min-h-[44px] px-3.5 py-2.5 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 text-xs font-extrabold rounded-xl flex items-center justify-center shrink-0 transition">
                                    Detil<?= (int)$row['total_pcs'] > 0 ? ' (' . (int)$row['total_pcs'] . ')' : '' ?>
                                </a>
                                <?php if ($next_step): ?>
                                    <form method="POST" action="dashboard.php" class="flex-1">
                                        <input type="hidden" name="action" value="next_status">
                                        <input type="hidden" name="pesanan_id" value="<?= (int)$row['id'] ?>">
                                        <button type="submit" class="w-full min-h-[44px] px-4 py-2.5 bg-slate-950 hover:bg-blue-700 text-white text-xs font-extrabold rounded-xl shadow-xs transition">
                                            Lanjut: <?= e($next_step) ?> &rarr;
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <button type="button" onclick="bukaAturAntarUntukNota(<?= (int)$row['id'] ?>)" class="flex-1 min-h-[44px] text-xs font-extrabold text-white bg-emerald-600 hover:bg-emerald-700 px-4 py-2.5 rounded-xl shadow-xs transition">
                                        🚚 Atur Pengantaran
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Tampilan Tabel untuk Tablet & Desktop (>= md) -->
                <div class="hidden md:block overflow-x-auto">
                    <table class="w-full text-left border-collapse" id="tabel-antrean">
                        <thead>
                            <tr class="border-b-2 border-slate-100 text-xs font-bold text-slate-400 uppercase">
                                <th class="py-3 px-4">Paket</th>
                                <th class="py-3 px-4">Nota & Pelanggan</th>
                                <th class="py-3 px-4">Berat & Biaya</th>
                                <th class="py-3 px-4">Pembayaran</th>
                                <th class="py-3 px-4">Status</th>
                                <th class="py-3 px-4 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-sm">
                            <?php foreach ($antrean_list as $row): ?>
                                <?php
                                    $badge_color = match($row['nama_layanan']) {
                                        'Kilat'   => 'bg-rose-100 text-rose-800 border-rose-200',
                                        'Express' => 'bg-amber-100 text-amber-800 border-amber-200',
                                        default   => 'bg-slate-100 text-slate-700 border-slate-200',
                                    };
                                    $next_step = STATE_TRANSITIONS[$row['status_pengerjaan']] ?? null;
                                ?>
                                <tr class="hover:bg-blue-50/40 antrean-item transition">
                                    <td class="py-3.5 px-4">
                                        <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-extrabold border <?= $badge_color ?>">
                                            #<?= (int)$row['tingkat_prioritas'] ?> <?= e($row['nama_layanan']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3.5 px-4">
                                        <span class="font-mono font-extrabold text-blue-700 block"><?= e($row['nomor_nota']) ?></span>
                                        <span class="text-slate-900 font-bold"><?= e($row['nama_pelanggan']) ?></span>
                                        <span class="text-xs text-slate-400 block">Target: <?= $row['estimasi_selesai'] ? date('d M, H:i', strtotime($row['estimasi_selesai'])) . ' WIB' : '-' ?></span>
                                    </td>
                                    <td class="py-3.5 px-4">
                                        <span class="font-bold text-slate-900 block"><?= e($row['berat_kg']) ?> Kg</span>
                                        <span class="text-xs font-semibold text-slate-700 block"><?= format_rupiah($row['total_biaya']) ?></span>
                                        <?php if ((float)$row['ongkos_kirim'] > 0): ?>
                                            <span class="text-[11px] font-bold text-blue-600 block">+ Ongkir <?= format_rupiah($row['ongkos_kirim']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3.5 px-4">
                                        <?php if ($row['status_pembayaran'] === 'Lunas'): ?>
                                            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-100 text-emerald-800">
                                                ✓ Lunas (<?= e($row['metode_pembayaran']) ?>)
                                            </span>
                                        <?php else: ?>
                                            <form method="POST" action="dashboard.php" class="inline-flex items-center gap-1.5 bg-amber-50 p-1.5 rounded-xl border border-amber-200">
                                                <input type="hidden" name="action" value="lunasi_pembayaran">
                                                <input type="hidden" name="pesanan_id" value="<?= (int)$row['id'] ?>">
                                                <select name="metode_pembayaran" class="text-xs font-bold border border-amber-300 rounded-lg px-2 py-1 bg-white">
                                                    <option value="Tunai">Tunai</option>
                                                    <option value="QRIS">QRIS</option>
                                                </select>
                                                <button type="submit" class="px-2.5 py-1 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-lg">
                                                    Lunasi
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3.5 px-4">
                                        <span class="px-3 py-1.5 rounded-xl text-xs font-extrabold bg-blue-50 text-blue-700 border border-blue-200 whitespace-nowrap">
                                            <?= e($row['status_pengerjaan']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3.5 px-4 text-right">
                                        <div class="inline-flex items-center gap-1.5 justify-end">
                                            <a href="dashboard.php?detail=<?= (int)$row['id'] ?>" class="px-3 py-2 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 text-xs font-bold rounded-xl transition whitespace-nowrap">
                                                Detil<?= (int)$row['total_pcs'] > 0 ? ' (' . (int)$row['total_pcs'] . ')' : '' ?>
                                            </a>
                                            <?php if ($next_step): ?>
                                                <form method="POST" action="dashboard.php" class="inline">
                                                    <input type="hidden" name="action" value="next_status">
                                                    <input type="hidden" name="pesanan_id" value="<?= (int)$row['id'] ?>">
                                                    <button type="submit" class="px-4 py-2 bg-slate-950 hover:bg-blue-700 text-white text-xs font-bold rounded-xl shadow-xs transition whitespace-nowrap">
                                                        <?= e($next_step) ?> &rarr;
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" onclick="bukaAturAntarUntukNota(<?= (int)$row['id'] ?>)" class="inline-flex items-center gap-1.5 text-xs font-extrabold text-white bg-emerald-600 hover:bg-emerald-700 px-3.5 py-2 rounded-xl shadow-xs transition whitespace-nowrap">
                                                    🚚 Atur Antar
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- RUANG KERJA 2: TERIMA CUCIAN -->
        <section id="sec-input" class="hidden grid-cols-1 lg:grid-cols-3 gap-5">
            <div class="lg:col-span-2 bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs">
                <h2 class="text-lg sm:text-xl font-extrabold text-slate-900">Catat Cucian di Gerai</h2>
                <p class="text-xs text-slate-500 mt-0.5 mb-5">Nota, ongkir & tagihan dihitung otomatis.</p>

                <form method="POST" action="dashboard.php" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                    <input type="hidden" name="action" value="tambah_pesanan">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Nama Pelanggan *</label>
                        <input type="text" name="nama_pelanggan" required placeholder="Nama pelanggan" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">No. WhatsApp *</label>
                        <input type="tel" name="no_wa_pelanggan" required placeholder="0812..." class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Paket Layanan *</label>
                        <select name="layanan_id" id="input-layanan" onchange="hitungEstimasiBiaya()" required class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                            <?php foreach ($layanan_list as $l): ?>
                                <option value="<?= (int)$l['id'] ?>" data-harga="<?= (float)$l['harga_per_kg'] ?>">
                                    <?= e($l['nama_layanan']) ?> (<?= format_rupiah($l['harga_per_kg']) ?>/kg)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Berat (Kg) *</label>
                        <input type="number" step="0.1" min="0.1" name="berat_kg" id="input-berat" oninput="hitungEstimasiBiaya()" required placeholder="3.5" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Zona Ongkos Kirim (Opsional)</label>
                        <select name="tarif_ongkir_id" id="input-ongkir-zona" onchange="hitungEstimasiBiaya()" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                            <option value="0" data-ongkir="0">Ambil Sendiri di Gerai (Rp 0)</option>
                            <?php foreach ($tarif_ongkir_list as $to): ?>
                                <option value="<?= (int)$to['id'] ?>" data-ongkir="<?= (float)$to['biaya_ongkir'] ?>">
                                    <?= e($to['nama_zona']) ?> — <?= (float)$to['biaya_ongkir'] <= 0 ? 'Gratis' : format_rupiah($to['biaya_ongkir']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Atau Jarak Antar (Km) Otomatis</label>
                        <input type="number" step="0.1" min="0" name="jarak_km_manual" id="input-jarak-manual" oninput="otomatisPilihZonaDariJarak()" placeholder="Kosongkan jika ambil sendiri" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Metode Bayar *</label>
                        <select name="metode_pembayaran" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                            <option value="Tunai">Tunai</option>
                            <option value="QRIS">QRIS</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">Status Bayar *</label>
                        <select name="status_pembayaran" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                            <option value="Lunas">Lunas</option>
                            <option value="Belum Lunas">Belum Lunas</option>
                        </select>
                    </div>
                    <!-- Detil Item Cucian (Opsional) -->
                    <div class="sm:col-span-2 bg-slate-50 border border-slate-200 rounded-2xl p-3.5 space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <span class="text-xs font-extrabold text-slate-900 block">Detil Item Cucian (Opsional)</span>
                                <span class="text-[11px] text-slate-500">Catat rincian pakaian & catatan noda/perlakuan khusus.</span>
                            </div>
                            <button type="button" onclick="tambahBarisDetailKasir()" class="min-h-[34px] px-3 py-1 rounded-xl bg-white hover:bg-blue-50 text-blue-700 border border-blue-200 text-xs font-extrabold transition shrink-0">
                                + Tambah Item
                            </button>
                        </div>
                        <div id="kasir-detail-list" class="space-y-2">
                            <div class="grid grid-cols-12 gap-2 detail-row">
                                <input type="text" name="detail_nama[]" placeholder="Nama item (cth: Kemeja)" class="col-span-5 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                                <input type="number" name="detail_jumlah[]" min="1" value="1" placeholder="Jml" class="col-span-2 min-h-[40px] px-2 py-2 rounded-xl bg-white border border-slate-200 text-xs text-center focus:border-blue-600 focus:outline-none">
                                <input type="text" name="detail_catatan[]" placeholder="Catatan (opsional)" class="col-span-4 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                                <button type="button" onclick="hapusBarisDetailKasir(this)" class="col-span-1 min-h-[40px] rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold text-sm" title="Hapus">&times;</button>
                            </div>
                        </div>
                        <input type="text" name="catatan_pesanan" placeholder="Catatan umum pesanan (parfum, pisah warna, dll)" class="w-full min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                    </div>

                    <div class="sm:col-span-2 flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-3 mt-1 border-t border-slate-100">
                        <div class="bg-blue-50 px-4 py-3 rounded-2xl border border-blue-100 flex items-center justify-between sm:block">
                            <span class="text-xs text-blue-600 font-bold block">Total Tagihan (Cuci + Ongkir):</span>
                            <span id="preview-biaya" class="text-lg sm:text-xl font-extrabold text-blue-800">Rp 0</span>
                        </div>
                        <button type="submit" class="w-full sm:w-auto min-h-[48px] px-7 py-3 bg-blue-600 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-sm shadow-md shadow-blue-600/20 transition">
                            Simpan & Buat Nota
                        </button>
                    </div>
                </form>
            </div>

            <div class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs h-fit">
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Timbang Jemputan</h2>
                <p class="text-xs text-slate-500 mt-0.5 mb-4">Ongkos jemput otomatis tergabung ke total tagihan.</p>

                <?php if (empty($pesanan_jemput_list)): ?>
                    <div class="p-5 rounded-2xl bg-slate-50 border border-slate-200 text-center text-xs text-slate-500">
                        Tidak ada jemputan menunggu ditimbang.
                    </div>
                <?php else: ?>
                    <form method="POST" action="dashboard.php" class="space-y-3.5">
                        <input type="hidden" name="action" value="timbang_jemputan">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Nota *</label>
                            <select name="pesanan_id" required class="w-full min-h-[46px] px-3.5 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                <?php foreach ($pesanan_jemput_list as $pj): ?>
                                    <option value="<?= (int)$pj['id'] ?>">
                                        <?= e($pj['nomor_nota']) ?> — <?= e($pj['nama_pelanggan']) ?> (<?= e($pj['nama_layanan']) ?><?= (float)$pj['ongkos_kirim'] > 0 ? ', Ongkir ' . format_rupiah($pj['ongkos_kirim']) : '' ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Berat (Kg) *</label>
                            <input type="number" step="0.1" min="0.1" name="berat_kg" required placeholder="4.2" class="w-full min-h-[46px] px-3.5 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm">
                        </div>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Metode</label>
                                <select name="metode_pembayaran" class="w-full min-h-[44px] px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                    <option value="Tunai">Tunai</option>
                                    <option value="QRIS">QRIS</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Status</label>
                                <select name="status_pembayaran" class="w-full min-h-[44px] px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                    <option value="Belum Lunas">Belum Lunas</option>
                                    <option value="Lunas">Lunas</option>
                                </select>
                            </div>
                        </div>
                        <button type="submit" class="w-full min-h-[46px] py-3 bg-slate-950 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-xs shadow-sm transition">
                            Simpan Berat
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <!-- RUANG KERJA 3: KURIR & PENGANTARAN -->
        <section id="sec-kurir" class="hidden grid-cols-1 lg:grid-cols-3 gap-5">
            <div class="lg:col-span-2 space-y-5">
                <div class="bg-white rounded-[24px] sm:rounded-[28px] border-2 border-blue-200 p-4 sm:p-7 shadow-xs">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 rounded-2xl bg-blue-600 text-white flex items-center justify-center shrink-0">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.3" viewBox="0 0 24 24"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
                        </div>
                        <div>
                            <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Jadwalkan Pengantaran</h2>
                            <p class="text-xs text-slate-500">Ongkos antar otomatis dihitung dari Pin Maps atau zona jarak.</p>
                        </div>
                    </div>

                    <?php if (empty($siap_diantar_list)): ?>
                        <div class="p-5 rounded-2xl bg-slate-50 border border-slate-200 text-xs text-slate-500 text-center">
                            Belum ada nota berstatus "Siap Diambil/Diantar" yang perlu dijadwalkan.
                        </div>
                    <?php else: ?>
                        <form method="POST" action="dashboard.php" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <input type="hidden" name="action" value="admin_buat_pengantaran">
                            <input type="hidden" name="pin_lat" id="admin-pin-lat">
                            <input type="hidden" name="pin_lng" id="admin-pin-lng">

                            <div class="sm:col-span-2">
                                <label class="block text-xs font-bold text-slate-700 mb-1">Nota Siap Antar *</label>
                                <select name="pesanan_id" id="admin-select-pesanan" onchange="isiAlamatSebelumnya()" required class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                    <?php foreach ($siap_diantar_list as $sd): ?>
                                        <?php $prevLoc = parse_alamat_dan_koordinat($sd['alamat_sebelumnya'] ?? ''); ?>
                                        <option value="<?= (int)$sd['id'] ?>" 
                                                data-alamat="<?= e($prevLoc['alamat']) ?>"
                                                data-lat="<?= e($prevLoc['lat'] ?? '') ?>"
                                                data-lng="<?= e($prevLoc['lng'] ?? '') ?>">
                                            <?= e($sd['nomor_nota']) ?> — <?= e($sd['nama_pelanggan']) ?> <?= $prevLoc['has_pin'] ? '📍' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Pilih Kurir *</label>
                                <select name="kurir_id" required class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                    <option value="">-- Pilih Kurir --</option>
                                    <?php foreach ($kurir_list as $k): ?>
                                        <option value="<?= (int)$k['id'] ?>"><?= e($k['nama_lengkap']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Waktu Antar *</label>
                                <input type="datetime-local" name="jadwal_waktu" required value="<?= date('Y-m-d\TH:i', strtotime('+30 minutes')) ?>" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-xs font-bold">
                            </div>

                            <div class="sm:col-span-2">
                                <label class="block text-xs font-bold text-slate-700 mb-1">Zona Ongkir (Jika Tanpa Pin Maps)</label>
                                <select name="tarif_ongkir_id" id="admin-tarif-ongkir" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-xs font-bold">
                                    <?php foreach ($tarif_ongkir_list as $to): ?>
                                        <option value="<?= (int)$to['id'] ?>">
                                            <?= e($to['nama_zona']) ?> — <?= (float)$to['biaya_ongkir'] <= 0 ? 'Gratis' : format_rupiah($to['biaya_ongkir']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="sm:col-span-2">
                                <div class="flex flex-wrap items-center justify-between gap-1 mb-1">
                                    <label class="block text-xs font-bold text-slate-700">Alamat Tujuan *</label>
                                    <span id="admin-pin-badge" class="hidden text-[11px] font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200">
                                        📍 Pin Maps Terpasang (Ongkir Otomatis)
                                    </span>
                                </div>
                                <textarea name="alamat_tujuan" id="admin-alamat-tujuan" rows="2" required placeholder="Alamat lengkap tujuan..." class="w-full px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-xs focus:bg-white focus:border-blue-600 focus:outline-none"></textarea>
                            </div>

                            <div class="sm:col-span-2">
                                <label class="block text-xs font-bold text-slate-700 mb-1">Catatan Kurir</label>
                                <input type="text" name="catatan_pelanggan" placeholder="Contoh: Tagih pelunasan tunai" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-xs focus:bg-white focus:border-blue-600 focus:outline-none">
                            </div>

                            <div class="sm:col-span-2">
                                <button type="submit" class="w-full sm:w-auto min-h-[46px] px-6 py-3 bg-blue-600 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-xs shadow-sm transition">
                                    Tugaskan Kurir
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>

                <!-- Daftar Tugas Kurir Aktif -->
                <div class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs">
                    <h2 class="text-lg sm:text-xl font-extrabold text-slate-900">Tugas Kurir Aktif</h2>
                    <p class="text-xs text-slate-500 mt-0.5 mb-4">Tetapkan kurir atau pantau pengiriman.</p>

                    <?php if (empty($tugas_kurir_list)): ?>
                        <div class="p-6 rounded-2xl bg-slate-50 border border-slate-200 text-center text-xs text-slate-500">
                            Tidak ada tugas kurir aktif.
                        </div>
                    <?php else: ?>
                        <div class="space-y-3">
                            <?php foreach ($tugas_kurir_list as $tk): ?>
                                <?php $loc = parse_alamat_dan_koordinat($tk['alamat_tujuan']); ?>
                                <div class="p-4 rounded-2xl border <?= $tk['status_pengantaran'] === 'Menunggu Verifikasi Karyawan' ? 'border-amber-300 bg-amber-50/60' : 'border-slate-200 bg-white' ?> flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                    <div class="space-y-1">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="px-2.5 py-0.5 text-xs font-extrabold rounded-full <?= $tk['jenis_tugas'] === 'Jemput' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800' ?>">
                                                <?= e($tk['jenis_tugas']) ?>
                                            </span>
                                            <span class="font-mono font-extrabold text-sm text-blue-700"><?= e($tk['nomor_nota']) ?></span>
                                            <span class="text-xs font-bold text-slate-600">&bull; <?= e($tk['status_pengantaran']) ?></span>
                                            <?php if ((float)$tk['biaya_ongkir'] > 0): ?>
                                                <span class="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 text-[11px] font-extrabold">
                                                    Ongkir: <?= format_rupiah($tk['biaya_ongkir']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="text-sm font-bold text-slate-900"><?= e($tk['nama_pelanggan']) ?> (<?= e($tk['no_wa_pelanggan']) ?>)</p>
                                        <p class="text-xs text-slate-600"><?= e($loc['alamat']) ?></p>
                                        <div class="flex flex-wrap items-center gap-3 pt-1">
                                            <span class="text-[11px] text-slate-400"><?= date('d M, H:i', strtotime($tk['jadwal_waktu'])) ?> WIB</span>
                                            <a href="<?= e($loc['maps_url']) ?>" target="_blank" class="inline-flex items-center gap-1 text-xs font-extrabold text-blue-600 hover:underline">
                                                📍 Peta &nearr;
                                            </a>
                                        </div>
                                    </div>

                                    <?php if ($tk['status_pengantaran'] === 'Menunggu Verifikasi Karyawan'): ?>
                                        <form method="POST" action="dashboard.php" class="flex items-center gap-2 w-full sm:w-auto">
                                            <input type="hidden" name="action" value="assign_kurir">
                                            <input type="hidden" name="tugas_id" value="<?= (int)$tk['id'] ?>">
                                            <select name="kurir_id" required class="flex-1 sm:flex-none min-h-[42px] px-3 py-2 rounded-xl border border-slate-300 text-xs font-bold bg-white">
                                                <option value="">Pilih Kurir</option>
                                                <?php foreach ($kurir_list as $k): ?>
                                                    <option value="<?= (int)$k['id'] ?>"><?= e($k['nama_lengkap']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="min-h-[42px] px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-xs font-extrabold rounded-xl whitespace-nowrap">
                                                Kirim
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <div class="bg-slate-50 px-3.5 py-2 rounded-xl border border-slate-200 flex sm:block items-center justify-between sm:text-right">
                                            <span class="text-[11px] text-slate-400 block">Kurir:</span>
                                            <span class="text-xs sm:text-sm font-extrabold text-slate-800"><?= e($tk['nama_kurir'] ?? '-') ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Arsip Bukti -->
            <div class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs h-fit">
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Foto Bukti Kurir</h2>
                <p class="text-xs text-slate-500 mt-0.5 mb-4">Dokumentasi serah terima.</p>

                <?php if (empty($arsip_bukti_list)): ?>
                    <div class="p-5 rounded-2xl bg-slate-50 border border-slate-200 text-center text-xs text-slate-500">
                        Belum ada foto bukti.
                    </div>
                <?php else: ?>
                    <div class="grid grid-cols-2 gap-2.5">
                        <?php foreach ($arsip_bukti_list as $ab): ?>
                            <a href="../<?= e($ab['foto_bukti_path']) ?>" target="_blank" class="group block border border-slate-200 rounded-2xl overflow-hidden bg-slate-50 hover:border-blue-400 transition">
                                <img src="../<?= e($ab['foto_bukti_path']) ?>" alt="Bukti <?= e($ab['nomor_nota']) ?>" class="w-full h-24 object-cover">
                                <div class="p-2">
                                    <span class="font-mono text-xs font-extrabold text-blue-700 block"><?= e($ab['nomor_nota']) ?></span>
                                    <span class="text-[11px] text-slate-500 block truncate"><?= e($ab['nama_kurir']) ?></span>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- Bottom Navigation Khusus Mobile (< md) -->
    <nav class="md:hidden fixed bottom-0 inset-x-0 bg-white/95 backdrop-blur-md border-t border-slate-200 z-40 px-2 py-1.5 grid grid-cols-3 gap-1 shadow-lg">
        <button type="button" onclick="openSection('antrean')" id="mob-btn-antrean" class="flex flex-col items-center justify-center py-1.5 rounded-xl text-[11px] font-extrabold text-blue-600 bg-blue-50">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            Antrean (<?= count($antrean_list) ?>)
        </button>
        <button type="button" onclick="openSection('input')" id="mob-btn-input" class="flex flex-col items-center justify-center py-1.5 rounded-xl text-[11px] font-bold text-slate-600 relative">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"/></svg>
            Terima Cucian
            <?php if (count($pesanan_jemput_list) > 0): ?>
                <span class="absolute top-1 right-4 w-2 h-2 rounded-full bg-amber-500"></span>
            <?php endif; ?>
        </button>
        <button type="button" onclick="openSection('kurir')" id="mob-btn-kurir" class="flex flex-col items-center justify-center py-1.5 rounded-xl text-[11px] font-bold text-slate-600 relative">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
            Kurir
            <?php if ($menunggu_verifikasi_count > 0 || count($siap_diantar_list) > 0): ?>
                <span class="absolute top-1 right-6 w-2 h-2 rounded-full bg-rose-500"></span>
            <?php endif; ?>
        </button>
    </nav>

    <!-- Modal Nota Digital -->
    <?php if ($nota_modal): ?>
        <div id="modal-nota" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4">
            <div id="printable-nota" class="bg-white rounded-[26px] max-w-sm sm:max-w-md w-full p-5 sm:p-7 border border-slate-200 shadow-2xl">
                <div class="text-center border-b-2 border-dashed border-slate-200 pb-3.5 mb-3.5">
                    <h3 class="font-extrabold text-lg sm:text-xl text-slate-900">LAUNDRY HIEND 2</h3>
                    <p class="text-xs text-slate-500">Struk Digital Cucian</p>
                    <p class="font-mono font-extrabold text-base sm:text-lg text-blue-600 mt-1.5"><?= e($nota_modal['nomor_nota']) ?></p>
                </div>
                <div class="space-y-2 text-xs text-slate-700 border-b-2 border-dashed border-slate-200 pb-3.5 mb-3.5">
                    <div class="flex justify-between"><span>Masuk:</span><strong><?= date('d/m/Y H:i', strtotime($nota_modal['created_at'])) ?> WIB</strong></div>
                    <div class="flex justify-between"><span>Estimasi Selesai:</span><strong><?= date('d/m/Y H:i', strtotime($nota_modal['estimasi_selesai'])) ?> WIB</strong></div>
                    <div class="flex justify-between"><span>Pelanggan:</span><strong><?= e($nota_modal['nama_pelanggan']) ?></strong></div>
                    <div class="flex justify-between"><span>No. WA:</span><span><?= e($nota_modal['no_wa_pelanggan']) ?></span></div>
                    <div class="flex justify-between"><span>Paket:</span><strong><?= e($nota_modal['nama_layanan']) ?> (<?= format_rupiah($nota_modal['harga_per_kg']) ?>/kg)</strong></div>
                    <div class="flex justify-between"><span>Berat:</span><strong><?= e($nota_modal['berat_kg']) ?> Kg</strong></div>
                    <div class="flex justify-between"><span>Biaya Cucian:</span><strong><?= format_rupiah($nota_modal['biaya_cucian'] ?? ((float)$nota_modal['total_biaya'] - (float)$nota_modal['ongkos_kirim'])) ?></strong></div>
                    <div class="flex justify-between"><span>Ongkos Kirim:</span><strong><?= (float)$nota_modal['ongkos_kirim'] > 0 ? format_rupiah($nota_modal['ongkos_kirim']) : 'Gratis' ?></strong></div>
                    <div class="flex justify-between"><span>Pembayaran:</span><strong><?= e($nota_modal['status_pembayaran']) ?> (<?= e($nota_modal['metode_pembayaran']) ?>)</strong></div>
                </div>
                <?php if (!empty($nota_modal['detail_items'])): ?>
                    <div class="border-b-2 border-dashed border-slate-200 pb-3 mb-3 space-y-1 text-xs">
                        <span class="font-extrabold text-slate-800 block mb-1">Detil Item Cucian:</span>
                        <?php foreach ($nota_modal['detail_items'] as $ndi): ?>
                            <div class="flex justify-between gap-2 text-slate-700">
                                <span><?= e($ndi['nama_item']) ?><?= !empty($ndi['catatan']) ? ' (' . e($ndi['catatan']) . ')' : '' ?></span>
                                <strong class="shrink-0">&times;<?= (int)$ndi['jumlah'] ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="flex justify-between items-center text-sm sm:text-base font-extrabold text-slate-900 mb-5">
                    <span>TOTAL</span>
                    <span class="text-blue-600 text-base sm:text-lg"><?= format_rupiah($nota_modal['total_biaya']) ?></span>
                </div>
                <div class="flex gap-2.5 no-print">
                    <button onclick="window.print()" class="flex-1 min-h-[44px] py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-xs">
                        Cetak
                    </button>
                    <button onclick="document.getElementById('modal-nota').remove()" class="flex-1 min-h-[44px] py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-extrabold rounded-2xl text-xs">
                        Tutup
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>


    <!-- Modal Detil Pemesanan Cucian -->
    <?php if ($detail_modal): ?>
        <div id="modal-detail" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-[26px] max-w-2xl w-full p-5 sm:p-7 border border-slate-200 shadow-2xl my-auto max-h-[92vh] overflow-y-auto space-y-4">
                <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3.5">
                    <div>
                        <span class="text-[11px] font-extrabold uppercase tracking-wider text-blue-600 block">Detil Pemesanan Cucian</span>
                        <h3 class="font-mono font-extrabold text-xl text-slate-900"><?= e($detail_modal['nomor_nota']) ?></h3>
                        <p class="text-xs text-slate-500 mt-0.5"><?= e($detail_modal['nama_pelanggan']) ?> &bull; <?= e($detail_modal['no_wa_pelanggan']) ?></p>
                    </div>
                    <a href="dashboard.php" class="w-9 h-9 rounded-full bg-slate-100 hover:bg-slate-200 flex items-center justify-center text-slate-600 font-bold text-lg shrink-0">&times;</a>
                </div>

                <!-- Ringkasan Pesanan -->
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 bg-slate-50 p-3.5 rounded-2xl border border-slate-200/80 text-xs">
                    <div>
                        <span class="text-slate-400 block">Paket</span>
                        <strong class="text-slate-900"><?= e($detail_modal['nama_layanan']) ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Status</span>
                        <strong class="text-blue-700"><?= e($detail_modal['status_pengerjaan']) ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Berat</span>
                        <strong class="text-slate-900"><?= $detail_modal['berat_kg'] !== null ? e($detail_modal['berat_kg']) . ' Kg' : 'Menunggu' ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Total Biaya</span>
                        <strong class="text-blue-700"><?= format_rupiah($detail_modal['total_biaya']) ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Biaya Cuci</span>
                        <strong class="text-slate-800"><?= $detail_modal['biaya_cucian'] !== null ? format_rupiah($detail_modal['biaya_cucian']) : '-' ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Ongkos Kirim</span>
                        <strong class="text-slate-800"><?= (float)$detail_modal['ongkos_kirim'] > 0 ? format_rupiah($detail_modal['ongkos_kirim']) : 'Gratis' ?></strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Pembayaran</span>
                        <strong class="<?= $detail_modal['status_pembayaran'] === 'Lunas' ? 'text-emerald-600' : 'text-amber-600' ?>">
                            <?= e($detail_modal['status_pembayaran'] ?? 'Belum Lunas') ?><?= !empty($detail_modal['metode_pembayaran']) ? ' (' . e($detail_modal['metode_pembayaran']) . ')' : '' ?>
                        </strong>
                    </div>
                    <div>
                        <span class="text-slate-400 block">Estimasi Selesai</span>
                        <strong class="text-slate-900"><?= $detail_modal['estimasi_selesai'] ? date('d M, H:i', strtotime($detail_modal['estimasi_selesai'])) : '-' ?></strong>
                    </div>
                </div>

                <!-- Rincian Item Cucian -->
                <div class="space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <h4 class="text-sm font-extrabold text-slate-900">Rincian Item Cucian</h4>
                        <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-700">
                            <?= count($detail_modal['items']) ?> jenis &bull; <?= !empty($detail_modal['items']) ? array_sum(array_column($detail_modal['items'], 'jumlah')) : 0 ?> pcs
                        </span>
                    </div>

                    <?php if (empty($detail_modal['items'])): ?>
                        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 text-xs text-slate-500 text-center">
                            Belum ada item cucian dicatat pada nota ini.
                        </div>
                    <?php else: ?>
                        <div class="divide-y divide-slate-100 border border-slate-200 rounded-2xl overflow-hidden bg-white">
                            <?php foreach ($detail_modal['items'] as $di): ?>
                                <div class="p-3 flex items-center justify-between gap-3 text-xs">
                                    <div class="min-w-0">
                                        <strong class="text-slate-900 block"><?= e($di['nama_item']) ?></strong>
                                        <?php if (!empty($di['catatan'])): ?>
                                            <span class="text-[11px] text-slate-500 block"><?= e($di['catatan']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex items-center gap-2.5 shrink-0">
                                        <span class="px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 font-extrabold">&times;<?= (int)$di['jumlah'] ?></span>
                                        <form method="POST" action="dashboard.php" onsubmit="return confirm('Hapus item ini?')">
                                            <input type="hidden" name="action" value="hapus_detail_item">
                                            <input type="hidden" name="pesanan_id" value="<?= (int)$detail_modal['id'] ?>">
                                            <input type="hidden" name="detail_id" value="<?= (int)$di['id'] ?>">
                                            <button type="submit" class="w-7 h-7 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold" title="Hapus">&times;</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Form Tambah Item Baru -->
                    <form method="POST" action="dashboard.php" class="grid grid-cols-12 gap-2 bg-blue-50/60 p-3 rounded-2xl border border-blue-200">
                        <input type="hidden" name="action" value="tambah_detail_item">
                        <input type="hidden" name="pesanan_id" value="<?= (int)$detail_modal['id'] ?>">
                        <input type="text" name="nama_item" required placeholder="Tambah item (cth: Jaket)" class="col-span-5 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                        <input type="number" name="jumlah" min="1" value="1" required class="col-span-2 min-h-[40px] px-2 py-2 rounded-xl bg-white border border-slate-200 text-xs text-center focus:border-blue-600 focus:outline-none">
                        <input type="text" name="catatan_item" placeholder="Catatan" class="col-span-3 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                        <button type="submit" class="col-span-2 min-h-[40px] bg-blue-600 hover:bg-blue-700 text-white text-xs font-extrabold rounded-xl transition">Tambah</button>
                    </form>
                </div>

                <!-- Catatan Umum Pesanan -->
                <form method="POST" action="dashboard.php" class="space-y-1.5">
                    <input type="hidden" name="action" value="update_catatan_pesanan">
                    <input type="hidden" name="pesanan_id" value="<?= (int)$detail_modal['id'] ?>">
                    <label class="text-xs font-extrabold text-slate-800 block">Catatan Umum Pesanan</label>
                    <div class="flex gap-2">
                        <input type="text" name="catatan_pesanan" value="<?= e($detail_modal['catatan_pesanan'] ?? '') ?>" placeholder="Parfum, pisah warna, perlakuan khusus..." class="flex-1 min-h-[40px] px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs focus:bg-white focus:border-blue-600 focus:outline-none">
                        <button type="submit" class="min-h-[40px] px-4 bg-slate-950 hover:bg-blue-700 text-white text-xs font-extrabold rounded-xl transition shrink-0">Simpan</button>
                    </div>
                </form>

                <?php if (!empty($detail_modal['logs'])): ?>
                    <details class="pt-1">
                        <summary class="text-xs font-bold text-blue-600 cursor-pointer select-none">Riwayat Status Pesanan (<?= count($detail_modal['logs']) ?>)</summary>
                        <ol class="relative border-l-2 border-blue-200 ml-2 mt-2 space-y-1.5">
                            <?php foreach ($detail_modal['logs'] as $log): ?>
                                <li class="ml-4 text-xs">
                                    <div class="absolute w-2.5 h-2.5 bg-blue-600 rounded-full -left-[6px] mt-1"></div>
                                    <span class="text-slate-400"><?= date('d M, H:i', strtotime($log['waktu_perubahan'])) ?> WIB</span>
                                    <strong class="text-slate-800 block"><?= e($log['status_baru']) ?></strong>
                                    <?php if (!empty($log['keterangan'])): ?>
                                        <span class="text-slate-500"><?= e($log['keterangan']) ?></span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>

                <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
                    <a href="dashboard.php" class="min-h-[42px] px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-extrabold rounded-2xl text-xs flex items-center">Tutup</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script>
        const TARIF_ONGKIR_KASIR = <?= json_encode($tarif_ongkir_list) ?>;

        function openSection(name) {
            const sections = ['antrean', 'input', 'kurir'];
            sections.forEach(s => {
                const el = document.getElementById('sec-' + s);
                const btn = document.getElementById('btn-sec-' + s);
                const mobBtn = document.getElementById('mob-btn-' + s);

                if (s === name) {
                    el.classList.remove('hidden');
                    if (s !== 'antrean') el.classList.add('grid');
                    if (btn) btn.className = 'px-5 py-3 rounded-2xl text-sm font-extrabold bg-blue-600 text-white shadow-xs transition flex items-center gap-2';
                    if (mobBtn) mobBtn.className = 'flex flex-col items-center justify-center py-1.5 rounded-xl text-[11px] font-extrabold text-blue-600 bg-blue-50 relative';
                } else {
                    el.classList.add('hidden');
                    el.classList.remove('grid');
                    if (btn) btn.className = 'px-5 py-3 rounded-2xl text-sm font-extrabold text-slate-600 hover:bg-slate-100 transition flex items-center gap-2';
                    if (mobBtn) mobBtn.className = 'flex flex-col items-center justify-center py-1.5 rounded-xl text-[11px] font-bold text-slate-600 relative';
                }
            });
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function bukaAturAntarUntukNota(pesananId) {
            openSection('kurir');
            const sel = document.getElementById('admin-select-pesanan');
            if (sel) {
                sel.value = pesananId;
                isiAlamatSebelumnya();
            }
        }

        function isiAlamatSebelumnya() {
            const sel = document.getElementById('admin-select-pesanan');
            if (!sel || sel.selectedIndex < 0) return;
            const opt = sel.options[sel.selectedIndex];
            const alamat = opt.getAttribute('data-alamat') || '';
            const lat = opt.getAttribute('data-lat') || '';
            const lng = opt.getAttribute('data-lng') || '';

            const alamatEl = document.getElementById('admin-alamat-tujuan');
            const latEl = document.getElementById('admin-pin-lat');
            const lngEl = document.getElementById('admin-pin-lng');
            const badgeEl = document.getElementById('admin-pin-badge');

            if (alamatEl) alamatEl.value = alamat;
            if (latEl) latEl.value = lat;
            if (lngEl) lngEl.value = lng;
            if (badgeEl) {
                if (lat && lng) badgeEl.classList.remove('hidden');
                else badgeEl.classList.add('hidden');
            }
        }

        function otomatisPilihZonaDariJarak() {
            const jarakInput = document.getElementById('input-jarak-manual');
            const zonaSelect = document.getElementById('input-ongkir-zona');
            if (!jarakInput || !zonaSelect) return;

            const val = parseFloat(jarakInput.value);
            if (isNaN(val) || jarakInput.value.trim() === '') {
                zonaSelect.value = '0';
                hitungEstimasiBiaya();
                return;
            }

            for (const t of TARIF_ONGKIR_KASIR) {
                const max = t.jarak_max_km !== null ? parseFloat(t.jarak_max_km) : null;
                if (max === null || val <= max) {
                    zonaSelect.value = String(t.id);
                    break;
                }
            }
            hitungEstimasiBiaya();
        }

        function hitungEstimasiBiaya() {
            const select = document.getElementById('input-layanan');
            const berat = parseFloat(document.getElementById('input-berat').value) || 0;
            const harga = parseFloat(select.options[select.selectedIndex].getAttribute('data-harga')) || 0;
            const zonaSelect = document.getElementById('input-ongkir-zona');
            const ongkir = zonaSelect ? (parseFloat(zonaSelect.options[zonaSelect.selectedIndex].getAttribute('data-ongkir')) || 0) : 0;
            const total = (berat * harga) + ongkir;
            document.getElementById('preview-biaya').innerText = 'Rp ' + total.toLocaleString('id-ID');
        }

        function filterAntrean() {
            const keyword = document.getElementById('search-antrean').value.toLowerCase();
            const items = document.querySelectorAll('.antrean-item');
            items.forEach(item => {
                const text = item.innerText.toLowerCase();
                item.style.display = text.includes(keyword) ? '' : 'none';
            });
        }

        function tambahBarisDetailKasir() {
            const container = document.getElementById('kasir-detail-list');
            if (!container) return;
            const row = document.createElement('div');
            row.className = 'grid grid-cols-12 gap-2 detail-row';
            row.innerHTML = `
                <input type="text" name="detail_nama[]" placeholder="Nama item (cth: Kaos)" class="col-span-5 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                <input type="number" name="detail_jumlah[]" min="1" value="1" placeholder="Jml" class="col-span-2 min-h-[40px] px-2 py-2 rounded-xl bg-white border border-slate-200 text-xs text-center focus:border-blue-600 focus:outline-none">
                <input type="text" name="detail_catatan[]" placeholder="Catatan (opsional)" class="col-span-4 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                <button type="button" onclick="hapusBarisDetailKasir(this)" class="col-span-1 min-h-[40px] rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold text-sm" title="Hapus">&times;</button>
            `;
            container.appendChild(row);
        }

        function hapusBarisDetailKasir(btn) {
            const row = btn.closest('.detail-row');
            const container = row.parentElement;
            if (container.querySelectorAll('.detail-row').length > 1) {
                row.remove();
            } else {
                row.querySelectorAll('input[type="text"]').forEach(inp => inp.value = '');
                const num = row.querySelector('input[type="number"]');
                if (num) num.value = 1;
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            isiAlamatSebelumnya();
        });
    </script>
</body>
</html>
