<?php
session_start();
include "config.php";

ini_set('display_errors', 1);
error_reporting(E_ALL);

// Proteksi role kepegawaian
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'kepegawaian') {
    header("Location: login.php");
    exit;
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

function esc($v) { return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

// ─── Auto-create tabel kenaikan_pangkat_master jika belum ada ───────────────
$conn->query("CREATE TABLE IF NOT EXISTS kenaikan_pangkat_master (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    id_pegawai      INT NOT NULL,
    pangkat_lama    VARCHAR(100),
    golongan_lama   VARCHAR(20),
    pangkat_baru    VARCHAR(100),
    golongan_baru   VARCHAR(20),
    tmt_pangkat_baru DATE,
    no_sk           VARCHAR(100),
    tgl_sk          DATE,
    pejabat_penetap VARCHAR(200),
    keterangan      TEXT,
    status          ENUM('proses','selesai','batal') DEFAULT 'proses',
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (id_pegawai) REFERENCES pegawai(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$success = $error = "";
$pegawai = null;
$id_pegawai = intval($_GET['id'] ?? 0);

// ─── Proses POST: simpan kenaikan pangkat ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "❌ Token CSRF tidak valid.";
    } else {
        $id_pegawai     = intval($_POST['id_pegawai'] ?? 0);
        $pangkat_lama   = trim($_POST['pangkat_lama'] ?? '');
        $golongan_lama  = trim($_POST['golongan_lama'] ?? '');
        $pangkat_baru   = trim($_POST['pangkat_baru'] ?? '');
        $golongan_baru  = trim($_POST['golongan_baru'] ?? '');
        $tmt_baru       = $_POST['tmt_pangkat_baru'] ?? '';
        $no_sk          = trim($_POST['no_sk'] ?? '');
        $tgl_sk         = $_POST['tgl_sk'] ?? '';
        $pejabat        = trim($_POST['pejabat_penetap'] ?? '');
        $keterangan     = trim($_POST['keterangan'] ?? '');
        $status         = $_POST['status'] ?? 'proses';

        if ($id_pegawai && $pangkat_baru && $golongan_baru && $tmt_baru) {
            // Simpan ke kenaikan_pangkat_master
            $stmt = $conn->prepare("INSERT INTO kenaikan_pangkat_master
                (id_pegawai, pangkat_lama, golongan_lama, pangkat_baru, golongan_baru,
                 tmt_pangkat_baru, no_sk, tgl_sk, pejabat_penetap, keterangan, status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param("issssssssss",
                $id_pegawai, $pangkat_lama, $golongan_lama, $pangkat_baru, $golongan_baru,
                $tmt_baru, $no_sk, $tgl_sk, $pejabat, $keterangan, $status);

            if ($stmt->execute()) {
                // Jika status selesai, update tabel pegawai juga
                if ($status === 'selesai') {
                    $pangkat_full = $pangkat_baru . ' / ' . $golongan_baru;
                    $upd = $conn->prepare("UPDATE pegawai SET pangkat_gol=?, tmt_gol=?, tmt_pangkat=? WHERE id=?");
                    $upd->bind_param("sssi", $pangkat_full, $tmt_baru, $tmt_baru, $id_pegawai);
                    $upd->execute();
                    $upd->close();
                }
                $stmt->close();
                $success = "✅ Kenaikan pangkat berhasil disimpan!";
            } else {
                $error = "❌ Gagal menyimpan: " . $stmt->error;
                $stmt->close();
            }
        } else {
            $error = "❌ Harap lengkapi field wajib: Pangkat Baru, Golongan Baru, dan TMT.";
        }
    }
}

// ─── Ambil data pegawai (untuk form) ─────────────────────────────────────────
if ($id_pegawai > 0) {
    $stmt = $conn->prepare("SELECT * FROM pegawai WHERE id=?");
    $stmt->bind_param("i", $id_pegawai);
    $stmt->execute();
    $pegawai = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// ─── Ambil semua pegawai untuk dropdown ──────────────────────────────────────
$allPegawai = $conn->query("SELECT id, nip, nama_lengkap, pangkat_gol, tmt_gol, tmt_pangkat FROM pegawai ORDER BY nama_lengkap ASC");
$listPegawai = $allPegawai ? $allPegawai->fetch_all(MYSQLI_ASSOC) : [];

// ─── Cek apakah kenaikan_pangkat_master kosong → fallback ke pegawai ─────────
$totalMaster = $conn->query("SELECT COUNT(*) as c FROM kenaikan_pangkat_master")->fetch_assoc()['c'];

// ─── Ambil riwayat kenaikan pangkat (dari master, fallback ke pegawai) ────────
if ($totalMaster > 0) {
    // Data dari tabel master
    $sqlRiwayat = "SELECT m.*, p.nip, p.nama_lengkap, p.jabatan, p.unit_kerja
                   FROM kenaikan_pangkat_master m
                   JOIN pegawai p ON p.id = m.id_pegawai
                   ORDER BY m.created_at DESC";
    $riwayatResult = $conn->query($sqlRiwayat);
    $riwayatList = $riwayatResult ? $riwayatResult->fetch_all(MYSQLI_ASSOC) : [];
    $dataSource = 'master';
} else {
    // FALLBACK: tampilkan data dari tabel pegawai langsung
    $sqlFallback = "SELECT
                        p.id,
                        p.nip,
                        p.nama_lengkap,
                        p.jabatan,
                        p.unit_kerja,
                        p.pangkat_gol AS pangkat_lama,
                        '' AS golongan_lama,
                        '' AS pangkat_baru,
                        '' AS golongan_baru,
                        p.tmt_gol AS tmt_pangkat_baru,
                        '' AS no_sk,
                        NULL AS tgl_sk,
                        '' AS pejabat_penetap,
                        '' AS keterangan,
                        'belum_diproses' AS status,
                        p.tmt_pangkat,
                        p.id AS id_pegawai
                    FROM pegawai p
                    ORDER BY p.nama_lengkap ASC";
    $riwayatResult = $conn->query($sqlFallback);
    $riwayatList = $riwayatResult ? $riwayatResult->fetch_all(MYSQLI_ASSOC) : [];
    $dataSource = 'fallback';
}

// ─── Daftar pangkat & golongan ASN ───────────────────────────────────────────
$pangkatList = [
    'Juru Muda' => 'I/a', 'Juru Muda Tingkat I' => 'I/b', 'Juru' => 'I/c', 'Juru Tingkat I' => 'I/d',
    'Pengatur Muda' => 'II/a', 'Pengatur Muda Tingkat I' => 'II/b', 'Pengatur' => 'II/c', 'Pengatur Tingkat I' => 'II/d',
    'Penata Muda' => 'III/a', 'Penata Muda Tingkat I' => 'III/b', 'Penata' => 'III/c', 'Penata Tingkat I' => 'III/d',
    'Pembina' => 'IV/a', 'Pembina Tingkat I' => 'IV/b', 'Pembina Utama Muda' => 'IV/c',
    'Pembina Utama Madya' => 'IV/d', 'Pembina Utama' => 'IV/e',
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Proses Kenaikan Pangkat</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<style>
body { background: #f5f7fa; font-family: "Segoe UI", sans-serif; }
.content { margin-left: 250px; padding: 20px; }
.badge-proses    { background: #ffc107; color: #000; }
.badge-selesai   { background: #198754; color: #fff; }
.badge-batal     { background: #dc3545; color: #fff; }
.badge-belum     { background: #6c757d; color: #fff; }
.card-header-custom { background: linear-gradient(135deg,#2c3e50,#34495e); color:#fff; border-radius:8px 8px 0 0; }
.table th { white-space: nowrap; }
.fallback-notice { border-left: 4px solid #ffc107; background: #fff8e1; }
</style>
</head>
<body>
<?php include "sidebar_kepegawaian.php"; ?>

<div class="content">
  <h3 class="mb-1"><i class="bi bi-arrow-up-circle-fill text-primary"></i> Proses Kenaikan Pangkat</h3>
  <p class="text-muted mb-3">Kelola dan catat kenaikan pangkat pegawai ASN</p>

  <?php if ($success): ?>
    <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle-fill"></i> <?= esc($success) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>
  <?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle-fill"></i> <?= esc($error) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <!-- ── FORM PROSES KENAIKAN PANGKAT ── -->
  <div class="card shadow-sm mb-4">
    <div class="card-header card-header-custom py-3">
      <h5 class="mb-0"><i class="bi bi-plus-circle"></i> Form Proses Kenaikan Pangkat</h5>
    </div>
    <div class="card-body">
      <form method="post" id="formPangkat">
        <input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
        <input type="hidden" name="id_pegawai" id="id_pegawai" value="<?= esc($id_pegawai) ?>">

        <div class="row g-3">
          <!-- Pilih Pegawai -->
          <div class="col-md-6">
            <label class="form-label fw-semibold">Nama Pegawai <span class="text-danger">*</span></label>
            <select class="form-select" id="selectPegawai" onchange="isiDataPegawai(this)">
              <option value="">-- Pilih Pegawai --</option>
              <?php foreach ($listPegawai as $p): ?>
                <option value="<?= esc($p['id']) ?>"
                  data-pangkat="<?= esc($p['pangkat_gol']) ?>"
                  data-tmt="<?= esc($p['tmt_gol'] ?? $p['tmt_pangkat'] ?? '') ?>"
                  <?= ($id_pegawai == $p['id']) ? 'selected' : '' ?>>
                  <?= esc($p['nama_lengkap']) ?> (<?= esc($p['nip']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Pangkat Lama -->
          <div class="col-md-3">
            <label class="form-label fw-semibold">Pangkat / Gol Lama</label>
            <input type="text" name="pangkat_lama" id="pangkat_lama" class="form-control" readonly
              value="<?= esc($pegawai['pangkat_gol'] ?? '') ?>" placeholder="Otomatis terisi">
          </div>

          <!-- TMT Lama -->
          <div class="col-md-3">
            <label class="form-label fw-semibold">TMT Pangkat Lama</label>
            <input type="text" id="tmt_lama_display" class="form-control" readonly
              value="<?= esc($pegawai['tmt_gol'] ?? $pegawai['tmt_pangkat'] ?? '') ?>" placeholder="Otomatis terisi">
          </div>

          <!-- Pangkat Baru -->
          <div class="col-md-4">
            <label class="form-label fw-semibold">Pangkat Baru <span class="text-danger">*</span></label>
            <select name="pangkat_baru" id="pangkat_baru" class="form-select" required onchange="syncGolongan(this)">
              <option value="">-- Pilih Pangkat --</option>
              <?php foreach ($pangkatList as $nama => $gol): ?>
                <option value="<?= esc($nama) ?>" data-gol="<?= esc($gol) ?>"><?= esc($nama) ?> (<?= esc($gol) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Golongan Baru (auto) -->
          <div class="col-md-2">
            <label class="form-label fw-semibold">Golongan Baru</label>
            <input type="text" name="golongan_baru" id="golongan_baru" class="form-control" readonly placeholder="Otomatis">
          </div>
          <input type="hidden" name="golongan_lama" id="golongan_lama">

          <!-- TMT Pangkat Baru -->
          <div class="col-md-3">
            <label class="form-label fw-semibold">TMT Pangkat Baru <span class="text-danger">*</span></label>
            <input type="date" name="tmt_pangkat_baru" class="form-control" required>
          </div>

          <!-- Status -->
          <div class="col-md-3">
            <label class="form-label fw-semibold">Status</label>
            <select name="status" class="form-select">
              <option value="proses">⏳ Dalam Proses</option>
              <option value="selesai">✅ Selesai</option>
              <option value="batal">❌ Batal</option>
            </select>
          </div>

          <!-- No SK -->
          <div class="col-md-4">
            <label class="form-label fw-semibold">Nomor SK</label>
            <input type="text" name="no_sk" class="form-control" placeholder="Contoh: 800/123/SK/2025">
          </div>

          <!-- Tanggal SK -->
          <div class="col-md-3">
            <label class="form-label fw-semibold">Tanggal SK</label>
            <input type="date" name="tgl_sk" class="form-control">
          </div>

          <!-- Pejabat Penetap -->
          <div class="col-md-5">
            <label class="form-label fw-semibold">Pejabat Penetap</label>
            <input type="text" name="pejabat_penetap" class="form-control" placeholder="Nama pejabat yang menandatangani SK">
          </div>

          <!-- Keterangan -->
          <div class="col-12">
            <label class="form-label fw-semibold">Keterangan</label>
            <textarea name="keterangan" class="form-control" rows="2" placeholder="Catatan tambahan (opsional)"></textarea>
          </div>

          <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-primary px-4">
              <i class="bi bi-save"></i> Simpan Kenaikan Pangkat
            </button>
            <a href="reminder_pangkat.php" class="btn btn-outline-secondary">
              <i class="bi bi-arrow-left"></i> Kembali
            </a>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- ── TABEL RIWAYAT / DAFTAR ── -->
  <div class="card shadow-sm">
    <div class="card-header card-header-custom py-3 d-flex justify-content-between align-items-center">
      <h5 class="mb-0"><i class="bi bi-table"></i>
        <?= $dataSource === 'master' ? 'Riwayat Kenaikan Pangkat' : 'Daftar Pegawai (Belum Ada Riwayat)' ?>
      </h5>
      <?php if ($dataSource === 'master'): ?>
        <span class="badge bg-success">Data dari Master</span>
      <?php else: ?>
        <span class="badge bg-warning text-dark">Fallback: Data Pegawai</span>
      <?php endif; ?>
    </div>

    <?php if ($dataSource === 'fallback'): ?>
    <div class="alert fallback-notice m-3 mb-0 py-2">
      <i class="bi bi-info-circle-fill text-warning"></i>
      <strong>Info:</strong> Tabel kenaikan pangkat masih kosong. Menampilkan data pegawai sebagai referensi.
      Gunakan form di atas untuk mulai mencatat kenaikan pangkat.
    </div>
    <?php endif; ?>

    <div class="card-body">
      <div class="table-responsive">
        <table id="tblRiwayat" class="table table-bordered table-striped table-hover align-middle w-100">
          <thead class="table-dark text-center">
            <tr>
              <th>#</th>
              <th>NIP</th>
              <th>Nama Pegawai</th>
              <th>Jabatan</th>
              <?php if ($dataSource === 'master'): ?>
              <th>Pangkat Lama</th>
              <th>Pangkat Baru</th>
              <th>TMT Baru</th>
              <th>No SK</th>
              <th>Status</th>
              <th>Aksi</th>
              <?php else: ?>
              <th>Pangkat / Gol Saat Ini</th>
              <th>TMT Gol</th>
              <th>Kenaikan Berikutnya</th>
              <th>Aksi</th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($riwayatList as $i => $row): ?>
            <tr>
              <td class="text-center"><?= $i + 1 ?></td>
              <td><?= esc($row['nip']) ?></td>
              <td><?= esc($row['nama_lengkap']) ?></td>
              <td><?= esc($row['jabatan']) ?></td>

              <?php if ($dataSource === 'master'): ?>
              <td><?= esc($row['pangkat_lama']) ?> <?= $row['golongan_lama'] ? '/ '.$row['golongan_lama'] : '' ?></td>
              <td class="fw-semibold text-success"><?= esc($row['pangkat_baru']) ?> <?= $row['golongan_baru'] ? '/ '.$row['golongan_baru'] : '' ?></td>
              <td class="text-center"><?= $row['tmt_pangkat_baru'] ? date('d-m-Y', strtotime($row['tmt_pangkat_baru'])) : '-' ?></td>
              <td><?= esc($row['no_sk'] ?: '-') ?></td>
              <td class="text-center">
                <?php
                $st = $row['status'];
                $badgeClass = match($st) {
                    'selesai' => 'badge-selesai',
                    'batal'   => 'badge-batal',
                    default   => 'badge-proses',
                };
                $stLabel = match($st) {
                    'selesai' => '✅ Selesai',
                    'batal'   => '❌ Batal',
                    default   => '⏳ Proses',
                };
                ?>
                <span class="badge <?= $badgeClass ?>"><?= $stLabel ?></span>
              </td>
              <td class="text-center">
                <a href="proses_pangkat.php?id=<?= $row['id_pegawai'] ?>" class="btn btn-sm btn-primary" title="Proses Baru">
                  <i class="bi bi-plus-circle"></i>
                </a>
                <a href="hapus_pangkat.php?id=<?= $row['id'] ?>" class="btn btn-sm btn-danger"
                   onclick="return confirm('Hapus riwayat ini?')" title="Hapus">
                  <i class="bi bi-trash"></i>
                </a>
              </td>

              <?php else: // fallback dari pegawai ?>
              <td><?= esc($row['pangkat_lama'] ?: '-') ?></td>
              <td class="text-center">
                <?php
                $tmt = $row['tmt_pangkat_baru'];
                echo $tmt ? date('d-m-Y', strtotime($tmt)) : '-';
                ?>
              </td>
              <td class="text-center">
                <?php
                if (!empty($row['tmt_pangkat_baru'])) {
                    $tmt_dt = new DateTime($row['tmt_pangkat_baru']);
                    $today  = new DateTime();
                    // Hitung kenaikan berikutnya (4 tahun sekali)
                    $diff = $tmt_dt->diff($today);
                    $skip = floor($diff->y / 4) * 4;
                    if ($skip > 0) $tmt_dt->modify("+{$skip} years");
                    while ($tmt_dt <= $today) $tmt_dt->modify('+4 years');
                    $sisa = $today->diff($tmt_dt)->days;
                    $cls  = $sisa <= 30 ? 'text-danger fw-bold' : ($sisa <= 90 ? 'text-warning fw-semibold' : 'text-success');
                    echo "<span class=\"{$cls}\">".$tmt_dt->format('d-m-Y')."</span>";
                    echo "<br><small class=\"text-muted\">{$sisa} hari lagi</small>";
                } else {
                    echo '<span class="text-muted">-</span>';
                }
                ?>
              </td>
              <td class="text-center">
                <a href="proses_pangkat.php?id=<?= $row['id_pegawai'] ?>" class="btn btn-sm btn-primary">
                  <i class="bi bi-arrow-up-circle"></i> Proses
                </a>
              </td>
              <?php endif; ?>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($riwayatList)): ?>
            <tr><td colspan="10" class="text-center text-muted py-4">Belum ada data pegawai.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div><!-- /content -->

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function(){
    $('#tblRiwayat').DataTable({
        language: { url: "//cdn.datatables.net/plug-ins/1.13.6/i18n/id.json" },
        order: [[0,'asc']],
        pageLength: 25
    });

    // Jika ada id_pegawai dari URL, auto-scroll ke form
    <?php if ($id_pegawai > 0): ?>
    document.getElementById('formPangkat').scrollIntoView({ behavior: 'smooth' });
    <?php endif; ?>
});

// Isi data pegawai saat pilih dropdown
function isiDataPegawai(sel) {
    const opt = sel.options[sel.selectedIndex];
    document.getElementById('id_pegawai').value = opt.value || '';
    document.getElementById('pangkat_lama').value = opt.dataset.pangkat || '';
    document.getElementById('tmt_lama_display').value = opt.dataset.tmt || '';

    // Parse golongan lama dari pangkat_gol (format: "Penata / III/c" atau "III/c")
    const pg = opt.dataset.pangkat || '';
    const parts = pg.split('/');
    document.getElementById('golongan_lama').value = parts.length >= 2 ? parts.slice(-2).join('/').trim() : '';
}

// Sync golongan baru dari pilihan pangkat
function syncGolongan(sel) {
    const opt = sel.options[sel.selectedIndex];
    document.getElementById('golongan_baru').value = opt.dataset.gol || '';
}

// Jika pegawai sudah dipilih via URL, trigger isi data
<?php if ($id_pegawai > 0): ?>
const selPeg = document.getElementById('selectPegawai');
if (selPeg.value) isiDataPegawai(selPeg);
<?php endif; ?>
</script>
</body>
</html>
