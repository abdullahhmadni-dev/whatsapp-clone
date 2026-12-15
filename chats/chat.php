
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

$chatId = isset($_GET['chat_id']) ? (int) $_GET['chat_id'] : 0;

if ($chatId <= 0) {
    redirect('../index.php');
}

$error = '';
$activeChat = null;
$messages = [];
$conversations = [];
$savedContacts = [];
$csrfToken = csrf_token();

try {

    // Verify current user belongs to this private chat.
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
        http_response_code(403);
        exit('You do not have permission to access this chat.');
    }

    $otherUserId = (int) $activeChat['other_user_id'];

    $otherName = !empty($activeChat['contact_name'])
        ? $activeChat['contact_name']
        : (!empty($activeChat['display_name'])
            ? $activeChat['display_name']
            : $activeChat['username']);

    // Send message.
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST' &&
        isset($_POST['send_message'])
    ) {

        verify_csrf();

        $messageBody = trim($_POST['message_body'] ?? '');

        if ($messageBody === '') {
            $error = 'Please type a message first.';
        } elseif (mb_strlen($messageBody, 'UTF-8') > 5000) {
            $error = 'Message cannot exceed 5000 characters.';
        } else {

            $stmt = $conn->prepare(
                "SELECT COUNT(*)
                 FROM chat_members
                 WHERE chat_id = ?
                   AND user_id = ?
                   AND left_at IS NULL"
            );

            $stmt->execute([$chatId, $currentUserId]);

            if (!(int) $stmt->fetchColumn()) {
                http_response_code(403);
                exit('You are not a member of this chat.');
            }

            $conn->beginTransaction();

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

            $stmt = $conn->prepare(
                "UPDATE chats
                 SET updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );

            $stmt->execute([$chatId]);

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

            $conn->commit();

            redirect('chat.php?chat_id=' . $chatId);
        }
    }

    // Fetch messages, including deleted messages.
    $stmt = $conn->prepare(
        "SELECT
            m.id,
            m.sender_id,
            m.message_type,
            m.message_body,
            m.created_at,
            m.is_edited,
            m.is_deleted,
            u.username,
            u.display_name
         FROM messages m
         INNER JOIN users u ON u.id = m.sender_id
         WHERE m.chat_id = ?
         ORDER BY m.created_at ASC, m.id ASC"
    );

    $stmt->execute([$chatId]);
    $messages = $stmt->fetchAll();

    // Conversation sidebar.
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

    // Saved contacts without private conversations.
    $stmt = $conn->prepare(
        "SELECT
            u.id,
            u.username,
            u.display_name,
            u.phone_number,
            u.profile_picture,
            ct.contact_name
         FROM contacts ct
         INNER JOIN users u ON u.id = ct.contact_user_id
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
         ORDER BY COALESCE(ct.contact_name, u.display_name, u.username)"
    );

    $stmt->execute([
        $currentUserId,
        $currentUserId,
        $currentUserId
    ]);

    $savedContacts = $stmt->fetchAll();

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Chat page error: ' . $e->getMessage());
    $error = 'Something went wrong while loading this chat.';
}

$otherName = $otherName ?? 'Chat';
$profilePicture = $activeChat['profile_picture'] ?? '';
$phoneNumber = $activeChat['phone_number'] ?? '';
$isOnline = !empty($activeChat['is_online']);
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

/* Sidebar */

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

.chat-item:hover {
    background: #f5f6f6;
}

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
}

/* Main chat */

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
    position: relative;
    box-shadow: 0 1px 1px rgba(0,0,0,.08);
    word-wrap: break-word;
    overflow-wrap: anywhere;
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

.message-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    margin-top: 8px;
    padding-top: 7px;
    border-top: 1px solid rgba(0,0,0,.08);
}

.message-actions button {
    border: none;
    background: rgba(255,255,255,.65);
    color: #54656f;
    padding: 5px 8px;
    border-radius: 5px;
    cursor: pointer;
    font-size: 11px;
}

.message-actions button:hover {
    background: #fff;
    color: #008069;
}

.message-actions button:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.empty-messages {
    margin: auto;
    background: #fff;
    padding: 18px 25px;
    border-radius: 10px;
    color: #54656f;
    text-align: center;
}

/* Composer */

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

.error-message {
    background: #ffe5e5;
    color: #b42318;
    padding: 10px 15px;
    font-size: 13px;
    text-align: center;
}

.mobile-back {
    display: none;
    text-decoration: none;
    color: #54656f;
    font-size: 22px;
}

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

    .chat-header {
        padding: 0 8px;
        gap: 7px;
    }

    .header-name {
        font-size: 13px;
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

    .mobile-back {
        display: inline-block;
    }
}

</style>
</head>

<body>

<div class="app">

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

    </header>

    <?php if ($error): ?>
        <div class="error-message">
            <?= chatEscape($error) ?>
        </div>
    <?php endif; ?>

    <section class="messages" id="messages">

        <div class="date-note">
    TEST UPDATED VERSION
</div>

        <?php if (empty($messages)): ?>

            <div class="empty-messages">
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

                    <?php if (!$isDeleted): ?>

                        <div class="message-actions">

                            <button
                                type="button"
                                data-message-action="reply_preview"
                                data-message-id="<?= (int) $message['id'] ?>"
                            >Reply</button>

                            <?php if ($isSent): ?>

                                <button
                                    type="button"
                                    data-message-action="edit"
                                    data-message-id="<?= (int) $message['id'] ?>"
                                    data-message-body="<?= chatEscape($messageText) ?>"
                                >Edit</button>

                                <button
                                    type="button"
                                    data-message-action="delete"
                                    data-message-id="<?= (int) $message['id'] ?>"
                                >Delete</button>

                            <?php endif; ?>

                            <button
                                type="button"
                                data-message-action="star"
                                data-message-id="<?= (int) $message['id'] ?>"
                            >Star</button>

                            <button
                                type="button"
                                data-message-action="pin"
                                data-message-id="<?= (int) $message['id'] ?>"
                            >Pin</button>

                            <button
                                type="button"
                                data-message-action="forward"
                                data-message-id="<?= (int) $message['id'] ?>"
                            >Forward</button>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </section>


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

        <div class="composer-inner">

            <div class="reply-preview" id="replyPreview">

                <div class="reply-preview-content">

                    <div class="reply-preview-title">
                        Replying to message
                    </div>

                    <div class="reply-preview-text" id="replyPreviewText"></div>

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
            name="send_message"
            value="1"
            class="send-button"
            id="sendButton"
            title="Send message"
        >➤</button>

    </form>

</main>

</div>


<script>

const messageArea = document.getElementById('messages');
const messageInput = document.getElementById('messageInput');
const searchInput = document.getElementById('searchChats');

if (messageArea) {
    messageArea.scrollTop = messageArea.scrollHeight;
}

// Search conversations and contacts.
if (searchInput) {

    searchInput.addEventListener('input', function () {

        const searchTerm = this.value.toLowerCase().trim();

        document.querySelectorAll('.chat-item').forEach(function (item) {

            const searchText = item.dataset.search || '';

            item.style.display = searchText.includes(searchTerm)
                ? ''
                : 'none';

        });

    });

}

// Enter sends message; Shift + Enter creates a new line.
if (messageInput) {

    messageInput.addEventListener('keydown', function (event) {

        if (event.key === 'Enter' && !event.shiftKey) {

            event.preventDefault();

            if (this.value.trim() !== '') {
                document.getElementById('messageForm').requestSubmit();
            }

        }

    });

    messageInput.addEventListener('input', function () {

        this.style.height = 'auto';
        this.style.height = Math.min(this.scrollHeight, 120) + 'px';

    });

}

</script>

<script src="chat.js"></script>

</body>
</html>
