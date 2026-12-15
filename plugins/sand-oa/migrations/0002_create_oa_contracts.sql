-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS oa_contracts (
  id BIGINT NOT NULL PRIMARY KEY,
  contract_no VARCHAR(64) NOT NULL,
  tenant_name VARCHAR(128) NOT NULL,
  tenant_contact VARCHAR(128) NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  rent_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  deposit_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  contract_status VARCHAR(32) NOT NULL DEFAULT 'draft',
  parent_contract_id BIGINT NULL,
  terminated_at TIMESTAMP NULL,
  terminate_reason VARCHAR(500) NULL,
  remark TEXT NULL,
  create_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  update_time TIMESTAMP NULL,
  delete_time TIMESTAMP NULL,
  CONSTRAINT ck_oa_contracts_status CHECK (contract_status IN ('draft','active','renewed','early_terminated','expired','terminated')),
  CONSTRAINT ck_oa_contracts_dates CHECK (end_date >= start_date),
  CONSTRAINT ck_oa_contracts_rent CHECK (rent_amount >= 0),
  CONSTRAINT ck_oa_contracts_deposit CHECK (deposit_amount >= 0)
);
CREATE UNIQUE INDEX uk_oa_contracts_contract_no ON oa_contracts (contract_no);
CREATE INDEX ix_oa_contracts_status ON oa_contracts (contract_status);
CREATE INDEX ix_oa_contracts_end_date ON oa_contracts (end_date);
CREATE INDEX ix_oa_contracts_parent ON oa_contracts (parent_contract_id);
