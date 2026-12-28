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

$keyword = mb_substr(queryText('q'), 0, 200);
$exact = $keyword !== '' && queryText('exact') === '1';
$includeUsed = queryText('used') === '1';
$showUsed = ['used' => $includeUsed ? '1' : ''];
$context = ['q' => $keyword, 'exact' => $exact ? '1' : ''] + $showUsed;
$fragment = queryText('fragment') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && (queryText('template') === '1' || queryText('export') === '1')) {
    $template = queryText('template') === '1';
    $downloadParams = $template ? ['file' => 'template'] : ['file' => 'data'] + $context;
    header('Location: ./download.php' . pageUrl($downloadParams), true, 302);
    exit;
}

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
$notice = $_SESSION['notice'] ?? null;
$manualValues = $_SESSION['manual_values'] ?? [];
if (!$fragment) {
    unset($_SESSION['notice'], $_SESSION['manual_values']);
}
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
    $action = $_POST['action'] ?? 'import';
    $updatingStatus = $action === 'hide' || $action === 'restore';
    $returnTo = $updatingStatus ? pageUrl($context + ['page' => queryText('page')]) : '';
    try {
        if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new DomainException('Host không nhận được dữ liệu tải lên. Hãy kiểm tra giới hạn post_max_size của PHP.');
        }
        $submittedToken = $_POST['csrf'] ?? '';
        if (!is_string($submittedToken) || !hash_equals($csrf, $submittedToken)) {
            throw new DomainException('Phiên làm việc đã hết hạn. Vui lòng thử lại.');
        }
        if ($updatingStatus) {
            if ($action === 'hide' && ($_POST['confirmed'] ?? '') !== '1') {
                throw new DomainException('Hãy xác nhận trước khi đánh dấu lô đã dùng hết.');
            }
            $isGroup = ($_POST['scope'] ?? '') === 'lvf' && $keyword !== '';
            $ids = $_POST['ids'] ?? [$_POST['id'] ?? ''];
            if (!$isGroup) {
                if (!is_array($ids) || !$ids || count($ids) > 500) {
                    throw new DomainException('Chọn từ 1 đến 500 lô cần cập nhật.');
                }
                $ids = filter_var_array($ids, FILTER_VALIDATE_INT, false);
                if (array_filter($ids, static fn($id): bool => !is_int($id) || $id < 1)) {
                    throw new DomainException('Danh sách lô cần cập nhật không hợp lệ.');
                }
            }
            $changed = setMaterialUsed($db, $action === 'hide' ? 1 : 0, $isGroup ? $keyword : '', $isGroup ? [] : $ids);
            $message = match (true) {
                $changed === 0 => 'Không có dòng nào cần cập nhật.',
                $action === 'hide' => "Đã ẩn $changed dòng thuộc các lô đã dùng hết.",
                default => 'Đã khôi phục hiển thị lô.',
            };
        } elseif ($action === 'add') {
            $manualValues = [];
            foreach (FIELDS as $key => $label) {
                $value = $_POST[$key] ?? '';
                $manualValues[$key] = is_string($value) ? trim($value) : '';
            }
            $record = manualMaterial($manualValues);
            $added = importMaterials($db, [array_values($record)]);
            $message = $added ? 'Đã lưu lô mới.' : 'Dòng dữ liệu này đã có.';
            $status = $db->prepare('SELECT used FROM materials WHERE lvf = ? AND lot = ? LIMIT 1');
            $status->execute([$record['lvf'], $record['lot']]);
            $returnTo = pageUrl(['q' => $record['lot'], 'exact' => '1', 'used' => $status->fetchColumn() ? '1' : '']);
            $manualValues = [];
        } else {
            $upload = $_FILES['workbook'] ?? null;
            $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new DomainException(match ($uploadError) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Tệp vượt giới hạn tải lên. Hãy kiểm tra upload_max_filesize của PHP.',
                    UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'PHP không ghi được tệp tải lên. Hãy kiểm tra upload_tmp_dir và quyền ghi trên host.',
                    UPLOAD_ERR_PARTIAL => 'Tệp chưa tải lên hoàn tất. Vui lòng chọn lại tệp.',
                    default => 'Không nhận được tệp Excel. Vui lòng chọn tệp và thử lại.',
                });
            }
            if ($upload['size'] > 10 * 1024 * 1024 || strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
                throw new DomainException('Chọn tệp .xlsx có dung lượng tối đa 10 MB.');
            }
            [$records, $skipped] = workbookRows($upload['tmp_name']);
            if (!$records) {
                throw new DomainException('Tệp chưa có dòng dữ liệu chứa LVF hoặc LOT NO.');
            }
            $added = importMaterials($db, $records);
            $existing = count($records) - $added;
            $message = "Đã thêm $added dòng. $existing dòng đã có trong dữ liệu.";
            if ($skipped) {
                $message .= " Bỏ qua $skipped dòng thiếu cả LVF và LOT NO.";
            }
        }
        $notice = ['success', $message];
    } catch (DomainException $error) {
        if ($error->getPrevious()) {
            error_log((string) $error);
        }
        $notice = ['error', $error->getMessage()];
    } catch (PDOException $error) {
        error_log((string) $error);
        $sqliteCode = ((int) ($error->errorInfo[1] ?? 0)) & 0xff;
        $notice = ['error', match ($sqliteCode) {
            5, 6 => 'SQLite đang được cập nhật. Vui lòng thử lại sau.',
            8, 10, 13, 14 => 'SQLite không ghi được dữ liệu. Hãy kiểm tra quyền ghi của PHP với thư mục storage, tệp SQLite và dung lượng trên host.',
            default => 'Không thể lưu vào SQLite. Hãy kiểm tra nhật ký lỗi PHP trên host.',
        }];
    } catch (Throwable $error) {
        error_log((string) $error);
        $notice = ['error', 'Không thể lưu thay đổi lúc này. Vui lòng thử lại.'];
    }
    session_start();
    $_SESSION['notice'] = $notice;
    if ($action === 'add' && $notice[0] === 'error') {
        $_SESSION['manual_values'] = $manualValues;
        $returnTo = pageUrl($context + ['entry' => '1']);
    }
    session_write_close();
    header('Location: ./' . $returnTo, true, 303);
    exit;
}

[$where, $params] = materialFilter($keyword, $exact, $includeUsed);
$columns = implode(', ', array_keys(FIELDS));
$order = 'ORDER BY rowid DESC';

$statement = $db->prepare("SELECT COUNT(*) FROM materials $where");
$statement->execute($params);
$total = (int) $statement->fetchColumn();
$pageSize = 15;
$pageCount = max(1, (int) ceil($total / $pageSize));
$page = max(1, min($pageCount, (int) queryText('page')));
$offset = ($page - 1) * $pageSize;
$statement = $db->prepare("SELECT rowid AS id, used, $columns FROM materials $where $order LIMIT $pageSize OFFSET $offset");
$statement->execute($params);
$materials = $statement->fetchAll();
$formattedTotal = number_format($total, 0, ',', '.');
$lvfStatusCounts = [];
if ($keyword !== '') {
    $statement = $db->prepare('SELECT used, COUNT(*) FROM materials WHERE lvf = ? GROUP BY used');
    $statement->execute([$keyword]);
    $lvfStatusCounts = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}
if ($fragment) {
    require __DIR__ . '/results.php';
    exit;
}
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7f5">
    <title>Tra cứu độ nhớt NVL</title>
    <link rel="stylesheet" href="style.css?v=<?= (int) filemtime(__DIR__ . '/style.css') ?>">
    <script src="app.js?v=<?= (int) filemtime(__DIR__ . '/app.js') ?>" defer></script>
</head>
<body>
    <header class="topbar">
        <div class="shell topbar-inner">
            <a href="./" class="brand">
                <span class="brand-mark"><?= icon('logo') ?></span>
                <span>Độ nhớt NVL</span>
            </a>
            <a href="#entry-panel" class="button button-outline" id="open-import">Thêm dữ liệu</a>
        </div>
    </header>
    <main class="shell workspace">
        <section class="lookup" aria-labelledby="lookup-title">
            <h1 id="lookup-title">Tra cứu độ nhớt</h1>
            <form class="lookup-form" method="get" action="./" id="lookup-form">
                <label class="visually-hidden" for="keyword">LOT NO hoặc LVF</label>
                <div class="lookup-controls">
                    <div class="search-input">
                        <?= icon('search') ?>
                        <input id="keyword" name="q" type="search" maxlength="200" autocomplete="off" autocapitalize="off"
                            spellcheck="false" enterkeyhint="search" placeholder="Nhập LOT NO hoặc LVF" value="<?= h($keyword) ?>">
                        <input id="exact" name="exact" type="hidden" value="<?= $exact ? '1' : '' ?>">
                        <input id="used" name="used" type="hidden" value="<?= $includeUsed ? '1' : '' ?>">
                    </div>
                    <button id="submit-search" class="button button-outline" type="submit">Tra cứu</button>
                    <button class="button button-scan" type="button" id="open-scan"><?= icon('scan') ?> Quét mã</button>
                </div>
            </form>
        </section>

        <?php if ($notice && queryText('entry') !== '1'): ?>
            <p class="notice <?= h($notice[0]) ?>" role="status"><?= h($notice[1]) ?></p>
        <?php endif; ?>
        <p class="notice error" id="search-error" role="status" hidden>Không thể tải kết quả. <button type="button" id="retry-search">Thử lại</button></p>

        <div id="results-container" aria-live="polite">
            <?php require __DIR__ . "/results.php"; ?>
        </div>

        <dialog id="confirm-used" aria-labelledby="confirm-used-title" aria-describedby="confirm-used-description">
            <form method="dialog">
                <h2 id="confirm-used-title">Đánh dấu đã dùng hết?</h2>
                <p id="confirm-used-description"></p>
                <div class="dialog-actions">
                    <button class="button button-outline" value="cancel" autofocus>Hủy</button>
                    <button class="button button-primary" value="confirm">Xác nhận</button>
                </div>
            </form>
        </dialog>

        <dialog id="scan-dialog" aria-labelledby="scan-title">
            <div class="dialog-title">
                <h2 id="scan-title">Quét mã</h2>
                <form method="dialog"><button class="icon-button" aria-label="Đóng"><?= icon('close') ?></button></form>
            </div>
            <p id="scan-status" role="status">Đưa mã vạch vào khung. Kết quả sẽ tự hiển thị.</p>
            <div class="video-frame" hidden>
                <video id="scan-video" autoplay playsinline muted></video>
                <div class="scan-target" aria-hidden="true"></div>
            </div>
            <div class="scan-actions">
                <button class="button button-outline" id="scan-retry" type="button" hidden>Mở lại camera</button>
                <button class="button button-outline" id="scan-torch" type="button" aria-pressed="false" hidden>Bật đèn</button>
                <label class="button button-outline scan-file scan-capture">Chụp mã <input type="file" id="scan-capture" accept="image/*" capture="environment"></label>
                <label class="button button-outline scan-file">Chọn ảnh <input type="file" id="scan-image" accept="image/*"></label>
            </div>
        </dialog>

        <section class="upload-panel" id="entry-panel" aria-labelledby="import-title">
            <div class="dialog-title">
                <h2 id="import-title">Thêm dữ liệu</h2>
                <button class="icon-button" id="close-import" type="button" aria-label="Đóng" hidden><?= icon('close') ?></button>
            </div>
            <?php if ($notice && queryText('entry') === '1'): ?>
                <p class="notice error" role="alert"><?= h($notice[1]) ?></p>
            <?php endif; ?>
            <form action="<?= h(pageUrl($context)) ?>" method="post" class="entry-form" id="entry-form">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <?php foreach (['lot', 'viscosity', 'lvf', 'category', 'received', 'quantity'] as $key): ?>
                    <?php $required = in_array($key, ['lot', 'viscosity'], true); ?>
                    <label for="entry-<?= $key ?>"><?= h(FIELDS[$key]) ?><?= $required ? ' *' : '' ?>
                        <input id="entry-<?= $key ?>" name="<?= $key ?>" type="<?= $key === 'received' ? 'date' : 'text' ?>"
                            value="<?= h($manualValues[$key] ?? '') ?>" maxlength="200" <?= $required ? 'required' : '' ?>
                            <?= $key === 'quantity' ? 'inputmode="decimal"' : '' ?> autocomplete="off">
                    </label>
                <?php endforeach; ?>
            </form>
            <details class="excel-options">
                <summary>Nhập từ Excel</summary>
                <p>Điền dữ liệu dưới hàng tiêu đề của file mẫu.</p>
                <div class="excel-downloads">
                    <a class="button button-outline" href="./download.php?file=template"><?= icon('download') ?> Tải file mẫu Excel</a>
                    <a class="button button-outline" href="./download.php?file=data"><?= icon('download') ?> Tải dữ liệu Excel</a>
                </div>
                <form action="./" method="post" enctype="multipart/form-data" class="import-form">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <label class="file-label" for="workbook">Tệp dữ liệu .xlsx</label>
                    <input type="file" id="workbook" name="workbook" accept=".xlsx" required>
                    <button class="button button-primary" name="action" value="import"><?= icon('upload') ?> Nhập Excel</button>
                </form>
            </details>
            <div class="entry-actions">
                <span>* Bắt buộc</span>
                <button class="button button-primary" form="entry-form" name="action" value="add">Lưu lô</button>
            </div>
        </section>
        <dialog class="entry-drawer" id="import-dialog" aria-labelledby="import-title"></dialog>
    </main>
</body>
</html>
