-- SkillShareX Migration v10: Community Hide for Me & Delete for Everyone
-- Safe additive migration. Preserves all existing posts, likes, comments, and replies.

ALTER TABLE community_posts
    ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL AFTER image_path,
    ADD COLUMN deleted_by INT NULL DEFAULT NULL AFTER deleted_at,
    ADD INDEX idx_posts_deleted_created (deleted_at, created_at);

CREATE TABLE IF NOT EXISTS community_hidden_posts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    post_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hidden_user_post (user_id, post_id),
    INDEX idx_hidden_user (user_id),
    CONSTRAINT fk_chp_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_chp_post
        FOREIGN KEY (post_id) REFERENCES community_posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
