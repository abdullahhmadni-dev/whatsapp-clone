
<?php

require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function uploadResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// LOGIN CHECK

if (empty($_SESSION['user_id'])) {
    uploadResponse([
        'success' => false,
        'message' => 'Please login first.'
    ], 401);
}

$currentUserId = (int) $_SESSION['user_id'];

// POST ONLY

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    uploadResponse([
        'success' => false,
        'message' => 'Invalid request method.'
    ], 405);
}

// CSRF SECURITY

try {
    verify_csrf();
} catch (Throwable $e) {
    uploadResponse([
        'success' => false,
        'message' => 'Security verification failed. Refresh the page.'
    ], 403);
}

// CHAT ID

$chatId = (int) ($_POST['chat_id'] ?? 0);

if ($chatId <= 0) {
    uploadResponse([
        'success' => false,
        'message' => 'Invalid chat ID.'
    ], 400);
}

// VERIFY CHAT MEMBERSHIP

$stmt = $conn->prepare(
    "SELECT COUNT(*)
     FROM chat_members
     WHERE chat_id = ?
       AND user_id = ?
       AND left_at IS NULL"
);

$stmt->execute([$chatId, $currentUserId]);

if (!(int) $stmt->fetchColumn()) {
    uploadResponse([
        'success' => false,
        'message' => 'You are not a member of this chat.'
    ], 403);
}

// CHECK FILE

if (
    !isset($_FILES['media_file']) ||
    !is_array($_FILES['media_file'])
) {
    uploadResponse([
        'success' => false,
        'message' => 'Please select a file.'
    ], 422);
}

$file = $_FILES['media_file'];

if ($file['error'] !== UPLOAD_ERR_OK) {
    uploadResponse([
        'success' => false,
        'message' => 'File upload failed. Please try again.'
    ], 422);
}

if (!is_uploaded_file($file['tmp_name'])) {
    uploadResponse([
        'success' => false,
        'message' => 'Invalid uploaded file.'
    ], 422);
}

// FILE CATEGORY

$category = $_POST['media_type'] ?? '';

$limits = [
    'image' => 10 * 1024 * 1024,
    'video' => 50 * 1024 * 1024,
    'document' => 20 * 1024 * 1024,
    'voice' => 10 * 1024 * 1024
];

if (!isset($limits[$category])) {
    uploadResponse([
        'success' => false,
        'message' => 'Invalid media category.'
    ], 422);
}

// FILE SIZE

if ($file['size'] <= 0 || $file['size'] > $limits[$category]) {
    uploadResponse([
        'success' => false,
        'message' => 'File size exceeds the allowed limit.'
    ], 422);
}

// VERIFY REAL MIME TYPE

if (!class_exists('finfo')) {
    uploadResponse([
        'success' => false,
        'message' => 'File verification is unavailable on this server.'
    ], 500);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($file['tmp_name']);

$allowedTypes = [

    'image' => [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ],

    'video' => [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov'
    ],

    'document' => [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt',
        'text/csv' => 'csv'
    ],

    'voice' => [
        'audio/webm' => 'webm',
        'video/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/aac' => 'aac'
    ]

];

if (!isset($allowedTypes[$category][$mimeType])) {
    uploadResponse([
        'success' => false,
        'message' => 'This file type is not supported.'
    ], 422);
}

$extension = $allowedTypes[$category][$mimeType];

// CREATE STORAGE DIRECTORY

$folderNames = [
    'image' => 'images',
    'video' => 'videos',
    'document' => 'documents',
    'voice' => 'voice'
];

$folderName = $folderNames[$category];

$uploadDirectory = __DIR__ .
    '/../uploads/chat_media/' .
    $folderName . '/';

if (
    !is_dir($uploadDirectory) &&
    !mkdir($uploadDirectory, 0755, true)
) {
    uploadResponse([
        'success' => false,
        'message' => 'Unable to create upload directory.'
    ], 500);
}

// GENERATE SAFE UNIQUE FILE NAME

$fileName = bin2hex(random_bytes(24)) . '.' . $extension;

$destination = $uploadDirectory . $fileName;

$relativePath = 'uploads/chat_media/' .
    $folderName . '/' . $fileName;

// MOVE FILE AND SAVE MESSAGE

try {

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        uploadResponse([
            'success' => false,
            'message' => 'Unable to save uploaded file.'
        ], 500);
    }

    $conn->beginTransaction();

    $stmt = $conn->prepare(
        "INSERT INTO messages
            (chat_id, sender_id, message_type, message_body)
         VALUES (?, ?, ?, ?)"
    );

    $stmt->execute([
        $chatId,
        $currentUserId,
        $category,
        $relativePath
    ]);

    $messageId = (int) $conn->lastInsertId();

    $stmt = $conn->prepare(
        "UPDATE chats
         SET updated_at = CURRENT_TIMESTAMP
         WHERE id = ?"
    );

    $stmt->execute([$chatId]);

    $stmt = $conn->prepare(
        "SELECT created_at
         FROM messages
         WHERE id = ?"
    );

    $stmt->execute([$messageId]);

    $createdAt = $stmt->fetchColumn();

    $conn->commit();

    uploadResponse([
        'success' => true,
        'message' => [
            'id' => $messageId,
            'sender_id' => $currentUserId,
            'message_type' => $category,
            'body' => $relativePath,
            'file_name' => basename($file['name']),
            'mime_type' => $mimeType,
            'time' => date('h:i A', strtotime($createdAt))
        ]
    ]);

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    if (is_file($destination)) {
        unlink($destination);
    }

    error_log('Media upload error: ' . $e->getMessage());

    uploadResponse([
        'success' => false,
        'message' => 'Unable to upload media. Please try again.'
    ], 500);
}
