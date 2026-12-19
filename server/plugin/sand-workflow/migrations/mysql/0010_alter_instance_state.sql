-- target: 0.2.0
-- kind: compatible
SET @drop_check_sql = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'sand_workflow_instance' AND constraint_name = 'ck_sand_workflow_instance_state') > 0, 'ALTER TABLE sand_workflow_instance DROP CHECK ck_sand_workflow_instance_state', 'DO 0');
PREPARE drop_check_statement FROM @drop_check_sql;
EXECUTE drop_check_statement;
DEALLOCATE PREPARE drop_check_statement;
ALTER TABLE sand_workflow_instance ADD CONSTRAINT ck_sand_workflow_instance_state CHECK (state IN ('running', 'completed', 'rejected', 'withdrawn', 'terminated'));
