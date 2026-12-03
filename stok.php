<?php
require_once 'config/config.php';
requireRole(['admin', 'gudang']);

require_once 'models/Barang.php';

$database = new Database();
$db = $database->getConnection();

$barang = new Barang($db);

$message = '';
$message_type = '';

// Handle stock adjustment and save audit history
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_stock') {
    $barang_id = (int) ($_POST['barang_id'] ?? 0);
    $adjustment = (int) ($_POST['adjustment'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    try {
        if ($barang_id <= 0 || $adjustment === 0 || $reason === '') {
            throw new Exception('Pilih barang, isi jumlah perubahan, dan masukkan alasan.');
        }
        $db->beginTransaction();
        if (!$barang->updateStok($barang_id, $adjustment)) {
            throw new Exception('Penyesuaian gagal. Periksa stok dan data barang.');
        }
        $log = $db->prepare("INSERT INTO riwayat_stok (barang_id, jumlah_perubahan, alasan) VALUES (:barang_id, :jumlah, :alasan)");
        $log->execute([':barang_id' => $barang_id, ':jumlah' => $adjustment, ':alasan' => $reason]);
        $db->commit();
        $message = 'Stok berhasil disesuaikan dan riwayat tersimpan!';
        $message_type = 'success';
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $message = $e->getMessage();
        $message_type = 'error';
    }
}

$lowStockCount = (int) $db->query("SELECT COUNT(*) FROM barang WHERE stok <= stok_minimum")->fetchColumn();

// Get filter parameters
$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';

// Get barang data based on filter
switch ($filter) {
    case 'low_stock':
        $query = "SELECT o.*, k.nama_kategori 
                  FROM barang o
                  LEFT JOIN kategori_barang k ON o.kategori_id = k.id
                  WHERE o.stok <= o.stok_minimum
                  ORDER BY o.nama_barang";
        break;
    case 'expired':
        $query = "SELECT o.*, k.nama_kategori 
                  FROM barang o
                  LEFT JOIN kategori_barang k ON o.kategori_id = k.id
                  WHERE o.tanggal_expired <= CURDATE()
                  ORDER BY o.nama_barang";
        break;
    case 'expiring_soon':
        $query = "SELECT o.*, k.nama_kategori 
                  FROM barang o
                  LEFT JOIN kategori_barang k ON o.kategori_id = k.id
                  WHERE o.tanggal_expired <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                  AND o.tanggal_expired > CURDATE()
                  ORDER BY o.tanggal_expired";
        break;
    default:
        if (!empty($search)) {
            $stmt = $barang->search($search);
        } else {
            $stmt = $barang->readAll();
        }
        break;
}

if (isset($query)) {
    $stmt = $db->prepare($query);
    $stmt->execute();
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Stok - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <div class="main-container">
        <!-- Sidebar -->
        <?php 
        $role = $_SESSION['user_role'];
        require_once 'sidebar.php'; ?>

        <!-- Main Content -->
        <main class="main-content">
            <!-- Top Navigation -->
            <header class="top-nav">
                <h1>Manajemen Stok</h1>
                <div class="user-info">
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($_SESSION['nama_lengkap'], 0, 1)); ?>
                    </div>
                    <div class="user-details">
                        <div class="user-name"><?php echo $_SESSION['nama_lengkap']; ?></div>
                        <div class="user-role"><?php echo ucfirst($_SESSION['user_role']); ?></div>
                    </div>
                </div>
            </header>

            <!-- Content -->
            <div class="content">
                <?php if ($lowStockCount > 0): ?>
                    <div class="alert alert-warning">Peringatan: terdapat <?php echo $lowStockCount; ?> barang yang mencapai atau berada di bawah batas stok minimum.</div>
                <?php endif; ?>
                <?php if ($message): ?>
                    <div class="alert alert-<?php echo $message_type; ?>">
                        <?php echo $message; ?>
                    </div>
                <?php endif; ?>

                <!-- Filter Section -->
                <div class="form-container">
                    <h3>Filter Stok</h3>
                    <form method="GET" style="display: flex; gap: 15px; align-items: end;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="filter">Filter:</label>
                            <select id="filter" name="filter" onchange="this.form.submit()">
                                <option value="all" <?php echo $filter === 'all' ? 'selected' : ''; ?>>Semua barang</option>
                                <option value="low_stock" <?php echo $filter === 'low_stock' ? 'selected' : ''; ?>>Stok Minimum</option>
                                <option value="expired" <?php echo $filter === 'expired' ? 'selected' : ''; ?>>Sudah Expired</option>
                                <option value="expiring_soon" <?php echo $filter === 'expiring_soon' ? 'selected' : ''; ?>>Akan Expired (30 hari)</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="search">Cari:</label>
                            <input type="text" id="search" name="search" value="<?php echo htmlspecialchars($search); ?>" 
                                   placeholder="Nama atau kode barang">
                        </div>
                        <button type="submit" class="btn btn-primary">Filter</button>
                        <a href="stok.php" class="btn btn-secondary">Reset</a>
                    </form>
                </div>

                <!-- Stock Adjustment Form -->
                <div class="form-container">
                    <h3>Penyesuaian Stok</h3>
                    <form method="POST">
                        <input type="hidden" name="action" value="adjust_stock">
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label for="barang_id">Pilih barang</label>
                                <select id="barang_id" name="barang_id" required>
                                    <option value="">Pilih barang</option>
                                    <?php 
                                    $barang_stmt = $barang->readAll();
                                    while ($row = $barang_stmt->fetch(PDO::FETCH_ASSOC)): 
                                    ?>
                                        <option value="<?php echo $row['id']; ?>">
                                            <?php echo $row['nama_barang'] . ' (Stok: ' . $row['stok'] . ')'; ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="adjustment">Penyesuaian</label>
                                <input type="number" id="adjustment" name="adjustment" required 
                                       placeholder="+/- jumlah stok" step="1">
                                <small>Gunakan tanda + untuk menambah, - untuk mengurangi</small>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="reason">Alasan Penyesuaian</label>
                            <textarea id="reason" name="reason" rows="2" required 
                                      placeholder="Contoh: Koreksi stok, kerusakan barang, dll"></textarea>
                        </div>
                        
                        <button type="submit" class="btn btn-primary">Sesuaikan Stok</button>
                    </form>
                </div>

                <!-- Stock Table -->
                <div class="table-container">
                    <div class="table-header">
                        <h3 class="table-title">Daftar Stok barang</h3>
                    </div>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Kode</th>
                                <th>Nama barang</th>
                                <th>Kategori</th>
                                <th>Stok</th>
                                <th>Stok Min</th>
                                <th>Status</th>
                                <th>Expired</th>
                                <th>Harga Beli</th>
                                <th>Harga Jual</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $stmt->fetch(PDO::FETCH_ASSOC)): ?>
                            <tr>
                                <td><?php echo $row['kode_barang']; ?></td>
                                <td><?php echo $row['nama_barang']; ?></td>
                                <td><?php echo $row['nama_kategori']; ?></td>
                                <td>
                                    <span class="badge <?php echo $row['stok'] <= $row['stok_minimum'] ? 'badge-danger' : 'badge-success'; ?>">
                                        <?php echo $row['stok']; ?>
                                    </span>
                                </td>
                                <td><?php echo $row['stok_minimum']; ?></td>
                                <td>
                                    <?php
                                    if ($row['stok'] <= 0) {
                                        echo '<span class="badge badge-danger">Habis</span>';
                                    } elseif ($row['stok'] <= $row['stok_minimum']) {
                                        echo '<span class="badge badge-warning">Minimal</span>';
                                    } else {
                                        echo '<span class="badge badge-success">Aman</span>';
                                    }
                                    ?>
                                </td>
                                <td>
                                    <?php 
                                    if ($row['tanggal_expired']) {
                                        $expired = strtotime($row['tanggal_expired']);
                                        $now = time();
                                        $days_left = ($expired - $now) / (60 * 60 * 24);
                                        
                                        if ($days_left < 0) {
                                            echo '<span class="badge badge-danger">Expired</span>';
                                        } elseif ($days_left <= 30) {
                                            echo '<span class="badge badge-warning">' . date('d/m/Y', $expired) . '</span>';
                                        } else {
                                            echo date('d/m/Y', $expired);
                                        }
                                    } else {
                                        echo '-';
                                    }
                                    ?>
                                </td>
                                <td><?php echo formatCurrency($row['harga_beli']); ?></td>
                                <td><?php echo formatCurrency($row['harga_jual']); ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                <div class="table-container" style="margin-top:20px;">
                    <div class="table-header"><h3 class="table-title">Riwayat Penyesuaian Stok</h3></div>
                    <table class="table">
                        <thead><tr><th>Tanggal</th><th>Barang</th><th>Perubahan</th><th>Alasan</th></tr></thead>
                        <tbody>
                        <?php
                        $historyQuery = $db->query("SELECT r.tanggal_perubahan, b.nama_barang, r.jumlah_perubahan, r.alasan
                            FROM riwayat_stok r JOIN barang b ON b.id = r.barang_id
                            ORDER BY r.tanggal_perubahan DESC LIMIT 50");
                        foreach ($historyQuery->fetchAll(PDO::FETCH_ASSOC) as $history):
                        ?>
                            <tr>
                                <td><?php echo date('d/m/Y H:i', strtotime($history['tanggal_perubahan'])); ?></td>
                                <td><?php echo htmlspecialchars($history['nama_barang']); ?></td>
                                <td><?php echo ($history['jumlah_perubahan'] > 0 ? '+' : '') . (int)$history['jumlah_perubahan']; ?></td>
                                <td><?php echo htmlspecialchars($history['alasan']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
