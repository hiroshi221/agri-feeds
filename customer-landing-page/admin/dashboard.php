<?php
session_start();
require_once '../includes/auth.php';
require_once '../includes/header.php';
?>

<div class="container">
    <h1 class="text-center">Admin Dashboard</h1>
    <div class="row">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h2>Overview</h2>
                </div>
                <div class="card-body">
                    <p>Welcome to the admin dashboard. Here you can manage your application.</p>
                    <ul>
                        <li><a href="#">View Users</a></li>
                        <li><a href="#">Manage Content</a></li>
                        <li><a href="#">View Reports</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
require_once '../includes/footer.php';
?>