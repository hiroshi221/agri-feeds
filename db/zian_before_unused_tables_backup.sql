-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: localhost    Database: zian
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `admins`
--

DROP TABLE IF EXISTS `admins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admins` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `admins`
--

LOCK TABLES `admins` WRITE;
/*!40000 ALTER TABLE `admins` DISABLE KEYS */;
INSERT INTO `admins` VALUES (1,'gb@yahoo.com',NULL,'$2y$10$p.yDtZEtfdH.mCkpHAHM1ucOxDzlPKGKtZQps1JQK6TqVznWVna6y','2026-02-21 09:57:44'),(2,'jason2@yaho.com',NULL,'$2y$10$Q2aqBDHpGbGtjzbw9wis6uwPgdiWHXOj9TAwEiAXQae1bMY.owLiS','2026-02-21 10:20:51'),(3,'chris2@gmail.com',NULL,'$2y$10$oi/Tu.JfXu9LiQvR822OpuYCCTJbMf0zoesEGETnlFWQVumra/Ktu','2026-02-21 10:23:55'),(4,'admin',NULL,'$2y$10$NLnxKKgrHruiAXYiQO1ErugdSG3eXTW0/X7CETJDMZjHrNZqImwba','2026-02-27 10:05:48'),(5,'admin@zians.com',NULL,'$2y$10$soqRaBDwa/eoV7OImrwpt.kk/VgHDt/Qln9MzdPTw4uvGTSublJTa','2026-02-27 12:43:59'),(6,'admin@gmail.com',NULL,'$2y$10$LmzWienFv/18Q1xU9Dq7Fegz07orI6Cqzo4ExlKQ0ytGSxSwvmuWK','2026-03-07 08:18:14');
/*!40000 ALTER TABLE `admins` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `costing`
--

DROP TABLE IF EXISTS `costing`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `costing` (
  `costing_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) DEFAULT NULL,
  `material_cost` decimal(10,2) DEFAULT NULL,
  `labor_cost` decimal(10,2) DEFAULT NULL,
  `overhead_cost` decimal(10,2) DEFAULT NULL,
  PRIMARY KEY (`costing_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `costing_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `costing`
--

LOCK TABLES `costing` WRITE;
/*!40000 ALTER TABLE `costing` DISABLE KEYS */;
/*!40000 ALTER TABLE `costing` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `customer`
--

DROP TABLE IF EXISTS `customer`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer` (
  `customer_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `password` varchar(250) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `last_active` datetime DEFAULT NULL,
  PRIMARY KEY (`customer_id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer`
--

LOCK TABLES `customer` WRITE;
/*!40000 ALTER TABLE `customer` DISABLE KEYS */;
INSERT INTO `customer` VALUES (4,'Gian Louise Bueno','bueno.gian@yahoo.com','$2y$10$HguEJwsNDZnntnqHsjvIquhe4v4krsbAtQ94Zl3EaHcYR4NdrxqYW','09457093787','Lubogan, Toril, Davao City, Davao Del Sur, 800','2026-02-21 05:23:57','2026-09-05 09:46:14'),(11,'King Lester Bueno','KingBueno@gmail.com','$2y$10$/ZhOhNligBFbl2UfHgx4yOJuTgSDpsBZVq.ccpkSbISgfctMZIg8C','0908818444','Lubogan, Toril, Davao City, Davao Del Sur, 800','2026-09-04 07:32:32','2026-09-04 07:36:27');
/*!40000 ALTER TABLE `customer` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `customer_messages`
--

DROP TABLE IF EXISTS `customer_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `image` text DEFAULT NULL,
  `sender` varchar(32) DEFAULT 'customer',
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `customer_messages_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=104 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_messages`
--

LOCK TABLES `customer_messages` WRITE;
/*!40000 ALTER TABLE `customer_messages` DISABLE KEYS */;
INSERT INTO `customer_messages` VALUES (41,4,'Hi, I just placed an order for @Full Subli ΓÇö Variant: jersy | Qty: 1. Please confirm. Thank you!',NULL,'customer',0,'2026-02-28 02:18:50'),(42,4,'Hi, I just placed an order for @Full Subli | Qty: 1. Please confirm. Thank you!',NULL,'customer',0,'2026-02-28 02:19:38'),(43,4,'Hi, I just placed an order for @Full Subli ΓÇö Variant: subli | Qty: 1. Please confirm. Thank you!',NULL,'customer',0,'2026-02-28 02:23:15'),(83,4,'__BAL__:{\"name\":\"basket tshirt\",\"full\":250,\"down_paid\":100,\"remaining\":150,\"order_id\":63}',NULL,'admin',0,'2026-09-04 04:17:49'),(84,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for basket tshirt is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 04:17:55'),(85,4,'__BAL__:{\"name\":\"basket tshirt\",\"full\":250,\"down_paid\":100,\"remaining\":150,\"order_id\":64}',NULL,'admin',0,'2026-09-04 04:24:06'),(86,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for basket tshirt is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 04:24:12'),(87,4,'__BAL__:{\"name\":\"basket tshirt\",\"full\":250,\"down_paid\":200,\"remaining\":50,\"order_id\":65}',NULL,'admin',0,'2026-09-04 04:44:38'),(88,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for basket tshirt is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 04:44:47'),(89,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for T-shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 05:52:33'),(90,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for T-shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 06:51:39'),(91,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Polo Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 07:31:18'),(92,11,'__BAL__:{\"name\":\"Polo Shirt Sublimation\",\"full\":520,\"down_paid\":500,\"remaining\":20,\"order_id\":72}',NULL,'admin',0,'2026-09-04 07:33:25'),(93,11,'≡ƒÄë≡ƒÄè Congratulations! Your order for Polo Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 07:33:28'),(94,11,'≡ƒÄë≡ƒÄè Congratulations! Your order for Polo Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 07:34:35'),(95,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Polo Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 07:54:14'),(96,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Jersey Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 08:17:52'),(97,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Jersey Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 08:17:57'),(98,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Sashes is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 09:12:35'),(99,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Longsleeve Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 09:25:59'),(100,4,'Hi, I would like to inquire about the price customization of @Longsleeve Shirt Sublimation. Can you provide pricing details?','','customer',0,'2026-09-04 09:26:25'),(101,4,'__PAY__:{\"name\":\"Longsleeve Shirt Sublimation\",\"desc\":\"\",\"down\":500,\"full\":5000,\"link\":\"https://gcash.com/\"}','','admin',0,'2026-09-04 09:28:20'),(102,4,'__BAL__:{\"name\":\"Longsleeve Shirt Sublimation\",\"full\":5000,\"down_paid\":500,\"remaining\":4500,\"order_id\":93,\"balance_paid\":true}',NULL,'admin',0,'2026-09-04 09:29:28'),(103,4,'≡ƒÄë≡ƒÄè Congratulations! Your order for Longsleeve Shirt Sublimation is now COMPLETED!\n\nThank you so much for choosing Zian\'s PrintShop! We truly appreciate your trust in us. ≡ƒºí\n\nWe hope you love your order! If you need anything else, don\'t hesitate to reach out. We\'d love to work with you again! ≡ƒÖî\n\nΓÇö Zian\'s PrintShop Team Γ£¿',NULL,'admin',0,'2026-09-04 09:29:33');
/*!40000 ALTER TABLE `customer_messages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `customer_orders`
--

DROP TABLE IF EXISTS `customer_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `product_id` varchar(32) NOT NULL,
  `variant_id` int(11) DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `variant_name` varchar(100) DEFAULT '',
  `size` varchar(100) DEFAULT '',
  `quantity` int(11) NOT NULL,
  `price` decimal(10,2) NOT NULL,
  `payment_mode` varchar(20) DEFAULT '',
  `gcash_reference` varchar(100) DEFAULT '',
  `down_payment_amount` decimal(10,2) DEFAULT 0.00,
  `down_payment_proof` varchar(255) DEFAULT '',
  `scheduled_release` date DEFAULT NULL,
  `order_notes` text DEFAULT NULL,
  `image` longtext DEFAULT NULL,
  `status` varchar(32) DEFAULT 'In Cart',
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  `batch_id` varchar(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  KEY `idx_batch_id` (`batch_id`),
  CONSTRAINT `customer_orders_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=94 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_orders`
--

LOCK TABLES `customer_orders` WRITE;
/*!40000 ALTER TABLE `customer_orders` DISABLE KEYS */;
INSERT INTO `customer_orders` VALUES (60,4,'28',NULL,'basket tshirt','basket tshirt','',1,22.00,'GCash','',0.00,'',NULL,'','','In Cart','2026-09-04 04:08:17','2026-09-04 04:08:17','fc52f43adaf6d0d7'),(61,4,'28',12,'basket tshirt','white','s',1,22.00,'GCash','',0.00,'',NULL,'','','In Cart','2026-09-04 04:08:17','2026-09-04 04:08:17','fc52f43adaf6d0d7'),(62,4,'28',14,'basket tshirt','violet','l',1,22.00,'GCash','',0.00,'',NULL,'','','In Cart','2026-09-04 04:08:18','2026-09-04 04:08:18','fc52f43adaf6d0d7'),(63,4,'28',NULL,'basket tshirt','basket tshirt','',1,250.00,'GCash','',100.00,'','2026-09-04','','','Completed','2026-09-04 04:17:33','2026-09-04 04:17:54','570bd4c1e77a684b'),(64,4,'28',NULL,'basket tshirt','basket tshirt','',1,250.00,'GCash','',100.00,'','2026-09-04','','','Completed','2026-09-04 04:23:43','2026-09-04 04:24:12','831eb31140f16c8f'),(65,4,'28',NULL,'basket tshirt','basket tshirt','',1,250.00,'GCash','',250.00,'','2026-09-04','','','Completed','2026-09-04 04:44:07','2026-09-04 04:44:47','37361789a9f098ad'),(66,4,'30',24,'T-shirt Sublimation','Blue','Small',1,250.00,'GCash','',750.00,'','2026-09-04','','','Completed','2026-09-04 05:51:58','2026-09-04 05:52:33','9b0bba172b3f09c5'),(67,4,'30',21,'T-shirt Sublimation','Violet','Small',1,250.00,'GCash','',750.00,'','2026-09-04','','','Completed','2026-09-04 05:51:59','2026-09-04 05:52:33','9b0bba172b3f09c5'),(68,4,'30',26,'T-shirt Sublimation','Black/yellow','Small',1,250.00,'GCash','',750.00,'','2026-09-04','','','Completed','2026-09-04 05:51:59','2026-09-04 05:52:33','9b0bba172b3f09c5'),(69,4,'30',29,'T-shirt Sublimation','Blue / Black - Upper Jersey Only','Medium',1,200.00,'GCash','',200.00,'','2026-09-04','','','Completed','2026-09-04 06:51:08','2026-09-04 06:51:39','e0539d03b03508e3'),(70,4,'30',30,'T-shirt Sublimation','Blue / Black - Upper Jersey Only','XL',1,350.00,'GCash','',350.00,'','2026-09-04','','','Completed','2026-09-04 06:51:08','2026-09-04 06:51:39','e0539d03b03508e3'),(71,4,'34',71,'Polo Shirt Sublimation','Red - Upper Jersey Only','Large',1,520.00,'GCash','',520.00,'','2026-09-04','','','Completed','2026-09-04 07:30:47','2026-09-04 07:31:18','e4294cc180a386ea'),(72,11,'34',71,'Polo Shirt Sublimation','Red - Upper Jersey Only','Large',1,520.00,'GCash','',520.00,'','2026-09-04','','','Completed','2026-09-04 07:32:59','2026-09-04 07:33:28','737f0f8d2c66ba8f'),(73,11,'34',53,'Polo Shirt Sublimation','Blue - Upper Jersey Only','Small',1,480.00,'GCash','',975.00,'','2026-09-04','','','Completed','2026-09-04 07:34:13','2026-09-04 07:34:35','8dd92447be85f4c4'),(74,11,'34',54,'Polo Shirt Sublimation','Blue - Upper Jersey Only','Medium',1,495.00,'GCash','',975.00,'','2026-09-04','','','Completed','2026-09-04 07:34:13','2026-09-04 07:34:35','8dd92447be85f4c4'),(75,4,'34',48,'Polo Shirt Sublimation','Gray - Upper Jersey Only','Small',1,450.00,'GCash','',1430.00,'','2026-09-04','','','Completed','2026-09-04 07:53:16','2026-09-04 07:54:14','159159ab3f112d83'),(76,4,'34',49,'Polo Shirt Sublimation','Gray - Upper Jersey Only','Medium',1,480.00,'GCash','',1430.00,'','2026-09-04','','','Completed','2026-09-04 07:53:16','2026-09-04 07:54:14','159159ab3f112d83'),(77,4,'34',50,'Polo Shirt Sublimation','Gray - Upper Jersey Only','XL',1,500.00,'GCash','',1430.00,'','2026-09-04','','','Completed','2026-09-04 07:53:16','2026-09-04 07:54:14','159159ab3f112d83'),(78,4,'34',48,'Polo Shirt Sublimation','Gray - Upper Jersey Only','Small',19,450.00,'GCash','',20000.00,'',NULL,'','','Cancelled','2026-09-04 07:56:22','2026-09-04 07:56:49','96a18204c94c6b39'),(79,4,'34',49,'Polo Shirt Sublimation','Gray - Upper Jersey Only','Medium',19,480.00,'GCash','',20000.00,'',NULL,'','','Cancelled','2026-09-04 07:56:22','2026-09-04 07:56:49','96a18204c94c6b39'),(80,4,'34',50,'Polo Shirt Sublimation','Gray - Upper Jersey Only','XL',19,500.00,'GCash','',20000.00,'',NULL,'','','Cancelled','2026-09-04 07:56:22','2026-09-04 07:56:49','96a18204c94c6b39'),(81,4,'34',71,'Polo Shirt Sublimation','Red - Upper Jersey Only','Large',1,520.00,'GCash','',520.00,'',NULL,'','','Cancelled','2026-09-04 08:02:44','2026-09-04 08:03:14','a01cbd782a199c82'),(82,4,'34',71,'Polo Shirt Sublimation','Red - Upper Jersey Only','Large',9,520.00,'GCash','',4680.00,'',NULL,'','','Cancelled','2026-09-04 08:03:56','2026-09-04 08:04:06','48b19d3894b92b22'),(83,4,'33',74,'Jersey Sublimation','Light Brown - Upper Jersey Only','Large',1,380.00,'GCash','',380.00,'','2026-09-04','','','Completed','2026-09-04 08:15:08','2026-09-04 08:17:56','e95947f5a28ced4b'),(84,4,'33',72,'Jersey Sublimation','Light Brown - Upper + Lower Jersey','Small',1,600.00,'GCash','',1860.00,'','2026-09-04','','','Completed','2026-09-04 08:17:02','2026-09-04 08:17:52','e2e147ab8e4165b7'),(85,4,'33',73,'Jersey Sublimation','Light Brown - Upper + Lower Jersey','Medium',1,620.00,'GCash','',1860.00,'','2026-09-04','','','Completed','2026-09-04 08:17:02','2026-09-04 08:17:52','e2e147ab8e4165b7'),(86,4,'33',74,'Jersey Sublimation','Light Brown - Upper + Lower Jersey','Large',1,640.00,'GCash','',1860.00,'','2026-09-04','','','Completed','2026-09-04 08:17:02','2026-09-04 08:17:52','e2e147ab8e4165b7'),(87,4,'33',88,'Jersey Sublimation','Blue - Upper + Lower Jersey','Small',1,600.00,'GCash','',600.00,'',NULL,'','','Cancelled','2026-09-04 08:39:32','2026-09-04 08:39:49','acc8998061ef584b'),(88,4,'37',143,'Sashes','Any kind - Upper Jersey Only','',1,100.00,'GCash','',100.00,'','2026-09-04','','','Completed','2026-09-04 09:12:18','2026-09-04 09:12:35','2469d32e58a7c8b3'),(89,4,'38',154,'Longsleeve Shirt Sublimation','Design 1 - Upper Jersey Only','Small',1,470.00,'GCash','',880.00,'','2026-09-04','','','Completed','2026-09-04 09:25:17','2026-09-04 09:25:59','667026bd5e38833f'),(90,4,'38',155,'Longsleeve Shirt Sublimation','Design 1 - Upper Jersey Only','Medium',1,470.00,'GCash','',880.00,'','2026-09-04','','','Completed','2026-09-04 09:25:17','2026-09-04 09:25:59','667026bd5e38833f'),(91,4,'38',156,'Longsleeve Shirt Sublimation','Design 1 - Upper Jersey Only','Large',1,470.00,'GCash','',880.00,'','2026-09-04','','','Completed','2026-09-04 09:25:18','2026-09-04 09:25:59','667026bd5e38833f'),(92,4,'38',157,'Longsleeve Shirt Sublimation','Design 1 - Upper Jersey Only','XL',1,470.00,'GCash','',880.00,'','2026-09-04','','','Completed','2026-09-04 09:25:18','2026-09-04 09:25:59','667026bd5e38833f'),(93,4,'0',NULL,'Longsleeve Shirt Sublimation','','',1,5000.00,'GCash','',5000.00,'','2026-09-04','I want this design','uploads/orders/ref_4_1788539343_3396_0.jpg','Completed','2026-09-04 09:29:03','2026-09-04 09:29:41','8bd0f337394ac588');
/*!40000 ALTER TABLE `customer_orders` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `customers`
--

DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customers`
--

LOCK TABLES `customers` WRITE;
/*!40000 ALTER TABLE `customers` DISABLE KEYS */;
/*!40000 ALTER TABLE `customers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `job_stage_log`
--

DROP TABLE IF EXISTS `job_stage_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `job_stage_log` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `job_id` int(11) DEFAULT NULL,
  `stage_id` int(11) DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `timestamp` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `job_id` (`job_id`),
  KEY `stage_id` (`stage_id`),
  CONSTRAINT `job_stage_log_ibfk_1` FOREIGN KEY (`job_id`) REFERENCES `production_job` (`job_id`),
  CONSTRAINT `job_stage_log_ibfk_2` FOREIGN KEY (`stage_id`) REFERENCES `production_stage` (`stage_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `job_stage_log`
--

LOCK TABLES `job_stage_log` WRITE;
/*!40000 ALTER TABLE `job_stage_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `job_stage_log` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `loyalty_account`
--

DROP TABLE IF EXISTS `loyalty_account`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `loyalty_account` (
  `loyalty_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `points_balance` int(11) DEFAULT 0,
  `tier_level` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`loyalty_id`),
  UNIQUE KEY `customer_id` (`customer_id`),
  CONSTRAINT `loyalty_account_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `loyalty_account`
--

LOCK TABLES `loyalty_account` WRITE;
/*!40000 ALTER TABLE `loyalty_account` DISABLE KEYS */;
/*!40000 ALTER TABLE `loyalty_account` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `loyalty_transaction`
--

DROP TABLE IF EXISTS `loyalty_transaction`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `loyalty_transaction` (
  `transaction_id` int(11) NOT NULL AUTO_INCREMENT,
  `loyalty_id` int(11) DEFAULT NULL,
  `order_id` int(11) DEFAULT NULL,
  `points` int(11) DEFAULT NULL,
  `transaction_type` enum('Earn','Redeem') DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`transaction_id`),
  KEY `loyalty_id` (`loyalty_id`),
  KEY `order_id` (`order_id`),
  CONSTRAINT `loyalty_transaction_ibfk_1` FOREIGN KEY (`loyalty_id`) REFERENCES `loyalty_account` (`loyalty_id`),
  CONSTRAINT `loyalty_transaction_ibfk_2` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `loyalty_transaction`
--

LOCK TABLES `loyalty_transaction` WRITE;
/*!40000 ALTER TABLE `loyalty_transaction` DISABLE KEYS */;
/*!40000 ALTER TABLE `loyalty_transaction` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `machine`
--

DROP TABLE IF EXISTS `machine`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `machine` (
  `machine_id` int(11) NOT NULL AUTO_INCREMENT,
  `machine_name` varchar(100) DEFAULT NULL,
  `machine_type` varchar(100) DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`machine_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `machine`
--

LOCK TABLES `machine` WRITE;
/*!40000 ALTER TABLE `machine` DISABLE KEYS */;
/*!40000 ALTER TABLE `machine` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `message_payments`
--

DROP TABLE IF EXISTS `message_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `message_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `message_id` int(11) DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `down_payment` decimal(10,2) DEFAULT 0.00,
  `full_price` decimal(10,2) DEFAULT 0.00,
  `gcash_link` varchar(500) DEFAULT '',
  `payment_type` enum('down','full') DEFAULT NULL,
  `payment_status` enum('pending','paid') DEFAULT 'pending',
  `paid_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `mp_cust` (`customer_id`),
  KEY `mp_msg` (`message_id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `message_payments`
--

LOCK TABLES `message_payments` WRITE;
/*!40000 ALTER TABLE `message_payments` DISABLE KEYS */;
INSERT INTO `message_payments` VALUES (1,6,50,'ss','ss',500.00,5000.00,'22','down','paid','2026-03-07 22:03:09','2026-03-07 22:03:09'),(2,6,49,'2222','2222',200.00,0.00,'22','full','paid','2026-03-07 22:03:20','2026-03-07 22:03:20'),(3,6,55,'bb','bb',333.00,3333.00,'',NULL,'pending',NULL,'2026-03-07 22:03:50'),(4,6,56,'33','33',3333.00,333.00,'33333','down','paid','2026-03-07 22:04:17','2026-03-07 22:04:11'),(5,6,58,'3333','333',3333.00,33333.00,'333','down','paid','2026-03-07 22:07:06','2026-03-07 22:06:56'),(6,9,69,'basket shirt costumized','awdhadajkhd',500.00,5000.00,'',NULL,'pending',NULL,'2026-03-10 16:38:51'),(7,9,70,'basket shirt costumized','adawdad',500.00,5000.00,'sSas','down','paid','2026-03-10 16:39:41','2026-03-10 16:39:23'),(8,7,75,'11232','23232',200.00,5000.00,'',NULL,'pending',NULL,'2026-03-13 22:28:04'),(9,7,76,'12312','3123123',3122.00,99999999.99,'22','down','paid','2026-03-13 22:28:24','2026-03-13 22:28:15'),(10,6,81,'basket tshirt x1','green color',70.00,0.00,'',NULL,'pending',NULL,'2026-07-09 19:20:34'),(11,4,101,'Longsleeve Shirt Sublimation','',500.00,5000.00,'https://gcash.com/','down','paid','2026-09-04 09:28:31','2026-09-04 09:28:20');
/*!40000 ALTER TABLE `message_payments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `notification`
--

DROP TABLE IF EXISTS `notification`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notification` (
  `notification_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `reference_type` varchar(50) DEFAULT NULL,
  `reference_id` int(11) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`notification_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `notification_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notification`
--

LOCK TABLES `notification` WRITE;
/*!40000 ALTER TABLE `notification` DISABLE KEYS */;
/*!40000 ALTER TABLE `notification` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_type` enum('admin','customer') NOT NULL,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `type` varchar(50) NOT NULL,
  `title` varchar(200) NOT NULL,
  `message` varchar(500) NOT NULL DEFAULT '',
  `link` varchar(200) DEFAULT '',
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_type`,`user_id`,`is_read`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=255 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notifications`
--

LOCK TABLES `notifications` WRITE;
/*!40000 ALTER TABLE `notifications` DISABLE KEYS */;
INSERT INTO `notifications` VALUES (1,'admin',0,'message','New Message','customer: rrr','messages.php',1,'2026-02-27 15:43:49'),(2,'customer',6,'message','Admin Reply','Admin: xxx','customer_messages.php',1,'2026-02-27 15:52:33'),(3,'admin',0,'order','New Order','customer ordered Handy Fan','orders.php',1,'2026-02-27 15:58:10'),(4,'admin',0,'order','New Order','customer ordered Handy Fan','orders.php',1,'2026-02-27 15:58:25'),(5,'customer',6,'status','Order Processing','Your order for Handy Fan is now Processing','customer_orders.php',1,'2026-02-27 16:02:11'),(6,'customer',6,'status','Order In Cart','Your order for Handy Fan is now In Cart','customer_orders.php',1,'2026-02-27 16:02:17'),(7,'customer',6,'status','Order Completed','Your order for Handy Fan is now Completed','customer_orders.php',1,'2026-02-27 16:02:20'),(8,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:04:06'),(9,'customer',6,'status','Order Completed','Your order for Electric Fan - Stand Type is now Completed','customer_orders.php',1,'2026-02-27 16:04:28'),(10,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:04:36'),(11,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:11:13'),(12,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:11:26'),(13,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:17:21'),(14,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 16:17:21'),(15,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:19:34'),(16,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 16:19:34'),(17,'customer',6,'status','Order Processing','Your order for Electric Fan - Stand Type is now Processing','customer_orders.php',1,'2026-02-27 16:22:00'),(18,'customer',6,'status','Order Completed','Your order for Electric Fan - Stand Type is now Completed','customer_orders.php',1,'2026-02-27 16:22:05'),(19,'customer',6,'status','Order Cancelled','Your order for Electric Fan - Stand Type is now Cancelled','customer_orders.php',1,'2026-02-27 16:22:10'),(20,'customer',6,'message','Admin Reply','Admin: ≡ƒô╖ Sent a photo','customer_messages.php',1,'2026-02-27 16:24:31'),(21,'admin',0,'message','New Message','customer: \\xF0\\x9F\\x93\\xB7 Sent a photo','messages.php',1,'2026-02-27 16:24:45'),(22,'admin',0,'message','New Message','customer: @C-Tarp25','messages.php',1,'2026-02-27 16:25:39'),(23,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 16:30:09'),(24,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 16:30:09'),(25,'customer',6,'message','Admin Reply','Admin: @C-Tarp25','customer_messages.php',1,'2026-02-27 16:32:22'),(26,'customer',6,'message','Admin Reply','Admin: @Electric Fan - Stand Type','customer_messages.php',1,'2026-02-27 16:32:28'),(27,'customer',6,'message','Admin Reply','Admin: @Electric Fan - Stand Type','customer_messages.php',1,'2026-02-27 16:36:33'),(28,'customer',6,'message','Admin Reply','Admin: @Electric Fan - Stand Type','customer_messages.php',1,'2026-02-27 16:36:39'),(29,'admin',0,'message','New Message','customer: Shared album photo: 22323','messages.php',1,'2026-02-27 16:41:30'),(30,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:41:35'),(31,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:43:40'),(32,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:47:30'),(33,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:47:49'),(34,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:49:41'),(35,'customer',6,'message','Admin Reply','Admin: @Electric Fan - Stand Type','customer_messages.php',1,'2026-02-27 16:50:37'),(36,'admin',0,'message','New Message','customer: Shared album photo: rrrr','messages.php',1,'2026-02-27 16:50:42'),(37,'admin',0,'message','New Message','customer: Shared album photo: 22323','messages.php',1,'2026-02-27 16:55:38'),(38,'admin',0,'message','New Message','customer: hi','messages.php',1,'2026-02-27 16:57:49'),(39,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type (rrrr)','orders.php',1,'2026-02-27 17:08:59'),(40,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type ΓÇö ...','messages.php',1,'2026-02-27 17:08:59'),(41,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 17:27:26'),(42,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 17:27:26'),(43,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 17:30:45'),(44,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 17:30:45'),(45,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type','orders.php',1,'2026-02-27 17:30:45'),(46,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type | ...','messages.php',1,'2026-02-27 17:30:45'),(47,'admin',0,'order','New Order','customer ordered Electric Fan - Stand Type (22323)','orders.php',1,'2026-02-27 17:31:27'),(48,'admin',0,'message','New Message','customer: Hi, I just placed an order for @Electric Fan - Stand Type ΓÇö ...','messages.php',1,'2026-02-27 17:31:27'),(49,'admin',0,'message','New Message','customer: hi','messages.php',1,'2026-02-27 17:42:31'),(50,'admin',0,'order','New Order','customer1 ordered Full Subli (jersy)','orders.php',1,'2026-02-27 18:18:50'),(51,'admin',0,'message','New Message','customer1: Hi, I just placed an order for @Full Subli ΓÇö Variant: jersy ...','messages.php',1,'2026-02-27 18:18:50'),(52,'admin',0,'order','New Order','customer1 ordered Full Subli','orders.php',1,'2026-02-27 18:19:38'),(53,'admin',0,'message','New Message','customer1: Hi, I just placed an order for @Full Subli | Qty: 1. Please ...','messages.php',1,'2026-02-27 18:19:38'),(54,'customer',4,'status','Order Processing','Your order for Full Subli (jersy) is now Processing','customer_orders.php',1,'2026-02-27 18:19:58'),(55,'admin',0,'order','New Order','customer1 ordered Full Subli (subli)','orders.php',1,'2026-02-27 18:23:15'),(56,'admin',0,'message','New Message','customer1: Hi, I just placed an order for @Full Subli ΓÇö Variant: subli ...','messages.php',1,'2026-02-27 18:23:15'),(57,'admin',0,'order','New Order','customer ordered vvv','orders.php',1,'2026-03-07 09:10:31'),(58,'admin',0,'message','New Message','customer: Hi, I just placed an order for @vvv | Qty: 1. Please confirm...','messages.php',1,'2026-03-07 09:10:32'),(59,'customer',6,'status','Order Processing','Your order for vvv is now Processing','customer_orders.php',1,'2026-03-07 09:30:02'),(60,'customer',6,'status','Order Production','Your order for vvv is now Production','customer_orders.php',1,'2026-03-07 09:30:09'),(61,'admin',0,'order','New Order','customer ordered 22','orders.php',1,'2026-03-07 09:32:46'),(62,'admin',0,'message','New Message','customer: Hi, I just placed an order for @22 | Qty: 1. Please confirm....','messages.php',1,'2026-03-07 09:32:46'),(63,'admin',0,'order','New Order','customer ordered 22 (22) ├ù1','orders.php',1,'2026-03-07 12:13:05'),(64,'admin',0,'message','New Message','customer: Hi, I placed an order for @22:\n\\xe2\\x80\\xa2 22, Size: 22 x1 ...','messages.php',1,'2026-03-07 12:13:05'),(65,'admin',0,'order','New Order','customer ordered 22 (22) ├ù2','orders.php',1,'2026-03-07 12:13:25'),(66,'admin',0,'order','New Order','customer ordered 22 (vailote) ├ù2','orders.php',1,'2026-03-07 12:13:25'),(67,'admin',0,'message','New Message','customer: Hi, I placed an order for @22:\n\\xe2\\x80\\xa2 22, Size: 22 x2 ...','messages.php',1,'2026-03-07 12:13:25'),(68,'customer',6,'status','Order Ready for Pickup','Your order for 22 (22) is now Ready for Pickup','customer_orders.php',1,'2026-03-07 12:19:51'),(69,'customer',6,'status','Order Completed','Your order for 22 (22) is now Completed','customer_orders.php',1,'2026-03-07 12:21:53'),(70,'customer',6,'status','Order Completed','Your order for 22 (22) is now Completed','customer_orders.php',1,'2026-03-07 12:22:00'),(71,'customer',6,'message','Admin Reply','Admin: __PAY__:{\"name\":\"product\",\"desc\":\"qweqwe\",\"down\":2200,\"full\"...','customer_messages.php',1,'2026-03-07 13:07:31'),(72,'customer',6,'message','Admin Reply','Admin: __PAY__:{\"name\":\"2222\",\"desc\":\"2222\",\"down\":200,\"full\":0,\"li...','customer_messages.php',1,'2026-03-07 13:08:26'),(73,'customer',6,'message','Admin Reply','Admin: __PAY__:{\"name\":\"ss\",\"desc\":\"ss\",\"down\":500,\"full\":5000,\"lin...','customer_messages.php',1,'2026-03-07 13:12:50'),(74,'admin',0,'payment','Payment Received','customer paid Down Payment via GCash','messages.php?customer_id=6',1,'2026-03-07 13:49:03'),(75,'admin',0,'payment','Payment Received','customer paid Down Payment via GCash','messages.php?customer_id=6',1,'2026-03-07 13:49:27'),(76,'admin',0,'payment','Payment Received','customer paid Down Payment via GCash','messages.php?customer_id=6',1,'2026-03-07 13:49:56'),(77,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Down Payment Γé▒0.00 via GCash for Custom Order','messages.php?customer_id=6',1,'2026-03-07 13:55:02'),(78,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for Custom Order (GCash Down Payment)','orders.php',1,'2026-03-07 13:55:02'),(79,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Down Payment Γé▒0.00 via GCash for Custom Order','messages.php?customer_id=6',1,'2026-03-07 13:55:15'),(80,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for Custom Order (GCash Down Payment)','orders.php',1,'2026-03-07 13:55:15'),(81,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Down Payment Γé▒500.00 via GCash for ss','messages.php?customer_id=6',1,'2026-03-07 14:03:09'),(82,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for ss (GCash Down Payment)','orders.php',1,'2026-03-07 14:03:09'),(83,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Full Payment Γé▒0.00 via GCash for 2222','messages.php?customer_id=6',1,'2026-03-07 14:03:20'),(84,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for 2222 (GCash Full Payment)','orders.php',1,'2026-03-07 14:03:20'),(85,'customer',6,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',1,'2026-03-07 14:03:50'),(86,'customer',6,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',1,'2026-03-07 14:04:11'),(87,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Down Payment Γé▒3,333.00 via GCash for 33','messages.php?customer_id=6',1,'2026-03-07 14:04:17'),(88,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for 33 (GCash Down Payment)','orders.php',1,'2026-03-07 14:04:17'),(89,'customer',6,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',1,'2026-03-07 14:06:56'),(90,'admin',0,'payment','≡ƒÆ░ Payment Received','customer paid Down Payment Γé▒3,333.00 via GCash for 3333','messages.php?customer_id=6',1,'2026-03-07 14:07:07'),(91,'admin',0,'order','≡ƒôª New Order','customer ΓÇö auto-order created for 3333 (GCash Down Payment)','orders.php',1,'2026-03-07 14:07:07'),(92,'customer',6,'status','Order Ready for Pickup','Your order for 3333 is now Ready for Pickup','customer_orders.php',1,'2026-03-07 14:20:29'),(93,'customer',6,'payment','≡ƒÆ│ Remaining Balance','Your order for 3333 is ready for pickup! Remaining balance: Γé▒30,000.00. Pay via GCash or at the store.','customer_messages.php',1,'2026-03-07 14:20:29'),(94,'admin',0,'payment','≡ƒÆ░ Balance Paid','customer paid remaining balance Γé▒30,000.00 via GCash for 3333. Fully paid!','messages.php?customer_id=6',1,'2026-03-07 14:28:05'),(95,'customer',6,'status','Order Completed','Your order for 3333 is now Completed','customer_orders.php',0,'2026-03-07 14:35:23'),(96,'customer',6,'status','≡ƒÄë Order Completed!','Your order for 3333 is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-03-07 14:35:23'),(97,'admin',0,'order','New Order','customer ordered 22 (22) ├ù1','orders.php',1,'2026-03-07 15:14:00'),(98,'admin',0,'message','New Message','customer: Hi, I placed an order for @22:\n\\xe2\\x80\\xa2 22, Size: 22 x1 ...','messages.php',1,'2026-03-07 15:14:00'),(99,'customer',6,'status','Order Ready for Pickup','Your order for 22 (22) is now Ready for Pickup','customer_orders.php',0,'2026-03-07 15:14:17'),(100,'admin',0,'message','New Message','customer: Hi, I would like to inquire about the price of @bb. Can you ...','messages.php',1,'2026-03-07 15:17:02'),(101,'admin',0,'message','New Message','customer: Hi, I would like to inquire about the price customization of...','messages.php',1,'2026-03-07 15:18:38'),(102,'admin',0,'order','New Order','customer ordered 22 (22) ├ù1','orders.php',1,'2026-03-08 12:14:14'),(103,'admin',0,'order','New Order','customer ordered 22 (vailote) ├ù1','orders.php',1,'2026-03-08 12:14:14'),(104,'admin',0,'message','New Message','customer: Hi, I placed an order for @22:\n\\xe2\\x80\\xa2 22, Size: 22 x1 ...','messages.php',1,'2026-03-08 12:14:14'),(105,'admin',0,'order','New Order','customer ordered basket tshirt (basket tshirt) ├ù1','orders.php',1,'2026-03-09 12:31:48'),(106,'admin',0,'message','New Message','customer: Hi, I placed an order for @basket tshirt:\n\\xe2\\x80\\xa2 baske...','messages.php',1,'2026-03-09 12:31:48'),(107,'customer',6,'status','Order Production','Your order for basket tshirt (basket tshirt) is now Production','customer_orders.php',0,'2026-03-09 12:32:03'),(108,'customer',6,'status','Order Ready for Pickup','Your order for basket tshirt (basket tshirt) is now Ready for Pickup','customer_orders.php',0,'2026-03-09 12:32:19'),(109,'admin',0,'message','New Message','Bert Wance: Hi, I would like to inquire about the price customization of...','messages.php',1,'2026-03-10 08:37:48'),(110,'customer',9,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',0,'2026-03-10 08:38:51'),(111,'customer',9,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',0,'2026-03-10 08:39:23'),(112,'admin',0,'payment','≡ƒÆ░ Payment Received','Bert Wance paid Down Payment Γé▒500.00 via GCash for basket shirt costumized','messages.php?customer_id=9',1,'2026-03-10 08:39:51'),(113,'admin',0,'order','≡ƒôª New Order','Bert Wance ΓÇö custom order for basket shirt costumized (GCash Down Payment)','orders.php',1,'2026-03-10 08:39:51'),(114,'customer',9,'status','Order Ready for Pickup','Your order for basket shirt costumized is now Ready for Pickup','customer_orders.php',0,'2026-03-10 08:40:21'),(115,'customer',9,'payment','≡ƒÆ│ Remaining Balance','Your order for basket shirt costumized is ready for pickup! Remaining balance: Γé▒4,500.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-03-10 08:40:21'),(116,'admin',0,'payment','≡ƒÆ░ Balance Paid','Bert Wance paid remaining balance Γé▒4,500.00 via GCash for basket shirt costumized. Fully paid!','messages.php?customer_id=9',1,'2026-03-10 08:41:43'),(117,'customer',9,'status','Order Completed','Your order for basket shirt costumized is now Completed','customer_orders.php',0,'2026-03-10 08:43:21'),(118,'customer',9,'status','≡ƒÄë Order Completed!','Your order for basket shirt costumized is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-03-10 08:43:21'),(119,'admin',0,'message','New Message','Customer: Hi, I would like to inquire about the price customization of...','messages.php',1,'2026-03-13 14:27:30'),(120,'customer',7,'message','Admin Reply','Admin: ≡ƒô╖ Sent a photo','customer_messages.php',1,'2026-03-13 14:27:48'),(121,'customer',7,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',1,'2026-03-13 14:28:04'),(122,'customer',7,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',1,'2026-03-13 14:28:15'),(123,'admin',0,'payment','≡ƒÆ░ Payment Received','Customer paid Down Payment Γé▒3,122.00 via GCash for 12312','messages.php?customer_id=7',1,'2026-03-13 14:28:25'),(124,'admin',0,'order','≡ƒôª New Order','Customer ΓÇö custom order for 12312 (GCash Down Payment)','orders.php',1,'2026-03-13 14:28:25'),(125,'customer',7,'status','Order Completed','Your order for 12312 is now Completed','customer_orders.php',1,'2026-03-13 14:29:22'),(126,'customer',7,'status','≡ƒÄë Order Completed!','Your order for 12312 is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',1,'2026-03-13 14:29:22'),(127,'admin',0,'order','New Order','Customer ordered basket tshirt (basket tshirt) ├ù1','orders.php',1,'2026-03-13 14:32:23'),(128,'admin',0,'message','New Message','Customer: Hi, I placed an order for @basket tshirt:\n\\xe2\\x80\\xa2 baske...','messages.php',1,'2026-03-13 14:32:23'),(129,'customer',7,'status','Order Production','Your order for basket tshirt (basket tshirt) is now Production','customer_orders.php',1,'2026-03-13 14:32:42'),(130,'customer',7,'status','Order Ready for Pickup','Your order for basket tshirt (basket tshirt) is now Ready for Pickup','customer_orders.php',1,'2026-03-13 14:36:12'),(131,'admin',0,'order','New Order','Customer ordered basket tshirt (violet) ├ù1','orders.php',1,'2026-03-13 14:37:58'),(132,'admin',0,'message','New Message','Customer: Hi, I placed an order for @basket tshirt:\n\\xe2\\x80\\xa2 viole...','messages.php',1,'2026-03-13 14:37:58'),(133,'admin',0,'order','New Order','customer ordered basket tshirt (violet) ├ù1','orders.php',1,'2026-03-14 02:29:15'),(134,'customer',6,'status','Order Processing','Your order for basket tshirt (violet) is now Processing','customer_orders.php',0,'2026-03-14 02:29:33'),(135,'admin',0,'message','New Message','customer: Hi, I would like to inquire about the price customization of...','messages.php',1,'2026-03-14 02:30:32'),(136,'customer',6,'status','Order Production','Your order for basket tshirt (violet) is now Production','customer_orders.php',0,'2026-03-14 02:32:06'),(137,'admin',0,'order','New Order','Customer ordered basket tshirt (basket tshirt) ├ù1','orders.php',1,'2026-07-07 15:42:10'),(138,'admin',0,'order','New Order','Customer ordered basket tshirt (white) ├ù1','orders.php',1,'2026-07-07 15:42:10'),(139,'admin',0,'order','New Order','Customer ordered basket tshirt (violet) ├ù1','orders.php',1,'2026-07-07 15:42:10'),(140,'admin',0,'order','New Order','Customer ordered basket tshirt (violet) ├ù1','orders.php',0,'2026-07-09 11:17:24'),(141,'admin',0,'order','New Order','Customer ordered basket tshirt (basket tshirt) ├ù1','orders.php',0,'2026-07-09 11:17:24'),(142,'admin',0,'order','New Order','Customer ordered basket tshirt (white) ├ù1','orders.php',0,'2026-07-09 11:17:24'),(143,'customer',6,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',0,'2026-07-09 11:20:34'),(144,'customer',7,'status','Order Processing','Your order for basket tshirt (violet) is now Processing','customer_orders.php',0,'2026-07-09 11:22:25'),(145,'customer',7,'status','Order Production','Your order for basket tshirt (violet) is now Production','customer_orders.php',0,'2026-07-09 11:24:01'),(146,'customer',7,'status','Order Ready for Pickup','Your order for basket tshirt (violet) is now Ready for Pickup','customer_orders.php',0,'2026-07-09 11:25:38'),(147,'customer',7,'status','Order Completed','Your order for basket tshirt (violet) is now Completed','customer_orders.php',0,'2026-07-09 11:25:55'),(148,'customer',7,'status','≡ƒÄë Order Completed!','Your order for basket tshirt is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-07-09 11:25:55'),(149,'admin',0,'order','New Order','yansoi ordered basket tshirt (basket tshirt) ├ù1','orders.php',0,'2026-09-04 11:08:17'),(150,'admin',0,'order','New Order','yansoi ordered basket tshirt (white) ├ù1','orders.php',0,'2026-09-04 11:08:17'),(151,'admin',0,'order','New Order','yansoi ordered basket tshirt (violet) ├ù1','orders.php',0,'2026-09-04 11:08:18'),(152,'admin',0,'order','New Order','yansoi ordered basket tshirt (basket tshirt) ├ù1','orders.php',0,'2026-09-04 11:17:34'),(153,'customer',4,'status','Order Ready for Pickup','Your order for basket tshirt (basket tshirt) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 11:17:49'),(154,'customer',4,'payment','≡ƒÆ│ Remaining Balance','Your order for basket tshirt is ready for pickup! Remaining balance: Γé▒150.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-09-04 11:17:49'),(155,'customer',4,'status','Order Completed','Your order for basket tshirt (basket tshirt) is now Completed','customer_orders.php',0,'2026-09-04 11:17:55'),(156,'customer',4,'status','≡ƒÄë Order Completed!','Your order for basket tshirt is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 11:17:55'),(157,'admin',0,'order','New Order','yansoi ordered basket tshirt (basket tshirt) ├ù1','orders.php',0,'2026-09-04 11:23:43'),(158,'customer',4,'status','Order Processing','Your order for basket tshirt (basket tshirt) is now Processing','customer_orders.php',0,'2026-09-04 11:23:53'),(159,'customer',4,'status','Order Production','Your order for basket tshirt (basket tshirt) is now Production','customer_orders.php',0,'2026-09-04 11:23:59'),(160,'customer',4,'status','Order Ready for Pickup','Your order for basket tshirt (basket tshirt) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 11:24:06'),(161,'customer',4,'payment','≡ƒÆ│ Remaining Balance','Your order for basket tshirt is ready for pickup! Remaining balance: Γé▒150.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-09-04 11:24:06'),(162,'customer',4,'status','Order Completed','Your order for basket tshirt (basket tshirt) is now Completed','customer_orders.php',0,'2026-09-04 11:24:12'),(163,'customer',4,'status','≡ƒÄë Order Completed!','Your order for basket tshirt is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 11:24:12'),(164,'admin',0,'order','New Order','yansoi ordered basket tshirt (basket tshirt) ├ù1','orders.php',0,'2026-09-04 11:44:07'),(165,'customer',4,'status','Order Processing','Your order for basket tshirt (basket tshirt) is now Processing','customer_orders.php',0,'2026-09-04 11:44:27'),(166,'customer',4,'status','Order Production','Your order for basket tshirt (basket tshirt) is now Production','customer_orders.php',0,'2026-09-04 11:44:31'),(167,'customer',4,'status','Order Ready for Pickup','Your order for basket tshirt (basket tshirt) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 11:44:38'),(168,'customer',4,'payment','≡ƒÆ│ Remaining Balance','Your order for basket tshirt is ready for pickup! Remaining balance: Γé▒50.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-09-04 11:44:38'),(169,'customer',4,'status','Order Completed','Your order for basket tshirt (basket tshirt) is now Completed','customer_orders.php',0,'2026-09-04 11:44:47'),(170,'customer',4,'status','≡ƒÄë Order Completed!','Your order for basket tshirt is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 11:44:47'),(171,'admin',0,'order','New Order','yansoi ordered T-shirt Sublimation (Blue) ├ù1','orders.php',0,'2026-09-04 12:51:59'),(172,'admin',0,'order','New Order','yansoi ordered T-shirt Sublimation (Violet) ├ù1','orders.php',0,'2026-09-04 12:51:59'),(173,'admin',0,'order','New Order','yansoi ordered T-shirt Sublimation (Black/yellow) ├ù1','orders.php',0,'2026-09-04 12:51:59'),(174,'customer',4,'status','Order Processing','Your order for T-shirt Sublimation (Violet) is now Processing','customer_orders.php',0,'2026-09-04 12:52:19'),(175,'customer',4,'status','Order Production','Your order for T-shirt Sublimation (Violet) is now Production','customer_orders.php',0,'2026-09-04 12:52:22'),(176,'customer',4,'status','Order Ready for Pickup','Your order for T-shirt Sublimation (Violet) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 12:52:29'),(177,'customer',4,'status','Order Completed','Your order for T-shirt Sublimation (Violet) is now Completed','customer_orders.php',0,'2026-09-04 12:52:33'),(178,'customer',4,'status','≡ƒÄë Order Completed!','Your order for T-shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 12:52:33'),(179,'admin',0,'order','New Order','yansoi ordered T-shirt Sublimation (Blue / Black - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 13:51:08'),(180,'admin',0,'order','New Order','yansoi ordered T-shirt Sublimation (Blue / Black - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 13:51:08'),(181,'customer',4,'status','Order Processing','Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 13:51:19'),(182,'customer',4,'status','Order Production','Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 13:51:23'),(183,'customer',4,'status','Order Ready for Pickup','Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 13:51:29'),(184,'customer',4,'status','Order Completed','Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 13:51:39'),(185,'customer',4,'status','≡ƒÄë Order Completed!','Your order for T-shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 13:51:39'),(186,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Red - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:30:47'),(187,'customer',4,'status','Order Processing','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 14:31:05'),(188,'customer',4,'status','Order Production','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 14:31:09'),(189,'customer',4,'status','Order Ready for Pickup','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 14:31:14'),(190,'customer',4,'status','Order Completed','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 14:31:18'),(191,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Polo Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 14:31:18'),(192,'admin',0,'order','New Order','King Lester Bueno ordered Polo Shirt Sublimation (Red - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:32:59'),(193,'customer',11,'status','Order Production','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 14:33:20'),(194,'customer',11,'status','Order Ready for Pickup','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 14:33:25'),(195,'customer',11,'payment','≡ƒÆ│ Remaining Balance','Your order for Polo Shirt Sublimation is ready for pickup! Remaining balance: Γé▒20.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-09-04 14:33:25'),(196,'customer',11,'status','Order Completed','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 14:33:28'),(197,'customer',11,'status','≡ƒÄë Order Completed!','Your order for Polo Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 14:33:28'),(198,'admin',0,'order','New Order','King Lester Bueno ordered Polo Shirt Sublimation (Blue - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:34:13'),(199,'admin',0,'order','New Order','King Lester Bueno ordered Polo Shirt Sublimation (Blue - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:34:13'),(200,'customer',11,'status','Order Processing','Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 14:34:23'),(201,'customer',11,'status','Order Production','Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 14:34:26'),(202,'customer',11,'status','Order Ready for Pickup','Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 14:34:32'),(203,'customer',11,'status','Order Completed','Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 14:34:35'),(204,'customer',11,'status','≡ƒÄë Order Completed!','Your order for Polo Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 14:34:35'),(205,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:53:16'),(206,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:53:16'),(207,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 14:53:16'),(208,'customer',4,'status','Order Processing','Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 14:53:45'),(209,'customer',4,'status','Order Production','Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 14:53:49'),(210,'customer',4,'status','Order Ready for Pickup','Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 14:53:54'),(211,'customer',4,'status','Order Completed','Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 14:54:14'),(212,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Polo Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 14:54:14'),(213,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù19','orders.php',0,'2026-09-04 14:56:22'),(214,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù19','orders.php',0,'2026-09-04 14:56:22'),(215,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Gray - Upper Jersey Only) ├ù19','orders.php',0,'2026-09-04 14:56:22'),(216,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Red - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 15:02:44'),(217,'customer',4,'status','Order Processing','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 15:03:01'),(218,'customer',4,'status','Order Production','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 15:03:05'),(219,'customer',4,'status','Order Cancelled','Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Cancelled','customer_orders.php',0,'2026-09-04 15:03:14'),(220,'admin',0,'order','New Order','yansoi ordered Polo Shirt Sublimation (Red - Upper Jersey Only) ├ù9','orders.php',0,'2026-09-04 15:03:56'),(221,'admin',0,'order','New Order','yansoi ordered Jersey Sublimation (Light Brown - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 15:15:08'),(222,'admin',0,'order','New Order','yansoi ordered Jersey Sublimation (Light Brown - Upper + Lower Jersey) ├ù1','orders.php',0,'2026-09-04 15:17:02'),(223,'admin',0,'order','New Order','yansoi ordered Jersey Sublimation (Light Brown - Upper + Lower Jersey) ├ù1','orders.php',0,'2026-09-04 15:17:02'),(224,'admin',0,'order','New Order','yansoi ordered Jersey Sublimation (Light Brown - Upper + Lower Jersey) ├ù1','orders.php',0,'2026-09-04 15:17:02'),(225,'customer',4,'status','Order Ready for Pickup','Your order for Jersey Sublimation (Light Brown - Upper + Lower Jersey) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 15:17:41'),(226,'customer',4,'status','Order Ready for Pickup','Your order for Jersey Sublimation (Light Brown - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 15:17:47'),(227,'customer',4,'status','Order Completed','Your order for Jersey Sublimation (Light Brown - Upper + Lower Jersey) is now Completed','customer_orders.php',0,'2026-09-04 15:17:52'),(228,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Jersey Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 15:17:52'),(229,'customer',4,'status','Order Completed','Your order for Jersey Sublimation (Light Brown - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 15:17:57'),(230,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Jersey Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 15:17:57'),(231,'admin',0,'order','New Order','yansoi ordered Jersey Sublimation (Blue - Upper + Lower Jersey) ├ù1','orders.php',0,'2026-09-04 15:39:32'),(232,'admin',0,'order','New Order','yansoi ordered Sashes (Any kind - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 16:12:18'),(233,'customer',4,'status','Order Ready for Pickup','Your order for Sashes (Any kind - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 16:12:28'),(234,'customer',4,'status','Order Completed','Your order for Sashes (Any kind - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 16:12:35'),(235,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Sashes is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 16:12:35'),(236,'admin',0,'order','New Order','yansoi ordered Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 16:25:17'),(237,'admin',0,'order','New Order','yansoi ordered Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 16:25:17'),(238,'admin',0,'order','New Order','yansoi ordered Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 16:25:18'),(239,'admin',0,'order','New Order','yansoi ordered Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) ├ù1','orders.php',0,'2026-09-04 16:25:18'),(240,'customer',4,'status','Order Processing','Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Processing','customer_orders.php',0,'2026-09-04 16:25:32'),(241,'customer',4,'status','Order Production','Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Production','customer_orders.php',0,'2026-09-04 16:25:35'),(242,'customer',4,'status','Order Ready for Pickup','Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Ready for Pickup','customer_orders.php',0,'2026-09-04 16:25:40'),(243,'customer',4,'status','Order Completed','Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Completed','customer_orders.php',0,'2026-09-04 16:25:59'),(244,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Longsleeve Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 16:25:59'),(245,'admin',0,'message','New Message','yansoi: Hi, I would like to inquire about the price customization of...','messages.php',0,'2026-09-04 16:26:25'),(246,'customer',4,'message','Admin Reply','Admin: ≡ƒÆ░ Payment request sent','customer_messages.php',0,'2026-09-04 16:28:20'),(247,'admin',0,'payment','≡ƒÆ░ Payment Received','yansoi paid Down Payment Γé▒500.00 via GCash for Longsleeve Shirt Sublimation','messages.php?customer_id=4',0,'2026-09-04 16:29:03'),(248,'admin',0,'order','≡ƒôª New Order','yansoi ΓÇö custom order for Longsleeve Shirt Sublimation (GCash Down Payment)','orders.php',0,'2026-09-04 16:29:03'),(249,'customer',4,'status','Order Production','Your order for Longsleeve Shirt Sublimation is now Production','customer_orders.php',0,'2026-09-04 16:29:17'),(250,'customer',4,'status','Order Ready for Pickup','Your order for Longsleeve Shirt Sublimation is now Ready for Pickup','customer_orders.php',0,'2026-09-04 16:29:28'),(251,'customer',4,'payment','≡ƒÆ│ Remaining Balance','Your order for Longsleeve Shirt Sublimation is ready for pickup! Remaining balance: Γé▒4,500.00. Pay via GCash or at the store.','customer_messages.php',0,'2026-09-04 16:29:28'),(252,'customer',4,'status','Order Completed','Your order for Longsleeve Shirt Sublimation is now Completed','customer_orders.php',0,'2026-09-04 16:29:33'),(253,'customer',4,'status','≡ƒÄë Order Completed!','Your order for Longsleeve Shirt Sublimation is done! Thank you for choosing Zian\'s PrintShop!','customer_orders.php',0,'2026-09-04 16:29:33'),(254,'admin',0,'payment','≡ƒÆ░ Balance Paid','yansoi paid remaining balance Γé▒4,500.00 via GCash for Longsleeve Shirt Sublimation. Fully paid!','messages.php?customer_id=4',0,'2026-09-04 16:29:41');
/*!40000 ALTER TABLE `notifications` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `order`
--

DROP TABLE IF EXISTS `order`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order` (
  `order_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `order_date` datetime DEFAULT current_timestamp(),
  `status` enum('Pending','Paid','In Production','Completed') DEFAULT NULL,
  PRIMARY KEY (`order_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `order_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order`
--

LOCK TABLES `order` WRITE;
/*!40000 ALTER TABLE `order` DISABLE KEYS */;
/*!40000 ALTER TABLE `order` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `order_item`
--

DROP TABLE IF EXISTS `order_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order_item` (
  `order_item_id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) DEFAULT NULL,
  `product_id` int(11) DEFAULT NULL,
  `quantity` int(11) DEFAULT NULL,
  `unit_price` decimal(10,2) DEFAULT NULL,
  PRIMARY KEY (`order_item_id`),
  KEY `order_id` (`order_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `order_item_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`),
  CONSTRAINT `order_item_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_item`
--

LOCK TABLES `order_item` WRITE;
/*!40000 ALTER TABLE `order_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `order_item` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `payment`
--

DROP TABLE IF EXISTS `payment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `payment` (
  `payment_id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) DEFAULT NULL,
  `payment_method` varchar(50) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `payment_date` datetime DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`payment_id`),
  KEY `order_id` (`order_id`),
  CONSTRAINT `payment_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payment`
--

LOCK TABLES `payment` WRITE;
/*!40000 ALTER TABLE `payment` DISABLE KEYS */;
/*!40000 ALTER TABLE `payment` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `pricing`
--

DROP TABLE IF EXISTS `pricing`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pricing` (
  `pricing_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) DEFAULT NULL,
  `min_quantity` int(11) DEFAULT NULL,
  `price_per_unit` decimal(10,2) DEFAULT NULL,
  PRIMARY KEY (`pricing_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `pricing_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `pricing`
--

LOCK TABLES `pricing` WRITE;
/*!40000 ALTER TABLE `pricing` DISABLE KEYS */;
/*!40000 ALTER TABLE `pricing` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product`
--

DROP TABLE IF EXISTS `product`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product` (
  `product_id` int(11) NOT NULL AUTO_INCREMENT,
  `category_id` int(11) DEFAULT 0,
  `product_name` varchar(100) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `label` varchar(50) DEFAULT '',
  `unit` varchar(50) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `stock` int(11) DEFAULT 0,
  `price` decimal(10,2) DEFAULT 0.00,
  `img` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `quantity` int(11) DEFAULT 0,
  PRIMARY KEY (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product`
--

LOCK TABLES `product` WRITE;
/*!40000 ALTER TABLE `product` DISABLE KEYS */;
INSERT INTO `product` VALUES (30,7,'T-shirt Sublimation','A sublimation t-shirt uses a special heat-activated ink process that bonds directly with polyester fibers, creating vibrant, permanent designs that will never crack, peel, or fade.','','',1,0,300.00,'img/uploads/product_1788523135.jpg','2026-09-04 04:58:55',100),(31,8,'Hats/ Caps','Tailored covering worn on the head, typically featuring a shaped crown and a brim','','',1,0,500.00,'img/uploads/product_31_1788528233.jpg','2026-09-04 06:23:34',20),(32,11,'Campaign T-Shirt','Shirts featuring neutral messages like \"Vote,\" \"Voting is my superpower,\" or \"Register Show Up Vote\" to encourage democratic participation without endorsing a specific person.','','',1,0,200.00,'img/uploads/product_32_1788528654.jpg','2026-09-04 06:30:16',100),(33,13,'Jersey Sublimation','A sublimation jersey uses heat and pressure to bond ink directly into polyester fabric, creating a breathable, lightweight design that will not crack, peel, or fade.','','',1,0,450.00,'img/uploads/product_1788529184.jpg','2026-09-04 06:39:44',0),(34,7,'Polo Shirt Sublimation','full-bleed, all-over digital printing where the ink is chemically bonded directly into the fabric fibers. This ensures vibrant, complex designs that will never fade, crack, or peel over time.','','',1,0,500.00,'img/uploads/product_34_1788530361.jpg','2026-09-04 06:58:18',0),(35,7,'T-shirt with design','Designed with a relaxed silhouette and bold urban artwork, these pieces stand out with large statement prints or unique artisanal handiwork.','','',1,0,450.00,'img/uploads/product_35_1788535559.jpg','2026-09-04 08:25:45',0),(36,7,'Sports Shirt Sublimation','Special ink into gas with heat, bonding it directly into polyester fabric fibers for vibrant, long-lasting designs','','',1,0,450.00,'img/uploads/product_36_1788537553.jpg','2026-09-04 08:57:31',0),(37,9,'Sashes','Process of customizing a decorative fabric bandΓÇöworn diagonally across the torso or over the shouldersΓÇöwith personalized text, logos, or graphics','','',1,0,100.00,'img/uploads/product_1788538018.jpg','2026-09-04 09:06:58',0),(38,7,'Longsleeve Shirt Sublimation','Designed with breathable or cool-to-the-touch tech fabric, perfect for active training or lightweight layering.','','',1,0,470.00,'img/uploads/product_1788538665.jpg','2026-09-04 09:17:45',0);
/*!40000 ALTER TABLE `product` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_category`
--

DROP TABLE IF EXISTS `product_category`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_category` (
  `category_id` int(11) NOT NULL AUTO_INCREMENT,
  `category_name` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`category_id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_category`
--

LOCK TABLES `product_category` WRITE;
/*!40000 ALTER TABLE `product_category` DISABLE KEYS */;
INSERT INTO `product_category` VALUES (1,'Document Printing'),(2,'Tarpaulin'),(3,'ID & Cards'),(4,'Invitations'),(5,'Stickers & Labels'),(6,'Photo Printing'),(7,'T-shirt / Sublimation'),(8,'Cap Printing'),(9,'Sash Printing'),(10,'Trophy & Plaque'),(11,'Other Printing'),(12,'Campaign T-Shirt'),(13,'Jersey Sublimation');
/*!40000 ALTER TABLE `product_category` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_category_map`
--

DROP TABLE IF EXISTS `product_category_map`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_category_map` (
  `product_id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  PRIMARY KEY (`product_id`,`category_id`),
  KEY `category_id` (`category_id`),
  CONSTRAINT `product_category_map_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`),
  CONSTRAINT `product_category_map_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `product_category` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_category_map`
--

LOCK TABLES `product_category_map` WRITE;
/*!40000 ALTER TABLE `product_category_map` DISABLE KEYS */;
/*!40000 ALTER TABLE `product_category_map` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_sample`
--

DROP TABLE IF EXISTS `product_sample`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_sample` (
  `sample_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) DEFAULT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  PRIMARY KEY (`sample_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `product_sample_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_sample`
--

LOCK TABLES `product_sample` WRITE;
/*!40000 ALTER TABLE `product_sample` DISABLE KEYS */;
/*!40000 ALTER TABLE `product_sample` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_variants`
--

DROP TABLE IF EXISTS `product_variants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_variants` (
  `variant_id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `variant_name` varchar(100) NOT NULL,
  `size` varchar(100) DEFAULT '',
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `upper_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `upper_lower_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `image` varchar(255) DEFAULT '',
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `quantity` int(11) DEFAULT 0,
  PRIMARY KEY (`variant_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `product_variants_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=170 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_variants`
--

LOCK TABLES `product_variants` WRITE;
/*!40000 ALTER TABLE `product_variants` DISABLE KEYS */;
INSERT INTO `product_variants` VALUES (21,30,'Violet','Small',250.00,0.00,0.00,'img/uploads/variants/variant_30_1788524158_504.jpg',1,'2026-09-04 12:15:58',15),(22,30,'Violet','Medium',300.00,0.00,0.00,'img/uploads/variants/variant_30_1788524158_504.jpg',1,'2026-09-04 12:15:58',20),(23,30,'Violet','Large',350.00,0.00,0.00,'img/uploads/variants/variant_30_1788524158_504.jpg',1,'2026-09-04 12:15:58',10),(24,30,'Blue','Small',250.00,0.00,0.00,'img/uploads/variants/variant_30_1788524691_890.jpg',1,'2026-09-04 12:24:51',10),(25,30,'Blue','Large',300.00,0.00,0.00,'img/uploads/variants/variant_30_1788524691_890.jpg',1,'2026-09-04 12:24:51',13),(26,30,'Black/yellow','Small',250.00,0.00,0.00,'img/uploads/variants/variant_30_1788525495_236.jpg',1,'2026-09-04 12:38:15',10),(27,30,'Black/yellow','Medium',300.00,0.00,0.00,'img/uploads/variants/variant_30_1788525495_236.jpg',1,'2026-09-04 12:38:15',11),(28,30,'Black/yellow','Large',350.00,0.00,0.00,'img/uploads/variants/variant_30_1788525495_236.jpg',1,'2026-09-04 12:38:15',12),(29,30,'Blue / Black','Medium',200.00,0.00,0.00,'img/uploads/variants/variant_30_1788526500_661.jpg',1,'2026-09-04 12:55:00',15),(30,30,'Blue / Black','XL',350.00,0.00,0.00,'img/uploads/variants/variant_30_1788526500_661.jpg',1,'2026-09-04 12:55:00',13),(31,31,'Black','Small',450.00,0.00,0.00,'img/uploads/variants/variant_31_1788528277_303.jpg',1,'2026-09-04 13:24:37',10),(32,31,'Black','Large',500.00,0.00,0.00,'img/uploads/variants/variant_31_1788528277_303.jpg',1,'2026-09-04 13:24:37',20),(33,31,'White','Small',500.00,0.00,0.00,'img/uploads/variants/variant_31_1788528302_140.jpg',1,'2026-09-04 13:25:02',12),(34,31,'White','Medium',520.00,0.00,0.00,'img/uploads/variants/variant_31_1788528302_140.jpg',1,'2026-09-04 13:25:02',12),(35,31,'White','Large',535.00,0.00,0.00,'img/uploads/variants/variant_31_1788528302_140.jpg',1,'2026-09-04 13:25:02',12),(44,31,'Red','Small',380.00,0.00,0.00,'img/uploads/variants/variant_31_1788530200_625.jpg',1,'2026-09-04 13:56:40',10),(45,31,'Red','Medium',380.00,0.00,0.00,'img/uploads/variants/variant_31_1788530200_625.jpg',1,'2026-09-04 13:56:40',10),(46,31,'Red','Large',380.00,0.00,0.00,'img/uploads/variants/variant_31_1788530200_625.jpg',1,'2026-09-04 13:56:40',10),(47,31,'Red','XL',380.00,0.00,0.00,'img/uploads/variants/variant_31_1788530200_625.jpg',1,'2026-09-04 13:56:40',10),(48,34,'Gray','Small',450.00,0.00,0.00,'img/uploads/variants/variant_34_1788530616_350.jpg',1,'2026-09-04 14:03:36',19),(49,34,'Gray','Medium',480.00,0.00,0.00,'img/uploads/variants/variant_34_1788530616_350.jpg',1,'2026-09-04 14:03:36',19),(50,34,'Gray','XL',500.00,0.00,0.00,'img/uploads/variants/variant_34_1788530616_350.jpg',1,'2026-09-04 14:03:36',19),(51,34,'Pink','Small',450.00,0.00,0.00,'img/uploads/variants/variant_34_1788530643_239.jpg',1,'2026-09-04 14:04:03',11),(52,34,'Pink','Medium',500.00,0.00,0.00,'img/uploads/variants/variant_34_1788530643_239.jpg',1,'2026-09-04 14:04:03',20),(53,34,'Blue','Small',480.00,0.00,0.00,'img/uploads/variants/variant_34_1788530725_308.jpg',1,'2026-09-04 14:05:25',20),(54,34,'Blue','Medium',495.00,0.00,0.00,'img/uploads/variants/variant_34_1788530725_308.jpg',1,'2026-09-04 14:05:25',20),(55,34,'Blue','Large',500.00,0.00,0.00,'img/uploads/variants/variant_34_1788530725_308.jpg',1,'2026-09-04 14:05:25',20),(56,34,'Blue / Black','Medium',500.00,0.00,0.00,'img/uploads/variants/variant_34_1788530764_342.jpg',1,'2026-09-04 14:06:04',10),(57,34,'Blue / Black','Large',510.00,0.00,0.00,'img/uploads/variants/variant_34_1788530764_342.jpg',1,'2026-09-04 14:06:04',5),(61,32,'White','Small',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530881_149.jpg',1,'2026-09-04 14:08:01',20),(62,32,'White','Medium',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530881_149.jpg',1,'2026-09-04 14:08:01',20),(63,32,'White','Large',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530881_149.jpg',1,'2026-09-04 14:08:01',20),(64,32,'White','XL',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530881_149.jpg',1,'2026-09-04 14:08:01',20),(65,32,'Black / White','Small',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530910_375.jpg',1,'2026-09-04 14:08:30',30),(66,32,'Black / White','Medium',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530910_375.jpg',1,'2026-09-04 14:08:30',30),(67,32,'Black / White','Large',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530910_375.jpg',1,'2026-09-04 14:08:30',30),(68,32,'Black / White','XL',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530910_375.jpg',1,'2026-09-04 14:08:30',30),(69,32,'Brown','Small',200.00,0.00,0.00,'img/uploads/variants/variant_32_1788530932_904.jpg',1,'2026-09-04 14:08:52',6),(70,32,'Brown','Medium',250.00,0.00,0.00,'img/uploads/variants/variant_32_1788530932_904.jpg',1,'2026-09-04 14:08:52',11),(71,34,'Red','Large',520.00,0.00,0.00,'img/uploads/variants/variant_34_1788530981_354.jpg',1,'2026-09-04 14:09:41',9),(72,33,'Light Brown','Small',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788534882_408.jpg',1,'2026-09-04 15:14:42',9),(73,33,'Light Brown','Medium',370.00,370.00,620.00,'img/uploads/variants/variant_33_1788534882_408.jpg',1,'2026-09-04 15:14:42',9),(74,33,'Light Brown','Large',380.00,380.00,640.00,'img/uploads/variants/variant_33_1788534882_408.jpg',1,'2026-09-04 15:14:42',8),(75,35,'Pink','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535888_183.jpg',1,'2026-09-04 15:31:28',7),(76,35,'Pink','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535888_183.jpg',1,'2026-09-04 15:31:28',9),(77,35,'Pink','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535888_183.jpg',1,'2026-09-04 15:31:28',7),(78,35,'White','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535940_322.jpg',1,'2026-09-04 15:32:20',6),(79,35,'White','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535940_322.jpg',1,'2026-09-04 15:32:20',12),(80,35,'White','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535940_322.jpg',1,'2026-09-04 15:32:20',14),(81,35,'Pink 2','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535965_620.jpg',1,'2026-09-04 15:32:45',4),(82,35,'Pink 2','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535965_620.jpg',1,'2026-09-04 15:32:45',11),(83,35,'Pink 2','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535965_620.jpg',1,'2026-09-04 15:32:45',11),(84,35,'Dirty White','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535999_900.jpg',1,'2026-09-04 15:33:19',11),(85,35,'Dirty White','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535999_900.jpg',1,'2026-09-04 15:33:19',9),(86,35,'Dirty White','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535999_900.jpg',1,'2026-09-04 15:33:19',10),(87,35,'Dirty White','XL',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788535999_900.jpg',1,'2026-09-04 15:33:19',12),(88,33,'Blue','Small',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788536057_838.jpg',1,'2026-09-04 15:34:17',8),(89,33,'Blue','Medium',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788536057_838.jpg',1,'2026-09-04 15:34:17',10),(90,33,'Blue','Large',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788536057_838.jpg',1,'2026-09-04 15:34:17',5),(91,35,'Yellow','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536675_168.jpg',1,'2026-09-04 15:44:35',11),(92,35,'Yellow','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536675_168.jpg',1,'2026-09-04 15:44:35',8),(93,35,'Yellow','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536675_168.jpg',1,'2026-09-04 15:44:35',9),(94,35,'Yellow','XL',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536675_168.jpg',1,'2026-09-04 15:44:35',8),(95,35,'Red (Design 1)','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536724_893.jpg',1,'2026-09-04 15:45:24',11),(96,35,'Red (Design 1)','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536724_893.jpg',1,'2026-09-04 15:45:24',9),(97,35,'Red (Design 1)','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536724_893.jpg',1,'2026-09-04 15:45:24',10),(98,35,'Red (Design 1)','XL',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536724_893.jpg',1,'2026-09-04 15:45:24',9),(103,35,'Violet','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536828_841.jpg',1,'2026-09-04 15:47:08',7),(104,35,'Violet','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536828_841.jpg',1,'2026-09-04 15:47:08',9),(105,35,'Violet','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536828_841.jpg',1,'2026-09-04 15:47:08',6),(106,35,'Violet','XL',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536828_841.jpg',1,'2026-09-04 15:47:08',8),(107,35,'Red (Design 2)','Small',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536870_506.jpg',1,'2026-09-04 15:47:50',8),(108,35,'Red (Design 2)','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536870_506.jpg',1,'2026-09-04 15:47:50',10),(109,35,'Red (Design 2)','Large',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536870_506.jpg',1,'2026-09-04 15:47:50',8),(110,35,'Red (Design 2)','XL',450.00,450.00,450.00,'img/uploads/variants/variant_35_1788536870_506.jpg',1,'2026-09-04 15:47:50',7),(111,33,'Black','Small',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537102_464.jpg',1,'2026-09-04 15:51:42',8),(112,33,'Black','Medium',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537102_464.jpg',1,'2026-09-04 15:51:42',9),(113,33,'Black','Large',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537102_464.jpg',1,'2026-09-04 15:51:42',7),(114,33,'Black','XL',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537102_464.jpg',1,'2026-09-04 15:51:42',10),(115,33,'Light Blue','Small',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537150_152.jpg',1,'2026-09-04 15:52:30',7),(116,33,'Light Blue','Medium',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537150_152.jpg',1,'2026-09-04 15:52:30',8),(117,33,'Light Blue','Large',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537150_152.jpg',1,'2026-09-04 15:52:30',9),(118,33,'Light Blue','XL',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537150_152.jpg',1,'2026-09-04 15:52:30',10),(123,33,'Blue / Yellow','Small',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537303_668.jpg',1,'2026-09-04 15:55:03',4),(124,33,'Blue / Yellow','Medium',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537303_668.jpg',1,'2026-09-04 15:55:03',5),(125,33,'Blue / Yellow','Large',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537303_668.jpg',1,'2026-09-04 15:55:03',5),(126,33,'Blue / Yellow','XL',350.00,350.00,600.00,'img/uploads/variants/variant_33_1788537303_668.jpg',1,'2026-09-04 15:55:03',4),(127,36,'Design 1','Small',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537582_919.jpg',1,'2026-09-04 15:59:42',7),(128,36,'Design 1','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537582_919.jpg',1,'2026-09-04 15:59:42',11),(129,36,'Design 1','Large',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537582_919.jpg',1,'2026-09-04 15:59:42',9),(130,36,'Design 1','XL',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537582_919.jpg',1,'2026-09-04 15:59:42',10),(131,36,'Design 2','Small',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537604_957.jpg',1,'2026-09-04 16:00:04',6),(132,36,'Design 2','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537604_957.jpg',1,'2026-09-04 16:00:04',8),(133,36,'Design 2','Large',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537604_957.jpg',1,'2026-09-04 16:00:04',7),(134,36,'Design 2','XL',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537604_957.jpg',1,'2026-09-04 16:00:04',11),(135,36,'Design 3','Small',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537623_697.jpg',1,'2026-09-04 16:00:23',9),(136,36,'Design 3','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537623_697.jpg',1,'2026-09-04 16:00:23',9),(137,36,'Design 3','Large',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537623_697.jpg',1,'2026-09-04 16:00:23',11),(138,36,'Design 3','XL',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537623_697.jpg',1,'2026-09-04 16:00:23',11),(139,36,'Design 4','Small',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537640_287.jpg',1,'2026-09-04 16:00:40',8),(140,36,'Design 4','Medium',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537640_287.jpg',1,'2026-09-04 16:00:40',7),(141,36,'Design 4','Large',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537640_287.jpg',1,'2026-09-04 16:00:40',7),(142,36,'Design 4','XL',450.00,450.00,450.00,'img/uploads/variants/variant_36_1788537640_287.jpg',1,'2026-09-04 16:00:40',6),(143,37,'Any kind','',100.00,100.00,100.00,'img/uploads/variants/variant_37_1788538216_553.jpg',1,'2026-09-04 16:10:16',15),(154,38,'Design 1','Small',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788538886_700.jpg',1,'2026-09-04 16:21:26',6),(155,38,'Design 1','Medium',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788538886_700.jpg',1,'2026-09-04 16:21:26',9),(156,38,'Design 1','Large',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788538886_700.jpg',1,'2026-09-04 16:21:26',9),(157,38,'Design 1','XL',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788538886_700.jpg',1,'2026-09-04 16:21:26',7),(158,38,'Design 2','Small',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539019_142.jpg',1,'2026-09-04 16:23:39',6),(159,38,'Design 2','Medium',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539019_142.jpg',1,'2026-09-04 16:23:39',5),(160,38,'Design 2','Large',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539019_142.jpg',1,'2026-09-04 16:23:39',9),(161,38,'Design 2','XL',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539019_142.jpg',1,'2026-09-04 16:23:39',8),(162,38,'Design 3','Small',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539041_507.jpg',1,'2026-09-04 16:24:01',8),(163,38,'Design 3','Medium',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539041_507.jpg',1,'2026-09-04 16:24:01',6),(164,38,'Design 3','Large',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539041_507.jpg',1,'2026-09-04 16:24:01',8),(165,38,'Design 3','XL',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539041_507.jpg',1,'2026-09-04 16:24:01',9),(166,38,'Design 4','Small',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539059_518.jpg',1,'2026-09-04 16:24:19',6),(167,38,'Design 4','Medium',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539059_518.jpg',1,'2026-09-04 16:24:19',6),(168,38,'Design 4','Large',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539059_518.jpg',1,'2026-09-04 16:24:19',7),(169,38,'Design 4','XL',470.00,470.00,470.00,'img/uploads/variants/variant_38_1788539059_518.jpg',1,'2026-09-04 16:24:19',6);
/*!40000 ALTER TABLE `product_variants` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `production_job`
--

DROP TABLE IF EXISTS `production_job`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `production_job` (
  `job_id` int(11) NOT NULL AUTO_INCREMENT,
  `order_item_id` int(11) DEFAULT NULL,
  `current_stage_id` int(11) DEFAULT NULL,
  `start_date` datetime DEFAULT NULL,
  `expected_end_date` datetime DEFAULT NULL,
  `actual_end_date` datetime DEFAULT NULL,
  PRIMARY KEY (`job_id`),
  KEY `order_item_id` (`order_item_id`),
  KEY `current_stage_id` (`current_stage_id`),
  CONSTRAINT `production_job_ibfk_1` FOREIGN KEY (`order_item_id`) REFERENCES `order_item` (`order_item_id`),
  CONSTRAINT `production_job_ibfk_2` FOREIGN KEY (`current_stage_id`) REFERENCES `production_stage` (`stage_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `production_job`
--

LOCK TABLES `production_job` WRITE;
/*!40000 ALTER TABLE `production_job` DISABLE KEYS */;
/*!40000 ALTER TABLE `production_job` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `production_stage`
--

DROP TABLE IF EXISTS `production_stage`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `production_stage` (
  `stage_id` int(11) NOT NULL AUTO_INCREMENT,
  `stage_name` varchar(100) DEFAULT NULL,
  `sequence_order` int(11) DEFAULT NULL,
  PRIMARY KEY (`stage_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `production_stage`
--

LOCK TABLES `production_stage` WRITE;
/*!40000 ALTER TABLE `production_stage` DISABLE KEYS */;
/*!40000 ALTER TABLE `production_stage` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `reward`
--

DROP TABLE IF EXISTS `reward`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reward` (
  `reward_id` int(11) NOT NULL AUTO_INCREMENT,
  `reward_name` varchar(100) DEFAULT NULL,
  `points_required` int(11) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`reward_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `reward`
--

LOCK TABLES `reward` WRITE;
/*!40000 ALTER TABLE `reward` DISABLE KEYS */;
/*!40000 ALTER TABLE `reward` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `reward_redemption`
--

DROP TABLE IF EXISTS `reward_redemption`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reward_redemption` (
  `redemption_id` int(11) NOT NULL AUTO_INCREMENT,
  `reward_id` int(11) DEFAULT NULL,
  `loyalty_id` int(11) DEFAULT NULL,
  `redeemed_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`redemption_id`),
  KEY `reward_id` (`reward_id`),
  KEY `loyalty_id` (`loyalty_id`),
  CONSTRAINT `reward_redemption_ibfk_1` FOREIGN KEY (`reward_id`) REFERENCES `reward` (`reward_id`),
  CONSTRAINT `reward_redemption_ibfk_2` FOREIGN KEY (`loyalty_id`) REFERENCES `loyalty_account` (`loyalty_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `reward_redemption`
--

LOCK TABLES `reward_redemption` WRITE;
/*!40000 ALTER TABLE `reward_redemption` DISABLE KEYS */;
/*!40000 ALTER TABLE `reward_redemption` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `seen_tracking`
--

DROP TABLE IF EXISTS `seen_tracking`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `seen_tracking` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_type` enum('admin','customer') NOT NULL,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `section` varchar(50) NOT NULL,
  `last_seen_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user_section` (`user_type`,`user_id`,`section`)
) ENGINE=InnoDB AUTO_INCREMENT=2106 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `seen_tracking`
--

LOCK TABLES `seen_tracking` WRITE;
/*!40000 ALTER TABLE `seen_tracking` DISABLE KEYS */;
INSERT INTO `seen_tracking` VALUES (1,'admin',5,'products','2026-07-09 21:50:05'),(2,'admin',5,'orders','2026-07-09 19:25:57'),(3,'admin',5,'messages','2026-07-09 19:21:56'),(4,'admin',5,'customers','2026-07-09 21:50:10'),(5,'customer',4,'orders','2026-09-04 09:32:43'),(7,'customer',4,'products','2026-09-05 09:40:43'),(9,'customer',4,'messages','2026-09-04 09:26:22'),(88,'customer',6,'products','2026-03-14 10:33:11'),(89,'customer',6,'messages','2026-03-14 10:30:30'),(90,'customer',6,'orders','2026-03-14 10:32:08'),(99,'admin',6,'orders','2026-03-13 22:36:13'),(100,'admin',6,'products','2026-03-13 22:29:13'),(136,'admin',6,'customers','2026-03-13 22:28:57'),(141,'admin',6,'messages','2026-03-13 22:55:19'),(711,'admin',10,'orders','2026-03-14 10:32:08'),(712,'admin',10,'products','2026-03-09 20:15:44'),(732,'admin',10,'customers','2026-03-14 10:26:22'),(741,'customer',9,'products','2026-05-06 19:05:52'),(742,'customer',9,'orders','2026-03-10 16:43:09'),(750,'customer',9,'messages','2026-03-10 16:42:52'),(794,'customer',7,'products','2026-07-11 17:07:27'),(795,'customer',7,'messages','2026-07-09 19:20:46'),(796,'customer',7,'orders','2026-07-11 16:00:33'),(884,'admin',10,'messages','2026-03-14 10:30:36'),(901,'customer',10,'products','2026-05-05 11:49:19'),(902,'customer',10,'orders','2026-05-05 11:49:19'),(903,'customer',10,'messages','2026-05-05 11:49:18'),(1738,'admin',1,'orders','2026-09-04 09:29:35'),(1739,'admin',1,'products','2026-09-04 09:27:02'),(1740,'admin',1,'customers','2026-09-04 08:06:33'),(1839,'admin',1,'messages','2026-09-04 09:27:49'),(1906,'customer',11,'products','2026-09-04 07:34:42'),(1907,'customer',11,'orders','2026-09-04 07:34:16');
/*!40000 ALTER TABLE `seen_tracking` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sms_logs`
--

DROP TABLE IF EXISTS `sms_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sms_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `from_number` varchar(50) NOT NULL,
  `to_number` varchar(20) NOT NULL,
  `message` text NOT NULL,
  `status` enum('sent','failed','pending') DEFAULT 'pending',
  `message_id` varchar(100) DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `sent_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `to_number` (`to_number`),
  KEY `status` (`status`),
  KEY `sent_at` (`sent_at`)
) ENGINE=InnoDB AUTO_INCREMENT=73 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sms_logs`
--

LOCK TABLES `sms_logs` WRITE;
/*!40000 ALTER TABLE `sms_logs` DISABLE KEYS */;
INSERT INTO `sms_logs` VALUES (1,'smsgate','09123456789','Hi Customer! We received your order for basket tshirt. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-07-09 11:17:24'),(2,'smsgate','09123456789','Hello Customer! Your order for basket tshirt (violet) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-07-09 11:22:25'),(3,'smsgate','09123456789','Hello Customer! Your order for basket tshirt (violet) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-07-09 11:24:01'),(4,'smsgate','09123456789','Hello Customer! Your order for basket tshirt (violet) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-07-09 11:25:38'),(5,'smsgate','09123456789','Hello Customer! Your order for basket tshirt (violet) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-07-09 11:25:55'),(6,'smsgate','09457093787','Hi yansoi! We received your order for basket tshirt. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:08:18'),(7,'smsgate','09457093787','Hi yansoi! We received your order for basket tshirt. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:17:34'),(8,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is ready for pickup. Remaining balance: Γé▒150.00. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:17:49'),(9,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:17:55'),(10,'smsgate','09457093787','Hi yansoi! We received your order for basket tshirt. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:23:43'),(11,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:23:53'),(12,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:23:59'),(13,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is ready for pickup. Remaining balance: Γé▒150.00. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:24:06'),(14,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:24:12'),(15,'smsgate','09457093787','Hi yansoi! We received your order for basket tshirt. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:44:07'),(16,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:44:27'),(17,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:44:31'),(18,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is ready for pickup. Remaining balance: Γé▒50.00. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 11:44:38'),(19,'smsgate','09457093787','Hello yansoi! Your order for basket tshirt (basket tshirt) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 11:44:47'),(20,'smsgate','09457093787','Hi yansoi! We received your order for T-shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 12:51:59'),(21,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Violet) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 12:52:19'),(22,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Violet) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 12:52:22'),(23,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Violet) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 12:52:29'),(24,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Violet) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 12:52:33'),(25,'smsgate','09457093787','Hi yansoi! We received your order for T-shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 13:51:08'),(26,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 13:51:19'),(27,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 13:51:23'),(28,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 13:51:29'),(29,'smsgate','09457093787','Hello yansoi! Your order for T-shirt Sublimation (Blue / Black - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 13:51:39'),(30,'smsgate','09457093787','Hi yansoi! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:30:47'),(31,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:31:05'),(32,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:31:09'),(33,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:31:14'),(34,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:31:18'),(35,'smsgate','0908818444','Hi King Lester Bueno! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:32:59'),(36,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:33:20'),(37,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is ready for pickup. Remaining balance: Γé▒20.00. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:33:25'),(38,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:33:28'),(39,'smsgate','0908818444','Hi King Lester Bueno! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:34:13'),(40,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:34:23'),(41,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:34:26'),(42,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:34:32'),(43,'smsgate','0908818444','Hello King Lester Bueno! Your order for Polo Shirt Sublimation (Blue - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:34:35'),(44,'smsgate','09457093787','Hi yansoi! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:53:16'),(45,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:53:45'),(46,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:53:49'),(47,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 14:53:54'),(48,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Gray - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:54:14'),(49,'smsgate','09457093787','Hi yansoi! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 14:56:22'),(50,'smsgate','09457093787','Hi yansoi! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:02:44'),(51,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 15:03:01'),(52,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 15:03:05'),(53,'smsgate','09457093787','Hello yansoi! Your order for Polo Shirt Sublimation (Red - Upper Jersey Only) is now Cancelled. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 15:03:14'),(54,'smsgate','09457093787','Hi yansoi! We received your order for Polo Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:03:56'),(55,'smsgate','09457093787','Hi yansoi! We received your order for Jersey Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:15:08'),(56,'smsgate','09457093787','Hi yansoi! We received your order for Jersey Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:17:02'),(57,'smsgate','09457093787','Hello yansoi! Your order for Jersey Sublimation (Light Brown - Upper + Lower Jersey) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 15:17:41'),(58,'smsgate','09457093787','Hello yansoi! Your order for Jersey Sublimation (Light Brown - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 15:17:47'),(59,'smsgate','09457093787','Hello yansoi! Your order for Jersey Sublimation (Light Brown - Upper + Lower Jersey) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:17:52'),(60,'smsgate','09457093787','Hello yansoi! Your order for Jersey Sublimation (Light Brown - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:17:57'),(61,'smsgate','09457093787','Hi yansoi! We received your order for Jersey Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 15:39:32'),(62,'smsgate','09457093787','Hi yansoi! We received your order for Sashes. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 16:12:18'),(63,'smsgate','09457093787','Hello yansoi! Your order for Sashes (Any kind - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:12:28'),(64,'smsgate','09457093787','Hello yansoi! Your order for Sashes (Any kind - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 16:12:35'),(65,'smsgate','09457093787','Hi yansoi! We received your order for Longsleeve Shirt Sublimation. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 16:25:18'),(66,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Processing. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:25:32'),(67,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:25:35'),(68,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is ready for pickup. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:25:40'),(69,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation (Design 1 - Upper Jersey Only) is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 16:25:59'),(70,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation is now Production. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:29:17'),(71,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation is ready for pickup. Remaining balance: Γé▒4,500.00. - Zian\'s PrintShop','failed',NULL,'','2026-09-04 16:29:28'),(72,'smsgate','09457093787','Hello yansoi! Your order for Longsleeve Shirt Sublimation is completed. Thank you for choosing Zian\'s PrintShop! ≡ƒºí','failed',NULL,'','2026-09-04 16:29:33');
/*!40000 ALTER TABLE `sms_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `support_ticket`
--

DROP TABLE IF EXISTS `support_ticket`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `support_ticket` (
  `ticket_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `order_id` int(11) DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`ticket_id`),
  KEY `customer_id` (`customer_id`),
  KEY `order_id` (`order_id`),
  CONSTRAINT `support_ticket_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `support_ticket_ibfk_2` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `support_ticket`
--

LOCK TABLES `support_ticket` WRITE;
/*!40000 ALTER TABLE `support_ticket` DISABLE KEYS */;
/*!40000 ALTER TABLE `support_ticket` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `system_info`
--

DROP TABLE IF EXISTS `system_info`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `system_info` (
  `id` int(30) NOT NULL AUTO_INCREMENT,
  `meta_field` varchar(100) NOT NULL,
  `meta_value` text NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_field` (`meta_field`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `system_info`
--

LOCK TABLES `system_info` WRITE;
/*!40000 ALTER TABLE `system_info` DISABLE KEYS */;
/*!40000 ALTER TABLE `system_info` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-09-05  9:46:53
