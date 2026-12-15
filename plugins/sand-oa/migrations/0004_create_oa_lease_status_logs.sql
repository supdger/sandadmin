-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS oa_lease_status_logs (
  id BIGINT NOT NULL PRIMARY KEY,
  asset_id BIGINT NULL,
  contract_id BIGINT NULL,
  action VARCHAR(40) NOT NULL,
  old_status VARCHAR(32) NULL,
  new_status VARCHAR(32) NULL,
  reason VARCHAR(500) NULL,
  operator VARCHAR(64) NOT NULL,
  create_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  update_time TIMESTAMP NULL,
  delete_time TIMESTAMP NULL
);
CREATE INDEX ix_oa_lease_status_logs_asset ON oa_lease_status_logs (asset_id);
CREATE INDEX ix_oa_lease_status_logs_contract ON oa_lease_status_logs (contract_id);
CREATE INDEX ix_oa_lease_status_logs_action ON oa_lease_status_logs (action);
CREATE INDEX ix_oa_lease_status_logs_create ON oa_lease_status_logs (create_time);
