-- target: 0.2.0
-- kind: compatible
SET @drop_check_sql = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'sand_workflow_record' AND constraint_name = 'ck_sand_workflow_record_action') > 0, 'ALTER TABLE sand_workflow_record DROP CHECK ck_sand_workflow_record_action', 'DO 0');
PREPARE drop_check_statement FROM @drop_check_sql;
EXECUTE drop_check_statement;
DEALLOCATE PREPARE drop_check_statement;
ALTER TABLE sand_workflow_record ADD CONSTRAINT ck_sand_workflow_record_action CHECK (action IN ('approve', 'reject', 'return', 'transfer', 'addsign', 'withdraw', 'terminate', 'remind', 'escalate', 'auto_approve'));
