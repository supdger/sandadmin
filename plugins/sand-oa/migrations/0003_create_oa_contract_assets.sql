-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS oa_contract_assets (
  id BIGINT NOT NULL PRIMARY KEY,
  contract_id BIGINT NOT NULL,
  asset_id BIGINT NOT NULL,
  spatial_node_id BIGINT NOT NULL,
  item_start_date DATE NOT NULL,
  item_end_date DATE NOT NULL,
  released_at TIMESTAMP NULL,
  create_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  update_time TIMESTAMP NULL,
  delete_time TIMESTAMP NULL,
  CONSTRAINT ck_oa_contract_assets_dates CHECK (item_end_date >= item_start_date)
);
CREATE INDEX ix_oa_contract_assets_contract ON oa_contract_assets (contract_id);
CREATE INDEX ix_oa_contract_assets_asset ON oa_contract_assets (asset_id);
CREATE INDEX ix_oa_contract_assets_node ON oa_contract_assets (spatial_node_id);
CREATE INDEX ix_oa_contract_assets_released ON oa_contract_assets (released_at);
