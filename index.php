<?php
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/security_headers.php';
$checkoutDeliveryConfig = require __DIR__ . '/checkout_delivery_config.php';

// Handle customer login AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'customer_login') {
    require_once 'db_conn.php';
    header('Content-Type: application/json');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    if (empty($username) || empty($password)) {
        echo json_encode(['success' => false, 'message' => 'Username and password are required']);
        exit;
    }
    $stmt = $conn->prepare('SELECT customer_id, username, email, password FROM customer WHERE is_active = 1 AND (username = ? OR email = ?) LIMIT 1');
    $stmt->bind_param('ss', $username, $username);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result && $result->num_rows === 1) {
        $row = $result->fetch_assoc();
        if (!empty($row['password']) && password_verify($password, $row['password'])) {
            session_regenerate_id(true);
            unset($_SESSION['admin_id'], $_SESSION['admin_email']);
            $_SESSION['user_id'] = $row['customer_id'];
            $_SESSION['type'] = 'customer';
            $_SESSION['username'] = $row['username'];
            $_SESSION['login_username'] = $row['username'];
            $_SESSION['email'] = $row['email'];
            $conn->query("UPDATE customer SET last_active = NOW() WHERE customer_id = " . (int)$row['customer_id']);
            echo json_encode(['success' => true, 'redirect' => 'customer/customer_dashboard.php']);
            exit;
        }
    }
    echo json_encode(['success' => false, 'message' => 'Invalid username or password']);
    exit;
}

// Handle customer registration AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'customer_register') {
    require_once 'db_conn.php';
    header('Content-Type: application/json');
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $loginUsername = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $deliveryBarangay = trim($_POST['delivery_barangay'] ?? '');
    $deliveryStreet = trim($_POST['delivery_street_purok'] ?? '');
    $deliveryLandmark = trim($_POST['delivery_landmark'] ?? '');
    $deliveryLatitude = filter_var($_POST['delivery_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $deliveryLongitude = filter_var($_POST['delivery_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $address = implode(', ', array_filter([$deliveryStreet, $deliveryBarangay, $deliveryLandmark, $checkoutDeliveryConfig['city_label']]));
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $normalizedPhone = preg_replace('/\D+/', '', $phone);

    if (empty($firstName) || empty($lastName) || empty($loginUsername) || empty($email) || empty($phone)
        || $deliveryBarangay === '' || $deliveryStreet === '' || empty($password) || empty($confirm)) {
        echo json_encode(['success' => false, 'message' => 'Complete your name, username, email, Philippine mobile number, barangay, street/purok, and password fields.']);
        exit;
    }
    if (!in_array($deliveryBarangay, $checkoutDeliveryConfig['barangays'], true)) {
        echo json_encode(['success' => false, 'message' => 'Choose a valid service-area barangay.']);
        exit;
    }
    if (!preg_match('/^(?:63|0)?9\d{9}$/', $normalizedPhone)) {
        echo json_encode(['success' => false, 'message' => 'Enter a valid Philippine mobile number (09XX XXX XXXX).']);
        exit;
    }
    if ($deliveryLatitude === false || $deliveryLongitude === false
        || $deliveryLatitude < -90 || $deliveryLatitude > 90
        || $deliveryLongitude < -180 || $deliveryLongitude > 180) {
        echo json_encode(['success' => false, 'message' => 'Set your delivery pin on the map before registering.']);
        exit;
    }
    require_once __DIR__ . '/checkout_pricing_helper.php';
    if (!checkoutLocationIsInServiceArea((float)$deliveryLatitude, (float)$deliveryLongitude, $checkoutDeliveryConfig)) {
        echo json_encode(['success' => false, 'message' => 'Your delivery pin must be inside the Toril service area.']);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
        exit;
    }
    if (strlen($password) < 8 || strlen($password) > 16
        || !preg_match('/[A-Z]/', $password)
        || !preg_match('/[a-z]/', $password)
        || !preg_match('/[0-9]/', $password)
        || !preg_match('/[^A-Za-z0-9]/', $password)) {
        echo json_encode(['success' => false, 'message' => 'Password must be 8-16 characters and include uppercase, lowercase, number and special character']);
        exit;
    }
    if ($password !== $confirm) {
        echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
        exit;
    }
    if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $loginUsername)) {
        echo json_encode(['success' => false, 'message' => 'Username must be 3-40 characters using letters, numbers, dot, dash or underscore']);
        exit;
    }
    $usernameCheck = $conn->prepare('SELECT customer_id FROM customer WHERE username = ? LIMIT 1');
    $usernameCheck->bind_param('s', $loginUsername);
    $usernameCheck->execute();
    if ($usernameCheck->get_result()->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => 'Username already registered']);
        exit;
    }
    // Check if email already exists
    $check = $conn->prepare('SELECT customer_id FROM customer WHERE email = ? LIMIT 1');
    $check->bind_param('s', $email);
    $check->execute();
    if ($check->get_result()->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => 'Email already registered']);
        exit;
    }
    $phoneCheck = $conn->query('SELECT phone FROM customer WHERE phone IS NOT NULL AND phone <> ""');
    while ($existingCustomer = $phoneCheck->fetch_assoc()) {
        if (preg_replace('/\D+/', '', (string)$existingCustomer['phone']) === $normalizedPhone) {
            echo json_encode(['success' => false, 'message' => 'Phone number already registered']);
            exit;
        }
    }
    $hashed = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('INSERT INTO customer (username, first_name, last_name, email, password, phone, address, delivery_barangay, delivery_street_purok, delivery_landmark, delivery_latitude, delivery_longitude) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param(
        'ssssssssssdd',
        $loginUsername,
        $firstName,
        $lastName,
        $email,
        $hashed,
        $phone,
        $address,
        $deliveryBarangay,
        $deliveryStreet,
        $deliveryLandmark,
        $deliveryLatitude,
        $deliveryLongitude
    );
    if ($stmt->execute()) {
        session_regenerate_id(true);
        echo json_encode(['success' => true, 'message' => 'Registration successful! You can now log in.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again.']);
    }
    exit;
}

// If customer already logged in, redirect to dashboard
if (isset($_SESSION['user_id']) && $_SESSION['type'] === 'customer') {
    header('Location: customer/customer_dashboard.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agrifeeds Digital | Smart Feed Ordering & Delivery</title>
    <link rel="stylesheet" href="css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="js/leaflet/leaflet.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Inter', sans-serif; }</style>
</head>
<body>

<!-- ====== NAVBAR ====== -->
<nav class="navbar-agrifeeds" id="navbar">
    <div class="navbar-inner">
        <a href="#" class="navbar-brand">
            <img src="img/agrifeeds-logo.png" alt="Agrifeeds Digital" style="height: 60px; width: auto; display: block; object-fit: contain;">
            <div class="brand-text">AgriFeeds <span>Digital</span></div>
        </a>
        <ul class="navbar-nav" id="navMenu">
            <li><a href="#home" class="active">Home</a></li>
            <li><a href="#services">Products</a></li>
            <li><a href="#solutions">Solutions</a></li>
            <li><a href="#contact">Contact</a></li>
            <li><a href="driver/driver_portal.php">Driver portal</a></li>
            <li><button class="btn-login-nav" onclick="openLoginModal()">Login</button></li>
        </ul>
        <button class="navbar-toggler" onclick="toggleMobileMenu()">
            <span></span><span></span><span></span>
        </button>
    </div>
</nav>

<!-- ====== HERO SECTION ====== -->
<section class="hero-section" id="home">
    <div class="hero-bg"></div>
    <div class="hero-content">
        <div class="hero-badge">
            <span class="dot"></span>
            Smart feed ordering for modern farms
        </div>
        <h1 class="hero-title">
            Reliable Feed Supply<br>
            <span class="highlight">Delivered to Your Farm</span><br>
            in Davao City
        </h1>
        <p class="hero-subtitle">
            Agrifeeds Digital helps farmers, livestock raisers, and pet owners order poultry, swine, pet, and specialty feeds online with flexible delivery and dependable supply.
        </p>
        <div class="hero-buttons">
            <button class="btn-primary" onclick="openLoginModal()">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/><path d="M9 21V9"/></svg>
                Order Feed Now
            </button>
            <a href="#services" class="btn-outline">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                Browse Products
            </a>
        </div>
    </div>
</section>

<!-- ====== SERVICES SECTION ====== -->
<section class="section" id="services">
    <div class="section-header">
        <p class="section-label">Feeds & Farm Supply Marketplace</p>
        <h2 class="section-title">Feed and farm essentials from local suppliers</h2>
        <p class="section-desc">Browse livestock feeds, supplements, veterinary medicines, and farm equipment from registered merchant partners.</p>
    </div>
    <div class="services-grid">
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 5L5 19"/><path d="M9 5h10v10"/></svg>
            </div>
            <h3>Commercial Feeds (Bulk)</h3>
            <p>Bulk swine and poultry feed sacks. The proposal names Vienovo as an example; merchants confirm the available formulation and price.</p>
        </div>
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12h18"/><path d="M12 3v18"/><circle cx="12" cy="12" r="8"/></svg>
            </div>
            <h3>Retail Feeds & Supplements</h3>
            <p>Find retail feed bags, feed premixes, and vitamins for livestock and pet owners.</p>
        </div>
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 19c0-4 3-7 6-7s6 3 6 7"/><path d="M6 19V8l6-4 6 4v11"/><path d="M9 13h6"/></svg>
            </div>
            <h3>Veterinary Medicines</h3>
            <p>Browse dewormers, antibiotics, vaccines, and feed additives listed by partner merchants.</p>
        </div>
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 16c2-1 4-1 6 0s4 1 6 0 4-1 4 0"/><path d="M4 8c2-1 4-1 6 0s4 1 6 0 4-1 4 0"/><path d="M4 12h16"/></svg>
            </div>
            <h3>Other Agricultural Products</h3>
            <p>Browse additional agricultural products and supplies offered by partner agrivet merchants.</p>
        </div>
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 000 7H14.5a3.5 3.5 0 010 7H6"/></svg>
            </div>
            <h3>Registered Merchant Partners</h3>
            <p>Partner suppliers confirm product details, stock, and order preparation through the marketplace.</p>
        </div>
        <div class="service-card">
            <div class="service-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 11h18"/><path d="M7 7h10v10H7z"/><path d="M5 15l-2 4"/><path d="M19 15l2 4"/></svg>
            </div>
            <h3>Pickup or Delivery</h3>
            <p>Choose a convenient fulfillment arrangement and coordinate delivery updates with the supplier.</p>
        </div>
    </div>
</section>

<!-- ====== WHY CHOOSE US ====== -->
<section class="section" id="solutions">
    <div class="section-header">
        <p class="section-label">Why Agrifeeds Digital</p>
        <h2 class="section-title">Built for farmers, livestock raisers, and pet owners</h2>
    </div>
    <div class="features-grid">
        <div class="feature-item">
            <div class="feature-number">24/7</div>
            <h4>Online Ordering</h4>
            <p>Place orders anytime without traveling to multiple stores.</p>
        </div>
        <div class="feature-item">
            <div class="feature-number">GPS</div>
            <h4>Delivery Tracking</h4>
            <p>Monitor the status of every order from dispatch to arrival.</p>
        </div>
        <div class="feature-item">
            <div class="feature-number">100%</div>
            <h4>Product Quality</h4>
            <p>Partner with trusted suppliers to ensure reliable feed quality.</p>
        </div>
        <div class="feature-item">
            <div class="feature-number">Low</div>
            <h4>Operational Cost</h4>
            <p>Reduce travel and logistics waste while increasing supply efficiency.</p>
        </div>
    </div>
</section>

<!-- ====== CTA / CONTACT ====== -->
<section class="cta-section" id="contact">
    <h2>Ready to streamline your feed purchases?</h2>
    <p>Create an account and start ordering quality farm and pet feed online with fast delivery.</p>
    <div class="hero-buttons">
        <button class="btn-primary" onclick="openLoginModal('register')">
            Create Account
        </button>
        <button class="btn-outline" onclick="openLoginModal('login')">
            Log In
        </button>
    </div>
    <p style="margin-top: 1.25rem; color: var(--text-muted); font-size: 0.9rem;">Interested in delivering with us? <a href="driver/driver_portal.php" style="color: var(--green-dark); font-weight: 700;">Apply as a driver</a></p>
    <div style="margin-top: 3rem; color: var(--text-muted); font-size: 0.95rem;">
        <p>📍 Toril, Davao City</p>
        <p>📞 +63 9XX-XXX-XXXX</p>
        <p>📧 hello@agrifeedsdigital.com</p>
        <p>👋 Follow us for promos, product updates, and farm tips.</p>
    </div>
</section>

<!-- ====== FOOTER ====== -->
<footer class="footer">
    <div class="footer-inner">
        <p>&copy; 2026 Agrifeeds Digital. All rights reserved.</p>
        <div class="footer-links">
            <a href="#home">Home</a>
            <a href="#services">Products</a>
            <a href="#contact">Contact</a>
        </div>
    </div>
</footer>

<!-- ====== LOGIN / REGISTER MODAL ====== -->
<div class="modal-overlay" id="authModal">
    <div class="modal-card">
        <button class="modal-close" onclick="closeLoginModal()">&times;</button>
        <div class="modal-header">
            <div class="modal-logo-wrap">
                <img src="img/agrifeeds-logo.png" alt="Agrifeeds Digital" class="modal-logo">
            </div>
            <h2 id="modalTitle">Welcome Back</h2>
            <p id="modalSubtitle">Sign in to your Agrifeeds account</p>
        </div>

        <!-- Tabs -->
        <div class="modal-tabs">
            <button class="modal-tab active" id="tabLogin" onclick="switchTab('login')">Login</button>
            <button class="modal-tab" id="tabRegister" onclick="switchTab('register')">Register</button>
        </div>

        <!-- Alert message -->
        <div class="alert-msg" id="authAlert"></div>

        <!-- LOGIN FORM -->
        <form class="modal-form" id="loginForm" onsubmit="handleLogin(event)">
            <div class="form-group">
                <label class="form-label">Username or Email</label>
                <input type="text" name="username" class="form-input" placeholder="Enter your username or email" required>
            </div>
            <div class="form-group">
                <label class="form-label">Password</label>
                <div class="password-wrapper">
                    <input type="password" name="password" class="form-input" placeholder="••••••••" required>
                    <button type="button" class="password-toggle" onclick="togglePassword(this)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>
            <button type="submit" class="btn-submit">Log In</button>
            <div class="form-footer">
                Don't have an account? <a href="#" onclick="switchTab('register'); return false;">Register here</a>
            </div>
        </form>

        <!-- REGISTER FORM -->
        <form class="modal-form" id="registerForm" style="display:none;" onsubmit="handleRegister(event)">
            <div class="form-group">
                <label class="form-label">Username</label>
                <input type="text" name="username" class="form-input" placeholder="Choose a username" required minlength="3" maxlength="40" pattern="[A-Za-z0-9_.-]{3,40}">
                <label class="form-label">First Name</label>
                <input type="text" name="first_name" class="form-input" placeholder="Juan" required>
                <label class="form-label">Last Name</label>
                <input type="text" name="last_name" class="form-input" placeholder="Dela Cruz" required>
            </div>
            <div class="form-group">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-input" placeholder="email@example.com" required>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label class="form-label">Phone</label>
                    <input type="text" name="phone" class="form-input" placeholder="09XX-XXX-XXXX" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Barangay</label>
                    <select name="delivery_barangay" class="form-input" required>
                        <option value="">Choose barangay</option>
                        <?php foreach ($checkoutDeliveryConfig['barangays'] as $barangay): ?>
                            <option value="<?= htmlspecialchars($barangay, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($barangay, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Street / purok</label>
                <input type="text" name="delivery_street_purok" class="form-input" maxlength="180" placeholder="House number, street, or purok" required>
                <label class="form-label">Landmark (optional)</label>
                <input type="text" name="delivery_landmark" class="form-input" maxlength="180" placeholder="Nearby landmark">
            </div>
            <div class="form-group">
                <label class="form-label">Delivery map pin</label>
                <p style="color:#b7bec8; font-size:0.85rem; margin:0 0 0.5rem;">Choose the exact delivery location inside Toril or nearby service areas.</p>
                <div id="registrationDeliveryMap" role="application" aria-label="Registration delivery location map. Click to set your pin." style="height:220px; border-radius:10px; overflow:hidden;"></div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem; margin-top:0.6rem;">
                    <label class="form-label">Latitude
                        <input type="number" name="delivery_latitude" min="-90" max="90" step="any" class="form-input" required>
                    </label>
                    <label class="form-label">Longitude
                        <input type="number" name="delivery_longitude" min="-180" max="180" step="any" class="form-input" required>
                    </label>
                </div>
                <button type="button" class="btn-submit" style="margin-top:0.3rem;" onclick="useRegistrationCurrentLocation()">Use my current location</button>
                <p id="registrationLocationStatus" role="status" aria-live="polite" style="color:#b7bec8; font-size:0.85rem;">Click the map to set your delivery pin.</p>
            </div>
            <div class="form-group">
                <label class="form-label">Password</label>
                <div class="password-wrapper">
                    <input type="password" name="password" class="form-input" placeholder="8-16 chars: Aa1!" required minlength="8" maxlength="16" pattern="(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])(?=.*[^A-Za-z0-9]).{8,16}" title="Use 8-16 characters with uppercase, lowercase, number and special character">
                    <button type="button" class="password-toggle" onclick="togglePassword(this)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Confirm Password</label>
                <div class="password-wrapper">
                    <input type="password" name="confirm_password" class="form-input" placeholder="Re-enter password" required minlength="8" maxlength="16">
                    <button type="button" class="password-toggle" onclick="togglePassword(this)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>
            <button type="submit" class="btn-submit">Create Account</button>
            <div class="form-footer">
                Already have an account? <a href="#" onclick="switchTab('login'); return false;">Log in here</a>
            </div>
        </form>
    </div>
</div>

<!-- ====== CHATBOT WIDGET ====== -->
<div id="chatbot">
    <!-- Floating Toggle Button -->
    <button id="chatbot-toggle" onclick="toggleChatbot()" title="Chat with us">
        <svg id="chatbot-icon-open" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
        </svg>
        <svg id="chatbot-icon-close" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
        <span id="chatbot-badge" style="display:none;">1</span>
    </button>

    <!-- Chat Window -->
    <div id="chatbot-window">
        <div id="chatbot-header">
            <div class="chatbot-header-info">
                <div class="chatbot-avatar">Z</div>
                <div>
                    <div class="chatbot-name">Agrifeeds Assistant</div>
                    <div class="chatbot-status"><span class="status-dot"></span> Online</div>
                </div>
            </div>
            <button class="chatbot-close-btn" onclick="toggleChatbot()" title="Close chat">&times;</button>
        </div>
        <div id="chatbot-messages">
            <!-- Messages appear here -->
        </div>
        <div id="chatbot-quick-replies">
            <!-- Quick reply buttons appear here -->
        </div>
        <form id="chatbot-input-form" onsubmit="sendChatMessage(event)">
            <input type="text" id="chatbot-input" placeholder="Type your message..." autocomplete="off">
            <button type="submit" id="chatbot-send" title="Send">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>
                </svg>
            </button>
        </form>
    </div>
</div>

<style>
/* ── Chatbot Widget ── */
#chatbot { position: fixed; bottom: 24px; right: 24px; z-index: 9999; font-family: 'Inter', system-ui, -apple-system, sans-serif; }

#chatbot-toggle {
    width: 60px; height: 60px; border-radius: 50%; border: none;
    background: linear-gradient(135deg, #ff6b35, #e85d26);
    color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center;
    box-shadow: 0 4px 20px rgba(255,107,53,0.4);
    transition: all 0.3s ease; position: relative;
}
#chatbot-toggle:hover { transform: scale(1.08); box-shadow: 0 6px 28px rgba(255,107,53,0.55); }
#chatbot-badge {
    position: absolute; top: -2px; right: -2px; background: #ef4444; color: #fff;
    font-size: 11px; font-weight: 700; width: 20px; height: 20px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center; border: 2px solid #0a0a0a;
}

#chatbot-window {
    display: none; position: absolute; bottom: 72px; right: 0;
    width: 380px; max-height: 520px; border-radius: 16px; overflow: hidden;
    background: #ffffff; border: 1px solid #e2e8f0;
    box-shadow: 0 12px 48px rgba(0,0,0,0.12);
    flex-direction: column; animation: chatSlideUp 0.3s ease;
}
#chatbot-window.open { display: flex; }

@keyframes chatSlideUp {
    from { opacity: 0; transform: translateY(16px); }
    to { opacity: 1; transform: translateY(0); }
}

#chatbot-header {
    background: linear-gradient(135deg, #ff6b35, #e05520);
    padding: 14px 16px; display: flex; align-items: center; justify-content: space-between;
}
.chatbot-header-info { display: flex; align-items: center; gap: 10px; }
.chatbot-avatar {
    width: 38px; height: 38px; border-radius: 50%; background: rgba(255,255,255,0.2);
    display: flex; align-items: center; justify-content: center;
    font-weight: 800; font-size: 18px; color: #fff;
}
.chatbot-name { font-weight: 700; font-size: 15px; color: #fff; }
.chatbot-status { font-size: 12px; color: rgba(255,255,255,0.85); display: flex; align-items: center; gap: 5px; }
.status-dot { width: 7px; height: 7px; border-radius: 50%; background: #4ade80; display: inline-block; }
.chatbot-close-btn {
    background: rgba(255,255,255,0.15); border: none; color: #fff; width: 30px; height: 30px;
    border-radius: 50%; font-size: 18px; cursor: pointer; display: flex; align-items: center;
    justify-content: center; transition: background 0.2s;
}
.chatbot-close-btn:hover { background: rgba(255,255,255,0.3); }

#chatbot-messages {
    flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 10px;
    min-height: 260px; max-height: 320px; scroll-behavior: smooth;
    background: #ffffff;
}
#chatbot-messages::-webkit-scrollbar { width: 5px; }
#chatbot-messages::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }

.chat-msg { max-width: 85%; padding: 10px 14px; border-radius: 14px; font-size: 13.5px; line-height: 1.55; word-wrap: break-word; }
.chat-msg.bot {
    align-self: flex-start; background: #f1f5f9; color: #1e293b;
    border-bottom-left-radius: 4px;
}
.chat-msg.user {
    align-self: flex-end; background: linear-gradient(135deg, #ff6b35, #e85d26); color: #fff;
    border-bottom-right-radius: 4px;
}
.chat-msg.bot strong, .chat-msg.bot b { color: #ff6b35; }

.chat-typing { align-self: flex-start; display: flex; gap: 4px; padding: 12px 16px; background: #f1f5f9; border-radius: 14px; border-bottom-left-radius: 4px; }
.chat-typing span {
    width: 7px; height: 7px; background: #94a3b8; border-radius: 50%;
    animation: typingBounce 1.2s infinite;
}
.chat-typing span:nth-child(2) { animation-delay: 0.2s; }
.chat-typing span:nth-child(3) { animation-delay: 0.4s; }
@keyframes typingBounce {
    0%, 80%, 100% { transform: translateY(0); opacity: 0.4; }
    40% { transform: translateY(-6px); opacity: 1; }
}

#chatbot-quick-replies {
    padding: 0 16px 8px; display: flex; flex-wrap: wrap; gap: 6px;
    background: #ffffff;
}
.quick-reply-btn {
    background: #ffffff; border: 1.5px solid #ff6b35; color: #ff6b35; padding: 6px 14px;
    border-radius: 20px; font-size: 12px; cursor: pointer; transition: all 0.2s; font-family: inherit;
    font-weight: 500;
}
.quick-reply-btn:hover { background: #ff6b35; color: #fff; }

#chatbot-input-form {
    display: flex; align-items: center; gap: 8px; padding: 10px 12px;
    border-top: 1px solid #f1f5f9; background: #ffffff;
}
#chatbot-input {
    flex: 1; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 20px;
    padding: 9px 16px; color: #1e293b; font-size: 13.5px; outline: none;
    font-family: inherit; transition: border-color 0.2s;
}
#chatbot-input::placeholder { color: #94a3b8; }
#chatbot-input:focus { border-color: #ff6b35; background: #ffffff; }
#chatbot-send {
    width: 38px; height: 38px; border-radius: 50%; border: none;
    background: #ff6b35; color: #fff; cursor: pointer; display: flex;
    align-items: center; justify-content: center; transition: background 0.2s; flex-shrink: 0;
}
#chatbot-send:hover { background: #e55a2b; }

/* Responsive */
@media (max-width: 480px) {
    #chatbot-window { width: calc(100vw - 32px); right: -8px; bottom: 68px; max-height: 70vh; }
    #chatbot-toggle { width: 52px; height: 52px; }
}
</style>

<script>
// ── Chatbot Logic ──
let chatbotOpen = false;
let chatbotReady = false;
let chatHistory = [];

function toggleChatbot() {
    const win = document.getElementById('chatbot-window');
    const iconOpen = document.getElementById('chatbot-icon-open');
    const iconClose = document.getElementById('chatbot-icon-close');
    const badge = document.getElementById('chatbot-badge');

    chatbotOpen = !chatbotOpen;
    if (chatbotOpen) {
        win.classList.add('open');
        iconOpen.style.display = 'none';
        iconClose.style.display = 'block';
        badge.style.display = 'none';
        if (!chatbotReady) {
            chatbotReady = true;
            setTimeout(() => {
                appendBotMessage("Hello! 👋 Welcome to **AgriFeeds Digital**! I'm your AI assistant powered by Gemini.\n\nI can help you with our products, pricing, how to order, and more! What would you like to know?",
                    ['Services', 'How to Order', 'Products', 'Contact']);
            }, 400);
        }
        document.getElementById('chatbot-input').focus();
    } else {
        win.classList.remove('open');
        iconOpen.style.display = 'block';
        iconClose.style.display = 'none';
    }
}

function sendChatMessage(e) {
    e.preventDefault();
    const input = document.getElementById('chatbot-input');
    const msg = input.value.trim();
    if (!msg) return;

    appendUserMessage(msg);
    chatHistory.push({ role: 'user', text: msg });
    input.value = '';
    clearQuickReplies();
    showTyping();

    fetch('chatbot_api.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ message: msg, history: chatHistory.slice(-10) })
    })
    .then(r => r.json())
    .then(data => {
        removeTyping();
        chatHistory.push({ role: 'assistant', text: data.reply });
        appendBotMessage(data.reply, data.quickReplies || []);
    })
    .catch(() => {
        removeTyping();
        appendBotMessage("Sorry, something went wrong. Please try again!", ['Services', 'How to Order', 'Contact']);
    });
}

function appendUserMessage(text) {
    const container = document.getElementById('chatbot-messages');
    const div = document.createElement('div');
    div.className = 'chat-msg user';
    div.textContent = text;
    container.appendChild(div);
    scrollChat();
}

function appendBotMessage(text, quickReplies) {
    const container = document.getElementById('chatbot-messages');
    const div = document.createElement('div');
    div.className = 'chat-msg bot';
    div.innerHTML = formatBotText(text);
    container.appendChild(div);
    scrollChat();

    if (quickReplies && quickReplies.length > 0) {
        showQuickReplies(quickReplies);
    }

    // Show badge if chat is closed
    if (!chatbotOpen) {
        document.getElementById('chatbot-badge').style.display = 'flex';
    }
}

function formatBotText(text) {
    // Bold **text**
    text = text.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    // Newlines
    text = text.replace(/\n/g, '<br>');
    return text;
}

function showQuickReplies(replies) {
    const container = document.getElementById('chatbot-quick-replies');
    container.innerHTML = '';
    replies.forEach(r => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'quick-reply-btn';
        btn.textContent = r;
        btn.onclick = () => {
            document.getElementById('chatbot-input').value = r;
            sendChatMessage(new Event('submit'));
        };
        container.appendChild(btn);
    });
}

function clearQuickReplies() {
    document.getElementById('chatbot-quick-replies').innerHTML = '';
}

function showTyping() {
    const container = document.getElementById('chatbot-messages');
    const typing = document.createElement('div');
    typing.className = 'chat-typing';
    typing.id = 'typing-indicator';
    typing.innerHTML = '<span></span><span></span><span></span>';
    container.appendChild(typing);
    scrollChat();
}

function removeTyping() {
    const el = document.getElementById('typing-indicator');
    if (el) el.remove();
}

function scrollChat() {
    const container = document.getElementById('chatbot-messages');
    setTimeout(() => container.scrollTop = container.scrollHeight, 50);
}

// Auto-show greeting badge after 3 seconds
setTimeout(() => {
    if (!chatbotOpen) {
        document.getElementById('chatbot-badge').style.display = 'flex';
    }
}, 3000);
</script>

<script src="js/leaflet/leaflet.js"></script>
<script>
let registrationMap = null;
let registrationMarker = null;
const registrationMapCenter = <?= json_encode(
    [$checkoutDeliveryConfig['service_area']['center_latitude'], $checkoutDeliveryConfig['service_area']['center_longitude']],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?>;

function initializeRegistrationMap() {
    const mapElement = document.getElementById('registrationDeliveryMap');
    if (!mapElement || registrationMap) return;
    registrationMap = L.map(mapElement).setView(registrationMapCenter, 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(registrationMap);
    L.circle(registrationMapCenter, {
        radius: <?= json_encode((float)$checkoutDeliveryConfig['service_area']['radius_km'] * 1000) ?>,
        color: '#ff6b35',
        fillOpacity: 0.06,
    }).addTo(registrationMap);
    registrationMap.on('click', event => setRegistrationPin(event.latlng.lat, event.latlng.lng));
    window.setTimeout(() => registrationMap.invalidateSize(), 50);
}

function setRegistrationPin(latitude, longitude) {
    initializeRegistrationMap();
    if (!registrationMap) return;
    const point = [Number(latitude), Number(longitude)];
    document.querySelector('#registerForm [name="delivery_latitude"]').value = point[0].toFixed(7);
    document.querySelector('#registerForm [name="delivery_longitude"]').value = point[1].toFixed(7);
    if (!registrationMarker) {
        registrationMarker = L.marker(point, { draggable: true }).addTo(registrationMap);
        registrationMarker.on('dragend', () => {
            const location = registrationMarker.getLatLng();
            setRegistrationPin(location.lat, location.lng);
        });
    } else {
        registrationMarker.setLatLng(point);
    }
    registrationMap.setView(point, Math.max(registrationMap.getZoom(), 15));
    document.getElementById('registrationLocationStatus').textContent = 'Delivery pin selected. It will be checked against the service area.';
}

function useRegistrationCurrentLocation() {
    const status = document.getElementById('registrationLocationStatus');
    if (!navigator.geolocation) {
        status.textContent = 'Location is unavailable in this browser. Click the map to set your pin.';
        return;
    }
    status.textContent = 'Requesting your current location...';
    navigator.geolocation.getCurrentPosition(
        position => setRegistrationPin(position.coords.latitude, position.coords.longitude),
        () => { status.textContent = 'Unable to get your location. Click the map to set your pin.'; },
        { enableHighAccuracy: true, timeout: 12000 }
    );
}

new MutationObserver(() => {
    const form = document.getElementById('registerForm');
    if (form && form.style.display !== 'none') initializeRegistrationMap();
}).observe(document.getElementById('registerForm'), { attributes: true, attributeFilter: ['style'] });
</script>
<script src="js/main.js"></script>
</body>
</html>
