<?php
if (!isset($context)) {
    http_response_code(404);
    return;
}
$statusUrl = pageUrl($context + ['page' => $page]);
$tableFields = ['lot' => FIELDS['lot'], 'viscosity' => FIELDS['viscosity']] + FIELDS;
?>
<section class="results" aria-labelledby="results-title">
    <div class="results-header">
        <div>
            <h2 id="results-title"><?= $keyword === '' ? 'Danh sách nguyên vật liệu' : 'Kết quả tra cứu' ?></h2>
            <p><?= h($formattedTotal) ?> dòng<?php if ($keyword !== ''): ?> cho <strong>“<?= h($keyword) ?>”</strong> <a href="<?= h(pageUrl($showUsed)) ?>" data-results-link>Xóa bộ lọc</a><?php endif; ?></p>
        </div>
        <div class="results-actions">
            <a class="button button-outline" href="./download.php<?= h(pageUrl(['file' => 'data'] + $context)) ?>"><?= icon('download') ?> Tải Excel</a>
            <details class="results-options">
                <summary class="button button-outline">Tùy chọn</summary>
                <div class="options-panel">
                    <a class="button button-outline" id="toggle-used" data-results-link
                        href="<?= h(pageUrl(['used' => $includeUsed ? '' : '1'] + $context)) ?>">
                        <?= $includeUsed ? 'Ẩn lô đã dùng hết' : 'Hiện cả lô đã dùng hết' ?>
                    </a>
                    <?php if ($lvfStatusCounts): ?>
                        <form class="lvf-actions" method="post" action="<?= h($statusUrl) ?>"
                            data-lot-confirm="<?= h('toàn bộ lô thuộc LVF ' . $keyword) ?>">
                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                            <input type="hidden" name="scope" value="lvf">
                            <?php if (!empty($lvfStatusCounts[0])): ?>
                                <button class="button button-outline" name="action" value="hide">Đánh dấu hết cả LVF <?= h($keyword) ?></button>
                            <?php endif; ?>
                            <?php if ($includeUsed && !empty($lvfStatusCounts[1])): ?>
                                <button class="button button-outline" name="action" value="restore">Khôi phục cả LVF <?= h($keyword) ?></button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        </div>
    </div>

    <form id="bulk-lots" class="bulk-lots" method="post" action="<?= h($statusUrl) ?>" hidden>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <span id="selected-lots" role="status"></span>
        <button type="button" class="button button-outline" id="clear-lots">Bỏ chọn</button>
        <button class="button button-primary" name="action" value="hide">Đánh dấu hết</button>
    </form>

    <?php if ($materials): ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th scope="col" class="field-select"><span class="visually-hidden">Chọn lô</span></th>
                        <?php foreach ($tableFields as $key => $label): ?>
                            <th scope="col" class="field-<?= h($key) ?>"><?= h($label) ?></th>
                        <?php endforeach; ?>
                        <th scope="col" class="field-status">Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($materials as $material): ?>
                        <?php $statusForm = 'lot-status-' . (int) $material['id']; ?>
                        <tr<?= $material['used'] ? ' class="used-row"' : '' ?>>
                            <td class="field-select">
                                <?php if (!$material['used']): ?>
                                    <label class="lot-check">
                                        <input type="checkbox" class="lot-checkbox" value="<?= (int) $material['id'] ?>"
                                            data-lot-group="<?= h(json_encode([strtolower($material['lvf']), strtolower($material['lot'])], JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                                        <span class="visually-hidden">Chọn lô <?= h($material['lot'] ?: $material['lvf']) ?><?= $material['lot'] && $material['lvf'] ? h(' · ' . $material['lvf']) : '' ?></span>
                                    </label>
                                <?php endif; ?>
                            </td>
                            <?php foreach ($tableFields as $key => $label): $value = $material[$key]; ?>
                                <td class="field-<?= h($key) ?>">
                                    <span class="<?= $value === '' ? 'empty-value' : 'value' ?>"><?= $value === '' ? '—' : h($value) ?></span>
                                    <?php if ($key === 'lot'): ?>
                                        <details class="lot-details">
                                            <summary>Chi tiết</summary>
                                            <dl>
                                                <?php foreach (['lvf', 'category', 'received', 'quantity'] as $detail): ?>
                                                    <dt><?= h(FIELDS[$detail]) ?></dt>
                                                    <dd><?= $material[$detail] === '' ? '—' : h($material[$detail]) ?></dd>
                                                <?php endforeach; ?>
                                            </dl>
                                            <?php if ($material['used']): ?><span class="used-label">Đã dùng hết</span><?php endif; ?>
                                            <button class="button button-outline status-button" form="<?= h($statusForm) ?>"
                                                name="action" value="<?= $material['used'] ? 'restore' : 'hide' ?>"><?= $material['used'] ? 'Khôi phục' : 'Đánh dấu hết' ?></button>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td class="field-status">
                                <form method="post" id="<?= h($statusForm) ?>" action="<?= h($statusUrl) ?>"
                                    data-lot-confirm="<?= h('lô ' . ($material['lot'] ?: $material['lvf'])) ?>">
                                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="id" value="<?= h((string) $material['id']) ?>">
                                    <?php if ($material['used']): ?>
                                        <span class="used-label">Đã dùng hết</span>
                                        <button class="button button-outline status-button" name="action" value="restore">Khôi phục</button>
                                    <?php else: ?>
                                        <button class="button button-outline status-button" name="action" value="hide">Đánh dấu hết</button>
                                    <?php endif; ?>
                                </form>
                            </td>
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
                        <a class="button page-button previous" data-results-link href="<?= h(pageUrl($context + ['page' => $page - 1])) ?>" aria-label="Trang trước"><?= icon('chevron') ?></a>
                    <?php endif; ?>
                    <span>Trang <?= $page ?> / <?= $pageCount ?></span>
                    <?php if ($page < $pageCount): ?>
                        <a class="button page-button" data-results-link href="<?= h(pageUrl($context + ['page' => $page + 1])) ?>" aria-label="Trang sau"><?= icon('chevron') ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="empty-state">
            <?= icon($keyword === '' ? 'list' : 'search') ?>
            <strong><?= $keyword === '' ? 'Không có lô để hiển thị' : 'Không tìm thấy lô phù hợp' ?></strong>
            <p><?= $includeUsed ? 'Kiểm tra LVF, LOT NO hoặc nhập thêm dữ liệu Excel.' : 'Kiểm tra LVF, LOT NO hoặc bật hiển thị các lô đã dùng hết.' ?></p>
            <?php if ($exact): ?>
                <a class="button button-outline" data-results-link href="<?= h(pageUrl(['q' => $keyword] + $showUsed)) ?>">Tìm theo một phần mã</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
