document.addEventListener('DOMContentLoaded', function() {
    const loginModal = document.getElementById('loginModal');
    const loginButton = document.getElementById('loginButton');
    const closeModalButton = document.getElementById('closeModalButton');

    // Show the login modal
    loginButton.addEventListener('click', function() {
        loginModal.style.display = 'block';
    });

    // Hide the login modal
    closeModalButton.addEventListener('click', function() {
        loginModal.style.display = 'none';
    });

    // Close the modal when clicking outside of it
    window.addEventListener('click', function(event) {
        if (event.target === loginModal) {
            loginModal.style.display = 'none';
        }
    });
});