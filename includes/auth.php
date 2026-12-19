<?php
// includes/auth.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Koordinat Titik Gerai Utama (Depok / Margonda) untuk perhitungan jarak otomatis
if (!defined('OUTLET_LAT')) define('OUTLET_LAT', -6.364512);
if (!defined('OUTLET_LNG')) define('OUTLET_LNG', 106.832411);

function e($string): string {
    return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
}

function set_flash(string $type, string $message): void {
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function get_flash(): ?array {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function require_role(string $expected_role): void {
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        set_flash('error', 'Silakan masuk menggunakan akun Staf atau Kurir terlebih dahulu.');
        header('Location: ../login.php');
        exit;
    }
    if ($_SESSION['role'] !== $expected_role) {
        if ($_SESSION['role'] === 'karyawan') {
            header('Location: ../karyawan/dashboard.php');
        } elseif ($_SESSION['role'] === 'kurir') {
            header('Location: ../kurir/dashboard.php');
        } else {
            header('Location: ../login.php');
        }
        exit;
    }
}

function format_rupiah($angka): string {
    if ($angka === null) return 'Menunggu Ditimbang';
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function format_range_rupiah($min, $max = null): string {
    $min_str = 'Rp ' . number_format((float)$min, 0, ',', '.');
    if ($max !== null && (float)$max > (float)$min) {
        return $min_str . ' - Rp ' . number_format((float)$max, 0, ',', '.');
    }
    return $min_str;
}

function format_wa_link(string $no_hp): string {
    $clean = preg_replace('/[^0-9]/', '', $no_hp);
    if (str_starts_with($clean, '0')) {
        $clean = '62' . substr($clean, 1);
    }
    return 'https://wa.me/' . $clean;
}

function normalize_wa_variants(string $input): array {
    $digits = preg_replace('/[^0-9]/', '', $input);
    if ($digits === '') return [$input];
    $variants = [$input, $digits];
    if (str_starts_with($digits, '0')) {
        $variants[] = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '62')) {
        $variants[] = '0' . substr($digits, 2);
    }
    return array_values(array_unique($variants));
}

function generate_nomor_nota(PDO $pdo): string {
    $prefix = 'INV-2026-';
    $stmt = $pdo->query("SELECT nomor_nota FROM pesanan WHERE nomor_nota LIKE 'INV-2026-%' ORDER BY id DESC LIMIT 1");
    $last = $stmt->fetchColumn();
    if ($last) {
        $num = (int)substr($last, -4) + 1;
    } else {
        $num = 1;
    }
    return $prefix . str_pad((string)$num, 4, '0', STR_PAD_LEFT);
}

/**
 * Menghitung jarak garis lurus (Haversine) dalam kilometer antara dua koordinat.
 */
function hitung_jarak_km(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earth_radius_km = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);

    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLng / 2) * sin($dLng / 2);

    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earth_radius_km * $c, 2);
}

/**
 * Mencari tarif ongkos kirim otomatis dari tabel tarif_ongkir berdasarkan jarak (km).
 */
function cari_tarif_ongkir(PDO $pdo, ?float $jarak_km): array {
    if ($jarak_km === null || $jarak_km < 0) {
        return [
            'jarak_km'     => null,
            'biaya_ongkir' => 0.0,
            'nama_zona'    => 'Area Gerai (Default)',
        ];
    }

    $tarifs = $pdo->query("SELECT * FROM tarif_ongkir ORDER BY jarak_min_km ASC")->fetchAll();
    foreach ($tarifs as $t) {
        $max = $t['jarak_max_km'] !== null ? (float)$t['jarak_max_km'] : null;
        if ($max === null || $jarak_km <= $max) {
            return [
                'jarak_km'     => round($jarak_km, 2),
                'biaya_ongkir' => (float)$t['biaya_ongkir'],
                'nama_zona'    => $t['nama_zona'],
            ];
        }
    }

    if (!empty($tarifs)) {
        $last = end($tarifs);
        return [
            'jarak_km'     => round($jarak_km, 2),
            'biaya_ongkir' => (float)$last['biaya_ongkir'],
            'nama_zona'    => $last['nama_zona'],
        ];
    }

    return [
        'jarak_km'     => round($jarak_km, 2),
        'biaya_ongkir' => 0.0,
        'nama_zona'    => 'Zona Standar',
    ];
}

/**
 * Menghitung jarak dan biaya ongkos kirim otomatis dari koordinat pin pelanggan terhadap gerai.
 */
function hitung_ongkir_dari_koordinat(PDO $pdo, $lat, $lng): array {
    $lat = trim((string)$lat);
    $lng = trim((string)$lng);
    if ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng)) {
        $jarak = hitung_jarak_km(OUTLET_LAT, OUTLET_LNG, (float)$lat, (float)$lng);
        return cari_tarif_ongkir($pdo, $jarak);
    }
    return cari_tarif_ongkir($pdo, null);
}

/**
 * Mengekstrak koordinat [PIN: lat, lng] atau URL Google Maps dari teks alamat_tujuan
 * agar titik yang dipilih pelanggan & yang dibuka kurir selalu 100% identik.
 */
function parse_alamat_dan_koordinat(string $raw_alamat): array {
    $lat = null;
    $lng = null;
    $clean_alamat = $raw_alamat;

    if (preg_match('/\[PIN:\s*(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)\]/i', $raw_alamat, $m)) {
        $lat = (float)$m[1];
        $lng = (float)$m[2];
        $clean_alamat = trim(str_replace($m[0], '', $raw_alamat));
    } elseif (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $raw_alamat, $m)) {
        $lat = (float)$m[1];
        $lng = (float)$m[2];
    } elseif (preg_match('/[?&](?:q|ll|query)=(-?\d+\.\d+),(-?\d+\.\d+)/', $raw_alamat, $m)) {
        $lat = (float)$m[1];
        $lng = (float)$m[2];
    }

    if ($lat !== null && $lng !== null) {
        $maps_url = "https://www.google.com/maps/search/?api=1&query={$lat},{$lng}";
    } else {
        $maps_url = "https://www.google.com/maps/search/?api=1&query=" . urlencode($clean_alamat);
    }

    return [
        'alamat'   => $clean_alamat !== '' ? $clean_alamat : $raw_alamat,
        'lat'      => $lat,
        'lng'      => $lng,
        'has_pin'  => ($lat !== null && $lng !== null),
        'maps_url' => $maps_url,
    ];
}

function gabung_alamat_dengan_pin(string $alamat, string $lat, string $lng): string {
    $alamat = trim($alamat);
    $lat = trim($lat);
    $lng = trim($lng);
    if ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng)) {
        return $alamat . " [PIN: " . round((float)$lat, 6) . ", " . round((float)$lng, 6) . "]";
    }
    return $alamat;
}
