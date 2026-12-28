CREATE TABLE IF NOT EXISTS tb_tutorial_links (
    id INT NOT NULL AUTO_INCREMENT,
    tutorial_id INT NOT NULL,
    label VARCHAR(120) NOT NULL,
    url VARCHAR(500) NOT NULL,
    position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tutorial_links_tutorial (tutorial_id, position),
    CONSTRAINT fk_tutorial_links_tutorial FOREIGN KEY (tutorial_id) REFERENCES tb_tutorials (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
