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
-- Table structure for table `customer_satisfaction_surveys`
--

DROP TABLE IF EXISTS `customer_satisfaction_surveys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer_satisfaction_surveys` (
  `survey_id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `client_type` varchar(80) DEFAULT NULL,
  `sex` varchar(20) DEFAULT NULL,
  `age` tinyint(3) unsigned DEFAULT NULL,
  `region_of_residence` varchar(100) DEFAULT NULL,
  `service_availed` varchar(255) DEFAULT NULL,
  `cc1` tinyint(3) unsigned DEFAULT NULL,
  `cc2` tinyint(3) unsigned DEFAULT NULL,
  `cc3` tinyint(3) unsigned DEFAULT NULL,
  `sqd0` tinyint(3) unsigned DEFAULT NULL,
  `sqd1` tinyint(3) unsigned DEFAULT NULL,
  `sqd2` tinyint(3) unsigned DEFAULT NULL,
  `sqd3` tinyint(3) unsigned DEFAULT NULL,
  `sqd4` tinyint(3) unsigned DEFAULT NULL,
  `sqd6` tinyint(3) unsigned DEFAULT NULL,
  `sqd7` tinyint(3) unsigned DEFAULT NULL,
  `sqd8` tinyint(3) unsigned DEFAULT NULL,
  `rating` tinyint(1) NOT NULL,
  `service_speed` tinyint(1) NOT NULL,
  `staff_courtesy` tinyint(1) NOT NULL,
  `feedback` text DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`survey_id`),
  UNIQUE KEY `request_id` (`request_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_satisfaction_surveys`
--

LOCK TABLES `customer_satisfaction_surveys` WRITE;
/*!40000 ALTER TABLE `customer_satisfaction_surveys` DISABLE KEYS */;
INSERT INTO `customer_satisfaction_surveys` VALUES (12,65,4,'Student','Male',22,'Region II (Cagayan Valley)','Enrollment of Freshmen',2,1,1,1,2,2,1,2,1,2,2,5,4,4,'N/A',NULL,'2026-08-24 07:21:40'),(13,66,4,'Student','Male',22,'Region II (Cagayan Valley)','Completion of Incomplete Grades',1,2,1,1,2,2,1,1,2,1,2,5,4,5,'N/A',NULL,'2026-08-26 10:47:50');
/*!40000 ALTER TABLE `customer_satisfaction_surveys` ENABLE KEYS */;
UNLOCK TABLES;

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
  PRIMARY KEY (`log_id`),
  KEY `request_id` (`request_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `logbook_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `logbook_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `logbook`
--

LOCK TABLES `logbook` WRITE;
/*!40000 ALTER TABLE `logbook` DISABLE KEYS */;
INSERT INTO `logbook` VALUES (4,73,37,'2026-10-27 12:54:24','2026-10-27 04:54:24','TUMANENG, CRIS CHANLEY UGOT','student','Student ID with photo','Student confirmed receipt after staff identity verification. Staff confirms that the student explicitly acknowledged receiving the listed document. Staff also verified representative authorization documents.','saved','storage/private/signatures/0f9eb3ca2b1246eac18ed09d3056ddabc91d8ec3639472a5.png','SDF-2026-000073','2026-10-27 12:54:24',1);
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
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notifications`
--

LOCK TABLES `notifications` WRITE;
/*!40000 ALTER TABLE `notifications` DISABLE KEYS */;
INSERT INTO `notifications` VALUES (6,37,'Document request Ready for Release','Your Enrollment Form (1 copy), Grade Sheet (1 copy) request is now Ready for Release.','document_status',73,0,'2026-10-27 04:22:48'),(7,37,'Document request Released','Your Enrollment Form (1 copy), Grade Sheet (1 copy) request is now Released.','document_status',73,0,'2026-10-27 04:54:24');
/*!40000 ALTER TABLE `notifications` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `release_audit_logs`
--

DROP TABLE IF EXISTS `release_audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `release_audit_logs` (
  `audit_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` int(11) DEFAULT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `action` varchar(60) NOT NULL,
  `details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`audit_id`),
  KEY `request_created` (`request_id`,`created_at`),
  KEY `actor_created` (`actor_user_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `release_audit_logs`
--

LOCK TABLES `release_audit_logs` WRITE;
/*!40000 ALTER TABLE `release_audit_logs` DISABLE KEYS */;
INSERT INTO `release_audit_logs` VALUES (1,NULL,37,'saved_signature_updated','Student uploaded or replaced their saved signature.','2026-10-26 12:18:57'),(2,NULL,37,'saved_signature_removed','Student removed their current saved signature.','2026-10-26 12:20:17'),(3,NULL,37,'saved_signature_updated','Student uploaded or replaced their saved signature.','2026-10-26 12:25:02'),(4,NULL,37,'saved_signature_updated','Student uploaded or replaced their saved signature.','2026-10-26 12:25:50'),(5,NULL,37,'saved_signature_removed','Student removed their current saved signature.','2026-10-26 13:01:30'),(6,NULL,37,'saved_signature_updated','Student uploaded or replaced their saved signature.','2026-10-26 13:16:32'),(9,NULL,37,'saved_signature_removed','Student removed their current saved signature.','2026-10-27 04:34:48'),(10,NULL,37,'saved_signature_updated','Student drew or replaced their saved signature in Profile.','2026-10-27 04:35:47'),(11,NULL,37,'saved_signature_updated','Student drew or replaced their saved signature in Profile.','2026-10-27 04:35:48'),(12,73,1,'release_acknowledged','{\"reference_number\":\"SDF-2026-000073\",\"recipient_name\":\"TUMANENG, CRIS CHANLEY UGOT\",\"recipient_type\":\"student\",\"verification_method\":\"Student ID with photo\",\"representative_authorization_verified\":true,\"signature_source\":\"saved\",\"acknowledgement_text\":\"Student confirmed receipt after staff identity verification. Staff confirms that the student explicitly acknowledged receiving the listed document. Staff also verified representative authorization documents.\"}','2026-10-27 04:54:24');
/*!40000 ALTER TABLE `release_audit_logs` ENABLE KEYS */;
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
  PRIMARY KEY (`request_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `requests_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=74 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `requests`
--

LOCK TABLES `requests` WRITE;
/*!40000 ALTER TABLE `requests` DISABLE KEYS */;
INSERT INTO `requests` VALUES (73,37,'Enrollment Form (1 copy), Grade Sheet (1 copy)','AY: 2026-2027 | Sem: 1st Semester | Purpose: Scholarship',NULL,'AR-20261027-120221-B7F2','[\"uploads/receipts/DEVELOPING-A-BUSINESS-PLAN.pdf\"]',2,'2026-10-29 09:00:00',20.00,'Released','2026-10-27 04:02:21','2026-10-29 09:00:00','Pending',NULL,'2026-10-29 09:00:00','2026-10-27 13:43:15','2026-10-29',NULL);
/*!40000 ALTER TABLE `requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sms_logs`
--

DROP TABLE IF EXISTS `sms_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sms_logs` (
  `sms_log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` varchar(50) NOT NULL,
  `mobile_number` varchar(20) NOT NULL DEFAULT '',
  `message` text NOT NULL,
  `status` enum('sent','queued','failed','skipped') NOT NULL,
  `provider_message_id` varchar(100) DEFAULT NULL,
  `provider_response` mediumtext DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`sms_log_id`),
  KEY `idx_sms_logs_student_id` (`student_id`),
  KEY `idx_sms_logs_status` (`status`),
  KEY `idx_sms_logs_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=23 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sms_logs`
--

LOCK TABLES `sms_logs` WRITE;
/*!40000 ALTER TABLE `sms_logs` DISABLE KEYS */;
INSERT INTO `sms_logs` VALUES (1,'07-12345','','Hello, Student! Your StudentDocuFlow account has been created. Your username and initial password are your Student ID. For your safety, change your password after logging in.','skipped',NULL,'','No mobile number provided.','2026-10-26 06:54:30'),(2,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and initial password are your Student ID. For your safety, change your password after logging in.','queued','6adf13cea4996b8ebf0b8bcc','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13cea4996b8ebf0b8bcc\",\"recipientCount\":1}}','','2026-10-26 06:54:30'),(3,'07-12345','','Hello, Student! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','skipped',NULL,'','No mobile number provided.','2026-10-26 07:04:25'),(4,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13d0a4996b8ebf0b8d5e','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13d0a4996b8ebf0b8d5e\",\"recipientCount\":1}}','','2026-10-26 07:04:25'),(5,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13d3a4996b8ebf0b8f1d','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13d3a4996b8ebf0b8f1d\",\"recipientCount\":1}}','','2026-10-26 07:18:30'),(6,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13d5a4996b8ebf0b9154','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13d5a4996b8ebf0b9154\",\"recipientCount\":1}}','','2026-10-26 07:25:07'),(7,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13d8a4996b8ebf0b9443','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13d8a4996b8ebf0b9443\",\"recipientCount\":1}}','','2026-10-26 07:28:45'),(8,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13dba4996b8ebf0b9691','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13dba4996b8ebf0b9691\",\"recipientCount\":1}}','','2026-10-26 07:36:09'),(9,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13dda4996b8ebf0b9937','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13dda4996b8ebf0b9937\",\"recipientCount\":1}}','','2026-10-26 07:49:57'),(10,'23-30193','639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13e0a4996b8ebf0b9b3f','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13e0a4996b8ebf0b9b3f\",\"recipientCount\":1}}','','2026-10-26 07:57:55'),(11,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13e2a4996b8ebf0b9ccb','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13e2a4996b8ebf0b9ccb\",\"recipientCount\":1}}','','2026-10-26 08:34:27'),(12,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13e5a4996b8ebf0b9eb2','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13e5a4996b8ebf0b9eb2\",\"recipientCount\":1}}','','2026-10-26 08:38:44'),(13,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf13e7a4996b8ebf0ba0c5','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf13e7a4996b8ebf0ba0c5\",\"recipientCount\":1}}','','2026-10-26 08:42:17'),(14,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf1425a4996b8ebf0bc6aa','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf1425a4996b8ebf0bc6aa\",\"recipientCount\":1}}','','2026-10-26 08:49:41'),(15,'23-30193','09982303606','Hello, %s! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf2523a4996b8ebf225399','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf2523a4996b8ebf225399\",\"recipientCount\":1}}','','2026-10-26 08:57:11'),(16,'23-30193','09982303606','Hello, %s! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf2526a4996b8ebf225a1c','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf2526a4996b8ebf225a1c\",\"recipientCount\":1}}','','2026-10-26 09:36:32'),(17,'23-30193','09982303606','Hello, %s! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf2528a4996b8ebf226194','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf2528a4996b8ebf226194\",\"recipientCount\":1}}','','2026-10-26 09:38:42'),(18,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf259ca4996b8ebf233456','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf259ca4996b8ebf233456\",\"recipientCount\":1}}','','2026-10-26 10:04:12'),(19,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','failed',NULL,'','Resolving timed out after 5005 milliseconds','2026-10-26 10:14:57'),(20,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf290ba4996b8ebf27115a','{\"data\":{\"success\":true,\"message\":\"SMS added to queue for processing\",\"smsBatchId\":\"6adf290ba4996b8ebf27115a\",\"recipientCount\":1}}','','2026-10-26 10:18:51'),(21,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf2b84a4996b8ebf293c88','{\"meta\":{\"page\":1,\"limit\":10,\"total\":1,\"totalPages\":1,\"nextCursor\":null,\"hasMore\":false},\"data\":[{\"_id\":\"6adf2b84a4996b8ebf293c93\",\"user\":\"6adf0aada4996b8ebf03c9dc\",\"device\":{\"_id\":\"6adf0c3fa4996b8ebf056eb6\",\"enabled\":true,\"brand\":\"Redmi\",\"model\":\"23129RAA4G\",\"name\":\"Redmi 23129RAA4G\",\"buildId\":\"AQ3A.240829.003\"},\"smsBatch\":\"6adf2b84a4996b8ebf293c88\",\"message\":\"Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.\",\"encrypted\":false,\"type\":\"SENT\",\"recipient\":\"+639982303606\",\"requestedAt\":\"2026-10-26T10:29:24.430Z\",\"status\":\"dispatched\",\"createdAt\":\"2026-10-26T10:29:24.430Z\",\"updatedAt\":\"2026-10-26T10:29:24.990Z\",\"__v\":0,\"dispatchAttempts\":1,\"dispatchedAt\":\"2026-10-26T10:29:24.990Z\",\"direction\":\"sent\"}]}','TextBee has not confirmed the SMS as sent yet (status: dispatched). Check that the admin gateway phone is online, has cellular signal and SMS credit, and that TextBee is allowed to send SMS.','2026-10-26 10:29:26'),(22,'23-30193','+639982303606','Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.','queued','6adf2efca4996b8ebf2c6553','{\"meta\":{\"page\":1,\"limit\":10,\"total\":1,\"totalPages\":1,\"nextCursor\":null,\"hasMore\":false},\"data\":[{\"_id\":\"6adf2efda4996b8ebf2c6564\",\"user\":\"6adf0aada4996b8ebf03c9dc\",\"device\":{\"_id\":\"6adf0c3fa4996b8ebf056eb6\",\"enabled\":true,\"brand\":\"Redmi\",\"model\":\"23129RAA4G\",\"name\":\"Redmi 23129RAA4G\",\"buildId\":\"AQ3A.240829.003\"},\"smsBatch\":\"6adf2efca4996b8ebf2c6553\",\"message\":\"Hello, Cris! Your StudentDocuFlow account has been created. Your username and password are your Student ID. If you want to change your password, please change it for your safety.\",\"encrypted\":false,\"type\":\"SENT\",\"recipient\":\"+639982303606\",\"requestedAt\":\"2026-10-26T10:44:13.029Z\",\"status\":\"dispatched\",\"createdAt\":\"2026-10-26T10:44:13.032Z\",\"updatedAt\":\"2026-10-26T10:44:13.783Z\",\"__v\":0,\"dispatchAttempts\":1,\"dispatchedAt\":\"2026-10-26T10:44:13.783Z\",\"direction\":\"sent\"}]}','TextBee has not confirmed the SMS as sent yet (status: dispatched). No TEXTBEE_DEVICE_ID is configured, so TextBee chose its default gateway, which may not be the admin phone. Check that the selected admin gateway phone is online, has cellular signal and SMS credit, and that TextBee is allowed to send SMS.','2026-10-26 10:44:22');
/*!40000 ALTER TABLE `sms_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `student_signatures`
--

DROP TABLE IF EXISTS `student_signatures`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `student_signatures` (
  `signature_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `mime_type` varchar(40) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`signature_id`),
  UNIQUE KEY `user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `student_signatures`
--

LOCK TABLES `student_signatures` WRITE;
/*!40000 ALTER TABLE `student_signatures` DISABLE KEYS */;
/*!40000 ALTER TABLE `student_signatures` ENABLE KEYS */;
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
) ENGINE=InnoDB AUTO_INCREMENT=80 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `transactions`
--

LOCK TABLES `transactions` WRITE;
/*!40000 ALTER TABLE `transactions` DISABLE KEYS */;
INSERT INTO `transactions` VALUES (79,73,'TUMANENG, CRIS CHANLEY UGOT','Enrollment Form (1 copy), Grade Sheet (1 copy)','2026-10-29 09:00:00','2026-10-29 09:00:00','2026-10-27 13:43:15',20.00,'Paid','[\"uploads/receipts/DEVELOPING-A-BUSINESS-PLAN.pdf\"]','Paid','2026-10-27 04:02:21');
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
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=38 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'Crischanley U. Tumaneng','kwengtumaneng19@gmail.com','$2y$10$dYKPanVziBYn4X58gVuLxuZw/KfZq2PCg.qEKzGZxpm98FXeCgXl2','','','',NULL,'09555239616','',NULL,'admin','2026-02-28 02:25:22'),(8,'Puli,Rizza Mae Siguid','rizzapuli@gmail.com','a89ba28f95cb0e110c6bf2b50902ea87','23-31000','Bachelor of Science in Information Technology','4th Year',NULL,'09610189385',NULL,'female','student','2026-07-29 02:39:22'),(10,'MACUGAY,RYAN JAMES MAXIMO','ryanjamesmacugay4@gmail.com','506c7a01e1d6081cb1b7401800a5fb8e','23-30489','Bachelor of Science in Information Technology','4th Year',NULL,'09930829519',NULL,'male','student','2026-07-29 03:15:48'),(13,'Cruz, Juan Dela','juan@gmail.com','68a9c906146fe4e8fab7f3f528d70810','23-54321','Bachelor of Science in Information Technology','3rd Year',NULL,'09123456890','','male','student','2026-07-30 12:54:51'),(37,'TUMANENG, CRIS CHANLEY UGOT','cristumaneng@gmail.com','$2y$10$ZTUZF1vwuszQalkCySLZ7.k.jmqexRAtyHEZydQW65QMFCVWEigNG','23-30193','Bachelor of Science in Information Technology','4th Year',NULL,'09982303606',NULL,'male','student','2026-10-26 10:44:11');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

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

-- Dump completed on 2026-10-29  9:11:23
