-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS oa_assets (
  id BIGINT NOT NULL PRIMARY KEY,
  asset_code VARCHAR(64) NOT NULL,
  asset_name VARCHAR(128) NOT NULL,
  asset_type VARCHAR(32) NOT NULL DEFAULT 'room',
  spatial_node_id BIGINT NULL,
  binding_key BIGINT NULL,
  area DECIMAL(10,2) NULL,
  is_self_use BOOLEAN NOT NULL DEFAULT FALSE,
  manual_lease_status VARCHAR(32) NULL,
  manual_status_reason VARCHAR(500) NULL,
  manual_status_by VARCHAR(64) NULL,
  manual_status_at TIMESTAMP NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'vacant',
  remark TEXT NULL,
  create_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  update_time TIMESTAMP NULL,
  delete_time TIMESTAMP NULL,
  CONSTRAINT ck_oa_assets_type CHECK (asset_type IN ('room','shop','office','parking','other')),
  CONSTRAINT ck_oa_assets_manual_status CHECK (manual_lease_status IS NULL OR manual_lease_status IN ('vacant','leased','expiring','self_use','maintenance')),
  CONSTRAINT ck_oa_assets_status CHECK (status IN ('vacant','leased','expiring','self_use','maintenance'))
);
CREATE UNIQUE INDEX uk_oa_assets_asset_code ON oa_assets (asset_code);
CREATE UNIQUE INDEX uk_oa_assets_binding_key ON oa_assets (binding_key);
CREATE INDEX ix_oa_assets_spatial_node_id ON oa_assets (spatial_node_id);
CREATE INDEX ix_oa_assets_type ON oa_assets (asset_type);
