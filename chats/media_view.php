<?php
ob_start();
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Please log in first.');
}

$currentUserId = (int) $_SESSION['user_id'];
$messageId = (int) ($_GET['id'] ?? 0);

if ($messageId <= 0) {
    http_response_code(400);
    exit('Invalid media request.');
}

try {

    $stmt = $conn->prepare(
        "SELECT m.message_body, m.message_type
         FROM messages m
         INNER JOIN chat_members cm
            ON cm.chat_id = m.chat_id
           AND cm.user_id = ?
           AND cm.left_at IS NULL
         WHERE m.id = ?
           AND m.is_deleted = 0
           AND m.message_type IN
               ('image','video','document','audio','voice')
         LIMIT 1"
    );

    $stmt->execute([$currentUserId, $messageId]);
    $media = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$media) {
        http_response_code(404);
        exit('Media not found or access denied.');
    }

    $relativePath = str_replace('\\', '/', $media['message_body']);
    $relativePath = ltrim($relativePath, '/');

    if (
        strpos($relativePath, 'uploads/chat_media/') !== 0 ||
        strpos($relativePath, '..') !== false
    ) {
        http_response_code(403);
        exit('Invalid media path.');
    }

    $baseDirectory = realpath(__DIR__ . '/../uploads/chat_media');
    $filePath = realpath(__DIR__ . '/../' . $relativePath);

    if (!$baseDirectory || !$filePath) {
        http_response_code(404);
        exit('Media file not found.');
    }

    $normBase = str_replace('\\', '/', $baseDirectory) . '/';
    $normFile = str_replace('\\', '/', $filePath);

    if (
        strpos($normFile, $normBase) !== 0 ||
        !is_file($filePath) ||
        !is_readable($filePath)
    ) {
        http_response_code(404);
        exit('Media file not found.');
    }

    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $messageType = $media['message_type'];

    $extMimeMap = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'mp4'  => 'video/mp4',
        'webm' => ($messageType === 'voice' || $messageType === 'audio') ? 'audio/webm' : 'video/webm',
        'mov'  => 'video/quicktime',
        'ogg'  => 'audio/ogg',
        'mp3'  => 'audio/mpeg',
        'm4a'  => 'audio/mp4',
        'wav'  => 'audio/wav',
        'aac'  => 'audio/aac',
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv'
    ];

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($filePath) ?: ($extMimeMap[$extension] ?? 'application/octet-stream');
    } else {
        $mimeType = $extMimeMap[$extension] ?? 'application/octet-stream';
    }

    $allowedMimeTypes = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'video/mp4', 'video/webm', 'video/quicktime',
        'application/pdf', 'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/plain', 'text/csv',
        'audio/webm', 'audio/ogg', 'application/ogg',
        'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/x-wav', 'audio/aac'
    ];

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        http_response_code(415);
        exit('Unsupported media type.');
    }

    if ($messageType === 'voice' && $mimeType === 'video/webm') {
        $mimeType = 'audio/webm';
    }

    if ($messageType === 'voice' && $mimeType === 'application/ogg') {
        $mimeType = 'audio/ogg';
    }

    $download = isset($_GET['download']) && $_GET['download'] === '1';
    $size = filesize($filePath);

    if ($size === false || $size <= 0) {
        http_response_code(404);
        exit('Empty media file.');
    }

    $safeFilename = 'attachment.' . $extension;
    $disposition = ($download || $messageType === 'document') ? 'attachment' : 'inline';

    $start = 0;
    $end = $size - 1;
    $status = 200;

    if (!empty($_SERVER['HTTP_RANGE'])) {
        if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $matches)) {
            if ($matches[1] === '' && $matches[2] === '') {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }

            if ($matches[1] === '') {
                $suffixLength = (int) $matches[2];
                if ($suffixLength <= 0) {
                    http_response_code(416);
                    header("Content-Range: bytes */$size");
                    exit;
                }
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($size - 1, (int) $matches[2]);
                }
            }

            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }

            $status = 206;
        }
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');

    if ($status === 206) {
        header("Content-Range: bytes $start-$end/$size");
    }

    $length = $end - $start + 1;
    header('Content-Length: ' . $length);

    $handle = fopen($filePath, 'rb');
    if (!$handle) {
        http_response_code(500);
        exit('Unable to read media.');
    }

    fseek($handle, $start);

    while ($length > 0 && !feof($handle)) {
        $chunkSize = min(8192, $length);
        $buffer = fread($handle, $chunkSize);
        if ($buffer === false || $buffer === '') {
            break;
        }
        echo $buffer;
        $length -= strlen($buffer);
    }

    fclose($handle);
    exit;

} catch (Throwable $e) {
    error_log('Media view error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to display media.');
}