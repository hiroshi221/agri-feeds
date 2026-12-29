<?php
require_once __DIR__ . '/../../session_bootstrap.php';
require_once __DIR__ . '/../../db_conn.php';
require_once __DIR__ . '/../../admin/check_admin.php';

$driverId = filter_input(INPUT_GET, 'driver_id', FILTER_VALIDATE_INT);
$documentColumn = $_GET['document'] ?? '';
$allowedColumns = [
    'license_document' => 'Driver license',
    'valid_id_document' => 'Valid ID',
];
if (!$driverId || !isset($allowedColumns[$documentColumn])) {
    http_response_code(400);
    exit('Select a valid driver document.');
}

$stmt = $conn->prepare('SELECT ' . $documentColumn . ' AS document_name FROM drivers WHERE driver_id=? LIMIT 1');
if (!$stmt) {
    error_log('Driver document query preparation failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load the driver document.');
}
$stmt->bind_param('i', $driverId);
if (!$stmt->execute()) {
    error_log('Driver document query failed: ' . $stmt->error);
    http_response_code(500);
    exit('Unable to load the driver document.');
}
$document = $stmt->get_result()->fetch_assoc();
$fileName = basename((string)($document['document_name'] ?? ''));
$documentPath = __DIR__ . '/../../uploads/driver_documents/' . $fileName;
if (!$fileName || !is_file($documentPath)) {
    http_response_code(404);
    exit('The requested document is unavailable.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($documentPath);
if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit('The requested document has an unsupported file type.');
}

if (($_GET['raw'] ?? '') === '1') {
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($documentPath));
    header('Content-Disposition: inline; filename="' . $allowedColumns[$documentColumn] . '.' . pathinfo($fileName, PATHINFO_EXTENSION) . '"');
    header('Cache-Control: private, no-store');
    header('X-Frame-Options: SAMEORIGIN');
    header_remove('Content-Security-Policy');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'; object-src 'self'; base-uri 'none'");
    readfile($documentPath);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Frame-Options: SAMEORIGIN');
header_remove('Content-Security-Policy');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'self'; object-src 'self'; frame-src 'self'; base-uri 'none'");
$documentUrl = 'driver_document.php?driver_id=' . $driverId . '&document=' . rawurlencode($documentColumn) . '&raw=1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($allowedColumns[$documentColumn], ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        * { box-sizing: border-box; }
        html, body { width: 100%; height: 100%; margin: 0; overflow: hidden; background: #111; }
        .preview { position: relative; display: grid; width: 100%; height: 100%; place-items: center; overflow: hidden; }
        .image-stage { position: absolute; inset: 0; overflow: hidden; cursor: zoom-in; touch-action: none; }
        .image-stage.is-zoomed { cursor: grab; }
        .image-stage.is-dragging { cursor: grabbing; }
        .image-stage img { position: absolute; top: 50%; left: 50%; display: block; width: auto; height: auto; max-width: 80vw; max-height: 90vh; border: 0; object-fit: contain; user-select: none; -webkit-user-drag: none; transform: translate(-50%, -50%) scale(1); transform-origin: center; }
        .zoom-controls { position: absolute; right: 18px; bottom: 18px; z-index: 2; display: flex; align-items: center; gap: 6px; padding: 6px; border: 1px solid #ffffff45; border-radius: 12px; background: #171717dd; color: #fff; font: 600 13px system-ui, sans-serif; box-shadow: 0 4px 18px #0008; }
        .zoom-controls button { display: grid; width: 36px; height: 36px; place-items: center; border: 0; border-radius: 8px; background: transparent; color: inherit; font: 24px/1 system-ui, sans-serif; cursor: pointer; }
        .zoom-controls button:hover:not(:disabled) { background: #ffffff24; }
        .zoom-controls button:disabled { opacity: .4; cursor: default; }
        .zoom-level { min-width: 48px; text-align: center; font-variant-numeric: tabular-nums; }
        .zoom-help { position: absolute; right: 18px; bottom: 72px; z-index: 2; padding: 6px 9px; border-radius: 7px; background: #171717ad; color: #fff; font: 12px system-ui, sans-serif; pointer-events: none; }
        object { width: 80vw; height: 90vh; }
    </style>
</head>
<body>
    <main class="preview">
        <?php if (str_starts_with($mime, 'image/')): ?>
            <div id="imageStage" class="image-stage" aria-label="Image preview. Click the image or use the controls to zoom, scroll to adjust zoom, and drag to pan.">
                <img id="documentImage" src="<?= htmlspecialchars($documentUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($allowedColumns[$documentColumn], ENT_QUOTES, 'UTF-8') ?>" draggable="false">
            </div>
            <div class="zoom-help">Click image or + to zoom · Scroll to adjust · Drag to pan</div>
            <div class="zoom-controls" aria-label="Image zoom controls">
                <button id="zoomOut" type="button" aria-label="Zoom out" title="Zoom out">−</button>
                <span id="zoomLevel" class="zoom-level" aria-live="polite">100%</span>
                <button id="zoomIn" type="button" aria-label="Zoom in" title="Zoom in">+</button>
                <button id="zoomReset" type="button" aria-label="Reset zoom" title="Reset zoom" style="font-size:13px">Reset</button>
            </div>
        <?php else: ?>
            <object data="<?= htmlspecialchars($documentUrl, ENT_QUOTES, 'UTF-8') ?>" type="application/pdf" aria-label="<?= htmlspecialchars($allowedColumns[$documentColumn], ENT_QUOTES, 'UTF-8') ?>"></object>
        <?php endif; ?>
    </main>
    <?php if (str_starts_with($mime, 'image/')): ?>
    <script>
        const stage = document.getElementById('imageStage');
        const image = document.getElementById('documentImage');
        const zoomLevel = document.getElementById('zoomLevel');
        const zoomIn = document.getElementById('zoomIn');
        const zoomOut = document.getElementById('zoomOut');
        const zoomReset = document.getElementById('zoomReset');
        const minZoom = 1;
        const maxZoom = 5;
        let zoom = minZoom;
        let translateX = 0;
        let translateY = 0;
        let dragging = false;
        let didDrag = false;
        let lastPointerX = 0;
        let lastPointerY = 0;
        let imageClickEnabled = false;

        window.addEventListener('load', () => {
            window.setTimeout(() => {
                imageClickEnabled = true;
            }, 600);
        }, { once: true });

        function updateZoom() {
            image.style.transform = 'translate(calc(-50% + ' + translateX + 'px), calc(-50% + ' + translateY + 'px)) scale(' + zoom + ')';
            zoomLevel.textContent = Math.round(zoom * 100) + '%';
            zoomOut.disabled = zoom <= minZoom;
            zoomIn.disabled = zoom >= maxZoom;
            stage.classList.toggle('is-zoomed', zoom > minZoom);
        }

        function zoomAt(nextZoom, pointerX, pointerY) {
            const bounds = stage.getBoundingClientRect();
            const centerX = bounds.width / 2;
            const centerY = bounds.height / 2;
            const x = pointerX - bounds.left - centerX;
            const y = pointerY - bounds.top - centerY;
            const imageX = (x - translateX) / zoom;
            const imageY = (y - translateY) / zoom;
            zoom = Math.max(minZoom, Math.min(maxZoom, nextZoom));
            translateX = x - imageX * zoom;
            translateY = y - imageY * zoom;
            if (zoom === minZoom) {
                translateX = 0;
                translateY = 0;
            }
            updateZoom();
        }

        function zoomFromCenter(amount) {
            const bounds = stage.getBoundingClientRect();
            zoomAt(zoom + amount, bounds.left + bounds.width / 2, bounds.top + bounds.height / 2);
        }

        stage.addEventListener('pointermove', event => {
            if (dragging) {
                const deltaX = event.clientX - lastPointerX;
                const deltaY = event.clientY - lastPointerY;
                if (Math.abs(deltaX) + Math.abs(deltaY) > 0) didDrag = true;
                translateX += deltaX;
                translateY += deltaY;
                lastPointerX = event.clientX;
                lastPointerY = event.clientY;
                updateZoom();
            }
        });

        stage.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            didDrag = false;
            if (zoom <= minZoom) return;
            dragging = true;
            lastPointerX = event.clientX;
            lastPointerY = event.clientY;
            stage.classList.add('is-dragging');
            stage.setPointerCapture(event.pointerId);
            event.preventDefault();
        });

        function stopDragging() {
            dragging = false;
            stage.classList.remove('is-dragging');
        }
        stage.addEventListener('pointerup', stopDragging);
        stage.addEventListener('pointercancel', stopDragging);
        stage.addEventListener('click', event => {
            if (didDrag) {
                didDrag = false;
                return;
            }
            if (!imageClickEnabled) return;
            if (zoom === minZoom) zoomAt(2, event.clientX, event.clientY);
            else zoomAt(minZoom, event.clientX, event.clientY);
        });
        stage.addEventListener('wheel', event => {
            event.preventDefault();
            zoomAt(zoom + (event.deltaY < 0 ? 0.25 : -0.25), event.clientX, event.clientY);
        }, { passive: false });

        zoomIn.addEventListener('click', () => zoomFromCenter(0.25));
        zoomOut.addEventListener('click', () => zoomFromCenter(-0.25));
        zoomReset.addEventListener('click', () => {
            zoom = minZoom;
            translateX = 0;
            translateY = 0;
            updateZoom();
        });
        image.addEventListener('dragstart', event => event.preventDefault());
    </script>
    <?php endif; ?>
</body>
</html>
