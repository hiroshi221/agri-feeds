<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="../css/admin-style.css">
    <link rel="stylesheet" href="../../public/css/style.css">
</head>
<body>
    <div class="container-fluid">
        <header>
            <h1>Admin Dashboard</h1>
        </header>
        <div class="row">
            <?php include 'sidebar.php'; ?>
            <main class="col-md-9">
                <h2>Welcome to the Admin Panel</h2>
                <p>This is where you can manage your application.</p>
                <!-- Additional admin content goes here -->
            </main>
        </div>
    </div>
    <script src="../../public/js/login-popup.js"></script>
</body>
</html>