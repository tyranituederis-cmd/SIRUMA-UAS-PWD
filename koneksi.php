<?php
/**
 * AULA AKADEMIA — Koneksi Database, Keamanan, & Mesin Transaksi Dual-Layer
 * PHP 8 Prosedural Murni + MySQLi Prosedural Murni (MariaDB 10.4+ / MySQL 8.0+)
 */

// ---------------------------------------------------------------------
// 1. KONFIGURASI SISTEM & DATABASE
// ---------------------------------------------------------------------
define('APP_NAME', 'Aula Akademia');
define('DEV_MODE', true);
define('BUFFER_RUANG', 15);           // Jeda antar sesi ruangan sama (menit)
define('TTL_SWAP_JAM', 12);           // Soft lock konfirmasi pihak kedua (jam)
define('TTL_ADMIN_JAM', 24);          // Soft lock antrean persetujuan admin (jam)
define('WAJIB_KAPRODI_PERMANEN', false);

define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'ruang_kampus');

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Hardening sesi
if (session_status() === PHP_SESSION_NONE) {
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $is_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Koneksi MySQLi prosedural + sinkronisasi zona waktu DB sebagai sumber kebenaran tunggal
$conn = null;
try {
    $conn = mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    mysqli_set_charset($conn, 'utf8mb4');
    mysqli_query($conn, "SET time_zone = '+07:00'");
} catch (mysqli_sql_exception $db_err) {
    http_response_code(503);
    $pesan_err = DEV_MODE ? $db_err->getMessage() : 'Koneksi basis data gagal.';
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Koneksi Basis Data — Aula Akademia</title>';
    echo '<link rel="stylesheet" href="assets/style.css"></head><body><main class="page-shell"><div class="container">';
    echo '<div class="card" style="max-width:640px;margin:60px auto;text-align:center;">';
    echo '<p class="page-kicker">KONFIGURASI XAMPP</p>';
    echo '<h1 class="page-title" style="margin-bottom:10px;">Basis Data Belum Terhubung</h1>';
    echo '<p class="muted">Pastikan layanan MySQL/MariaDB di XAMPP sudah aktif dan file <code>database.sql</code> telah di-import ke database <strong>' . htmlspecialchars(DB_NAME, ENT_QUOTES, 'UTF-8') . '</strong>.</p>';
    echo '<div class="callout callout-err" style="text-align:left;margin-top:16px;"><div>' . htmlspecialchars($pesan_err, ENT_QUOTES, 'UTF-8') . '</div></div>';
    echo '</div></div></main></body></html>';
    exit;
}

// ---------------------------------------------------------------------
// 2. HELPER KEAMANAN, ESCAPING, CSRF, FLASH, & REDIRECT
// ---------------------------------------------------------------------
function e($nilai): string
{
    return htmlspecialchars((string)$nilai, ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_input(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function cek_csrf($token): bool
{
    if (!is_string($token) || $token === '') {
        return false;
    }
    return hash_equals(csrf_token(), $token);
}

function ambil_csrf_request(): string
{
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        return $_POST['csrf_token'];
    }
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        return $_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    return '';
}

function redirect_ke(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function set_flash(string $tipe, string $pesan): void
{
    $_SESSION['flash'] = ['tipe' => $tipe, 'pesan' => $pesan];
}

function ambil_flash(): ?array
{
    if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function user_saat_ini(): ?array
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }
    return $_SESSION['user'];
}

function sudah_login(): bool
{
    return user_saat_ini() !== null;
}

function wajib_login(): void
{
    if (!sudah_login()) {
        $next = basename($_SERVER['PHP_SELF'] ?? 'index.php');
        if (!empty($_SERVER['QUERY_STRING'])) {
            $next .= '?' . $_SERVER['QUERY_STRING'];
        }
        set_flash('warning', 'Silakan masuk terlebih dahulu untuk mengakses halaman ini.');
        redirect_ke('login.php?next=' . urlencode($next));
    }
}

function wajib_role(array $roles): void
{
    wajib_login();
    $u = user_saat_ini();
    if (!in_array($u['role'], $roles, true)) {
        http_response_code(403);
        set_flash('error', 'Akses ditolak. Peran akun Anda tidak memiliki izin untuk halaman tersebut.');
        redirect_ke('index.php');
    }
}

function is_admin_user(?array $u = null): bool
{
    $u = $u ?? user_saat_ini();
    return $u !== null && $u['role'] === 'ADMIN';
}

function is_kaprodi_user(?array $u = null): bool
{
    $u = $u ?? user_saat_ini();
    return $u !== null && $u['role'] === 'KAPRODI';
}

// ---------------------------------------------------------------------
// 3. HELPER FORMAT, LABEL, & VALIDASI WAKTU
// ---------------------------------------------------------------------
function nama_hari_id(int $iso_hari): string
{
    $peta = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];
    return $peta[$iso_hari] ?? 'Tidak diketahui';
}

function nama_bulan_id(int $bulan): string
{
    $peta = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    return $peta[$bulan] ?? '';
}

function format_tanggal_id(?string $tgl, bool $pakai_hari = true): string
{
    if (!$tgl || !valid_format_tanggal($tgl)) {
        return '-';
    }
    $ts = strtotime($tgl . ' 00:00:00');
    $hari = nama_hari_id((int)date('N', $ts));
    $teks = (int)date('j', $ts) . ' ' . nama_bulan_id((int)date('n', $ts)) . ' ' . date('Y', $ts);
    return $pakai_hari ? ($hari . ', ' . $teks) : $teks;
}

function format_datetime_id(?string $dt): string
{
    if (!$dt) {
        return '-';
    }
    $ts = strtotime($dt);
    if ($ts === false) {
        return (string)$dt;
    }
    return (int)date('j', $ts) . ' ' . nama_bulan_id((int)date('n', $ts)) . ' ' . date('Y', $ts) . ' ' . date('H:i', $ts) . ' WIB';
}

function format_jam(?string $jam): string
{
    if (!$jam) {
        return '-';
    }
    return substr((string)$jam, 0, 5);
}

function valid_format_tanggal(string $tgl): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tgl, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function valid_format_jam(string $jam): bool
{
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $jam)) {
        return false;
    }
    return true;
}

function normalisasi_jam(string $jam): string
{
    $jam = trim($jam);
    if (preg_match('/^(\d{2}):(\d{2})$/', $jam)) {
        return $jam . ':00';
    }
    return $jam;
}

function menit_dari_jam(string $jam): int
{
    $bagian = explode(':', $jam);
    return ((int)($bagian[0] ?? 0)) * 60 + ((int)($bagian[1] ?? 0));
}

function label_status(string $status): string
{
    $peta = [
        'MASTER'               => 'Jadwal Tetap',
        'APPROVED'             => 'Disetujui',
        'PENDING_ADMIN'        => 'Menunggu Admin',
        'SOFT_LOCK'            => 'Soft Lock',
        'WAITING_COUNTERPARTY' => 'Menunggu Konfirmasi',
        'REJECTED'             => 'Ditolak',
        'EXPIRED'              => 'Kedaluwarsa',
        'CANCELLED'            => 'Dibatalkan',
        'PREEMPTED'            => 'Digeser (Preempt)',
    ];
    return $peta[$status] ?? $status;
}

function kelas_badge_status(string $status): string
{
    $peta = [
        'MASTER'               => 'badge-master',
        'APPROVED'             => 'badge-approved',
        'PENDING_ADMIN'        => 'badge-pending',
        'SOFT_LOCK'            => 'badge-soft_lock',
        'WAITING_COUNTERPARTY' => 'badge-waiting',
        'REJECTED'             => 'badge-rejected',
        'CANCELLED'            => 'badge-cancelled',
        'EXPIRED'              => 'badge-expired',
        'PREEMPTED'            => 'badge-preempted',
    ];
    return $peta[$status] ?? 'badge-expired';
}

function label_tipe_aksi(string $tipe): string
{
    $peta = [
        'BOOK'        => 'Peminjaman Baru',
        'MOVE'        => 'Pemindahan Jadwal',
        'ADD'         => 'Sesi Ekstra / Split',
        'SWAP'        => 'Tukar Jadwal',
        'REVERT_SWAP' => 'Pembalikan Swap',
        'RELEASE'     => 'Lepas Dini',
    ];
    return $peta[$tipe] ?? $tipe;
}

function label_prioritas(int $p): string
{
    $peta = [
        1 => 'P1 · Ujian / Darurat',
        2 => 'P2 · Kuliah Reguler',
        3 => 'P3 · Pengganti / Move / Swap',
        4 => 'P4 · Seminar / Workshop',
        5 => 'P5 · Ormawa / Non-Akademik',
    ];
    return $peta[$p] ?? ('P' . $p);
}

function opsi_prioritas_role(string $role): array
{
    if ($role === 'ADMIN' || $role === 'KAPRODI') {
        return [1, 2, 3, 4, 5];
    }
    if ($role === 'DOSEN') {
        return [2, 3, 4, 5];
    }
    if ($role === 'PJ_KELAS') {
        return [3, 4, 5];
    }
    return [4, 5];
}

function default_gambar_ruang(string $tipe, ?string $gambar_url = null): string
{
    if ($gambar_url && trim($gambar_url) !== '') {
        return trim($gambar_url);
    }
    if ($tipe === 'lab') {
        return 'assets/ruang-lab.svg';
    }
    if ($tipe === 'aula') {
        return 'assets/ruang-aula.svg';
    }
    return 'assets/ruang-teori.svg';
}

function daftar_fasilitas_populer(): array
{
    return ['Proyektor', 'AC', 'Papan Tulis', 'Audio', 'WiFi', 'PC 30 Unit', 'LAN', 'Panggung', 'Mikrofon', 'TV LED', 'Konferensi Video'];
}

function parse_csv_list(string $csv): array
{
    $bagian = explode(',', $csv);
    $hasil = [];
    foreach ($bagian as $item) {
        $bersih = trim($item);
        if ($bersih !== '') {
            $hasil[] = $bersih;
        }
    }
    return $hasil;
}

// ---------------------------------------------------------------------
// 4. HELPER QUERY MYSQLI PROSEDURAL (100% Prepared Statements)
// ---------------------------------------------------------------------
function db_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '' && count($params) > 0) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
        mysqli_free_result($res);
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

function db_fetch_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $rows = db_fetch_all($conn, $sql, $types, $params);
    return $rows[0] ?? null;
}

function db_exec(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '' && count($params) > 0) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $affected = mysqli_stmt_affected_rows($stmt);
    $insert_id = (int)mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    return ['affected' => $affected, 'insert_id' => $insert_id];
}

function waktu_server(mysqli $conn): array
{
    $row = db_fetch_one($conn, "SELECT NOW() AS now_dt, CURDATE() AS today_dt, CURTIME() AS now_time");
    return [
        'datetime' => $row['now_dt'] ?? date('Y-m-d H:i:s'),
        'date'     => $row['today_dt'] ?? date('Y-m-d'),
        'time'     => $row['now_time'] ?? date('H:i:s'),
    ];
}

function tanggal_senin_minggu_ini(string $tgl): string
{
    $ts = strtotime($tgl . ' 00:00:00');
    $iso = (int)date('N', $ts);
    return date('Y-m-d', strtotime('-' . ($iso - 1) . ' days', $ts));
}

function tanggal_senin_mendatang(mysqli $conn): string
{
    $row = db_fetch_one($conn, "SELECT DATE_ADD(CURDATE(), INTERVAL (7 - WEEKDAY(CURDATE())) DAY) AS next_mon");
    return $row['next_mon'] ?? date('Y-m-d', strtotime('next monday'));
}

function generate_kode_tiket(mysqli $conn): string
{
    $tahun = date('Y');
    for ($i = 0; $i < 10; $i++) {
        $acak = strtoupper(bin2hex(random_bytes(2)));
        $kode = 'TK-' . $tahun . '-' . $acak;
        $ada = db_fetch_one($conn, "SELECT id FROM pengajuan WHERE kode_tiket = ?", 's', [$kode]);
        if (!$ada) {
            return $kode;
        }
    }
    return 'TK-' . $tahun . '-' . strtoupper(substr(uniqid('', true), -6));
}

// ---------------------------------------------------------------------
// 5. AUDIT LOG & NOTIFIKASI
// ---------------------------------------------------------------------
function catat_audit(
    mysqli $conn,
    ?int $id_pengajuan,
    ?int $aktor_id,
    string $aksi,
    string $keterangan,
    $data_sebelum = null,
    $data_sesudah = null
): void {
    $sebelum_txt = $data_sebelum === null ? null : (is_string($data_sebelum) ? $data_sebelum : json_encode($data_sebelum, JSON_UNESCAPED_UNICODE));
    $sesudah_txt = $data_sesudah === null ? null : (is_string($data_sesudah) ? $data_sesudah : json_encode($data_sesudah, JSON_UNESCAPED_UNICODE));
    $ket_pendek = mb_substr($keterangan, 0, 250);
    $aksi_pendek = mb_substr($aksi, 0, 50);

    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO audit_log (id_pengajuan, aktor_id, aksi, keterangan, data_sebelum, data_sesudah, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    mysqli_stmt_bind_param($stmt, 'iissss', $id_pengajuan, $aktor_id, $aksi_pendek, $ket_pendek, $sebelum_txt, $sesudah_txt);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function kirim_notifikasi(mysqli $conn, int $user_id, ?int $id_pengajuan, string $judul, string $pesan): void
{
    if ($user_id <= 0) {
        return;
    }
    $judul_pendek = mb_substr($judul, 0, 100);
    $pesan_pendek = mb_substr($pesan, 0, 250);
    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO notifikasi (user_id, id_pengajuan, judul, pesan, dibaca, created_at)
         VALUES (?, ?, ?, ?, 0, NOW())"
    );
    mysqli_stmt_bind_param($stmt, 'iiss', $user_id, $id_pengajuan, $judul_pendek, $pesan_pendek);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function kirim_notifikasi_ke_admin(mysqli $conn, ?int $id_pengajuan, string $judul, string $pesan): void
{
    $admins = db_fetch_all($conn, "SELECT id FROM users WHERE role = 'ADMIN' AND aktif = 1");
    foreach ($admins as $adm) {
        kirim_notifikasi($conn, (int)$adm['id'], $id_pengajuan, $judul, $pesan);
    }
}

function hitung_notif_unread(mysqli $conn, int $user_id): int
{
    $row = db_fetch_one($conn, "SELECT COUNT(*) AS jml FROM notifikasi WHERE user_id = ? AND dibaca = 0", 'i', [$user_id]);
    return (int)($row['jml'] ?? 0);
}

function ambil_notifikasi_terbaru(mysqli $conn, int $user_id, int $limit = 8): array
{
    return db_fetch_all(
        $conn,
        "SELECT id, id_pengajuan, judul, pesan, dibaca, created_at
         FROM notifikasi
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT ?",
        'ii',
        [$user_id, $limit]
    );
}

function ambil_snapshot_pengajuan(mysqli $conn, int $id_pengajuan): ?array
{
    $header = db_fetch_one(
        $conn,
        "SELECT id, kode_tiket, tipe_aksi, cakupan, pemohon_id, pihak_terkait_id, parent_pengajuan_id,
                status, prioritas, expires_at, jumlah_peserta, fasilitas_wajib, catatan_admin, approved_by, checkin_at
         FROM pengajuan WHERE id = ?",
        'i',
        [$id_pengajuan]
    );
    if (!$header) {
        return null;
    }
    $slots = db_fetch_all(
        $conn,
        "SELECT ds.peran_slot, ds.id_jadwal_ref, r.kode AS ruang, ds.tanggal, ds.jam_mulai, ds.jam_selesai, ds.allow_parallel
         FROM detail_slot ds
         INNER JOIN ruangan r ON r.id = ds.id_ruangan
         WHERE ds.id_pengajuan = ?
         ORDER BY ds.peran_slot ASC, ds.tanggal ASC, ds.jam_mulai ASC",
        'i',
        [$id_pengajuan]
    );
    $header['slots'] = $slots;
    return $header;
}

// ---------------------------------------------------------------------
// 6. ANTI RACE CONDITION, DETERMINISTIC LOCKING & DEADLOCK RETRY (1213)
// ---------------------------------------------------------------------
function kunci_sumber_daya(mysqli $conn, array $peta_kunci): void
{
    // Urutan deterministik wajib: pengajuan -> ruangan -> dosen -> rombel -> jadwal_master
    $urutan = ['pengajuan', 'ruangan', 'dosen', 'rombel', 'jadwal_master'];
    foreach ($urutan as $tabel) {
        if (empty($peta_kunci[$tabel]) || !is_array($peta_kunci[$tabel])) {
            continue;
        }
        $ids = [];
        foreach ($peta_kunci[$tabel] as $raw_id) {
            $id = (int)$raw_id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (count($ids) === 0) {
            continue;
        }
        ksort($ids, SORT_NUMERIC);
        $list = array_values($ids);
        $ph = implode(',', array_fill(0, count($list), '?'));
        $types = str_repeat('i', count($list));
        // Whitelist tabel di atas memastikan interpolasi nama tabel 100% aman
        $sql = "SELECT id FROM {$tabel} WHERE id IN ({$ph}) ORDER BY id ASC FOR UPDATE";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, $types, ...$list);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        if ($res) {
            mysqli_free_result($res);
        }
        mysqli_stmt_close($stmt);
    }
}

function jalankan_transaksi_retry(mysqli $conn, callable $callback, int $max_retry = 3)
{
    $attempt = 0;
    while (true) {
        $attempt++;
        try {
            mysqli_query($conn, "SET innodb_lock_wait_timeout = 5");
            mysqli_query($conn, "SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            mysqli_begin_transaction($conn);
            $hasil = $callback($conn);
            mysqli_commit($conn);
            return $hasil;
        } catch (mysqli_sql_exception $e) {
            mysqli_rollback($conn);
            if ($e->getCode() === 1213 && $attempt < $max_retry) {
                usleep(random_int(20000, 90000));
                continue;
            }
            throw $e;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }
    }
}

// ---------------------------------------------------------------------
// 7. SOFT LOCK TTL LAPIS 3 (Pembersihan Atomik Pembaruan Kondisional Atomik — MariaDB 10.4+)
// ---------------------------------------------------------------------
function bersihkan_expired(mysqli $conn): int
{
    $kandidat = db_fetch_all(
        $conn,
        "SELECT id, kode_tiket, pemohon_id, pihak_terkait_id, status, expires_at
         FROM pengajuan
         WHERE status IN ('WAITING_COUNTERPARTY', 'PENDING_ADMIN')
           AND expires_at IS NOT NULL
           AND expires_at <= NOW()
         LIMIT 50"
    );
    $jumlah = 0;
    foreach ($kandidat as $row) {
        $pid = (int)$row['id'];
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE pengajuan
             SET status = 'EXPIRED', updated_at = NOW()
             WHERE id = ?
               AND status IN ('WAITING_COUNTERPARTY', 'PENDING_ADMIN')
               AND expires_at IS NOT NULL
               AND expires_at <= NOW()"
        );
        mysqli_stmt_bind_param($stmt, 'i', $pid);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        if ($aff === 1) {
            $jumlah++;
            catat_audit(
                $conn,
                $pid,
                null,
                'EXPIRE_TTL',
                'Soft lock tiket ' . $row['kode_tiket'] . ' kedaluwarsa otomatis oleh sistem.',
                ['status' => $row['status'], 'expires_at' => $row['expires_at']],
                ['status' => 'EXPIRED']
            );
            kirim_notifikasi(
                $conn,
                (int)$row['pemohon_id'],
                $pid,
                'Tiket Kedaluwarsa: ' . $row['kode_tiket'],
                'Batas waktu soft lock untuk pengajuan ' . $row['kode_tiket'] . ' telah berakhir.'
            );
            if (!empty($row['pihak_terkait_id'])) {
                kirim_notifikasi(
                    $conn,
                    (int)$row['pihak_terkait_id'],
                    $pid,
                    'Permintaan Swap Kedaluwarsa',
                    'Permintaan tukar jadwal ' . $row['kode_tiket'] . ' telah melewati batas waktu konfirmasi.'
                );
            }
        }
    }
    return $jumlah;
}

// ---------------------------------------------------------------------
// 8. READ-TIME OVERLAY & KALENDER AKADEMIK
// ---------------------------------------------------------------------
function ambil_status_kalender(mysqli $conn, string $tanggal): array
{
    $row = db_fetch_one(
        $conn,
        "SELECT tanggal, jenis, keterangan FROM kalender_akademik WHERE tanggal = ?",
        's',
        [$tanggal]
    );
    if ($row) {
        return $row;
    }
    return [
        'tanggal'    => $tanggal,
        'jenis'      => 'AKTIF',
        'keterangan' => 'Hari Perkuliahan Aktif',
    ];
}

function ekspansi_tanggal_efektif(mysqli $conn, string $tgl_mulai, string $tgl_selesai, int $batas_minggu = 60): array
{
    $aktif = [];
    $dilewati = [];
    $cur_ts = strtotime($tgl_mulai . ' 00:00:00');
    $end_ts = strtotime($tgl_selesai . ' 00:00:00');
    if ($cur_ts === false || $end_ts === false || $cur_ts > $end_ts) {
        return ['tanggal_aktif' => [], 'dilewati' => []];
    }

    $cal_rows = db_fetch_all(
        $conn,
        "SELECT tanggal, jenis, keterangan FROM kalender_akademik WHERE tanggal BETWEEN ? AND ? AND jenis IN ('LIBUR','UTS','UAS')",
        'ss',
        [$tgl_mulai, $tgl_selesai]
    );
    $cal_map = [];
    foreach ($cal_rows as $cr) {
        $cal_map[$cr['tanggal']] = $cr;
    }

    $hitung = 0;
    while ($cur_ts <= $end_ts && $hitung < $batas_minggu) {
        $tgl = date('Y-m-d', $cur_ts);
        if (isset($cal_map[$tgl])) {
            $dilewati[] = [
                'tanggal'    => $tgl,
                'jenis'      => $cal_map[$tgl]['jenis'],
                'keterangan' => $cal_map[$tgl]['keterangan'],
            ];
        } else {
            $aktif[] = $tgl;
        }
        $cur_ts = strtotime('+7 days', $cur_ts);
        $hitung++;
    }
    return ['tanggal_aktif' => $aktif, 'dilewati' => $dilewati];
}

function ambil_slot_aktif(mysqli $conn, string $tanggal, int $kecuali_id = 0): array
{
    if (!valid_format_tanggal($tanggal)) {
        return [];
    }
    $hari_iso = (int)date('N', strtotime($tanggal . ' 00:00:00'));

    $sql = "SELECT
              'MASTER' AS sumber,
              0 AS id_pengajuan,
              '' AS kode_tiket,
              'MASTER' AS tipe_aksi,
              'MASTER' AS status_tiket,
              2 AS prioritas,
              CAST(NULL AS DATETIME) AS expires_at,
              CAST(NULL AS DATETIME) AS checkin_at,
              jm.id AS id_jadwal_ref,
              jm.id_ruangan,
              r.kode AS kode_ruangan,
              r.nama AS nama_ruangan,
              r.tipe AS tipe_ruangan,
              jm.id_dosen,
              d.nama AS nama_dosen,
              jm.id_rombel,
              rb.kode AS kode_rombel,
              rb.nama AS nama_rombel,
              rb.jumlah_mahasiswa AS jumlah_peserta,
              jm.id_matkul,
              m.kode AS kode_matkul,
              m.nama AS nama_matkul,
              ? AS tanggal,
              jm.jam_mulai,
              jm.jam_selesai,
              0 AS allow_parallel,
              0 AS pemohon_id,
              'Jadwal kuliah tetap' AS alasan
            FROM jadwal_master jm
            INNER JOIN ruangan r ON r.id = jm.id_ruangan
            INNER JOIN dosen d ON d.id = jm.id_dosen
            INNER JOIN rombel rb ON rb.id = jm.id_rombel
            INNER JOIN matkul m ON m.id = jm.id_matkul
            WHERE jm.aktif = 1
              AND jm.hari = ?
              AND jm.berlaku_mulai <= ?
              AND jm.berlaku_selesai >= ?
              AND NOT EXISTS (
                SELECT 1
                FROM detail_slot ds_rel
                INNER JOIN pengajuan p_rel ON p_rel.id = ds_rel.id_pengajuan
                WHERE ds_rel.peran_slot = 'OLD_RELEASE'
                  AND ds_rel.id_jadwal_ref = jm.id
                  AND ds_rel.tanggal = ?
                  AND p_rel.status = 'APPROVED'
                  AND p_rel.tipe_aksi != 'REVERT_SWAP'
                  AND p_rel.id != ?
              )
            UNION ALL
            SELECT
              CASE WHEN p.status = 'APPROVED' THEN 'APPROVED' ELSE 'SOFT_LOCK' END AS sumber,
              p.id AS id_pengajuan,
              p.kode_tiket,
              p.tipe_aksi,
              p.status AS status_tiket,
              p.prioritas,
              p.expires_at,
              p.checkin_at,
              ds.id_jadwal_ref,
              ds.id_ruangan,
              r.kode AS kode_ruangan,
              r.nama AS nama_ruangan,
              r.tipe AS tipe_ruangan,
              ds.id_dosen,
              COALESCE(d.nama, '-') AS nama_dosen,
              ds.id_rombel,
              COALESCE(rb.kode, '-') AS kode_rombel,
              COALESCE(rb.nama, '-') AS nama_rombel,
              CASE WHEN ds.jumlah_peserta > 0 THEN ds.jumlah_peserta ELSE p.jumlah_peserta END AS jumlah_peserta,
              jm.id_matkul,
              COALESCE(m.kode, p.tipe_aksi) AS kode_matkul,
              COALESCE(m.nama, p.alasan) AS nama_matkul,
              ds.tanggal,
              ds.jam_mulai,
              ds.jam_selesai,
              ds.allow_parallel,
              p.pemohon_id,
              p.alasan
            FROM detail_slot ds
            INNER JOIN pengajuan p ON p.id = ds.id_pengajuan
            INNER JOIN ruangan r ON r.id = ds.id_ruangan
            LEFT JOIN dosen d ON d.id = ds.id_dosen
            LEFT JOIN rombel rb ON rb.id = ds.id_rombel
            LEFT JOIN jadwal_master jm ON jm.id = ds.id_jadwal_ref
            LEFT JOIN matkul m ON m.id = jm.id_matkul
            WHERE ds.peran_slot = 'NEW_OCCUPY'
              AND ds.tanggal = ?
              AND p.id != ?
              AND (
                p.status = 'APPROVED'
                OR (p.status IN ('WAITING_COUNTERPARTY', 'PENDING_ADMIN') AND p.expires_at > NOW())
              )
            ORDER BY jam_mulai ASC, kode_ruangan ASC";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 'sisssisi', $tanggal, $hari_iso, $tanggal, $tanggal, $tanggal, $kecuali_id, $tanggal, $kecuali_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
        mysqli_free_result($res);
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

// ---------------------------------------------------------------------
// 9. MESIN VALIDASI BENTROK 4 DIMENSI
// ---------------------------------------------------------------------
function validasi_bentrok(mysqli $conn, array $opsi): array
{
    $konflik = [];
    $new_slots = $opsi['new_slots'] ?? [];
    $old_slots = $opsi['old_slots'] ?? [];
    $exclude_id = (int)($opsi['exclude_pengajuan_id'] ?? 0);
    $prioritas = (int)($opsi['prioritas'] ?? 3);
    $allow_past = !empty($opsi['allow_past']);
    $default_fasilitas = $opsi['fasilitas_wajib'] ?? '';
    $default_peserta = (int)($opsi['jumlah_peserta'] ?? 0);

    $srv = waktu_server($conn);
    $today = $srv['date'];
    $now_menit = menit_dari_jam($srv['time']);

    // Muat peta ruangan sekali saja
    $room_rows = db_fetch_all($conn, "SELECT id, kode, nama, kapasitas, fasilitas, status_aktif, catatan_maintenance FROM ruangan");
    $room_map = [];
    foreach ($room_rows as $rr) {
        $room_map[(int)$rr['id']] = $rr;
    }

    // Build set self-exclusion dari OLD_RELEASE milik transaksi ini sendiri
    $self_exclude_jref = [];
    foreach ($old_slots as $os) {
        $jref = (int)($os['id_jadwal_ref'] ?? 0);
        $tgl_os = (string)($os['tanggal'] ?? '');
        if ($jref > 0 && $tgl_os !== '') {
            $self_exclude_jref[$jref . '|' . $tgl_os] = true;
        }

        // Validasi keaktifan slot asal OLD_RELEASE & cek belum dikunci pengajuan aktif lain
        if ($jref > 0 && valid_format_tanggal($tgl_os)) {
            $hari_os = (int)date('N', strtotime($tgl_os . ' 00:00:00'));
            $jm = db_fetch_one(
                $conn,
                "SELECT id, hari, berlaku_mulai, berlaku_selesai, aktif FROM jadwal_master WHERE id = ?",
                'i',
                [$jref]
            );
            if (!$jm || (int)$jm['aktif'] !== 1 || (int)$jm['hari'] !== $hari_os || $tgl_os < $jm['berlaku_mulai'] || $tgl_os > $jm['berlaku_selesai']) {
                $konflik[] = [
                    'kode'    => 'SOURCE_INACTIVE',
                    'dimensi' => 'JADWAL_ASAL',
                    'tanggal' => $tgl_os,
                    'pesan'   => 'Jadwal asal #' . $jref . ' tidak aktif pada tanggal ' . format_tanggal_id($tgl_os) . '.',
                ];
                continue;
            }

            // Sudah pernah dilepas / dipindahkan APPROVED?
            $released = db_fetch_one(
                $conn,
                "SELECT p.kode_tiket
                 FROM detail_slot ds
                 INNER JOIN pengajuan p ON p.id = ds.id_pengajuan
                 WHERE ds.peran_slot = 'OLD_RELEASE'
                   AND ds.id_jadwal_ref = ?
                   AND ds.tanggal = ?
                   AND p.status = 'APPROVED'
                   AND p.tipe_aksi != 'REVERT_SWAP'
                   AND p.id != ?
                 LIMIT 1",
                'isi',
                [$jref, $tgl_os, $exclude_id]
            );
            if ($released) {
                $konflik[] = [
                    'kode'    => 'SOURCE_ALREADY_RELEASED',
                    'dimensi' => 'JADWAL_ASAL',
                    'tanggal' => $tgl_os,
                    'pesan'   => 'Jadwal asal #' . $jref . ' pada ' . $tgl_os . ' sudah diubah oleh tiket ' . $released['kode_tiket'] . '.',
                ];
            }

            // Sedang dikunci soft-lock oleh pengajuan aktif lain?
            $locked = db_fetch_one(
                $conn,
                "SELECT p.kode_tiket, p.status
                 FROM detail_slot ds
                 INNER JOIN pengajuan p ON p.id = ds.id_pengajuan
                 WHERE ds.peran_slot = 'OLD_RELEASE'
                   AND ds.id_jadwal_ref = ?
                   AND ds.tanggal = ?
                   AND p.status IN ('WAITING_COUNTERPARTY', 'PENDING_ADMIN')
                   AND p.expires_at > NOW()
                   AND p.id != ?
                 LIMIT 1",
                'isi',
                [$jref, $tgl_os, $exclude_id]
            );
            if ($locked) {
                $konflik[] = [
                    'kode'    => 'SOURCE_LOCKED',
                    'dimensi' => 'JADWAL_ASAL',
                    'tanggal' => $tgl_os,
                    'pesan'   => 'Jadwal asal #' . $jref . ' pada ' . $tgl_os . ' sedang dikunci oleh pengajuan aktif ' . $locked['kode_tiket'] . '.',
                ];
            }
        }
    }

    // Validasi integritas kalender & waktu pada tiap NEW slot
    $count_new = count($new_slots);
    $cal_cache = [];
    $overlay_cache = [];

    for ($i = 0; $i < $count_new; $i++) {
        $sl = $new_slots[$i];
        $tgl = trim((string)($sl['tanggal'] ?? ''));
        $jm_s = normalisasi_jam((string)($sl['jam_mulai'] ?? ''));
        $js_s = normalisasi_jam((string)($sl['jam_selesai'] ?? ''));

        if (!valid_format_tanggal($tgl)) {
            $konflik[] = [
                'kode'    => 'INVALID_DATE',
                'dimensi' => 'KALENDER',
                'tanggal' => $tgl,
                'pesan'   => 'Format tanggal tidak valid: ' . $tgl,
            ];
            continue;
        }
        if (!valid_format_jam($jm_s) || !valid_format_jam($js_s)) {
            $konflik[] = [
                'kode'    => 'INVALID_TIME',
                'dimensi' => 'WAKTU',
                'tanggal' => $tgl,
                'pesan'   => 'Format jam mulai/selesai tidak valid pada tanggal ' . $tgl . '.',
            ];
            continue;
        }
        $m1 = menit_dari_jam($jm_s);
        $s1 = menit_dari_jam($js_s);
        if ($m1 >= $s1) {
            $konflik[] = [
                'kode'    => 'INVALID_TIME',
                'dimensi' => 'WAKTU',
                'tanggal' => $tgl,
                'pesan'   => 'Jam selesai harus lebih besar dari jam mulai (' . format_jam($jm_s) . '–' . format_jam($js_s) . ').',
            ];
            continue;
        }
        if (!$allow_past && ($tgl < $today || ($tgl === $today && $m1 <= $now_menit))) {
            $konflik[] = [
                'kode'    => 'PAST_DATE',
                'dimensi' => 'KALENDER',
                'tanggal' => $tgl,
                'pesan'   => 'Tanggal/waktu ' . format_tanggal_id($tgl) . ' ' . format_jam($jm_s) . ' sudah terlewat.',
            ];
        }

        if (!isset($cal_cache[$tgl])) {
            $cal_cache[$tgl] = ambil_status_kalender($conn, $tgl);
        }
        if (in_array($cal_cache[$tgl]['jenis'], ['LIBUR', 'UTS', 'UAS'], true)) {
            $konflik[] = [
                'kode'    => 'HOLIDAY_OR_EXAM',
                'dimensi' => 'KALENDER',
                'tanggal' => $tgl,
                'pesan'   => 'Tanggal ' . format_tanggal_id($tgl) . ' adalah ' . $cal_cache[$tgl]['jenis'] . ' (' . $cal_cache[$tgl]['keterangan'] . ').',
            ];
        }

        // Cek internal antar NEW slot (mis. ADD multi-ruang / SWAP)
        for ($j = $i + 1; $j < $count_new; $j++) {
            $sb = $new_slots[$j];
            $tgl_b = trim((string)($sb['tanggal'] ?? ''));
            if ($tgl !== $tgl_b) {
                continue;
            }
            $jmb = normalisasi_jam((string)($sb['jam_mulai'] ?? ''));
            $jsb = normalisasi_jam((string)($sb['jam_selesai'] ?? ''));
            if (!valid_format_jam($jmb) || !valid_format_jam($jsb)) {
                continue;
            }
            $m2 = menit_dari_jam($jmb);
            $s2 = menit_dari_jam($jsb);
            if ($m2 >= $s2) {
                continue;
            }

            // Internal Ruangan (pakai BUFFER_RUANG)
            if ((int)($sl['id_ruangan'] ?? 0) > 0 && (int)$sl['id_ruangan'] === (int)($sb['id_ruangan'] ?? 0)) {
                if ($m1 < ($s2 + BUFFER_RUANG) && $m2 < ($s1 + BUFFER_RUANG)) {
                    $kode_r = $room_map[(int)$sl['id_ruangan']]['kode'] ?? ('#' . (int)$sl['id_ruangan']);
                    $konflik[] = [
                        'kode'    => 'INTERNAL_ROOM_CONFLICT',
                        'dimensi' => 'RUANGAN',
                        'tanggal' => $tgl,
                        'pesan'   => 'Dua slot dalam pengajuan ini bentrok di ruangan yang sama (' . $kode_r . ') termasuk jeda ' . BUFFER_RUANG . ' menit.',
                    ];
                }
            }

            // Pengecualian Split Class: KEDUANYA allow_parallel=1 dan id_jadwal_ref sama persis (>0)
            $is_split_sah = (
                (int)($sl['allow_parallel'] ?? 0) === 1 &&
                (int)($sb['allow_parallel'] ?? 0) === 1 &&
                (int)($sl['id_jadwal_ref'] ?? 0) > 0 &&
                (int)$sl['id_jadwal_ref'] === (int)($sb['id_jadwal_ref'] ?? 0)
            );

            if (!$is_split_sah && ($m1 < $s2 && $m2 < $s1)) {
                if ((int)($sl['id_dosen'] ?? 0) > 0 && (int)$sl['id_dosen'] === (int)($sb['id_dosen'] ?? 0)) {
                    $konflik[] = [
                        'kode'    => 'INTERNAL_DOSEN_CONFLICT',
                        'dimensi' => 'DOSEN',
                        'tanggal' => $tgl,
                        'pesan'   => 'Dosen yang sama terjadwal paralel tanpa status Split Class yang sah pada ' . $tgl . '.',
                    ];
                }
                if ((int)($sl['id_rombel'] ?? 0) > 0 && (int)$sl['id_rombel'] === (int)($sb['id_rombel'] ?? 0)) {
                    $konflik[] = [
                        'kode'    => 'INTERNAL_ROMBEL_CONFLICT',
                        'dimensi' => 'ROMBEL',
                        'tanggal' => $tgl,
                        'pesan'   => 'Rombel yang sama terjadwal paralel tanpa status Split Class yang sah pada ' . $tgl . '.',
                    ];
                }
            }
        }

        // Dimensi 4: Keberadaan ruang, status aktif, kapasitas, & fasilitas wajib
        $id_ruang = (int)($sl['id_ruangan'] ?? 0);
        if (!isset($room_map[$id_ruang])) {
            $konflik[] = [
                'kode'    => 'ROOM_NOT_FOUND',
                'dimensi' => 'RUANGAN',
                'tanggal' => $tgl,
                'pesan'   => 'Ruangan tujuan tidak ditemukan.',
            ];
            continue;
        }
        $room = $room_map[$id_ruang];
        if ((int)$room['status_aktif'] !== 1) {
            $cat = $room['catatan_maintenance'] ? (' — ' . $room['catatan_maintenance']) : '';
            $konflik[] = [
                'kode'    => 'ROOM_MAINTENANCE',
                'dimensi' => 'RUANGAN',
                'tanggal' => $tgl,
                'pesan'   => 'Ruangan ' . $room['kode'] . ' sedang tidak aktif / maintenance' . $cat . '.',
            ];
        }

        $peserta = (int)($sl['jumlah_peserta'] ?? $default_peserta);
        if ($peserta > (int)$room['kapasitas']) {
            $konflik[] = [
                'kode'    => 'CAPACITY_EXCEEDED',
                'dimensi' => 'KAPASITAS_FASILITAS',
                'tanggal' => $tgl,
                'pesan'   => 'Kapasitas ' . $room['kode'] . ' (' . $room['kapasitas'] . ' kursi) tidak cukup untuk ' . $peserta . ' peserta.',
            ];
        }

        $fas_raw = isset($sl['fasilitas_wajib']) ? $sl['fasilitas_wajib'] : $default_fasilitas;
        $fas_list = is_array($fas_raw) ? $fas_raw : parse_csv_list((string)$fas_raw);
        $room_fas_lower = mb_strtolower((string)$room['fasilitas']);
        $kurang = [];
        foreach ($fas_list as $fas) {
            $fas_clean = trim((string)$fas);
            if ($fas_clean === '') {
                continue;
            }
            if (mb_strpos($room_fas_lower, mb_strtolower($fas_clean)) === false) {
                $kurang[] = $fas_clean;
            }
        }
        if (count($kurang) > 0) {
            $konflik[] = [
                'kode'    => 'FACILITY_MISSING',
                'dimensi' => 'KAPASITAS_FASILITAS',
                'tanggal' => $tgl,
                'pesan'   => 'Ruangan ' . $room['kode'] . ' belum memiliki fasilitas wajib: ' . implode(', ', $kurang) . '.',
            ];
        }

        // Ambil overlay aktif pada tanggal tersebut
        if (!isset($overlay_cache[$tgl])) {
            $overlay_cache[$tgl] = ambil_slot_aktif($conn, $tgl, $exclude_id);
        }

        $dosen_new = (int)($sl['id_dosen'] ?? 0);
        $rombel_new = (int)($sl['id_rombel'] ?? 0);
        $jref_new = (int)($sl['id_jadwal_ref'] ?? 0);
        $allow_par_new = (int)($sl['allow_parallel'] ?? 0);

        foreach ($overlay_cache[$tgl] as $act) {
            $act_jref = (int)($act['id_jadwal_ref'] ?? 0);
            // Self-exclusion: abaikan jadwal asal yang sedang dilepas oleh transaksi ini
            if ($act_jref > 0 && isset($self_exclude_jref[$act_jref . '|' . $tgl])) {
                continue;
            }

            $m2 = menit_dari_jam((string)$act['jam_mulai']);
            $s2 = menit_dari_jam((string)$act['jam_selesai']);
            $act_label = $act['kode_matkul'] . ($act['kode_tiket'] ? ' [' . $act['kode_tiket'] . ']' : ' [MASTER]');
            $preemptable = (
                $act['sumber'] === 'APPROVED' &&
                (int)$act['id_pengajuan'] > 0 &&
                $prioritas < (int)$act['prioritas']
            );

            // Dimensi 1: Ruangan (buffer BUFFER_RUANG menit)
            if ((int)$act['id_ruangan'] === $id_ruang) {
                if ($m1 < ($s2 + BUFFER_RUANG) && $m2 < ($s1 + BUFFER_RUANG)) {
                    $item = [
                        'kode'    => 'ROOM_CONFLICT',
                        'dimensi' => 'RUANGAN',
                        'tanggal' => $tgl,
                        'pesan'   => 'Ruangan ' . $room['kode'] . ' bentrok dengan ' . $act_label . ' (' . format_jam($act['jam_mulai']) . '–' . format_jam($act['jam_selesai']) . ', buffer ' . BUFFER_RUANG . ' mnt).',
                    ];
                    if ($preemptable) {
                        $item['preemptable'] = true;
                        $item['conflict_pengajuan_id'] = (int)$act['id_pengajuan'];
                        $item['conflict_kode_tiket'] = $act['kode_tiket'];
                        $item['conflict_prioritas'] = (int)$act['prioritas'];
                    }
                    $konflik[] = $item;
                }
            }

            // Pengecualian Split Class sah untuk dosen & rombel:
            // allow_parallel = 1 dan id_jadwal_ref sama persis (>0)
            $split_match = (
                $allow_par_new === 1 &&
                $jref_new > 0 &&
                $jref_new === $act_jref &&
                ($act['sumber'] === 'MASTER' || (int)$act['allow_parallel'] === 1)
            );

            if (!$split_match && ($m1 < $s2 && $m2 < $s1)) {
                // Dimensi 2: Dosen (buffer 0)
                if ($dosen_new > 0 && (int)($act['id_dosen'] ?? 0) === $dosen_new) {
                    $item = [
                        'kode'    => 'DOSEN_CONFLICT',
                        'dimensi' => 'DOSEN',
                        'tanggal' => $tgl,
                        'pesan'   => 'Dosen ' . $act['nama_dosen'] . ' sudah mengajar ' . $act_label . ' di ' . $act['kode_ruangan'] . ' (' . format_jam($act['jam_mulai']) . '–' . format_jam($act['jam_selesai']) . ').',
                    ];
                    if ($preemptable) {
                        $item['preemptable'] = true;
                        $item['conflict_pengajuan_id'] = (int)$act['id_pengajuan'];
                        $item['conflict_kode_tiket'] = $act['kode_tiket'];
                        $item['conflict_prioritas'] = (int)$act['prioritas'];
                    }
                    $konflik[] = $item;
                }

                // Dimensi 3: Rombel (buffer 0)
                if ($rombel_new > 0 && (int)($act['id_rombel'] ?? 0) === $rombel_new) {
                    $item = [
                        'kode'    => 'ROMBEL_CONFLICT',
                        'dimensi' => 'ROMBEL',
                        'tanggal' => $tgl,
                        'pesan'   => 'Rombel ' . $act['kode_rombel'] . ' sedang mengikuti ' . $act_label . ' di ' . $act['kode_ruangan'] . ' (' . format_jam($act['jam_mulai']) . '–' . format_jam($act['jam_selesai']) . ').',
                    ];
                    if ($preemptable) {
                        $item['preemptable'] = true;
                        $item['conflict_pengajuan_id'] = (int)$act['id_pengajuan'];
                        $item['conflict_kode_tiket'] = $act['kode_tiket'];
                        $item['conflict_prioritas'] = (int)$act['prioritas'];
                    }
                    $konflik[] = $item;
                }
            }
        }
    }

    return $konflik;
}

// Helper kumpulkan peta ID resource dari daftar slot untuk deterministic locking
function kumpulkan_kunci_dari_slots(array $old_slots, array $new_slots, array $pengajuan_ids = []): array
{
    $peta = [
        'pengajuan'     => $pengajuan_ids,
        'ruangan'       => [],
        'dosen'         => [],
        'rombel'        => [],
        'jadwal_master' => [],
    ];
    foreach (array_merge($old_slots, $new_slots) as $sl) {
        if (!empty($sl['id_ruangan'])) {
            $peta['ruangan'][] = (int)$sl['id_ruangan'];
        }
        if (!empty($sl['id_dosen'])) {
            $peta['dosen'][] = (int)$sl['id_dosen'];
        }
        if (!empty($sl['id_rombel'])) {
            $peta['rombel'][] = (int)$sl['id_rombel'];
        }
        if (!empty($sl['id_jadwal_ref'])) {
            $peta['jadwal_master'][] = (int)$sl['id_jadwal_ref'];
        }
    }
    return $peta;
}

// ---------------------------------------------------------------------
// 10. BANGUN PAYLOAD SLOT (Dipakai bersama oleh dry-run & submit!)
// ---------------------------------------------------------------------
function bangun_slots_dari_input(mysqli $conn, array $input): array
{
    $tipe = strtoupper(trim((string)($input['tipe_aksi'] ?? 'BOOK')));
    $cakupan = strtoupper(trim((string)($input['cakupan'] ?? 'SINGLE_DATE')));
    if (!in_array($cakupan, ['SINGLE_DATE', 'EFFECTIVE_FROM'], true)) {
        $cakupan = 'SINGLE_DATE';
    }
    $peserta = max(1, (int)($input['jumlah_peserta'] ?? 0));
    $fasilitas = $input['fasilitas_wajib'] ?? [];
    $fas_csv = is_array($fasilitas) ? implode(', ', array_filter(array_map('trim', $fasilitas))) : trim((string)$fasilitas);

    $old_slots = [];
    $new_slots = [];
    $dilewati = [];
    $tanggal_aktif = [];
    $pihak_terkait_id = null;
    $error_pesan = '';

    if ($tipe === 'BOOK') {
        $tgl = trim((string)($input['tanggal'] ?? ''));
        $id_ruang = (int)($input['id_ruangan'] ?? 0);
        $jm = normalisasi_jam((string)($input['jam_mulai'] ?? ''));
        $js = normalisasi_jam((string)($input['jam_selesai'] ?? ''));
        $id_dosen = !empty($input['id_dosen']) ? (int)$input['id_dosen'] : null;
        $id_rombel = !empty($input['id_rombel']) ? (int)$input['id_rombel'] : null;

        if ($id_ruang <= 0 || !$tgl || !$jm || !$js) {
            return ['error' => 'Lengkapi ruangan, tanggal, dan rentang jam peminjaman.'];
        }
        $tanggal_aktif = [$tgl];
        $new_slots[] = [
            'peran_slot'     => 'NEW_OCCUPY',
            'id_jadwal_ref'  => null,
            'id_ruangan'     => $id_ruang,
            'id_dosen'       => $id_dosen,
            'id_rombel'      => $id_rombel,
            'tanggal'        => $tgl,
            'jam_mulai'      => $jm,
            'jam_selesai'    => $js,
            'allow_parallel' => 0,
            'jumlah_peserta' => $peserta,
        ];
    } elseif ($tipe === 'MOVE') {
        $jref = (int)($input['id_jadwal_ref'] ?? 0);
        $tgl_mulai = trim((string)($input['tanggal'] ?? ''));
        $id_ruang_baru = (int)($input['id_ruangan'] ?? 0);
        $jm_baru = normalisasi_jam((string)($input['jam_mulai'] ?? ''));
        $js_baru = normalisasi_jam((string)($input['jam_selesai'] ?? ''));

        $jm_row = db_fetch_one(
            $conn,
            "SELECT jm.*, rb.jumlah_mahasiswa FROM jadwal_master jm INNER JOIN rombel rb ON rb.id = jm.id_rombel WHERE jm.id = ? AND jm.aktif = 1",
            'i',
            [$jref]
        );
        if (!$jm_row) {
            return ['error' => 'Jadwal kuliah asal tidak ditemukan atau sudah tidak aktif.'];
        }
        if ($id_ruang_baru <= 0 || !valid_format_tanggal($tgl_mulai)) {
            return ['error' => 'Pilih tanggal mulai dan ruangan tujuan pemindahan.'];
        }
        if (empty($input['jumlah_peserta'])) {
            $peserta = (int)$jm_row['jumlah_mahasiswa'];
        }

        if ($cakupan === 'EFFECTIVE_FROM') {
            $eks = ekspansi_tanggal_efektif($conn, $tgl_mulai, $jm_row['berlaku_selesai']);
            $tanggal_aktif = $eks['tanggal_aktif'];
            $dilewati = $eks['dilewati'];
            if (count($tanggal_aktif) === 0) {
                return ['error' => 'Tidak ada tanggal kuliah aktif dalam rentang berlaku jadwal master setelah melewati hari libur/ujian.'];
            }
        } else {
            $tanggal_aktif = [$tgl_mulai];
        }

        foreach ($tanggal_aktif as $tgl_item) {
            $old_slots[] = [
                'peran_slot'     => 'OLD_RELEASE',
                'id_jadwal_ref'  => (int)$jm_row['id'],
                'id_ruangan'     => (int)$jm_row['id_ruangan'],
                'id_dosen'       => (int)$jm_row['id_dosen'],
                'id_rombel'      => (int)$jm_row['id_rombel'],
                'tanggal'        => $tgl_item,
                'jam_mulai'      => $jm_row['jam_mulai'],
                'jam_selesai'    => $jm_row['jam_selesai'],
                'allow_parallel' => 0,
                'jumlah_peserta' => $peserta,
            ];
            $new_slots[] = [
                'peran_slot'     => 'NEW_OCCUPY',
                'id_jadwal_ref'  => (int)$jm_row['id'],
                'id_ruangan'     => $id_ruang_baru,
                'id_dosen'       => (int)$jm_row['id_dosen'],
                'id_rombel'      => (int)$jm_row['id_rombel'],
                'tanggal'        => $tgl_item,
                'jam_mulai'      => $jm_baru,
                'jam_selesai'    => $js_baru,
                'allow_parallel' => 0,
                'jumlah_peserta' => $peserta,
            ];
        }
    } elseif ($tipe === 'ADD') {
        $jref = (int)($input['id_jadwal_ref'] ?? 0);
        $tgl = trim((string)($input['tanggal'] ?? ''));
        $jm = normalisasi_jam((string)($input['jam_mulai'] ?? ''));
        $js = normalisasi_jam((string)($input['jam_selesai'] ?? ''));
        $id_ruang1 = (int)($input['id_ruangan'] ?? 0);
        $is_split = !empty($input['allow_parallel']);
        $id_ruang2 = (int)($input['id_ruangan_2'] ?? 0);

        $jm_row = db_fetch_one(
            $conn,
            "SELECT jm.*, rb.jumlah_mahasiswa FROM jadwal_master jm INNER JOIN rombel rb ON rb.id = jm.id_rombel WHERE jm.id = ? AND jm.aktif = 1",
            'i',
            [$jref]
        );
        if (!$jm_row) {
            return ['error' => 'Pilih mata kuliah / jadwal acuan untuk sesi ekstra atau Split Class.'];
        }
        if ($id_ruang1 <= 0 || !valid_format_tanggal($tgl)) {
            return ['error' => 'Lengkapi tanggal dan ruangan pertama.'];
        }
        $tanggal_aktif = [$tgl];
        $peserta1 = $is_split && $id_ruang2 > 0 ? (int)ceil($peserta / 2) : $peserta;
        $peserta2 = $is_split && $id_ruang2 > 0 ? max(1, $peserta - $peserta1) : 0;

        $new_slots[] = [
            'peran_slot'     => 'NEW_OCCUPY',
            'id_jadwal_ref'  => (int)$jm_row['id'],
            'id_ruangan'     => $id_ruang1,
            'id_dosen'       => (int)$jm_row['id_dosen'],
            'id_rombel'      => (int)$jm_row['id_rombel'],
            'tanggal'        => $tgl,
            'jam_mulai'      => $jm,
            'jam_selesai'    => $js,
            'allow_parallel' => $is_split ? 1 : 0,
            'jumlah_peserta' => $peserta1,
        ];

        if ($is_split && $id_ruang2 > 0) {
            $new_slots[] = [
                'peran_slot'     => 'NEW_OCCUPY',
                'id_jadwal_ref'  => (int)$jm_row['id'],
                'id_ruangan'     => $id_ruang2,
                'id_dosen'       => (int)$jm_row['id_dosen'],
                'id_rombel'      => (int)$jm_row['id_rombel'],
                'tanggal'        => $tgl,
                'jam_mulai'      => $jm,
                'jam_selesai'    => $js,
                'allow_parallel' => 1,
                'jumlah_peserta' => $peserta2,
            ];
        }
    } elseif ($tipe === 'SWAP') {
        $jref_a = (int)($input['id_jadwal_a'] ?? 0);
        $jref_b = (int)($input['id_jadwal_b'] ?? 0);
        $tgl_a = trim((string)($input['tanggal_a'] ?? ($input['tanggal'] ?? '')));
        $tgl_b = trim((string)($input['tanggal_b'] ?? $tgl_a));
        $tukar_waktu = !empty($input['tukar_waktu']);

        if ($jref_a <= 0 || $jref_b <= 0 || $jref_a === $jref_b) {
            return ['error' => 'Pilih dua jadwal kuliah yang berbeda untuk ditukar.'];
        }
        $row_a = db_fetch_one(
            $conn,
            "SELECT jm.*, rb.jumlah_mahasiswa, u.id AS user_dosen_id
             FROM jadwal_master jm
             INNER JOIN rombel rb ON rb.id = jm.id_rombel
             LEFT JOIN users u ON u.id_dosen = jm.id_dosen AND u.aktif = 1
             WHERE jm.id = ? AND jm.aktif = 1",
            'i',
            [$jref_a]
        );
        $row_b = db_fetch_one(
            $conn,
            "SELECT jm.*, rb.jumlah_mahasiswa, u.id AS user_dosen_id
             FROM jadwal_master jm
             INNER JOIN rombel rb ON rb.id = jm.id_rombel
             LEFT JOIN users u ON u.id_dosen = jm.id_dosen AND u.aktif = 1
             WHERE jm.id = ? AND jm.aktif = 1",
            'i',
            [$jref_b]
        );
        if (!$row_a || !$row_b) {
            return ['error' => 'Salah satu jadwal untuk Swap tidak ditemukan atau tidak aktif.'];
        }
        if (!valid_format_tanggal($tgl_a) || !valid_format_tanggal($tgl_b)) {
            return ['error' => 'Lengkapi tanggal valid untuk kedua jadwal yang akan ditukar.'];
        }
        $pihak_terkait_id = !empty($row_b['user_dosen_id']) ? (int)$row_b['user_dosen_id'] : null;
        $tanggal_aktif = array_values(array_unique([$tgl_a, $tgl_b]));
        $peserta_a = (int)$row_a['jumlah_mahasiswa'];
        $peserta_b = (int)$row_b['jumlah_mahasiswa'];
        $peserta = max($peserta_a, $peserta_b);

        $old_slots[] = [
            'peran_slot'     => 'OLD_RELEASE',
            'id_jadwal_ref'  => (int)$row_a['id'],
            'id_ruangan'     => (int)$row_a['id_ruangan'],
            'id_dosen'       => (int)$row_a['id_dosen'],
            'id_rombel'      => (int)$row_a['id_rombel'],
            'tanggal'        => $tgl_a,
            'jam_mulai'      => $row_a['jam_mulai'],
            'jam_selesai'    => $row_a['jam_selesai'],
            'allow_parallel' => 0,
            'jumlah_peserta' => $peserta_a,
        ];
        $old_slots[] = [
            'peran_slot'     => 'OLD_RELEASE',
            'id_jadwal_ref'  => (int)$row_b['id'],
            'id_ruangan'     => (int)$row_b['id_ruangan'],
            'id_dosen'       => (int)$row_b['id_dosen'],
            'id_rombel'      => (int)$row_b['id_rombel'],
            'tanggal'        => $tgl_b,
            'jam_mulai'      => $row_b['jam_mulai'],
            'jam_selesai'    => $row_b['jam_selesai'],
            'allow_parallel' => 0,
            'jumlah_peserta' => $peserta_b,
        ];

        // Tukar ruang saja ATAU tukar ruang + waktu/tanggal
        $new_slots[] = [
            'peran_slot'     => 'NEW_OCCUPY',
            'id_jadwal_ref'  => (int)$row_a['id'],
            'id_ruangan'     => (int)$row_b['id_ruangan'],
            'id_dosen'       => (int)$row_a['id_dosen'],
            'id_rombel'      => (int)$row_a['id_rombel'],
            'tanggal'        => $tukar_waktu ? $tgl_b : $tgl_a,
            'jam_mulai'      => $tukar_waktu ? $row_b['jam_mulai'] : $row_a['jam_mulai'],
            'jam_selesai'    => $tukar_waktu ? $row_b['jam_selesai'] : $row_a['jam_selesai'],
            'allow_parallel' => 0,
            'jumlah_peserta' => $peserta_a,
        ];
        $new_slots[] = [
            'peran_slot'     => 'NEW_OCCUPY',
            'id_jadwal_ref'  => (int)$row_b['id'],
            'id_ruangan'     => (int)$row_a['id_ruangan'],
            'id_dosen'       => (int)$row_b['id_dosen'],
            'id_rombel'      => (int)$row_b['id_rombel'],
            'tanggal'        => $tukar_waktu ? $tgl_a : $tgl_b,
            'jam_mulai'      => $tukar_waktu ? $row_a['jam_mulai'] : $row_b['jam_mulai'],
            'jam_selesai'    => $tukar_waktu ? $row_a['jam_selesai'] : $row_b['jam_selesai'],
            'allow_parallel' => 0,
            'jumlah_peserta' => $peserta_b,
        ];
    } else {
        $error_pesan = 'Tipe aksi pengajuan tidak dikenali.';
    }

    if ($error_pesan !== '') {
        return ['error' => $error_pesan];
    }

    return [
        'error'            => '',
        'tipe_aksi'        => $tipe,
        'cakupan'          => $cakupan,
        'old_slots'        => $old_slots,
        'new_slots'        => $new_slots,
        'tanggal_aktif'    => $tanggal_aktif,
        'dilewati'         => $dilewati,
        'fasilitas_wajib'  => $fas_csv,
        'jumlah_peserta'   => $peserta,
        'pihak_terkait_id' => $pihak_terkait_id,
    ];
}

// ---------------------------------------------------------------------
// 11. OPERASI SIKLUS HIDUP TRANSAKSIONAL (ATOMIC)
// ---------------------------------------------------------------------
function simpan_pengajuan(mysqli $conn, array $user, array $input): array
{
    $built = bangun_slots_dari_input($conn, $input);
    if ($built['error'] !== '') {
        return ['ok' => false, 'pesan' => $built['error'], 'konflik' => []];
    }

    $alasan = trim((string)($input['alasan'] ?? ''));
    if (mb_strlen($alasan) < 5) {
        return ['ok' => false, 'pesan' => 'Tuliskan alasan pengajuan minimal 5 karakter.', 'konflik' => []];
    }

    $opsi_prio = opsi_prioritas_role($user['role']);
    $prio = (int)($input['prioritas'] ?? ($user['role'] === 'MAHASISWA' ? 5 : 3));
    if (!in_array($prio, $opsi_prio, true)) {
        $prio = $opsi_prio[0];
    }

    $tipe = $built['tipe_aksi'];
    $cakupan = $tipe === 'MOVE' ? $built['cakupan'] : 'SINGLE_DATE';
    $old_slots = $built['old_slots'];
    $new_slots = $built['new_slots'];
    $pihak_id = $built['pihak_terkait_id'];

    // SWAP 2 pihak masuk ke WAITING_COUNTERPARTY (TTL 12 jam)
    $is_wait_cp = ($tipe === 'SWAP' && $pihak_id !== null && $pihak_id !== (int)$user['id']);
    $status_awal = $is_wait_cp ? 'WAITING_COUNTERPARTY' : 'PENDING_ADMIN';
    $ttl_jam = $is_wait_cp ? TTL_SWAP_JAM : TTL_ADMIN_JAM;

    $boleh_preempt_queue = ($user['role'] === 'ADMIN' || $user['role'] === 'KAPRODI');

    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $built, $alasan, $prio, $tipe, $cakupan, $old_slots, $new_slots, $pihak_id, $status_awal, $ttl_jam, $boleh_preempt_queue) {
        $peta_kunci = kumpulkan_kunci_dari_slots($old_slots, $new_slots);
        kunci_sumber_daya($tx, $peta_kunci);

        $konflik = validasi_bentrok($tx, [
            'tipe_aksi'       => $tipe,
            'old_slots'       => $old_slots,
            'new_slots'       => $new_slots,
            'prioritas'       => $prio,
            'fasilitas_wajib' => $built['fasilitas_wajib'],
            'jumlah_peserta'  => $built['jumlah_peserta'],
        ]);

        // Izinkan Admin/Kaprodi memasukkan tiket ke antrean jika seluruh bentrok berstatus preemptable
        $semua_preemptable = count($konflik) > 0;
        foreach ($konflik as $kf) {
            if (empty($kf['preemptable'])) {
                $semua_preemptable = false;
                break;
            }
        }

        if (count($konflik) > 0 && !($boleh_preempt_queue && $semua_preemptable)) {
            return ['ok' => false, 'pesan' => 'Pengajuan belum dapat disimpan karena terdeteksi bentrok.', 'konflik' => $konflik];
        }

        $kode = generate_kode_tiket($tx);
        $pemohon_id = (int)$user['id'];
        $fas_csv = $built['fasilitas_wajib'];
        $jml_peserta = (int)$built['jumlah_peserta'];
        $catatan_awal = ($tipe === 'MOVE' && $cakupan === 'EFFECTIVE_FROM' && WAJIB_KAPRODI_PERMANEN)
            ? 'Memerlukan tinjauan Kaprodi untuk perubahan permanen.'
            : null;

        $stmt = mysqli_prepare(
            $tx,
            "INSERT INTO pengajuan
             (kode_tiket, tipe_aksi, cakupan, pemohon_id, pihak_terkait_id, parent_pengajuan_id, status, prioritas, expires_at, jumlah_peserta, fasilitas_wajib, alasan, catatan_admin, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NULL, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR), ?, ?, ?, ?, NOW(), NOW())"
        );
        mysqli_stmt_bind_param(
            $stmt,
            'sssiisiiisss',
            $kode,
            $tipe,
            $cakupan,
            $pemohon_id,
            $pihak_id,
            $status_awal,
            $prio,
            $ttl_jam,
            $jml_peserta,
            $fas_csv,
            $alasan,
            $catatan_awal
        );
        mysqli_stmt_execute($stmt);
        $id_pg = (int)mysqli_insert_id($tx);
        mysqli_stmt_close($stmt);

        $stmt_ds = mysqli_prepare(
            $tx,
            "INSERT INTO detail_slot
             (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach (array_merge($old_slots, $new_slots) as $sl) {
            $peran = $sl['peran_slot'];
            $jref_v = $sl['id_jadwal_ref'] !== null ? (int)$sl['id_jadwal_ref'] : null;
            $ruang_v = (int)$sl['id_ruangan'];
            $dosen_v = $sl['id_dosen'] !== null ? (int)$sl['id_dosen'] : null;
            $rombel_v = $sl['id_rombel'] !== null ? (int)$sl['id_rombel'] : null;
            $tgl_v = $sl['tanggal'];
            $jm_v = $sl['jam_mulai'];
            $js_v = $sl['jam_selesai'];
            $par_v = (int)$sl['allow_parallel'];
            $pes_v = (int)$sl['jumlah_peserta'];
            mysqli_stmt_bind_param($stmt_ds, 'isiiiisssii', $id_pg, $peran, $jref_v, $ruang_v, $dosen_v, $rombel_v, $tgl_v, $jm_v, $js_v, $par_v, $pes_v);
            mysqli_stmt_execute($stmt_ds);
        }
        mysqli_stmt_close($stmt_ds);

        catat_audit(
            $tx,
            $id_pg,
            $pemohon_id,
            'CREATE_' . $tipe,
            'Pengajuan ' . $kode . ' (' . $tipe . ', ' . $cakupan . ') dibuat oleh ' . $user['nama'] . '.',
            null,
            ambil_snapshot_pengajuan($tx, $id_pg)
        );

        if ($status_awal === 'WAITING_COUNTERPARTY' && $pihak_id) {
            kirim_notifikasi($tx, $pihak_id, $id_pg, 'Permintaan Tukar Jadwal: ' . $kode, $user['nama'] . ' meminta konfirmasi tukar jadwal (batas ' . TTL_SWAP_JAM . ' jam).');
        } else {
            kirim_notifikasi_ke_admin($tx, $id_pg, 'Antrean Baru: ' . $kode, $user['nama'] . ' mengajukan ' . label_tipe_aksi($tipe) . ' (' . $kode . ').');
        }

        $info_skip = count($built['dilewati']) > 0 ? (' Melewati ' . count($built['dilewati']) . ' tanggal libur/ujian.') : '';
        return [
            'ok'           => true,
            'id_pengajuan' => $id_pg,
            'kode_tiket'   => $kode,
            'status'       => $status_awal,
            'pesan'        => 'Pengajuan ' . $kode . ' berhasil dikirim (' . label_status($status_awal) . ').' . $info_skip,
            'konflik'      => $konflik,
        ];
    });
}

function ambil_slot_pengajuan(mysqli $conn, int $id_pengajuan): array
{
    $rows = db_fetch_all(
        $conn,
        "SELECT ds.*, r.kode AS kode_ruangan, r.nama AS nama_ruangan,
                d.nama AS nama_dosen, rb.kode AS kode_rombel, rb.nama AS nama_rombel,
                m.kode AS kode_matkul, m.nama AS nama_matkul
         FROM detail_slot ds
         INNER JOIN ruangan r ON r.id = ds.id_ruangan
         LEFT JOIN dosen d ON d.id = ds.id_dosen
         LEFT JOIN rombel rb ON rb.id = ds.id_rombel
         LEFT JOIN jadwal_master jm ON jm.id = ds.id_jadwal_ref
         LEFT JOIN matkul m ON m.id = jm.id_matkul
         WHERE ds.id_pengajuan = ?
         ORDER BY ds.peran_slot DESC, ds.tanggal ASC, ds.jam_mulai ASC",
        'i',
        [$id_pengajuan]
    );
    $old = [];
    $new = [];
    foreach ($rows as $row) {
        if ($row['peran_slot'] === 'OLD_RELEASE') {
            $old[] = $row;
        } else {
            $new[] = $row;
        }
    }
    return ['old' => $old, 'new' => $new, 'all' => $rows];
}

function konfirmasi_swap(mysqli $conn, array $user, int $id_pengajuan, string $keputusan, string $catatan = ''): array
{
    $keputusan = strtoupper($keputusan);
    if (!in_array($keputusan, ['SETUJU', 'TOLAK'], true)) {
        return ['ok' => false, 'pesan' => 'Keputusan konfirmasi tidak valid.'];
    }

    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $id_pengajuan, $keputusan, $catatan) {
        // Kunci baris pengajuan terlebih dahulu
        kunci_sumber_daya($tx, ['pengajuan' => [$id_pengajuan]]);

        $pg = db_fetch_one(
            $tx,
            "SELECT *, (expires_at IS NOT NULL AND expires_at > NOW()) AS masih_aktif
             FROM pengajuan WHERE id = ?",
            'i',
            [$id_pengajuan]
        );
        if (!$pg || $pg['tipe_aksi'] !== 'SWAP') {
            return ['ok' => false, 'pesan' => 'Tiket tukar jadwal tidak ditemukan.'];
        }
        if ((int)$pg['pihak_terkait_id'] !== (int)$user['id'] && $user['role'] !== 'ADMIN') {
            return ['ok' => false, 'pesan' => 'Anda tidak berwenang mengonfirmasi permintaan ini.'];
        }
        if ($pg['status'] !== 'WAITING_COUNTERPARTY') {
            return ['ok' => false, 'pesan' => 'Status tiket sudah berubah menjadi ' . label_status($pg['status']) . '.'];
        }
        if ((int)$pg['masih_aktif'] !== 1) {
            return ['ok' => false, 'pesan' => 'Batas waktu konfirmasi tukar jadwal telah kedaluwarsa.'];
        }

        $sebelum = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $slots = ambil_slot_pengajuan($tx, $id_pengajuan);

        if ($keputusan === 'TOLAK') {
            $ket = $catatan !== '' ? $catatan : 'Ditolak oleh pihak terkait.';
            $stmt = mysqli_prepare(
                $tx,
                "UPDATE pengajuan
                 SET status = 'REJECTED', catatan_admin = ?, expires_at = NULL, updated_at = NOW()
                 WHERE id = ? AND status = 'WAITING_COUNTERPARTY' AND expires_at > NOW()"
            );
            mysqli_stmt_bind_param($stmt, 'si', $ket, $id_pengajuan);
            mysqli_stmt_execute($stmt);
            $aff = mysqli_stmt_affected_rows($stmt);
            mysqli_stmt_close($stmt);
            if ($aff !== 1) {
                return ['ok' => false, 'pesan' => 'Gagal menolak: status tiket berubah atau sudah kedaluwarsa.'];
            }
            catat_audit($tx, $id_pengajuan, (int)$user['id'], 'SWAP_COUNTERPARTY_REJECT', $user['nama'] . ' menolak Swap ' . $pg['kode_tiket'] . '.', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
            kirim_notifikasi($tx, (int)$pg['pemohon_id'], $id_pengajuan, 'Swap Ditolak: ' . $pg['kode_tiket'], $user['nama'] . ' menolak permintaan tukar jadwal. ' . $ket);
            return ['ok' => true, 'pesan' => 'Permintaan tukar jadwal ' . $pg['kode_tiket'] . ' berhasil ditolak.'];
        }

        // Kunci seluruh sumber daya dalam urutan deterministik
        $peta = kumpulkan_kunci_dari_slots($slots['old'], $slots['new'], [$id_pengajuan]);
        kunci_sumber_daya($tx, $peta);

        $konflik = validasi_bentrok($tx, [
            'tipe_aksi'            => 'SWAP',
            'old_slots'            => $slots['old'],
            'new_slots'            => $slots['new'],
            'exclude_pengajuan_id' => $id_pengajuan,
            'prioritas'            => (int)$pg['prioritas'],
            'fasilitas_wajib'      => $pg['fasilitas_wajib'],
            'jumlah_peserta'       => (int)$pg['jumlah_peserta'],
        ]);
        if (count($konflik) > 0) {
            return ['ok' => false, 'pesan' => 'Konfirmasi gagal karena terdeteksi bentrok baru: ' . $konflik[0]['pesan']];
        }

        $ttl = TTL_ADMIN_JAM;
        $stmt = mysqli_prepare(
            $tx,
            "UPDATE pengajuan
             SET status = 'PENDING_ADMIN', expires_at = DATE_ADD(NOW(), INTERVAL ? HOUR), updated_at = NOW()
             WHERE id = ? AND status = 'WAITING_COUNTERPARTY' AND expires_at > NOW()"
        );
        mysqli_stmt_bind_param($stmt, 'ii', $ttl, $id_pengajuan);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($aff !== 1) {
            return ['ok' => false, 'pesan' => 'Gagal mengonfirmasi: status tiket berubah atau sudah kedaluwarsa.'];
        }

        catat_audit($tx, $id_pengajuan, (int)$user['id'], 'SWAP_COUNTERPARTY_ACCEPT', $user['nama'] . ' menyetujui Swap ' . $pg['kode_tiket'] . ' (lanjut ke antrean Admin).', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        kirim_notifikasi($tx, (int)$pg['pemohon_id'], $id_pengajuan, 'Swap Disetujui Rekan: ' . $pg['kode_tiket'], $user['nama'] . ' telah menyetujui. Menunggu persetujuan akhir Admin.');
        kirim_notifikasi_ke_admin($tx, $id_pengajuan, 'Antrean Swap Siap: ' . $pg['kode_tiket'], 'Kedua pihak menyetujui Swap ' . $pg['kode_tiket'] . '. Silakan tinjau.');
        return ['ok' => true, 'pesan' => 'Konfirmasi berhasil. Tiket ' . $pg['kode_tiket'] . ' kini diteruskan ke Admin Akademik.'];
    });
}

function approve_pengajuan_admin(mysqli $conn, array $admin, int $id_pengajuan, string $catatan = ''): array
{
    if ($admin['role'] !== 'ADMIN') {
        return ['ok' => false, 'pesan' => 'Hanya Admin yang dapat menyetujui pengajuan.'];
    }

    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($admin, $id_pengajuan, $catatan) {
        kunci_sumber_daya($tx, ['pengajuan' => [$id_pengajuan]]);
        $pg = db_fetch_one(
            $tx,
            "SELECT *, (expires_at IS NULL OR expires_at > NOW()) AS masih_aktif FROM pengajuan WHERE id = ?",
            'i',
            [$id_pengajuan]
        );
        if (!$pg) {
            return ['ok' => false, 'pesan' => 'Tiket tidak ditemukan.'];
        }
        if ($pg['status'] !== 'PENDING_ADMIN') {
            return ['ok' => false, 'pesan' => 'Tiket sudah tidak berada di antrean Admin (status: ' . label_status($pg['status']) . ').'];
        }
        if ((int)$pg['masih_aktif'] !== 1) {
            return ['ok' => false, 'pesan' => 'Tiket sudah melewati batas waktu soft lock.'];
        }

        $slots = ambil_slot_pengajuan($tx, $id_pengajuan);
        $peta = kumpulkan_kunci_dari_slots($slots['old'], $slots['new'], [$id_pengajuan]);
        kunci_sumber_daya($tx, $peta);

        $konflik = validasi_bentrok($tx, [
            'tipe_aksi'            => $pg['tipe_aksi'],
            'old_slots'            => $slots['old'],
            'new_slots'            => $slots['new'],
            'exclude_pengajuan_id' => $id_pengajuan,
            'prioritas'            => (int)$pg['prioritas'],
            'fasilitas_wajib'      => $pg['fasilitas_wajib'],
            'jumlah_peserta'       => (int)$pg['jumlah_peserta'],
        ]);
        if (count($konflik) > 0) {
            return ['ok' => false, 'pesan' => 'Persetujuan dibatalkan karena masih ada bentrok.', 'konflik' => $konflik];
        }

        $sebelum = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $adm_id = (int)$admin['id'];
        $cat = $catatan !== '' ? $catatan : 'Disetujui oleh Admin Akademik.';
        $stmt = mysqli_prepare(
            $tx,
            "UPDATE pengajuan
             SET status = 'APPROVED', approved_by = ?, catatan_admin = ?, expires_at = NULL, updated_at = NOW()
             WHERE id = ? AND status = 'PENDING_ADMIN' AND (expires_at IS NULL OR expires_at > NOW())"
        );
        mysqli_stmt_bind_param($stmt, 'isi', $adm_id, $cat, $id_pengajuan);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($aff !== 1) {
            return ['ok' => false, 'pesan' => 'Gagal menyetujui secara atomik: tiket berubah atau kedaluwarsa.'];
        }

        catat_audit($tx, $id_pengajuan, $adm_id, 'APPROVE_' . $pg['tipe_aksi'], 'Admin menyetujui tiket ' . $pg['kode_tiket'] . '.', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        kirim_notifikasi($tx, (int)$pg['pemohon_id'], $id_pengajuan, 'Pengajuan Disetujui: ' . $pg['kode_tiket'], 'Tiket ' . $pg['kode_tiket'] . ' telah disetujui Admin. ' . $cat);
        if (!empty($pg['pihak_terkait_id'])) {
            kirim_notifikasi($tx, (int)$pg['pihak_terkait_id'], $id_pengajuan, 'Swap Resmi Disetujui: ' . $pg['kode_tiket'], 'Tukar jadwal ' . $pg['kode_tiket'] . ' telah disetujui Admin dan aktif.');
        }
        return ['ok' => true, 'pesan' => 'Tiket ' . $pg['kode_tiket'] . ' berhasil disetujui secara atomik.'];
    });
}

function force_preempt_admin(mysqli $conn, array $admin, int $id_pengajuan, array $victim_ids, string $catatan = ''): array
{
    if ($admin['role'] !== 'ADMIN') {
        return ['ok' => false, 'pesan' => 'Fitur Force Preempt khusus untuk Admin.'];
    }
    $clean_victims = [];
    foreach ($victim_ids as $vid) {
        $v = (int)$vid;
        if ($v > 0 && $v !== $id_pengajuan) {
            $clean_victims[$v] = $v;
        }
    }
    ksort($clean_victims, SORT_NUMERIC);
    $victims = array_values($clean_victims);
    if (count($victims) === 0) {
        return ['ok' => false, 'pesan' => 'Pilih minimal satu tiket prioritas lebih rendah untuk digeser (Preempt).'];
    }

    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($admin, $id_pengajuan, $victims, $catatan) {
        $semua_pg = array_merge([$id_pengajuan], $victims);
        kunci_sumber_daya($tx, ['pengajuan' => $semua_pg]);

        $main = db_fetch_one(
            $tx,
            "SELECT *, (expires_at IS NULL OR expires_at > NOW()) AS masih_aktif FROM pengajuan WHERE id = ?",
            'i',
            [$id_pengajuan]
        );
        if (!$main || $main['status'] !== 'PENDING_ADMIN' || (int)$main['masih_aktif'] !== 1) {
            return ['ok' => false, 'pesan' => 'Tiket utama tidak valid, bukan PENDING_ADMIN, atau sudah kedaluwarsa.'];
        }

        $main_slots = ambil_slot_pengajuan($tx, $id_pengajuan);
        $kunci_slots_old = $main_slots['old'];
        $kunci_slots_new = $main_slots['new'];
        $victim_rows = [];

        foreach ($victims as $vid) {
            $vr = db_fetch_one($tx, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$vid]);
            if (!$vr || $vr['status'] !== 'APPROVED') {
                return ['ok' => false, 'pesan' => 'Salah satu tiket yang dipilih bukan berstatus APPROVED.'];
            }
            if ((int)$vr['prioritas'] <= (int)$main['prioritas']) {
                return ['ok' => false, 'pesan' => 'Tiket ' . $vr['kode_tiket'] . ' memiliki prioritas setara atau lebih tinggi (tidak boleh di-preempt).'];
            }
            $vs = ambil_slot_pengajuan($tx, $vid);
            $kunci_slots_old = array_merge($kunci_slots_old, $vs['old']);
            $kunci_slots_new = array_merge($kunci_slots_new, $vs['new']);
            $victim_rows[] = $vr;
        }

        $peta = kumpulkan_kunci_dari_slots($kunci_slots_old, $kunci_slots_new, $semua_pg);
        kunci_sumber_daya($tx, $peta);

        $adm_id = (int)$admin['id'];
        $alasan_preempt = $catatan !== '' ? $catatan : ('Digeser oleh prioritas lebih tinggi (' . $main['kode_tiket'] . ').');

        foreach ($victim_rows as $vr) {
            $vid = (int)$vr['id'];
            $snap_v_before = ambil_snapshot_pengajuan($tx, $vid);
            $stmt_v = mysqli_prepare(
                $tx,
                "UPDATE pengajuan SET status = 'PREEMPTED', catatan_admin = ?, updated_at = NOW() WHERE id = ? AND status = 'APPROVED'"
            );
            mysqli_stmt_bind_param($stmt_v, 'si', $alasan_preempt, $vid);
            mysqli_stmt_execute($stmt_v);
            $aff_v = mysqli_stmt_affected_rows($stmt_v);
            mysqli_stmt_close($stmt_v);
            if ($aff_v !== 1) {
                throw new RuntimeException('Gagal menggeser tiket ' . $vr['kode_tiket'] . '.');
            }
            catat_audit($tx, $vid, $adm_id, 'FORCE_PREEMPT_VICTIM', 'Tiket ' . $vr['kode_tiket'] . ' diubah menjadi PREEMPTED oleh ' . $main['kode_tiket'] . '.', $snap_v_before, ambil_snapshot_pengajuan($tx, $vid));
            kirim_notifikasi($tx, (int)$vr['pemohon_id'], $vid, 'Jadwal Digeser (Preempted): ' . $vr['kode_tiket'], 'Tiket ' . $vr['kode_tiket'] . ' digeser oleh kegiatan prioritas lebih tinggi (' . $main['kode_tiket'] . '). Alasan: ' . $alasan_preempt);
            if (!empty($vr['pihak_terkait_id'])) {
                kirim_notifikasi($tx, (int)$vr['pihak_terkait_id'], $vid, 'Swap Digeser: ' . $vr['kode_tiket'], 'Tiket ' . $vr['kode_tiket'] . ' digeser oleh ' . $main['kode_tiket'] . '.');
            }
        }

        // Validasi ulang tiket utama sesudah victim berstatus PREEMPTED
        $konflik_sisa = validasi_bentrok($tx, [
            'tipe_aksi'            => $main['tipe_aksi'],
            'old_slots'            => $main_slots['old'],
            'new_slots'            => $main_slots['new'],
            'exclude_pengajuan_id' => $id_pengajuan,
            'prioritas'            => (int)$main['prioritas'],
            'fasilitas_wajib'      => $main['fasilitas_wajib'],
            'jumlah_peserta'       => (int)$main['jumlah_peserta'],
        ]);
        if (count($konflik_sisa) > 0) {
            throw new RuntimeException('Masih terdapat bentrok lain setelah Preempt: ' . $konflik_sisa[0]['pesan']);
        }

        $snap_m_before = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $cat_main = 'Disetujui melalui Force Preempt. ' . $alasan_preempt;
        $stmt_m = mysqli_prepare(
            $tx,
            "UPDATE pengajuan
             SET status = 'APPROVED', approved_by = ?, catatan_admin = ?, expires_at = NULL, updated_at = NOW()
             WHERE id = ? AND status = 'PENDING_ADMIN' AND (expires_at IS NULL OR expires_at > NOW())"
        );
        mysqli_stmt_bind_param($stmt_m, 'isi', $adm_id, $cat_main, $id_pengajuan);
        mysqli_stmt_execute($stmt_m);
        $aff_m = mysqli_stmt_affected_rows($stmt_m);
        mysqli_stmt_close($stmt_m);
        if ($aff_m !== 1) {
            throw new RuntimeException('Gagal menyetujui tiket utama secara atomik.');
        }

        catat_audit($tx, $id_pengajuan, $adm_id, 'FORCE_PREEMPT_APPROVE', 'Tiket ' . $main['kode_tiket'] . ' disetujui dengan menggeser ' . count($victim_rows) . ' tiket prioritas rendah.', $snap_m_before, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        kirim_notifikasi($tx, (int)$main['pemohon_id'], $id_pengajuan, 'Disetujui (Force Preempt): ' . $main['kode_tiket'], 'Pengajuan ' . $main['kode_tiket'] . ' telah disetujui melalui Force Preempt.');

        return ['ok' => true, 'pesan' => 'Force Preempt berhasil: ' . count($victim_rows) . ' tiket digeser & ' . $main['kode_tiket'] . ' resmi disetujui.'];
    });
}

function reject_pengajuan_admin(mysqli $conn, array $admin, int $id_pengajuan, string $catatan = ''): array
{
    if ($admin['role'] !== 'ADMIN') {
        return ['ok' => false, 'pesan' => 'Hanya Admin yang dapat menolak pengajuan.'];
    }
    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($admin, $id_pengajuan, $catatan) {
        kunci_sumber_daya($tx, ['pengajuan' => [$id_pengajuan]]);
        $pg = db_fetch_one($tx, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$id_pengajuan]);
        if (!$pg || $pg['status'] !== 'PENDING_ADMIN') {
            return ['ok' => false, 'pesan' => 'Tiket tidak berada dalam status PENDING_ADMIN.'];
        }
        $sebelum = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $cat = $catatan !== '' ? $catatan : 'Ditolak oleh Admin Akademik.';
        $stmt = mysqli_prepare(
            $tx,
            "UPDATE pengajuan SET status = 'REJECTED', catatan_admin = ?, expires_at = NULL, updated_at = NOW() WHERE id = ? AND status = 'PENDING_ADMIN'"
        );
        mysqli_stmt_bind_param($stmt, 'si', $cat, $id_pengajuan);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($aff !== 1) {
            return ['ok' => false, 'pesan' => 'Gagal menolak tiket.'];
        }
        catat_audit($tx, $id_pengajuan, (int)$admin['id'], 'REJECT_' . $pg['tipe_aksi'], 'Admin menolak tiket ' . $pg['kode_tiket'] . '.', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        kirim_notifikasi($tx, (int)$pg['pemohon_id'], $id_pengajuan, 'Pengajuan Ditolak: ' . $pg['kode_tiket'], 'Tiket ' . $pg['kode_tiket'] . ' ditolak Admin. Alasan: ' . $cat);
        return ['ok' => true, 'pesan' => 'Tiket ' . $pg['kode_tiket'] . ' berhasil ditolak.'];
    });
}

function batalkan_pengajuan(mysqli $conn, array $user, int $id_pengajuan, string $alasan = ''): array
{
    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $id_pengajuan, $alasan) {
        kunci_sumber_daya($tx, ['pengajuan' => [$id_pengajuan]]);
        $pg = db_fetch_one($tx, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$id_pengajuan]);
        if (!$pg) {
            return ['ok' => false, 'pesan' => 'Tiket tidak ditemukan.'];
        }
        if ((int)$pg['pemohon_id'] !== (int)$user['id'] && $user['role'] !== 'ADMIN') {
            return ['ok' => false, 'pesan' => 'Anda tidak berwenang membatalkan tiket ini.'];
        }
        if (!in_array($pg['status'], ['WAITING_COUNTERPARTY', 'PENDING_ADMIN'], true)) {
            return ['ok' => false, 'pesan' => 'Hanya tiket yang masih menunggu dapat dibatalkan langsung.'];
        }
        $sebelum = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $cat = $alasan !== '' ? ('Dibatalkan: ' . $alasan) : ('Dibatalkan oleh ' . $user['nama'] . '.');
        $stmt = mysqli_prepare(
            $tx,
            "UPDATE pengajuan
             SET status = 'CANCELLED', catatan_admin = ?, expires_at = NULL, updated_at = NOW()
             WHERE id = ? AND status IN ('WAITING_COUNTERPARTY', 'PENDING_ADMIN')"
        );
        mysqli_stmt_bind_param($stmt, 'si', $cat, $id_pengajuan);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($aff !== 1) {
            return ['ok' => false, 'pesan' => 'Status tiket sudah berubah.'];
        }
        catat_audit($tx, $id_pengajuan, (int)$user['id'], 'CANCEL_TICKET', $user['nama'] . ' membatalkan tiket ' . $pg['kode_tiket'] . '.', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        if (!empty($pg['pihak_terkait_id']) && (int)$pg['pihak_terkait_id'] !== (int)$user['id']) {
            kirim_notifikasi($tx, (int)$pg['pihak_terkait_id'], $id_pengajuan, 'Swap Dibatalkan: ' . $pg['kode_tiket'], $user['nama'] . ' membatalkan permintaan tukar jadwal.');
        }
        return ['ok' => true, 'pesan' => 'Tiket ' . $pg['kode_tiket'] . ' berhasil dibatalkan.'];
    });
}

function revert_swap(mysqli $conn, array $user, int $id_swap, string $alasan = ''): array
{
    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $id_swap, $alasan) {
        kunci_sumber_daya($tx, ['pengajuan' => [$id_swap]]);
        $orig = db_fetch_one($tx, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$id_swap]);
        if (!$orig || $orig['tipe_aksi'] !== 'SWAP' || $orig['status'] !== 'APPROVED') {
            return ['ok' => false, 'pesan' => 'Hanya tiket SWAP berstatus Disetujui yang dapat di-revert.'];
        }
        $boleh = (
            (int)$orig['pemohon_id'] === (int)$user['id'] ||
            (int)($orig['pihak_terkait_id'] ?? 0) === (int)$user['id'] ||
            $user['role'] === 'ADMIN'
        );
        if (!$boleh) {
            return ['ok' => false, 'pesan' => 'Anda tidak berwenang membalik Swap ini.'];
        }

        // Pastikan belum melewati waktu mulai slot terawal (jam DB sebagai sumber kebenaran!)
        $cek_mulai = db_fetch_one(
            $tx,
            "SELECT tanggal, jam_mulai, (TIMESTAMP(tanggal, jam_mulai) > NOW()) AS belum_mulai
             FROM detail_slot WHERE id_pengajuan = ? ORDER BY tanggal ASC, jam_mulai ASC LIMIT 1",
            'i',
            [$id_swap]
        );
        if (!$cek_mulai || (int)$cek_mulai['belum_mulai'] !== 1) {
            return ['ok' => false, 'pesan' => 'Revert Swap ditolak karena waktu perkuliahan sudah dimulai atau terlewat.'];
        }

        // Cek belum pernah di-revert sebelumnya
        $sudah = db_fetch_one(
            $tx,
            "SELECT kode_tiket FROM pengajuan WHERE parent_pengajuan_id = ? AND tipe_aksi = 'REVERT_SWAP' AND status IN ('PENDING_ADMIN','APPROVED') LIMIT 1",
            'i',
            [$id_swap]
        );
        if ($sudah) {
            return ['ok' => false, 'pesan' => 'Swap ini sudah pernah dibalik oleh tiket ' . $sudah['kode_tiket'] . '.'];
        }

        $slots = ambil_slot_pengajuan($tx, $id_swap);
        $peta = kumpulkan_kunci_dari_slots($slots['old'], $slots['new'], [$id_swap]);
        kunci_sumber_daya($tx, $peta);

        // Pastikan slot asal yang akan dikembalikan tidak sedang dipakai pengajuan lain
        $cek_kembali = validasi_bentrok($tx, [
            'tipe_aksi'            => 'BOOK',
            'old_slots'            => [],
            'new_slots'            => $slots['old'],
            'exclude_pengajuan_id' => $id_swap,
            'prioritas'            => 2,
            'allow_past'           => false,
        ]);
        if (count($cek_kembali) > 0) {
            return ['ok' => false, 'pesan' => 'Gagal membalik Swap karena slot asal sedang terpakai: ' . $cek_kembali[0]['pesan']];
        }

        $sebelum = ambil_snapshot_pengajuan($tx, $id_swap);
        $kode_rev = generate_kode_tiket($tx);
        $alasan_txt = $alasan !== '' ? $alasan : 'Pembalikan Swap kembali ke jadwal semula sebelum waktu mulai.';
        $uid = (int)$user['id'];
        $pihak_id = $orig['pihak_terkait_id'] !== null ? (int)$orig['pihak_terkait_id'] : null;

        // Buat tiket REVERT_SWAP berstatus APPROVED (parent_pengajuan_id = $id_swap)
        // Mencatat OLD_RELEASE = slot hasil swap (tanpa NEW_OCCUPY agar jadwal_master asli muncul bersih tanpa duplikasi!)
        $stmt_rev = mysqli_prepare(
            $tx,
            "INSERT INTO pengajuan
             (kode_tiket, tipe_aksi, cakupan, pemohon_id, pihak_terkait_id, parent_pengajuan_id, status, prioritas, expires_at, jumlah_peserta, fasilitas_wajib, alasan, catatan_admin, approved_by, created_at, updated_at)
             VALUES (?, 'REVERT_SWAP', 'SINGLE_DATE', ?, ?, ?, 'APPROVED', 3, NULL, ?, '', ?, ?, ?, NOW(), NOW())"
        );
        $pes = (int)$orig['jumlah_peserta'];
        $cat_rev = 'Membalik otomatis tiket ' . $orig['kode_tiket'] . '.';
        mysqli_stmt_bind_param($stmt_rev, 'siiiissi', $kode_rev, $uid, $pihak_id, $id_swap, $pes, $alasan_txt, $cat_rev, $uid);
        mysqli_stmt_execute($stmt_rev);
        $id_rev = (int)mysqli_insert_id($tx);
        mysqli_stmt_close($stmt_rev);

        $stmt_ds = mysqli_prepare(
            $tx,
            "INSERT INTO detail_slot
             (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta)
             VALUES (?, 'OLD_RELEASE', ?, ?, ?, ?, ?, ?, ?, 0, ?)"
        );
        foreach ($slots['new'] as $sn) {
            $jref_v = $sn['id_jadwal_ref'] !== null ? (int)$sn['id_jadwal_ref'] : null;
            $ruang_v = (int)$sn['id_ruangan'];
            $dosen_v = $sn['id_dosen'] !== null ? (int)$sn['id_dosen'] : null;
            $rombel_v = $sn['id_rombel'] !== null ? (int)$sn['id_rombel'] : null;
            $tgl_v = $sn['tanggal'];
            $jm_v = $sn['jam_mulai'];
            $js_v = $sn['jam_selesai'];
            $pes_v = (int)$sn['jumlah_peserta'];
            mysqli_stmt_bind_param($stmt_ds, 'iiiiisssi', $id_rev, $jref_v, $ruang_v, $dosen_v, $rombel_v, $tgl_v, $jm_v, $js_v, $pes_v);
            mysqli_stmt_execute($stmt_ds);
        }
        mysqli_stmt_close($stmt_ds);

        $cat_orig = 'Dibalik atomik oleh REVERT_SWAP ' . $kode_rev . ' (' . $alasan_txt . ')';
        $stmt_up = mysqli_prepare(
            $tx,
            "UPDATE pengajuan SET status = 'CANCELLED', catatan_admin = ?, updated_at = NOW() WHERE id = ? AND status = 'APPROVED'"
        );
        mysqli_stmt_bind_param($stmt_up, 'si', $cat_orig, $id_swap);
        mysqli_stmt_execute($stmt_up);
        mysqli_stmt_close($stmt_up);

        catat_audit($tx, $id_rev, $uid, 'REVERT_SWAP', 'Swap ' . $orig['kode_tiket'] . ' dibalik atomik oleh ' . $kode_rev . '.', $sebelum, ambil_snapshot_pengajuan($tx, $id_rev));
        kirim_notifikasi($tx, (int)$orig['pemohon_id'], $id_rev, 'Swap Dibalik: ' . $orig['kode_tiket'], 'Tukar jadwal ' . $orig['kode_tiket'] . ' dikembalikan ke jadwal semula oleh ' . $kode_rev . '.');
        if ($pihak_id) {
            kirim_notifikasi($tx, $pihak_id, $id_rev, 'Swap Dibalik: ' . $orig['kode_tiket'], 'Tukar jadwal ' . $orig['kode_tiket'] . ' dikembalikan ke jadwal semula oleh ' . $kode_rev . '.');
        }
        return ['ok' => true, 'pesan' => 'Revert Swap berhasil (' . $kode_rev . '). Kedua jadwal kembali ke ruang & jam semula.'];
    });
}

function checkin_tiket(mysqli $conn, array $user, int $id_pengajuan): array
{
    $pg = db_fetch_one($conn, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$id_pengajuan]);
    if (!$pg || $pg['status'] !== 'APPROVED') {
        return ['ok' => false, 'pesan' => 'Check-in hanya tersedia untuk tiket yang sudah disetujui.'];
    }
    $boleh = (
        (int)$pg['pemohon_id'] === (int)$user['id'] ||
        (int)($pg['pihak_terkait_id'] ?? 0) === (int)$user['id'] ||
        $user['role'] === 'ADMIN'
    );
    if (!$boleh) {
        return ['ok' => false, 'pesan' => 'Anda tidak berwenang melakukan check-in untuk tiket ini.'];
    }
    $stmt = mysqli_prepare(
        $conn,
        "UPDATE pengajuan SET checkin_at = NOW(), updated_at = NOW() WHERE id = ? AND status = 'APPROVED' AND checkin_at IS NULL"
    );
    mysqli_stmt_bind_param($stmt, 'i', $id_pengajuan);
    mysqli_stmt_execute($stmt);
    $aff = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    if ($aff !== 1) {
        return ['ok' => false, 'pesan' => 'Tiket ini sudah pernah check-in sebelumnya.'];
    }
    catat_audit($conn, $id_pengajuan, (int)$user['id'], 'CHECKIN', 'Check-in ruangan untuk tiket ' . $pg['kode_tiket'] . ' oleh ' . $user['nama'] . '.', null, ['checkin' => 'NOW()']);
    return ['ok' => true, 'pesan' => 'Check-in berhasil dicatat untuk tiket ' . $pg['kode_tiket'] . '.'];
}

function lepas_dini_master(mysqli $conn, array $user, int $id_jadwal_ref, string $tanggal, string $alasan = ''): array
{
    if (!valid_format_tanggal($tanggal)) {
        return ['ok' => false, 'pesan' => 'Tanggal lepas dini tidak valid.'];
    }
    $jm = db_fetch_one(
        $conn,
        "SELECT jm.*, rb.jumlah_mahasiswa, m.kode AS kode_matkul, r.kode AS kode_ruangan
         FROM jadwal_master jm
         INNER JOIN rombel rb ON rb.id = jm.id_rombel
         INNER JOIN matkul m ON m.id = jm.id_matkul
         INNER JOIN ruangan r ON r.id = jm.id_ruangan
         WHERE jm.id = ? AND jm.aktif = 1",
        'i',
        [$id_jadwal_ref]
    );
    if (!$jm) {
        return ['ok' => false, 'pesan' => 'Jadwal master tidak ditemukan.'];
    }
    $boleh = (
        in_array($user['role'], ['ADMIN', 'KAPRODI'], true) ||
        (!empty($user['id_dosen']) && (int)$user['id_dosen'] === (int)$jm['id_dosen']) ||
        (!empty($user['id_rombel']) && (int)$user['id_rombel'] === (int)$jm['id_rombel'])
    );
    if (!$boleh) {
        return ['ok' => false, 'pesan' => 'Anda tidak berwenang melepas jadwal ini.'];
    }

    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $jm, $id_jadwal_ref, $tanggal, $alasan) {
        kunci_sumber_daya($tx, [
            'ruangan'       => [(int)$jm['id_ruangan']],
            'dosen'         => [(int)$jm['id_dosen']],
            'rombel'        => [(int)$jm['id_rombel']],
            'jadwal_master' => [$id_jadwal_ref],
        ]);
        $sudah = db_fetch_one(
            $tx,
            "SELECT p.kode_tiket FROM detail_slot ds INNER JOIN pengajuan p ON p.id = ds.id_pengajuan
             WHERE ds.peran_slot = 'OLD_RELEASE' AND ds.id_jadwal_ref = ? AND ds.tanggal = ? AND p.status = 'APPROVED' AND p.tipe_aksi != 'REVERT_SWAP' LIMIT 1",
            'is',
            [$id_jadwal_ref, $tanggal]
        );
        if ($sudah) {
            return ['ok' => false, 'pesan' => 'Slot ini sudah dilepas atau diubah oleh tiket ' . $sudah['kode_tiket'] . '.'];
        }
        $kode = generate_kode_tiket($tx);
        $uid = (int)$user['id'];
        $pes = (int)$jm['jumlah_mahasiswa'];
        $alasan_txt = $alasan !== '' ? $alasan : 'Lepas dini / kelas ditiadakan oleh ' . $user['nama'] . '.';
        $cat = 'RELEASE otomatis disetujui untuk membuka ruangan.';

        $stmt = mysqli_prepare(
            $tx,
            "INSERT INTO pengajuan
             (kode_tiket, tipe_aksi, cakupan, pemohon_id, status, prioritas, expires_at, jumlah_peserta, fasilitas_wajib, alasan, catatan_admin, approved_by, created_at, updated_at)
             VALUES (?, 'RELEASE', 'SINGLE_DATE', ?, 'APPROVED', 3, NULL, ?, '', ?, ?, ?, NOW(), NOW())"
        );
        mysqli_stmt_bind_param($stmt, 'siissi', $kode, $uid, $pes, $alasan_txt, $cat, $uid);
        mysqli_stmt_execute($stmt);
        $id_pg = (int)mysqli_insert_id($tx);
        mysqli_stmt_close($stmt);

        $ruang_v = (int)$jm['id_ruangan'];
        $dosen_v = (int)$jm['id_dosen'];
        $rombel_v = (int)$jm['id_rombel'];
        $jm_v = $jm['jam_mulai'];
        $js_v = $jm['jam_selesai'];
        $stmt_ds = mysqli_prepare(
            $tx,
            "INSERT INTO detail_slot
             (id_pengajuan, peran_slot, id_jadwal_ref, id_ruangan, id_dosen, id_rombel, tanggal, jam_mulai, jam_selesai, allow_parallel, jumlah_peserta)
             VALUES (?, 'OLD_RELEASE', ?, ?, ?, ?, ?, ?, ?, 0, ?)"
        );
        mysqli_stmt_bind_param($stmt_ds, 'iiiiisssi', $id_pg, $id_jadwal_ref, $ruang_v, $dosen_v, $rombel_v, $tanggal, $jm_v, $js_v, $pes);
        mysqli_stmt_execute($stmt_ds);
        mysqli_stmt_close($stmt_ds);

        catat_audit($tx, $id_pg, $uid, 'RELEASE_EARLY', 'Ruang ' . $jm['kode_ruangan'] . ' (' . $jm['kode_matkul'] . ') dilepas dini pada ' . $tanggal . '.', null, ambil_snapshot_pengajuan($tx, $id_pg));
        kirim_notifikasi_ke_admin($tx, $id_pg, 'Lepas Dini: ' . $jm['kode_ruangan'], $user['nama'] . ' melepas dini ' . $jm['kode_matkul'] . ' pada ' . $tanggal . ' (' . $kode . ').');
        return ['ok' => true, 'pesan' => 'Ruangan ' . $jm['kode_ruangan'] . ' berhasil dilepas dini (' . $kode . ') dan kini tersedia untuk dipinjam.'];
    });
}

function lepas_dini_tiket(mysqli $conn, array $user, int $id_pengajuan, string $alasan = ''): array
{
    return jalankan_transaksi_retry($conn, function (mysqli $tx) use ($user, $id_pengajuan, $alasan) {
        kunci_sumber_daya($tx, ['pengajuan' => [$id_pengajuan]]);
        $pg = db_fetch_one($tx, "SELECT * FROM pengajuan WHERE id = ?", 'i', [$id_pengajuan]);
        if (!$pg || $pg['status'] !== 'APPROVED' || !in_array($pg['tipe_aksi'], ['BOOK', 'ADD', 'MOVE'], true)) {
            return ['ok' => false, 'pesan' => 'Lepas dini tiket hanya berlaku untuk BOOK/ADD/MOVE berstatus Disetujui.'];
        }
        $boleh = ((int)$pg['pemohon_id'] === (int)$user['id'] || $user['role'] === 'ADMIN');
        if (!$boleh) {
            return ['ok' => false, 'pesan' => 'Anda tidak berwenang melepas dini tiket ini.'];
        }
        $sebelum = ambil_snapshot_pengajuan($tx, $id_pengajuan);
        $cat = 'Lepas dini / No-Show: ' . ($alasan !== '' ? $alasan : ('Dilepas oleh ' . $user['nama'] . '.'));
        $stmt = mysqli_prepare(
            $tx,
            "UPDATE pengajuan SET status = 'CANCELLED', catatan_admin = ?, updated_at = NOW() WHERE id = ? AND status = 'APPROVED'"
        );
        mysqli_stmt_bind_param($stmt, 'si', $cat, $id_pengajuan);
        mysqli_stmt_execute($stmt);
        $aff = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($aff !== 1) {
            return ['ok' => false, 'pesan' => 'Gagal melepas dini tiket.'];
        }
        catat_audit($tx, $id_pengajuan, (int)$user['id'], 'RELEASE_EARLY_TICKET', 'Tiket ' . $pg['kode_tiket'] . ' dilepas dini sehingga ruangan kembali kosong.', $sebelum, ambil_snapshot_pengajuan($tx, $id_pengajuan));
        kirim_notifikasi_ke_admin($tx, $id_pengajuan, 'Tiket Dilepas Dini: ' . $pg['kode_tiket'], $user['nama'] . ' melepas dini ruangan dari tiket ' . $pg['kode_tiket'] . '.');
        return ['ok' => true, 'pesan' => 'Tiket ' . $pg['kode_tiket'] . ' berhasil dilepas dini. Ruangan kini kembali tersedia.'];
    });
}
