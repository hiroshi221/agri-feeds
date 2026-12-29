<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Landing Page</title>
    <link rel="stylesheet" href="../public/css/style.css">
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
</head>
<body>
    <header>
        <?php include '../includes/header.php'; ?>
    </header>

    <main class="container">
        <div class="text-center">
            <img src="../public/images/logo-orange.png" alt="Logo" class="img-fluid">
            <h1>Welcome to Our Landing Page</h1>
            <p>Your journey starts here. Explore our services and offerings.</p>
            <button class="btn btn-primary" id="loginBtn">Login</button>
        </div>
    </main>

    <footer>
        <?php include '../includes/footer.php'; ?>
    </footer>

    <div id="loginModal" class="modal fade" tabindex="-1" role="dialog">
        <?php include 'login-modal.php'; ?>
    </div>

    <script src="https://code.jquery.com/jquery-3.5.1.slim.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.9.2/dist/umd/popper.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    <script src="../public/js/login-popup.js"></script>
</body>
</html>