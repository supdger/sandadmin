{
  "bomFormat": "CycloneDX",
  "specVersion": "1.5",
  "serialNumber": "urn:uuid:{{SBOM_UUID}}",
  "version": 1,
  "metadata": {
    "timestamp": "2026-01-01T00:00:00Z",
    "tools": [
      {
        "vendor": "SandAdmin",
        "name": "sand-plugin-init",
        "version": "1.0.0"
      }
    ],
    "component": {
      "type": "application",
      "bom-ref": "pkg:generic/{{PLUGIN_CODE}}@0.1.0",
      "name": "{{PLUGIN_CODE}}",
      "version": "0.1.0"
    }
  },
  "components": []
}
