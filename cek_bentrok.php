<?php
/**
 * AULA AKADEMIA — JSON Endpoint (Live Dry-Run Cek Bentrok, Quick Search, Mark Notif Read)
 */
require_once __DIR__ . '/koneksi.php';

header('Content-Type: application/json; charset=utf-8');
bersihkan_expired($conn);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$aksi = (string)($_POST['aksi'] ?? $_GET['aksi'] ?? ($method === 'POST' ? 'dry_run' : ''));

function json_keluar(array $payload, int $status_code = 200): void
{
    http_response_code($status_code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// 1. Pencarian cepat navbar (GET ?aksi=cari&q=...)
if ($method === 'GET' && $aksi === 'cari') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        json_keluar(['ok' => true, 'hasil' => []]);
    }
    $like = '%' . $q . '%';
    $hasil = [];

    $ruang = db_fetch_all(
        $conn,
        "SELECT id, kode, nama, gedung, kapasitas FROM ruangan WHERE kode LIKE ? OR nama LIKE ? OR gedung LIKE ? LIMIT 5",
        'sss',
        [$like, $like, $like]
    );
    foreach ($ruang as $r) {
        $hasil[] = [
            'kategori' => 'Ruangan',
            'judul'    => $r['kode'] . ' — ' . $r['nama'],
            'subjudul' => $r['gedung'] . ' · Kapasitas ' . $r['kapasitas'],
            'url'      => 'jadwal.php?ruangan=' . (int)$r['id'],
        ];
    }

    $mk = db_fetch_all(
        $conn,
        "SELECT kode, nama, sks FROM matkul WHERE kode LIKE ? OR nama LIKE ? LIMIT 4",
        'ss',
        [$like, $like]
    );
    foreach ($mk as $m) {
        $hasil[] = [
            'kategori' => 'Mata Kuliah',
            'judul'    => $m['kode'] . ' — ' . $m['nama'],
            'subjudul' => $m['sks'] . ' SKS',
            'url'      => 'jadwal.php?q=' . urlencode($m['kode']),
        ];
    }

    $ds = db_fetch_all(
        $conn,
        "SELECT nama, prodi FROM dosen WHERE nama LIKE ? OR nidn LIKE ? LIMIT 4",
        'ss',
        [$like, $like]
    );
    foreach ($ds as $d) {
        $hasil[] = [
            'kategori' => 'Dosen',
            'judul'    => $d['nama'],
            'subjudul' => $d['prodi'] ?: 'Dosen Pengajar',
            'url'      => 'jadwal.php?q=' . urlencode($d['nama']),
        ];
    }

    $u = user_saat_ini();
    if ($u) {
        if (in_array($u['role'], ['ADMIN', 'KAPRODI'], true)) {
            $tk = db_fetch_all(
                $conn,
                "SELECT kode_tiket, tipe_aksi, status FROM pengajuan WHERE kode_tiket LIKE ? OR alasan LIKE ? ORDER BY id DESC LIMIT 4",
                'ss',
                [$like, $like]
            );
        } else {
            $uid = (int)$u['id'];
            $tk = db_fetch_all(
                $conn,
                "SELECT kode_tiket, tipe_aksi, status FROM pengajuan WHERE (pemohon_id = ? OR pihak_terkait_id = ?) AND (kode_tiket LIKE ? OR alasan LIKE ?) ORDER BY id DESC LIMIT 4",
                'iiss',
                [$uid, $uid, $like, $like]
            );
        }
        foreach ($tk as $t) {
            $hasil[] = [
                'kategori' => 'Tiket',
                'judul'    => $t['kode_tiket'] . ' · ' . $t['tipe_aksi'],
                'subjudul' => label_status($t['status']),
                'url'      => in_array($u['role'], ['ADMIN', 'KAPRODI'], true) ? 'admin.php' : 'tiket.php',
            ];
        }
    }

    json_keluar(['ok' => true, 'hasil' => $hasil]);
}

// Semua aksi POST wajib login + CSRF valid
if ($method !== 'POST') {
    json_keluar(['ok' => false, 'pesan' => 'Metode permintaan tidak didukung.'], 405);
}

$u = user_saat_ini();
if (!$u) {
    json_keluar(['ok' => false, 'pesan' => 'Sesi belum aktif. Silakan masuk terlebih dahulu.'], 401);
}
if (!cek_csrf(ambil_csrf_request())) {
    json_keluar(['ok' => false, 'pesan' => 'Token CSRF tidak valid.'], 403);
}

// 2. Tandai seluruh notifikasi telah dibaca
if ($aksi === 'baca_notif') {
    $uid = (int)$u['id'];
    db_exec($conn, "UPDATE notifikasi SET dibaca = 1 WHERE user_id = ? AND dibaca = 0", 'i', [$uid]);
    json_keluar(['ok' => true, 'unread' => 0]);
}

// 3. Dry-Run Cek Bentrok 4 Dimensi
if ($aksi === 'dry_run') {
    $built = bangun_slots_dari_input($conn, $_POST);
    if ($built['error'] !== '') {
        json_keluar([
            'ok'      => false,
            'pesan'   => $built['error'],
            'konflik' => [],
        ]);
    }

    $opsi_prio = opsi_prioritas_role($u['role']);
    $prio = (int)($_POST['prioritas'] ?? ($u['role'] === 'MAHASISWA' ? 5 : 3));
    if (!in_array($prio, $opsi_prio, true)) {
        $prio = $opsi_prio[0];
    }

    $konflik = validasi_bentrok($conn, [
        'tipe_aksi'       => $built['tipe_aksi'],
        'old_slots'       => $built['old_slots'],
        'new_slots'       => $built['new_slots'],
        'prioritas'       => $prio,
        'fasilitas_wajib' => $built['fasilitas_wajib'],
        'jumlah_peserta'  => $built['jumlah_peserta'],
    ]);

    $bisa_preempt = count($konflik) > 0 && in_array($u['role'], ['ADMIN', 'KAPRODI'], true);
    foreach ($konflik as $kf) {
        if (empty($kf['preemptable'])) {
            $bisa_preempt = false;
            break;
        }
    }

    json_keluar([
        'ok'            => count($konflik) === 0,
        'pesan'         => count($konflik) === 0
            ? 'Slot bersih dari bentrok ruangan (buffer ' . BUFFER_RUANG . ' mnt), dosen, rombel, kapasitas, maupun fasilitas.'
            : 'Ditemukan ' . count($konflik) . ' catatan bentrok.',
        'konflik'       => $konflik,
        'tanggal_aktif' => $built['tanggal_aktif'],
        'dilewati'      => $built['dilewati'],
        'bisa_preempt'  => $bisa_preempt,
    ]);
}

json_keluar(['ok' => false, 'pesan' => 'Aksi API tidak dikenali.'], 400);
