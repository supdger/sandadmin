-- target: 0.2.0
-- kind: compatible
ALTER TABLE sand_workflow_record DROP CONSTRAINT IF EXISTS ck_sand_workflow_record_action;
ALTER TABLE sand_workflow_record ADD CONSTRAINT ck_sand_workflow_record_action CHECK (action IN ('approve', 'reject', 'return', 'transfer', 'addsign', 'withdraw', 'terminate', 'remind', 'escalate', 'auto_approve'));
