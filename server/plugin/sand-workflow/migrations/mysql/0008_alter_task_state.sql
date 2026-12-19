-- target: 0.2.0
-- kind: compatible
SET @drop_check_sql = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'sand_workflow_task' AND constraint_name = 'ck_sand_workflow_task_state') > 0, 'ALTER TABLE sand_workflow_task DROP CHECK ck_sand_workflow_task_state', 'DO 0');
PREPARE drop_check_statement FROM @drop_check_sql;
EXECUTE drop_check_statement;
DEALLOCATE PREPARE drop_check_statement;
ALTER TABLE sand_workflow_task ADD CONSTRAINT ck_sand_workflow_task_state CHECK (state IN ('pending', 'approved', 'rejected', 'returned', 'transferred', 'cancelled'));
