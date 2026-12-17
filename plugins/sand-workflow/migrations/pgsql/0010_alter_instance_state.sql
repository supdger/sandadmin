-- target: 0.2.0
-- kind: compatible
ALTER TABLE sand_workflow_instance DROP CONSTRAINT IF EXISTS ck_sand_workflow_instance_state;
ALTER TABLE sand_workflow_instance ADD CONSTRAINT ck_sand_workflow_instance_state CHECK (state IN ('running', 'completed', 'rejected', 'withdrawn', 'terminated'));
