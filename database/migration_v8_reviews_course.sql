-- Safe additive migration for mentor-specific reviews
-- Adds nullable course_id and indexes for fast received/given filtering.
-- Applied conditionally via PHP migration runner for idempotency.

ALTER TABLE reviews
    ADD COLUMN course_id INT NULL AFTER session_id,
    ADD INDEX idx_reviews_mentor_created (mentor_id, created_at),
    ADD INDEX idx_reviews_reviewer_created (reviewer_id, created_at),
    ADD INDEX idx_reviews_course (course_id);
