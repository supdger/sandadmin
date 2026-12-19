{
  "app": "{{PLUGIN_CODE}}",
  "version": "0.1.0",
  "license": "MIT",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.9.9",
  "databases": [
    "pgsql",
    "mysql"
  ],
  "database_requirements": {
    "pgsql": ">=15",
    "mysql": ">=8.4"
  },
  "requires": {}{{AI_SECTION}},
  "permissions": [
    "{{PERMISSION}}"
  ],
  "migrations": {
    "namespace": "{{PLUGIN_CODE}}",
    "directories": {
      "pgsql": "database/migrations",
      "mysql": "database/migrations"
    }
  },
  "table_prefix": "sand_{{PLUGIN_STEM}}_",
  "namespace": "{{NAMESPACE_JSON}}\\",
  "source_dir": "src"
}
