<?php
// kurir/dashboard.php — Aplikasi Tugas Kurir Mobile-First + Mini Peta Pin Lokasi Identik Pelanggan
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('kurir');
$kurir_id = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'mulai_perjalanan') {
        $tugas_id = (int)($_POST['tugas_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM penugasan_kurir WHERE id = ? AND kurir_id = ? AND status_pengantaran = 'Kurir Ditetapkan'");
        $stmt->execute([$tugas_id, $kurir_id]);
        $tugas = $stmt->fetch();

        if ($tugas) {
            $status_baru = ($tugas['jenis_tugas'] === 'Jemput') ? 'Sedang Dijemput' : 'Sedang Diantar';
            $now = date('Y-m-d H:i:s');

            $pdo->prepare("UPDATE penugasan_kurir SET status_pengantaran = ?, waktu_berangkat = ? WHERE id = ?")
                ->execute([$status_baru, $now, $tugas_id]);

            set_flash('success', "Status diperbarui: <strong>{$status_baru}</strong>. Hati-hati di jalan!");
        } else {
            set_flash('error', 'Tugas tidak ditemukan atau sudah dimulai.');
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'selesai_tugas') {
        $tugas_id = (int)($_POST['tugas_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM penugasan_kurir WHERE id = ? AND kurir_id = ? AND status_pengantaran IN ('Sedang Dijemput', 'Sedang Diantar')");
        $stmt->execute([$tugas_id, $kurir_id]);
        $tugas = $stmt->fetch();

        if (!$tugas) {
            set_flash('error', 'Tugas tidak valid.');
            header('Location: dashboard.php');
            exit;
        }

        if (!isset($_FILES['foto_bukti']) || $_FILES['foto_bukti']['error'] !== UPLOAD_ERR_OK) {
            set_flash('error', 'Silakan ambil atau pilih foto bukti terlebih dahulu.');
            header('Location: dashboard.php');
            exit;
        }

        $file = $_FILES['foto_bukti'];
        if ($file['size'] > 2 * 1024 * 1024) {
            set_flash('error', 'Ukuran foto maksimal 2MB.');
            header('Location: dashboard.php');
            exit;
        }

        $allowed_ext = ['jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($ext, $allowed_ext, true) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            set_flash('error', 'Format foto harus JPG, PNG, atau WEBP.');
            header('Location: dashboard.php');
            exit;
        }

        $upload_dir = __DIR__ . '/../uploads/bukti/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $new_filename = 'bukti_' . $tugas_id . '_' . time() . '.' . $ext;
        $target_path = $upload_dir . $new_filename;
        $db_relative_path = 'uploads/bukti/' . $new_filename;

        if (move_uploaded_file($file['tmp_name'], $target_path)) {
            $now = date('Y-m-d H:i:s');
            $status_akhir = ($tugas['jenis_tugas'] === 'Jemput')
                ? 'Cucian Dijemput (Menuju Gerai)'
                : 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)';

            $pdo->prepare("UPDATE penugasan_kurir SET status_pengantaran = ?, waktu_sampai = ?, foto_bukti_path = ? WHERE id = ?")
                ->execute([$status_akhir, $now, $db_relative_path, $tugas_id]);

            set_flash('success', 'Foto bukti berhasil dikirim! Tugas selesai.');
        } else {
            set_flash('error', 'Gagal mengunggah foto ke server.');
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'simulasi_autoconfirm') {
        $batas_waktu = date('Y-m-d H:i:s', strtotime('-24 hours'));
        $stmt = $pdo->prepare("
            SELECT pk.id AS tugas_id, pk.pesanan_id, p.status_pengerjaan 
            FROM penugasan_kurir pk
            JOIN pesanan p ON pk.pesanan_id = p.id
            WHERE pk.kurir_id = ? 
              AND pk.status_pengantaran = 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'
              AND pk.waktu_sampai <= ?
        ");
        $stmt->execute([$kurir_id, $batas_waktu]);
        $expired_list = $stmt->fetchAll();

        if (empty($expired_list)) {
            set_flash('error', 'Belum ada pengantaran yang lewat 24 jam tanpa konfirmasi pelanggan.');
        } else {
            try {
                $pdo->beginTransaction();
                $now = date('Y-m-d H:i:s');
                $count = 0;

                foreach ($expired_list as $item) {
                    $pdo->prepare("UPDATE penugasan_kurir SET status_pengantaran = 'Selesai (Terkonfirmasi Otomatis)' WHERE id = ?")
                        ->execute([$item['tugas_id']]);

                    $pdo->prepare("UPDATE pesanan SET status_pengerjaan = 'Selesai', updated_at = ? WHERE id = ?")
                        ->execute([$now, $item['pesanan_id']]);

                    $pdo->prepare("INSERT INTO log_status_pesanan (pesanan_id, status_sebelumnya, status_baru, diubah_oleh, keterangan, waktu_perubahan) VALUES (?, ?, 'Selesai', ?, 'Sistem menyelesaikan otomatis setelah 24 jam pengantaran', ?)")
                        ->execute([$item['pesanan_id'], $item['status_pengerjaan'], $kurir_id, $now]);
                    $count++;
                }

                $pdo->commit();
                set_flash('success', "Berhasil menyelesaikan otomatis <strong>{$count}</strong> pengantaran lewat 24 jam.");
            } catch (Exception $e) {
                $pdo->rollBack();
                set_flash('error', 'Gagal memproses auto-confirm.');
            }
        }
        header('Location: dashboard.php');
        exit;
    }
}

$stmtTugas = $pdo->prepare("
    SELECT pk.*, p.nomor_nota, p.nama_pelanggan, p.no_wa_pelanggan, p.total_biaya, tp.status_pembayaran
    FROM penugasan_kurir pk
    JOIN pesanan p ON pk.pesanan_id = p.id
    LEFT JOIN transaksi_pembayaran tp ON tp.pesanan_id = p.id
    WHERE pk.kurir_id = ?
      AND pk.status_pengantaran NOT IN ('Cucian Dijemput (Menuju Gerai)', 'Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')
    ORDER BY pk.jadwal_waktu ASC
");
$stmtTugas->execute([$kurir_id]);
$tugas_aktif = $stmtTugas->fetchAll();

foreach ($tugas_aktif as &$ta) {
    $stmtDetK = $pdo->prepare("SELECT * FROM detail_pesanan WHERE pesanan_id = ? ORDER BY id ASC");
    $stmtDetK->execute([$ta['pesanan_id']]);
    $ta['detail_items'] = $stmtDetK->fetchAll();
}
unset($ta);

$stmtRiwayat = $pdo->prepare("
    SELECT pk.*, p.nomor_nota, p.nama_pelanggan
    FROM penugasan_kurir pk
    JOIN pesanan p ON pk.pesanan_id = p.id
    WHERE pk.kurir_id = ?
      AND pk.status_pengantaran IN ('Cucian Dijemput (Menuju Gerai)', 'Diterima Pelanggan / Selesai', 'Selesai (Terkonfirmasi Otomatis)')
    ORDER BY pk.waktu_sampai DESC
    LIMIT 5
");
$stmtRiwayat->execute([$kurir_id]);
$riwayat_tugas = $stmtRiwayat->fetchAll();

$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Tugas Kurir — Laundry HiEnd 2</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin=""/>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .kurir-header { background: linear-gradient(135deg, #04328C 0%, #0D56D9 70%, #3B82F6 100%); }
    </style>
</head>
<body class="bg-[#F3F7FD] text-slate-800 antialiased min-h-[100dvh] pb-12">

    <header class="kurir-header text-white pb-10 pt-3.5 sm:pt-4 shadow-sm">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-10 h-10 rounded-full bg-white text-[#0D56D9] flex items-center justify-center shadow-xs shrink-0">
                    <svg class="w-5 h-5 sm:w-6 sm:h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                        <path d="M5 17h14v-5l-3-4H5v9z"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/>
                    </svg>
                </div>
                <div class="truncate">
                    <span class="text-[11px] text-blue-200 block leading-none">Kurir Lapangan</span>
                    <h1 class="font-extrabold text-base sm:text-lg leading-tight mt-0.5 truncate"><?= e($_SESSION['nama_lengkap']) ?></h1>
                </div>
            </div>
            <a href="../logout.php" class="min-h-[38px] px-4 py-2 rounded-full bg-white/15 hover:bg-white/25 text-xs font-extrabold border border-white/25 flex items-center shrink-0">
                Keluar
            </a>
        </div>
    </header>

    <main class="max-w-3xl mx-auto px-4 sm:px-6 -mt-5 space-y-5">

        <?php if ($flash): ?>
            <div class="p-3.5 sm:p-4 rounded-2xl border text-xs sm:text-sm font-semibold shadow-md flex items-center justify-between gap-2 <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-900' ?>">
                <div><?= $flash['message'] ?></div>
                <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600 font-bold text-lg px-1">&times;</button>
            </div>
        <?php endif; ?>

        <div>
            <h2 class="text-xs font-extrabold text-slate-500 uppercase tracking-wider mb-3 px-1">Tugas Aktif (<?= count($tugas_aktif) ?>)</h2>

            <?php if (empty($tugas_aktif)): ?>
                <div class="bg-white p-7 sm:p-8 rounded-[24px] sm:rounded-[28px] border border-slate-200/80 text-center shadow-sm">
                    <div class="w-12 h-12 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto mb-2.5 font-extrabold text-xl">✓</div>
                    <p class="text-base font-extrabold text-slate-900">Semua Tugas Selesai</p>
                    <p class="text-xs text-slate-500 mt-1">Belum ada jadwal jemput atau antar baru.</p>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <?php foreach ($tugas_aktif as $t): ?>
                        <?php $loc = parse_alamat_dan_koordinat($t['alamat_tujuan']); ?>
                        <div class="bg-white rounded-[24px] sm:rounded-[28px] border border-slate-200/80 p-4 sm:p-5 shadow-sm flex flex-col justify-between space-y-3.5">
                            <div class="space-y-3.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="flex items-center gap-1.5 mb-1">
                                            <span class="px-2.5 py-0.5 text-xs font-extrabold rounded-full <?= $t['jenis_tugas'] === 'Jemput' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800' ?>">
                                                <?= e($t['jenis_tugas']) ?>
                                            </span>
                                            <span class="font-mono text-xs font-extrabold text-blue-600"><?= e($t['nomor_nota']) ?></span>
                                        </div>
                                        <h3 class="font-extrabold text-base sm:text-lg text-slate-900"><?= e($t['nama_pelanggan']) ?></h3>
                                    </div>
                                    <span class="text-[11px] font-bold px-2.5 py-1 rounded-full bg-blue-50 text-blue-700 text-right">
                                        <?= e($t['status_pengantaran']) ?>
                                    </span>
                                </div>

                                <?php if ($loc['has_pin']): ?>
                                    <div class="rounded-2xl overflow-hidden border border-blue-200 bg-blue-50">
                                        <div class="px-3 py-1.5 flex items-center justify-between text-[11px] font-extrabold text-blue-900">
                                            <span>📍 Pin Lokasi</span>
                                            <span class="font-mono text-blue-700"><?= e($loc['lat']) ?>, <?= e($loc['lng']) ?></span>
                                        </div>
                                        <div id="kurir-map-<?= (int)$t['id'] ?>" 
                                             class="kurir-mini-map w-full h-36 sm:h-40 z-10" 
                                             data-lat="<?= e($loc['lat']) ?>" 
                                             data-lng="<?= e($loc['lng']) ?>"
                                             data-nama="<?= e($t['nama_pelanggan']) ?>"></div>
                                    </div>
                                <?php endif; ?>

                                <div class="bg-slate-50 p-3.5 rounded-2xl border border-slate-200/70 space-y-2 text-xs">
                                    <p class="text-slate-800 leading-relaxed"><strong>Alamat:</strong> <?= e($loc['alamat']) ?></p>
                                    <p class="text-slate-500"><strong>Jadwal:</strong> <?= date('d M, H:i', strtotime($t['jadwal_waktu'])) ?> WIB</p>
                                    <div class="flex items-center justify-between text-slate-600">
                                        <span><strong>Ongkir <?= e($t['jenis_tugas']) ?>:</strong> <?= (float)$t['biaya_ongkir'] > 0 ? format_rupiah($t['biaya_ongkir']) : 'Gratis' ?></span>
                                        <?php if ($t['jarak_km'] !== null): ?>
                                            <span class="text-slate-400 font-semibold"><?= e($t['jarak_km']) ?> km</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($t['detail_items'])): ?>
                                        <div class="pt-2 border-t border-slate-200 space-y-1">
                                            <span class="font-bold text-slate-700 block">Detil Cucian (<?= array_sum(array_column($t['detail_items'], 'jumlah')) ?> pcs):</span>
                                            <div class="flex flex-wrap gap-1">
                                                <?php foreach ($t['detail_items'] as $di): ?>
                                                    <span class="px-2 py-0.5 rounded-lg bg-white border border-slate-200 text-[11px] text-slate-700 font-semibold">
                                                        <?= (int)$di['jumlah'] ?>&times; <?= e($di['nama_item']) ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($t['catatan_pelanggan'])): ?>
                                        <div class="p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900">
                                            <strong>Catatan:</strong> <?= e($t['catatan_pelanggan']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($t['jenis_tugas'] === 'Antar'): ?>
                                        <div class="pt-2 border-t border-slate-200 flex items-center justify-between">
                                            <span class="text-slate-500">Total Tagihan:</span>
                                            <span class="font-extrabold <?= $t['status_pembayaran'] === 'Lunas' ? 'text-emerald-600' : 'text-rose-600' ?>">
                                                <?= format_rupiah($t['total_biaya']) ?> (<?= e($t['status_pembayaran'] ?? 'Belum Lunas') ?>)
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="space-y-2.5 pt-1">
                                <div class="grid grid-cols-2 gap-2">
                                    <a href="<?= format_wa_link($t['no_wa_pelanggan']) ?>" target="_blank" 
                                       class="min-h-[44px] py-2.5 px-3 rounded-2xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-extrabold text-xs flex items-center justify-center gap-1.5 transition">
                                        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>
                                        WhatsApp
                                    </a>
                                    <a href="<?= e($loc['maps_url']) ?>" target="_blank" 
                                       class="min-h-[44px] py-2.5 px-3 rounded-2xl bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-xs flex items-center justify-center gap-1.5 shadow-xs transition">
                                        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                        Buka Peta
                                    </a>
                                </div>

                                <?php if ($t['status_pengantaran'] === 'Kurir Ditetapkan'): ?>
                                    <form method="POST" action="dashboard.php">
                                        <input type="hidden" name="action" value="mulai_perjalanan">
                                        <input type="hidden" name="tugas_id" value="<?= (int)$t['id'] ?>">
                                        <button type="submit" class="w-full min-h-[46px] py-3 bg-slate-950 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-sm shadow-md transition">
                                            Mulai Jalan
                                        </button>
                                    </form>

                                <?php elseif (in_array($t['status_pengantaran'], ['Sedang Dijemput', 'Sedang Diantar'], true)): ?>
                                    <form method="POST" action="dashboard.php" enctype="multipart/form-data" class="pt-2.5 border-t border-slate-100 space-y-2.5">
                                        <input type="hidden" name="action" value="selesai_tugas">
                                        <input type="hidden" name="tugas_id" value="<?= (int)$t['id'] ?>">
                                        <div>
                                            <label class="block text-xs font-extrabold text-slate-800 mb-1">Foto Bukti Serah Terima *</label>
                                            <input type="file" name="foto_bukti" accept=".jpg,.jpeg,.png,.webp" capture="environment" required 
                                                   class="w-full text-xs text-slate-600 file:mr-2.5 file:py-2 file:px-3.5 file:rounded-xl file:border-0 file:text-xs file:font-extrabold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100 border border-slate-300 rounded-2xl p-1.5">
                                        </div>
                                        <button type="submit" class="w-full min-h-[46px] py-3 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold rounded-2xl text-sm shadow-md transition">
                                            ✓ Selesaikan Tugas
                                        </button>
                                    </form>

                                <?php elseif ($t['status_pengantaran'] === 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'): ?>
                                    <div class="p-3 rounded-2xl bg-blue-50 border border-blue-200 text-xs text-blue-900 text-center font-semibold">
                                        Terkirim <?= date('d/m H:i', strtotime($t['waktu_sampai'])) ?> WIB. Menunggu konfirmasi pelanggan.
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Simulasi Auto-Confirm -->
        <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs flex items-center justify-between gap-3">
            <div>
                <h2 class="text-xs font-extrabold text-slate-800">Auto-Confirm 24 Jam</h2>
                <p class="text-[11px] text-slate-500">Selesaikan pengantaran lewat 24 jam.</p>
            </div>
            <form method="POST" action="dashboard.php">
                <input type="hidden" name="action" value="simulasi_autoconfirm">
                <button type="submit" class="min-h-[40px] px-4 py-2 bg-slate-950 hover:bg-slate-800 text-white text-xs font-extrabold rounded-xl whitespace-nowrap">
                    Jalankan
                </button>
            </form>
        </div>

        <?php if (!empty($riwayat_tugas)): ?>
            <div>
                <h2 class="text-xs font-extrabold text-slate-500 uppercase tracking-wider mb-2.5 px-1">Riwayat Selesai</h2>
                <div class="bg-white rounded-2xl sm:rounded-3xl border border-slate-200/80 divide-y divide-slate-100">
                    <?php foreach ($riwayat_tugas as $rt): ?>
                        <div class="p-3.5 sm:p-4 flex items-center justify-between text-xs">
                            <div>
                                <span class="font-mono font-extrabold text-slate-800"><?= e($rt['nomor_nota']) ?></span>
                                <span class="text-slate-600"> &bull; <?= e($rt['nama_pelanggan']) ?> (<?= e($rt['jenis_tugas']) ?>)</span>
                                <span class="block text-[11px] text-emerald-600 font-bold mt-0.5"><?= e($rt['status_pengantaran']) ?></span>
                            </div>
                            <span class="text-[11px] text-slate-400 shrink-0"><?= $rt['waktu_sampai'] ? date('d/m H:i', strtotime($rt['waktu_sampai'])) : '-' ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

    </main>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.kurir-mini-map').forEach(el => {
                const lat = parseFloat(el.getAttribute('data-lat'));
                const lng = parseFloat(el.getAttribute('data-lng'));
                const nama = el.getAttribute('data-nama') || 'Lokasi Pelanggan';
                if (!isNaN(lat) && !isNaN(lng)) {
                    const map = L.map(el.id, { zoomControl: false }).setView([lat, lng], 16);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '&copy; OpenStreetMap'
                    }).addTo(map);
                    L.marker([lat, lng]).addTo(map).bindPopup(`<strong>${nama}</strong><br>${lat}, ${lng}`).openPopup();
                }
            });
        });
    </script>
</body>
</html>
