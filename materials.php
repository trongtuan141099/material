<?php
declare(strict_types=1);

const FIELDS = [
    'received' => 'Ngày nhập kho',
    'category' => 'Chủng loại',
    'code' => 'MÃ LINH KIỆN',
    'lot' => 'LOT NO',
    'viscosity' => 'ĐỘ NHỚT',
    'yi' => 'YI',
    'note' => 'GHI CHÚ',
    'quantity' => 'SỐ LƯỢNG',
];

function database(): PDO
{
    $db = new PDO('sqlite:' . __DIR__ . '/storage/materials.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec("CREATE TABLE IF NOT EXISTS materials (
        received TEXT NOT NULL, category TEXT NOT NULL, code TEXT NOT NULL COLLATE NOCASE,
        lot TEXT NOT NULL COLLATE NOCASE, viscosity TEXT NOT NULL,
        yi TEXT NOT NULL, note TEXT NOT NULL, quantity TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS materials_code ON materials(code);
    CREATE INDEX IF NOT EXISTS materials_lot ON materials(lot)");
    return $db;
}

function materialFilter(string $keyword, bool $exact): array
{
    if ($keyword === '') {
        return ['', []];
    }
    if ($exact) {
        return ['WHERE code = ? OR lot = ?', [$keyword, $keyword]];
    }
    $pattern = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    return ["WHERE code LIKE ? ESCAPE '!' OR lot LIKE ? ESCAPE '!'", [$pattern, $pattern]];
}

function importMaterials(PDO $db, array $rows): int
{
    // Lock before counting so concurrent imports cannot add the same rows twice.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $columns = implode(', ', array_keys(FIELDS));
        $available = [];
        foreach ($db->query("SELECT $columns FROM materials") as $row) {
            $key = serialize(array_values($row));
            $available[$key] = ($available[$key] ?? 0) + 1;
        }
        $insert = $db->prepare("INSERT INTO materials ($columns) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $added = 0;
        foreach ($rows as $row) {
            $key = serialize($row);
            if (!empty($available[$key])) {
                --$available[$key];
                continue;
            }
            $insert->execute($row);
            ++$added;
        }
        $db->exec('COMMIT');
        return $added;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
