
// Notification Functions

function showNotification(title, message) {
    if (!("Notification" in window)) {
        alert(title + ": " + message);
        return;
    }

    if (Notification.permission === "granted") {
        new Notification(title, {
            body: message
        });
    } else if (Notification.permission !== "denied") {
        Notification.requestPermission().then(permission => {
            if (permission === "granted") {
                new Notification(title, {
                    body: message
                });
            }
        });
    }
}
