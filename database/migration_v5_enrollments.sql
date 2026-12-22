-- SkillShareX Migration v5: Real Course Enrollment Tracking
-- Additive and safe: does not drop tables or delete existing data.

CREATE TABLE IF NOT EXISTS `enrollments` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `course_id` INT(11) NOT NULL,
  `status` ENUM('enrolled', 'completed', 'cancelled') NOT NULL DEFAULT 'enrolled',
  `enrolled_at` TIMESTAMP NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_course` (`user_id`, `course_id`),
  KEY `idx_enrollments_user` (`user_id`),
  KEY `idx_enrollments_course` (`course_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
