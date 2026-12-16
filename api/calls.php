<?php
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function callJson(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function callIsParticipant(PDO $conn, int $callId, int $userId): bool
{
    $stmt = $conn->prepare(
        "SELECT 1 FROM call_participants
         WHERE call_id = ? AND user_id = ? LIMIT 1"
    );
    $stmt->execute([$callId, $userId]);
    return (bool) $stmt->fetchColumn();
}

if (empty($_SESSION['user_id'])) {
    callJson(['success' => false, 'message' => 'Please log in again.'], 401);
}

$userId = (int) $_SESSION['user_id'];

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        callJson(['success' => false, 'message' => 'Invalid request method.'], 405);
    }

    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'start') {
        $chatId = (int)($_POST['chat_id'] ?? 0);
        $type = (string)($_POST['call_type'] ?? '');

        if ($chatId < 1 || !in_array($type, ['voice', 'video'], true)) {
            callJson(['success' => false, 'message' => 'Invalid call details.'], 422);
        }

        $stmt = $conn->prepare(
            "SELECT om.user_id
             FROM chats c
             INNER JOIN chat_members me
                ON me.chat_id = c.id AND me.user_id = ? AND me.left_at IS NULL
             INNER JOIN chat_members om
                ON om.chat_id = c.id AND om.user_id <> ? AND om.left_at IS NULL
             WHERE c.id = ? AND c.chat_type = 'private'
             LIMIT 1"
        );
        $stmt->execute([$userId, $userId, $chatId]);
        $receiverId = (int)$stmt->fetchColumn();

        if ($receiverId < 1) {
            callJson(['success' => false, 'message' => 'Private chat not found or access denied.'], 403);
        }

        $stmt = $conn->prepare(
            "SELECT c.id
             FROM calls c
             INNER JOIN call_participants cp ON cp.call_id = c.id
             WHERE cp.user_id IN (?, ?)
               AND c.call_status IN ('initiated', 'ringing', 'answered')
             LIMIT 1"
        );
        $stmt->execute([$userId, $receiverId]);
        if ($stmt->fetchColumn()) {
            callJson(['success' => false, 'message' => 'One of these users is already in a call.'], 409);
        }

        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare(
                "INSERT INTO calls (caller_id, chat_id, call_type, call_status, started_at)
                 VALUES (?, ?, ?, 'ringing', NOW())"
            );
            $stmt->execute([$userId, $chatId, $type]);
            $callId = (int)$conn->lastInsertId();

            // The caller is already joined; the other participant is being rung.
            $stmt = $conn->prepare(
                "INSERT INTO call_participants
                    (call_id, user_id, participant_status, joined_at)
                 VALUES (?, ?, 'answered', NOW()), (?, ?, 'ringing', NULL)"
            );
            $stmt->execute([$callId, $userId, $callId, $receiverId]);
            $conn->commit();

            callJson([
                'success' => true,
                'call_id' => $callId,
                'receiver_id' => $receiverId,
                'call_type' => $type,
                'call_status' => 'ringing'
            ]);
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    if ($action === 'poll') {
        $callId = (int)($_POST['call_id'] ?? 0);
        $incoming = null;
        $signals = [];
        $status = null;

        $stmt = $conn->prepare(
            "SELECT c.id AS call_id, c.caller_id, c.chat_id, c.call_type,
                    c.call_status, c.created_at,
                    u.username, u.display_name, u.profile_picture
             FROM calls c
             INNER JOIN call_participants cp ON cp.call_id = c.id
             INNER JOIN users u ON u.id = c.caller_id
             WHERE cp.user_id = ?
               AND cp.participant_status = 'ringing'
               AND c.call_status = 'ringing'
               AND c.caller_id <> ?
             ORDER BY c.id DESC LIMIT 1"
        );
        $stmt->execute([$userId, $userId]);
        $incoming = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($callId > 0 && callIsParticipant($conn, $callId, $userId)) {
            $stmt = $conn->prepare("SELECT call_status FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $status = $stmt->fetchColumn() ?: null;

            // Do not consume the offer/ICE messages while the receiver is
            // still deciding whether to answer. The receiver creates its
            // RTCPeerConnection only after accepting the call.
            if ($status === 'answered') {
                $stmt = $conn->prepare(
                    "SELECT id, sender_id, signal_type, signal_data
                     FROM call_signals
                     WHERE call_id = ? AND receiver_id = ? AND consumed_at IS NULL
                     ORDER BY id ASC LIMIT 100"
                );
                $stmt->execute([$callId, $userId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $row) {
                    $signals[] = [
                        'id' => (int)$row['id'],
                        'sender_id' => (int)$row['sender_id'],
                        'signal_type' => $row['signal_type'],
                        'signal_data' => json_decode($row['signal_data'], true)
                    ];
                }

                if ($rows) {
                    $ids = array_map(static fn($row) => (int)$row['id'], $rows);
                    $marks = implode(',', array_fill(0, count($ids), '?'));
                    $update = $conn->prepare(
                        "UPDATE call_signals SET consumed_at = NOW()
                         WHERE id IN ($marks) AND receiver_id = ?"
                    );
                    $update->execute([...$ids, $userId]);
                }
            }
        }

        callJson([
            'success' => true,
            'incoming_call' => $incoming,
            'signals' => $signals,
            'call_status' => $status
        ]);
    }

    if ($action === 'signal') {
        $callId = (int)($_POST['call_id'] ?? 0);
        $receiverId = (int)($_POST['receiver_id'] ?? 0);
        $type = (string)($_POST['signal_type'] ?? '');
        $raw = (string)($_POST['signal_data'] ?? '');

        if ($callId < 1 || $receiverId < 1 ||
            !in_array($type, ['offer', 'answer', 'candidate'], true)) {
            callJson(['success' => false, 'message' => 'Invalid signaling data.'], 422);
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
            callJson(['success' => false, 'message' => 'Signal data is not valid JSON.'], 422);
        }

        if (!callIsParticipant($conn, $callId, $userId) ||
            !callIsParticipant($conn, $callId, $receiverId) ||
            $receiverId === $userId) {
            callJson(['success' => false, 'message' => 'Call participant check failed.'], 403);
        }

        $stmt = $conn->prepare("SELECT call_status FROM calls WHERE id = ? LIMIT 1");
        $stmt->execute([$callId]);
        $status = $stmt->fetchColumn();

        if (!in_array($status, ['ringing', 'answered'], true)) {
            callJson(['success' => false, 'message' => 'Call is no longer active.'], 409);
        }

        $stmt = $conn->prepare(
            "INSERT INTO call_signals
                (call_id, sender_id, receiver_id, signal_type, signal_data)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $callId, $userId, $receiverId, $type,
            json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE)
        ]);

        callJson(['success' => true]);
    }

    if ($action === 'answer') {
        $callId = (int)($_POST['call_id'] ?? 0);
        if ($callId < 1 || !callIsParticipant($conn, $callId, $userId)) {
            callJson(['success' => false, 'message' => 'Call not found.'], 404);
        }

        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare(
                "UPDATE calls SET call_status = 'answered', answered_at = NOW()
                 WHERE id = ? AND call_status = 'ringing' AND caller_id <> ?"
            );
            $stmt->execute([$callId, $userId]);
            if ($stmt->rowCount() !== 1) {
                $conn->rollBack();
                callJson(['success' => false, 'message' => 'This call is no longer available.'], 409);
            }

            $stmt = $conn->prepare(
                "UPDATE call_participants
                 SET participant_status = 'answered', joined_at = NOW()
                 WHERE call_id = ? AND user_id = ? AND participant_status = 'ringing'"
            );
            $stmt->execute([$callId, $userId]);
            $conn->commit();
            callJson(['success' => true]);
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    if ($action === 'reject') {
        $callId = (int)($_POST['call_id'] ?? 0);
        if ($callId < 1 || !callIsParticipant($conn, $callId, $userId)) {
            callJson(['success' => false, 'message' => 'Call not found.'], 404);
        }

        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare(
                "UPDATE calls SET call_status = 'rejected', ended_at = NOW()
                 WHERE id = ? AND call_status = 'ringing' AND caller_id <> ?"
            );
            $stmt->execute([$callId, $userId]);
            if ($stmt->rowCount() !== 1) {
                $conn->rollBack();
                callJson(['success' => false, 'message' => 'This call is no longer ringing.'], 409);
            }

            $stmt = $conn->prepare(
                "UPDATE call_participants
                 SET participant_status = CASE WHEN user_id = ? THEN 'rejected' ELSE 'left' END,
                     left_at = NOW()
                 WHERE call_id = ?"
            );
            $stmt->execute([$userId, $callId]);
            $conn->commit();
            callJson(['success' => true]);
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    if ($action === 'end') {
        $callId = (int)($_POST['call_id'] ?? 0);
        if ($callId < 1 || !callIsParticipant($conn, $callId, $userId)) {
            callJson(['success' => false, 'message' => 'Call not found.'], 404);
        }

        $stmt = $conn->prepare(
            "UPDATE calls
             SET call_status = CASE WHEN answered_at IS NULL THEN 'missed' ELSE 'ended' END,
                 ended_at = NOW(),
                 duration_seconds = CASE
                    WHEN answered_at IS NULL THEN 0
                    ELSE TIMESTAMPDIFF(SECOND, answered_at, NOW())
                 END
             WHERE id = ? AND call_status IN ('initiated', 'ringing', 'answered')"
        );
        $stmt->execute([$callId]);

        $stmt = $conn->prepare(
            "UPDATE call_participants
             SET participant_status = CASE
                    WHEN participant_status = 'ringing' THEN 'missed'
                    ELSE 'left'
                 END,
                 left_at = COALESCE(left_at, NOW())
             WHERE call_id = ?"
        );
        $stmt->execute([$callId]);

        callJson(['success' => true]);
    }

    callJson(['success' => false, 'message' => 'Unknown call action.'], 400);

} catch (Throwable $e) {
    error_log('Calling API: ' . $e->getMessage());
    callJson(['success' => false, 'message' => 'Server error while processing call.'], 500);
}
