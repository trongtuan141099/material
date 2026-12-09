'use strict';

const lookupForm = document.querySelector('#lookup-form');
const keyword = document.querySelector('#keyword');
const exact = document.querySelector('#exact');
keyword.addEventListener('input', () => { exact.value = ''; });

if (window.matchMedia('(pointer: fine)').matches) {
    keyword.focus({ preventScroll: true });
    keyword.select();
}

const importDialog = document.querySelector('#import-dialog');
const importPanel = document.querySelector('#import-file');
const closeImport = document.querySelector('#close-import');
if (typeof importDialog.showModal === 'function') {
    importDialog.append(importPanel);
    closeImport.hidden = false;
    document.querySelector('#open-import').addEventListener('click', (event) => {
        event.preventDefault();
        importDialog.showModal();
    });
    closeImport.addEventListener('click', () => importDialog.close());
}

const scanDialog = document.querySelector('#scan-dialog');
const scanStatus = document.querySelector('#scan-status');
const video = document.querySelector('#scan-video');
const frame = video.parentElement;
const imageInput = document.querySelector('#scan-image');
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

document.querySelector('#open-scan').addEventListener('click', async () => {
    if (typeof scanDialog.showModal !== 'function') {
        window.alert('Trình duyệt này không mở được trình quét. Bạn có thể nhập mã vào ô tra cứu.');
        return;
    }
    const scan = {};
    activeScan = scan;
    frame.hidden = true;
    imageInput.value = '';
    scanStatus.textContent = 'Đang mở camera…';
    scanDialog.showModal();
    if (!navigator.mediaDevices?.getUserMedia) {
        scanStatus.textContent = 'Camera cần kết nối HTTPS hoặc localhost. Bạn có thể chọn ảnh có mã.';
        return;
    }
    try {
        const { BrowserMultiFormatReader } = await loadScanner();
        if (scan !== activeScan) return;
        scan.stream = await navigator.mediaDevices.getUserMedia({
            audio: false,
            video: { facingMode: { ideal: 'environment' } },
        });
        if (scan !== activeScan || !scanDialog.open) {
            stopCamera(scan);
            return;
        }
        frame.hidden = false;
        scanStatus.textContent = 'Đưa mã vạch hoặc mã QR vào giữa khung hình.';
        scan.controls = await new BrowserMultiFormatReader().decodeFromStream(scan.stream, video, (result) => {
            if (result) finishScan(scan, result);
        });
        if (scan !== activeScan || !scanDialog.open) stopCamera(scan);
    } catch (error) {
        stopCamera(scan);
        if (scan === activeScan && scanDialog.open) {
            frame.hidden = true;
            scanStatus.textContent = 'Không mở được camera. Hãy kiểm tra quyền camera hoặc chọn ảnh có mã.';
        }
    }
});

imageInput.addEventListener('change', async () => {
    const file = imageInput.files[0];
    if (!file) return;
    stopCamera(activeScan);
    const scan = {};
    activeScan = scan;
    frame.hidden = true;
    scanStatus.textContent = 'Đang đọc ảnh…';
    const url = URL.createObjectURL(file);
    try {
        const { BrowserMultiFormatReader } = await loadScanner();
        const result = await new BrowserMultiFormatReader().decodeFromImageUrl(url);
        finishScan(scan, result);
    } catch (error) {
        if (scan === activeScan && scanDialog.open) {
            scanStatus.textContent = 'Không đọc được mã. Hãy thử ảnh rõ hơn, thấy đầy đủ mã.';
            imageInput.value = '';
        }
    } finally {
        URL.revokeObjectURL(url);
    }
});

scanDialog.addEventListener('close', () => {
    if (!activeScan) return;
    stopCamera(activeScan);
    activeScan = null;
    video.srcObject = null;
});
