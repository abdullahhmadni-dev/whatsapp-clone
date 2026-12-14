
// Chat Functions

function sendMessage() {
    const input = document.querySelector("#messageInput");
    const messages = document.querySelector("#chatMessages");

    if (!input || !messages) return;

    const messageText = input.value.trim();

    if (messageText === "") return;

    const message = document.createElement("div");
    message.className = "message sent";
    message.textContent = messageText;

    messages.appendChild(message);

    input.value = "";
    messages.scrollTop = messages.scrollHeight;
}

function handleMessageKey(event) {
    if (event.key === "Enter") {
        sendMessage();
    }
}
