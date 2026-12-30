{
  "app": "{{PLUGIN_CODE}}",
  "name": "{{PLUGIN_TITLE_JSON}}",
  "version": "0.1.0",
  "license": "MIT",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.9.9",
  "databases": {{DATABASES_JSON}},
  "supported_databases": {{DATABASES_JSON}},
  "database_requirements": {{DATABASE_REQUIREMENTS_JSON}},
  "permissions": [
    "{{PERMISSION}}"
  ],
  "routes": [
    {
      "method": "GET",
      "path": "/api/admin/v1/plugin/{{PLUGIN_CODE}}/records",
      "permission": "{{PERMISSION}}"
    }
  ]{{MENU_SECTION}},
  "x_n00_migration_fixture": {
    "transitional": true,
    "entry": "source-only",
    "release_payload": false
  },
  "table_prefix": "sand_{{PLUGIN_STEM}}_",
  "namespace": "{{NAMESPACE_JSON}}",
  "source_dir": "src",
  "uninstall": {
    "data_policy": "retain",
    "purge_data_default": false
  }{{FRONTEND_SECTION}}{{AI_SECTION}}{{REQUIRES_SECTION}}
}
