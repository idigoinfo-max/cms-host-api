<?php
declare(strict_types=1);

/**
 * CMS Host Gateway — API tối giản cho Matbao Vibe Host.
 *
 * GET  ?action=ping
 * GET  ?action=queue[&due=1][&limit=50]
 * GET  ?action=get&id=...
 * GET  ?action=bundle&id=...
 * POST ?action=upload          — multipart zip | JSON zip_base64
 * POST ?action=upload_chunk    — chia nhỏ ZIP (vượt nginx ~1MB): id,index,total,chunk
 * POST ?action=mark_dang_dang
 * POST ?action=mark_da_dang    — đánh dấu xong rồi XÓA data/queue/{id}
 * POST ?action=mark_loi
 * POST ?action=mark_cho_dang
 *
 * Auth: X-Api-Key | Authorization: Bearer | ?key=
 */

// Health check TRƯỚC mọi require — Vibe probe GET / phải 2xx, không phụ thuộc bootstrap/storage.
$methodEarly = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$actionEarly = (string) ($_GET['action'] ?? '');
$pathEarly = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if (
    $methodEarly === 'GET'
    && ($actionEarly === 'health' || $actionEarly === '')
    && ($pathEarly === '/' || $pathEarly === '/index.php' || $pathEarly === '')
) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    http_response_code(200);
    echo json_encode([
        'ok' => true,
        'service' => 'cms-host-api',
        'health' => true,
        'time' => gmdate('c'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

try {
    host_ensure_dir(host_queue_root());
    host_ensure_dir(host_logs_root());
} catch (Throwable $e) {
    // Không chặn health; các action thật vẫn cần storage.
}

host_require_api_key();

try {
    if ($method === 'GET') {
        switch ($action) {
            case 'ping':
                $storage = host_storage_root();
                $ephemeral = host_storage_is_ephemeral();
                $envStorage = host_env('CMS_HOST_STORAGE');
                $envPath = $envStorage !== '' ? $envStorage : host_env('STORAGE_PATH');
                $envDirOk = false;
                $envWritable = false;
                if ($envPath !== '') {
                    if (!is_dir($envPath)) {
                        @mkdir($envPath, 0775, true);
                    }
                    $envDirOk = is_dir($envPath);
                    $envWritable = $envDirOk && is_writable($envPath);
                }
                host_json(200, [
                    'ok' => true,
                    'service' => 'cms-host-api',
                    'phase' => 'host-gateway',
                    'time' => host_now_iso(),
                    'public_base_url' => host_public_base_url(),
                    'storage_path' => $storage,
                    'storage_writable' => is_dir($storage) && is_writable($storage),
                    'storage_ephemeral' => $ephemeral,
                    'cms_host_storage_env' => $envPath !== '' ? $envPath : null,
                    'cms_host_storage_dir_ok' => $envPath !== '' ? $envDirOk : null,
                    'cms_host_storage_writable' => $envPath !== '' ? $envWritable : null,
                    'features' => ['upload_chunk' => true, 'video_file_url' => true],
                    'storage_warning' => $ephemeral
                        ? (
                            $envPath === ''
                                ? 'Queue đang lưu /tmp — chưa thấy CMS_HOST_STORAGE trong runtime. Kiểm tra biến env + Redeploy.'
                                : (
                                    !$envWritable
                                        ? 'Có CMS_HOST_STORAGE=' . $envPath . ' nhưng không ghi được (thiếu mount volume). Gắn volume vào đúng path rồi Redeploy.'
                                        : 'Queue đang lưu /tmp — kiểm tra lại mount/volume.'
                                )
                        )
                        : null,
                    'api_key_configured' => host_expected_api_key() !== '' && host_expected_api_key() !== 'doi-thanh-chuoi-bi-mat',
                ]);

            case 'queue':
                $dueOnly = !isset($_GET['due']) || $_GET['due'] === '1' || $_GET['due'] === 'true';
                $limit = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
                $items = host_queue_list($dueOnly, $limit);
                host_json(200, [
                    'ok' => true,
                    'count' => count($items),
                    'due_only' => $dueOnly,
                    'posts' => $items,
                ]);

            case 'get':
            case 'bundle':
                $id = (string) ($_GET['id'] ?? '');
                $manifest = host_load_manifest($id);
                if ($manifest === null) {
                    host_json(404, ['ok' => false, 'error' => 'Không tìm thấy bài trên host queue.']);
                }
                $publish = host_build_publish_bundle($manifest);
                if ($action === 'bundle') {
                    host_json(200, [
                        'ok' => true,
                        'publish' => $publish,
                    ]);
                }
                host_json(200, [
                    'ok' => true,
                    'post' => $manifest,
                    'publish' => $publish,
                    'paths' => $publish['paths'],
                    'public_base_url' => host_public_base_url(),
                ]);

            default:
                host_json(400, [
                    'ok' => false,
                    'error' => 'action không hợp lệ',
                    'hint' => 'ping | queue | get | bundle | upload | upload_chunk | mark_dang_dang | mark_da_dang | mark_loi | mark_cho_dang',
                ]);
        }
    }

    if ($method === 'POST') {
        if ($action === 'upload') {
            $result = host_handle_upload();
            host_append_log(host_now_iso() . "\tupload\t" . $result['id'] . "\tfiles=" . $result['files']);
            host_json(200, [
                'ok' => true,
                'id' => $result['id'],
                'files' => $result['files'],
                'queue_path' => 'data/queue/' . $result['id'],
                'message' => 'Đã lưu bundle lên host queue.',
            ]);
        }
        if ($action === 'upload_chunk') {
            $result = host_handle_upload_chunk();
            host_append_log(
                host_now_iso() . "\tupload_chunk\t" . $result['id']
                . "\tpart=" . $result['index'] . '/' . $result['total']
                . "\tdone=" . ($result['complete'] ? '1' : '0')
            );
            host_json(200, [
                'ok' => true,
                'id' => $result['id'],
                'index' => $result['index'],
                'total' => $result['total'],
                'received' => $result['received'],
                'complete' => $result['complete'],
                'files' => $result['files'],
                'message' => $result['complete']
                    ? 'Đã ghép ZIP và lưu bundle lên host queue.'
                    : 'Đã nhận chunk ' . ($result['index'] + 1) . '/' . $result['total'] . '.',
            ]);
        }

        $body = host_read_json_body();
        $id = (string) ($body['id'] ?? $_GET['id'] ?? $_POST['id'] ?? '');
        $manifest = host_load_manifest($id);
        if ($manifest === null) {
            host_json(404, ['ok' => false, 'error' => 'Không tìm thấy bài trên host queue.']);
        }

        switch ($action) {
            case 'mark_cho_dang':
                $manifest['trang_thai'] = 'cho_dang';
                if (!empty($body['lich_dang']) && is_string($body['lich_dang'])) {
                    $manifest['lich_dang'] = $body['lich_dang'];
                }
                unset($manifest['loi_message'], $manifest['loi_at']);
                host_save_manifest($manifest);
                host_append_log(host_now_iso() . "\tmark_cho_dang\t" . $id);
                host_json(200, ['ok' => true, 'trang_thai' => 'cho_dang', 'id' => $id]);

            case 'mark_dang_dang':
                $manifest['trang_thai'] = 'dang_dang';
                $manifest['dang_dang_at'] = host_now_iso();
                unset($manifest['loi_message'], $manifest['loi_at']);
                host_save_manifest($manifest);
                host_append_log(host_now_iso() . "\tmark_dang_dang\t" . $id);
                host_json(200, ['ok' => true, 'trang_thai' => 'dang_dang', 'id' => $id]);

            case 'mark_da_dang':
                $fbPostId = !empty($body['fb_post_id']) ? trim((string) $body['fb_post_id']) : '';
                if ($fbPostId === '' || $fbPostId === 'null' || $fbPostId === 'timer-auto') {
                    $manifest['trang_thai'] = 'cho_dang';
                    $manifest['loi_message'] = 'Từ chối mark_da_dang vì không có fb_post_id. Giữ bundle để đăng lại.';
                    $manifest['loi_at'] = host_now_iso();
                    unset($manifest['fb_post_id']);
                    host_save_manifest($manifest);
                    host_append_log(host_now_iso() . "\tmark_da_dang_rejected\t" . $id . "\tno_fb_post_id");
                    host_json(200, [
                        'ok' => false,
                        'trang_thai' => 'cho_dang',
                        'id' => $id,
                        'deleted_from_host' => false,
                        'error' => 'Không xóa bài: thiếu fb_post_id. Bundle vẫn chờ đăng.',
                    ]);
                }
                $fbComments = !empty($body['fb_comment_ids']) && is_array($body['fb_comment_ids'])
                    ? array_values($body['fb_comment_ids'])
                    : null;
                host_append_log(
                    host_now_iso()
                    . "\tmark_da_dang\t" . $id
                    . "\tfb_post_id=" . ($fbPostId ?? '')
                    . "\tdeleted=1"
                );
                // Host cleanup: xóa bundle sau khi đăng xong (local CMS vẫn giữ bài).
                host_rrmdir(host_queue_dir($id));
                host_json(200, [
                    'ok' => true,
                    'trang_thai' => 'da_dang',
                    'id' => $id,
                    'fb_post_id' => $fbPostId,
                    'fb_comment_ids' => $fbComments,
                    'deleted_from_host' => true,
                    'note' => 'Đã xóa data/queue/' . $id . ' trên host. CMS local vẫn giữ bài (đồng bộ trạng thái riêng).',
                ]);

            case 'mark_loi':
                $manifest['trang_thai'] = 'loi';
                $manifest['loi_message'] = (string) ($body['message'] ?? $body['error'] ?? 'Lỗi không xác định');
                $manifest['loi_at'] = host_now_iso();
                if (!empty($body['fb_post_id']) && is_string($body['fb_post_id'])) {
                    $manifest['fb_post_id'] = (string) $body['fb_post_id'];
                }
                if (!empty($body['fb_comment_ids']) && is_array($body['fb_comment_ids'])) {
                    $manifest['fb_comment_ids'] = array_values($body['fb_comment_ids']);
                }
                host_save_manifest($manifest);
                host_append_log(
                    host_now_iso()
                    . "\tmark_loi\t" . $id
                    . "\t" . $manifest['loi_message']
                    . "\tfb_post_id=" . (string) ($manifest['fb_post_id'] ?? '')
                );
                host_json(200, [
                    'ok' => true,
                    'trang_thai' => 'loi',
                    'id' => $id,
                    'loi_message' => $manifest['loi_message'],
                    'fb_post_id' => $manifest['fb_post_id'] ?? null,
                    'fb_comment_ids' => $manifest['fb_comment_ids'] ?? null,
                    'note' => 'Bundle giữ trên host (trang_thai=loi). Sửa lỗi rồi mark_cho_dang hoặc Đồng bộ lại từ CMS.',
                ]);

            default:
                host_json(400, ['ok' => false, 'error' => 'POST action không hợp lệ']);
        }
    }

    host_json(405, ['ok' => false, 'error' => 'Method không hỗ trợ']);
} catch (Throwable $e) {
    host_json(500, ['ok' => false, 'error' => $e->getMessage()]);
}

/**
 * @return array{id: string, files: int}
 */
function host_handle_upload(): array
{
    // 1) Multipart file field: bundle | zip | file
    $fileKey = null;
    foreach (['bundle', 'zip', 'file'] as $k) {
        if (isset($_FILES[$k]) && is_array($_FILES[$k]) && (int) ($_FILES[$k]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $fileKey = $k;
            break;
        }
    }

    $forcedId = null;
    if (isset($_POST['id']) && is_string($_POST['id']) && $_POST['id'] !== '') {
        $forcedId = $_POST['id'];
    }

    if ($fileKey !== null) {
        $tmp = (string) ($_FILES[$fileKey]['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new RuntimeException('Upload file rỗng.');
        }
        return host_extract_zip_to_queue($tmp, $forcedId);
    }

    // 2) JSON: zip_base64 (+ optional id)
    $body = host_read_json_body();
    if (!empty($body['id']) && is_string($body['id'])) {
        $forcedId = $body['id'];
    }

    if (!empty($body['zip_base64']) && is_string($body['zip_base64'])) {
        $b64 = $body['zip_base64'];
        if (str_contains($b64, ',')) {
            $b64 = substr($b64, (int) strpos($b64, ',') + 1);
        }
        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') {
            throw new InvalidArgumentException('zip_base64 không hợp lệ.');
        }
        host_ensure_dir(host_storage_root());
        $tmpZip = host_storage_root() . DIRECTORY_SEPARATOR . '_upload_' . bin2hex(random_bytes(8)) . '.zip';
        file_put_contents($tmpZip, $bin);
        try {
            return host_extract_zip_to_queue($tmpZip, $forcedId);
        } finally {
            @unlink($tmpZip);
        }
    }

    // 3) JSON: manifest + files map (path => base64) — gọn cho sync nhỏ
    if (!empty($body['manifest']) && is_array($body['manifest'])) {
        $manifest = $body['manifest'];
        $id = $forcedId !== null && $forcedId !== ''
            ? $forcedId
            : (string) ($manifest['id'] ?? '');
        if (!host_is_valid_id($id)) {
            throw new InvalidArgumentException('ID bài không hợp lệ.');
        }
        $manifest['id'] = $id;
        if (empty($manifest['trang_thai'])) {
            $manifest['trang_thai'] = 'cho_dang';
        }
        $dest = host_queue_dir($id);
        if (is_dir($dest)) {
            host_rrmdir($dest);
        }
        host_ensure_dir($dest);
        $filesWritten = 0;
        $files = $body['files'] ?? [];
        if (is_array($files)) {
            foreach ($files as $rel => $contentB64) {
                if (!is_string($rel) || !is_string($contentB64)) {
                    continue;
                }
                $rel = ltrim(str_replace('\\', '/', $rel), '/');
                if ($rel === '' || str_contains($rel, '..') || preg_match('#^[a-zA-Z0-9._/-]+$#', $rel) !== 1) {
                    continue;
                }
                $bin = base64_decode($contentB64, true);
                if ($bin === false) {
                    continue;
                }
                $full = $dest . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                host_ensure_dir(dirname($full));
                file_put_contents($full, $bin);
                $filesWritten++;
            }
        }
        host_save_manifest($manifest);
        host_get_or_create_token($id);
        return ['id' => $id, 'files' => $filesWritten + 1];
    }

    throw new InvalidArgumentException(
        'Upload cần multipart field bundle|zip|file, hoặc JSON zip_base64, hoặc JSON manifest+files.'
    );
}

/**
 * Upload ZIP chia nhỏ (mỗi chunk < ~900KB) để vượt nginx client_max_body_size ~1MB.
 *
 * Multipart fields:
 * - id (post id)
 * - index (0-based)
 * - total
 * - chunk (binary part)  — hoặc field "file"
 *
 * @return array{id:string,index:int,total:int,received:int,complete:bool,files:int}
 */
function host_handle_upload_chunk(): array
{
    $id = trim((string) ($_POST['id'] ?? $_GET['id'] ?? ''));
    if (!host_is_valid_id($id)) {
        throw new InvalidArgumentException('ID bài không hợp lệ.');
    }
    $index = (int) ($_POST['index'] ?? -1);
    $total = (int) ($_POST['total'] ?? 0);
    if ($total < 1 || $total > 64 || $index < 0 || $index >= $total) {
        throw new InvalidArgumentException('index/total chunk không hợp lệ.');
    }

    $fileKey = null;
    foreach (['chunk', 'file', 'part'] as $k) {
        if (isset($_FILES[$k]) && is_array($_FILES[$k]) && (int) ($_FILES[$k]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $fileKey = $k;
            break;
        }
    }
    if ($fileKey === null) {
        throw new InvalidArgumentException('Thiếu file chunk (field chunk|file|part).');
    }
    $tmp = (string) ($_FILES[$fileKey]['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) {
        throw new RuntimeException('Chunk rỗng.');
    }
    $chunkSize = (int) filesize($tmp);
    if ($chunkSize <= 0 || $chunkSize > 950 * 1024) {
        throw new InvalidArgumentException('Mỗi chunk phải 1..950KB (nginx ~1MB).');
    }

    $chunkRoot = host_storage_root() . DIRECTORY_SEPARATOR . '_chunks' . DIRECTORY_SEPARATOR . $id;
    host_ensure_dir($chunkRoot);
    $partPath = $chunkRoot . DIRECTORY_SEPARATOR . sprintf('%03d.part', $index);
    if (!@copy($tmp, $partPath)) {
        throw new RuntimeException('Không ghi được chunk lên storage.');
    }
    file_put_contents($chunkRoot . DIRECTORY_SEPARATOR . 'meta.json', json_encode([
        'id' => $id,
        'total' => $total,
        'updated_at' => host_now_iso(),
    ], JSON_UNESCAPED_UNICODE));

    $received = 0;
    for ($i = 0; $i < $total; $i++) {
        if (is_file($chunkRoot . DIRECTORY_SEPARATOR . sprintf('%03d.part', $i))) {
            $received++;
        }
    }

    if ($received < $total) {
        return [
            'id' => $id,
            'index' => $index,
            'total' => $total,
            'received' => $received,
            'complete' => false,
            'files' => 0,
        ];
    }

    $assembled = $chunkRoot . DIRECTORY_SEPARATOR . 'assembled.zip';
    $out = fopen($assembled, 'wb');
    if ($out === false) {
        throw new RuntimeException('Không tạo được assembled.zip');
    }
    try {
        for ($i = 0; $i < $total; $i++) {
            $part = $chunkRoot . DIRECTORY_SEPARATOR . sprintf('%03d.part', $i);
            $bin = file_get_contents($part);
            if ($bin === false || $bin === '') {
                throw new RuntimeException('Thiếu/hỏng part ' . $i);
            }
            fwrite($out, $bin);
        }
    } finally {
        fclose($out);
    }

    try {
        $extracted = host_extract_zip_to_queue($assembled, $id);
    } finally {
        host_rrmdir($chunkRoot);
    }

    return [
        'id' => $extracted['id'],
        'index' => $index,
        'total' => $total,
        'received' => $received,
        'complete' => true,
        'files' => $extracted['files'],
    ];
}
