-- ============================================================
--  LabourConnect – schema.sql  (COMPLETE — includes ALL tables)
--  Run once. Safe to re-run (CREATE TABLE IF NOT EXISTS).
-- ============================================================

CREATE DATABASE IF NOT EXISTS `labourconnect`
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;
USE `labourconnect`;

-- ---- users (labour + employer) ----
CREATE TABLE IF NOT EXISTS `users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role`          ENUM('labour','employer') NOT NULL,
  `name`          VARCHAR(100) NOT NULL,
  `phone`         VARCHAR(15)  NOT NULL,
  `location`      VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `skills`        VARCHAR(50)  DEFAULT NULL,
  `id_proof_path` VARCHAR(300) DEFAULT NULL,
  `company`       VARCHAR(150) DEFAULT NULL,
  `status`        ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_phone` (`phone`),
  KEY `idx_role`   (`role`),
  KEY `idx_skills` (`skills`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- admins ----
CREATE TABLE IF NOT EXISTS `admins` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(100) NOT NULL,
  `phone`         VARCHAR(15)  NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- contact_messages ----
CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(100) NOT NULL,
  `email`      VARCHAR(200) NOT NULL,
  `message`    TEXT         NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- jobs (posted by employers) — WAS MISSING ----
CREATE TABLE IF NOT EXISTS `jobs` (
  `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `employer_id` INT UNSIGNED  NOT NULL,
  `title`       VARCHAR(150)  NOT NULL,
  `description` TEXT          NOT NULL,
  `skills`      VARCHAR(150)  DEFAULT NULL,
  `location`    VARCHAR(150)  NOT NULL,
  `wage`        DECIMAL(10,2) NOT NULL,
  `duration`    VARCHAR(80)   DEFAULT NULL,
  `status`      ENUM('open','closed','cancelled') NOT NULL DEFAULT 'open',
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_employer` (`employer_id`),
  KEY `idx_status`   (`status`),
  CONSTRAINT `fk_jobs_employer` FOREIGN KEY (`employer_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- applications (labour applies to jobs) — WAS MISSING ----
CREATE TABLE IF NOT EXISTS `applications` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `job_id`     INT UNSIGNED NOT NULL,
  `labour_id`  INT UNSIGNED NOT NULL,
  `status`     ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_application` (`job_id`,`labour_id`),
  KEY `idx_labour` (`labour_id`),
  CONSTRAINT `fk_app_job`    FOREIGN KEY (`job_id`)    REFERENCES `jobs`(`id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_app_labour` FOREIGN KEY (`labour_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Default admin seed ----
-- Phone: 9000000000 | Password: Admin@1234
INSERT INTO `admins` (`name`, `phone`, `password_hash`)
SELECT 'Super Admin','9000000000','$2y$12$QivTjUKJHdVN.8x.I5pBPO6VnkW0T3oDADMCeumZGeMkwD/1eI2La'
WHERE NOT EXISTS (SELECT 1 FROM `admins` WHERE `phone` = '9000000000');