
<?php
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('../auth/login.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('../index.php');
}

verify_csrf();

$currentUserId = (int) $_SESSION['user_id'];
$phone = trim($_POST['phone'] ?? '');

if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
    $_SESSION['chat_error'] = 'Enter a valid phone number with country code.';
    redirect('../index.php');
}

try {
    // Find receiver without requiring a saved contact.
    $stmt = $conn->prepare(
        "SELECT id
         FROM users
         WHERE phone_number = ?
           AND is_verified = 1
         LIMIT 1"
    );
    $stmt->execute([$phone]);
    $receiver = $stmt->fetch();

    if (!$receiver) {
        $_SESSION['chat_error'] = 'This number is not registered.';
        redirect('../index.php');
    }

    $receiverId = (int) $receiver['id'];

    if ($receiverId === $currentUserId) {
        $_SESSION['chat_error'] = 'You cannot start a chat with yourself.';
        redirect('../index.php');
    }

    // Reuse an existing private conversation if one exists.
    $stmt = $conn->prepare(
        "SELECT c.id
         FROM chats c
         INNER JOIN chat_members a
            ON a.chat_id = c.id
           AND a.user_id = ?
           AND a.left_at IS NULL
         INNER JOIN chat_members b
            ON b.chat_id = c.id
           AND b.user_id = ?
           AND b.left_at IS NULL
         WHERE c.chat_type = 'private'
         LIMIT 1"
    );
    $stmt->execute([$currentUserId, $receiverId]);
    $existingChat = $stmt->fetch();

    if ($existingChat) {
        redirect('chat.php?chat_id=' . (int) $existingChat['id']);
    }

    // Create a new private chat for both users.
    $conn->beginTransaction();

    $stmt = $conn->prepare(
        "INSERT INTO chats (chat_type, created_by)
         VALUES ('private', ?)"
    );
    $stmt->execute([$currentUserId]);

    $chatId = (int) $conn->lastInsertId();

    $stmt = $conn->prepare(
        "INSERT INTO chat_members (chat_id, user_id, role)
         VALUES (?, ?, 'member'), (?, ?, 'member')"
    );
    $stmt->execute([
        $chatId,
        $currentUserId,
        $chatId,
        $receiverId
    ]);

    $conn->commit();

    redirect('chat.php?chat_id=' . $chatId);

} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Start chat error: ' . $e->getMessage());
    $_SESSION['chat_error'] = 'Unable to start chat. Please try again.';
    redirect('../index.php');
}
