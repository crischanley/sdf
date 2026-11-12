-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 02, 2026 at 11:39 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `sdf_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `logbook`
--

CREATE TABLE `logbook` (
  `log_id` int(11) NOT NULL,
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
  `audit_log` longtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `logbook`
--

INSERT INTO `logbook` (`log_id`, `request_id`, `user_id`, `release_date`, `created_at`, `recipient_name`, `recipient_type`, `verification_method`, `acknowledgement_text`, `signature_source`, `signature_path`, `reference_number`, `acknowledged_at`, `staff_user_id`, `audit_log`) VALUES
(10, 89, 38, '2026-11-02 13:09:12', '2026-11-02 05:09:12', 'TUMANENG, CRIS CHANLEY UGOT', 'student', 'Student ID with photo', 'Staff confirmed document release after verifying the recipient\'s identity using Student ID with photo, verifying representative authorization documents if applicable, handing the document to the intended recipient, and confirming the recipient explicitly acknowledged receipt.', 'saved', 'storage/private/signatures/75af6a561e574dbbc0d7640e4f94c1cd0fe69b9dea13877b.jpg', 'SDF-2026-000089', '2026-11-02 13:09:12', 1, '[{\"actor_user_id\": 1, \"action\": \"release_acknowledged\", \"details\": \"{\\\"reference_number\\\":\\\"SDF-2026-000089\\\",\\\"recipient_name\\\":\\\"TUMANENG, CRIS CHANLEY UGOT\\\",\\\"recipient_type\\\":\\\"student\\\",\\\"verification_method\\\":\\\"Student ID with photo\\\",\\\"recipient_identity_verified\\\":true,\\\"representative_authorization_verified\\\":false,\\\"document_handed_over\\\":false,\\\"recipient_acknowledged\\\":false,\\\"verification_confirmed\\\":true,\\\"signature_source\\\":\\\"saved\\\",\\\"acknowledgement_text\\\":\\\"Staff confirmed document release after verifying the recipient\'s identity using Student ID with photo, verifying representative authorization documents if applicable, handing the document to the intended recipient, and confirming the recipient explicitly acknowledged receipt.\\\"}\", \"created_at\": \"2026-11-02 13:09:12\"}]');

-- --------------------------------------------------------

--
-- Table structure for table `requests`
--

CREATE TABLE `requests` (
  `request_id` int(11) NOT NULL,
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
  `audit_log` longtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `requests`
--

INSERT INTO `requests` (`request_id`, `user_id`, `document`, `purpose`, `school_last_attended`, `receipt_no`, `receipt`, `processing_days`, `expected_release_at`, `amount`, `status`, `request_date`, `release_date`, `remarks`, `deleted_at`, `ready_at`, `released_at`, `due_date`, `payment_proof`, `audit_log`) VALUES
(89, 38, 'Enrollment Form (1 copy)', 'AY: 2026-2027 | Sem: 1st Semester | Purpose: Scholarship', NULL, 'AR-20261030-064057-DD69', NULL, 2, '2026-11-03 09:00:00', 0.00, 'Released', '2026-10-29 22:40:57', '2026-11-03 09:00:00', 'Pending', NULL, '2026-11-03 09:00:00', '2026-11-02 13:09:12', '2026-11-03', NULL, NULL),
(90, 38, 'Enrollment Form (1 copy)', 'AY: 2026-2027 | Sem: 1st Semester | Purpose: Scholarship', NULL, 'AR-20261102-183139-1687', NULL, 2, '2026-11-04 09:00:00', 30.00, 'Pending', '2026-11-02 10:31:39', NULL, 'Pending', NULL, NULL, NULL, '2026-11-04', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `transactions`
--

CREATE TABLE `transactions` (
  `transaction_id` int(11) NOT NULL,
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
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transactions`
--

INSERT INTO `transactions` (`transaction_id`, `request_id`, `name`, `document`, `payment_date`, `ready_at`, `released_at`, `amount`, `status`, `receipt`, `remarks`, `created_at`) VALUES
(93, 89, 'TUMANENG, CRIS CHANLEY UGOT', 'Enrollment Form (1 copy)', '2026-11-03 09:00:00', '2026-11-03 09:00:00', '2026-11-02 13:09:12', 0.00, 'Paid', NULL, 'Paid', '2026-10-29 22:40:57'),
(94, 90, 'TUMANENG, CRIS CHANLEY UGOT', 'Enrollment Form (1 copy)', NULL, NULL, NULL, 30.00, 'Pending', NULL, 'Pending', '2026-11-02 10:31:39');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_id` int(11) NOT NULL,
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
  `notification_log` longtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`user_id`, `name`, `email`, `password`, `student_id`, `course`, `year_level`, `school_last_attended`, `contact_number`, `fb_name`, `gender`, `user_type`, `created_at`, `signature_path`, `signature_mime_type`, `signature_updated_at`, `signature_audit_log`, `notification_log`) VALUES
(1, 'Crischanley U. Tumaneng', 'kwengtumaneng19@gmail.com', '$2y$10$dYKPanVziBYn4X58gVuLxuZw/KfZq2PCg.qEKzGZxpm98FXeCgXl2', '', '', '', NULL, '09555239616', '', NULL, 'admin', '2026-02-28 02:25:22', NULL, NULL, NULL, NULL, NULL),
(8, 'PULI,RIZZA MAE SIGUID', 'rizzapuli@gmail.com', 'a89ba28f95cb0e110c6bf2b50902ea87', '23-31000', 'Bachelor of Science in Information Technology', '4th Year', NULL, '09610189385', NULL, 'female', 'student', '2026-07-29 02:39:22', NULL, NULL, NULL, NULL, NULL),
(10, 'MACUGAY, RYAN JAMES MAXIMO', 'ryanjamesmacugay4@gmail.com', '506c7a01e1d6081cb1b7401800a5fb8e', '23-30489', 'Bachelor of Science in Information Technology', '4th Year', NULL, '09930829519', NULL, 'male', 'student', '2026-07-29 03:15:48', NULL, NULL, NULL, NULL, NULL),
(38, 'TUMANENG, CRIS CHANLEY UGOT', 'cristumaneng@gmail.com', '$2y$10$u625SYtHdEnVBjLSslobquUK18zWD1PV2E4NmW8NEWS5Ap7yI4igy', '23-30193', 'BSIT', '4th Year', NULL, '09982303606', NULL, 'male', 'student', '2026-10-29 01:16:32', NULL, NULL, NULL, '[{\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student drew or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:18:28\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_removed\", \"details\": \"Student removed their current saved signature.\", \"created_at\": \"2026-10-29 09:18:50\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student drew or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:19:16\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:38:35\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_removed\", \"details\": \"Student removed their current saved signature.\", \"created_at\": \"2026-10-29 09:38:51\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 09:39:20\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature in Profile.\", \"created_at\": \"2026-10-29 12:17:05\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature.\", \"created_at\": \"2026-10-29 13:14:29\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student created or replaced their saved signature by drawing it.\", \"created_at\": \"2026-10-29 20:50:43\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student uploaded or replaced their saved signature.\", \"created_at\": \"2026-11-02 13:08:23\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_updated\", \"details\": \"Student created or replaced their saved signature by drawing it.\", \"created_at\": \"2026-11-02 13:15:05\"}, {\"actor_user_id\": 38, \"action\": \"saved_signature_removed\", \"details\": \"Student removed their current saved signature.\", \"created_at\": \"2026-11-02 13:19:22\"}]', '[{\"notification_id\":\"8d4269f10d4937137e744a8c\",\"title\":\"Document Request Pending\",\"message\":\"Hello! Your Enrollment Form (1 copy) request has been successfully submitted and is currently Pending. The Registrar\'s Office will review your request. Please monitor your StudentDocuFlow account for status updates and any additional instructions.\",\"type\":\"document_status\",\"request_id\":90,\"is_read\":1,\"created_at\":\"2026-11-02 18:31:39\"},{\"notification_id\":\"e2840effcce05a8c0add579f\",\"title\":\"Document Successfully Released\",\"message\":\"Congratulations! Your Enrollment Form (1 copy) has been successfully Released by the Registrar\'s Office. Please follow any collection or completion instructions provided by the Registrar. We hope everything goes smoothly with your next steps.\",\"type\":\"document_status\",\"request_id\":89,\"is_read\":1,\"created_at\":\"2026-11-02 13:09:12\"}]');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `logbook`
--
ALTER TABLE `logbook`
  ADD PRIMARY KEY (`log_id`),
  ADD KEY `request_id` (`request_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `requests`
--
ALTER TABLE `requests`
  ADD PRIMARY KEY (`request_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `transactions`
--
ALTER TABLE `transactions`
  ADD PRIMARY KEY (`transaction_id`),
  ADD UNIQUE KEY `request_id` (`request_id`),
  ADD KEY `transactions_ibfk_1` (`request_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `logbook`
--
ALTER TABLE `logbook`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `requests`
--
ALTER TABLE `requests`
  MODIFY `request_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=91;

--
-- AUTO_INCREMENT for table `transactions`
--
ALTER TABLE `transactions`
  MODIFY `transaction_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=95;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=39;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `logbook`
--
ALTER TABLE `logbook`
  ADD CONSTRAINT `logbook_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `logbook_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `requests`
--
ALTER TABLE `requests`
  ADD CONSTRAINT `requests_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `transactions`
--
ALTER TABLE `transactions`
  ADD CONSTRAINT `transactions_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`request_id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
