-- SkillShareX Migration v7: My Learnings module
-- Safe additive migration. Does not drop or alter existing data.

CREATE TABLE IF NOT EXISTS course_topics (
    id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    topic_order INT NOT NULL,
    topic_title VARCHAR(200) NOT NULL,
    topic_description TEXT NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 1,
    prerequisite_topic_id INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_course_topic_order (course_id, topic_order),
    INDEX idx_course_topics_course (course_id),
    CONSTRAINT fk_course_topics_course
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_course_topics_prereq
        FOREIGN KEY (prerequisite_topic_id) REFERENCES course_topics(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS learning_topic_progress (
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrollment_id INT NOT NULL,
    topic_id INT NOT NULL,
    learner_id INT NOT NULL,
    mentor_id INT NULL,
    status ENUM('not_started','in_progress','awaiting_approval','completed','rejected') NOT NULL DEFAULT 'not_started',
    submission_note TEXT NULL,
    submitted_at DATETIME NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    rejection_reason TEXT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_enrollment_topic (enrollment_id, topic_id),
    INDEX idx_ltp_mentor_status (mentor_id, status),
    INDEX idx_ltp_learner (learner_id),
    INDEX idx_ltp_topic (topic_id),
    CONSTRAINT fk_ltp_enrollment
        FOREIGN KEY (enrollment_id) REFERENCES enrollments(id) ON DELETE CASCADE,
    CONSTRAINT fk_ltp_topic
        FOREIGN KEY (topic_id) REFERENCES course_topics(id) ON DELETE CASCADE,
    CONSTRAINT fk_ltp_learner
        FOREIGN KEY (learner_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ltp_mentor
        FOREIGN KEY (mentor_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_ltp_approved_by
        FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS learner_skill_progress (
    id INT AUTO_INCREMENT PRIMARY KEY,
    learner_id INT NOT NULL,
    skill_name VARCHAR(120) NOT NULL,
    skill_id INT NULL,
    course_id INT NOT NULL,
    completed_topics INT NOT NULL DEFAULT 0,
    total_topics INT NOT NULL DEFAULT 0,
    progress_percentage DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_learner_course_skill (learner_id, course_id, skill_name),
    INDEX idx_lsp_learner (learner_id),
    CONSTRAINT fk_lsp_learner
        FOREIGN KEY (learner_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_lsp_course
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_lsp_skill
        FOREIGN KEY (skill_id) REFERENCES skills(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS learning_activities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    learner_id INT NOT NULL,
    enrollment_id INT NULL,
    course_id INT NULL,
    topic_id INT NULL,
    activity_type VARCHAR(40) NOT NULL,
    activity_title VARCHAR(180) NOT NULL,
    activity_description TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_la_learner_created (learner_id, created_at),
    INDEX idx_la_enrollment (enrollment_id),
    CONSTRAINT fk_la_learner
        FOREIGN KEY (learner_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_la_enrollment
        FOREIGN KEY (enrollment_id) REFERENCES enrollments(id) ON DELETE SET NULL,
    CONSTRAINT fk_la_course
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE SET NULL,
    CONSTRAINT fk_la_topic
        FOREIGN KEY (topic_id) REFERENCES course_topics(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional nullable links on sessions so mentor sessions can associate with a course/topic
-- Applied conditionally via migration script to remain idempotent on re-runs.
