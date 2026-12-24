<?php
require_once __DIR__ . '/template.php';

$aksi_get = $_GET['aksi'] ?? '';

// Proses Logout
if ($aksi_get === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (cek_csrf(ambil_csrf_request())) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        session_start();
        set_flash('info', 'Anda telah keluar dari Aula Akademia.');
        redirect_ke('index.php');
    } else {
        set_flash('error', 'Token keamanan tidak valid.');
        redirect_ke('index.php');
    }
}

// Sanitasi parameter next agar hanya menuju halaman lokal proyek
function sanitasi_next_url(string $next): string
{
    $whitelist = ['index.php', 'jadwal.php', 'ajukan.php', 'tiket.php', 'admin.php'];
    $parsed = parse_url($next);
    $file = basename($parsed['path'] ?? 'index.php');
    if (!in_array($file, $whitelist, true)) {
        return 'index.php';
    }
    return $file . (!empty($parsed['query']) ? ('?' . $parsed['query']) : '');
}

$next_url = sanitasi_next_url((string)($_GET['next'] ?? $_POST['next'] ?? 'index.php'));
$error_form = '';
$tab_aktif = 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $aksi_get !== 'logout') {
    if (!cek_csrf(ambil_csrf_request())) {
        $error_form = 'Token keamanan CSRF tidak valid. Muat ulang halaman lalu coba kembali.';
    } else {
        $mode = $_POST['mode'] ?? 'login';
        if ($mode === 'register') {
            $tab_aktif = 'register';
            $nama = trim((string)($_POST['nama'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');
            $konfirmasi = (string)($_POST['password_confirm'] ?? '');

            if (mb_strlen($nama) < 3) {
                $error_form = 'Nama lengkap minimal 3 karakter.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error_form = 'Format alamat email tidak valid.';
            } elseif (strlen($password) < 6) {
                $error_form = 'Kata sandi minimal 6 karakter.';
            } elseif ($password !== $konfirmasi) {
                $error_form = 'Konfirmasi kata sandi tidak sama.';
            } else {
                $cek = db_fetch_one($conn, "SELECT id FROM users WHERE email = ?", 's', [$email]);
                if ($cek) {
                    $error_form = 'Alamat email tersebut sudah terdaftar.';
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $res = db_exec(
                        $conn,
                        "INSERT INTO users (nama, email, password, role, aktif, created_at) VALUES (?, ?, ?, 'MAHASISWA', 1, NOW())",
                        'sss',
                        [$nama, $email, $hash]
                    );
                    $uid = (int)$res['insert_id'];
                    catat_audit($conn, null, $uid, 'REGISTER_USER', 'Registrasi akun mahasiswa baru: ' . $email);
                    set_flash('success', 'Pendaftaran berhasil! Silakan masuk dengan akun Anda.');
                    redirect_ke('login.php');
                }
            }
        } else {
            $tab_aktif = 'login';
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');

            if ($email === '' || $password === '') {
                $error_form = 'Email dan kata sandi wajib diisi.';
            } else {
                $user = db_fetch_one(
                    $conn,
                    "SELECT id, nama, email, password, role, id_dosen, id_rombel, aktif FROM users WHERE email = ?",
                    's',
                    [$email]
                );
                if (!$user || (int)$user['aktif'] !== 1 || !password_verify($password, $user['password'])) {
                    $error_form = 'Email atau kata sandi tidak sesuai, atau akun sedang dinonaktifkan.';
                } else {
                    session_regenerate_id(true);
                    $_SESSION['user'] = [
                        'id'        => (int)$user['id'],
                        'nama'      => $user['nama'],
                        'email'     => $user['email'],
                        'role'      => $user['role'],
                        'id_dosen'  => $user['id_dosen'] !== null ? (int)$user['id_dosen'] : null,
                        'id_rombel' => $user['id_rombel'] !== null ? (int)$user['id_rombel'] : null,
                    ];
                    csrf_token();
                    catat_audit($conn, null, (int)$user['id'], 'LOGIN', 'Masuk sistem sebagai ' . $user['role'] . ' (' . $user['email'] . ').');
                    set_flash('success', 'Selamat datang kembali, ' . $user['nama'] . '.');
                    redirect_ke($next_url !== 'index.php' ? $next_url : ($user['role'] === 'ADMIN' ? 'admin.php' : 'jadwal.php'));
                }
            }
        }
    }
}

$demo_akun = [
    ['email' => 'admin@kampus.test',   'nama' => 'Admin Akademik',      'role' => 'ADMIN · Penuh'],
    ['email' => 'kaprodi@kampus.test', 'nama' => 'Dr. Ratna Dewi',      'role' => 'KAPRODI · Review'],
    ['email' => 'hendra@kampus.test',  'nama' => 'Dr. Hendra Wijaya',   'role' => 'DOSEN · IF101/IF104'],
    ['email' => 'rina@kampus.test',    'nama' => 'Rina Kusuma, M.Kom.', 'role' => 'DOSEN · IF102/IF104'],
    ['email' => 'budi@kampus.test',    'nama' => 'Budi Santoso, M.T.',  'role' => 'DOSEN · IF103/SI201'],
    ['email' => 'pj1a@kampus.test',    'nama' => 'Arya Pratama',        'role' => 'PJ_KELAS · TI-1A'],
    ['email' => 'pj1b@kampus.test',    'nama' => 'Nadia Putri',         'role' => 'PJ_KELAS · TI-1B'],
    ['email' => 'ormawa@kampus.test',  'nama' => 'BEM & Ormawa',        'role' => 'MAHASISWA · P4/P5'],
];

render_header('Masuk Sistem', 'beranda');
?>

<section class="page-shell">
  <div class="container">
    <div class="page-header">
      <div>
        <span class="page-kicker"><?= svg_crown(14) ?> Gerbang Akademia</span>
        <h1 class="page-title">Masuk ke Aula Akademia</h1>
        <p class="page-subtitle">Akses pengelolaan jadwal, pengajuan perubahan ruang, dan konfirmasi tukar jadwal.</p>
      </div>
    </div>

    <div class="auth-wrap">
      <div class="card">
        <div class="tabs">
          <button type="button" class="tab-btn<?= $tab_aktif === 'login' ? ' active' : '' ?>" data-tab-group="auth" data-tab-target="panelLogin">Masuk Akun</button>
          <button type="button" class="tab-btn<?= $tab_aktif === 'register' ? ' active' : '' ?>" data-tab-group="auth" data-tab-target="panelRegister">Daftar Mahasiswa</button>
        </div>

        <?php if ($error_form !== ''): ?>
          <div class="callout callout-err"><?= svg_icon('warning', 18) ?><div><?= e($error_form) ?></div></div>
        <?php endif; ?>

        <div id="panelLogin" data-tab-panel="auth" class="<?= $tab_aktif === 'login' ? '' : 'hidden' ?>">
          <form method="post" action="login.php">
            <?= csrf_input() ?>
            <input type="hidden" name="mode" value="login">
            <input type="hidden" name="next" value="<?= e($next_url) ?>">
            <div class="form-group" style="margin-bottom:14px;">
              <label for="loginEmail">Email Kampus</label>
              <input type="email" id="loginEmail" name="email" placeholder="nama@kampus.test" required autocomplete="email">
            </div>
            <div class="form-group" style="margin-bottom:20px;">
              <label for="loginPassword">Kata Sandi</label>
              <input type="password" id="loginPassword" name="password" placeholder="Masukkan kata sandi" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;">Masuk Sistem <?= svg_icon('arrow', 15) ?></button>
          </form>
        </div>

        <div id="panelRegister" data-tab-panel="auth" class="<?= $tab_aktif === 'register' ? '' : 'hidden' ?>">
          <form method="post" action="login.php">
            <?= csrf_input() ?>
            <input type="hidden" name="mode" value="register">
            <div class="form-group" style="margin-bottom:12px;">
              <label for="regNama">Nama Lengkap / Organisasi</label>
              <input type="text" id="regNama" name="nama" placeholder="Contoh: Raka Mahendra" required>
            </div>
            <div class="form-group" style="margin-bottom:12px;">
              <label for="regEmail">Email</label>
              <input type="email" id="regEmail" name="email" placeholder="mahasiswa@kampus.test" required>
            </div>
            <div class="form-grid" style="margin-bottom:18px;">
              <div class="form-group">
                <label for="regPass">Kata Sandi</label>
                <input type="password" id="regPass" name="password" minlength="6" required>
              </div>
              <div class="form-group">
                <label for="regPass2">Ulangi Kata Sandi</label>
                <input type="password" id="regPass2" name="password_confirm" minlength="6" required>
              </div>
            </div>
            <p class="form-hint" style="margin-bottom:14px;">Akun baru otomatis terdaftar dengan peran <strong>MAHASISWA</strong> (prioritas pengajuan P4/P5).</p>
            <button type="submit" class="btn btn-primary" style="width:100%;">Buat Akun Mahasiswa</button>
          </form>
        </div>
      </div>

      <div class="card">
        <div class="card-header" style="margin-bottom:12px;">
          <h2 class="card-title">Akun Demo Simulasi</h2>
          <span class="badge badge-pending"><?= DEV_MODE ? 'DEV_MODE ON' : 'DEV_MODE OFF' ?></span>
        </div>
        <?php if (DEV_MODE): ?>
          <p class="muted" style="font-size:13px;margin-bottom:8px;">Klik salah satu kartu di bawah untuk mengisi email &amp; kata sandi (<code>password</code>) secara otomatis.</p>
          <div class="demo-grid">
            <?php foreach ($demo_akun as $dm): ?>
              <button type="button" class="demo-pill" data-demo-email="<?= e($dm['email']) ?>">
                <strong><?= e($dm['nama']) ?></strong>
                <span><?= e($dm['role']) ?></span><br>
                <span style="color:var(--gold);"><?= e($dm['email']) ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="muted italic">Mode pengembangan dimatikan. Gunakan kredensial resmi dari Admin Akademik.</p>
        <?php endif; ?>

        <div class="callout callout-info" style="margin-top:18px;margin-bottom:0;">
          <?= svg_icon('shield', 18) ?>
          <div style="font-size:12.5px;">Keamanan aktif: hashing <code>bcrypt</code>, proteksi <code>CSRF</code>, regenerasi ID sesi saat login, dan pembatasan akses RBAC di sisi server.</div>
        </div>
      </div>
    </div>
  </div>
</section>

<?php render_footer(); ?>
