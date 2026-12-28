<?php
declare(strict_types=1);

require __DIR__ . '/materials.php';
require __DIR__ . '/excel.php';

header('Cache-Control: no-store, no-transform');
header('X-Content-Type-Options: nosniff');

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

try {
    switch ($_GET['file'] ?? '') {
        case 'template':
            sendWorkbook([], 'mau-nhap-do-nhot-nvl.xlsx');
            break;
        case 'data':
            $query = $_GET['q'] ?? '';
            $keyword = is_string($query) ? mb_substr(trim($query), 0, 200) : '';
            $exact = $keyword !== '' && ($_GET['exact'] ?? '') === '1';
            $includeUsed = ($_GET['used'] ?? '') === '1';
            [$where, $params] = materialFilter($keyword, $exact, $includeUsed);
            $db = database();
            $columns = implode(', ', array_keys(FIELDS));
            $rows = $db->prepare("SELECT $columns FROM materials $where ORDER BY rowid DESC");
            $rows->execute($params);
            sendWorkbook($rows);
            break;
        default:
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Không tìm thấy tệp Excel được yêu cầu.';
    }
} catch (Throwable $error) {
    error_log((string) $error);
    if (!headers_sent()) {
        header_remove('Content-Disposition');
        header_remove('Content-Length');
        header('Content-Type: text/plain; charset=UTF-8');
        http_response_code(500);
        echo $error instanceof DomainException ? $error->getMessage() : 'Không thể tạo tệp Excel lúc này. Hãy kiểm tra nhật ký lỗi PHP trên host.';
    }
}
