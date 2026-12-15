
document.addEventListener('click', async function (event) {

    const button = event.target.closest('[data-message-action]');

    if (!button) return;

    const action = button.dataset.messageAction;
    const messageId = button.dataset.messageId;

    if (!action || !messageId) return;

    const csrfInput = document.querySelector('input[name="csrf_token"]');

    if (!csrfInput) {
        alert('Security token not found. Please refresh the page.');
        return;
    }

    let messageBody = '';
    let destinationChatId = '';

    if (action === 'edit') {

        messageBody = prompt(
            'Edit your message:',
            button.dataset.messageBody || ''
        );

        if (messageBody === null) return;

        if (!messageBody.trim()) {
            alert('Message cannot be empty.');
            return;
        }

        if (messageBody.length > 5000) {
            alert('Message cannot exceed 5000 characters.');
            return;
        }
    }

    if (action === 'delete') {

        if (!confirm('Are you sure you want to delete this message?')) {
            return;
        }
    }

    if (action === 'forward') {

        destinationChatId = prompt('Enter the destination chat ID:');

        if (!destinationChatId) return;

        if (!/^[1-9]\d*$/.test(destinationChatId)) {
            alert('Invalid chat ID.');
            return;
        }
    }

    const formData = new FormData();

    formData.append('action', action);
    formData.append('message_id', messageId);
    formData.append('csrf_token', csrfInput.value);

    if (action === 'edit') {
        formData.append('message_body', messageBody);
    }

    if (action === 'forward') {
        formData.append('destination_chat_id', destinationChatId);
    }

    button.disabled = true;

    try {

        const response = await fetch('chat_actions.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
            alert(result.message || 'Action failed.');
            return;
        }

        if (action === 'reply_preview') {

            document.dispatchEvent(
                new CustomEvent('chat:reply-selected', {
                    detail: result.data
                })
            );

            return;
        }

        alert(result.message || 'Action completed.');

        window.location.reload();

    } catch (error) {

        console.error('Chat action error:', error);
        alert('Could not connect to the server.');

    } finally {

        button.disabled = false;

    }

});


// Display selected reply.
document.addEventListener('chat:reply-selected', function (event) {

    const data = event.detail || {};

    const preview = document.getElementById('replyPreview');
    const previewText = document.getElementById('replyPreviewText');
    const messageInput = document.getElementById('messageInput');

    if (!preview || !previewText) return;

    previewText.textContent = data.message_body || 'Message';

    preview.style.display = 'flex';

    if (messageInput) {
        messageInput.focus();
    }

});


// Cancel reply preview.
document.addEventListener('click', function (event) {

    if (!event.target.closest('#cancelReply')) return;

    const preview = document.getElementById('replyPreview');
    const previewText = document.getElementById('replyPreviewText');

    if (preview) {
        preview.style.display = 'none';
    }

    if (previewText) {
        previewText.textContent = '';
    }

});
