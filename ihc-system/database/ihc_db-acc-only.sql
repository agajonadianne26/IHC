-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 07, 2026 at 04:35 AM
-- Server version: 10.11.19-MariaDB
-- PHP Version: 8.5.13

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `ihc`
-- Schema-only dump with account records in `officers` only.
--

-- --------------------------------------------------------

--
-- Table structure for table `additional_charges`
--

CREATE TABLE `additional_charges` (
  `id` int(10) UNSIGNED NOT NULL,
  `contract_id` int(11) NOT NULL,
  `charge_type` varchar(100) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `amount_paid` decimal(15,2) NOT NULL DEFAULT 0.00,
  `charge_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'PENDING',
  `or_number` varchar(100) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `additional_equity_payments`
--

CREATE TABLE `additional_equity_payments` (
  `id` int(10) UNSIGNED NOT NULL,
  `contract_id` int(11) NOT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `installment_no` int(11) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `amount_due` decimal(15,2) NOT NULL DEFAULT 0.00,
  `amount_paid` decimal(15,2) NOT NULL DEFAULT 0.00,
  `payment_date` date DEFAULT NULL,
  `or_number` varchar(100) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'UNPAID',
  `remarks` text DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL,
  `action` varchar(80) NOT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `holding_fee_id` int(11) DEFAULT NULL,
  `reservation_fee_id` int(11) DEFAULT NULL,
  `property_unit_id` int(11) DEFAULT NULL,
  `from_status` varchar(30) DEFAULT NULL,
  `to_status` varchar(30) DEFAULT NULL,
  `actor_id` varchar(100) DEFAULT NULL,
  `actor_name` varchar(255) DEFAULT NULL,
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `bank_rates`
--

CREATE TABLE `bank_rates` (
  `id` int(11) NOT NULL,
  `bank_name` varchar(120) NOT NULL,
  `annual_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `display_label` varchar(255) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `business_rules`
--

CREATE TABLE `business_rules` (
  `rule_key` varchar(80) NOT NULL,
  `rule_value` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `client_accounts`
--

CREATE TABLE `client_accounts` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `full_name` varchar(255) NOT NULL,
  `cellphone_number` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `contracts`
--

CREATE TABLE `contracts` (
  `id` int(11) NOT NULL,
  `client_name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `cellphone_number` varchar(50) NOT NULL,
  `total_contract_price` decimal(15,2) NOT NULL,
  `downpayment` decimal(15,2) NOT NULL,
  `installment_terms` int(11) NOT NULL,
  `start_date` date NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `property_address` varchar(500) DEFAULT NULL,
  `officer_id` varchar(100) DEFAULT NULL,
  `dp_mode` varchar(10) DEFAULT NULL,
  `dp_terms` int(11) DEFAULT NULL,
  `bank_name` varchar(120) DEFAULT NULL,
  `annual_interest_rate` decimal(5,2) DEFAULT NULL,
  `discount_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `loanable_amount` decimal(15,2) DEFAULT NULL,
  `approved_loan_amount` decimal(15,2) DEFAULT NULL,
  `early_move_in_amount` decimal(15,2) DEFAULT NULL,
  `project_name` varchar(255) DEFAULT NULL,
  `project_phase` varchar(120) DEFAULT NULL,
  `block_no` varchar(50) DEFAULT NULL,
  `lot_no` varchar(50) DEFAULT NULL,
  `model_type` varchar(120) DEFAULT NULL,
  `lot_area` varchar(100) DEFAULT NULL,
  `floor_area` varchar(100) DEFAULT NULL,
  `client_address` varchar(500) DEFAULT NULL,
  `equity_monthly_rate` decimal(7,4) DEFAULT NULL,
  `equity_penalty_rate` decimal(7,4) DEFAULT NULL,
  `loan_term_years` decimal(8,2) DEFAULT NULL,
  `is_legacy` tinyint(1) NOT NULL DEFAULT 0,
  `needs_completion` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_code` varchar(30) DEFAULT NULL,
  `buyer_code` varchar(30) DEFAULT NULL,
  `company` varchar(20) DEFAULT NULL,
  `branch` varchar(60) DEFAULT NULL,
  `financing_type` varchar(60) DEFAULT NULL,
  `receivable_status` varchar(60) DEFAULT NULL,
  `collection_type` varchar(60) DEFAULT NULL,
  `sales_officer` varchar(100) DEFAULT NULL,
  `rs_date` date DEFAULT NULL,
  `pdc` varchar(20) DEFAULT NULL,
  `account_status` varchar(100) DEFAULT NULL,
  `account_remarks` varchar(255) DEFAULT NULL,
  `monthly_amortization` decimal(15,2) DEFAULT NULL,
  `opening_balance` decimal(15,2) DEFAULT NULL,
  `opening_balance_as_of` date DEFAULT NULL,
  `legacy_data` longtext DEFAULT NULL,
  `imported_at` datetime DEFAULT NULL,
  `imported_by` varchar(100) DEFAULT NULL,
  `import_batch_id` int(11) DEFAULT NULL,
  `needs_monthly` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_projection` longtext DEFAULT NULL,
  `account_class` varchar(12) DEFAULT NULL,
  `account_class_remarks` varchar(255) DEFAULT NULL,
  `account_class_source` varchar(20) DEFAULT NULL,
  `account_class_at` datetime DEFAULT NULL,
  `account_class_by` varchar(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `holding_fees`
--

CREATE TABLE `holding_fees` (
  `id` int(11) NOT NULL,
  `officer_id` varchar(100) DEFAULT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `client_id` int(11) DEFAULT NULL,
  `property_unit_id` int(11) DEFAULT NULL,
  `client_name` varchar(255) NOT NULL,
  `property_address` varchar(500) NOT NULL DEFAULT '',
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `payment_method` varchar(100) NOT NULL,
  `payment_date` date NOT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `or_number` varchar(100) DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `status` enum('PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
  `payment_mode` varchar(20) DEFAULT NULL,
  `proof_name` varchar(255) DEFAULT NULL,
  `processed_by` varchar(100) DEFAULT NULL,
  `converted_to_reservation_id` int(11) DEFAULT NULL,
  `proof_data_url` mediumtext DEFAULT NULL,
  `proof_is_image` tinyint(1) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `proof_path` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `prospect_client_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `import_batches`
--

CREATE TABLE `import_batches` (
  `id` int(11) NOT NULL,
  `officer_id` varchar(100) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'FOR_VERIFICATION',
  `file_name` varchar(255) DEFAULT NULL,
  `cutoff_label` varchar(40) DEFAULT NULL,
  `as_of` date DEFAULT NULL,
  `contracts_count` int(11) NOT NULL DEFAULT 0,
  `payments_count` int(11) NOT NULL DEFAULT 0,
  `total_balance` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_collected` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit_ids_created` text DEFAULT NULL,
  `unit_links` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `confirmed_at` datetime DEFAULT NULL,
  `undone_at` datetime DEFAULT NULL,
  `file_rows` int(11) DEFAULT NULL,
  `skipped_rows` longtext DEFAULT NULL,
  `already_rows` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `legacy_month_snapshots`
--

CREATE TABLE `legacy_month_snapshots` (
  `id` int(11) NOT NULL,
  `officer_id` varchar(100) NOT NULL,
  `month` char(7) NOT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `legacy_code` varchar(50) DEFAULT NULL,
  `client_name` varchar(255) NOT NULL,
  `property` varchar(500) DEFAULT NULL,
  `account_status` varchar(100) DEFAULT NULL,
  `ar_balance` decimal(20,6) NOT NULL DEFAULT 0.000000,
  `actual_due` decimal(20,6) NOT NULL DEFAULT 0.000000,
  `arrears` decimal(20,6) NOT NULL DEFAULT 0.000000,
  `total_due` decimal(20,6) DEFAULT NULL,
  `collected` decimal(20,6) NOT NULL DEFAULT 0.000000,
  `due_date` date DEFAULT NULL,
  `pay_date` date DEFAULT NULL,
  `source_file` varchar(255) DEFAULT NULL,
  `row_no` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications_logs`
--

CREATE TABLE `notifications_logs` (
  `id` int(11) NOT NULL,
  `contract_id` varchar(50) NOT NULL,
  `client_email` varchar(255) NOT NULL,
  `channel` varchar(50) NOT NULL DEFAULT 'email',
  `reminder_type` varchar(30) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `status` enum('sent','failed','pending','') NOT NULL DEFAULT 'pending',
  `sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `error_message` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `officers`
--

CREATE TABLE `officers` (
  `id` int(11) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'clerk',
  `email` varchar(255) DEFAULT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `officer_code` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `officers`
--

INSERT INTO `officers` (`id`, `full_name`, `role`, `email`, `password_hash`, `must_change_password`, `officer_code`) VALUES
(1, 'Jeremy Cantalejo', 'admin', 'admin@ihc.com', '$2y$10$BL9dLew5Rpc5hX/HKk3l7O4/6iqVbAlm3J7ubMOYR4JwgjwIOfSBi', 0, NULL),
(5, 'Rea', 'inventory_admin', 'rea@ihc.com', '$2y$10$3UOBUc6oDGGOw9/3/5RzxOwOvLf6b.k/ticpokdx0gbjX94cQcwx2', 0, NULL),
(6, 'AJ', 'clerk', 'ajihc@imperial.com', '$2y$12$lTqm8wEpPuWuear8yj2vhuJjI8uxrjf1l/Sq7jfidJhc1I02V/S0S', 0, 'AJ'),
(7, 'CELLINI', 'clerk', 'celliniihc@imperial.com', '$2y$10$VbMoc2gVhLO58yjpYS7C/uuftrCJw7grsXWlZXYTixedp7vac2Isy', 0, 'CELLINI'),
(8, 'JOVEL', 'clerk', 'jovel@ihc.com', '$2y$12$42alEWX6nt6fSvkL4zdaaeMItvGOB8JtCSDOfsqeycpp3cIL7z9ie', 0, 'JOVEL'),
(9, 'SAM', 'clerk', 'sam@ihc.com', '$2y$10$hYaEZltjPlXPX3gb.8c5COtImxGMA9RHMTfocFikLMnuPFOofa8dq', 0, 'SAM'),
(10, 'GELO', 'clerk', 'gelo@ihc.com', '$2y$10$0RHEiam/KOd6kBl.fYa/s.wFHRG03MROw/HhUGoWbw5AEgzvWvmX6', 0, 'GELO'),
(11, 'CRISSA', 'clerk', 'crissa@ihc.com', '$2y$10$2oMGrWLj5mO7zGwFsJwtaOyJCGsVtOSk5yGK2NwBDHN3xBxLXk3kW', 0, 'CRISSA');

-- --------------------------------------------------------

--
-- Table structure for table `password_reset_requests`
--

CREATE TABLE `password_reset_requests` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `account_type` varchar(10) NOT NULL,
  `account_name` varchar(255) DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by` varchar(64) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payments`
--

CREATE TABLE `payments` (
  `id` int(11) NOT NULL,
  `contract_id` varchar(50) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` varchar(100) NOT NULL,
  `date_collected` date NOT NULL,
  `or_number` varchar(100) NOT NULL,
  `remarks` text DEFAULT NULL,
  `posted_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `check_number` varchar(100) DEFAULT NULL,
  `invoice_number` varchar(100) DEFAULT NULL,
  `installment_kind` varchar(20) DEFAULT NULL,
  `installment_no` int(11) DEFAULT NULL,
  `external_reference` varchar(100) DEFAULT NULL,
  `receipt_requested` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `payment_allocations`
--

CREATE TABLE `payment_allocations` (
  `id` int(10) UNSIGNED NOT NULL,
  `payment_id` int(11) NOT NULL,
  `contract_id` int(11) NOT NULL,
  `installment_kind` varchar(20) NOT NULL,
  `installment_no` int(11) DEFAULT NULL,
  `allocated_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `principal_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `interest_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `penalty_amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payment_or_counters`
--

CREATE TABLE `payment_or_counters` (
  `series_code` varchar(3) NOT NULL,
  `series_year` smallint(5) UNSIGNED NOT NULL,
  `last_number` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `property_units`
--

CREATE TABLE `property_units` (
  `id` int(11) NOT NULL,
  `project` varchar(255) DEFAULT NULL,
  `phase` varchar(120) DEFAULT NULL,
  `building` varchar(255) DEFAULT NULL,
  `unit_number` varchar(100) DEFAULT NULL,
  `model_type` varchar(120) DEFAULT NULL,
  `lot_area` varchar(100) DEFAULT NULL,
  `floor_area` varchar(100) DEFAULT NULL,
  `display_label` varchar(255) NOT NULL,
  `status` enum('AVAILABLE','ON HOLD','RESERVED','SOLD') NOT NULL DEFAULT 'AVAILABLE',
  `current_client_id` int(11) DEFAULT NULL,
  `current_contract_id` int(11) DEFAULT NULL,
  `current_holding_fee_id` int(11) DEFAULT NULL,
  `current_reservation_fee_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- --------------------------------------------------------

--
-- Table structure for table `prospect_clients`
--

CREATE TABLE `prospect_clients` (
  `id` int(11) NOT NULL,
  `full_name` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `cellphone_number` varchar(50) DEFAULT NULL,
  `client_address` varchar(500) DEFAULT NULL,
  `property_address` varchar(500) DEFAULT NULL,
  `project_name` varchar(255) DEFAULT NULL,
  `project_phase` varchar(120) DEFAULT NULL,
  `block_no` varchar(50) DEFAULT NULL,
  `lot_no` varchar(50) DEFAULT NULL,
  `model_type` varchar(120) DEFAULT NULL,
  `lot_area` varchar(100) DEFAULT NULL,
  `floor_area` varchar(100) DEFAULT NULL,
  `source` enum('HOLDING','RESERVATION') NOT NULL DEFAULT 'HOLDING',
  `holding_fee_id` int(11) DEFAULT NULL,
  `reservation_fee_id` int(11) DEFAULT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `reservation_fees`
--

CREATE TABLE `reservation_fees` (
  `id` int(11) NOT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `property_unit_id` int(11) DEFAULT NULL,
  `client_id` int(11) DEFAULT NULL,
  `holding_fee_id` int(11) DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` varchar(100) NOT NULL,
  `payment_date` date NOT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `or_number` varchar(100) DEFAULT NULL,
  `status` enum('PENDING','PAID','CANCELLED','REFUNDED') NOT NULL DEFAULT 'PENDING',
  `remarks` text DEFAULT NULL,
  `proof_path` varchar(500) DEFAULT NULL,
  `proof_name` varchar(255) DEFAULT NULL,
  `processed_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `prospect_client_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `soa_settings`
--

CREATE TABLE `soa_settings` (
  `id` tinyint(3) UNSIGNED NOT NULL,
  `company_name` varchar(255) NOT NULL DEFAULT 'Imperial Homes',
  `company_address` varchar(500) DEFAULT NULL,
  `company_contact` varchar(255) DEFAULT NULL,
  `logo_path` varchar(500) DEFAULT NULL,
  `penalty_rate_percent` decimal(7,4) NOT NULL DEFAULT 0.0000,
  `important_notes` mediumtext DEFAULT NULL,
  `noted_by_name` varchar(255) DEFAULT NULL,
  `noted_by_position` varchar(255) DEFAULT NULL,
  `noted_by_contact` varchar(255) DEFAULT NULL,
  `validity_days` smallint(5) UNSIGNED NOT NULL DEFAULT 7,
  `updated_by` varchar(100) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `additional_charges`
--
ALTER TABLE `additional_charges`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_additional_charge_contract` (`contract_id`,`status`,`due_date`),
  ADD KEY `idx_additional_charge_type` (`charge_type`);

--
-- Indexes for table `additional_equity_payments`
--
ALTER TABLE `additional_equity_payments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_additional_equity_contract` (`contract_id`,`status`,`due_date`),
  ADD KEY `idx_additional_equity_payment` (`payment_id`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_audit_contract` (`contract_id`),
  ADD KEY `idx_audit_created` (`created_at`);

--
-- Indexes for table `bank_rates`
--
ALTER TABLE `bank_rates`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_bank_rates_name` (`bank_name`);

--
-- Indexes for table `business_rules`
--
ALTER TABLE `business_rules`
  ADD PRIMARY KEY (`rule_key`);

--
-- Indexes for table `client_accounts`
--
ALTER TABLE `client_accounts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_client_accounts_email` (`email`);

--
-- Indexes for table `contracts`
--
ALTER TABLE `contracts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_contracts_legacy_code` (`legacy_code`),
  ADD KEY `idx_contracts_account_class` (`officer_id`,`account_class`);

--
-- Indexes for table `holding_fees`
--
ALTER TABLE `holding_fees`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_holding_fees_officer` (`officer_id`),
  ADD KEY `idx_holding_fees_contract` (`contract_id`),
  ADD KEY `idx_hf_contract` (`contract_id`),
  ADD KEY `idx_hf_unit` (`property_unit_id`),
  ADD KEY `idx_hf_status_exp` (`status`,`expiration_date`),
  ADD KEY `idx_hf_created` (`created_at`),
  ADD KEY `idx_hf_prospect` (`prospect_client_id`);

--
-- Indexes for table `import_batches`
--
ALTER TABLE `import_batches`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_import_batches_officer` (`officer_id`);

--
-- Indexes for table `legacy_month_snapshots`
--
ALTER TABLE `legacy_month_snapshots`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_lms_month` (`month`,`officer_id`),
  ADD KEY `idx_lms_contract` (`contract_id`);

--
-- Indexes for table `notifications_logs`
--
ALTER TABLE `notifications_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_notifications_reminder_lookup` (`contract_id`,`channel`,`reminder_type`,`status`,`sent_at`);

--
-- Indexes for table `officers`
--
ALTER TABLE `officers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_officers_email` (`email`),
  ADD UNIQUE KEY `uq_officers_code` (`officer_code`);

--
-- Indexes for table `password_reset_requests`
--
ALTER TABLE `password_reset_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `payments`
--
ALTER TABLE `payments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_payments_contract_id` (`contract_id`),
  ADD KEY `idx_payments_posted_by` (`posted_by`);

--
-- Indexes for table `payment_allocations`
--
ALTER TABLE `payment_allocations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_payment_allocation` (`payment_id`,`installment_kind`,`installment_no`),
  ADD KEY `idx_payment_alloc_contract` (`contract_id`),
  ADD KEY `idx_payment_alloc_schedule` (`contract_id`,`installment_kind`,`installment_no`);

--
-- Indexes for table `payment_or_counters`
--
ALTER TABLE `payment_or_counters`
  ADD PRIMARY KEY (`series_code`,`series_year`);

--
-- Indexes for table `property_units`
--
ALTER TABLE `property_units`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_property_units_label` (`display_label`),
  ADD KEY `idx_property_units_status` (`status`);

--
-- Indexes for table `prospect_clients`
--
ALTER TABLE `prospect_clients`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_prospect_email` (`email`),
  ADD KEY `idx_prospect_contract` (`contract_id`);

--
-- Indexes for table `reservation_fees`
--
ALTER TABLE `reservation_fees`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_rf_contract` (`contract_id`),
  ADD KEY `idx_rf_prospect` (`prospect_client_id`);

--
-- Indexes for table `soa_settings`
--
ALTER TABLE `soa_settings`
  ADD PRIMARY KEY (`id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `additional_charges`
--
ALTER TABLE `additional_charges`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `additional_equity_payments`
--
ALTER TABLE `additional_equity_payments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `bank_rates`
--
ALTER TABLE `bank_rates`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `client_accounts`
--
ALTER TABLE `client_accounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `contracts`
--
ALTER TABLE `contracts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `holding_fees`
--
ALTER TABLE `holding_fees`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `import_batches`
--
ALTER TABLE `import_batches`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `legacy_month_snapshots`
--
ALTER TABLE `legacy_month_snapshots`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications_logs`
--
ALTER TABLE `notifications_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `officers`
--
ALTER TABLE `officers`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `password_reset_requests`
--
ALTER TABLE `password_reset_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payments`
--
ALTER TABLE `payments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payment_allocations`
--
ALTER TABLE `payment_allocations`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `property_units`
--
ALTER TABLE `property_units`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `prospect_clients`
--
ALTER TABLE `prospect_clients`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `reservation_fees`
--
ALTER TABLE `reservation_fees`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
