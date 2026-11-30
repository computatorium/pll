// Get the account menu and the main menu button.
const accountMenu = document.getElementById('account');
const menuButton = document.getElementById('menu-button');

// Close the account menu when unfocused, clicks outside the menu, or when Escape is pressed, so it doesn't hang around and be annoying.
if (accountMenu) {
    document.addEventListener('click', (event) => {
        if (!accountMenu.contains(event.target)) {
            accountMenu.open = false;
        }
    });

    // Close the account menu when focus leaves the menu and does not go to a child element.
    accountMenu.addEventListener('focusout', (event) => {
        if (event.relatedTarget && !accountMenu.contains(event.relatedTarget)) {
            accountMenu.open = false;
        }
    });

    // Close the account menu when Escape is pressed.
    accountMenu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && accountMenu.open) {
            accountMenu.open = false;
            accountMenu.querySelector('summary').focus();
        }
    });
}

// Toggle the main menu on small screens and close it when Escape is pressed.
if (menuButton) {
    const isOpen = () => menuButton.getAttribute('aria-expanded') === 'true';
    const setOpen = (open) => menuButton.setAttribute('aria-expanded', open);

    menuButton.hidden = false;
    menuButton.addEventListener('click', () => setOpen(!isOpen()));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen()) {
            setOpen(false);
            menuButton.focus();
        }
    });
}
