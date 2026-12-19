openapi: 3.1.0
info:
  title: {{PLUGIN_TITLE}} 插件
  version: "0.1"
  description: {{PLUGIN_TITLE}} 的 SandAdmin 1.x 插件契约片段。

x-error-catalog:
  {{ERROR_PREFIX}}_RECORD_NOT_FOUND: {http_status: 404, summary: 示例记录不存在}

x-permissions:
  - {code: {{PERMISSION}}, title: 示例记录查看}

paths:
  /api/admin/v1/plugin/{{PLUGIN_CODE}}/records:
    get:
      operationId: sand{{CAMEL_STEM}}RecordsIndex
      summary: 示例记录列表
      tags: [{{PLUGIN_CODE}}]
      x-handler: '{{NAMESPACE}}\Controller\ExampleController::index'
      x-permission: {{PERMISSION}}
      x-error-codes: [{{ERROR_PREFIX}}_RECORD_NOT_FOUND]
      responses: {'200': {description: 契约信封}}
