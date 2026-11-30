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
                    'features' => ['upload_chunk' => true, 'video_file_url' => true, 'youtube_channel' => true],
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
                $channel = host_normalize_channel(isset($_GET['channel']) ? (string) $_GET['channel'] : 'facebook');
                $loaiBai = isset($_GET['loai_bai']) && is_string($_GET['loai_bai']) ? trim($_GET['loai_bai']) : null;
                $items = host_queue_list($dueOnly, $limit, $channel, $loaiBai);
                host_json(200, [
                    'ok' => true,
                    'channel' => $channel,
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

        $rawChannel = (string) ($body['channel'] ?? $_GET['channel'] ?? $_POST['channel'] ?? '');
        if ($rawChannel === '' && $action === 'mark_da_dang' && empty($body['fb_post_id']) && !empty($body['youtube_video_id'])) {
            $rawChannel = 'youtube';
        }
        $channel = host_normalize_channel($rawChannel !== '' ? $rawChannel : 'facebook');
        if (!isset($manifest['channels']) || !is_array($manifest['channels'])) {
            $manifest['channels'] = [];
        }
        if (!isset($manifest['channels'][$channel]) || !is_array($manifest['channels'][$channel])) {
            $manifest['channels'][$channel] = [];
        }

        switch ($action) {
            case 'mark_cho_dang':
                if ($channel === 'youtube') {
                    $manifest['channels']['youtube']['status'] = 'cho_dang';
                    if (!empty($body['lich_dang']) && is_string($body['lich_dang'])) {
                        $manifest['channels']['youtube']['lich_dang'] = $body['lich_dang'];
                    }
                    unset($manifest['channels']['youtube']['loi_message'], $manifest['channels']['youtube']['loi_at']);
                } else {
                    $manifest['trang_thai'] = 'cho_dang';
                    $manifest['channels']['facebook']['status'] = 'cho_dang';
                    if (!empty($body['lich_dang']) && is_string($body['lich_dang'])) {
                        $manifest['lich_dang'] = $body['lich_dang'];
                    }
                    unset($manifest['loi_message'], $manifest['loi_at']);
                    unset($manifest['channels']['facebook']['loi_message'], $manifest['channels']['facebook']['loi_at']);
                }
                host_save_manifest($manifest);
                host_append_log(host_now_iso() . "\tmark_cho_dang\t" . $id . "\tchannel=" . $channel);
                host_json(200, ['ok' => true, 'channel' => $channel, 'trang_thai' => 'cho_dang', 'id' => $id]);

            case 'mark_dang_dang':
                if ($channel === 'youtube') {
                    $manifest['channels']['youtube']['status'] = 'dang_dang';
                    $manifest['channels']['youtube']['dang_dang_at'] = host_now_iso();
                    unset($manifest['channels']['youtube']['loi_message'], $manifest['channels']['youtube']['loi_at']);
                } else {
                    $manifest['trang_thai'] = 'dang_dang';
                    $manifest['dang_dang_at'] = host_now_iso();
                    $manifest['channels']['facebook']['status'] = 'dang_dang';
                    $manifest['channels']['facebook']['dang_dang_at'] = $manifest['dang_dang_at'];
                    unset($manifest['loi_message'], $manifest['loi_at']);
                    unset($manifest['channels']['facebook']['loi_message'], $manifest['channels']['facebook']['loi_at']);
                }
                host_save_manifest($manifest);
                host_append_log(host_now_iso() . "\tmark_dang_dang\t" . $id . "\tchannel=" . $channel);
                host_json(200, ['ok' => true, 'channel' => $channel, 'trang_thai' => 'dang_dang', 'id' => $id]);

            case 'mark_da_dang':
                if ($channel === 'youtube') {
                    $ytId = !empty($body['youtube_video_id']) ? trim((string) $body['youtube_video_id']) : '';
                    if ($ytId === '' || $ytId === 'null') {
                        $manifest['channels']['youtube']['status'] = 'cho_dang';
                        $manifest['channels']['youtube']['loi_message'] = 'Từ chối mark_da_dang (youtube) vì thiếu youtube_video_id.';
                        $manifest['channels']['youtube']['loi_at'] = host_now_iso();
                        host_save_manifest($manifest);
                        host_append_log(host_now_iso() . "\tmark_da_dang_rejected\t" . $id . "\tchannel=youtube\tno_youtube_video_id");
                        host_json(200, [
                            'ok' => false,
                            'channel' => 'youtube',
                            'trang_thai' => 'cho_dang',
                            'id' => $id,
                            'deleted_from_host' => false,
                            'error' => 'Không đánh dấu xong: thiếu youtube_video_id.',
                        ]);
                    }
                    $manifest['youtube_video_id'] = $ytId;
                    $manifest['channels']['youtube'] = array_merge($manifest['channels']['youtube'], [
                        'status' => 'da_dang',
                        'id' => $ytId,
                        'url' => 'https://youtube.com/shorts/' . $ytId,
                        'published_at' => host_now_iso(),
                    ]);
                    unset($manifest['channels']['youtube']['loi_message'], $manifest['channels']['youtube']['loi_at']);
                    $canDelete = host_can_cleanup_queue_item($manifest);
                    if ($canDelete) {
                        host_rrmdir(host_queue_dir($id));
                    } else {
                        host_save_manifest($manifest);
                    }
                    host_append_log(
                        host_now_iso()
                        . "\tmark_da_dang\t" . $id
                        . "\tchannel=youtube"
                        . "\tyoutube_video_id=" . $ytId
                        . "\tdeleted=" . ($canDelete ? '1' : '0')
                    );
                    host_json(200, [
                        'ok' => true,
                        'channel' => 'youtube',
                        'trang_thai' => 'da_dang',
                        'id' => $id,
                        'youtube_video_id' => $ytId,
                        'youtube_url' => 'https://youtube.com/shorts/' . $ytId,
                        'deleted_from_host' => $canDelete,
                        'note' => $canDelete
                            ? 'Đã đăng đủ kênh và xóa data/queue/' . $id . ' trên host.'
                            : 'Đã lưu youtube_video_id; giữ bundle chờ Facebook đăng.',
                    ]);
                }

                $fbPostId = !empty($body['fb_post_id']) ? trim((string) $body['fb_post_id']) : '';
                if ($fbPostId === '' || $fbPostId === 'null' || $fbPostId === 'timer-auto') {
                    $manifest['trang_thai'] = 'cho_dang';
                    $manifest['channels']['facebook']['status'] = 'cho_dang';
                    $manifest['loi_message'] = 'Từ chối mark_da_dang vì không có fb_post_id. Giữ bundle để đăng lại.';
                    $manifest['loi_at'] = host_now_iso();
                    unset($manifest['fb_post_id']);
                    host_save_manifest($manifest);
                    host_append_log(host_now_iso() . "\tmark_da_dang_rejected\t" . $id . "\tno_fb_post_id");
                    host_json(200, [
                        'ok' => false,
                        'channel' => 'facebook',
                        'trang_thai' => 'cho_dang',
                        'id' => $id,
                        'deleted_from_host' => false,
                        'error' => 'Không xóa bài: thiếu fb_post_id. Bundle vẫn chờ đăng.',
                    ]);
                }
                $fbComments = !empty($body['fb_comment_ids']) && is_array($body['fb_comment_ids'])
                    ? array_values($body['fb_comment_ids'])
                    : null;
                $manifest['trang_thai'] = 'da_dang';
                $manifest['fb_post_id'] = $fbPostId;
                if ($fbComments !== null) {
                    $manifest['fb_comment_ids'] = $fbComments;
                }
                $manifest['channels']['facebook'] = array_merge($manifest['channels']['facebook'], [
                    'status' => 'da_dang',
                    'id' => $fbPostId,
                    'published_at' => host_now_iso(),
                ]);
                unset($manifest['loi_message'], $manifest['loi_at']);
                unset($manifest['channels']['facebook']['loi_message'], $manifest['channels']['facebook']['loi_at']);

                $canDelete = host_can_cleanup_queue_item($manifest);
                if ($canDelete) {
                    host_rrmdir(host_queue_dir($id));
                } else {
                    host_save_manifest($manifest);
                }
                host_append_log(
                    host_now_iso()
                    . "\tmark_da_dang\t" . $id
                    . "\tchannel=facebook"
                    . "\tfb_post_id=" . $fbPostId
                    . "\tdeleted=" . ($canDelete ? '1' : '0')
                );
                host_json(200, [
                    'ok' => true,
                    'channel' => 'facebook',
                    'trang_thai' => 'da_dang',
                    'id' => $id,
                    'fb_post_id' => $fbPostId,
                    'fb_comment_ids' => $fbComments,
                    'deleted_from_host' => $canDelete,
                    'note' => $canDelete
                        ? 'Đã xóa data/queue/' . $id . ' trên host. CMS local vẫn giữ bài (đồng bộ trạng thái riêng).'
                        : 'Đã đăng Facebook; giữ bundle chờ YouTube Shorts đăng.',
                ]);

            case 'mark_loi':
                $errMsg = (string) ($body['message'] ?? $body['error'] ?? 'Lỗi không xác định');
                $nowIso = host_now_iso();
                if ($channel === 'youtube') {
                    $manifest['channels']['youtube']['status'] = 'loi';
                    $manifest['channels']['youtube']['loi_message'] = $errMsg;
                    $manifest['channels']['youtube']['loi_at'] = $nowIso;
                    if (!empty($body['youtube_video_id']) && is_string($body['youtube_video_id'])) {
                        $manifest['youtube_video_id'] = (string) $body['youtube_video_id'];
                    }
                    host_save_manifest($manifest);
                    host_append_log(
                        $nowIso
                        . "\tmark_loi\t" . $id
                        . "\tchannel=youtube\t" . $errMsg
                    );
                    host_json(200, [
                        'ok' => true,
                        'channel' => 'youtube',
                        'trang_thai' => 'loi',
                        'id' => $id,
                        'loi_message' => $errMsg,
                        'note' => 'Bundle giữ trên host (youtube=loi, không ảnh hưởng Facebook).',
                    ]);
                }

                // Bảo toàn hàng YouTube cho bài video nếu FB gặp lỗi
                if (host_is_video_manifest($manifest) && empty($manifest['channels']['youtube']['status']) && empty($manifest['youtube_video_id'])) {
                    $manifest['channels']['youtube']['status'] = 'cho_dang';
                }
                $manifest['trang_thai'] = 'loi';
                $manifest['loi_message'] = $errMsg;
                $manifest['loi_at'] = $nowIso;
                $manifest['channels']['facebook']['status'] = 'loi';
                $manifest['channels']['facebook']['loi_message'] = $errMsg;
                $manifest['channels']['facebook']['loi_at'] = $nowIso;
                if (!empty($body['fb_post_id']) && is_string($body['fb_post_id'])) {
                    $manifest['fb_post_id'] = (string) $body['fb_post_id'];
                }
                if (!empty($body['fb_comment_ids']) && is_array($body['fb_comment_ids'])) {
                    $manifest['fb_comment_ids'] = array_values($body['fb_comment_ids']);
                }
                host_save_manifest($manifest);
                host_append_log(
                    $nowIso
                    . "\tmark_loi\t" . $id
                    . "\tchannel=facebook\t" . $manifest['loi_message']
                    . "\tfb_post_id=" . (string) ($manifest['fb_post_id'] ?? '')
                );
                host_json(200, [
                    'ok' => true,
                    'channel' => 'facebook',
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
