
// Contact Functions

function searchContacts() {
    const searchInput = document.querySelector("#searchInput");

    if (!searchInput) return;

    const searchText = searchInput.value.toLowerCase();

    document.querySelectorAll(".contact-item").forEach(contact => {
        contact.style.display =
            contact.textContent.toLowerCase().includes(searchText)
            ? "flex"
            : "none";
    });
}

function openContact(name) {
    const chatName = document.querySelector("#chatName");

    if (chatName) {
        chatName.textContent = name;
    }
}
