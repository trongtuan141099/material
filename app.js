'use strict';

const lookupForm = document.querySelector('#lookup-form');
const keyword = document.querySelector('#keyword');
const exact = document.querySelector('#exact');
const used = document.querySelector('#used');
const results = document.querySelector('#results-container');
const searchError = document.querySelector('#search-error');
const confirmUsed = document.querySelector('#confirm-used');
const selectedLots = new Map();
let pendingStatus;
let searchTimer;
let pendingSearch;
const SEARCH_DELAY_MS = 100;

function renderLotSelection() {
    const form = document.querySelector('#bulk-lots');
    form.hidden = selectedLots.size === 0;
    document.querySelector('#selected-lots').textContent = `Đã chọn ${selectedLots.size} lô`;
    for (const checkbox of results.querySelectorAll('.lot-checkbox')) {
        checkbox.checked = selectedLots.has(checkbox.dataset.lotGroup);
        checkbox.disabled = selectedLots.size >= 500 && !checkbox.checked;
    }
}

results.classList.add('selectable');
results.addEventListener('change', (event) => {
    const checkbox = event.target.closest('.lot-checkbox');
    if (!checkbox) return;
    const group = checkbox.dataset.lotGroup;
    if (checkbox.checked) selectedLots.set(group, checkbox.value);
    else selectedLots.delete(group);
    renderLotSelection();
});
results.addEventListener('click', (event) => {
    if (event.target.closest('#clear-lots')) {
        selectedLots.clear();
        renderLotSelection();
        results.querySelector('.lot-checkbox')?.focus();
    }
});
results.addEventListener('submit', (event) => {
    const form = event.target;
    const button = event.submitter;
    if (button?.value !== 'hide' || form.elements.confirmed) return;
    event.preventDefault();
    clearTimeout(searchTimer);
    pendingSearch?.abort();
    const bulk = form.id === 'bulk-lots';
    const label = bulk ? `${selectedLots.size} lô đã chọn` : form.dataset.lotConfirm;
    document.querySelector('#confirm-used-description').textContent =
        `Xác nhận đánh dấu đã dùng hết cho ${label}. Các lô này sẽ được ẩn khỏi kết quả mặc định.`;
    pendingStatus = { form, button, ids: bulk ? [...selectedLots.values()] : [] };
    confirmUsed.returnValue = 'cancel';
    confirmUsed.showModal();
});
confirmUsed.addEventListener('close', () => {
    const selection = pendingStatus;
    pendingStatus = null;
    if (confirmUsed.returnValue !== 'confirm' || !selection?.form.isConnected) return;
    const { form, button, ids } = selection;
    for (const [name, value] of [['confirmed', '1'], ...ids.map((id) => ['ids[]', id])]) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.append(input);
    }
    form.requestSubmit(button);
});

function lookupUrl() {
    const url = new URL(lookupForm.action);
    for (const [key, value] of new FormData(lookupForm)) {
        if (value.trim()) url.searchParams.set(key, value.trim());
    }
    return url;
}

async function loadResults(url, returnFocus = '', allowNavigation = false) {
    clearTimeout(searchTimer);
    pendingSearch?.abort();
    const request = new AbortController();
    pendingSearch = request;
    const fragment = new URL(url);
    fragment.searchParams.set('fragment', '1');
    searchError.hidden = true;
    results.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(fragment, { signal: request.signal });
        if (!response.ok) throw new Error('Failed to load results');
        const html = await response.text();
        if (request.signal.aborted) return;
        results.innerHTML = html;
        renderLotSelection();
        history.replaceState(history.state, '', url);
        if (returnFocus) {
            const target = document.getElementById(returnFocus);
            const disclosure = target?.closest('details');
            if (disclosure) disclosure.open = true;
            target?.focus();
        }
    } catch (error) {
        if (request.signal.aborted) return;
        if (allowNavigation) window.location.assign(url);
        else searchError.hidden = false;
    } finally {
        if (pendingSearch === request) results.removeAttribute('aria-busy');
    }
}

keyword.addEventListener('input', (event) => {
    exact.value = '';
    clearTimeout(searchTimer);
    pendingSearch?.abort();
    if (!event.isComposing) searchTimer = setTimeout(() => loadResults(lookupUrl()), SEARCH_DELAY_MS);
});
keyword.addEventListener('compositionend', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadResults(lookupUrl()), SEARCH_DELAY_MS);
});
lookupForm.addEventListener('submit', (event) => {
    event.preventDefault();
    loadResults(lookupUrl(), '', true);
});
document.querySelector('#submit-search').hidden = true;
document.querySelector('#retry-search').addEventListener('click', () => loadResults(lookupUrl()));
results.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-results-link]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const url = new URL(link.href);
    keyword.value = url.searchParams.get('q') ?? '';
    exact.value = url.searchParams.get('exact') ?? '';
    used.value = url.searchParams.get('used') ?? '';
    loadResults(url, link.id, true);
});

if (window.matchMedia('(pointer: fine)').matches) {
    keyword.focus({ preventScroll: true });
    keyword.select();
}

const importDialog = document.querySelector('#import-dialog');
const importPanel = document.querySelector('#entry-panel');
const closeImport = document.querySelector('#close-import');
if (typeof importDialog.showModal === 'function') {
    importDialog.append(importPanel);
    closeImport.hidden = false;
    document.querySelector('#open-import').addEventListener('click', (event) => {
        event.preventDefault();
        importDialog.showModal();
    });
    closeImport.addEventListener('click', () => importDialog.close());
    if (new URLSearchParams(window.location.search).get('entry') === '1') importDialog.showModal();
}

const scanDialog = document.querySelector('#scan-dialog');
const scanStatus = document.querySelector('#scan-status');
const video = document.querySelector('#scan-video');
const frame = video.parentElement;
const imageInput = document.querySelector('#scan-image');
const captureInput = document.querySelector('#scan-capture');
const scanButton = document.querySelector('#open-scan');
const scanRetry = document.querySelector('#scan-retry');
const scanTorch = document.querySelector('#scan-torch');
let scannerScript;
let activeScan;

function loadScanner() {
    if (!scannerScript) {
        scannerScript = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'zxing-browser.min.js';
            script.onload = () => resolve(window.ZXingBrowser);
            script.onerror = () => {
                script.remove();
                scannerScript = null;
                reject(new Error('Không tải được bộ đọc mã. Vui lòng thử lại.'));
            };
            document.head.append(script);
        });
    }
    return scannerScript;
}

function stopCamera(scan) {
    scan?.controls?.stop();
    scan?.stream?.getTracks().forEach((track) => track.stop());
}

function finishScan(scan, result) {
    const code = result.getText().trim();
    if (scan !== activeScan || !code || !scanDialog.open) return;

    scanDialog.close();
    stopCamera(scan);
    keyword.value = code;
    exact.value = '1';
    lookupForm.requestSubmit();
}

scanButton.addEventListener('pointerdown', () => { loadScanner().catch(() => {}); });
async function startCamera() {
    stopCamera(activeScan);
    const scan = {};
    activeScan = scan;
    frame.hidden = true;
    imageInput.value = '';
    captureInput.value = '';
    scanRetry.hidden = true;
    scanTorch.hidden = true;
    scanStatus.textContent = 'Đang mở camera…';
    if (!navigator.mediaDevices?.getUserMedia) {
        scanStatus.textContent = 'Quét trực tiếp cần HTTPS. Bạn có thể chụp mã hoặc chọn ảnh.';
        return;
    }
    try {
        const reader = loadScanner();
        const camera = navigator.mediaDevices.getUserMedia({
            audio: false,
            video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        }).then((stream) => {
            scan.stream = stream;
            if (scan !== activeScan || !scanDialog.open) stopCamera(scan);
        });
        const [{ BrowserMultiFormatReader }] = await Promise.all([reader, camera]);
        if (scan !== activeScan || !scanDialog.open) {
            stopCamera(scan);
            return;
        }
        frame.hidden = false;
        scanStatus.textContent = 'Đưa mã vạch vào khung. Kết quả sẽ tự hiển thị.';
        const track = scan.stream.getVideoTracks()[0];
        if (track.getCapabilities?.().torch) {
            scanTorch.hidden = false;
            scanTorch.setAttribute('aria-pressed', 'false');
            scanTorch.textContent = 'Bật đèn';
        }
        const decoder = new BrowserMultiFormatReader(undefined, { delayBetweenScanAttempts: 85 });
        scan.controls = await decoder.decodeFromStream(scan.stream, video, (result) => {
            if (result) finishScan(scan, result);
        });
        if (scan !== activeScan || !scanDialog.open) stopCamera(scan);
    } catch (error) {
        stopCamera(scan);
        if (scan === activeScan && scanDialog.open) {
            activeScan = null;
            frame.hidden = true;
            scanTorch.hidden = true;
            scanRetry.hidden = false;
            scanStatus.textContent = error.name === 'NotAllowedError'
                ? 'Cho phép truy cập camera trong trình duyệt, sau đó bấm Mở lại camera.'
                : 'Không mở được camera. Thử mở lại hoặc chọn ảnh có mã.';
        }
    }
}

scanButton.addEventListener('click', () => {
    if (typeof scanDialog.showModal !== 'function') {
        window.alert('Trình duyệt này không mở được trình quét. Bạn có thể nhập mã vào ô tra cứu.');
        return;
    }
    scanDialog.showModal();
    startCamera();
});
scanRetry.addEventListener('click', startCamera);
scanTorch.addEventListener('click', async () => {
    const track = activeScan?.stream?.getVideoTracks()[0];
    if (!track) return;
    const enabled = scanTorch.getAttribute('aria-pressed') !== 'true';
    try {
        await track.applyConstraints({ advanced: [{ torch: enabled }] });
        scanTorch.setAttribute('aria-pressed', String(enabled));
        scanTorch.textContent = enabled ? 'Tắt đèn' : 'Bật đèn';
    } catch {
        scanTorch.hidden = true;
    }
});

async function readBarcodePhoto(event) {
    const input = event.currentTarget;
    const file = input.files[0];
    if (!file) return;
    input.value = '';
    stopCamera(activeScan);
    const scan = {};
    activeScan = scan;
    frame.hidden = true;
    scanTorch.hidden = true;
    scanRetry.hidden = !navigator.mediaDevices?.getUserMedia;
    scanStatus.textContent = 'Đang đọc ảnh…';
    const url = URL.createObjectURL(file);
    try {
        const { BrowserMultiFormatReader } = await loadScanner();
        const result = await new BrowserMultiFormatReader().decodeFromImageUrl(url);
        finishScan(scan, result);
    } catch (error) {
        if (scan === activeScan && scanDialog.open) {
            scanStatus.textContent = 'Không đọc được mã. Hãy thử ảnh rõ hơn, thấy đầy đủ mã.';
        }
    } finally {
        URL.revokeObjectURL(url);
    }
}
imageInput.addEventListener('change', readBarcodePhoto);
captureInput.addEventListener('change', readBarcodePhoto);

scanDialog.addEventListener('close', () => {
    if (!activeScan) return;
    stopCamera(activeScan);
    activeScan = null;
    video.srcObject = null;
});
