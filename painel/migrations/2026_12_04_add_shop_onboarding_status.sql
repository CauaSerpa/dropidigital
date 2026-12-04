ALTER TABLE tb_shop
    ADD COLUMN onboarding_status VARCHAR(24) NOT NULL DEFAULT 'complete',
    ADD COLUMN onboarding_plan_interval_id INT NULL;
