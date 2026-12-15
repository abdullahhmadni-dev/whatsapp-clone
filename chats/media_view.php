
<?php
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Please log in first.');
}

$currentUserId = (int) $_SESSION['user_id'];
$messageId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($messageId <= 0) {
    http_response_code(400);
    exit('Invalid media request.');
}

try {
    // Get media only if the current user is an active member of its chat.
    $stmt = $conn->prepare(
        "SELECT m.message_body, m.message_type
         FROM messages m
         INNER JOIN chat_members cm
            ON cm.chat_id = m.chat_id
           AND cm.user_id = ?
           AND cm.left_at IS NULL
         WHERE m.id = ?
           AND m.is_deleted = 0
           AND m.message_type IN ('image', 'video', 'document', 'audio', 'voice')
         LIMIT 1"
    );

    $stmt->execute([$currentUserId, $messageId]);
    $media = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$media) {
        http_response_code(404);
        exit('Media not found or access denied.');
    }

    // media_upload.php stores a relative path in message_body.
    $relativePath = str_replace('\\', '/', $media['message_body']);
    $relativePath = ltrim($relativePath, '/');

    // Only allow files inside uploads/chat_media.
    if (
        strpos($relativePath, 'uploads/chat_media/') !== 0 ||
        strpos($relativePath, '..') !== false
    ) {
        http_response_code(403);
        exit('Invalid media path.');
    }

    $baseDirectory = realpath(__DIR__ . '/../uploads/chat_media');
    $filePath = realpath(__DIR__ . '/../' . $relativePath);

    if (
        !$baseDirectory ||
        !$filePath ||
        strpos($filePath, $baseDirectory . DIRECTORY_SEPARATOR) !== 0 ||
        !is_file($filePath) ||
        !is_readable($filePath)
    ) {
        http_response_code(404);
        exit('Media file not found.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($filePath) ?: 'application/octet-stream';

    $allowedMimeTypes = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'video/mp4',
        'video/webm',
        'video/quicktime',
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/plain',
        'text/csv',
        'audio/webm',
        'audio/ogg',
        'audio/mpeg',
        'audio/mp4',
        'audio/wav',
        'audio/aac'
    ];

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        http_response_code(415);
        exit('Unsupported media type.');
    }

    $download = isset($_GET['download']) && $_GET['download'] === '1';

    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $safeFilename = 'attachment' . ($extension ? '.' . $extension : '');

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . filesize($filePath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $disposition = ($download || $media['message_type'] === 'document')
        ? 'attachment'
        : 'inline';

    header(
        'Content-Disposition: ' . $disposition .
        '; filename="' . $safeFilename . '"'
    );

    readfile($filePath);
    exit;

} catch (Throwable $e) {
    error_log('Media view error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to display this media.');
}
