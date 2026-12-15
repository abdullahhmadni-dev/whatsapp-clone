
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

    // VERIFY CHAT MEMBERSHIP AND LOAD OTHER USER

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

    // AJAX: FETCH NEW MESSAGES

    if ($isAjaxMessages) {

        $afterId = max(0, (int) ($_GET['after_id'] ?? 0));

        $stmt = $conn->prepare(
            "SELECT
                m.id,
                m.sender_id,
                m.message_body,
                m.created_at,
                m.is_edited
             FROM messages m
             WHERE m.chat_id = ?
               AND m.id > ?
               AND m.is_deleted = 0
               AND m.message_type = 'text'
             ORDER BY m.id ASC
             LIMIT 100"
        );

        $stmt->execute([$chatId, $afterId]);

        $newMessages = [];

        foreach ($stmt->fetchAll() as $message) {
            $newMessages[] = [
                'id' => (int) $message['id'],
                'sender_id' => (int) $message['sender_id'],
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

    // AJAX: SEND MESSAGE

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

        $stmt = $conn->prepare(
            "SELECT COUNT(*)
             FROM chat_members
             WHERE chat_id = ?
               AND user_id = ?
               AND left_at IS NULL"
        );

        $stmt->execute([$chatId, $currentUserId]);

        if (!(int) $stmt->fetchColumn()) {
            chatJsonResponse([
                'success' => false,
                'message' => 'You are not a member of this chat.'
            ], 403);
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

            // Notification failure must not cancel the sent message.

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

    // LOAD INITIAL MESSAGES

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

    // LOAD CONVERSATION SIDEBAR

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

    // SAVED CONTACTS WITHOUT CONVERSATIONS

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

// PAGE VARIABLES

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

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #d9dedb;
    height: 100vh;
    overflow: hidden;
}

.app {
    display: flex;
    width: 100%;
    height: 100vh;
    background: #fff;
}

/* SIDEBAR */

.sidebar {
    width: 360px;
    min-width: 300px;
    background: #fff;
    border-right: 1px solid #ddd;
    display: flex;
    flex-direction: column;
}

.sidebar-header {
    height: 65px;
    background: #f0f2f5;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 18px;
}

.brand {
    font-size: 21px;
    font-weight: bold;
    color: #008069;
}

.sidebar-header a {
    text-decoration: none;
    color: #54656f;
    font-size: 13px;
}

.search-area {
    padding: 12px;
}

.search-area input {
    width: 100%;
    border: none;
    outline: none;
    background: #f0f2f5;
    padding: 11px 15px;
    border-radius: 8px;
    font-size: 14px;
}

.section-heading {
    padding: 12px 16px 8px;
    color: #008069;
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
    color: #111;
    border-bottom: 1px solid #f0f0f0;
}

.chat-item:hover,
.chat-item.active {
    background: #f0f2f5;
}

.avatar {
    width: 48px;
    height: 48px;
    min-width: 48px;
    border-radius: 50%;
    background: #dfe5e7;
    color: #54656f;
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
}

.chat-preview {
    color: #667781;
    font-size: 13px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.empty-list {
    padding: 15px;
    color: #667781;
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
    background: #efeae2;
}

.chat-header {
    height: 65px;
    background: #f0f2f5;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 20px;
    border-bottom: 1px solid #ddd;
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
}

.header-status {
    margin-top: 4px;
    font-size: 12px;
    color: #667781;
}

/* MESSAGE AREA */

.messages {
    flex: 1;
    overflow-y: auto;
    padding: 25px 7%;
    display: flex;
    flex-direction: column;
    gap: 9px;
    background-color: #efeae2;
    background-image: radial-gradient(#d9d4ca 0.6px, transparent 0.6px);
    background-size: 18px 18px;
}

.date-note {
    align-self: center;
    background: #fff;
    color: #54656f;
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
    box-shadow: 0 1px 1px rgba(0,0,0,.08);
    word-wrap: break-word;
    overflow-wrap: anywhere;
    cursor: pointer;
    transition: outline .15s ease, background .15s ease;
}

.message.sent {
    align-self: flex-end;
    background: #d9fdd3;
    border-top-right-radius: 2px;
}

.message.received {
    align-self: flex-start;
    background: #fff;
    border-top-left-radius: 2px;
}

.message.selected {
    outline: 2px solid #008069;
    outline-offset: 2px;
}

.message-body {
    font-size: 14px;
    line-height: 1.5;
    color: #111;
    white-space: pre-wrap;
}

.message-meta {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 5px;
    margin-top: 4px;
    color: #667781;
    font-size: 10px;
}

.edited-label {
    font-style: italic;
}

.deleted-message {
    color: #667781;
    font-style: italic;
}

.empty-messages {
    margin: auto;
    background: #fff;
    padding: 18px 25px;
    border-radius: 10px;
    color: #54656f;
    text-align: center;
}

/* TOP RIGHT THREE-DOT MENU */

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
    color: #54656f;
    font-size: 26px;
    line-height: 1;
    cursor: pointer;
}

.chat-menu-toggle:hover {
    background: #e4e6e8;
}

.chat-menu-dropdown {
    display: none;
    position: absolute;
    top: 48px;
    right: 0;
    width: 200px;
    padding: 6px;
    background: #fff;
    border-radius: 8px;
    box-shadow: 0 4px 18px rgba(0,0,0,.18);
    z-index: 1000;
}

.chat-menu.open .chat-menu-dropdown {
    display: block;
}

.chat-menu-hint {
    padding: 9px 12px;
    color: #667781;
    font-size: 12px;
    border-bottom: 1px solid #eee;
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
    color: #303b40;
    font-size: 14px;
    cursor: pointer;
}

.chat-menu-dropdown button:hover:not(:disabled) {
    background: #f0f2f5;
}

.chat-menu-dropdown button:disabled {
    opacity: .4;
    cursor: not-allowed;
}

/* COMPOSER */

.composer {
    min-height: 70px;
    background: #f0f2f5;
    padding: 12px 20px;
    display: flex;
    align-items: center;
    gap: 12px;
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
    background: #fff;
    padding: 13px 16px;
    font-family: inherit;
    font-size: 14px;
    min-height: 44px;
    max-height: 120px;
}

.reply-preview {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    background: #fff;
    border-left: 4px solid #008069;
    padding: 9px 12px;
    margin-bottom: 8px;
    border-radius: 6px;
}

.reply-preview-content {
    min-width: 0;
    flex: 1;
}

.reply-preview-title {
    color: #008069;
    font-size: 12px;
    font-weight: bold;
    margin-bottom: 4px;
}

.reply-preview-text {
    color: #54656f;
    font-size: 13px;
    overflow-wrap: anywhere;
}

.cancel-reply {
    border: none;
    background: transparent;
    cursor: pointer;
    font-size: 20px;
    color: #667781;
}

.send-button {
    border: none;
    background: #008069;
    color: white;
    width: 45px;
    height: 45px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 19px;
}

.send-button:hover {
    background: #006f5b;
}

.send-button:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.error-message {
    background: #ffe5e5;
    color: #b42318;
    padding: 10px 15px;
    font-size: 13px;
    text-align: center;
}

.send-error {
    color: #b42318;
    background: #ffe5e5;
    padding: 8px 15px;
    font-size: 12px;
    display: none;
}

.mobile-back {
    display: none;
    text-decoration: none;
    color: #54656f;
    font-size: 22px;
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

    .composer {
        padding: 8px;
        gap: 6px;
    }

    .composer textarea {
        font-size: 13px;
        padding: 11px;
    }

    .send-button {
        width: 39px;
        height: 39px;
    }

    .mobile-back {
        display: inline-block;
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

            <div class="section-heading">Saved Contacts</div>

            <?php if (empty($savedContacts)): ?>
                <div class="empty-list">No new saved contacts.</div>
            <?php endif; ?>

            <?php foreach ($savedContacts as $contact): ?>

                <?php
                $contactName = !empty($contact['contact_name'])
                    ? $contact['contact_name']
                    : (!empty($contact['display_name'])
                        ? $contact['display_name']
                        : $contact['username']);

                $contactPicture = $contact['profile_picture'] ?? '';
                ?>

                <form
                    action="open_chat.php"
                    method="POST"
                    class="contact-form chat-item"
                    data-search="<?= chatEscape(strtolower($contactName . ' ' . $contact['phone_number'])) ?>"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= chatEscape($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="contact_user_id"
                        value="<?= (int) $contact['id'] ?>"
                    >

                    <button type="submit">

                        <div class="avatar">
                            <?php if ($contactPicture): ?>
                                <img
                                    src="../<?= chatEscape(ltrim($contactPicture, '/')) ?>"
                                    alt=""
                                    onerror="this.style.display='none'"
                                >
                            <?php else: ?>
                                <?= chatEscape(chatInitial($contactName)) ?>
                            <?php endif; ?>
                        </div>

                        <div class="chat-info">
                            <div class="chat-name">
                                <?= chatEscape($contactName) ?>
                            </div>

                            <div class="chat-preview">
                                <?= chatEscape($contact['phone_number']) ?>
                            </div>
                        </div>

                    </button>

                </form>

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

            <!-- THREE DOT MENU -->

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
                    ?>

                    <div
                        class="message <?= $isSent ? 'sent' : 'received' ?>"
                        data-message-id="<?= (int) $message['id'] ?>"
                        data-message-body="<?= chatEscape($messageText) ?>"
                        data-is-own="<?= $isSent ? '1' : '0' ?>"
                        data-is-deleted="<?= $isDeleted ? '1' : '0' ?>"
                    >

                        <div class="message-body <?= $isDeleted ? 'deleted-message' : '' ?>">
                            <?= $isDeleted
                                ? 'This message was deleted'
                                : chatEscape($messageText) ?>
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

            <div class="composer-inner">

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
                type="submit"
                class="send-button"
                id="sendButton"
                title="Send message"
            >➤</button>

        </form>

    </main>

</div>

<script>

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

let lastMessageId = Number(messagesArea.dataset.lastId || 0);
let isSending = false;
let selectedMessage = null;
let replyMessageId = null;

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

// ENABLE / DISABLE MENU OPTIONS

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

    const messageElement = document.createElement('div');

    messageElement.className = 'message ' +
        (isSent ? 'sent' : 'received');

    messageElement.dataset.messageId = message.id;
    messageElement.dataset.messageBody = message.body;
    messageElement.dataset.isOwn = isSent ? '1' : '0';
    messageElement.dataset.isDeleted = '0';

    const editedLabel = message.is_edited
        ? '<span class="edited-label">edited</span>'
        : '';

    messageElement.innerHTML = `
        <div class="message-body">
            ${escapeHTML(message.body)}
        </div>

        <div class="message-meta">
            ${editedLabel}
            <span>${escapeHTML(message.time)}</span>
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

// SEND MESSAGE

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

    if (!selectedMessage) {
        return;
    }

    const messageId = selectedMessage.dataset.messageId;
    const messageBody = selectedMessage.dataset.messageBody || '';

    closeChatMenu();

    try {

        // REPLY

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

        // EDIT

        if (action === 'edit') {

            if (selectedMessage.dataset.isOwn !== '1') {
                alert('You can only edit your own messages.');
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

        // DELETE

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

        // STAR

        if (action === 'star') {

            const result = await sendMessageAction('star');

            alert(result.message || 'Message starred successfully.');

            window.location.reload();
            return;
        }

        // PIN

        if (action === 'pin') {

            const result = await sendMessageAction('pin');

            alert(result.message || 'Message pinned successfully.');

            window.location.reload();
            return;
        }

        // FORWARD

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

</body>
</html>
