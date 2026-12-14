DROP TABLE IF EXISTS sand_system_import_batch;
ALTER TABLE sand_system_export_task
    DROP COLUMN file_name,
    DROP COLUMN file_path,
    DROP COLUMN finish_time,
    DROP COLUMN error_message;
