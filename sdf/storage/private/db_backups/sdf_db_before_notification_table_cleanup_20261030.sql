-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: sdf_db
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
-- Table structure for table `logbook`
--

DROP TABLE IF EXISTS `logbook`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `logbook` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `release_date` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `recipient_name` varchar(150) DEFAULT NULL,
  `recipient_type` enum('student','representative') DEFAULT NULL,
  `verification_method` varchar(80) DEFAULT NULL,
  `acknowledgement_text` text DEFAULT NULL,
  `signature_source` enum('saved','fresh','uploaded') DEFAULT NULL,
  `signature_path` varchar(255) DEFAULT NULL,
  `reference_number` varchar(40) DEFAULT NULL,
  `acknowledged_at` datetime DEFAULT NULL,
  `staff_user_id` int(11) DEFAULT NULL,
  `audit_log` longtext DEFAULT NULL,
  PRIMARY KEY (`log_id`),
  KEY `request_id` (`request_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `logbook_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `logbook_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `logbook`
--

LOCK TABLES `logbook` WRITE;
/*!40000 ALTER TABLE `logbook` DISABLE KEYS */;
INSERT INTO `logbook` VALUES (9,87,38,'2026-10-29 21:03:26','2026-10-29 13:03:26','TUMANENG, CRIS CHANLEY UGOT','student','Student ID with photo','Staff recorded the release after identity verification using Student ID with photo. Staff also verified representative authorization documents.','saved','storage/private/signatures/fe1d1e80cb56aac2d0d5f05a6988eba76f04cc7dcec9493b.png','SDF-2026-000087','2026-10-29 21:03:26',1,'[{\"actor_user_id\": 1, \"action\": \"release_acknowledged\", \"details\": \"{\\\"reference_number\\\":\\\"SDF-2026-000087\\\",\\\"recipient_name\\\":\\\"TUMANENG, CRIS CHANLEY UGOT\\\",\\\"recipient_type\\\":\\\"student\\\",\\\"verification_method\\\":\\\"Student ID with photo\\\",\\\"representative_authorization_verified\\\":true,\\\"recipient_acknowledged\\\":false,\\\"signature_source\\\":\\\"saved\\\",\\\"acknowledgement_text\\\":\\\"Staff recorded the release after identity verification using Student ID with photo. Staff also verified representative authorization documents.\\\"}\", \"created_at\": \"2026-10-29 21:03:26\"}]');
/*!40000 ALTER TABLE `logbook` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
  `notification_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(160) NOT NULL,
  `message` text NOT NULL,
  `type` varchar(40) NOT NULL DEFAULT 'general',
  `request_id` int(11) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`notification_id`),
  KEY `user_unread_created` (`user_id`,`is_read`,`created_at`),
  KEY `request_id` (`request_id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notifications`
--

LOCK TABLES `notifications` WRITE;
/*!40000 ALTER TABLE `notifications` DISABLE KEYS */;
INSERT INTO `notifications` VALUES (11,38,'Ready for Release: Complete the CSM Survey','Good news! Your Enrollment Form (1 copy) request is now Ready for Release. Please prepare the necessary requirements before claiming your document. Bring your Student ID or a valid government-issued ID for identification. Before claiming your document, complete the Client Satisfaction Measurement (CSM) Survey using the QR code on your dashboard. Please follow the Registrar\'s instructions for a smooth document release process. Thank you for using StudentDocuFlow!','document_status',87,1,'2026-10-29 12:46:17'),(12,38,'Document Successfully Released','Congratulations! Your Enrollment Form (1 copy) has been successfully Released. Your document has been processed and released by the Registrar\'s Office. We hope everything goes smoothly with your next steps! Thank you for using StudentDocuFlow. We appreciate your trust in our service!','document_status',87,1,'2026-10-29 13:03:26'),(13,38,'Document Request Pending','Your Grade Sheet (1 copy), Enrollment Form (1 copy) request has been submitted and is pending review by the Registrar\'s Office. Monitor your account for status updates and any instructions.','document_status',88,1,'2026-10-29 13:04:53');
/*!40000 ALTER TABLE `notifications` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `requests`
--

DROP TABLE IF EXISTS `requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `requests` (
  `request_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `document` varchar(150) NOT NULL,
  `purpose` text DEFAULT NULL,
  `school_last_attended` varchar(255) DEFAULT NULL,
  `receipt_no` varchar(40) DEFAULT NULL,
  `receipt` text DEFAULT NULL,
  `processing_days` int(11) DEFAULT NULL,
  `expected_release_at` datetime DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT 0.00,
  `status` enum('Pending','On-Hold','Ready for Release','Released') DEFAULT 'Pending',
  `request_date` timestamp NOT NULL DEFAULT current_timestamp(),
  `release_date` datetime DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  `ready_at` datetime DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `payment_proof` varchar(255) DEFAULT NULL,
  `audit_log` longtext DEFAULT NULL,
  PRIMARY KEY (`request_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `requests_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=89 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `requests`
--

LOCK TABLES `requests` WRITE;
/*!40000 ALTER TABLE `requests` DISABLE KEYS */;
INSERT INTO `requests` VALUES (87,38,'Enrollment Form (1 copy)','AY: 2025-2026 | Sem: 1st Semester | Purpose: Scholarship',NULL,'AR-20261029-204541-874F',NULL,2,'2026-11-02 09:00:00',0.00,'Released','2026-10-29 12:45:41','2026-11-02 09:00:00','Pending',NULL,'2026-11-02 09:00:00','2026-10-29 21:03:26','2026-11-02',NULL,NULL),(88,38,'Grade Sheet (1 copy), Enrollment Form (1 copy)','AY: 2025-2026 | Sem: 2nd Semester | Purpose: Scholarship',NULL,'AR-20261029-210453-78A0',NULL,2,'2026-11-02 09:00:00',20.00,'Pending','2026-10-29 13:04:53',NULL,'Pending','2026-10-29 21:06:01',NULL,NULL,'2026-11-02',NULL,NULL);
/*!40000 ALTER TABLE `requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sms_notifications`
--

DROP TABLE IF EXISTS `sms_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sms_notifications` (
  `notification_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `recipient` varchar(20) NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'queued',
  `provider_message_id` varchar(100) DEFAULT NULL,
  `error_message` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`notification_id`),
  UNIQUE KEY `uq_sms_notifications_request` (`request_id`),
  CONSTRAINT `fk_sms_notifications_request` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sms_notifications`
--

LOCK TABLES `sms_notifications` WRITE;
/*!40000 ALTER TABLE `sms_notifications` DISABLE KEYS */;
/*!40000 ALTER TABLE `sms_notifications` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `transactions`
--

DROP TABLE IF EXISTS `transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `transactions` (
  `transaction_id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `document` text DEFAULT NULL,
  `payment_date` datetime DEFAULT NULL,
  `ready_at` datetime DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `status` enum('Pending','Paid','Verified') NOT NULL DEFAULT 'Pending',
  `receipt` text DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`transaction_id`),
  UNIQUE KEY `request_id` (`request_id`),
  KEY `transactions_ibfk_1` (`request_id`),
  CONSTRAINT `transactions_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=93 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `transactions`
--

LOCK TABLES `transactions` WRITE;
/*!40000 ALTER TABLE `transactions` DISABLE KEYS */;
INSERT INTO `transactions` VALUES (91,87,'TUMANENG, CRIS CHANLEY UGOT','Enrollment Form (1 copy)','2026-11-02 09:00:00','2026-11-02 09:00:00','2026-10-29 21:03:26',0.00,'Paid',NULL,'Paid','2026-10-29 12:45:41'),(92,88,'TUMANENG, CRIS CHANLEY UGOT','Grade Sheet (1 copy), Enrollment Form (1 copy)',NULL,NULL,NULL,20.00,'Pending',NULL,'Pending','2026-10-29 13:04:53');
/*!40000 ALTER TABLE `transactions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `user_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `student_id` varchar(50) DEFAULT NULL,
  `course` varchar(100) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `school_last_attended` varchar(255) DEFAULT NULL,
  `contact_number` varchar(20) NOT NULL,
  `fb_name` varchar(100) DEFAULT NULL,
  `gender` varchar(10) DEFAULT NULL,
  `user_type` enum('admin','student') NOT NULL DEFAULT 'student',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `signature_path` varchar(255) DEFAULT NULL,
  `signature_mime_type` varchar(40) DEFAULT NULL,
  `signature_updated_at` datetime DEFAULT NULL,
  `signature_audit_log` longtext DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'Crischanley U. Tumaneng','kwengtumaneng19@gmail.com','$2y$10$dYKPanVziBYn4X58gVuLxuZw/KfZq2PCg.qEKzGZxpm98FXeCgXl2','','','',NULL,'09555239616','',NULL,'admin','2026-02-28 02:25:22',NULL,NULL,NULL,NULL),(8,'PULI,RIZZA MAE SIGUID','rizzapuli@gmail.com','a89ba28f95cb0e110c6bf2b50902ea87','23-31000','Bachelor of Science in Information Technology','4th Year',NULL,'09610189385',NULL,'female','student','2026-07-29 02:39:22',NULL,NULL,NULL,NULL),(10,'MACUGAY,RYAN JAMES MAXIMO','ryanjamesmacugay4@gmail.com','506c7a01e1d6081cb1b7401800a5fb8e','23-30489','Bachelor of Science in Information Technology','4th Year',NULL,'09930829519',NULL,'male','student','2026-07-29 03:15:48',NULL,NULL,NULL,NULL),(38,'TUMANENG, CRIS CHANLEY UGOT','cristumaneng@gmail.com','$2y$10$9refFvnosgKZQTa25dEy9.jWDaleXjLGb/ZelJIgpFDxsNPGlz4jG','23-30193','Bachelor of Science in Information Technology','4th Year',NULL,'09982303606',NULL,'male','student','2026-10-29 01:16:32',NULL,NULL,NULL,'[{\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student drew or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:18:28\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_removed\", \"details\": \"Student removed their current saved signature.\", \"created_at\": \"2026-10-29 09:18:50\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student drew or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:19:16\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:38:35\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_removed\", \"details\": \"Student removed their current saved signature.\", \"created_at\": \"2026-10-29 09:38:51\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:39:20\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 12:17:05\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature.\", \"created_at\": \"2026-10-29 13:14:29\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student created or replaced their saved signature by drawing it.\", \"created_at\": \"2026-10-29 20:50:43\"}]');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Dumping events for database 'sdf_db'
--

--
-- Dumping routines for database 'sdf_db'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-10-30  6:37:37
