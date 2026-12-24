{
    "dialect": "postgres",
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
                "table:public.{{TABLE_NAME}}"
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
                        "table:public.{{TABLE_NAME}}": {
                            "columns": {
                                "content": {
                                    "collation": "default",
                                    "comment": null,
                                    "default": null,
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "text"
                                },
                                "create_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "CURRENT_TIMESTAMP",
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "timestamp(0) with time zone"
                                },
                                "delete_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": null,
                                    "generated": "",
                                    "identity": "",
                                    "nullable": true,
                                    "type": "timestamp(0) with time zone"
                                },
                                "id": {
                                    "collation": null,
                                    "comment": null,
                                    "default": null,
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "bigint"
                                },
                                "status": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "1",
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "smallint"
                                },
                                "title": {
                                    "collation": "default",
                                    "comment": null,
                                    "default": null,
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "character varying(128)"
                                },
                                "update_time": {
                                    "collation": null,
                                    "comment": null,
                                    "default": "CURRENT_TIMESTAMP",
                                    "generated": "",
                                    "identity": "",
                                    "nullable": false,
                                    "type": "timestamp(0) with time zone"
                                }
                            },
                            "comment": null,
                            "constraints": {
                                "pk_{{TABLE_NAME}}": {
                                    "deferrable": false,
                                    "definition": "PRIMARY KEY (id)",
                                    "initially_deferred": false,
                                    "referenced_table": null,
                                    "type": "primary_key",
                                    "validated": true
                                }
                            },
                            "indexes": {
                                "pk_{{TABLE_NAME}}": {
                                    "definition": "CREATE UNIQUE INDEX pk_{{TABLE_NAME}} ON public.{{TABLE_NAME}} USING btree (id)",
                                    "method": "btree",
                                    "predicate": null,
                                    "primary": true,
                                    "ready": true,
                                    "unique": true,
                                    "valid": true
                                }
                            },
                            "persistence": "p",
                            "relation_kind": "r",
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

