openapi: 3.1.0
info:
  title: {{PLUGIN_OPENAPI_TITLE_YAML}}
  version: "0.1.0"
  description: {{PLUGIN_OPENAPI_DESCRIPTION_YAML}}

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
      responses:
        '200':
          description: 契约信封
          content:
            application/json:
              schema:
                type: object
                required: [code, message, data, request_id]
                properties:
                  code: {type: string, example: OK}
                  message: {type: string}
                  request_id: {type: string}
                  data:
                    type: object
                    required: [plugin, state, table]
                    properties:
                      plugin: {type: string, example: {{PLUGIN_CODE}}}
                      state: {type: string, example: ready}
                      table: {type: string, example: {{TABLE_NAME}}}
