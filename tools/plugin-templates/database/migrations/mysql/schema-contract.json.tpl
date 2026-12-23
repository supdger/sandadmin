{
    "dialect": "mysql",
    "format_version": 1,
    "namespaces": {
        "{{PLUGIN_CODE}}": {
            "down_terminal": {
                "0001": "0000"
            },
            "files": {
                "0001": {
                    "down": {
                        "name": "0001_create_record.down.sql",
                        "sha256": "{{DOWN_SHA256}}",
                        "steps": [
                            {
                                "kind": "drop_table",
                                "seq": 1,
                                "sha256": "{{DOWN_STEP_1_SHA256}}"
                            }
                        ]
                    },
                    "up": {
                        "name": "0001_create_record.sql",
                        "sha256": "{{UP_SHA256}}",
                        "steps": [
                            {
                                "kind": "create_table",
                                "seq": 1,
                                "sha256": "{{UP_STEP_1_SHA256}}"
                            }
                        ]
                    }
                }
            },
            "managed_objects": [
                "table:mysql.{{TABLE_NAME}}"
            ],
            "versions": {
                "0000": {
                    "complete": true,
                    "evidence": "plugin-scaffold-empty-boundary",
                    "objects": []
                },
                "0001": {
                    "complete": true,
                    "evidence": "plugin-scaffold-reference-shape",
                    "objects": {
                        "table:mysql.{{TABLE_NAME}}": {
                            "collation": "utf8mb4_bin",
                            "columns": {
                                "content": {
                                    "collation": "utf8mb4_bin",
                                    "comment": null,
                                    "default": null,
                                    "extra": "",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "text"
                                },
                                "create_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "CURRENT_TIMESTAMP",
                                    "extra": "default_generated",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "datetime"
                                },
                                "delete_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": null,
                                    "extra": "",
                                    "generation": null,
                                    "nullable": true,
                                    "type": "datetime"
                                },
                                "id": {
                                    "collation": null,
                                    "comment": null,
                                    "default": null,
                                    "extra": "",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "bigint"
                                },
                                "status": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "1",
                                    "extra": "",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "smallint"
                                },
                                "title": {
                                    "collation": "utf8mb4_bin",
                                    "comment": null,
                                    "default": null,
                                    "extra": "",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "varchar(128)"
                                },
                                "update_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "CURRENT_TIMESTAMP",
                                    "extra": "default_generated",
                                    "generation": null,
                                    "nullable": false,
                                    "type": "datetime"
                                }
                            },
                            "comment": null,
                            "constraints": {
                                "PRIMARY": {
                                    "check_clause": null,
                                    "columns": [
                                        "id"
                                    ],
                                    "delete_rule": null,
                                    "enforced": true,
                                    "referenced_columns": [],
                                    "referenced_table": null,
                                    "type": "primary_key",
                                    "update_rule": null
                                }
                            },
                            "engine": "InnoDB",
                            "indexes": {
                                "PRIMARY": {
                                    "keys": [
                                        {
                                            "column": "id",
                                            "direction": "A",
                                            "expression": null,
                                            "prefix_length": null
                                        }
                                    ],
                                    "type": "btree",
                                    "unique": true,
                                    "visible": true
                                }
                            },
                            "triggers": [],
                            "type": "table"
                        }
                    }
                }
            }
        }
    },
    "x_n00_transition": "插件迁移发行接入前的脚手架参考结构；发行 ZIP 暂不携带 migrations，仅限源码与测试夹具入口使用"
}

