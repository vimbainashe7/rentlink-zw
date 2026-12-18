-- RentLink ZW — Production MySQL Schema (InnoDB, utf8mb4)
-- Idempotent: safe to run on existing databases without dropping user data.

CREATE DATABASE IF NOT EXISTS `rentlink_zw` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `rentlink_zw`;

CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `slug` VARCHAR(32) NOT NULL UNIQUE,
  `name` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `organisations` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `slug` VARCHAR(80) NOT NULL UNIQUE,
  `name` VARCHAR(160) NOT NULL,
  `registration_number` VARCHAR(80) NULL,
  `contact_email` VARCHAR(160) NULL,
  `contact_phone` VARCHAR(40) NULL,
  `address` VARCHAR(255) NULL,
  `status` ENUM('Active','Suspended','Pending') NOT NULL DEFAULT 'Active',
  `settings_json` JSON NULL,
  `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `public_id` VARCHAR(40) NOT NULL UNIQUE,
  `role_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(140) NOT NULL,
  `email` VARCHAR(160) NOT NULL UNIQUE,
  `phone` VARCHAR(40) NOT NULL DEFAULT '',
  `password_hash` VARCHAR(255) NOT NULL,
  `status` ENUM('Active','Suspended','Pending') NOT NULL DEFAULT 'Active',
  `admin_sub_role` VARCHAR(64) NULL,
  `avatar_url` VARCHAR(512) NULL,
  `privacy_consent_at` DATETIME NULL,
  `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
  `last_login_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`),
  INDEX `idx_users_role_status` (`role_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `organisation_users` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `organisation_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `org_role` ENUM('Org Admin','Leasing Manager','Property Officer') NOT NULL DEFAULT 'Property Officer',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_org_user` (`organisation_id`, `user_id`),
  CONSTRAINT `fk_org_users_org` FOREIGN KEY (`organisation_id`) REFERENCES `organisations`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_users_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `landlord_profiles` (
  `user_id` INT UNSIGNED PRIMARY KEY,
  `business_name` VARCHAR(160) NOT NULL DEFAULT '',
  `owner_type` VARCHAR(80) NOT NULL DEFAULT 'Property Owner',
  `verification_status` ENUM('Not submitted','Pending','Verified','Rejected','Requires update') NOT NULL DEFAULT 'Pending',
  `verification_doc` VARCHAR(255) NULL,
  `verification_notes` TEXT NULL,
  `verified_by` INT UNSIGNED NULL,
  `verified_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_landlord_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tenant_profiles` (
  `user_id` INT UNSIGNED PRIMARY KEY,
  `occupation` VARCHAR(120) NULL,
  `income_bracket` VARCHAR(80) NULL,
  `household_size` VARCHAR(60) NULL,
  `preferred_suburbs` VARCHAR(255) NULL,
  `move_in_date` DATE NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_tenant_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `properties` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `landlord_id` INT UNSIGNED NOT NULL,
  `organisation_id` INT UNSIGNED NULL,
  `assigned_staff_id` INT UNSIGNED NULL,
  `title` VARCHAR(180) NOT NULL,
  `description` TEXT NOT NULL,
  `category` ENUM('Residential','Commercial') NOT NULL DEFAULT 'Residential',
  `property_type` VARCHAR(60) NOT NULL DEFAULT 'Apartment',
  `listing_purpose` ENUM('Rent','Sale') NOT NULL DEFAULT 'Rent',
  `price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `deposit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `additional_charges` VARCHAR(255) NULL,
  `province` VARCHAR(80) NOT NULL DEFAULT 'Harare',
  `city` VARCHAR(80) NOT NULL DEFAULT 'Harare',
  `suburb` VARCHAR(100) NOT NULL DEFAULT '',
  `address` VARCHAR(255) NOT NULL DEFAULT '',
  `latitude` DECIMAL(10,6) NULL,
  `longitude` DECIMAL(10,6) NULL,
  `bedrooms` INT UNSIGNED NOT NULL DEFAULT 0,
  `bathrooms` INT UNSIGNED NOT NULL DEFAULT 1,
  `floor_area_sqm` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `land_area_sqm` DECIMAL(10,2) NULL,
  `parking_bays` INT UNSIGNED NOT NULL DEFAULT 0,
  `water_supply` VARCHAR(255) NULL,
  `power_backup` VARCHAR(255) NULL,
  `security_features` VARCHAR(255) NULL,
  `virtual_tour_url` VARCHAR(512) NULL,
  `verification_doc` VARCHAR(255) NULL,
  `available_date` DATE NULL,
  `viewing_availability` VARCHAR(160) NULL,
  `publication_status` ENUM('Draft','Published','Paused','Rented','Sold','Unavailable') NOT NULL DEFAULT 'Published',
  `occupancy_status` ENUM('Vacant','Occupied (Notice Given)','Viewing scheduled','Application in progress','Rented','Sold','Unavailable') NOT NULL DEFAULT 'Vacant',
  `verification_status` ENUM('Pending','Verified','Rejected','Suspended','Requires update') NOT NULL DEFAULT 'Pending',
  `rejection_reason` TEXT NULL,
  `ai_flag` VARCHAR(512) NULL,
  `last_availability_confirmed_at` DATETIME NULL,
  `availability_reconfirmation_required` TINYINT(1) NOT NULL DEFAULT 0,
  `views_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_prop_landlord` FOREIGN KEY (`landlord_id`) REFERENCES `users`(`id`),
  CONSTRAINT `fk_prop_org` FOREIGN KEY (`organisation_id`) REFERENCES `organisations`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prop_staff` FOREIGN KEY (`assigned_staff_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_prop_search` (`publication_status`, `occupancy_status`, `verification_status`, `category`, `suburb`, `price`),
  INDEX `idx_prop_landlord` (`landlord_id`),
  INDEX `idx_prop_org` (`organisation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_images` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `property_id` INT UNSIGNED NOT NULL,
  `image_url` VARCHAR(512) NOT NULL,
  `caption` VARCHAR(180) NULL,
  `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_pimg_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  INDEX `idx_pimg_prop` (`property_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_videos` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `property_id` INT UNSIGNED NOT NULL,
  `video_url` VARCHAR(512) NOT NULL,
  `title` VARCHAR(180) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_pvid_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `amenities` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(80) NOT NULL UNIQUE,
  `category` ENUM('Residential','Commercial','Both') NOT NULL DEFAULT 'Both',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_amenities` (
  `property_id` INT UNSIGNED NOT NULL,
  `amenity_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`property_id`, `amenity_id`),
  CONSTRAINT `fk_pa_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pa_amen` FOREIGN KEY (`amenity_id`) REFERENCES `amenities`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_verifications` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `property_id` INT UNSIGNED NOT NULL,
  `dimension` ENUM(
    'advertiser_identity',
    'ownership_authority',
    'location_confirmed',
    'photos_reviewed',
    'details_completed',
    'availability_confirmed'
  ) NOT NULL,
  `status` ENUM('Not submitted','Pending review','Verified','Rejected','Requires update') NOT NULL DEFAULT 'Not submitted',
  `notes` TEXT NULL,
  `reviewed_by` INT UNSIGNED NULL,
  `reviewed_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_prop_dim` (`property_id`, `dimension`),
  CONSTRAINT `fk_pv_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pv_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `verification_evidence` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `property_id` INT UNSIGNED NULL,
  `dimension` VARCHAR(64) NOT NULL,
  `original_filename` VARCHAR(255) NOT NULL,
  `stored_filename` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
  `retention_until` DATE NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_ve_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ve_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `availability_confirmations` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `property_id` INT UNSIGNED NOT NULL,
  `confirmed_by` INT UNSIGNED NOT NULL,
  `status_confirmed` VARCHAR(40) NOT NULL DEFAULT 'Available',
  `notes` VARCHAR(255) NULL,
  `confirmed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_ac_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ac_user` FOREIGN KEY (`confirmed_by`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `favourites` (
  `user_id` INT UNSIGNED NOT NULL,
  `property_id` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `property_id`),
  CONSTRAINT `fk_fav_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fav_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `enquiries` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `reference_code` VARCHAR(40) NOT NULL UNIQUE,
  `property_id` INT UNSIGNED NOT NULL,
  `tenant_id` INT UNSIGNED NOT NULL,
  `landlord_id` INT UNSIGNED NOT NULL,
  `assigned_staff_id` INT UNSIGNED NULL,
  `status` ENUM('New','Received','In progress','Responded','Viewing requested','Closed','Converted') NOT NULL DEFAULT 'New',
  `first_response_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_enq_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_enq_ten` FOREIGN KEY (`tenant_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_enq_lan` FOREIGN KEY (`landlord_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_enq_participants` (`tenant_id`, `landlord_id`, `property_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `enquiry_id` INT UNSIGNED NOT NULL,
  `sender_id` INT UNSIGNED NOT NULL,
  `body` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_msg_enq` FOREIGN KEY (`enquiry_id`) REFERENCES `enquiries`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_msg_sender` FOREIGN KEY (`sender_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_msg_enq` (`enquiry_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `viewing_appointments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `public_id` VARCHAR(40) NOT NULL UNIQUE,
  `property_id` INT UNSIGNED NOT NULL,
  `enquiry_id` INT UNSIGNED NULL,
  `tenant_id` INT UNSIGNED NOT NULL,
  `landlord_id` INT UNSIGNED NOT NULL,
  `preferred_date` DATE NOT NULL,
  `preferred_time` VARCHAR(16) NOT NULL,
  `status` ENUM('Requested','Confirmed','Reschedule requested','Rescheduled','Rejected','Completed','Cancelled','No-show') NOT NULL DEFAULT 'Requested',
  `notes` TEXT NULL,
  `rejection_reason` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_va_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_va_enq` FOREIGN KEY (`enquiry_id`) REFERENCES `enquiries`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_va_ten` FOREIGN KEY (`tenant_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_va_lan` FOREIGN KEY (`landlord_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_va_slot` (`property_id`, `preferred_date`, `preferred_time`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `viewing_outcomes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `appointment_id` INT UNSIGNED NOT NULL,
  `recorded_by` INT UNSIGNED NOT NULL,
  `outcome` ENUM('Interested','Application submitted','Let agreed','Not suitable','Listing mismatch','No-show') NOT NULL,
  `matched_listing` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_vo_appt` FOREIGN KEY (`appointment_id`) REFERENCES `viewing_appointments`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vo_user` FOREIGN KEY (`recorded_by`) REFERENCES `users`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rental_applications` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `public_id` VARCHAR(40) NOT NULL UNIQUE,
  `property_id` INT UNSIGNED NOT NULL,
  `tenant_id` INT UNSIGNED NOT NULL,
  `landlord_id` INT UNSIGNED NOT NULL,
  `move_in_date` DATE NULL,
  `income_bracket` VARCHAR(80) NULL,
  `household_size` VARCHAR(60) NULL,
  `notes` TEXT NULL,
  `status` ENUM('Submitted','Under Review','Approved','Declined','Withdrawn') NOT NULL DEFAULT 'Submitted',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_ra_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ra_ten` FOREIGN KEY (`tenant_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ra_lan` FOREIGN KEY (`landlord_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `type` VARCHAR(40) NOT NULL DEFAULT 'info',
  `message` VARCHAR(512) NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_notif_user` (`user_id`, `is_read`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_reports` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `public_id` VARCHAR(40) NOT NULL UNIQUE,
  `property_id` INT UNSIGNED NULL,
  `reporter_id` INT UNSIGNED NOT NULL,
  `category` VARCHAR(120) NOT NULL,
  `details` TEXT NOT NULL,
  `status` ENUM('Open','Investigating','Resolved','Dismissed') NOT NULL DEFAULT 'Open',
  `resolution_notes` TEXT NULL,
  `resolved_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT `fk_rep_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rep_user` FOREIGN KEY (`reporter_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `actor_id` INT UNSIGNED NULL,
  `actor_label` VARCHAR(160) NOT NULL,
  `action` VARCHAR(80) NOT NULL,
  `target` VARCHAR(255) NOT NULL,
  `ip_address` VARCHAR(45) NULL,
  `metadata_json` JSON NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_action` (`action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `property_views` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `property_id` INT UNSIGNED NOT NULL,
  `viewer_user_id` INT UNSIGNED NULL,
  `ip_hash` VARCHAR(64) NULL,
  `viewed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_pviews_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE CASCADE,
  INDEX `idx_pviews_prop_date` (`property_id`, `viewed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `search_history` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `query_text` VARCHAR(255) NULL,
  `filters_json` JSON NULL,
  `results_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_sh_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  INDEX `idx_sh_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_settings` (
  `setting_key` VARCHAR(80) PRIMARY KEY,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_by` INT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pilot_feedback` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `user_role` ENUM('tenant','landlord') NOT NULL,
  `property_id` INT UNSIGNED NULL,
  `rating` TINYINT UNSIGNED NOT NULL,
  `listing_accurate` TINYINT(1) NULL,
  `avoided_unnecessary_trips` INT UNSIGNED NOT NULL DEFAULT 0,
  `comments` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_pf_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pf_prop` FOREIGN KEY (`property_id`) REFERENCES `properties`(`id`) ON DELETE SET NULL,
  INDEX `idx_pf_role_date` (`user_role`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `bucket_key` VARCHAR(128) PRIMARY KEY,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 1,
  `window_start` INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
