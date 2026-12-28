<?php
declare(strict_types=1);

const FIELDS = [
    'received' => 'Ngày nhập kho',
    'category' => 'Chủng loại',
    'lvf' => 'LVF',
    'lot' => 'LOT NO',
    'viscosity' => 'ĐỘ NHỚT',
    'quantity' => 'SỐ LƯỢNG',
];

const LEGACY_FIELDS = [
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
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version === 0) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
                migrateMaterials($db);
                $db->exec('PRAGMA user_version = 1');
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    return $db;
}

function migrateMaterials(PDO $db): void
{
    $legacy = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'materials'")->fetchColumn();
    if ($legacy) {
        $db->exec('ALTER TABLE materials RENAME TO materials_before_lvf');
    }
    $db->exec("CREATE TABLE materials (
        received TEXT NOT NULL, category TEXT NOT NULL, lvf TEXT NOT NULL COLLATE NOCASE,
        lot TEXT NOT NULL COLLATE NOCASE, viscosity TEXT NOT NULL, quantity TEXT NOT NULL,
        used INTEGER NOT NULL DEFAULT 0 CHECK (used IN (0, 1))
    );
    CREATE INDEX materials_lvf_lookup ON materials(lvf);
    CREATE INDEX materials_lot_lookup ON materials(lot, lvf);
    CREATE INDEX materials_used ON materials(used)");
    if (!$legacy) {
        return;
    }

    $matches = [];
    $source = __DIR__ . '/DO NHOT NVL.xlsx';
    if (is_readable($source)) {
        [$rows] = workbookRows($source, LEGACY_FIELDS + ['lvf' => FIELDS['lvf']]);
        foreach ($rows as $row) {
            $lvf = array_pop($row);
            $matches[serialize($row)][] = $lvf;
        }
    }
    $columns = implode(', ', array_keys(LEGACY_FIELDS));
    $insert = $db->prepare('INSERT INTO materials (received, category, lvf, lot, viscosity, quantity) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($db->query("SELECT $columns FROM materials_before_lvf ORDER BY rowid") as $row) {
        $key = serialize(array_values($row));
        $lvf = isset($matches[$key]) ? (array_shift($matches[$key]) ?? '') : '';
        $insert->execute([$row['received'], $row['category'], $lvf, $row['lot'], $row['viscosity'], $row['quantity']]);
    }
}

function materialFilter(string $keyword, bool $exact, bool $includeUsed): array
{
    $conditions = $includeUsed ? [] : ['used = 0'];
    if ($keyword === '') {
        return [$conditions ? 'WHERE used = 0' : '', []];
    }
    if ($exact) {
        $conditions[] = 'rowid IN (SELECT rowid FROM materials WHERE lot = ? UNION SELECT rowid FROM materials WHERE lvf = ?)';
        return ['WHERE ' . implode(' AND ', $conditions), [$keyword, $keyword]];
    }
    $pattern = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $conditions[] = "(lvf LIKE ? ESCAPE '!' OR lot LIKE ? ESCAPE '!')";
    return ['WHERE ' . implode(' AND ', $conditions), [$pattern, $pattern]];
}

function setMaterialUsed(PDO $db, int $used, string $lvf, array $ids): int
{
    if ($lvf !== '') {
        $statement = $db->prepare('UPDATE materials SET used = ? WHERE used <> ? AND lvf = ?');
        $statement->execute([$used, $used, $lvf]);
    } else {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $db->prepare("UPDATE materials SET used = ? WHERE used <> ? AND (lot, lvf) IN
            (SELECT lot, lvf FROM materials WHERE rowid IN ($placeholders))");
        $statement->execute([$used, $used, ...array_values($ids)]);
    }
    return $statement->rowCount();
}

function manualMaterial(array $record): array
{
    if ($record['lot'] === '' || $record['viscosity'] === '') {
        throw new DomainException('Nhập LOT NO và độ nhớt.');
    }
    foreach ($record as $key => $value) {
        if (mb_strlen($value) > 200) {
            throw new DomainException(FIELDS[$key] . ' tối đa 200 ký tự.');
        }
    }
    if ($record['received'] !== '') {
        $date = excelDate($record['received'], false, false);
        if ($date === $record['received'] || !preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $date)) {
            throw new DomainException('Ngày nhập kho không hợp lệ.');
        }
        $record['received'] = $date;
    }
    if ($record['quantity'] !== '') {
        $quantity = str_replace(',', '.', $record['quantity']);
        if (!preg_match('/^\d+(?:\.\d+)?$/D', $quantity) || !is_finite((float) $quantity)) {
            throw new DomainException('Số lượng phải là số không âm. Ví dụ 12,5.');
        }
        $record['quantity'] = sprintf('%.15H', (float) $quantity);
    }
    return $record;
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
        $insert = $db->prepare("INSERT INTO materials ($columns, used)
            VALUES (?, ?, ?, ?, ?, ?, EXISTS (SELECT 1 FROM materials WHERE lvf = ? AND lot = ? AND used = 1))");
        $added = 0;
        foreach ($rows as $row) {
            $key = serialize($row);
            if (!empty($available[$key])) {
                --$available[$key];
                continue;
            }
            $insert->execute([...$row, $row[2], $row[3]]);
            ++$added;
        }
        $db->exec('COMMIT');
        return $added;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
