<?php
declare(strict_types=1);

const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

function workbookPart(ZipArchive $zip, string $name, bool $optional = false): ?SimpleXMLElement
{
    $part = $zip->statName($name);
    if ($part === false && $optional) {
        return null;
    }
    if ($part === false || $part['size'] > 32 * 1024 * 1024) {
        throw new DomainException('Tệp Excel thiếu dữ liệu hoặc có trang tính quá lớn.');
    }
    $contents = $zip->getFromName($name);
    $xml = $contents === false ? false : @simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET);
    if ($xml === false) {
        throw new DomainException('Không đọc được cấu trúc tệp Excel.');
    }
    return $xml;
}

function excelText(SimpleXMLElement $node): string
{
    $text = (string) $node->t;
    foreach ($node->r as $run) {
        $text .= (string) $run->t;
    }
    return preg_replace_callback('/_x([0-9a-fA-F]{4})_/', static function (array $match): string {
        $value = hexdec($match[1]);
        return $value >= 32 && ($value < 0xD800 || $value > 0xDFFF)
            ? mb_chr($value, 'UTF-8') : $match[0];
    }, $text);
}

function excelDate(string $value, bool $isSerial, bool $date1904): string
{
    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(?:T.*)?$/D', $value, $parts)) {
        [, $year, $month, $day] = $parts;
    } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/D', $value, $parts)) {
        [, $day, $month, $year] = $parts;
    } elseif ($isSerial && is_numeric($value) && $value >= 0 && $value <= 2957003) {
        $days = (int) $value;
        $base = $date1904 ? '1904-01-01' : ($days < 60 ? '1899-12-31' : '1899-12-30');
        return (new DateTimeImmutable($base))->modify("+$days days")->format('d/m/Y');
    } else {
        return $value;
    }
    return checkdate((int) $month, (int) $day, (int) $year)
        ? sprintf('%02d/%02d/%04d', $day, $month, $year) : $value;
}

function workbookRows(string $path, array $fields = FIELDS): array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new DomainException('Chọn tệp Excel .xlsx hợp lệ.');
    }
    try {
        $book = workbookPart($zip, 'xl/workbook.xml');
        $rels = workbookPart($zip, 'xl/_rels/workbook.xml.rels');
        $sheets = [];
        foreach ($rels->Relationship as $rel) {
            $target = (string) $rel['Target'];
            if (str_ends_with((string) $rel['Type'], '/worksheet') && (string) $rel['TargetMode'] !== 'External') {
                $sheets[(string) $rel['Id']] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            }
        }
        $strings = [];
        $shared = workbookPart($zip, 'xl/sharedStrings.xml', true);
        if ($shared !== null) {
            foreach ($shared->si as $item) {
                $strings[] = excelText($item);
            }
        }
        $formats = [];
        $styles = [];
        $styleBook = workbookPart($zip, 'xl/styles.xml', true);
        if ($styleBook !== null) {
            foreach (($styleBook->numFmts->numFmt ?? []) as $format) {
                $formats[(int) $format['numFmtId']] = (string) $format['formatCode'];
            }
            foreach ($styleBook->cellXfs->xf as $style) {
                $styles[] = (int) $style['numFmtId'];
            }
        }
        $targets = [];
        foreach ($book->sheets->sheet as $sheet) {
            $id = (string) $sheet->attributes(REL_NS)['id'];
            if (isset($sheets[$id])) {
                if (mb_strtoupper(trim((string) $sheet['name'])) === 'DOT NHOT NVL') {
                    array_unshift($targets, $sheets[$id]);
                } else {
                    $targets[] = $sheets[$id];
                }
            }
        }
        $date1904 = in_array((string) $book->workbookPr['date1904'], ['true', '1'], true);
        foreach ($targets as $target) {
            $sheet = workbookPart($zip, $target);
            $result = readMaterialSheet($sheet, $strings, $styles, $formats, $date1904, $fields);
            if ($result !== null) {
                return $result;
            }
        }
        throw new DomainException('Không tìm thấy trang tính có đủ tiêu đề theo mẫu.');
    } finally {
        $zip->close();
    }
}

function headerKey(string $value): string
{
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $value)));
}

function readMaterialSheet(SimpleXMLElement $sheet, array $strings, array $styles, array $formats, bool $date1904, array $fields): ?array
{
    $headers = array_map('headerKey', $fields);
    $columns = [];
    $rows = [];
    $skipped = 0;
    $merges = [];
    foreach (($sheet->mergeCells->mergeCell ?? []) as $merge) {
        if (preg_match('/^([A-Z]+)(\d+):\1(\d+)$/D', (string) $merge['ref'], $parts)) {
            $merges[$parts[1]][(int) $parts[2]] = (int) $parts[3];
        }
    }
    $mergedCategory = '';
    $categoryEnd = 0;
    foreach ($sheet->sheetData->row as $row) {
        $cells = [];
        $number = (int) $row['r'];
        foreach ($row->c as $cell) {
            $column = rtrim((string) $cell['r'], '0123456789');
            if ($columns && !in_array($column, $columns, true)) {
                continue;
            }
            $type = (string) $cell['t'];
            $raw = (string) $cell->v;
            $value = match ($type) {
                's' => $strings[(int) $raw] ?? '',
                'inlineStr' => excelText($cell->is),
                default => $raw,
            };
            if ($columns) {
                $style = $styles[(int) $cell['s']] ?? 0;
                $format = $formats[$style] ?? ($style === 1 ? '0' : '');
                $numeric = ($type === '' || $type === 'n') && is_numeric($raw);
                if ($column === $columns['received']) {
                    $dateStyle = in_array($style, [14, 15, 16, 17, 22, 27, 28, 29, 30, 31, 34, 35, 36, 50, 51, 52, 53, 54, 57, 58], true)
                        || preg_match('/[dy]/i', preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/', '', $format));
                    $value = excelDate(trim($value), $numeric && $dateStyle, $date1904);
                }
                if ($numeric && in_array($column, [$columns['lvf'], $columns['lot'], $columns['code'] ?? null], true)
                    && ctype_digit($value) && preg_match('/^0{2,}$/D', $format)) {
                    $value = str_pad($value, strlen($format), '0', STR_PAD_LEFT);
                }
                if ($numeric && in_array($column, [$columns['viscosity'], $columns['quantity'], $columns['yi'] ?? null], true)
                    && is_finite((float) $raw)) {
                    // Excel displays at most 15 significant digits.
                    $value = sprintf('%.15H', (float) $raw);
                }
            }
            $cells[$column] = trim($value);
        }
        if (!$columns) {
            $normalized = array_map('headerKey', $cells);
            $matches = [];
            foreach ($headers as $key => $header) {
                $matches[$key] = array_search($header, $normalized, true);
            }
            if (!in_array(false, $matches, true)) {
                $columns = $matches;
            }
            continue;
        }
        $categoryColumn = $columns['category'];
        if (isset($merges[$categoryColumn][$number])) {
            $mergedCategory = $cells[$categoryColumn] ?? '';
            $categoryEnd = $merges[$categoryColumn][$number];
        }
        $values = array_map(static fn(string $column): string => $cells[$column] ?? '', $columns);
        if ($values['lot'] === '' && ($values['code'] ?? $values['lvf']) === '') {
            $skipped += (int) (bool) array_filter($values, static fn(string $value): bool => $value !== '');
            continue;
        }
        if ($values['category'] === '' && $number <= $categoryEnd) {
            $values['category'] = $mergedCategory;
        }
        $rows[] = array_values($values);
        if (count($rows) > 100000) {
            throw new DomainException('Mỗi tệp được nhập tối đa 100.000 dòng.');
        }
    }
    return $columns ? [$rows, $skipped] : null;
}

function sendWorkbook(iterable $rows, string $filename = 'do-nhot-nvl.xlsx'): void
{
    $file = @tempnam(sys_get_temp_dir(), 'viscosity_');
    if ($file === false) {
        throw new RuntimeException('Cannot create export file.');
    }
    try {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create Excel archive.');
        }
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="' . PACKAGE_REL_NS . '">'
            . '<Relationship Id="rId1" Type="' . REL_NS . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="' . SHEET_NS . '" xmlns:r="' . REL_NS . '">'
            . '<sheets><sheet name="DOT NHOT NVL" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="' . PACKAGE_REL_NS . '">'
            . '<Relationship Id="rId1" Type="' . REL_NS . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $sheet = new XMLWriter();
        $sheet->openMemory();
        $sheet->startDocument('1.0', 'UTF-8');
        $sheet->startElementNS(null, 'worksheet', SHEET_NS);
        $sheet->startElement('sheetData');
        $number = 1;
        writeExcelRow($sheet, FIELDS, $number++);
        foreach ($rows as $row) {
            writeExcelRow($sheet, $row, $number++);
        }
        $sheet->endDocument();
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet->outputMemory());
        if (!@$zip->close()) {
            throw new RuntimeException('Cannot save Excel archive.');
        }
        $download = @fopen($file, 'rb');
        if ($download === false) {
            throw new RuntimeException('Cannot read the Excel archive.');
        }
        $size = fstat($download)['size'] ?? 0;
        if ($size === 0) {
            fclose($download);
            throw new RuntimeException('The Excel archive is empty.');
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . $size);
        fpassthru($download);
        fclose($download);
    } finally {
        unlink($file);
    }
}

function writeExcelRow(XMLWriter $sheet, array $row, int $number): void
{
    $sheet->startElement('row');
    $sheet->writeAttribute('r', (string) $number);
    $column = 'A';
    foreach ($row as $field => $value) {
        $sheet->startElement('c');
        $sheet->writeAttribute('r', $column++ . $number);
        if (in_array($field, ['viscosity', 'quantity'], true) && is_numeric($value)
            && is_finite((float) $value) && sprintf('%.15H', (float) $value) === $value) {
            $sheet->writeElement('v', $value);
        } else {
            $sheet->writeAttribute('t', 'inlineStr');
            $sheet->startElement('is');
            $sheet->startElement('t');
            $sheet->writeAttribute('xml:space', 'preserve');
            $sheet->text(preg_replace('/_x([0-9a-fA-F]{4})_/', '_x005F_x$1_', $value));
            $sheet->endElement();
            $sheet->endElement();
        }
        $sheet->endElement();
    }
    $sheet->endElement();
}
