<?php
require_once __DIR__ . '/../db_conn.php';

// Create system_info table
$q1 = "CREATE TABLE IF NOT EXISTS `system_info` (
  `id` int(30) NOT NULL AUTO_INCREMENT,
  `meta_field` varchar(100) NOT NULL UNIQUE,
  `meta_value` text NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($conn->query($q1)) {
    echo "system_info table created successfully or already exists.\n";
} else {
    echo "Error creating system_info: " . $conn->error . "\n";
}

// Create sms_logs table
$q2 = "CREATE TABLE IF NOT EXISTS `sms_logs` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `from_number` VARCHAR(50) NOT NULL,
    `to_number` VARCHAR(20) NOT NULL,
    `message` TEXT NOT NULL,
    `status` ENUM('sent', 'failed', 'pending') DEFAULT 'pending',
    `message_id` VARCHAR(100) DEFAULT NULL,
    `error_message` TEXT DEFAULT NULL,
    `sent_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `to_number` (`to_number`),
    KEY `status` (`status`),
    KEY `sent_at` (`sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($conn->query($q2)) {
    echo "sms_logs table created successfully or already exists.\n";
} else {
    echo "Error creating sms_logs: " . $conn->error . "\n";
}
?>
