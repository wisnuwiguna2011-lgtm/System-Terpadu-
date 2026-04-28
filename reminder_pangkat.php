<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
include "config.php";

// Proteksi role kepegawaian
if(!isset($_SESSION['role']) || $_SESSION['role']!=='kepegawaian'){
    header("Location: login.php");
    exit;
}

// ─── DEBUG MODE ───────────────────────────────────────────────────────────────
$debug_mode = isset($_GET['debug']) && $_GET['debug'] == '1';

// ─── CEK APAKAH TABEL kenaikan_pangkat_master ADA ────────────────────────────
$master_table_exists = false;
$chk = $conn->query("SHOW TABLES LIKE 'kenaikan_pangkat_master'");
if($chk && $chk->num_rows > 0){
    $master_table_exists = true;
}

// ─── CEK JUMLAH DATA DI MASTER TABLE ─────────────────────────────────────────
$master_count = 0;
if($master_table_exists){
    $cnt = $conn->query("SELECT COUNT(*) as total FROM kenaikan_pangkat_master m JOIN pegawai p ON p.id = m.id_pegawai WHERE 1=1");
    if($cnt){
        $row_cnt = $cnt->fetch_assoc();
        $master_count = (int)($row_cnt['total'] ?? 0);
    }
}

// ─── TENTUKAN SUMBER DATA (SMART FALLBACK) ───────────────────────────────────
$data_source = 'pegawai'; // default fallback
$source_label = '⚠️ Fallback: Tabel Pegawai';

if($master_table_exists && $master_count > 0){
    $data_source = 'master';
    $source_label = '✅ Sumber: kenaikan_pangkat_master';
}

// ─── HANDLE: SEED DATA DARI PEGAWAI KE MASTER ────────────────────────────────
$seed_message = '';
if(isset($_POST['action']) && $_POST['action'] === 'seed_master'){
    if($master_table_exists){
        // Ambil semua pegawai yang punya tmt_gol
        $seed_res = $conn->query("SELECT id, tmt_gol, pangkat_gol FROM pegawai WHERE tmt_gol IS NOT NULL AND tmt_gol != ''");
        $seeded = 0;
        $skipped = 0;
        if($seed_res){
            while($sr = $seed_res->fetch_assoc()){
                // Cek apakah sudah ada di master
                $chk_exist = $conn->prepare("SELECT id FROM kenaikan_pangkat_master WHERE id_pegawai = ?");
                $chk_exist->bind_param("i", $sr['id']);
                $chk_exist->execute();
                $chk_exist->store_result();
                if($chk_exist->num_rows > 0){
                    $skipped++;
                    $chk_exist->close();
                    continue;
                }
                $chk_exist->close();

                // Insert ke master
                $ins = $conn->prepare("INSERT INTO kenaikan_pangkat_master (id_pegawai, tmt_pangkat, pangkat_gol, created_at) VALUES (?, ?, ?, NOW())");
                if($ins){
                    $ins->bind_param("iss", $sr['id'], $sr['tmt_gol'], $sr['pangkat_gol']);
                    if($ins->execute()) $seeded++;
                    $ins->close();
                }
            }
        }
        $seed_message = "✅ Berhasil seed {$seeded} data ke kenaikan_pangkat_master. ({$skipped} sudah ada, dilewati)";
        // Refresh source setelah seed
        $master_count = $seeded + $skipped;
        if($master_count > 0){
            $data_source = 'master';
            $source_label = '✅ Sumber: kenaikan_pangkat_master';
        }
    } else {
        $seed_message = "❌ Tabel kenaikan_pangkat_master tidak ditemukan. Jalankan SQL install terlebih dahulu.";
    }
}

// ─── FUNGSI HITUNG KENAIKAN PANGKAT BERIKUTNYA (4 TAHUN) ─────────────────────
function tanggalPangkatBerikut($tmt_pangkat){
    if(empty($tmt_pangkat)) return null;
    try {
        $tgl_awal = new DateTime($tmt_pangkat);
    } catch (Exception $e){
        return null;
    }
    $tgl_sekarang = new DateTime();
    $diff = $tgl_awal->diff($tgl_sekarang);
    $tahun_selisih = floor($diff->y / 4) * 4;
    if($tahun_selisih > 0){
        $tgl_awal->modify("+{$tahun_selisih} years");
    }
    while($tgl_awal <= $tgl_sekarang){
        $tgl_awal->modify('+4 years');
    }
    return $tgl_awal;
}

// ─── AMBIL DATA SESUAI SUMBER ─────────────────────────────────────────────────
$pegawaiList = [];

if($data_source === 'master'){
    // Ambil dari kenaikan_pangkat_master JOIN pegawai
    $sql = "SELECT p.id, p.nip, p.nama_lengkap, 
                   m.tmt_pangkat, m.pangkat_gol,
                   m.id as master_id
            FROM kenaikan_pangkat_master m
            JOIN pegawai p ON p.id = m.id_pegawai
            ORDER BY p.nama_lengkap ASC";
    $result = $conn->query($sql);
    if($result){
        while($row = $result->fetch_assoc()){
            $row['tmt_source'] = $row['tmt_pangkat'];
            $pegawaiList[] = $row;
        }
    }
} else {
    // FALLBACK: Ambil dari tabel pegawai langsung
    $sql = "SELECT id, nip, nama_lengkap, tmt_gol as tmt_pangkat, pangkat_gol FROM pegawai ORDER BY nama_lengkap ASC";
    $result = $conn->query($sql);
    if($result){
        while($row = $result->fetch_assoc()){
            $row['tmt_source'] = $row['tmt_pangkat'];
            $pegawaiList[] = $row;
        }
    }
}

// ─── PROSES REMINDER PANGKAT ──────────────────────────────────────────────────
$pegawaiUpdated = [];
$today = new DateTime();

foreach($pegawaiList as $p){
    if(empty($p['tmt_pangkat'])){
        $p['status_text']      = '-';
        $p['tgl_pangkat_last'] = '-';
        $p['tgl_pangkat_next'] = '-';
        $p['status_class']     = 'secondary';
        $p['hari_tersisa']     = null;
        $pegawaiUpdated[] = $p;
        continue;
    }

    $tgl_awal   = new DateTime($p['tmt_pangkat']);
    $tgl_pangkat = tanggalPangkatBerikut($p['tmt_pangkat']);

    if(!$tgl_pangkat){
        $p['status_text']      = '-';
        $p['tgl_pangkat_last'] = '-';
        $p['tgl_pangkat_next'] = '-';
        $p['status_class']     = 'secondary';
        $p['hari_tersisa']     = null;
        $pegawaiUpdated[] = $p;
        continue;
    }

    $selisih = $today->diff($tgl_pangkat);
    $hari_tersisa = (int)$selisih->days;
    if($tgl_pangkat < $today) $hari_tersisa = -$hari_tersisa;

    if($tgl_pangkat < $today){
        $status_text  = "❌ Sudah lewat ({$hari_tersisa} hari)";
        $status_class = 'danger';
    } elseif($hari_tersisa <= 30){
        $status_text  = "⚠️ Segera proses ({$hari_tersisa} hari lagi)";
        $status_class = 'warning';
    } elseif($hari_tersisa <= 90){
        $status_text  = "🔔 Mendekati ({$hari_tersisa} hari lagi)";
        $status_class = 'info';
    } else {
        $status_text  = "✅ Normal ({$hari_tersisa} hari lagi)";
        $status_class = 'success';
    }

    $p['status_text']      = $status_text;
    $p['tgl_pangkat_last'] = $tgl_awal->format('d-m-Y');
    $p['tgl_pangkat_next'] = $tgl_pangkat->format('d-m-Y');
    $p['status_class']     = $status_class;
    $p['hari_tersisa']     = $hari_tersisa;
    $pegawaiUpdated[] = $p;
}

// ─── STATISTIK ────────────────────────────────────────────────────────────────
$stat_lewat   = count(array_filter($pegawaiUpdated, fn($p) => ($p['hari_tersisa'] ?? 1) < 0));
$stat_segera  = count(array_filter($pegawaiUpdated, fn($p) => isset($p['hari_tersisa']) && $p['hari_tersisa'] >= 0 && $p['hari_tersisa'] <= 30));
$stat_dekat   = count(array_filter($pegawaiUpdated, fn($p) => isset($p['hari_tersisa']) && $p['hari_tersisa'] > 30 && $p['hari_tersisa'] <= 90));
$stat_normal  = count(array_filter($pegawaiUpdated, fn($p) => isset($p['hari_tersisa']) && $p['hari_tersisa'] > 90));
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Reminder Kenaikan Pangkat</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
body { background:#f5f7fa; font-family:"Segoe UI",sans-serif; }
.content { margin-left:250px; padding:20px; }
.stat-card { border-radius:12px; padding:16px 20px; color:#fff; }
.stat-card .num { font-size:2rem; font-weight:700; }
.stat-card .lbl { font-size:0.85rem; opacity:0.9; }
.source-badge { font-size:0.8rem; padding:4px 10px; border-radius:20px; }
.debug-panel { background:#1e1e2e; color:#cdd6f4; border-radius:8px; padding:16px; font-family:monospace; font-size:13px; }
.debug-panel .key { color:#89b4fa; }
.debug-panel .val { color:#a6e3a1; }
.debug-panel .warn { color:#f38ba8; }
</style>
</head>
<body>
<?php include "sidebar_kepegawaian.php"; ?>

<div class="content">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h3 class="mb-0">📌 Reminder Kenaikan Pangkat Pegawai</h3>
    <div class="d-flex gap-2 align-items-center">
      <span class="badge source-badge <?= $data_source==='master' ? 'bg-success' : 'bg-warning text-dark' ?>">
        <?= $source_label ?>
      </span>
      <?php if($debug_mode): ?>
        <a href="reminder_pangkat.php" class="btn btn-sm btn-outline-secondary">Sembunyikan Debug</a>
      <?php else: ?>
        <a href="reminder_pangkat.php?debug=1" class="btn btn-sm btn-outline-info">🔍 Debug</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if($seed_message): ?>
    <div class="alert alert-<?= str_starts_with($seed_message,'✅') ? 'success' : 'danger' ?> alert-dismissible fade show">
      <?= htmlspecialchars($seed_message) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <!-- ─── DEBUG PANEL ─────────────────────────────────────────────────── -->
  <?php if($debug_mode): ?>
  <div class="debug-panel mb-4">
    <div class="fw-bold mb-2">🔍 Debug Information</div>
    <div><span class="key">Schema:</span> <span class="val"><?= $master_table_exists ? 'NEW (kenaikan_pangkat_master exists)' : 'OLD (tabel tidak ditemukan)' ?></span></div>
    <div><span class="key">Master Table Exists:</span> <span class="val"><?= $master_table_exists ? 'YES' : 'NO' ?></span></div>
    <div><span class="key">Master Record Count:</span> <span class="val"><?= $master_count ?></span></div>
    <div><span class="key">Active Data Source:</span> <span class="val"><?= $data_source ?></span></div>
    <div><span class="key">Total Pegawai Loaded:</span> <span class="val"><?= count($pegawaiUpdated) ?></span></div>
    <?php if($data_source === 'pegawai'): ?>
    <div class="mt-2 warn">⚠️ FALLBACK AKTIF: kenaikan_pangkat_master kosong atau tidak ada. Data diambil dari tabel pegawai (kolom tmt_gol).</div>
    <div class="warn">💡 Klik tombol "Seed ke Master" di bawah untuk mengisi tabel master dari data pegawai yang ada.</div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- ─── ALERT FALLBACK (selalu tampil jika fallback) ──────────────── -->
  <?php if($data_source === 'pegawai' && !$debug_mode): ?>
  <div class="alert alert-warning d-flex align-items-center gap-2 mb-3">
    <i class="bi bi-exclamation-triangle-fill fs-5"></i>
    <div>
      <strong>Mode Fallback Aktif:</strong> Tabel <code>kenaikan_pangkat_master</code> 
      <?= $master_table_exists ? 'ada tapi masih kosong' : 'belum ditemukan' ?>. 
      Data ditampilkan dari tabel <code>pegawai</code>.
      <?php if($master_table_exists): ?>
        <a href="#seed-section" class="alert-link">Klik di sini untuk mengisi tabel master →</a>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- ─── STATISTIK CARDS ────────────────────────────────────────────── -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
      <div class="stat-card bg-danger shadow-sm">
        <div class="num"><?= $stat_lewat ?></div>
        <div class="lbl">❌ Sudah Lewat</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card bg-warning shadow-sm" style="color:#333;">
        <div class="num"><?= $stat_segera ?></div>
        <div class="lbl">⚠️ Segera Proses (≤30 hari)</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card bg-info shadow-sm">
        <div class="num"><?= $stat_dekat ?></div>
        <div class="lbl">🔔 Mendekati (31–90 hari)</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card bg-success shadow-sm">
        <div class="num"><?= $stat_normal ?></div>
        <div class="lbl">✅ Normal (&gt;90 hari)</div>
      </div>
    </div>
  </div>

  <!-- ─── TABEL UTAMA ────────────────────────────────────────────────── -->
  <div class="card shadow-sm mb-4">
    <div class="card-body">
      <table id="pangkatTable" class="table table-bordered table-striped table-hover w-100 align-middle">
        <thead class="table-dark text-center">
          <tr>
            <th>No</th>
            <th>NIP</th>
            <th>Nama</th>
            <th>Pangkat/Gol</th>
            <th>TMT Pangkat</th>
            <th>Kenaikan Terakhir</th>
            <th>Kenaikan Berikutnya</th>
            <th>Status</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach($pegawaiUpdated as $i => $p): ?>
        <tr class="text-center">
          <td><?= $i+1 ?></td>
          <td class="text-start"><?= htmlspecialchars($p['nip'] ?? '-') ?></td>
          <td class="text-start"><?= htmlspecialchars($p['nama_lengkap'] ?? '-') ?></td>
          <td><?= htmlspecialchars($p['pangkat_gol'] ?? '-') ?></td>
          <td><?= !empty($p['tmt_pangkat']) ? date('d-m-Y', strtotime($p['tmt_pangkat'])) : '-' ?></td>
          <td><?= $p['tgl_pangkat_last'] ?? '-' ?></td>
          <td>
            <?php if(!empty($p['tgl_pangkat_next']) && $p['tgl_pangkat_next'] !== '-'): ?>
              <strong><?= $p['tgl_pangkat_next'] ?></strong>
            <?php else: ?>
              <span class="text-muted">-</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if(!empty($p['status_class']) && $p['status_class'] !== 'secondary'): ?>
              <span class="badge bg-<?= $p['status_class'] ?> text-<?= $p['status_class']==='warning' ? 'dark' : 'white' ?>">
                <?= htmlspecialchars($p['status_text']) ?>
              </span>
            <?php else: ?>
              <span class="text-muted">-</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if(!empty($p['status_class']) && in_array($p['status_class'], ['danger','warning'])): ?>
              <a href="proses_pangkat.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-primary">
                <i class="bi bi-arrow-up-circle"></i> Proses
              </a>
            <?php else: ?>
              <span class="text-muted">-</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if(empty($pegawaiUpdated)): ?>
        <tr>
          <td colspan="9" class="text-center text-muted py-4">
            <i class="bi bi-inbox fs-3 d-block mb-2"></i>
            Belum ada data pegawai.
          </td>
        </tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- ─── SEED SECTION (hanya tampil jika master ada tapi kosong) ───── -->
  <?php if($master_table_exists && $master_count === 0): ?>
  <div class="card border-warning shadow-sm mb-4" id="seed-section">
    <div class="card-header bg-warning text-dark fw-bold">
      <i class="bi bi-database-fill-up"></i> Isi Tabel Master dari Data Pegawai
    </div>
    <div class="card-body">
      <p class="mb-3">
        Tabel <code>kenaikan_pangkat_master</code> masih kosong. Klik tombol di bawah untuk 
        <strong>menyalin data TMT dari tabel pegawai</strong> ke tabel master secara otomatis.
        Data yang sudah ada tidak akan ditimpa.
      </p>
      <form method="post">
        <input type="hidden" name="action" value="seed_master">
        <button type="submit" class="btn btn-warning fw-bold" onclick="return confirm('Yakin ingin seed data dari tabel pegawai ke kenaikan_pangkat_master?')">
          <i class="bi bi-database-fill-up"></i> Seed Data ke Master Sekarang
        </button>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <a href="dashboard_kepegawaian.php" class="btn btn-secondary">
    <i class="bi bi-arrow-left"></i> Kembali
  </a>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function(){
    $('#pangkatTable').DataTable({
        language: { url: "//cdn.datatables.net/plug-ins/1.13.6/i18n/id.json" },
        order: [[7, 'asc']], // sort by status (lewat dulu)
        pageLength: 25,
        scrollX: false
    });
});
</script>
</body>
</html>
