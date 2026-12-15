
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

try {
    // Contact ID ya phone number dono accept karein.
    $contactUserId = 0;

    if (!empty($_POST['contact_user_id'])) {
        $contactUserId = (int) $_POST['contact_user_id'];
    } elseif (!empty($_POST['phone_number'])) {
        $phone = trim($_POST['phone_number']);

        $stmt = $conn->prepare(
            "SELECT id FROM users WHERE phone_number = ? LIMIT 1"
        );
        $stmt->execute([$phone]);
        $contactUserId = (int) $stmt->fetchColumn();
    }

    if ($contactUserId <= 0 || $contactUserId === $currentUserId) {
        throw new Exception('Invalid contact selected.');
    }

    // Confirm karein ke user ne contact save kiya hua hai.
    $stmt = $conn->prepare(
        "SELECT id FROM contacts
         WHERE user_id = ? AND contact_user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$currentUserId, $contactUserId]);

    if (!$stmt->fetchColumn()) {
        throw new Exception('This user is not in your saved contacts.');
    }

    // Blocked users ke saath chat open na ho.
    $stmt = $conn->prepare(
        "SELECT id FROM blocked_users
         WHERE (blocker_id = ? AND blocked_id = ?)
            OR (blocker_id = ? AND blocked_id = ?)
         LIMIT 1"
    );
    $stmt->execute([
        $currentUserId,
        $contactUserId,
        $contactUserId,
        $currentUserId
    ]);

    if ($stmt->fetchColumn()) {
        throw new Exception('Chat cannot be opened because one user has blocked the other.');
    }

    $conn->beginTransaction();

    // Existing active private chat find karein.
    $stmt = $conn->prepare(
        "SELECT c.id
         FROM chats c
         INNER JOIN chat_members me
            ON me.chat_id = c.id
           AND me.user_id = ?
           AND me.left_at IS NULL
         INNER JOIN chat_members other_member
            ON other_member.chat_id = c.id
           AND other_member.user_id = ?
           AND other_member.left_at IS NULL
         WHERE c.chat_type = 'private'
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([$currentUserId, $contactUserId]);
    $chatId = (int) $stmt->fetchColumn();

    if (!$chatId) {
        // New private chat.
        $stmt = $conn->prepare(
            "INSERT INTO chats (chat_type, created_by)
             VALUES ('private', ?)"
        );
        $stmt->execute([$currentUserId]);

        $chatId = (int) $conn->lastInsertId();

        // Add both users as chat members.
        $stmt = $conn->prepare(
            "INSERT INTO chat_members (chat_id, user_id, role)
             VALUES (?, ?, 'member'), (?, ?, 'member')"
        );

        $stmt->execute([
            $chatId,
            $currentUserId,
            $chatId,
            $contactUserId
        ]);
    }

    $conn->commit();

    redirect('chat.php?chat_id=' . $chatId);

} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Open chat error: ' . $e->getMessage());

    http_response_code(400);
    exit('Unable to open chat. Please go back and try again.');
}
