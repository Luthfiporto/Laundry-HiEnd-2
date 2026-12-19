<?php
// login.php — Halaman Masuk Staf & Kurir dengan Tema Blue Gradient & Keranjang 3D
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (isset($_SESSION['user_id']) && isset($_SESSION['role'])) {
    if ($_SESSION['role'] === 'karyawan') {
        header('Location: karyawan/dashboard.php');
        exit;
    } elseif ($_SESSION['role'] === 'kurir') {
        header('Location: kurir/dashboard.php');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        set_flash('error', 'Username dan password wajib diisi.');
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND status_aktif = 1 LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['nama_lengkap'] = $user['nama_lengkap'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];

            if ($user['role'] === 'karyawan') {
                header('Location: karyawan/dashboard.php');
                exit;
            } elseif ($user['role'] === 'kurir') {
                header('Location: kurir/dashboard.php');
                exit;
            }
        } else {
            set_flash('error', 'Username atau password salah. Silakan coba lagi.');
        }
    }
    header('Location: login.php');
    exit;
}

$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Masuk Staf & Kurir — Laundry HiEnd 2</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .login-bg {
            background: linear-gradient(180deg, #04328C 0%, #0D56D9 48%, #7BB6FF 85%, #F3F7FD 100%);
        }
    </style>
</head>
<body class="login-bg text-slate-800 min-h-[100dvh] flex flex-col justify-center items-center px-4 py-6">

    <div class="w-full max-w-sm sm:max-w-md">
        <div class="text-center text-white mb-5">
            <div class="w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-white text-[#0D56D9] flex items-center justify-center mx-auto mb-2.5 shadow-lg">
                <svg class="w-8 h-8 sm:w-9 sm:h-9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 6a2 2 0 1 0-2-2c0 .74.4 1.39 1 1.73V7l-7 4.2a1.5 1.5 0 0 0 .77 2.8h14.46a1.5 1.5 0 0 0 .77-2.8L13 7"/>
                    <path d="M18 3l.6 1.4L20 5l-1.4.6L18 7l-.6-1.4L16 5l1.4-.6L18 3z" fill="currentColor" stroke="none"/>
                </svg>
            </div>
            <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight">Laundry HiEnd 2</h1>
            <p class="text-xs text-blue-100 mt-0.5">Portal Staf & Kurir</p>
        </div>

        <div class="bg-white rounded-[26px] p-5 sm:p-8 shadow-2xl shadow-blue-950/15 border border-white">
            <h2 class="text-lg sm:text-xl font-extrabold text-slate-900">Masuk Akun</h2>
            <p class="text-xs text-slate-500 mt-0.5 mb-5">Gunakan username & kata sandi kerja Anda.</p>

            <?php if ($flash): ?>
                <div class="mb-4 p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold">
                    <?= e($flash['message']) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="space-y-3.5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Username</label>
                    <input type="text" name="username" required autofocus autocomplete="username" placeholder="Contoh: karyawan1" 
                           class="w-full min-h-[48px] px-4 py-3 rounded-2xl bg-slate-100 border-2 border-transparent focus:border-blue-600 focus:bg-white focus:outline-none text-base sm:text-sm font-semibold">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Password</label>
                    <div class="relative">
                        <input type="password" id="password-field" name="password" required autocomplete="current-password" placeholder="Kata sandi" 
                               class="w-full min-h-[48px] px-4 py-3 pr-20 rounded-2xl bg-slate-100 border-2 border-transparent focus:border-blue-600 focus:bg-white focus:outline-none text-base sm:text-sm font-semibold">
                        <button type="button" onclick="togglePassword()" id="toggle-btn" class="absolute inset-y-0 right-0 px-4 text-xs font-extrabold text-blue-600 hover:text-blue-800 min-w-[64px]">
                            Lihat
                        </button>
                    </div>
                </div>
                <button type="submit" class="w-full min-h-[48px] py-3.5 bg-slate-950 hover:bg-blue-700 active:scale-[0.99] text-white font-extrabold rounded-2xl text-sm shadow-md transition mt-1">
                    Masuk
                </button>
            </form>

            <div class="mt-5 pt-4 border-t border-slate-100 text-center">
                <a href="index.php" class="inline-flex items-center justify-center min-h-[40px] px-3 text-xs font-bold text-slate-500 hover:text-blue-600 transition">
                    &larr; Halaman Pelanggan
                </a>
            </div>
        </div>
    </div>

    <script>
        function togglePassword() {
            const input = document.getElementById('password-field');
            const btn = document.getElementById('toggle-btn');
            if (input.type === 'password') {
                input.type = 'text';
                btn.innerText = 'Tutup';
            } else {
                input.type = 'password';
                btn.innerText = 'Lihat';
            }
        }
    </script>
</body>
</html>
