-- SkillShareX Migration v4: Full Profile, Settings, Password OTP, Notifications, Feedback, Sessions, Reviews & AI Course Details
-- Safe & additive: does not drop tables or delete existing user/course/session data.

-- 1. Extend users with interests, notifications preference, and FCM token storage
ALTER TABLE `users`
  ADD COLUMN `interests` VARCHAR(500) NULL AFTER `phone`,
  ADD COLUMN `notifications_enabled` TINYINT(1) NOT NULL DEFAULT 1 AFTER `interests`,
  ADD COLUMN `fcm_token` VARCHAR(255) NULL AFTER `notifications_enabled`;

-- 2. Extend email_otps.purpose to reuse the same OTP table for Change Password & Forgot Password
ALTER TABLE `email_otps`
  MODIFY COLUMN `purpose` ENUM('registration', 'password_change', 'forgot_password') NOT NULL DEFAULT 'registration';

-- 3. Extend sessions to support learner association and CANCELLED status
ALTER TABLE `sessions`
  ADD COLUMN `learner_id` INT(11) NULL AFTER `mentor_id`,
  MODIFY COLUMN `status` ENUM('LIVE', 'UPCOMING', 'COMPLETED', 'CANCELLED') NULL;

-- 4. Extend courses with category and persistent Gemini AI-generated details
ALTER TABLE `courses`
  ADD COLUMN `category` VARCHAR(60) NULL AFTER `title`,
  ADD COLUMN `ai_overview` TEXT NULL AFTER `description`,
  ADD COLUMN `ai_description` TEXT NULL AFTER `ai_overview`,
  ADD COLUMN `ai_what_you_learn` TEXT NULL AFTER `ai_description`,
  ADD COLUMN `ai_skills_covered` TEXT NULL AFTER `ai_what_you_learn`,
  ADD COLUMN `ai_level` VARCHAR(30) NULL AFTER `ai_skills_covered`,
  ADD COLUMN `ai_duration` VARCHAR(60) NULL AFTER `ai_level`,
  ADD COLUMN `ai_language` VARCHAR(60) NULL AFTER `ai_duration`,
  ADD COLUMN `ai_prerequisites` TEXT NULL AFTER `ai_language`,
  ADD COLUMN `ai_learning_topics` TEXT NULL AFTER `ai_prerequisites`,
  ADD COLUMN `ai_expected_outcomes` TEXT NULL AFTER `ai_learning_topics`,
  ADD COLUMN `ai_status` ENUM('pending', 'generating', 'ready', 'failed') NOT NULL DEFAULT 'pending' AFTER `ai_expected_outcomes`,
  ADD COLUMN `ai_generated_at` DATETIME NULL AFTER `ai_status`;

-- Backfill categories for existing courses accurately
UPDATE `courses` SET `category` = 'UI/UX' WHERE `id` = 1 AND `category` IS NULL;
UPDATE `courses` SET `category` = 'Android' WHERE `id` IN (2, 7) AND `category` IS NULL;
UPDATE `courses` SET `category` = 'Design' WHERE `id` = 4 AND `category` IS NULL;
UPDATE `courses` SET `category` = 'Marketing' WHERE `id` = 12 AND `category` IS NULL;

-- 5. Reviews table (real mentor/session reviews)
CREATE TABLE IF NOT EXISTS `reviews` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `mentor_id` INT(11) NOT NULL,
  `reviewer_id` INT(11) NOT NULL,
  `session_id` INT(11) NULL,
  `rating` DECIMAL(2,1) NOT NULL,
  `comment` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_reviews_mentor` (`mentor_id`),
  KEY `idx_reviews_reviewer` (`reviewer_id`),
  KEY `idx_reviews_session` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Notifications table (per-user with duplicate prevention via event_key)
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `message` TEXT NOT NULL,
  `type` VARCHAR(40) NOT NULL DEFAULT 'general',
  `target_type` VARCHAR(40) NULL,
  `target_id` INT(11) NULL,
  `event_key` VARCHAR(120) NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_event` (`user_id`, `event_key`),
  KEY `idx_notifications_user_read` (`user_id`, `is_read`),
  KEY `idx_notifications_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7. Feedback table (Help & Feedback submissions)
CREATE TABLE IF NOT EXISTS `feedback` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NULL,
  `subject` VARCHAR(150) NOT NULL,
  `message` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_feedback_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
