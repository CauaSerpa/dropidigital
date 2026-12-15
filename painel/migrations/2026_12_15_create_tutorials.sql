CREATE TABLE IF NOT EXISTS tb_tutorials (
    id INT NOT NULL AUTO_INCREMENT,
    title VARCHAR(255) NOT NULL,
    banner VARCHAR(80) NOT NULL,
    youtube_url VARCHAR(255) NOT NULL,
    status TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tutorials_banner (banner),
    KEY idx_tutorials_status_id (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @tutorial_route_exists = (SELECT COUNT(*) FROM tb_routes WHERE page = 'tutoriais');

INSERT INTO tb_routes (page, url, name, title)
SELECT 'tutoriais', 'tutoriais', 'Tutoriais', 'Tutoriais'
WHERE @tutorial_route_exists = 0;
