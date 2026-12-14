DROP TABLE IF EXISTS sand_system_import_batch;
ALTER TABLE sand_system_export_task
    DROP COLUMN IF EXISTS file_name,
    DROP COLUMN IF EXISTS file_path,
    DROP COLUMN IF EXISTS finish_time,
    DROP COLUMN IF EXISTS error_message;
