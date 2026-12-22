-- Safe additive migration to support Threads-style threaded comment replies
ALTER TABLE post_comments
    ADD COLUMN parent_comment_id INT NULL AFTER post_id,
    ADD INDEX idx_comments_parent (parent_comment_id);
