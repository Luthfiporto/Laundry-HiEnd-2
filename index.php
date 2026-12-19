<?php
// index.php — Portal Pelanggan Modern App-Style + Pemilih Titik Peta Google Maps + Automatisasi Ongkir & Info Tarif
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$layanan_list = $pdo->query("SELECT * FROM layanan ORDER BY tingkat_prioritas ASC")->fetchAll();
$tarif_ongkir_list = $pdo->query("SELECT * FROM tarif_ongkir ORDER BY jarak_min_km ASC")->fetchAll();
$kategori_cucian_list = $pdo->query("SELECT * FROM kategori_cucian ORDER BY id ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // UC-05: Pengajuan Jemput Cucian Kotor (Otomatis Hitung Ongkos Jemput)
    if ($action === 'request_jemput') {
        $nama = trim($_POST['nama_pelanggan'] ?? '');
        $no_wa = trim($_POST['no_wa_pelanggan'] ?? '');
        $layanan_id = (int)($_POST['layanan_id'] ?? 0);
        $jadwal = $_POST['jadwal_waktu'] ?? '';
        $alamat = trim($_POST['alamat_tujuan'] ?? '');
        $lat = trim($_POST['pin_lat'] ?? '');
        $lng = trim($_POST['pin_lng'] ?? '');
        $catatan = trim($_POST['catatan_pelanggan'] ?? '');
        $catatan_pesanan = trim($_POST['catatan_pesanan'] ?? '');
        $detail_nama = $_POST['detail_nama'] ?? [];
        $detail_jumlah = $_POST['detail_jumlah'] ?? [];
        $detail_catatan = $_POST['detail_catatan'] ?? [];

        if ($nama === '' || $no_wa === '' || $layanan_id <= 0 || $jadwal === '' || $alamat === '') {
            set_flash('error', 'Mohon lengkapi semua kolom yang bertanda bintang (*).');
        } else {
            try {
                $pdo->beginTransaction();
                $nomor_nota = generate_nomor_nota($pdo);
                $now = date('Y-m-d H:i:s');
                $alamat_lengkap_pin = gabung_alamat_dengan_pin($alamat, $lat, $lng);

                // Automatisasi jarak & ongkos penjemputan dari titik pin peta
                $ongkir_info = hitung_ongkir_dari_koordinat($pdo, $lat, $lng);
                $ongkos_jemput = $ongkir_info['biaya_ongkir'];
                $jarak_km = $ongkir_info['jarak_km'];

                $stmt = $pdo->prepare("INSERT INTO pesanan (nomor_nota, nama_pelanggan, no_wa_pelanggan, layanan_id, berat_kg, biaya_cucian, ongkos_kirim, jarak_km, total_biaya, status_pengerjaan, catatan_pesanan, created_at, updated_at) VALUES (?, ?, ?, ?, NULL, NULL, ?, ?, NULL, 'Menunggu Penjemputan', ?, ?, ?)");
                $stmt->execute([$nomor_nota, $nama, $no_wa, $layanan_id, $ongkos_jemput, $jarak_km, $catatan_pesanan !== '' ? $catatan_pesanan : null, $now, $now]);
                $pesanan_id = $pdo->lastInsertId();

                // Simpan rincian / detil item cucian jika diisi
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

                $ket_ongkir = $ongkos_jemput > 0
                    ? "Ongkos jemput otomatis: " . format_rupiah($ongkos_jemput) . " ({$jarak_km} km)"
                    : "Gratis ongkos jemput" . ($jarak_km !== null ? " ({$jarak_km} km)" : "");

                $stmtLog = $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, NULL, 'Menunggu Penjemputan', NULL, ?, ?)");
                $stmtLog->execute([$pesanan_id, "Pelanggan memesan penjemputan cucian dari rumah. {$ket_ongkir}", $now]);

                $stmtKurir = $pdo->prepare("INSERT INTO penugasan_kurir (pesanan_id, kurir_id, jenis_tugas, jadwal_waktu, alamat_tujuan, jarak_km, biaya_ongkir, catatan_pelanggan, status_pengantaran) VALUES (?, NULL, 'Jemput', ?, ?, ?, ?, ?, 'Menunggu Verifikasi Karyawan')");
                $stmtKurir->execute([$pesanan_id, $jadwal, $alamat_lengkap_pin, $jarak_km, $ongkos_jemput, $catatan]);

                $pdo->commit();
                $info_biaya_jemput = $ongkos_jemput > 0 ? " Estimasi ongkos jemput: <strong>" . format_rupiah($ongkos_jemput) . "</strong>." : " <strong>Gratis ongkos jemput!</strong>";
                set_flash('success', "Permintaan jemput berhasil!{$info_biaya_jemput} Simpan Nomor Nota Anda: <strong>{$nomor_nota}</strong>.");
                header("Location: index.php?q=" . urlencode($nomor_nota));
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                set_flash('error', 'Terjadi kendala sistem: ' . $e->getMessage());
            }
        }
        header('Location: index.php');
        exit;
    }

    // UC-05: Pengajuan Antar Cucian Selesai (Otomatis Hitung Ongkos Kirim & Integrasi ke Total Tagihan)
    if ($action === 'request_antar') {
        $nomor_nota = strtoupper(trim($_POST['nomor_nota_antar'] ?? ''));
        $jadwal = $_POST['jadwal_waktu_antar'] ?? '';
        $alamat = trim($_POST['alamat_tujuan_antar'] ?? '');
        $lat = trim($_POST['pin_lat_antar'] ?? '');
        $lng = trim($_POST['pin_lng_antar'] ?? '');
        $catatan = trim($_POST['catatan_pelanggan_antar'] ?? '');

        $stmt = $pdo->prepare("SELECT * FROM pesanan WHERE nomor_nota = ?");
        $stmt->execute([$nomor_nota]);
        $pesanan = $stmt->fetch();

        if (!$pesanan) {
            set_flash('error', 'Nomor Nota tidak ditemukan. Periksa kembali tulisan nota Anda (contoh: INV-2026-0002).');
        } elseif ($pesanan['status_pengerjaan'] !== 'Siap Diambil/Diantar') {
            set_flash('error', 'Cucian Anda belum selesai dicuci/disetrika. Pengantaran hanya bisa dipesan jika status sudah "Siap Diambil/Diantar". Status saat ini: ' . $pesanan['status_pengerjaan']);
        } else {
            $cek = $pdo->prepare("SELECT id FROM penugasan_kurir WHERE pesanan_id = ? AND jenis_tugas = 'Antar' AND status_pengantaran NOT IN ('Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')");
            $cek->execute([$pesanan['id']]);
            if ($cek->fetch()) {
                set_flash('error', 'Permintaan antar untuk nota ini sudah masuk dan sedang diproses.');
            } else {
                try {
                    $pdo->beginTransaction();
                    $now = date('Y-m-d H:i:s');
                    $alamat_lengkap_pin = gabung_alamat_dengan_pin($alamat, $lat, $lng);

                    // Automatisasi jarak & ongkos antar dari titik pin peta
                    $ongkir_info = hitung_ongkir_dari_koordinat($pdo, $lat, $lng);
                    $ongkos_antar = $ongkir_info['biaya_ongkir'];
                    $jarak_km = $ongkir_info['jarak_km'];

                    $stmtIns = $pdo->prepare("INSERT INTO penugasan_kurir (pesanan_id, kurir_id, jenis_tugas, jadwal_waktu, alamat_tujuan, jarak_km, biaya_ongkir, catatan_pelanggan, status_pengantaran) VALUES (?, NULL, 'Antar', ?, ?, ?, ?, ?, 'Menunggu Verifikasi Karyawan')");
                    $stmtIns->execute([$pesanan['id'], $jadwal, $alamat_lengkap_pin, $jarak_km, $ongkos_antar, $catatan]);

                    // Integrasi ongkos antar ke total tagihan pesanan & transaksi pembayaran
                    $new_ongkir = (float)$pesanan['ongkos_kirim'] + $ongkos_antar;
                    $biaya_cuci = $pesanan['biaya_cucian'] !== null ? (float)$pesanan['biaya_cucian'] : ((float)$pesanan['total_biaya'] - (float)$pesanan['ongkos_kirim']);
                    $new_total = $biaya_cuci + $new_ongkir;
                    $new_jarak = $jarak_km ?? $pesanan['jarak_km'];

                    $pdo->prepare("UPDATE pesanan SET biaya_cucian = ?, ongkos_kirim = ?, jarak_km = ?, total_biaya = ?, updated_at = ? WHERE id = ?")
                        ->execute([$biaya_cuci, $new_ongkir, $new_jarak, $new_total, $now, $pesanan['id']]);

                    $pdo->prepare("UPDATE transaksi_pembayaran SET nominal_bayar = ? WHERE pesanan_id = ?")
                        ->execute([$new_total, $pesanan['id']]);

                    $ket_ongkir = $ongkos_antar > 0
                        ? "Ongkos antar otomatis: " . format_rupiah($ongkos_antar) . " ({$jarak_km} km)"
                        : "Gratis ongkos antar" . ($jarak_km !== null ? " ({$jarak_km} km)" : "");

                    $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, ?, ?, NULL, ?, ?)")
                        ->execute([$pesanan['id'], $pesanan['status_pengerjaan'], $pesanan['status_pengerjaan'], "Pelanggan memesan pengantaran. {$ket_ongkir}", $now]);

                    $pdo->commit();
                    $info_ongkir = $ongkos_antar > 0 ? " Ongkos antar otomatis: <strong>" . format_rupiah($ongkos_antar) . "</strong>." : " <strong>Gratis ongkos antar!</strong>";
                    set_flash('success', "Permintaan antar berhasil dikirim!{$info_ongkir} Titik lokasi Anda sudah terkunci untuk kurir.");
                } catch (Exception $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Gagal memproses permintaan antar: ' . $e->getMessage());
                }
            }
        }
        header("Location: index.php?q=" . urlencode($nomor_nota));
        exit;
    }

    // UC-07: Konfirmasi Penerimaan Cucian
    if ($action === 'konfirmasi_terima') {
        $tugas_id = (int)($_POST['tugas_id'] ?? 0);
        $pesanan_id = (int)($_POST['pesanan_id'] ?? 0);
        $q_redirect = trim($_POST['q_redirect'] ?? '');

        $stmt = $pdo->prepare("SELECT * FROM penugasan_kurir WHERE id = ? AND pesanan_id = ? AND status_pengantaran = 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'");
        $stmt->execute([$tugas_id, $pesanan_id]);
        $tugas = $stmt->fetch();

        if ($tugas) {
            try {
                $pdo->beginTransaction();
                $now = date('Y-m-d H:i:s');

                $pdo->prepare("UPDATE penugasan_kurir SET status_pengantaran = 'Diterima Pelanggan / Selesai' WHERE id = ?")->execute([$tugas_id]);
                
                $pStmt = $pdo->prepare("SELECT status_pengerjaan FROM pesanan WHERE id = ?");
                $pStmt->execute([$pesanan_id]);
                $old_status = $pStmt->fetchColumn();

                $pdo->prepare("UPDATE pesanan SET status_pengerjaan = 'Selesai', updated_at = ? WHERE id = ?")->execute([$now, $pesanan_id]);

                $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, ?, 'Selesai', NULL, 'Pelanggan mengonfirmasi cucian telah diterima dengan baik', ?)")->execute([$pesanan_id, $old_status, $now]);

                $pdo->commit();
                set_flash('success', 'Terima kasih! Konfirmasi penerimaan tercatat dan pesanan dinyatakan Selesai.');
            } catch (Exception $e) {
                $pdo->rollBack();
                set_flash('error', 'Terjadi kesalahan saat menyimpan konfirmasi.');
            }
        }
        header("Location: index.php?q=" . urlencode($q_redirect));
        exit;
    }
}

// UC-04: Pencarian Status Pesanan
$search_query = trim($_GET['q'] ?? '');
$hasil_pesanan = [];
$search_performed = false;

if ($search_query !== '') {
    $search_performed = true;
    $variants = normalize_wa_variants($search_query);
    $placeholders = implode(',', array_fill(0, count($variants), '?'));
    $params = array_merge([strtoupper($search_query)], $variants);

    $stmt = $pdo->prepare("
        SELECT p.*, l.nama_layanan, l.estimasi_jam,
               tp.status_pembayaran, tp.metode_pembayaran, tp.nominal_bayar
        FROM pesanan p
        JOIN layanan l ON p.layanan_id = l.id
        LEFT JOIN transaksi_pembayaran tp ON tp.pesanan_id = p.id
        WHERE p.nomor_nota = ? OR p.no_wa_pelanggan IN ($placeholders)
        ORDER BY p.created_at DESC
    ");
    $stmt->execute($params);
    $hasil_pesanan = $stmt->fetchAll();

    foreach ($hasil_pesanan as &$row) {
        $stmtLog = $pdo->prepare("
            SELECT lsp.*, u.nama_lengkap AS nama_petugas 
            FROM log_status_pesanan lsp 
            LEFT JOIN users u ON lsp.diubah_oleh = u.id 
            WHERE lsp.pesanan_id = ? 
            ORDER BY lsp.waktu_perubahan DESC, lsp.id DESC
        ");
        $stmtLog->execute([$row['id']]);
        $row['logs'] = $stmtLog->fetchAll();

        $stmtKurir = $pdo->prepare("
            SELECT pk.*, u.nama_lengkap AS nama_kurir, u.no_hp AS hp_kurir 
            FROM penugasan_kurir pk 
            LEFT JOIN users u ON pk.kurir_id = u.id 
            WHERE pk.pesanan_id = ? 
            ORDER BY pk.id DESC
        ");
        $stmtKurir->execute([$row['id']]);
        $row['tugas_kurir'] = $stmtKurir->fetchAll();

        $stmtDet = $pdo->prepare("SELECT * FROM detail_pesanan WHERE pesanan_id = ? ORDER BY id ASC");
        $stmtDet->execute([$row['id']]);
        $row['detail_items'] = $stmtDet->fetchAll();
    }
    unset($row);
}

$flash = get_flash();
$steps_order = [
    'Menunggu Penjemputan',
    'Ditimbang',
    'Sedang Dicuci',
    'Sedang Disetrika',
    'Siap Diambil/Diantar',
    'Selesai'
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Laundry HiEnd 2 — Cuci Bersih & Antar-Jemput</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin=""/>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .hero-gradient {
            background: linear-gradient(180deg, #04328C 0%, #0D56D9 54%, #5AA0FA 88%, #F3F7FD 100%);
        }
        .bubble-glass {
            background: radial-gradient(circle at 30% 30%, rgba(255,255,255,0.45), rgba(255,255,255,0.08) 65%, rgba(255,255,255,0.25));
            box-shadow: inset 0 0 12px rgba(255,255,255,0.4);
        }
        @keyframes floatSlow {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-6px); }
        }
        .animate-float { animation: floatSlow 4s ease-in-out infinite; }
    </style>
</head>
<body class="bg-[#F3F7FD] text-slate-800 antialiased min-h-[100dvh] flex flex-col pb-20 sm:pb-0">

    <!-- HERO HEADER -->
    <div class="hero-gradient relative overflow-hidden pb-12 sm:pb-14 pt-3 sm:pt-4">
        <div class="bubble-glass w-14 h-14 rounded-full absolute top-14 left-4 opacity-50 pointer-events-none"></div>
        <div class="bubble-glass w-9 h-9 rounded-full absolute top-28 right-8 opacity-60 pointer-events-none"></div>
        <div class="bubble-glass w-20 h-20 rounded-full absolute top-44 -right-6 opacity-40 pointer-events-none hidden sm:block"></div>

        <!-- Navbar -->
        <nav class="max-w-4xl mx-auto px-4 sm:px-6 h-14 flex items-center justify-between gap-2 relative z-20">
            <a href="index.php" class="flex items-center gap-2 text-white min-w-0">
                <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-white text-[#0D56D9] flex items-center justify-center shadow-md shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 6a2 2 0 1 0-2-2c0 .74.4 1.39 1 1.73V7l-7 4.2a1.5 1.5 0 0 0 .77 2.8h14.46a1.5 1.5 0 0 0 .77-2.8L13 7"/>
                        <path d="M18 3l.6 1.4L20 5l-1.4.6L18 7l-.6-1.4L16 5l1.4-.6L18 3z" fill="currentColor" stroke="none"/>
                    </svg>
                </div>
                <div class="truncate">
                    <span class="font-extrabold text-base sm:text-xl tracking-tight block leading-none truncate">Laundry HiEnd 2</span>
                    <span class="text-[11px] text-blue-100 font-medium block truncate">Cuci Bersih & Wangi</span>
                </div>
            </a>

            <a href="login.php" class="inline-flex items-center gap-1.5 min-h-[40px] px-3.5 sm:px-4 py-2 rounded-full text-xs font-bold text-white bg-white/15 hover:bg-white/25 active:scale-95 backdrop-blur-md border border-white/25 transition shrink-0">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                <span>Login Staf</span>
            </a>
        </nav>

        <!-- Hero Visual -->
        <div class="max-w-4xl mx-auto px-4 sm:px-6 pt-3 sm:pt-5 pb-3 text-center relative z-10">
            <div class="relative inline-block animate-float mb-1.5">
                <svg class="w-7 h-7 sm:w-9 sm:h-9 text-white absolute -top-1 -right-4 drop-shadow" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M12 2L14.5 9.5L22 12L14.5 14.5L12 22L9.5 14.5L2 12L9.5 9.5L12 2Z"/>
                </svg>
                <svg class="w-28 h-24 sm:w-40 sm:h-32 mx-auto drop-shadow-xl" viewBox="0 0 200 170" fill="none">
                    <defs>
                        <linearGradient id="clothTop" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#93C5FD"/>
                            <stop offset="100%" stop-color="#3B82F6"/>
                        </linearGradient>
                        <linearGradient id="clothMid" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#60A5FA"/>
                            <stop offset="100%" stop-color="#2563EB"/>
                        </linearGradient>
                        <linearGradient id="basketBody" x1="0" y1="0" x2="1" y2="0">
                            <stop offset="0%" stop-color="#F8FAFC"/>
                            <stop offset="60%" stop-color="#E2E8F0"/>
                            <stop offset="100%" stop-color="#CBD5E1"/>
                        </linearGradient>
                        <linearGradient id="towelHang" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#38BDF8"/>
                            <stop offset="100%" stop-color="#0284C7"/>
                        </linearGradient>
                    </defs>
                    <rect x="46" y="42" width="108" height="26" rx="13" fill="url(#clothMid)"/>
                    <rect x="54" y="24" width="92" height="24" rx="12" fill="url(#clothTop)"/>
                    <path d="M36 64H164L151 140C149.5 148 143 154 135 154H65C57 154 50.5 148 49 140L36 64Z" fill="url(#basketBody)"/>
                    <rect x="30" y="56" width="140" height="14" rx="7" fill="#FFFFFF"/>
                    <rect x="55" y="82" width="32" height="6" rx="3" fill="#CBD5E1"/>
                    <rect x="58" y="98" width="32" height="6" rx="3" fill="#CBD5E1"/>
                    <rect x="61" y="114" width="32" height="6" rx="3" fill="#CBD5E1"/>
                    <rect x="64" y="130" width="32" height="6" rx="3" fill="#CBD5E1"/>
                    <path d="M108 56H140V122C140 127.5 135.5 132 130 132H118C112.5 132 108 127.5 108 122V56Z" fill="url(#towelHang)"/>
                </svg>
            </div>

            <h1 class="text-xl sm:text-3xl font-extrabold text-white tracking-tight leading-snug">
                Cuci Bersih & Antar-Jemput
            </h1>
            <p class="text-blue-50 text-xs sm:text-sm max-w-sm mx-auto mt-1 font-medium">
                Cek status cucian atau pesan kurir tanpa perlu login.
            </p>
        </div>

        <!-- KARTU LACAK CUCIAN -->
        <div id="lacak-section" class="max-w-3xl mx-auto px-4 sm:px-6 mt-2 sm:mt-4 relative z-20">
            <div class="bg-white rounded-[24px] sm:rounded-[28px] p-4 sm:p-6 shadow-xl shadow-blue-950/10 border border-white">
                <div class="flex items-center justify-between gap-3 mb-3">
                    <div>
                        <span class="inline-flex items-center gap-1.5 text-[10px] sm:text-[11px] font-extrabold uppercase tracking-wider text-blue-600 bg-blue-50 px-2.5 py-0.5 rounded-full mb-1">
                            <span class="w-1.5 h-1.5 rounded-full bg-blue-600 animate-ping"></span>
                            Tanpa Login
                        </span>
                        <h2 class="text-base sm:text-xl font-extrabold text-slate-900">
                            Lacak Status Cucian
                        </h2>
                    </div>
                    <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-2xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
                        <svg class="w-5 h-5 sm:w-6 sm:h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="7" fill="#DBEAFE"/>
                            <path d="M20 20l-3.5-3.5"/>
                        </svg>
                    </div>
                </div>

                <form method="GET" action="index.php" class="space-y-2.5">
                    <div class="flex flex-col sm:flex-row gap-2">
                        <input type="text" id="input-lacak" name="q" value="<?= e($search_query) ?>" required 
                               placeholder="No. Nota atau No. WA (08...)" 
                               class="w-full sm:flex-1 min-h-[48px] px-4 py-3 rounded-2xl bg-slate-100/90 border-2 border-transparent focus:border-blue-600 focus:bg-white focus:outline-none text-base sm:text-sm font-semibold text-slate-900 placeholder:text-slate-400 transition">
                        <button type="submit" class="w-full sm:w-auto min-h-[48px] px-6 py-3 bg-slate-950 hover:bg-blue-700 active:scale-[0.99] text-white font-bold rounded-2xl transition text-sm shadow-sm flex items-center justify-center gap-2 shrink-0">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                            Cek Status
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
                        <span>Coba:</span>
                        <button type="button" onclick="isiContoh('INV-2026-0001')" class="min-h-[32px] px-2.5 py-1 rounded-full bg-blue-50 hover:bg-blue-100 text-blue-700 font-mono font-bold transition">INV-2026-0001</button>
                        <button type="button" onclick="isiContoh('INV-2026-0002')" class="min-h-[32px] px-2.5 py-1 rounded-full bg-blue-50 hover:bg-blue-100 text-blue-700 font-mono font-bold transition">INV-2026-0002</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- KONTEN UTAMA -->
    <main class="flex-1 max-w-3xl w-full mx-auto px-4 sm:px-6 -mt-5 sm:-mt-6 pb-10 space-y-5 relative z-20">

        <?php if ($flash): ?>
            <div class="p-3.5 sm:p-4 rounded-2xl border shadow-md flex items-start gap-2.5 <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900' ?>">
                <div class="w-6 h-6 rounded-full flex items-center justify-center shrink-0 mt-0.5 text-xs font-bold <?= $flash['type'] === 'success' ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white' ?>">
                    <?= $flash['type'] === 'success' ? '✓' : '!' ?>
                </div>
                <div class="flex-1 text-xs sm:text-sm leading-relaxed"><?= $flash['message'] ?></div>
                <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600 text-lg font-bold leading-none px-1">&times;</button>
            </div>
        <?php endif; ?>

        <!-- HASIL LACAK CUCIAN -->
        <?php if ($search_performed): ?>
            <section class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-6 shadow-lg shadow-slate-200/50 space-y-4">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div class="flex items-center gap-2.5">
                        <a href="index.php" class="w-9 h-9 rounded-full bg-slate-100 hover:bg-slate-200 flex items-center justify-center text-slate-700 font-bold text-sm transition shrink-0">&larr;</a>
                        <div>
                            <h2 class="font-extrabold text-slate-900 text-base sm:text-lg">Hasil Pencarian</h2>
                            <p class="text-xs text-slate-500"><?= count($hasil_pesanan) ?> pesanan ditemukan</p>
                        </div>
                    </div>
                </div>

                <?php if (empty($hasil_pesanan)): ?>
                    <div class="p-5 sm:p-6 bg-amber-50/70 border border-amber-200 rounded-2xl text-center">
                        <div class="w-11 h-11 rounded-2xl bg-amber-100 text-amber-600 flex items-center justify-center mx-auto mb-2.5 font-extrabold text-lg">?</div>
                        <h3 class="text-slate-900 font-extrabold text-sm sm:text-base mb-1">Data Tidak Ditemukan</h3>
                        <p class="text-slate-600 text-xs max-w-sm mx-auto">
                            Nota atau WA <strong>"<?= e($search_query) ?>"</strong> tidak terdaftar. Periksa kembali nomor Anda.
                        </p>
                    </div>
                <?php else: ?>
                    <?php foreach ($hasil_pesanan as $p): ?>
                        <?php
                            $current_idx = array_search($p['status_pengerjaan'], $steps_order, true);
                            if ($current_idx === false) $current_idx = 0;

                            $visual_stages = [
                                [
                                    'title' => 'Diterima',
                                    'done'  => $current_idx >= 1,
                                    'active'=> $current_idx === 0 || $current_idx === 1,
                                    'icon'  => '<svg class="w-6 h-6 sm:w-7 sm:h-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>'
                                ],
                                [
                                    'title' => 'Dicuci',
                                    'done'  => $current_idx > 2,
                                    'active'=> $current_idx === 2,
                                    'icon'  => '<svg class="w-6 h-6 sm:w-7 sm:h-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="2" width="18" height="20" rx="3"/><circle cx="12" cy="13" r="5"/><path d="M7 6h.01M10 6h.01"/></svg>'
                                ],
                                [
                                    'title' => 'Disetrika',
                                    'done'  => $current_idx > 3,
                                    'active'=> $current_idx === 3,
                                    'icon'  => '<svg class="w-6 h-6 sm:w-7 sm:h-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 17h18l-2-7H9a6 6 0 00-6 6v1z"/><path d="M9 10V7a2 2 0 012-2h5"/></svg>'
                                ],
                                [
                                    'title' => 'Selesai',
                                    'done'  => $current_idx === 5,
                                    'active'=> $current_idx === 4,
                                    'icon'  => '<svg class="w-6 h-6 sm:w-7 sm:h-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>'
                                ],
                            ];
                        ?>
                        <div class="border-2 border-slate-100 rounded-2xl sm:rounded-3xl p-4 sm:p-5 bg-slate-50/60 space-y-4">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <span class="font-mono font-extrabold text-lg sm:text-xl text-slate-900 block"><?= e($p['nomor_nota']) ?></span>
                                    <span class="text-xs sm:text-sm font-bold text-slate-600"><?= e($p['nama_pelanggan']) ?> &bull; <?= e($p['nama_layanan']) ?></span>
                                </div>
                                <span class="px-3 py-1 rounded-full text-xs font-extrabold bg-blue-600 text-white shadow-xs">
                                    <?= e($p['status_pengerjaan']) ?>
                                </span>
                            </div>

                            <!-- 4 Tahap Berikon -->
                            <div class="bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200/80 space-y-3">
                                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 sm:gap-3">
                                    <?php foreach ($visual_stages as $st): ?>
                                        <div class="p-2.5 sm:p-3 rounded-2xl border text-center flex flex-col items-center justify-center <?= $st['active'] ? 'bg-blue-50 border-blue-500 text-blue-700 ring-2 ring-blue-100' : ($st['done'] ? 'bg-emerald-50/70 border-emerald-200 text-emerald-700' : 'bg-slate-50 border-slate-100 text-slate-400') ?>">
                                            <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl flex items-center justify-center mb-1.5 <?= $st['active'] ? 'bg-blue-600 text-white' : ($st['done'] ? 'bg-emerald-500 text-white' : 'bg-white text-slate-400') ?>">
                                                <?= $st['icon'] ?>
                                            </div>
                                            <span class="text-xs font-extrabold leading-tight"><?= e($st['title']) ?></span>
                                            <span class="text-[10px] font-bold mt-0.5">
                                                <?= $st['done'] ? '✓ Selesai' : ($st['active'] ? '● Proses' : 'Menunggu') ?>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <!-- Progress Bar -->
                                <div class="flex items-center justify-between px-2 pt-1">
                                    <?php foreach ($steps_order as $idx => $label): ?>
                                        <?php
                                            $done = $idx < $current_idx;
                                            $curr = $idx === $current_idx;
                                        ?>
                                        <div class="flex items-center <?= $idx < count($steps_order) - 1 ? 'flex-1' : '' ?>">
                                            <div title="<?= e($label) ?>" class="w-5 h-5 sm:w-6 sm:h-6 rounded-full flex items-center justify-center text-[10px] sm:text-[11px] font-extrabold shrink-0 <?= $done ? 'bg-emerald-500 text-white' : ($curr ? 'bg-blue-600 text-white ring-2 ring-blue-100' : 'bg-slate-200 text-slate-400') ?>">
                                                <?= $done ? '✓' : ($idx + 1) ?>
                                            </div>
                                            <?php if ($idx < count($steps_order) - 1): ?>
                                                <div class="h-1 flex-1 mx-1 rounded-full <?= $done ? 'bg-emerald-500' : 'bg-slate-200' ?>"></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- Ringkasan Biaya & Estimasi -->
                            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200/80 text-xs">
                                <div>
                                    <span class="text-slate-400 block">Berat</span>
                                    <strong class="text-sm text-slate-900"><?= $p['berat_kg'] !== null ? e($p['berat_kg']) . ' Kg' : 'Menunggu' ?></strong>
                                </div>
                                <div>
                                    <span class="text-slate-400 block">Ongkos Kirim</span>
                                    <strong class="text-sm <?= (float)$p['ongkos_kirim'] > 0 ? 'text-slate-900' : 'text-emerald-600' ?>">
                                        <?= (float)$p['ongkos_kirim'] > 0 ? format_rupiah($p['ongkos_kirim']) : 'Gratis' ?>
                                    </strong>
                                    <?php if ($p['jarak_km'] !== null): ?>
                                        <span class="text-[10px] text-slate-400 block"><?= e($p['jarak_km']) ?> km</span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <span class="text-slate-400 block">Total Biaya</span>
                                    <strong class="text-sm text-blue-700"><?= format_rupiah($p['total_biaya']) ?></strong>
                                </div>
                                <div>
                                    <span class="text-slate-400 block">Status Bayar</span>
                                    <strong class="text-sm <?= $p['status_pembayaran'] === 'Lunas' ? 'text-emerald-600' : 'text-amber-600' ?>">
                                        <?= e($p['status_pembayaran'] ?? 'Belum Lunas') ?>
                                    </strong>
                                </div>
                                <div class="col-span-2 sm:col-span-1">
                                    <span class="text-slate-400 block">Estimasi Selesai</span>
                                    <strong class="text-slate-900"><?= $p['estimasi_selesai'] ? date('d M, H:i', strtotime($p['estimasi_selesai'])) . ' WIB' : '-' ?></strong>
                                </div>
                            </div>

                            <!-- Detil Item Cucian -->
                            <?php if (!empty($p['detail_items']) || !empty($p['catatan_pesanan'])): ?>
                                <div class="bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200/80 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-extrabold text-slate-900">Detil Cucian</span>
                                        <?php if (!empty($p['detail_items'])): ?>
                                            <span class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-blue-50 text-blue-700">
                                                <?= count($p['detail_items']) ?> jenis &bull; <?= array_sum(array_column($p['detail_items'], 'jumlah')) ?> pcs
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($p['detail_items'])): ?>
                                        <div class="divide-y divide-slate-100 text-xs">
                                            <?php foreach ($p['detail_items'] as $di): ?>
                                                <div class="py-1.5 flex items-start justify-between gap-3">
                                                    <div class="min-w-0">
                                                        <strong class="text-slate-800"><?= e($di['nama_item']) ?></strong>
                                                        <?php if (!empty($di['catatan'])): ?>
                                                            <span class="text-[11px] text-slate-500 block"><?= e($di['catatan']) ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <span class="font-extrabold text-blue-700 shrink-0">&times;<?= (int)$di['jumlah'] ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($p['catatan_pesanan'])): ?>
                                        <div class="p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-[11px] text-amber-900">
                                            <strong>Catatan Pesanan:</strong> <?= e($p['catatan_pesanan']) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($p['status_pengerjaan'] === 'Siap Diambil/Diantar'): ?>
                                <div class="bg-blue-50 border border-blue-200 p-3.5 sm:p-4 rounded-2xl flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                                    <p class="text-xs sm:text-sm font-bold text-blue-900">Cucian sudah selesai dan siap diantar!</p>
                                    <button type="button" onclick="pilihAntarOtomatis('<?= e($p['nomor_nota']) ?>')" class="w-full sm:w-auto min-h-[42px] px-4 py-2 bg-slate-950 hover:bg-blue-700 text-white text-xs font-extrabold rounded-xl transition">
                                        Minta Antar Sekarang
                                    </button>
                                </div>
                            <?php endif; ?>

                            <!-- Info Kurir & Konfirmasi -->
                            <?php if (!empty($p['tugas_kurir'])): ?>
                                <div class="space-y-2">
                                    <?php foreach ($p['tugas_kurir'] as $tk): ?>
                                        <?php $loc = parse_alamat_dan_koordinat($tk['alamat_tujuan']); ?>
                                        <div class="p-3.5 rounded-2xl bg-white border border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                            <div class="text-xs space-y-1">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="px-2.5 py-0.5 rounded-full font-extrabold <?= $tk['jenis_tugas'] === 'Jemput' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800' ?>">
                                                        <?= e($tk['jenis_tugas']) ?>
                                                    </span>
                                                    <strong class="text-slate-900"><?= e($tk['status_pengantaran']) ?></strong>
                                                    <?php if ((float)$tk['biaya_ongkir'] > 0): ?>
                                                        <span class="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 font-bold">
                                                            Ongkir: <?= format_rupiah($tk['biaya_ongkir']) ?>
                                                        </span>
                                                    <?php elseif ($tk['jarak_km'] !== null): ?>
                                                        <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold">
                                                            Gratis Ongkir (<?= e($tk['jarak_km']) ?> km)
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php if ($loc['has_pin']): ?>
                                                        <a href="<?= e($loc['maps_url']) ?>" target="_blank" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold">
                                                            📍 Pin Maps
                                                        </a>
                                                    <?php endif; ?>
                                                </div>
                                                <p class="text-slate-600"><?= e($loc['alamat']) ?></p>
                                            </div>

                                            <?php if ($tk['status_pengantaran'] === 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'): ?>
                                                <div class="flex items-center gap-2.5">
                                                    <?php if (!empty($tk['foto_bukti_path'])): ?>
                                                        <a href="<?= e($tk['foto_bukti_path']) ?>" target="_blank" class="shrink-0">
                                                            <img src="<?= e($tk['foto_bukti_path']) ?>" alt="Bukti" class="w-12 h-12 object-cover rounded-xl border border-slate-200">
                                                        </a>
                                                    <?php endif; ?>
                                                    <form method="POST" action="index.php" class="flex-1 sm:flex-none">
                                                        <input type="hidden" name="action" value="konfirmasi_terima">
                                                        <input type="hidden" name="tugas_id" value="<?= (int)$tk['id'] ?>">
                                                        <input type="hidden" name="pesanan_id" value="<?= (int)$p['id'] ?>">
                                                        <input type="hidden" name="q_redirect" value="<?= e($search_query) ?>">
                                                        <button type="submit" class="w-full min-h-[42px] px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold rounded-xl shadow-xs">
                                                            ✓ Konfirmasi Terima
                                                        </button>
                                                    </form>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <details class="pt-0.5">
                                <summary class="text-xs font-bold text-blue-600 cursor-pointer select-none py-1">Riwayat Waktu Pengerjaan</summary>
                                <ol class="relative border-l-2 border-blue-200 ml-2 mt-2 space-y-2">
                                    <?php foreach ($p['logs'] as $log): ?>
                                        <li class="ml-4 text-xs">
                                            <div class="absolute w-2.5 h-2.5 bg-blue-600 rounded-full -left-[6px] mt-1"></div>
                                            <span class="text-slate-400"><?= date('d M, H:i', strtotime($log['waktu_perubahan'])) ?> WIB</span>
                                            <strong class="text-slate-800 block"><?= e($log['status_baru']) ?></strong>
                                            <?php if ($log['keterangan']): ?>
                                                <span class="text-slate-500"><?= e($log['keterangan']) ?></span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            </details>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- KARTU LAYANAN CEPAT -->
        <section class="space-y-3">
            <button type="button" onclick="bukaFormKurir('jemput')" class="w-full text-left rounded-[24px] sm:rounded-[28px] p-5 bg-gradient-to-r from-[#1D63ED] via-[#2F7CF6] to-[#60A5FA] text-white shadow-lg shadow-blue-600/20 active:scale-[0.99] transition flex items-center justify-between gap-3 overflow-hidden">
                <div>
                    <span class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-blue-100 block mb-0.5">Gratis s/d 2 Km</span>
                    <h3 class="text-lg sm:text-2xl font-extrabold leading-tight">JEMPUT CUCIAN</h3>
                    <p class="text-xs text-blue-100 mt-1 max-w-xs">Kurir jemput cucian kotor ke lokasi Anda. Ongkir otomatis sesuai jarak.</p>
                    <span class="inline-flex items-center gap-1 mt-3 px-3.5 py-1.5 rounded-full bg-white text-blue-700 font-extrabold text-xs shadow-xs">
                        + Pesan Jemput
                    </span>
                </div>

                <div class="shrink-0">
                    <svg class="w-24 h-20 sm:w-32 sm:h-24 drop-shadow-md" viewBox="0 0 160 120" fill="none">
                        <rect x="8" y="42" width="22" height="5" rx="2.5" fill="#93C5FD"/>
                        <rect x="2" y="56" width="28" height="5" rx="2.5" fill="#BFDBFE"/>
                        <rect x="38" y="28" width="66" height="52" rx="10" fill="#FBBF24"/>
                        <rect x="38" y="28" width="66" height="16" rx="8" fill="#FDE68A"/>
                        <path d="M104 44H128C134 44 139 48 141 54L146 68V80H104V44Z" fill="#EFF6FF"/>
                        <path d="M110 50H126L133 64H110V50Z" fill="#38BDF8"/>
                        <rect x="34" y="76" width="114" height="10" rx="5" fill="#1E3A8A"/>
                        <circle cx="58" cy="88" r="13" fill="#1E293B"/>
                        <circle cx="58" cy="88" r="5" fill="#CBD5E1"/>
                        <circle cx="124" cy="88" r="13" fill="#1E293B"/>
                        <circle cx="124" cy="88" r="5" fill="#CBD5E1"/>
                    </svg>
                </div>
            </button>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <button type="button" onclick="bukaFormKurir('antar')" class="text-left rounded-[22px] sm:rounded-[26px] p-4 sm:p-5 bg-gradient-to-br from-[#F472B6] via-[#C084FC] to-[#818CF8] text-white shadow-md active:scale-[0.99] transition flex items-center justify-between gap-3">
                    <div>
                        <span class="text-[10px] font-bold uppercase text-pink-100 block">Cucian Selesai?</span>
                        <h3 class="text-base sm:text-lg font-extrabold leading-snug mt-0.5">ANTAR CUCIAN</h3>
                        <p class="text-xs text-white/90 mt-0.5">Kirim cucian bersih ke alamat Anda.</p>
                        <span class="inline-flex items-center gap-1 mt-2.5 px-3 py-1 rounded-full bg-white text-purple-700 font-extrabold text-xs">
                            + Minta Antar
                        </span>
                    </div>
                    <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-white/20 flex items-center justify-center shrink-0">
                        <svg class="w-7 h-7 sm:w-8 sm:h-8 text-white" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20.38 3.46L16 2a4 4 0 01-8 0L3.62 3.46a2 2 0 00-1.34 2.23l.58 3.47a1 1 0 00.99.84H6v10c0 1.1.9 2 2 2h8a2 2 0 002-2V10h2.15a1 1 0 00.99-.84l.58-3.47a2 2 0 00-1.34-2.23z"/>
                        </svg>
                    </div>
                </button>

                <a href="#daftar-paket" class="text-left rounded-[22px] sm:rounded-[26px] p-4 sm:p-5 bg-gradient-to-br from-[#2DD4BF] to-[#0EA5E9] text-white shadow-md active:scale-[0.99] transition flex items-center justify-between gap-3">
                    <div>
                        <span class="text-[10px] font-bold uppercase text-teal-50 block">Daftar Harga</span>
                        <h3 class="text-base sm:text-lg font-extrabold leading-snug mt-0.5">TARIF & ONGKIR</h3>
                        <p class="text-xs text-white/90 mt-0.5">Cucian mulai Rp 6rb & Ongkir Rp 0.</p>
                        <span class="inline-flex items-center gap-1 mt-2.5 px-3 py-1 rounded-full bg-white text-teal-700 font-extrabold text-xs">
                            Cek Harga &darr;
                        </span>
                    </div>
                    <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-white/20 flex items-center justify-center shrink-0">
                        <svg class="w-7 h-7 sm:w-8 sm:h-8 text-white" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                            <circle cx="9" cy="9" r="2"/><circle cx="15" cy="15" r="2"/><path d="M19 5L5 19"/>
                        </svg>
                    </div>
                </a>
            </div>
        </section>

        <!-- FORMULIR KURIR -->
        <section id="form-kurir-section" class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-7 shadow-xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
                <div>
                    <h2 class="text-lg sm:text-xl font-extrabold text-slate-900">Pesan Kurir Antar-Jemput</h2>
                    <p class="text-xs text-slate-500">Tandai titik peta agar jarak & ongkos kirim terhitung otomatis.</p>
                </div>

                <div class="grid grid-cols-2 sm:inline-flex p-1 rounded-2xl bg-slate-100 border border-slate-200 w-full sm:w-auto">
                    <button type="button" onclick="switchTab('jemput')" id="tab-jemput" class="min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold bg-blue-600 text-white shadow-xs transition">
                        1. Jemput Kotor
                    </button>
                    <button type="button" onclick="switchTab('antar')" id="tab-antar" class="min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold text-slate-600 hover:text-slate-900 transition">
                        2. Antar Selesai
                    </button>
                </div>
            </div>

            <!-- Form 1: Jemput -->
            <form id="form-jemput" method="POST" action="index.php" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                <input type="hidden" name="action" value="request_jemput">
                <input type="hidden" name="pin_lat" id="jemput-lat">
                <input type="hidden" name="pin_lng" id="jemput-lng">

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Nama Anda *</label>
                    <input type="text" name="nama_pelanggan" required placeholder="Contoh: Siti Aminah" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">No. WhatsApp *</label>
                    <input type="tel" name="no_wa_pelanggan" required placeholder="081234567890" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Paket Cuci *</label>
                    <select name="layanan_id" required class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                        <?php foreach ($layanan_list as $l): ?>
                            <option value="<?= (int)$l['id'] ?>">
                                <?= e($l['nama_layanan']) ?> — <?= format_rupiah($l['harga_per_kg']) ?>/kg (<?= (int)$l['estimasi_jam'] ?> Jam)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Waktu Jemput *</label>
                    <input type="datetime-local" name="jadwal_waktu" required value="<?= date('Y-m-d\TH:i', strtotime('+1 hour')) ?>" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>

                <!-- Peta Pin Jemput -->
                <div class="sm:col-span-2 bg-blue-50/70 border border-blue-200 rounded-2xl p-3.5 space-y-2.5">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <span class="text-xs font-extrabold text-blue-900 flex items-center gap-1">
                                📍 Titik Lokasi Penjemputan
                            </span>
                            <p class="text-[11px] text-slate-600">Geser pin di peta atau pakai GPS untuk hitung ongkir otomatis.</p>
                        </div>
                        <div class="grid grid-cols-2 sm:flex gap-2">
                            <button type="button" onclick="gunakanLokasiSaya('jemput')" class="min-h-[38px] px-3 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold shadow-xs transition">
                                📍 GPS Saya
                            </button>
                            <a id="jemput-gmaps-preview" href="https://www.google.com/maps" target="_blank" class="min-h-[38px] px-3 py-1.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 text-xs font-bold flex items-center justify-center transition">
                                Google Maps &nearr;
                            </a>
                        </div>
                    </div>

                    <div id="map-jemput" class="w-full h-48 sm:h-56 rounded-xl border border-blue-200 z-10"></div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <span id="jemput-coord-label" class="inline-block font-mono font-bold text-blue-800 bg-white px-2.5 py-1 rounded-lg border border-blue-200">
                            Klik peta untuk tandai titik rumah
                        </span>
                        <span id="jemput-ongkir-preview" class="inline-flex items-center gap-1 font-extrabold text-emerald-700 bg-emerald-50 px-3 py-1 rounded-lg border border-emerald-200">
                            Estimasi Ongkos Jemput: Pilih titik peta
                        </span>
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Alamat Lengkap *</label>
                    <textarea id="jemput-alamat-text" name="alamat_tujuan" rows="2" required placeholder="Nama jalan, nomor rumah/kos, RT/RW, patokan..." class="w-full px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none"></textarea>
                </div>
                <!-- Detil Item Cucian (Opsional) -->
                <div class="sm:col-span-2 bg-slate-50 border border-slate-200 rounded-2xl p-3.5 space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <span class="text-xs font-extrabold text-slate-900 block">Detil Item Cucian (Opsional)</span>
                            <span class="text-[11px] text-slate-500">Catat jenis pakaian agar lebih mudah diverifikasi.</span>
                        </div>
                        <button type="button" onclick="tambahBarisDetail('jemput-detail-list')" class="min-h-[34px] px-3 py-1 rounded-xl bg-white hover:bg-blue-50 text-blue-700 border border-blue-200 text-xs font-extrabold transition shrink-0">
                            + Tambah Item
                        </button>
                    </div>
                    <div id="jemput-detail-list" class="space-y-2">
                        <div class="grid grid-cols-12 gap-2 detail-row">
                            <input type="text" name="detail_nama[]" placeholder="Nama item (cth: Kemeja)" class="col-span-5 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                            <input type="number" name="detail_jumlah[]" min="1" value="1" placeholder="Jml" class="col-span-2 min-h-[40px] px-2 py-2 rounded-xl bg-white border border-slate-200 text-xs text-center focus:border-blue-600 focus:outline-none">
                            <input type="text" name="detail_catatan[]" placeholder="Catatan (opsional)" class="col-span-4 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                            <button type="button" onclick="hapusBarisDetail(this)" class="col-span-1 min-h-[40px] rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold text-sm" title="Hapus">&times;</button>
                        </div>
                    </div>
                    <input type="text" name="catatan_pesanan" placeholder="Catatan umum pesanan (cth: Parfum sakura, pisah baju putih)" class="w-full min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Catatan Kurir (Opsional)</label>
                    <input type="text" name="catatan_pelanggan" placeholder="Contoh: Pagar biru, WA saat tiba" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>
                <div class="sm:col-span-2 pt-1">
                    <button type="submit" class="w-full sm:w-auto min-h-[48px] px-7 py-3 bg-blue-600 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-sm shadow-md shadow-blue-600/20 transition">
                        Kirim Permintaan Jemput
                    </button>
                </div>
            </form>

            <!-- Form 2: Antar -->
            <form id="form-antar" method="POST" action="index.php" class="hidden grid-cols-1 sm:grid-cols-2 gap-3.5 sm:gap-4">
                <input type="hidden" name="action" value="request_antar">
                <input type="hidden" name="pin_lat_antar" id="antar-lat">
                <input type="hidden" name="pin_lng_antar" id="antar-lng">

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Nomor Nota *</label>
                    <input type="text" id="input-nota-antar" name="nomor_nota_antar" required placeholder="INV-2026-0002" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm font-mono uppercase focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Waktu Antar *</label>
                    <input type="datetime-local" name="jadwal_waktu_antar" required value="<?= date('Y-m-d\TH:i', strtotime('+1 hour')) ?>" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>

                <!-- Peta Pin Antar -->
                <div class="sm:col-span-2 bg-purple-50/70 border border-purple-200 rounded-2xl p-3.5 space-y-2.5">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <span class="text-xs font-extrabold text-purple-900 flex items-center gap-1">
                                📍 Titik Lokasi Pengantaran
                            </span>
                            <p class="text-[11px] text-slate-600">Geser pin di peta ke alamat tujuan untuk hitung ongkir otomatis.</p>
                        </div>
                        <div class="grid grid-cols-2 sm:flex gap-2">
                            <button type="button" onclick="gunakanLokasiSaya('antar')" class="min-h-[38px] px-3 py-1.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold shadow-xs transition">
                                📍 GPS Saya
                            </button>
                            <a id="antar-gmaps-preview" href="https://www.google.com/maps" target="_blank" class="min-h-[38px] px-3 py-1.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 text-xs font-bold flex items-center justify-center transition">
                                Google Maps &nearr;
                            </a>
                        </div>
                    </div>

                    <div id="map-antar" class="w-full h-48 sm:h-56 rounded-xl border border-purple-200 z-10"></div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <span id="antar-coord-label" class="inline-block font-mono font-bold text-purple-800 bg-white px-2.5 py-1 rounded-lg border border-purple-200">
                            Klik peta untuk tandai titik antar
                        </span>
                        <span id="antar-ongkir-preview" class="inline-flex items-center gap-1 font-extrabold text-purple-800 bg-white px-3 py-1 rounded-lg border border-purple-200">
                            Estimasi Ongkos Antar: Pilih titik peta
                        </span>
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Alamat Pengantaran *</label>
                    <textarea id="antar-alamat-text" name="alamat_tujuan_antar" rows="2" required placeholder="Alamat lengkap tujuan..." class="w-full px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none"></textarea>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Catatan Kurir (Opsional)</label>
                    <input type="text" name="catatan_pelanggan_antar" placeholder="Contoh: Titip di pos satpam" class="w-full min-h-[46px] px-4 py-2.5 rounded-2xl bg-slate-50 border border-slate-200 text-base sm:text-sm focus:bg-white focus:border-blue-600 focus:outline-none">
                </div>
                <div class="sm:col-span-2 pt-1">
                    <button type="submit" class="w-full sm:w-auto min-h-[48px] px-7 py-3 bg-slate-950 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-sm shadow-md transition">
                        Kirim Permintaan Antar
                    </button>
                </div>
            </form>
        </section>

        <!-- DAFTAR PAKET, KATEGORI CUCIAN & ONGKOS KIRIM -->
        <section id="daftar-paket" class="space-y-4">
            <div class="px-1">
                <h2 class="text-base sm:text-lg font-extrabold text-slate-900">Paket & Tarif Laundry</h2>
                <p class="text-xs text-slate-500">Sudah termasuk cuci bersih dan setrika uap.</p>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <?php foreach ($layanan_list as $l): ?>
                    <?php $is_kilat = $l['nama_layanan'] === 'Kilat'; ?>
                    <div class="bg-white rounded-2xl sm:rounded-3xl p-4 sm:p-5 border <?= $is_kilat ? 'border-blue-400 ring-2 ring-blue-100' : 'border-slate-200/80' ?> shadow-xs flex sm:block items-center justify-between">
                        <div>
                            <div class="flex items-center gap-2 mb-1">
                                <span class="font-extrabold text-slate-900 text-sm sm:text-base">Paket <?= e($l['nama_layanan']) ?></span>
                                <?php if ($is_kilat): ?>
                                    <span class="px-2 py-0.5 rounded-full bg-blue-600 text-white text-[10px] font-extrabold">Tercepat</span>
                                <?php endif; ?>
                            </div>
                            <p class="text-xs text-slate-500">Selesai <strong><?= (int)$l['estimasi_jam'] ?> jam</strong></p>
                        </div>
                        <p class="text-xl sm:text-2xl font-extrabold text-blue-600 sm:mt-2"><?= format_rupiah($l['harga_per_kg']) ?><span class="text-xs font-medium text-slate-400">/kg</span></p>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- List Simple Kategori Cucian & Ongkos Kirim -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
                <!-- List Kategori Cucian -->
                <div class="bg-white rounded-2xl sm:rounded-3xl p-4 sm:p-5 border border-slate-200/80 shadow-xs">
                    <div class="flex items-center justify-between gap-2 mb-3 pb-2.5 border-b border-slate-100">
                        <div>
                            <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Kategori Cucian</h3>
                            <p class="text-[11px] text-slate-500">Kategori Reguler, Express & Kilat</p>
                        </div>
                        <span class="px-2.5 py-1 rounded-full bg-blue-50 text-blue-700 text-[10px] font-extrabold">Estimasi Harga</span>
                    </div>
                    <div class="divide-y divide-slate-100">
                        <?php foreach ($kategori_cucian_list as $kc): ?>
                            <div class="py-2.5 flex items-center justify-between gap-3 text-xs">
                                <div class="min-w-0">
                                    <strong class="text-slate-900 block truncate"><?= e($kc['nama_kategori']) ?></strong>
                                    <span class="text-[11px] text-slate-400 block truncate"><?= e($kc['keterangan']) ?> (<?= (int)$kc['estimasi_jam'] ?> jam)</span>
                                </div>
                                <div class="text-right shrink-0">
                                    <span class="font-extrabold text-blue-700 block"><?= format_range_rupiah($kc['harga_min'], $kc['harga_max']) ?></span>
                                    <span class="text-[10px] text-slate-400">per <?= e($kc['satuan']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- List Harga Ongkos Kirim -->
                <div class="bg-white rounded-2xl sm:rounded-3xl p-4 sm:p-5 border border-slate-200/80 shadow-xs flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-3 pb-2.5 border-b border-slate-100">
                            <div>
                                <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Tarif Ongkos Kirim</h3>
                                <p class="text-[11px] text-slate-500">Jemput atau antar berdasarkan jarak</p>
                            </div>
                            <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 text-[10px] font-extrabold">Otomatis Peta</span>
                        </div>
                        <div class="divide-y divide-slate-100">
                            <?php foreach ($tarif_ongkir_list as $to): ?>
                                <?php $is_gratis = (float)$to['biaya_ongkir'] <= 0; ?>
                                <div class="py-2.5 flex items-center justify-between gap-3 text-xs">
                                    <div class="min-w-0">
                                        <strong class="text-slate-900 block truncate"><?= e($to['nama_zona']) ?></strong>
                                        <span class="text-[11px] text-slate-400 block truncate"><?= e($to['keterangan']) ?></span>
                                    </div>
                                    <span class="px-2.5 py-1 rounded-xl font-extrabold shrink-0 <?= $is_gratis ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700' ?>">
                                        <?= $is_gratis ? 'Gratis' : format_rupiah($to['biaya_ongkir']) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="mt-3 pt-2.5 border-t border-slate-100 text-[11px] text-slate-500 flex items-center gap-1.5">
                        <span class="text-blue-600 font-bold">ℹ</span>
                        <span>Ongkir otomatis dihitung dari titik pin lokasi Anda ke gerai.</span>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Bottom Navigation Bar Khusus Mobile -->
    <nav class="sm:hidden fixed bottom-0 inset-x-0 bg-white/95 backdrop-blur-md border-t border-slate-200 z-40 px-2 py-1.5 grid grid-cols-4 gap-1 shadow-lg">
        <a href="#lacak-section" class="flex flex-col items-center justify-center py-1 text-[11px] font-bold text-slate-600 hover:text-blue-600">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            Lacak
        </a>
        <button type="button" onclick="bukaFormKurir('jemput')" class="flex flex-col items-center justify-center py-1 text-[11px] font-bold text-slate-600 hover:text-blue-600">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
            Jemput
        </button>
        <button type="button" onclick="bukaFormKurir('antar')" class="flex flex-col items-center justify-center py-1 text-[11px] font-bold text-slate-600 hover:text-blue-600">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17.657 16.657L13.414 20.9a2 2 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><circle cx="12" cy="11" r="3"/></svg>
            Antar
        </button>
        <a href="#daftar-paket" class="flex flex-col items-center justify-center py-1 text-[11px] font-bold text-slate-600 hover:text-blue-600">
            <svg class="w-5 h-5 mb-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
            Tarif
        </a>
    </nav>

    <footer class="bg-white border-t border-slate-200/80 py-5 text-center text-xs text-slate-400">
        &copy; 2026 Laundry HiEnd 2
    </footer>

    <script>
        const OUTLET_LAT = <?= json_encode((float)OUTLET_LAT) ?>;
        const OUTLET_LNG = <?= json_encode((float)OUTLET_LNG) ?>;
        const TARIF_ONGKIR = <?= json_encode($tarif_ongkir_list) ?>;

        function hitungJarakKm(lat1, lng1, lat2, lng2) {
            const R = 6371;
            const dLat = (lat2 - lat1) * Math.PI / 180;
            const dLng = (lng2 - lng1) * Math.PI / 180;
            const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                      Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                      Math.sin(dLng / 2) * Math.sin(dLng / 2);
            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
            return Math.round(R * c * 100) / 100;
        }

        function cariTarifOngkir(jarakKm) {
            for (const t of TARIF_ONGKIR) {
                const max = t.jarak_max_km !== null ? parseFloat(t.jarak_max_km) : null;
                if (max === null || jarakKm <= max) {
                    return {
                        zona: t.nama_zona,
                        biaya: parseFloat(t.biaya_ongkir)
                    };
                }
            }
            return { zona: 'Zona Standar', biaya: 0 };
        }

        function updatePreviewOngkir(mode, lat, lng) {
            const jarak = hitungJarakKm(OUTLET_LAT, OUTLET_LNG, parseFloat(lat), parseFloat(lng));
            const tarif = cariTarifOngkir(jarak);
            const badge = document.getElementById(mode + '-ongkir-preview');
            if (!badge) return;
            const biayaText = tarif.biaya <= 0 ? 'Gratis' : 'Rp ' + tarif.biaya.toLocaleString('id-ID');
            const labelTugas = mode === 'jemput' ? 'Ongkos Jemput' : 'Ongkos Antar';
            badge.innerText = `${labelTugas}: ${biayaText} (${jarak} km)`;
        }

        function isiContoh(val) {
            document.getElementById('input-lacak').value = val;
        }

        function bukaFormKurir(tab) {
            switchTab(tab);
            document.getElementById('form-kurir-section').scrollIntoView({ behavior: 'smooth' });
        }

        function pilihAntarOtomatis(nota) {
            bukaFormKurir('antar');
            document.getElementById('input-nota-antar').value = nota;
        }

        const defaultLat = OUTLET_LAT;
        const defaultLng = OUTLET_LNG;

        const mapsState = {
            jemput: { map: null, marker: null },
            antar:  { map: null, marker: null }
        };

        function initMapPicker(mode) {
            if (mapsState[mode].map) {
                setTimeout(() => mapsState[mode].map.invalidateSize(), 150);
                return;
            }
            const map = L.map('map-' + mode).setView([defaultLat, defaultLng], 15);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap'
            }).addTo(map);

            const marker = L.marker([defaultLat, defaultLng], { draggable: true }).addTo(map);

            marker.on('dragend', function(e) {
                const pos = e.target.getLatLng();
                setKoordinat(mode, pos.lat, pos.lng, true);
            });

            map.on('click', function(e) {
                marker.setLatLng(e.latlng);
                setKoordinat(mode, e.latlng.lat, e.latlng.lng, true);
            });

            mapsState[mode].map = map;
            mapsState[mode].marker = marker;
        }

        function setKoordinat(mode, lat, lng, fetchAddress = false) {
            const latFixed = parseFloat(lat).toFixed(6);
            const lngFixed = parseFloat(lng).toFixed(6);

            document.getElementById(mode + '-lat').value = latFixed;
            document.getElementById(mode + '-lng').value = lngFixed;
            document.getElementById(mode + '-coord-label').innerText = `Pin: ${latFixed}, ${lngFixed}`;
            document.getElementById(mode + '-gmaps-preview').href = `https://www.google.com/maps/search/?api=1&query=${latFixed},${lngFixed}`;

            updatePreviewOngkir(mode, latFixed, lngFixed);

            if (mapsState[mode].map && mapsState[mode].marker) {
                mapsState[mode].marker.setLatLng([latFixed, lngFixed]);
                mapsState[mode].map.setView([latFixed, lngFixed], 16);
            }

            if (fetchAddress) {
                const alamatInput = document.getElementById(mode + '-alamat-text');
                if (alamatInput && alamatInput.value.trim() === '') {
                    fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${latFixed}&lon=${lngFixed}`)
                        .then(r => r.json())
                        .then(data => {
                            if (data && data.display_name && alamatInput.value.trim() === '') {
                                alamatInput.value = data.display_name;
                            }
                        })
                        .catch(() => {});
                }
            }
        }

        function gunakanLokasiSaya(mode) {
            initMapPicker(mode);
            if (!navigator.geolocation) {
                alert('GPS tidak didukung. Klik langsung pada peta.');
                return;
            }
            const label = document.getElementById(mode + '-coord-label');
            label.innerText = 'Mencari lokasi GPS...';
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    setKoordinat(mode, pos.coords.latitude, pos.coords.longitude, true);
                },
                () => {
                    label.innerText = 'Izin GPS ditolak. Klik titik rumah di peta.';
                },
                { enableHighAccuracy: true, timeout: 10000 }
            );
        }

        function switchTab(tab) {
            const fJemput = document.getElementById('form-jemput');
            const fAntar = document.getElementById('form-antar');
            const tJemput = document.getElementById('tab-jemput');
            const tAntar = document.getElementById('tab-antar');

            if (tab === 'jemput') {
                fJemput.classList.remove('hidden');
                fJemput.classList.add('grid');
                fAntar.classList.add('hidden');
                fAntar.classList.remove('grid');
                tJemput.className = 'min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold bg-blue-600 text-white shadow-xs transition';
                tAntar.className = 'min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold text-slate-600 hover:text-slate-900 transition';
                initMapPicker('jemput');
            } else {
                fAntar.classList.remove('hidden');
                fAntar.classList.add('grid');
                fJemput.classList.add('hidden');
                fJemput.classList.remove('grid');
                tAntar.className = 'min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold bg-slate-950 text-white shadow-xs transition';
                tJemput.className = 'min-h-[40px] px-4 py-2 rounded-xl text-xs font-extrabold text-slate-600 hover:text-slate-900 transition';
                initMapPicker('antar');
            }
        }

        function tambahBarisDetail(containerId) {
            const container = document.getElementById(containerId);
            if (!container) return;
            const row = document.createElement('div');
            row.className = 'grid grid-cols-12 gap-2 detail-row';
            row.innerHTML = `
                <input type="text" name="detail_nama[]" placeholder="Nama item (cth: Kaos)" class="col-span-5 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                <input type="number" name="detail_jumlah[]" min="1" value="1" placeholder="Jml" class="col-span-2 min-h-[40px] px-2 py-2 rounded-xl bg-white border border-slate-200 text-xs text-center focus:border-blue-600 focus:outline-none">
                <input type="text" name="detail_catatan[]" placeholder="Catatan (opsional)" class="col-span-4 min-h-[40px] px-3 py-2 rounded-xl bg-white border border-slate-200 text-xs focus:border-blue-600 focus:outline-none">
                <button type="button" onclick="hapusBarisDetail(this)" class="col-span-1 min-h-[40px] rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold text-sm" title="Hapus">&times;</button>
            `;
            container.appendChild(row);
        }

        function hapusBarisDetail(btn) {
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
            initMapPicker('jemput');
        });
    </script>
</body>
</html>
