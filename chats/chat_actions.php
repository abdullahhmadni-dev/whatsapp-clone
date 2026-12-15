
<?php

require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');


// JSON Response Helper
function actionResponse(
    bool $success,
    string $message,
    array $data = [],
    int $statusCode = 200
): void {

    http_response_code($statusCode);

    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    exit;
}


// Authentication
if (empty($_SESSION['user_id'])) {
    actionResponse(false, 'Please login first.', [], 401);
}


// Request Validation
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    actionResponse(false, 'Invalid request method.', [], 405);
}


// CSRF Protection
$token = $_POST['csrf_token'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $token)
) {
    actionResponse(false, 'Invalid security token. Refresh the page.', [], 403);
}


// User and Action Details
$userId = (int) $_SESSION['user_id'];

$action = $_POST['action'] ?? '';

$messageId = filter_var(
    $_POST['message_id'] ?? null,
    FILTER_VALIDATE_INT
);

$allowedActions = [
    'reply_preview',
    'edit',
    'delete',
    'star',
    'unstar',
    'pin',
    'unpin',
    'forward'
];

if (!is_string($action) || !in_array($action, $allowedActions, true)) {
    actionResponse(false, 'Invalid action.');
}

if (!$messageId || $messageId < 1) {
    actionResponse(false, 'Invalid message ID.');
}


try {

    // Verify Message and Chat Membership
    $stmt = $conn->prepare("
        SELECT m.*
        FROM messages m
        INNER JOIN chat_members cm
            ON cm.chat_id = m.chat_id
            AND cm.user_id = ?
            AND cm.left_at IS NULL
        WHERE m.id = ?
        LIMIT 1
    ");

    $stmt->execute([$userId, $messageId]);

    $message = $stmt->fetch();

    if (!$message) {
        actionResponse(
            false,
            'Message not found or access denied.',
            [],
            404
        );
    }

    $chatId = (int) $message['chat_id'];

    $isSender = (int) $message['sender_id'] === $userId;

    $isDeleted = (int) $message['is_deleted'] === 1;


    switch ($action) {

        // REPLY PREVIEW
        case 'reply_preview':

            if ($isDeleted) {
                actionResponse(false, 'Deleted messages cannot be replied to.');
            }

            actionResponse(true, 'Reply selected.', [
                'message_id' => (int) $message['id'],
                'sender_id' => (int) $message['sender_id'],
                'message_body' => $message['message_body'],
                'message_type' => $message['message_type']
            ]);

            break;


        // EDIT MESSAGE
        case 'edit':

            if (!$isSender) {
                actionResponse(false, 'You can only edit your own messages.', [], 403);
            }

            if ($isDeleted) {
                actionResponse(false, 'Deleted messages cannot be edited.');
            }

            if ($message['message_type'] !== 'text') {
                actionResponse(false, 'Only text messages can be edited.');
            }

            $newBody = $_POST['message_body'] ?? null;

            if (!is_string($newBody)) {
                actionResponse(false, 'Invalid message content.');
            }

            $newBody = trim($newBody);

            if (
                $newBody === '' ||
                mb_strlen($newBody, 'UTF-8') > 5000
            ) {
                actionResponse(false, 'Message must contain 1–5000 characters.');
            }

            if ($newBody === $message['message_body']) {
                actionResponse(true, 'No changes were made.');
            }

            $conn->beginTransaction();

            // Save Previous Message
            $history = $conn->prepare("
                INSERT INTO message_edits
                    (message_id, old_message_body)
                VALUES (?, ?)
            ");

            $history->execute([
                $messageId,
                $message['message_body']
            ]);

            // Update Message
            $update = $conn->prepare("
                UPDATE messages
                SET message_body = ?,
                    is_edited = 1,
                    edited_at = NOW()
                WHERE id = ?
                    AND sender_id = ?
                    AND is_deleted = 0
                    AND message_body <=> ?
            ");

            $update->execute([
                $newBody,
                $messageId,
                $userId,
                $message['message_body']
            ]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Message update failed.');
            }

            $conn->commit();

            actionResponse(true, 'Message edited successfully.');

            break;


        // DELETE MESSAGE
        case 'delete':

            if (!$isSender) {
                actionResponse(false, 'You can only delete your own messages.', [], 403);
            }

            if ($isDeleted) {
                actionResponse(false, 'Message is already deleted.');
            }

            $stmt = $conn->prepare("
                UPDATE messages
                SET is_deleted = 1,
                    deleted_at = NOW(),
                    message_body = 'This message was deleted'
                WHERE id = ?
                    AND sender_id = ?
                    AND is_deleted = 0
            ");

            $stmt->execute([$messageId, $userId]);

            if ($stmt->rowCount() !== 1) {
                actionResponse(false, 'Message could not be deleted.');
            }

            actionResponse(true, 'Message deleted successfully.');

            break;


        // STAR MESSAGE
        case 'star':

            if ($isDeleted) {
                actionResponse(false, 'Deleted messages cannot be starred.');
            }

            $stmt = $conn->prepare("
                INSERT IGNORE INTO starred_messages
                    (user_id, message_id)
                VALUES (?, ?)
            ");

            $stmt->execute([$userId, $messageId]);

            actionResponse(true, 'Message starred successfully.');

            break;


        // UNSTAR MESSAGE
        case 'unstar':

            $stmt = $conn->prepare("
                DELETE FROM starred_messages
                WHERE user_id = ?
                    AND message_id = ?
            ");

            $stmt->execute([$userId, $messageId]);

            actionResponse(true, 'Message unstarred successfully.');

            break;


        // PIN MESSAGE
        case 'pin':

            if ($isDeleted) {
                actionResponse(false, 'Deleted messages cannot be pinned.');
            }

            $stmt = $conn->prepare("
                INSERT IGNORE INTO pinned_messages
                    (chat_id, message_id, pinned_by)
                VALUES (?, ?, ?)
            ");

            $stmt->execute([
                $chatId,
                $messageId,
                $userId
            ]);

            actionResponse(true, 'Message pinned successfully.');

            break;


        // UNPIN MESSAGE
        case 'unpin':

            $stmt = $conn->prepare("
                DELETE FROM pinned_messages
                WHERE chat_id = ?
                    AND message_id = ?
            ");

            $stmt->execute([$chatId, $messageId]);

            actionResponse(true, 'Message unpinned successfully.');

            break;


        // FORWARD MESSAGE
        case 'forward':

            if ($isDeleted) {
                actionResponse(false, 'Deleted messages cannot be forwarded.');
            }

            $destinationChatId = filter_var(
                $_POST['destination_chat_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$destinationChatId || $destinationChatId < 1) {
                actionResponse(false, 'Invalid destination chat.');
            }

            if ($message['message_type'] !== 'text') {
                actionResponse(
                    false,
                    'Currently, only text messages can be forwarded.'
                );
            }

            // Verify Destination Membership
            $memberCheck = $conn->prepare("
                SELECT 1
                FROM chat_members
                WHERE chat_id = ?
                    AND user_id = ?
                    AND left_at IS NULL
                LIMIT 1
            ");

            $memberCheck->execute([
                $destinationChatId,
                $userId
            ]);

            if (!$memberCheck->fetchColumn()) {
                actionResponse(
                    false,
                    'You are not a member of that chat.',
                    [],
                    403
                );
            }

            // Forward Transaction
            $conn->beginTransaction();

            $forward = $conn->prepare("
                INSERT INTO messages (
                    chat_id,
                    sender_id,
                    message_type,
                    message_body,
                    forwarded_from
                )
                VALUES (?, ?, 'text', ?, ?)
            ");

            $forward->execute([
                $destinationChatId,
                $userId,
                $message['message_body'],
                $messageId
            ]);

            $newMessageId = (int) $conn->lastInsertId();

            $updateChat = $conn->prepare("
                UPDATE chats
                SET updated_at = NOW()
                WHERE id = ?
            ");

            $updateChat->execute([$destinationChatId]);

            $conn->commit();

            actionResponse(true, 'Message forwarded successfully.', [
                'message_id' => $newMessageId,
                'destination_chat_id' => (int) $destinationChatId
            ]);

            break;

    }


} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Chat action error: ' . $e->getMessage());

    actionResponse(
        false,
        'Something went wrong. Please try again.',
        [],
        500
    );

}
