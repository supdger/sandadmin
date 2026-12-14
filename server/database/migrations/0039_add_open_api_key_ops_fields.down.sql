ALTER TABLE sand_open_api_key
    DROP COLUMN IF EXISTS name,
    DROP COLUMN IF EXISTS last_used_time;
