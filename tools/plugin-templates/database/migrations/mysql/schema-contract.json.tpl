{
  "driver": "mysql",
  "tables": {
    "{{TABLE_NAME}}": {
      "columns": {
        "id": {"type": "bigint", "nullable": false},
        "title": {"type": "varchar(128)", "nullable": false},
        "content": {"type": "text", "nullable": false},
        "status": {"type": "smallint", "nullable": false, "default": "1"},
        "create_time": {"type": "timestamp", "nullable": false},
        "update_time": {"type": "timestamp", "nullable": false},
        "delete_time": {"type": "timestamp", "nullable": true}
      },
      "primary_key": ["id"]
    }
  }
}
