<?php
declare(strict_types=1);

require __DIR__ . '/materials.php';
require __DIR__ . '/excel.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Permissions-Policy: camera=(self), microphone=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' blob:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function queryText(string $key): string
{
    $value = $_GET[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function pageUrl(array $params): string
{
    return '?' . http_build_query(array_filter($params, static fn($value): bool => $value !== ''));
}

function icon(string $name): string
{
    $paths = [
        'logo' => '<path d="M12 2.5C8.8 7.6 5.5 11.2 5.5 15a6.5 6.5 0 1 0 13 0c0-3.8-3.3-7.4-6.5-12.5Z"/><path d="M9 15.5a3 3 0 0 0 3 3"/>',
        'search' => '<circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/>',
        'scan' => '<path d="M4 8V5a1 1 0 0 1 1-1h3m8 0h3a1 1 0 0 1 1 1v3m0 8v3a1 1 0 0 1-1 1h-3m-8 0H5a1 1 0 0 1-1-1v-3M8 8v8m4-8v8m4-8v8"/>',
        'upload' => '<path d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'download' => '<path d="M12 4v12m-4-4 4 4 4-4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
        'list' => '<rect x="4" y="5" width="16" height="14" rx="2"/><path d="M4 10h16m-11 0v9"/>',
        'chevron' => '<path d="m9 18 6-6-6-6"/>',
    ];
    return '<svg class="icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);
session_write_close();

try {
    $db = database();
} catch (Throwable $error) {
    error_log((string) $error);
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Không thể mở cơ sở dữ liệu SQLite. Kiểm tra cấu hình PHP và quyền ghi thư mục storage.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $submittedToken = $_POST['csrf'] ?? '';
        if (!is_string($submittedToken) || !hash_equals($csrf, $submittedToken)) {
            throw new DomainException('Phiên làm việc đã hết hạn. Vui lòng thử lại.');
        }
        $upload = $_FILES['workbook'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK) {
            throw new DomainException('Không nhận được tệp. Hãy kiểm tra dung lượng và chọn lại tệp Excel.');
        }
        if ($upload['size'] > 10 * 1024 * 1024 || strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new DomainException('Chọn tệp .xlsx có dung lượng tối đa 10 MB.');
        }
        [$records, $skipped] = workbookRows($upload['tmp_name']);
        if (!$records) {
            throw new DomainException('Tệp chưa có dòng dữ liệu chứa mã linh kiện hoặc LOT NO.');
        }
        $added = importMaterials($db, $records);
        $existing = count($records) - $added;
        $message = "Đã thêm $added dòng. $existing dòng đã có trong dữ liệu.";
        if ($skipped) {
            $message .= " Bỏ qua $skipped dòng thiếu cả mã linh kiện và LOT NO.";
        }
        $notice = ['success', $message];
    } catch (DomainException $error) {
        $notice = ['error', $error->getMessage()];
    } catch (Throwable $error) {
        error_log((string) $error);
        $notice = ['error', 'Không thể nhập tệp lúc này. Vui lòng thử lại.'];
    }
    session_start();
    $_SESSION['notice'] = $notice;
    session_write_close();
    header('Location: ./', true, 303);
    exit;
}

$keyword = mb_substr(queryText('q'), 0, 200);
$exact = $keyword !== '' && queryText('exact') === '1';
$context = ['q' => $keyword, 'exact' => $exact ? '1' : ''];
[$where, $params] = materialFilter($keyword, $exact);
$selection = 'SELECT ' . implode(', ', array_keys(FIELDS)) . " FROM materials $where ORDER BY rowid DESC";

if (queryText('export') === '1') {
    $statement = $db->prepare($selection);
    $statement->execute($params);
    sendWorkbook($statement);
    exit;
}

$statement = $db->prepare("SELECT COUNT(*) FROM materials $where");
$statement->execute($params);
$total = (int) $statement->fetchColumn();
$pageSize = 15;
$pageCount = max(1, (int) ceil($total / $pageSize));
$page = max(1, min($pageCount, (int) queryText('page')));
$offset = ($page - 1) * $pageSize;
$statement = $db->prepare("$selection LIMIT $pageSize OFFSET $offset");
$statement->execute($params);
$materials = $statement->fetchAll();
$formattedTotal = number_format($total, 0, ',', '.');
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7f5">
    <title>Tra cứu độ nhớt NVL</title>
    <link rel="stylesheet" href="style.css">
    <script src="app.js" defer></script>
</head>
<body>
    <header class="topbar">
        <div class="shell topbar-inner">
            <a href="./" class="brand">
                <span class="brand-mark"><?= icon('logo') ?></span>
                <span>Độ nhớt NVL</span>
            </a>
            <a href="#import-file" class="button button-outline" id="open-import"><?= icon('upload') ?> Nhập Excel</a>
        </div>
    </header>
    <main class="shell workspace">
        <section class="lookup" aria-labelledby="lookup-title">
            <div class="lookup-copy">
                <h1 id="lookup-title">Tra cứu độ nhớt <span>nguyên vật liệu</span></h1>
                <p>Tìm theo mã linh kiện hoặc LOT NO để xem thông tin từng lô.</p>
            </div>
            <form class="lookup-form" method="get" action="./" id="lookup-form">
                <label for="keyword">Mã linh kiện hoặc LOT NO</label>
                <div class="lookup-controls">
                    <div class="search-input">
                        <?= icon('search') ?>
                        <input id="keyword" name="q" type="search" maxlength="200" autocomplete="off" autocapitalize="off"
                            enterkeyhint="search" placeholder="Nhập hoặc quét mã" value="<?= h($keyword) ?>">
                        <input id="exact" name="exact" type="hidden" value="<?= $exact ? '1' : '' ?>">
                    </div>
                    <button class="button button-search" type="submit">Tra cứu</button>
                    <button class="button button-scan" type="button" id="open-scan"><?= icon('scan') ?> Quét mã</button>
                </div>
            </form>
        </section>

        <?php if ($notice): ?>
            <p class="notice <?= h($notice[0]) ?>" role="status"><?= h($notice[1]) ?></p>
        <?php endif; ?>

        <section class="results" aria-labelledby="results-title">
            <div class="results-header">
                <div>
                    <h2 id="results-title"><?= $keyword === '' ? 'Danh sách nguyên vật liệu' : 'Kết quả tra cứu' ?></h2>
                    <p><?= h($formattedTotal) ?> dòng<?php if ($keyword !== ''): ?> cho <strong>“<?= h($keyword) ?>”</strong> <a href="./">Xóa bộ lọc</a><?php endif; ?></p>
                </div>
                <a class="button button-outline" href="<?= h(pageUrl($context + ['export' => '1'])) ?>"><?= icon('download') ?> Xuất Excel</a>
            </div>

            <?php if ($materials): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <?php foreach (FIELDS as $key => $label): ?>
                                    <th scope="col" class="field-<?= h($key) ?>"><?= h($label) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($materials as $material): ?>
                                <tr>
                                    <?php foreach ($material as $key => $value): ?>
                                        <td class="field-<?= h($key) ?>">
                                            <span class="mobile-label" aria-hidden="true"><?= h(FIELDS[$key]) ?></span>
                                            <span class="<?= $value === '' ? 'empty-value' : 'value' ?>"><?= $value === '' ? '—' : h($value) ?></span>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="results-footer">
                    <span>Dòng <?= number_format($offset + 1, 0, ',', '.') ?>–<?= number_format($offset + count($materials), 0, ',', '.') ?> / <?= h($formattedTotal) ?></span>
                    <?php if ($pageCount > 1): ?>
                        <nav class="pagination" aria-label="Phân trang">
                            <?php if ($page > 1): ?>
                                <a class="button page-button previous" href="<?= h(pageUrl($context + ['page' => $page - 1])) ?>" aria-label="Trang trước"><?= icon('chevron') ?></a>
                            <?php endif; ?>
                            <span>Trang <?= $page ?> / <?= $pageCount ?></span>
                            <?php if ($page < $pageCount): ?>
                                <a class="button page-button" href="<?= h(pageUrl($context + ['page' => $page + 1])) ?>" aria-label="Trang sau"><?= icon('chevron') ?></a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <?= icon($keyword === '' ? 'list' : 'search') ?>
                    <strong><?= $keyword === '' ? 'Chưa có dữ liệu' : 'Không tìm thấy mã phù hợp' ?></strong>
                    <p><?= $keyword === '' ? 'Nhập tệp Excel để thêm dữ liệu nguyên vật liệu.' : 'Kiểm tra mã linh kiện, LOT NO hoặc thử tra cứu một phần mã.' ?></p>
                    <?php if ($exact): ?>
                        <a class="button button-outline" href="<?= h(pageUrl(['q' => $keyword])) ?>">Tìm theo một phần mã</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

        <dialog id="scan-dialog" aria-labelledby="scan-title">
            <div class="dialog-title">
                <h2 id="scan-title">Quét mã</h2>
                <form method="dialog"><button class="icon-button" aria-label="Đóng"><?= icon('close') ?></button></form>
            </div>
            <p id="scan-status" role="status">Đưa mã vạch hoặc mã QR vào giữa khung hình.</p>
            <div class="video-frame" hidden>
                <video id="scan-video" autoplay playsinline muted></video>
                <div class="scan-target" aria-hidden="true"></div>
            </div>
            <label class="file-label" for="scan-image">Hoặc chọn ảnh có mã</label>
            <input type="file" id="scan-image" accept="image/*">
        </dialog>

        <section class="upload-panel" id="import-file" aria-labelledby="import-title">
            <div class="dialog-title">
                <h2 id="import-title">Nhập dữ liệu Excel</h2>
                <button class="icon-button" id="close-import" type="button" aria-label="Đóng" hidden><?= icon('close') ?></button>
            </div>
            <p>Chọn tệp .xlsx có đủ tám cột theo mẫu. Các dòng đã nhập sẽ được nhận diện khi tải lại cùng tệp.</p>
            <form action="./" method="post" enctype="multipart/form-data" class="import-form">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <label class="file-label" for="workbook">Tệp dữ liệu Excel</label>
                <input type="file" id="workbook" name="workbook" accept=".xlsx" required>
                <button class="button button-primary" type="submit"><?= icon('upload') ?> Nhập dữ liệu</button>
            </form>
        </section>
        <dialog id="import-dialog" aria-labelledby="import-title"></dialog>
    </main>
</body>
</html>
