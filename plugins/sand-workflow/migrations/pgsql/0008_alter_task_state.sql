-- target: 0.2.0
-- kind: compatible
ALTER TABLE sand_workflow_task DROP CONSTRAINT IF EXISTS ck_sand_workflow_task_state;
ALTER TABLE sand_workflow_task ADD CONSTRAINT ck_sand_workflow_task_state CHECK (state IN ('pending', 'approved', 'rejected', 'returned', 'transferred', 'cancelled'));
