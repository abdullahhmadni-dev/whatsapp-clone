
// Main Application JavaScript

document.addEventListener("DOMContentLoaded", function () {
    console.log("WhatsApp Clone Loaded");

    const searchInput = document.querySelector("#searchInput");

    if (searchInput) {
        searchInput.addEventListener("input", function () {
            const searchText = this.value.toLowerCase();

            document.querySelectorAll(".contact-item").forEach(contact => {
                contact.style.display =
                    contact.textContent.toLowerCase().includes(searchText)
                    ? "flex"
                    : "none";
            });
        });
    }
});
