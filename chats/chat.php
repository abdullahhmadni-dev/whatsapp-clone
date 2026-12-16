<?php
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('../auth/login.php');
}

$currentUserId = (int) $_SESSION['user_id'];

function chatEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function chatInitial($name): string
{
    $name = trim((string) $name);
    return $name !== '' ? strtoupper(substr($name, 0, 1)) : '?';
}

function chatJsonResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$isAjaxMessages = (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['ajax'] ?? '') === 'messages'
);

$isAjaxSend = (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['send_message'])
);

$chatId = isset($_GET['chat_id']) ? (int) $_GET['chat_id'] : 0;

if ($chatId <= 0) {
    if ($isAjaxMessages || $isAjaxSend) {
        chatJsonResponse([
            'success' => false,
            'message' => 'Invalid chat ID.'
        ], 400);
    }

    redirect('../index.php');
}

$error = '';
$activeChat = null;
$messages = [];
$conversations = [];
$savedContacts = [];
$otherName = 'Chat';
$csrfToken = csrf_token();

try {

    $stmt = $conn->prepare(
        "SELECT
            c.id AS chat_id,
            c.updated_at,
            other_member.user_id AS other_user_id,
            u.username,
            u.display_name,
            u.phone_number,
            u.profile_picture,
            u.about,
            u.is_online,
            u.last_seen,
            ct.contact_name
         FROM chats c
         INNER JOIN chat_members me
            ON me.chat_id = c.id
           AND me.user_id = ?
           AND me.left_at IS NULL
         INNER JOIN chat_members other_member
            ON other_member.chat_id = c.id
           AND other_member.user_id != ?
           AND other_member.left_at IS NULL
         INNER JOIN users u
            ON u.id = other_member.user_id
         LEFT JOIN contacts ct
            ON ct.user_id = ?
           AND ct.contact_user_id = other_member.user_id
         WHERE c.id = ?
           AND c.chat_type = 'private'
         LIMIT 1"
    );

    $stmt->execute([
        $currentUserId,
        $currentUserId,
        $currentUserId,
        $chatId
    ]);

    $activeChat = $stmt->fetch();

    if (!$activeChat) {
        if ($isAjaxMessages || $isAjaxSend) {
            chatJsonResponse([
                'success' => false,
                'message' => 'Chat not found or access denied.'
            ], 403);
        }

        http_response_code(403);
        exit('You do not have permission to access this chat.');
    }

    $otherUserId = (int) $activeChat['other_user_id'];

    $otherName = !empty($activeChat['contact_name'])
        ? $activeChat['contact_name']
        : (!empty($activeChat['display_name'])
            ? $activeChat['display_name']
            : $activeChat['username']);

    if ($isAjaxMessages) {

        $afterId = max(0, (int) ($_GET['after_id'] ?? 0));

        $stmt = $conn->prepare(
            "SELECT
                m.id,
                m.sender_id,
                m.message_type,
                m.message_body,
                m.created_at,
                m.is_edited
             FROM messages m
             WHERE m.chat_id = ?
               AND m.id > ?
               AND m.is_deleted = 0
             ORDER BY m.id ASC
             LIMIT 100"
        );

        $stmt->execute([$chatId, $afterId]);

        $newMessages = [];

        foreach ($stmt->fetchAll() as $message) {
            $newMessages[] = [
                'id' => (int) $message['id'],
                'sender_id' => (int) $message['sender_id'],
                'message_type' => $message['message_type'] ?: 'text',
                'body' => $message['message_body'],
                'time' => date(
                    'h:i A',
                    strtotime($message['created_at'])
                ),
                'is_edited' => (bool) $message['is_edited']
            ];
        }

        chatJsonResponse([
            'success' => true,
            'messages' => $newMessages
        ]);
    }

    if ($isAjaxSend) {

        verify_csrf();

        $messageBody = trim($_POST['message_body'] ?? '');

        if ($messageBody === '') {
            chatJsonResponse([
                'success' => false,
                'message' => 'Please type a message first.'
            ], 422);
        }

        if (mb_strlen($messageBody, 'UTF-8') > 5000) {
            chatJsonResponse([
                'success' => false,
                'message' => 'Message cannot exceed 5000 characters.'
            ], 422);
        }

        $conn->beginTransaction();

        try {

            $stmt = $conn->prepare(
                "INSERT INTO messages
                    (chat_id, sender_id, message_type, message_body)
                 VALUES (?, ?, 'text', ?)"
            );

            $stmt->execute([
                $chatId,
                $currentUserId,
                $messageBody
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

            try {
                $stmt = $conn->prepare(
                    "INSERT INTO notifications
                        (user_id, notification_type, title,
                         notification_body, related_id)
                     VALUES (?, 'message', ?, ?, ?)"
                );

                $stmt->execute([
                    $otherUserId,
                    $otherName,
                    mb_substr($messageBody, 0, 200, 'UTF-8'),
                    $chatId
                ]);

            } catch (Throwable $notificationError) {
                error_log(
                    'Notification error: ' .
                    $notificationError->getMessage()
                );
            }

            chatJsonResponse([
                'success' => true,
                'message' => [
                    'id' => $messageId,
                    'sender_id' => $currentUserId,
                    'message_type' => 'text',
                    'body' => $messageBody,
                    'time' => date('h:i A', strtotime($createdAt)),
                    'is_edited' => false
                ]
            ]);

        } catch (Throwable $e) {

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log('Message sending error: ' . $e->getMessage());

            chatJsonResponse([
                'success' => false,
                'message' => 'Unable to send message. Please try again.'
            ], 500);
        }
    }

    $stmt = $conn->prepare(
        "SELECT
            m.id,
            m.sender_id,
            m.message_type,
            m.message_body,
            m.created_at,
            m.is_edited,
            m.is_deleted
         FROM messages m
         WHERE m.chat_id = ?
         ORDER BY m.id ASC"
    );

    $stmt->execute([$chatId]);
    $messages = $stmt->fetchAll();

    $stmt = $conn->prepare(
        "SELECT
            c.id AS chat_id,
            c.updated_at,
            u.id AS other_user_id,
            u.username,
            u.display_name,
            u.profile_picture,
            ct.contact_name,
            (
                SELECT m.message_body
                FROM messages m
                WHERE m.chat_id = c.id
                  AND m.is_deleted = 0
                ORDER BY m.id DESC
                LIMIT 1
            ) AS last_message
         FROM chats c
         INNER JOIN chat_members me
            ON me.chat_id = c.id
           AND me.user_id = ?
           AND me.left_at IS NULL
         INNER JOIN chat_members other_member
            ON other_member.chat_id = c.id
           AND other_member.user_id != ?
           AND other_member.left_at IS NULL
         INNER JOIN users u
            ON u.id = other_member.user_id
         LEFT JOIN contacts ct
            ON ct.user_id = ?
           AND ct.contact_user_id = other_member.user_id
         WHERE c.chat_type = 'private'
         ORDER BY c.updated_at DESC"
    );

    $stmt->execute([
        $currentUserId,
        $currentUserId,
        $currentUserId
    ]);

    $conversations = $stmt->fetchAll();

    $stmt = $conn->prepare(
        "SELECT
            u.id,
            u.username,
            u.display_name,
            u.phone_number,
            u.profile_picture,
            ct.contact_name
         FROM contacts ct
         INNER JOIN users u
            ON u.id = ct.contact_user_id
         WHERE ct.user_id = ?
           AND u.id != ?
           AND NOT EXISTS (
                SELECT 1
                FROM chats c
                INNER JOIN chat_members me
                    ON me.chat_id = c.id
                   AND me.user_id = ?
                   AND me.left_at IS NULL
                INNER JOIN chat_members other_member
                    ON other_member.chat_id = c.id
                   AND other_member.user_id = u.id
                   AND other_member.left_at IS NULL
                WHERE c.chat_type = 'private'
           )
         ORDER BY COALESCE(
            ct.contact_name,
            u.display_name,
            u.username
         ) ASC"
    );

    $stmt->execute([
        $currentUserId,
        $currentUserId,
        $currentUserId
    ]);

    $savedContacts = $stmt->fetchAll();

} catch (Throwable $e) {

    error_log('Chat page error: ' . $e->getMessage());

    if ($isAjaxMessages || $isAjaxSend) {
        chatJsonResponse([
            'success' => false,
            'message' => 'Server error. Please try again.'
        ], 500);
    }

    $error = 'Something went wrong while loading this chat.';
}

$profilePicture = $activeChat['profile_picture'] ?? '';
$phoneNumber = $activeChat['phone_number'] ?? '';
$isOnline = !empty($activeChat['is_online']);

$lastMessageId = !empty($messages)
    ? (int) end($messages)['id']
    : 0;

?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title><?= chatEscape($otherName) ?> | WhatsApp Clone</title>
<link rel="stylesheet" href="../assets/css/calls.css">

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #0b141a;
    color: #e9edef;
    height: 100vh;
    overflow: hidden;
}

.app {
    display: flex;
    width: 100%;
    height: 100vh;
    background: #111b21;
}

/* SIDEBAR */

.sidebar {
    width: 360px;
    min-width: 300px;
    background: #111b21;
    border-right: 1px solid #2a3942;
    display: flex;
    flex-direction: column;
}

.sidebar-header {
    height: 65px;
    background: #202c33;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 18px;
}

.brand {
    font-size: 21px;
    font-weight: bold;
    color: #00a884;
}

.sidebar-header a {
    text-decoration: none;
    color: #aebac1;
    font-size: 13px;
}

.search-area {
    padding: 12px;
    background: #111b21;
}

.search-area input {
    width: 100%;
    border: none;
    outline: none;
    background: #202c33;
    color: #e9edef;
    padding: 11px 15px;
    border-radius: 8px;
    font-size: 14px;
}

.search-area input::placeholder {
    color: #8696a0;
}

.section-heading {
    padding: 12px 16px 8px;
    color: #00a884;
    font-size: 12px;
    font-weight: bold;
    text-transform: uppercase;
}

.chat-list {
    overflow-y: auto;
    flex: 1;
}

.chat-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 15px;
    text-decoration: none;
    color: #e9edef;
    border-bottom: 1px solid #202c33;
}

.chat-item:hover,
.chat-item.active {
    background: #202c33;
}

.avatar {
    width: 48px;
    height: 48px;
    min-width: 48px;
    border-radius: 50%;
    background: #37474f;
    color: #e9edef;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 19px;
    font-weight: bold;
    overflow: hidden;
}

.avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.chat-info {
    min-width: 0;
    flex: 1;
}

.chat-name {
    font-size: 15px;
    font-weight: 600;
    margin-bottom: 6px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    color: #e9edef;
}

.chat-preview {
    color: #8696a0;
    font-size: 13px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.empty-list {
    padding: 15px;
    color: #8696a0;
    font-size: 13px;
}

.contact-form {
    margin: 0;
}

.contact-form button {
    width: 100%;
    border: none;
    background: transparent;
    text-align: left;
    cursor: pointer;
    font: inherit;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0;
}

/* MAIN CHAT */

.main-chat {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    background: #0b141a;
}

.chat-header {
    height: 65px;
    background: #202c33;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 20px;
    border-bottom: 1px solid #2a3942;
    position: relative;
    z-index: 20;
}

.header-info {
    flex: 1;
    min-width: 0;
}

.header-name {
    font-size: 16px;
    font-weight: 600;
    color: #e9edef;
}

.header-status {
    margin-top: 4px;
    font-size: 12px;
    color: #8696a0;
}

/* MESSAGES */

.messages {
    flex: 1;
    overflow-y: auto;
    padding: 25px 7%;
    display: flex;
    flex-direction: column;
    gap: 9px;
    background-color: #0b141a;
    background-image: radial-gradient(#26343c 0.6px, transparent 0.6px);
    background-size: 18px 18px;
}

.date-note {
    align-self: center;
    background: #182229;
    color: #aebac1;
    padding: 7px 13px;
    border-radius: 8px;
    font-size: 12px;
    margin-bottom: 12px;
}

.message {
    max-width: 70%;
    min-width: 90px;
    padding: 9px 11px 6px;
    border-radius: 8px;
    box-shadow: 0 1px 1px rgba(0,0,0,.2);
    word-wrap: break-word;
    overflow-wrap: anywhere;
    cursor: pointer;
    transition: outline .15s ease;
}

.message.sent {
    align-self: flex-end;
    background: #005c4b;
    border-top-right-radius: 2px;
}

.message.received {
    align-self: flex-start;
    background: #202c33;
    border-top-left-radius: 2px;
}

.message.selected {
    outline: 2px solid #00a884;
    outline-offset: 2px;
}

.message-body {
    font-size: 14px;
    line-height: 1.5;
    color: #e9edef;
    white-space: pre-wrap;
}

.message-meta {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 5px;
    margin-top: 4px;
    color: #aebac1;
    font-size: 10px;
}

.edited-label {
    font-style: italic;
}

.deleted-message {
    color: #aebac1;
    font-style: italic;
}

.empty-messages {
    margin: auto;
    background: #202c33;
    padding: 18px 25px;
    border-radius: 10px;
    color: #aebac1;
    text-align: center;
}

/* MEDIA */

.message-media {
    display: block;
    max-width: 100%;
    width: 300px;
    max-height: 300px;
    object-fit: contain;
    border-radius: 7px;
    margin-bottom: 5px;
    background: rgba(0,0,0,.15);
}

.message video.message-media {
    width: 320px;
}

.message audio {
    display: block;
    max-width: 260px;
    width: 100%;
    margin: 5px 0;
}

.document-link {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 180px;
    max-width: 280px;
    padding: 12px;
    border-radius: 7px;
    background: #2a3942;
    text-decoration: none;
    color: #e9edef;
    overflow-wrap: anywhere;
}

.document-icon {
    font-size: 26px;
}

.document-info {
    min-width: 0;
}

.document-title {
    font-size: 13px;
    font-weight: bold;
}

.document-subtitle {
    font-size: 11px;
    color: #aebac1;
    margin-top: 4px;
}

/* CHAT MENU */

.chat-menu {
    position: relative;
    margin-left: auto;
    flex-shrink: 0;
}

.chat-menu-toggle {
    width: 40px;
    height: 40px;
    border: none;
    border-radius: 50%;
    background: transparent;
    color: #aebac1;
    font-size: 26px;
    line-height: 1;
    cursor: pointer;
}

.chat-menu-toggle:hover {
    background: #2a3942;
}

.chat-menu-dropdown {
    display: none;
    position: absolute;
    top: 48px;
    right: 0;
    width: 200px;
    padding: 6px;
    background: #233039;
    border: 1px solid #37474f;
    border-radius: 8px;
    box-shadow: 0 4px 18px rgba(0,0,0,.35);
    z-index: 1000;
}

.chat-menu.open .chat-menu-dropdown {
    display: block;
}

.chat-menu-hint {
    padding: 9px 12px;
    color: #8696a0;
    font-size: 12px;
    border-bottom: 1px solid #37474f;
    margin-bottom: 4px;
}

.chat-menu-dropdown button {
    display: block;
    width: 100%;
    padding: 11px 12px;
    border: none;
    border-radius: 5px;
    background: transparent;
    text-align: left;
    color: #e9edef;
    font-size: 14px;
    cursor: pointer;
}

.chat-menu-dropdown button:hover:not(:disabled) {
    background: #2a3942;
}

.chat-menu-dropdown button:disabled {
    opacity: .4;
    cursor: not-allowed;
}

/* COMPOSER */

.composer {
    min-height: 70px;
    background: #202c33;
    padding: 12px 20px;
    display: flex;
    align-items: center;
    gap: 10px;
    position: relative;
}

.composer-inner {
    flex: 1;
    min-width: 0;
}

.composer textarea {
    width: 100%;
    resize: none;
    border: none;
    outline: none;
    border-radius: 9px;
    background: #2a3942;
    color: #e9edef;
    padding: 13px 16px;
    font-family: inherit;
    font-size: 14px;
    min-height: 44px;
    max-height: 120px;
}

.composer textarea::placeholder {
    color: #8696a0;
}

.reply-preview {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    background: #2a3942;
    border-left: 4px solid #00a884;
    padding: 9px 12px;
    margin-bottom: 8px;
    border-radius: 6px;
}

.reply-preview-content {
    min-width: 0;
    flex: 1;
}

.reply-preview-title {
    color: #00a884;
    font-size: 12px;
    font-weight: bold;
    margin-bottom: 4px;
}

.reply-preview-text {
    color: #c5d1d7;
    font-size: 13px;
    overflow-wrap: anywhere;
}

.cancel-reply {
    border: none;
    background: transparent;
    cursor: pointer;
    font-size: 20px;
    color: #8696a0;
}

.send-button {
    border: none;
    background: #00a884;
    color: white;
    width: 45px;
    height: 45px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 19px;
    flex-shrink: 0;
}

.send-button:hover {
    background: #06cf9c;
}

.send-button:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.tool-button {
    width: 40px;
    height: 40px;
    border: none;
    background: transparent;
    color: #aebac1;
    border-radius: 50%;
    font-size: 23px;
    cursor: pointer;
    flex-shrink: 0;
}

.tool-button:hover {
    background: #2a3942;
}

.error-message {
    background: #512c32;
    color: #ffb8c0;
    padding: 10px 15px;
    font-size: 13px;
    text-align: center;
}

.send-error {
    color: #ffb8c0;
    background: #512c32;
    padding: 8px 15px;
    font-size: 12px;
    display: none;
}

.mobile-back {
    display: none;
    text-decoration: none;
    color: #aebac1;
    font-size: 22px;
}

/* ATTACHMENT MENU */

.attachment-wrapper,
.emoji-wrapper {
    position: relative;
    flex-shrink: 0;
}

.attachment-menu,
.emoji-menu {
    display: none;
    position: absolute;
    bottom: 55px;
    left: 0;
    width: 210px;
    padding: 7px;
    background: #233039;
    border: 1px solid #37474f;
    border-radius: 10px;
    box-shadow: 0 4px 18px rgba(0,0,0,.35);
    z-index: 100;
}

.attachment-menu.open,
.emoji-menu.open {
    display: block;
}

.attachment-menu button {
    width: 100%;
    padding: 11px;
    display: flex;
    gap: 10px;
    align-items: center;
    border: none;
    background: transparent;
    text-align: left;
    border-radius: 6px;
    cursor: pointer;
    color: #e9edef;
    font-size: 13px;
}

.attachment-menu button:hover,
.emoji-menu button:hover {
    background: #2a3942;
}

.attachment-menu span {
    font-size: 19px;
}

/* EMOJI MENU */

.emoji-menu {
    width: 230px;
    display: none;
    grid-template-columns: repeat(6, 1fr);
    gap: 4px;
}

.emoji-menu.open {
    display: grid;
}

.emoji-menu button {
    border: none;
    background: transparent;
    border-radius: 5px;
    padding: 6px;
    font-size: 20px;
    cursor: pointer;
}

/* FILE PREVIEW */

.file-preview {
    display: none;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    background: #202c33;
    border-top: 1px solid #37474f;
}

.file-preview img,
.file-preview video {
    max-width: 75px;
    max-height: 65px;
    border-radius: 6px;
    object-fit: cover;
}

.preview-details {
    flex: 1;
    min-width: 0;
}

.preview-name {
    font-size: 13px;
    font-weight: bold;
    overflow-wrap: anywhere;
    color: #e9edef;
}

.preview-size {
    font-size: 11px;
    color: #8696a0;
    margin-top: 4px;
}

.preview-actions {
    display: flex;
    gap: 7px;
}

.preview-actions button {
    border: none;
    border-radius: 6px;
    padding: 8px 12px;
    cursor: pointer;
    font-size: 12px;
}

.preview-cancel {
    background: #37474f;
    color: #e9edef;
}

.preview-send {
    background: #00a884;
    color: white;
}

/* RECORDING BAR */

.recording-bar {
    display: none;
    align-items: center;
    gap: 12px;
    flex: 1;
    background: #2a3942;
    padding: 10px 13px;
    border-radius: 8px;
}

.recording-dot {
    width: 10px;
    height: 10px;
    background: #e53935;
    border-radius: 50%;
    animation: pulse 1s infinite;
}

@keyframes pulse {
    50% { opacity: .3; }
}

.recording-time {
    flex: 1;
    font-size: 14px;
    color: #e9edef;
}

.recording-bar button {
    border: none;
    background: transparent;
    cursor: pointer;
    font-size: 18px;
    color: #aebac1;
}

.recording-preview {
    display: none;
    align-items: center;
    gap: 8px;
    flex: 1;
    background: #2a3942;
    border-radius: 8px;
    padding: 7px;
}

.recording-preview audio {
    flex: 1;
    min-width: 0;
    width: 100%;
}

.recording-preview button {
    border: none;
    background: transparent;
    color: #e9edef;
    padding: 7px;
    cursor: pointer;
    font-size: 18px;
}

/* CALL BUTTONS */

.call-actions {
    display: flex;
    align-items: center;
    gap: 8px;
}

.call-action-button {
    width: 38px;
    height: 38px;
    border: none;
    border-radius: 50%;
    background: transparent;
    color: #aebac1;
    font-size: 19px;
    cursor: pointer;
}

.call-action-button:hover {
    background: #2a3942;
}

/* CALL MODAL */

.call-modal {
    background: rgba(0,0,0,.75);
}

.call-panel {
    background: #202c33;
    color: #e9edef;
    border: 1px solid #37474f;
}

.call-close {
    color: #e9edef;
}

.call-status {
    color: #aebac1;
}

.call-remote-avatar {
    background: #37474f;
    color: #e9edef;
}

.call-controls button {
    cursor: pointer;
}

/* MOBILE */

@media (max-width: 700px) {

    .sidebar {
        width: 115px;
        min-width: 115px;
    }

    .sidebar-header {
        padding: 0 8px;
    }

    .brand {
        font-size: 15px;
    }

    .sidebar-header a {
        font-size: 11px;
    }

    .search-area {
        padding: 7px;
    }

    .search-area input {
        padding: 9px 6px;
        font-size: 11px;
    }

    .section-heading {
        padding: 9px 7px;
        font-size: 10px;
    }

    .chat-item {
        padding: 10px 5px;
        flex-direction: column;
        gap: 5px;
        text-align: center;
    }

    .contact-form button {
        flex-direction: column;
        text-align: center;
    }

    .avatar {
        width: 40px;
        height: 40px;
        min-width: 40px;
        font-size: 15px;
    }

    .chat-name {
        font-size: 11px;
        margin-bottom: 3px;
    }

    .chat-preview {
        font-size: 10px;
    }

    .empty-list {
        padding: 8px;
        font-size: 10px;
    }

    .chat-header {
        padding: 0 8px;
        gap: 7px;
    }

    .chat-header .avatar {
        width: 38px;
        height: 38px;
        min-width: 38px;
    }

    .header-name {
        font-size: 13px;
    }

    .header-status {
        font-size: 10px;
    }

    .chat-menu-toggle {
        width: 35px;
        height: 35px;
    }

    .chat-menu-dropdown {
        width: 185px;
    }

    .messages {
        padding: 15px 8px;
    }

    .message {
        max-width: 88%;
    }

    .message-media {
        width: 220px;
        max-height: 220px;
    }

    .composer {
        padding: 8px;
        gap: 4px;
    }

    .composer textarea {
        font-size: 13px;
        padding: 11px;
    }

    .send-button {
        width: 39px;
        height: 39px;
    }

    .tool-button {
        width: 33px;
        height: 38px;
        font-size: 20px;
    }

    .mobile-back {
        display: inline-block;
    }

    .attachment-menu {
        left: -5px;
        width: 190px;
    }

    .emoji-menu {
        left: -80px;
    }
}

</style>

</head>

<body>

<div class="app">

    <!-- SIDEBAR -->

    <aside class="sidebar">

        <div class="sidebar-header">
            <div class="brand">WhatsApp</div>
            <a href="../index.php">Home</a>
        </div>

        <div class="search-area">
            <input
                type="text"
                id="searchChats"
                placeholder="Search chats or contacts..."
                autocomplete="off"
            >
        </div>

        <div class="section-heading">Chats</div>

        <div class="chat-list" id="chatList">

            <?php if (empty($conversations)): ?>
                <div class="empty-list">No conversations yet.</div>
            <?php endif; ?>

            <?php foreach ($conversations as $conversation): ?>

                <?php
                $conversationName = !empty($conversation['contact_name'])
                    ? $conversation['contact_name']
                    : (!empty($conversation['display_name'])
                        ? $conversation['display_name']
                        : $conversation['username']);

                $preview = $conversation['last_message'] ?? 'No messages yet';
                $picture = $conversation['profile_picture'] ?? '';
                ?>

                <a
                    href="chat.php?chat_id=<?= (int) $conversation['chat_id'] ?>"
                    class="chat-item <?= (int) $conversation['chat_id'] === $chatId ? 'active' : '' ?>"
                    data-search="<?= chatEscape(strtolower($conversationName . ' ' . $preview)) ?>"
                >

                    <div class="avatar">
                        <?php if ($picture): ?>
                            <img
                                src="../<?= chatEscape(ltrim($picture, '/')) ?>"
                                alt=""
                                onerror="this.style.display='none'"
                            >
                        <?php else: ?>
                            <?= chatEscape(chatInitial($conversationName)) ?>
                        <?php endif; ?>
                    </div>

                    <div class="chat-info">
                        <div class="chat-name">
                            <?= chatEscape($conversationName) ?>
                        </div>

                        <div class="chat-preview">
                            <?= chatEscape($preview) ?>
                        </div>
                    </div>

                </a>

            <?php endforeach; ?>

        </div>

    </aside>

    <!-- MAIN CHAT -->

    <main class="main-chat">

        <header class="chat-header">

            <a href="../index.php" class="mobile-back">‹</a>

            <div class="avatar">

                <?php if ($profilePicture): ?>
                    <img
                        src="../<?= chatEscape(ltrim($profilePicture, '/')) ?>"
                        alt=""
                        onerror="this.style.display='none'"
                    >
                <?php else: ?>
                    <?= chatEscape(chatInitial($otherName)) ?>
                <?php endif; ?>

            </div>

            <div class="header-info">

                <div class="header-name">
                    <?= chatEscape($otherName) ?>
                </div>

                <div class="header-status">

                    <?php if ($isOnline): ?>
                        online
                    <?php elseif (!empty($activeChat['last_seen'])): ?>
                        last seen <?= chatEscape(date('d M, h:i A', strtotime($activeChat['last_seen']))) ?>
                    <?php else: ?>
                        <?= chatEscape($phoneNumber) ?>
                    <?php endif; ?>

                </div>

            </div>

            <div class="call-actions">
                <button type="button" class="call-action-button"
                    id="startAudioCall" title="Audio call" aria-label="Start audio call">☎</button>
                <button type="button" class="call-action-button"
                    id="startVideoCall" title="Video call" aria-label="Start video call">▣</button>
            </div>

            <div class="chat-menu" id="chatMenu">

                <button
                    type="button"
                    class="chat-menu-toggle"
                    id="chatMenuToggle"
                    aria-label="Chat options"
                    aria-expanded="false"
                >⋮</button>

                <div class="chat-menu-dropdown" id="chatMenuDropdown">

                    <div class="chat-menu-hint" id="chatMenuHint">
                        Select a message first
                    </div>

                    <button type="button" data-chat-action="reply_preview" disabled>
                        ↩ Reply
                    </button>

                    <button type="button" data-chat-action="edit" disabled>
                        ✎ Edit
                    </button>

                    <button type="button" data-chat-action="delete" disabled>
                        🗑 Delete
                    </button>

                    <button type="button" data-chat-action="star" disabled>
                        ☆ Star
                    </button>

                    <button type="button" data-chat-action="pin" disabled>
                        📌 Pin
                    </button>

                    <button type="button" data-chat-action="forward" disabled>
                        ➦ Forward
                    </button>

                </div>

            </div>

        </header>

        <!-- CALL WINDOW -->
        <div class="call-modal" id="callModal" aria-hidden="true">
            <div class="call-panel">
                <button type="button" class="call-close" id="closeCall" aria-label="Close call">×</button>
                <h2 id="callTitle">Audio call</h2>
                <div class="call-remote-avatar" id="callRemoteAvatar">C</div>
                <video id="remoteCallVideo" class="call-video hidden" autoplay playsinline></video>
                <video id="localCallVideo" class="call-local-video hidden" autoplay muted playsinline></video>
                <div class="call-status" id="callStatus">Calling...</div>
                <div class="call-controls">
                    <button type="button" class="call-accept" id="acceptCall">Accept</button>
                    <button type="button" class="call-reject" id="rejectCall">Decline</button>
                    <button type="button" class="call-end" id="endCall">End call</button>
                    <button type="button" id="muteCall">Mute</button>
                    <button type="button" id="cameraCall">Camera off</button>
                </div>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="error-message">
                <?= chatEscape($error) ?>
            </div>
        <?php endif; ?>

        <div class="send-error" id="sendError"></div>

        <section
            class="messages"
            id="messages"
            data-last-id="<?= $lastMessageId ?>"
        >

            <div class="date-note">Your personal conversation</div>

            <?php if (empty($messages)): ?>

                <div class="empty-messages" id="emptyMessages">
                    <strong>Conversation started!</strong>
                    <br><br>
                    Send a message to <?= chatEscape($otherName) ?>.
                </div>

            <?php else: ?>

                <?php foreach ($messages as $message): ?>

                    <?php
                    $isSent = (int) $message['sender_id'] === $currentUserId;
                    $isDeleted = !empty($message['is_deleted']);
                    $messageText = $message['message_body'] ?? '';
                    $messageType = $message['message_type'] ?: 'text';
                    $messageId = (int) $message['id'];
                    $mediaUrl = 'media_view.php?id=' . $messageId;
                    ?>

                    <div
                        class="message <?= $isSent ? 'sent' : 'received' ?>"
                        data-message-id="<?= $messageId ?>"
                        data-message-body="<?= chatEscape($messageText) ?>"
                        data-message-type="<?= chatEscape($messageType) ?>"
                        data-is-own="<?= $isSent ? '1' : '0' ?>"
                        data-is-deleted="<?= $isDeleted ? '1' : '0' ?>"
                    >

                        <div class="message-body <?= $isDeleted ? 'deleted-message' : '' ?>">

                            <?php if ($isDeleted): ?>

                                This message was deleted

                            <?php elseif ($messageType === 'image'): ?>

                                <img
                                    class="message-media"
                                    src="<?= chatEscape($mediaUrl) ?>"
                                    alt="Shared image"
                                    loading="lazy"
                                >

                            <?php elseif ($messageType === 'video'): ?>

                                <video
                                    class="message-media"
                                    controls
                                    preload="metadata"
                                    src="<?= chatEscape($mediaUrl) ?>"
                                ></video>

                            <?php elseif ($messageType === 'document'): ?>

                                <a
                                    class="document-link"
                                    href="<?= chatEscape($mediaUrl . '&download=1') ?>"
                                >
                                    <span class="document-icon">📄</span>
                                    <span class="document-info">
                                        <span class="document-title">Document attachment</span>
                                        <span class="document-subtitle">Click to download</span>
                                    </span>
                                </a>

                            <?php elseif ($messageType === 'voice' || $messageType === 'audio'): ?>

                                <audio
                                    controls
                                    preload="metadata"
                                    src="<?= chatEscape($mediaUrl) ?>"
                                ></audio>

                            <?php else: ?>

                                <?= chatEscape($messageText) ?>

                            <?php endif; ?>

                        </div>

                        <div class="message-meta">

                            <?php if (!$isDeleted && !empty($message['is_edited'])): ?>
                                <span class="edited-label">edited</span>
                            <?php endif; ?>

                            <span>
                                <?= chatEscape(date('h:i A', strtotime($message['created_at']))) ?>
                            </span>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

        <!-- FILE PREVIEW AREA -->

        <div class="file-preview" id="filePreview">

            <div id="filePreviewMedia"></div>

            <div class="preview-details">
                <div class="preview-name" id="previewName"></div>
                <div class="preview-size" id="previewSize"></div>
            </div>

            <div class="preview-actions">
                <button type="button" class="preview-cancel" id="cancelFile">
                    Cancel
                </button>

                <button type="button" class="preview-send" id="sendFile">
                    Send
                </button>
            </div>

        </div>

        <!-- VOICE RECORDING PREVIEW -->

        <div class="recording-preview" id="recordingPreview">

            <audio id="recordingAudio" controls></audio>

            <button type="button" id="cancelRecordingPreview" title="Cancel">
                ✕
            </button>

            <button type="button" id="sendRecording" title="Send voice note">
                ➤
            </button>

        </div>

        <!-- MESSAGE COMPOSER -->

        <form
            action="chat.php?chat_id=<?= $chatId ?>"
            method="POST"
            class="composer"
            id="messageForm"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= chatEscape($csrfToken) ?>"
            >

            <input
                type="hidden"
                name="send_message"
                value="1"
            >

            <div class="attachment-wrapper">

                <button
                    type="button"
                    class="tool-button"
                    id="attachmentToggle"
                    title="Attach"
                >＋</button>

                <div class="attachment-menu" id="attachmentMenu">

                    <button type="button" data-file-kind="media">
                        <span>🖼️</span> Photos & Videos
                    </button>

                    <button type="button" data-file-kind="document">
                        <span>📄</span> Documents
                    </button>

                    <button type="button" data-file-kind="camera">
                        <span>📷</span> Camera
                    </button>

                </div>

            </div>

            <input
                type="file"
                id="mediaInput"
                accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,video/quicktime"
                hidden
            >

            <input
                type="file"
                id="documentInput"
                accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv"
                hidden
            >

            <input
                type="file"
                id="cameraInput"
                accept="image/*,video/*"
                capture="environment"
                hidden
            >

            <div class="emoji-wrapper">

                <button
                    type="button"
                    class="tool-button"
                    id="emojiToggle"
                    title="Emoji"
                >☺</button>

                <div class="emoji-menu" id="emojiMenu">

                    <?php
                    $emojis = [
                        '😀','😂','🥰','😍','😊','😉',
                        '😭','😎','🤔','😅','❤️','💯',
                        '👍','👎','👏','🙏','🔥','🎉',
                        '😢','😡','🤝','✨','💖','🙌'
                    ];

                    foreach ($emojis as $emoji):
                    ?>

                        <button
                            type="button"
                            class="emoji-option"
                            data-emoji="<?= chatEscape($emoji) ?>"
                        ><?= chatEscape($emoji) ?></button>

                    <?php endforeach; ?>

                </div>

            </div>

            <div class="recording-bar" id="recordingBar">

                <span class="recording-dot"></span>

                <span class="recording-time" id="recordingTime">
                    Recording 00:00
                </span>

                <button type="button" id="cancelRecording" title="Cancel recording">
                    ✕
                </button>

                <button type="button" id="stopRecording" title="Stop recording">
                    ■
                </button>

            </div>

            <div class="composer-inner" id="composerInner">

                <div class="reply-preview" id="replyPreview">

                    <div class="reply-preview-content">

                        <div class="reply-preview-title">
                            Replying to message
                        </div>

                        <div
                            class="reply-preview-text"
                            id="replyPreviewText"
                        ></div>

                    </div>

                    <button
                        type="button"
                        class="cancel-reply"
                        id="cancelReply"
                        title="Cancel reply"
                    >&times;</button>

                </div>

                <textarea
                    name="message_body"
                    id="messageInput"
                    placeholder="Type a message"
                    rows="1"
                    maxlength="5000"
                    required
                ></textarea>

            </div>

            <button
                type="button"
                class="tool-button"
                id="micButton"
                title="Record voice message"
            >🎤</button>

            <button
                type="submit"
                class="send-button"
                id="sendButton"
                title="Send message"
            >➤</button>

        </form>

    </main>

</div>

<script>

// CALLING CONFIGURATION
window.WHATSAPP_CALL_CONFIG = {
    apiUrl: '../api/calls.php',
    chatId: <?= (int)$chatId ?>,
    currentUserId: <?= (int)$currentUserId ?>,
    otherUserId: <?= (int)$otherUserId ?>,
    otherName: <?= json_encode($otherName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
    csrfToken: <?= json_encode($csrfToken) ?>
};

// BASIC ELEMENTS

const chatId = <?= $chatId ?>;
const currentUserId = <?= $currentUserId ?>;
const csrfToken = <?= json_encode($csrfToken) ?>;

const messagesArea = document.getElementById('messages');
const messageInput = document.getElementById('messageInput');
const messageForm = document.getElementById('messageForm');
const sendButton = document.getElementById('sendButton');
const sendError = document.getElementById('sendError');
const searchInput = document.getElementById('searchChats');

const replyPreview = document.getElementById('replyPreview');
const replyPreviewText = document.getElementById('replyPreviewText');
const cancelReply = document.getElementById('cancelReply');

const chatMenu = document.getElementById('chatMenu');
const chatMenuToggle = document.getElementById('chatMenuToggle');
const chatMenuHint = document.getElementById('chatMenuHint');

const attachmentToggle = document.getElementById('attachmentToggle');
const attachmentMenu = document.getElementById('attachmentMenu');

const emojiToggle = document.getElementById('emojiToggle');
const emojiMenu = document.getElementById('emojiMenu');

const mediaInput = document.getElementById('mediaInput');
const documentInput = document.getElementById('documentInput');
const cameraInput = document.getElementById('cameraInput');

const filePreview = document.getElementById('filePreview');
const filePreviewMedia = document.getElementById('filePreviewMedia');
const previewName = document.getElementById('previewName');
const previewSize = document.getElementById('previewSize');
const cancelFile = document.getElementById('cancelFile');
const sendFile = document.getElementById('sendFile');

const composerInner = document.getElementById('composerInner');
const micButton = document.getElementById('micButton');

const recordingBar = document.getElementById('recordingBar');
const recordingTime = document.getElementById('recordingTime');
const stopRecordingButton = document.getElementById('stopRecording');
const cancelRecordingButton = document.getElementById('cancelRecording');

const recordingPreview = document.getElementById('recordingPreview');
const recordingAudio = document.getElementById('recordingAudio');
const cancelRecordingPreview = document.getElementById('cancelRecordingPreview');
const sendRecordingButton = document.getElementById('sendRecording');

let lastMessageId = Number(messagesArea.dataset.lastId || 0);
let isSending = false;
let selectedMessage = null;
let replyMessageId = null;

let selectedFile = null;
let selectedFileType = '';
let selectedFilePreviewUrl = null;

let mediaRecorder = null;
let recordingStream = null;
let recordedChunks = [];
let recordedBlob = null;
let recordingStartedAt = 0;
let recordingInterval = null;
let recordingObjectUrl = null;

// ESCAPE HTML

function escapeHTML(value) {

    return String(value).replace(/[&<>"']/g, function(character) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[character];
    });

}

// PARSE JSON RESPONSE

async function parseJSONResponse(response) {

    const responseText = await response.text();

    try {
        return JSON.parse(responseText);
    } catch (error) {
        console.error('Invalid server response:', responseText);
        throw new Error('Invalid server response. Check PHP error logs.');
    }

}

// MESSAGE CONTENT HTML

function createMessageContent(message) {

    const type = message.message_type || 'text';
    const messageId = Number(message.id);
    const mediaUrl = 'media_view.php?id=' + messageId;

    if (type === 'image') {
        return `
            <img
                class="message-media"
                src="${mediaUrl}"
                alt="Shared image"
                loading="lazy"
            >
        `;
    }

    if (type === 'video') {
        return `
            <video
                class="message-media"
                controls
                preload="metadata"
                src="${mediaUrl}"
            ></video>
        `;
    }

    if (type === 'document') {
        return `
            <a
                class="document-link"
                href="${mediaUrl}&download=1"
            >
                <span class="document-icon">📄</span>
                <span class="document-info">
                    <span class="document-title">Document attachment</span>
                    <span class="document-subtitle">Click to download</span>
                </span>
            </a>
        `;
    }

    if (type === 'voice' || type === 'audio') {
        return `
            <audio controls preload="metadata" src="${mediaUrl}"></audio>
        `;
    }

    return escapeHTML(message.body || '');
}

// MENU OPEN / CLOSE

chatMenuToggle.addEventListener('click', function(event) {

    event.stopPropagation();

    const isOpen = chatMenu.classList.toggle('open');

    chatMenuToggle.setAttribute(
        'aria-expanded',
        isOpen ? 'true' : 'false'
    );

});

function closeChatMenu() {
    chatMenu.classList.remove('open');
    chatMenuToggle.setAttribute('aria-expanded', 'false');
}

document.addEventListener('click', function(event) {

    if (!chatMenu.contains(event.target)) {
        closeChatMenu();
    }

});

// ATTACHMENT MENU

attachmentToggle.addEventListener('click', function(event) {

    event.stopPropagation();

    attachmentMenu.classList.toggle('open');
    emojiMenu.classList.remove('open');

});

attachmentMenu.addEventListener('click', function(event) {

    const button = event.target.closest('[data-file-kind]');

    if (!button) return;

    const kind = button.dataset.fileKind;

    attachmentMenu.classList.remove('open');

    if (kind === 'media') {
        mediaInput.click();
    }

    if (kind === 'document') {
        documentInput.click();
    }

    if (kind === 'camera') {
        cameraInput.click();
    }

});

// EMOJI MENU

emojiToggle.addEventListener('click', function(event) {

    event.stopPropagation();

    emojiMenu.classList.toggle('open');
    attachmentMenu.classList.remove('open');

});

emojiMenu.addEventListener('click', function(event) {

    const button = event.target.closest('[data-emoji]');

    if (!button) return;

    insertEmoji(button.dataset.emoji);
    emojiMenu.classList.remove('open');
    messageInput.focus();

});

function insertEmoji(emoji) {

    const start = messageInput.selectionStart;
    const end = messageInput.selectionEnd;
    const currentValue = messageInput.value;

    messageInput.value =
        currentValue.substring(0, start) +
        emoji +
        currentValue.substring(end);

    const cursorPosition = start + emoji.length;

    messageInput.setSelectionRange(
        cursorPosition,
        cursorPosition
    );

    messageInput.dispatchEvent(new Event('input'));

}

// CLOSE FLOATING MENUS WHEN CLICKING OUTSIDE

document.addEventListener('click', function(event) {

    if (!event.target.closest('.attachment-wrapper')) {
        attachmentMenu.classList.remove('open');
    }

    if (!event.target.closest('.emoji-wrapper')) {
        emojiMenu.classList.remove('open');
    }

});

// ENABLE / DISABLE THREE-DOT MENU OPTIONS

function updateMenuOptions() {

    const buttons = chatMenu.querySelectorAll('[data-chat-action]');

    if (!selectedMessage) {

        buttons.forEach(function(button) {
            button.disabled = true;
        });

        chatMenuHint.textContent = 'Select a message first';
        return;
    }

    const isOwn = selectedMessage.dataset.isOwn === '1';
    const isDeleted = selectedMessage.dataset.isDeleted === '1';

    buttons.forEach(function(button) {

        const action = button.dataset.chatAction;

        if (isDeleted) {
            button.disabled = true;
            return;
        }

        if (action === 'edit' || action === 'delete') {
            button.disabled = !isOwn;
        } else {
            button.disabled = false;
        }

    });

    chatMenuHint.textContent = isOwn
        ? 'Your message selected'
        : 'Message selected';

}

// SELECT MESSAGE

messagesArea.addEventListener('click', function(event) {

    if (
        event.target.closest('a') ||
        event.target.closest('audio') ||
        event.target.closest('video') ||
        event.target.closest('button')
    ) {
        return;
    }

    const message = event.target.closest('.message');

    if (!message) {
        return;
    }

    if (selectedMessage === message) {

        message.classList.remove('selected');
        selectedMessage = null;

    } else {

        if (selectedMessage) {
            selectedMessage.classList.remove('selected');
        }

        selectedMessage = message;
        selectedMessage.classList.add('selected');

    }

    updateMenuOptions();

});

// CLEAR SELECTED MESSAGE

function clearSelectedMessage() {

    if (selectedMessage) {
        selectedMessage.classList.remove('selected');
    }

    selectedMessage = null;
    updateMenuOptions();

}

// REPLY PREVIEW

function clearReplyPreview() {

    replyMessageId = null;
    replyPreview.style.display = 'none';
    replyPreviewText.textContent = '';

}

cancelReply.addEventListener('click', clearReplyPreview);

// ADD NEW MESSAGE

function addMessage(message) {

    if (document.querySelector(
        '[data-message-id="' + message.id + '"]'
    )) {
        return;
    }

    const emptyMessage = document.getElementById('emptyMessages');

    if (emptyMessage) {
        emptyMessage.remove();
    }

    const isSent = Number(message.sender_id) === currentUserId;
    const messageType = message.message_type || 'text';

    const messageElement = document.createElement('div');

    messageElement.className = 'message ' +
        (isSent ? 'sent' : 'received');

    messageElement.dataset.messageId = message.id;
    messageElement.dataset.messageBody = message.body || '';
    messageElement.dataset.messageType = messageType;
    messageElement.dataset.isOwn = isSent ? '1' : '0';
    messageElement.dataset.isDeleted = '0';

    const editedLabel = message.is_edited
        ? '<span class="edited-label">edited</span>'
        : '';

    messageElement.innerHTML = `
        <div class="message-body">
            ${createMessageContent(message)}
        </div>

        <div class="message-meta">
            ${editedLabel}
            <span>${escapeHTML(message.time || '')}</span>
        </div>
    `;

    messagesArea.appendChild(messageElement);

    lastMessageId = Math.max(
        lastMessageId,
        Number(message.id)
    );

    messagesArea.dataset.lastId = lastMessageId;
    messagesArea.scrollTop = messagesArea.scrollHeight;

}

// SEND TEXT MESSAGE

messageForm.addEventListener('submit', async function(event) {

    event.preventDefault();

    if (isSending) {
        return;
    }

    const messageText = messageInput.value.trim();

    if (messageText === '') {
        return;
    }

    isSending = true;
    sendButton.disabled = true;
    sendError.style.display = 'none';

    const formData = new FormData(messageForm);

    try {

        const response = await fetch(
            'chat.php?chat_id=' + chatId,
            {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }
        );

        const result = await parseJSONResponse(response);

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Unable to send message.'
            );
        }

        messageInput.value = '';
        messageInput.style.height = '44px';

        clearReplyPreview();
        addMessage(result.message);

    } catch (error) {

        sendError.textContent = error.message;
        sendError.style.display = 'block';

        console.error('Send message error:', error);

    } finally {

        isSending = false;
        sendButton.disabled = false;
        messageInput.focus();

    }

});

// FETCH NEW MESSAGES

async function fetchNewMessages() {

    try {

        const response = await fetch(
            'chat.php?chat_id=' + chatId +
            '&ajax=messages&after_id=' + lastMessageId,
            {
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }
        );

        const result = await parseJSONResponse(response);

        if (!response.ok || !result.success) {
            return;
        }

        result.messages.forEach(function(message) {
            addMessage(message);
        });

    } catch (error) {
        console.error('Message refresh error:', error);
    }

}

// SEND MESSAGE ACTION TO chat_actions.php

async function sendMessageAction(action, extraData = {}) {

    if (!selectedMessage) {
        alert('Please select a message first.');
        return null;
    }

    const formData = new FormData();

    formData.append('csrf_token', csrfToken);
    formData.append('action', action);
    formData.append(
        'message_id',
        selectedMessage.dataset.messageId
    );

    Object.keys(extraData).forEach(function(key) {
        formData.append(key, extraData[key]);
    });

    const response = await fetch('chat_actions.php', {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        }
    });

    const result = await parseJSONResponse(response);

    if (!response.ok || !result.success) {
        throw new Error(
            result.message || 'Unable to complete this action.'
        );
    }

    return result;

}

// HANDLE THREE-DOT MENU ACTIONS

chatMenu.addEventListener('click', async function(event) {

    const button = event.target.closest('[data-chat-action]');

    if (!button || button.disabled) {
        return;
    }

    event.stopPropagation();

    const action = button.dataset.chatAction;
    const messageId = selectedMessage?.dataset.messageId;
    const messageBody = selectedMessage?.dataset.messageBody || '';

    if (!selectedMessage) {
        return;
    }

    closeChatMenu();

    try {

        if (action === 'reply_preview') {

            const result = await sendMessageAction('reply_preview');
            const replyData = result.data || {};

            replyMessageId = messageId;

            replyPreviewText.textContent =
                replyData.message_body || messageBody;

            replyPreview.style.display = 'flex';
            messageInput.focus();

            return;
        }

        if (action === 'edit') {

            if (selectedMessage.dataset.isOwn !== '1') {
                alert('You can only edit your own messages.');
                return;
            }

            if (selectedMessage.dataset.messageType !== 'text') {
                alert('Only text messages can be edited.');
                return;
            }

            const newMessage = prompt(
                'Edit your message:',
                messageBody
            );

            if (newMessage === null) {
                return;
            }

            if (newMessage.trim() === '') {
                alert('Message cannot be empty.');
                return;
            }

            const result = await sendMessageAction('edit', {
                message_body: newMessage.trim()
            });

            alert(result.message || 'Message updated successfully.');
            window.location.reload();
            return;
        }

        if (action === 'delete') {

            if (selectedMessage.dataset.isOwn !== '1') {
                alert('You can only delete your own messages.');
                return;
            }

            const confirmed = confirm(
                'Are you sure you want to delete this message?'
            );

            if (!confirmed) {
                return;
            }

            const result = await sendMessageAction('delete');

            alert(result.message || 'Message deleted successfully.');
            window.location.reload();
            return;
        }

        if (action === 'star') {

            const result = await sendMessageAction('star');

            alert(result.message || 'Message starred successfully.');
            window.location.reload();
            return;
        }

        if (action === 'pin') {

            const result = await sendMessageAction('pin');

            alert(result.message || 'Message pinned successfully.');
            window.location.reload();
            return;
        }

        if (action === 'forward') {

            const destinationChatId = prompt(
                'Enter the destination chat ID:'
            );

            if (destinationChatId === null) {
                return;
            }

            if (
                destinationChatId.trim() === '' ||
                !/^[0-9]+$/.test(destinationChatId.trim()) ||
                Number(destinationChatId) <= 0
            ) {
                alert('Please enter a valid chat ID.');
                return;
            }

            const result = await sendMessageAction('forward', {
                destination_chat_id: destinationChatId.trim()
            });

            alert(result.message || 'Message forwarded successfully.');
            window.location.reload();
            return;
        }

    } catch (error) {

        console.error('Message action error:', error);
        alert(error.message || 'Something went wrong.');

    }

});

// FILE SIZE FORMAT

function formatFileSize(bytes) {

    if (bytes < 1024) {
        return bytes + ' B';
    }

    if (bytes < 1024 * 1024) {
        return (bytes / 1024).toFixed(1) + ' KB';
    }

    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';

}

// DETERMINE MEDIA TYPE

function getMediaType(file) {

    if (file.type.startsWith('image/')) {
        return 'image';
    }

    if (file.type.startsWith('video/')) {
        return 'video';
    }

    return '';

}

// PREPARE FILE PREVIEW

function prepareFile(file, forcedType = '') {

    if (!file) {
        return;
    }

    const mediaType = forcedType || getMediaType(file);

    if (!mediaType && forcedType !== 'document') {
        alert('This file type is not supported.');
        return;
    }

    if (selectedFilePreviewUrl) {
        URL.revokeObjectURL(selectedFilePreviewUrl);
        selectedFilePreviewUrl = null;
    }

    selectedFile = file;
    selectedFileType = forcedType || mediaType;

    filePreviewMedia.innerHTML = '';

    previewName.textContent = file.name;
    previewSize.textContent = formatFileSize(file.size);

    if (mediaType === 'image') {

        selectedFilePreviewUrl = URL.createObjectURL(file);

        const image = document.createElement('img');
        image.src = selectedFilePreviewUrl;
        image.alt = 'Selected image';

        filePreviewMedia.appendChild(image);

    } else if (mediaType === 'video') {

        selectedFilePreviewUrl = URL.createObjectURL(file);

        const video = document.createElement('video');
        video.src = selectedFilePreviewUrl;
        video.controls = true;

        filePreviewMedia.appendChild(video);

    } else {

        const icon = document.createElement('div');
        icon.textContent = '📄';
        icon.style.fontSize = '32px';

        filePreviewMedia.appendChild(icon);

    }

    filePreview.style.display = 'flex';

    composerInner.style.display = 'none';
    micButton.style.display = 'none';
    sendButton.style.display = 'none';

}

// FILE INPUT EVENTS

mediaInput.addEventListener('change', function() {

    if (this.files && this.files[0]) {
        prepareFile(this.files[0]);
    }

    this.value = '';

});

cameraInput.addEventListener('change', function() {

    if (this.files && this.files[0]) {
        prepareFile(this.files[0]);
    }

    this.value = '';

});

documentInput.addEventListener('change', function() {

    if (this.files && this.files[0]) {
        prepareFile(this.files[0], 'document');
    }

    this.value = '';

});

// CLEAR FILE PREVIEW

function clearFilePreview() {

    selectedFile = null;
    selectedFileType = '';

    if (selectedFilePreviewUrl) {
        URL.revokeObjectURL(selectedFilePreviewUrl);
        selectedFilePreviewUrl = null;
    }

    filePreviewMedia.innerHTML = '';
    filePreview.style.display = 'none';

    composerInner.style.display = '';
    micButton.style.display = '';
    sendButton.style.display = '';

}

cancelFile.addEventListener('click', clearFilePreview);

// UPLOAD MEDIA FILE

async function uploadMediaFile(file, type) {

    if (isSending) {
        return;
    }

    isSending = true;
    sendFile.disabled = true;
    sendError.style.display = 'none';

    const formData = new FormData();

    formData.append('csrf_token', csrfToken);
    formData.append('chat_id', chatId);
    formData.append('media_type', type);
    formData.append('media_file', file);

    try {

        const response = await fetch('media_upload.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const result = await parseJSONResponse(response);

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Unable to upload this file.'
            );
        }

        const uploadedMessage = result.message || result.data || result;

        const message = {
            id: uploadedMessage.id,
            sender_id: uploadedMessage.sender_id || currentUserId,
            message_type: uploadedMessage.message_type || type,
            body: uploadedMessage.body || '',
            time: uploadedMessage.time || new Date().toLocaleTimeString(
                [],
                { hour: '2-digit', minute: '2-digit' }
            ),
            is_edited: false
        };

        addMessage(message);
        clearFilePreview();

    } catch (error) {

        sendError.textContent = error.message;
        sendError.style.display = 'block';

        console.error('Media upload error:', error);

    } finally {

        isSending = false;
        sendFile.disabled = false;

    }

}

// SEND SELECTED FILE

sendFile.addEventListener('click', function() {

    if (!selectedFile || !selectedFileType) {
        return;
    }

    uploadMediaFile(selectedFile, selectedFileType);

});

// VOICE RECORDING

function stopRecordingTimer() {

    if (recordingInterval) {
        clearInterval(recordingInterval);
        recordingInterval = null;
    }

}

function releaseRecordingStream() {

    if (recordingStream) {
        recordingStream.getTracks().forEach(function(track) {
            track.stop();
        });

        recordingStream = null;
    }

}

function formatRecordingTime(seconds) {

    const minutes = Math.floor(seconds / 60);
    const remainingSeconds = seconds % 60;

    return String(minutes).padStart(2, '0') +
        ':' +
        String(remainingSeconds).padStart(2, '0');

}

async function startVoiceRecording() {

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        alert('Voice recording is not supported in this browser.');
        return;
    }

    if (!window.MediaRecorder) {
        alert('Your browser does not support voice recording.');
        return;
    }

    try {

        recordingStream = await navigator.mediaDevices.getUserMedia({
            audio: true
        });

        recordedChunks = [];

        let options = {};

        if (MediaRecorder.isTypeSupported('audio/webm;codecs=opus')) {
            options.mimeType = 'audio/webm;codecs=opus';
        } else if (MediaRecorder.isTypeSupported('audio/ogg;codecs=opus')) {
            options.mimeType = 'audio/ogg;codecs=opus';
        }

        mediaRecorder = new MediaRecorder(recordingStream, options);

        mediaRecorder.addEventListener('dataavailable', function(event) {

            if (event.data && event.data.size > 0) {
                recordedChunks.push(event.data);
            }

        });

        mediaRecorder.addEventListener('stop', function() {

            if (recordedChunks.length === 0) {
                releaseRecordingStream();
                return;
            }

            recordedBlob = new Blob(recordedChunks, {
                type: mediaRecorder.mimeType || 'audio/webm'
            });

            releaseRecordingStream();

            if (recordingObjectUrl) {
                URL.revokeObjectURL(recordingObjectUrl);
            }

            recordingObjectUrl = URL.createObjectURL(recordedBlob);

            recordingAudio.src = recordingObjectUrl;

            recordingBar.style.display = 'none';
            recordingPreview.style.display = 'flex';

            composerInner.style.display = 'none';
            micButton.style.display = 'none';
            sendButton.style.display = 'none';

        });

        mediaRecorder.start();

        recordingStartedAt = Date.now();

        recordingBar.style.display = 'flex';
        composerInner.style.display = 'none';
        micButton.style.display = 'none';
        sendButton.style.display = 'none';

        recordingTime.textContent = 'Recording 00:00';

        recordingInterval = setInterval(function() {

            const seconds = Math.floor(
                (Date.now() - recordingStartedAt) / 1000
            );

            recordingTime.textContent =
                'Recording ' + formatRecordingTime(seconds);

        }, 1000);

    } catch (error) {

        console.error('Microphone error:', error);

        alert(
            'Microphone permission is required to record a voice message.'
        );

        releaseRecordingStream();

    }

}

micButton.addEventListener('click', startVoiceRecording);

// STOP RECORDING

stopRecordingButton.addEventListener('click', function() {

    if (mediaRecorder && mediaRecorder.state === 'recording') {

        stopRecordingTimer();
        mediaRecorder.stop();

    }

});

// CANCEL ACTIVE RECORDING

cancelRecordingButton.addEventListener('click', function() {

    stopRecordingTimer();

    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
        mediaRecorder.stop();
    }

    releaseRecordingStream();

    recordedChunks = [];
    recordedBlob = null;

    recordingBar.style.display = 'none';

    composerInner.style.display = '';
    micButton.style.display = '';
    sendButton.style.display = '';

});

// CANCEL RECORDED VOICE PREVIEW

function clearRecordingPreview() {

    recordedBlob = null;
    recordingAudio.pause();
    recordingAudio.removeAttribute('src');
    recordingAudio.load();

    if (recordingObjectUrl) {
        URL.revokeObjectURL(recordingObjectUrl);
        recordingObjectUrl = null;
    }

    recordingPreview.style.display = 'none';

    composerInner.style.display = '';
    micButton.style.display = '';
    sendButton.style.display = '';

}

cancelRecordingPreview.addEventListener(
    'click',
    clearRecordingPreview
);

// SEND VOICE RECORDING

sendRecordingButton.addEventListener('click', async function() {

    if (!recordedBlob) {
        return;
    }

    let extension = 'webm';

    if (recordedBlob.type.includes('ogg')) {
        extension = 'ogg';
    } else if (recordedBlob.type.includes('mp4')) {
        extension = 'mp4';
    }

    const voiceFile = new File(
        [recordedBlob],
        'voice-message.' + extension,
        {
            type: recordedBlob.type || 'audio/webm'
        }
    );

    sendRecordingButton.disabled = true;

    try {

        const formData = new FormData();

        formData.append('csrf_token', csrfToken);
        formData.append('chat_id', chatId);
        formData.append('media_type', 'voice');
        formData.append('media_file', voiceFile);

        const response = await fetch('media_upload.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const result = await parseJSONResponse(response);

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Unable to send voice message.'
            );
        }

        const uploadedMessage = result.message || result.data || result;

        addMessage({
            id: uploadedMessage.id,
            sender_id: uploadedMessage.sender_id || currentUserId,
            message_type: uploadedMessage.message_type || 'voice',
            body: uploadedMessage.body || '',
            time: uploadedMessage.time || new Date().toLocaleTimeString(
                [],
                { hour: '2-digit', minute: '2-digit' }
            ),
            is_edited: false
        });

        clearRecordingPreview();

    } catch (error) {

        sendError.textContent = error.message;
        sendError.style.display = 'block';

        console.error('Voice upload error:', error);

    } finally {

        sendRecordingButton.disabled = false;

    }

});

// ENTER SENDS; SHIFT + ENTER CREATES NEW LINE

messageInput.addEventListener('keydown', function(event) {

    if (event.key === 'Enter' && !event.shiftKey) {

        event.preventDefault();

        if (this.value.trim() !== '') {
            messageForm.requestSubmit();
        }

    }

});

// AUTO RESIZE TEXTAREA

messageInput.addEventListener('input', function() {

    this.style.height = 'auto';

    this.style.height = Math.min(
        this.scrollHeight,
        120
    ) + 'px';

});

// SEARCH CONVERSATIONS AND CONTACTS

searchInput.addEventListener('input', function() {

    const searchTerm = this.value.toLowerCase().trim();

    document.querySelectorAll(
        '#chatList .chat-item'
    ).forEach(function(item) {

        const searchText = item.dataset.search || '';

        item.style.display = searchText.includes(searchTerm)
            ? ''
            : 'none';

    });

});

// INITIALIZE MENU

updateMenuOptions();

// SCROLL TO LATEST MESSAGE

messagesArea.scrollTop = messagesArea.scrollHeight;

// AUTO REFRESH EVERY 2 SECONDS

setInterval(fetchNewMessages, 2000);

</script>
<script src="../assets/js/calls.js"></script>

</body>
</html>