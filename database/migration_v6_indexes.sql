-- Safe additive performance indexes for SkillShareX
-- Run once against the `skillsharex` MySQL database.
-- No tables, columns, or data are removed or altered.

-- Courses: dashboard ordering by active status + recency, and category filtering
ALTER TABLE courses
    ADD INDEX idx_courses_status_created (status, created_at),
    ADD INDEX idx_courses_category (category),
    ADD INDEX idx_courses_user_id (user_id);

-- Sessions: mentor/learner lookups and upcoming/status sorting
ALTER TABLE sessions
    ADD INDEX idx_sessions_mentor (mentor_id),
    ADD INDEX idx_sessions_learner (learner_id),
    ADD INDEX idx_sessions_status_date (status, date);

-- Users: mentor listing, online status, and top-mentor rating sort
ALTER TABLE users
    ADD INDEX idx_users_role_status_rating (role, status, rating);

-- Community posts: user joins and chronological feed ordering
ALTER TABLE community_posts
    ADD INDEX idx_posts_user (user_id),
    ADD INDEX idx_posts_created (created_at);
