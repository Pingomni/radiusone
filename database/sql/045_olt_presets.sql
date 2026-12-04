-- Presets for adding ONUs (the profiles, VLAN and speeds used together), per OLT, and the weakest signal a new ONU may
-- have on that OLT (empty: no limit). The portal's own settings: nothing on the OLT.
CREATE TABLE IF NOT EXISTS olt_presets (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  olt_id INT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  settings TEXT NOT NULL,
  created_by VARCHAR(80) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_olt_presets_name (olt_id, name),
  CONSTRAINT fk_olt_presets_olt FOREIGN KEY (olt_id) REFERENCES olts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE olts
  ADD COLUMN IF NOT EXISTS min_rx_authorize DECIMAL(5,1) NULL AFTER rx_critical;
